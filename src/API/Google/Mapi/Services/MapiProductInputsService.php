<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MapiPaths;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiException;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Models\ProductInput;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Models\ProductInputPatch;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Promise\EachPromise;
use Exception;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

/**
 * Class MapiProductInputsService
 *
 * Manages products on the Merchant API through the `accounts.productInputs.*`
 * endpoints.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services
 */
class MapiProductInputsService implements OptionsAwareInterface {

	use OptionsAwareTrait;

	/**
	 * Stored language codes whose products a delete looks for in another language's data source
	 * first. Google returns some products under a different language code in their resource name
	 * than the one they were inserted with (the site locale's): Norwegian Bokmal inserted as `nb`
	 * comes back as `no`, and Hebrew inserted as `he` comes back as the legacy code `iw`. So a
	 * `no` id is deleted from the cached `nb` source when there is one, and an `iw` id from the
	 * cached `he` source. An empty `no` or `iw` source may also be cached, created by earlier
	 * deletes that resolved one for the stored language, so the preferred source goes first.
	 * Stores that only insert as `no` (e.g. WPML's Bokmal code) have no `nb` source and keep
	 * deleting from their `no` source. A store can also hold products inserted as `no` in a `no`
	 * source while an `nb` source is cached, so when the preferred source answers 404 the delete
	 * is retried in the stored language's own source.
	 */
	private const DELETE_PREFERRED_LANGUAGES = [
		'no' => 'nb',
		'iw' => 'he',
	];

	/** @var MerchantApiClient */
	protected $client;

	/** @var MapiDataSourcesService */
	protected $data_sources;

	/**
	 * MapiProductInputsService constructor.
	 *
	 * @param MerchantApiClient      $client
	 * @param MapiDataSourcesService $data_sources
	 */
	public function __construct( MerchantApiClient $client, MapiDataSourcesService $data_sources ) {
		$this->client       = $client;
		$this->data_sources = $data_sources;
	}

	/**
	 * Insert a single product. The target data source is resolved from the
	 * input's contentLanguage + feedLabel.
	 *
	 * @param ProductInput $input
	 *
	 * @return ProductInput The hydrated response.
	 * @throws MerchantApiException On a non-2xx MAPI response.
	 */
	public function insert( ProductInput $input ): ProductInput {
		$data_source = $this->data_sources->ensure_data_source_for(
			$input->get_content_language(),
			$input->get_feed_label()
		);

		$this->log( sprintf( 'productInputs.insert %s: %s', $input->get_offer_id(), wp_json_encode( $input->to_array() ) ), __METHOD__ );

		$body = $this->client->post(
			$this->build_path( $data_source ),
			$input->to_array()
		);

		$this->log( sprintf( 'productInputs.insert %s succeeded (%s)', $input->get_offer_id(), $body['name'] ?? '' ), __METHOD__ );

		return ProductInput::from_array( $body );
	}

	/**
	 * Insert multiple products in parallel. Each input is routed to the data
	 * source matching its (contentLanguage, feedLabel).
	 *
	 * @param ProductInput[] $inputs
	 * @param int            $concurrency
	 *
	 * @return array{successes: array<int, ProductInput>, failures: array<int, MerchantApiException>}
	 */
	public function insert_many( array $inputs, int $concurrency = 10 ): array {
		// Resolve all unique (language, feed) pairs upfront so the async batch
		// starts with every data source known and cached.
		$resolved       = $this->resolve_data_sources( $inputs );
		$paths_by_index = [];
		foreach ( $resolved['data_sources'] as $index => $data_source ) {
			$paths_by_index[ $index ] = $this->build_path( $data_source );

			// Bulk sync logs a lightweight per-item line; the full payload is logged only by the
			// single-item insert()/patch() used by the debugger, to avoid a JSON dump per product.
			$this->log( sprintf( 'productInputs.insert %s', $inputs[ $index ]->get_offer_id() ), __METHOD__ );
		}

		$result = $this->run_in_batches(
			array_intersect_key( $inputs, $paths_by_index ),
			$concurrency,
			__METHOD__,
			function ( int $index, ProductInput $input ) use ( $paths_by_index ): array {
				return [
					'method' => 'POST',
					'path'   => $paths_by_index[ $index ],
					'body'   => $input->to_array(),
				];
			},
			function ( array $body ): ProductInput {
				return ProductInput::from_array( $body );
			}
		);

		$result['failures'] += $resolved['failures'];

		$this->log( sprintf( 'productInputs.insert batch of %d: %d succeeded, %d failed', count( $inputs ), count( $result['successes'] ), count( $result['failures'] ) ), __METHOD__ );

		return $this->retry_recoverable_data_source_failures( $inputs, $result, $concurrency );
	}

	/**
	 * Recover inserts rejected for a data-source reason this service knows how to fix, and retry
	 * them once: a "data source not found" 404 is re-resolved after forgetting the stale cache
	 * entry, and a channel-mismatch 400 (see MapiDataSourcesService::is_channel_mismatch_failure())
	 * forces a fresh data source instead, since simply re-resolving would deterministically
	 * re-adopt the same undetectable-as-unusable source.
	 *
	 * @param ProductInput[] $inputs      The inputs from the original insert_many() call.
	 * @param array          $result      The first-pass result to merge retries into.
	 * @param int            $concurrency Concurrent batch requests.
	 *
	 * @return array{successes: array<int, ProductInput>, failures: array<int, MerchantApiException>}
	 */
	private function retry_recoverable_data_source_failures( array $inputs, array $result, int $concurrency ): array {
		$paths_by_index = [];
		$reresolved     = [];

		foreach ( $result['failures'] as $index => $failure ) {
			if ( ! isset( $inputs[ $index ] ) ) {
				continue;
			}

			$recovery = $this->recovery_for_failure( $failure );
			if ( null === $recovery ) {
				continue;
			}

			$input = $inputs[ $index ];
			// Grouping key includes the recovery kind, not just the (language, feed) pair: a 404
			// and a channel-mismatch failure for the same pair need their own recovery attempt
			// each, since they call different methods on MapiDataSourcesService. Sharing one slot
			// would let whichever failure is seen first silently decide the recovery for both.
			$key = $recovery['kind'] . '|' . $input->get_content_language() . '|' . $input->get_feed_label();

			if ( ! array_key_exists( $key, $reresolved ) ) {
				try {
					$reresolved[ $key ] = $recovery['callback']( $input );
				} catch ( MerchantApiException $exception ) {
					// Recovery failed: leave the original failure in place for this pair's inputs.
					$reresolved[ $key ] = null;
				}
			}

			if ( null !== $reresolved[ $key ] ) {
				$paths_by_index[ $index ] = $this->build_path( $reresolved[ $key ] );
			}
		}

		if ( empty( $paths_by_index ) ) {
			return $result;
		}

		$retry_inputs = array_intersect_key( $inputs, $paths_by_index );

		$retry_result = $this->run_in_batches(
			$retry_inputs,
			$concurrency,
			__METHOD__,
			function ( int $index, ProductInput $input ) use ( $paths_by_index ): array {
				return [
					'method' => 'POST',
					'path'   => $paths_by_index[ $index ],
					'body'   => $input->to_array(),
				];
			},
			function ( array $body ): ProductInput {
				return ProductInput::from_array( $body );
			}
		);

		foreach ( $retry_result['successes'] as $index => $success ) {
			$result['successes'][ $index ] = $success;
			unset( $result['failures'][ $index ] );
		}
		foreach ( $retry_result['failures'] as $index => $failure ) {
			$result['failures'][ $index ] = $failure;
		}

		$this->log( sprintf( 'productInputs.insert retried %d inputs after data source recovery: %d succeeded', count( $retry_inputs ), count( $retry_result['successes'] ) ), __METHOD__ );

		return $result;
	}

	/**
	 * Return a recovery descriptor for a failed insert, or null when the failure isn't one this
	 * service knows how to recover from. The 'kind' distinguishes recoveries that call different
	 * MapiDataSourcesService methods, so a 404 and a channel-mismatch failure for the same
	 * (language, feed) pair are never treated as interchangeable.
	 *
	 * @param mixed $failure
	 *
	 * @return array{kind: string, callback: callable(ProductInput): ?string}|null
	 */
	private function recovery_for_failure( $failure ): ?array {
		if ( MapiDataSourcesService::is_missing_data_source_failure( $failure ) ) {
			return [
				'kind'     => 'missing',
				'callback' => function ( ProductInput $input ): string {
					$this->data_sources->forget_data_source_for( $input->get_content_language(), $input->get_feed_label() );
					return $this->data_sources->ensure_data_source_for( $input->get_content_language(), $input->get_feed_label() );
				},
			];
		}

		if ( MapiDataSourcesService::is_channel_mismatch_failure( $failure ) ) {
			return [
				'kind'     => 'channel_mismatch',
				// Null when recreate_data_source_for() is rate-limited: no source was created, so
				// there is nothing to retry against and the pair's original failure stands.
				'callback' => function ( ProductInput $input ): ?string {
					return $this->data_sources->recreate_data_source_for( $input->get_content_language(), $input->get_feed_label() );
				},
			];
		}

		return null;
	}

	/**
	 * Patch a single product.
	 *
	 * @param ProductInputPatch $patch
	 *
	 * @return ProductInput The hydrated response.
	 * @throws InvalidArgumentException When the update mask is empty.
	 * @throws MerchantApiException On a non-2xx MAPI response.
	 */
	public function patch( ProductInputPatch $patch ): ProductInput {
		$input = $patch->get_input();
		$mask  = $patch->get_update_mask();

		if ( empty( $mask ) ) {
			throw new InvalidArgumentException( 'A product patch requires a non-empty update mask.' );
		}

		$data_source = $this->data_sources->ensure_data_source_for(
			$input->get_content_language(),
			$input->get_feed_label()
		);

		$this->log( sprintf( 'productInputs.patch %s (%s): %s', $input->get_offer_id(), implode( ',', $mask ), wp_json_encode( $input->to_array() ) ), __METHOD__ );

		$body = $this->client->patch(
			$this->build_patch_path( $input, $mask, $data_source ),
			$input->to_array()
		);

		$this->log( sprintf( 'productInputs.patch %s succeeded (%s)', $input->get_offer_id(), $body['name'] ?? '' ), __METHOD__ );

		return ProductInput::from_array( $body );
	}

	/**
	 * Patch multiple products in parallel.
	 *
	 * @param ProductInputPatch[] $patches
	 * @param int                 $concurrency
	 *
	 * @return array{successes: array<int, ProductInput>, failures: array<int, MerchantApiException>}
	 * @throws InvalidArgumentException When any update mask is empty.
	 */
	public function patch_many( array $patches, int $concurrency = 10 ): array {
		foreach ( $patches as $patch ) {
			if ( empty( $patch->get_update_mask() ) ) {
				throw new InvalidArgumentException( 'A product patch requires a non-empty update mask.' );
			}
		}

		// Resolve all data sources upfront so the async batch
		// starts with every data source known and cached.
		$resolved       = $this->resolve_data_sources(
			array_map(
				static function ( ProductInputPatch $patch ): ProductInput {
					return $patch->get_input();
				},
				$patches
			)
		);
		$paths_by_index = [];
		foreach ( $resolved['data_sources'] as $index => $data_source ) {
			$input = $patches[ $index ]->get_input();
			$mask  = $patches[ $index ]->get_update_mask();

			$paths_by_index[ $index ] = $this->build_patch_path( $input, $mask, $data_source );

			$this->log( sprintf( 'productInputs.patch %s (%s)', $input->get_offer_id(), implode( ',', $mask ) ), __METHOD__ );
		}

		$client = $this->client;

		$requests = function () use ( $patches, $client, $paths_by_index ) {
			foreach ( $paths_by_index as $index => $path ) {
				yield $index => $client->request_async( 'PATCH', $path, $patches[ $index ]->get_input()->to_array() );
			}
		};

		$successes = [];
		$failures  = $resolved['failures'];

		( new EachPromise(
			$requests(),
			[
				'concurrency' => $concurrency,
				'fulfilled'   => function ( array $body, int $index ) use ( &$successes ) {
					$successes[ $index ] = ProductInput::from_array( $body );
				},
				'rejected'    => function ( $reason, int $index ) use ( &$failures ) {
					$failures[ $index ] = $reason;
				},
			]
		) )->promise()->wait();

		$this->log( sprintf( 'productInputs.patch batch of %d: %d succeeded, %d failed', count( $patches ), count( $successes ), count( $failures ) ), __METHOD__ );

		return [
			'successes' => $successes,
			'failures'  => $failures,
		];
	}

	/**
	 * Delete a single product. The target data source is resolved from the input's
	 * contentLanguage + feedLabel (see DELETE_PREFERRED_LANGUAGES). When the delete went to
	 * a preferred language's source and Google answers 404, it is retried in the stored
	 * language's own source if that is a different one.
	 *
	 * @param ProductInput $input Product to delete.
	 *
	 * @throws MerchantApiException On a non-2xx MAPI response.
	 */
	public function delete( ProductInput $input ): void {
		$preferred_source = $this->get_preferred_delete_data_source( $input );
		$data_source      = $preferred_source ?? $this->resolve_own_data_source( $input );

		$this->log( sprintf( 'productInputs.delete %s', $input->get_offer_id() ), __METHOD__ );

		try {
			$this->client->delete( $this->build_delete_path( $input, $data_source ) );
		} catch ( MerchantApiException $exception ) {
			if ( null === $preferred_source || ! $this->is_not_found( $exception ) ) {
				throw $exception;
			}

			try {
				$own_source = $this->resolve_own_data_source( $input );
			} catch ( MerchantApiException $resolution_exception ) {
				$failure = $this->as_retry_resolution_failure( $resolution_exception, __METHOD__ );
				throw $failure;
			}

			if ( $own_source === $preferred_source ) {
				throw $exception;
			}

			$this->log( sprintf( 'productInputs.delete %s not found in %s, retrying in %s', $input->get_offer_id(), $preferred_source, $own_source ), __METHOD__ );

			$this->client->delete( $this->build_delete_path( $input, $own_source ) );
		}

		$this->log( sprintf( 'productInputs.delete %s succeeded', $input->get_offer_id() ), __METHOD__ );
	}

	/**
	 * Delete multiple products in parallel. Each input is routed to the data source
	 * matching its (contentLanguage, feedLabel) (see DELETE_PREFERRED_LANGUAGES). Inputs
	 * that went to a preferred language's source and got a 404 are retried in the stored
	 * language's own source, as delete() does.
	 *
	 * @param ProductInput[] $inputs
	 * @param int            $concurrency
	 *
	 * @return array{successes: array<int, ProductInput>, failures: array<int, Exception>}
	 */
	public function delete_many( array $inputs, int $concurrency = 10 ): array {
		// The pairs whose deletes went to a preferred language's source, recorded when resolved,
		// as resolving another pair can change the cache before the retry check reads it.
		$preferred_pairs = [];
		$resolved        = $this->resolve_data_sources(
			$inputs,
			function ( ProductInput $input ) use ( &$preferred_pairs ): string {
				$preferred_source = $this->get_preferred_delete_data_source( $input );
				if ( null === $preferred_source ) {
					return $this->resolve_own_data_source( $input );
				}

				$preferred_pairs[ $this->get_pair_key( $input ) ] = true;

				return $preferred_source;
			}
		);

		$result              = $this->delete_from_data_sources( $inputs, $resolved['data_sources'], $concurrency, __METHOD__ );
		$result['failures'] += $resolved['failures'];
		$result              = $this->retry_not_found_deletes_in_own_data_sources( $inputs, $resolved['data_sources'], $preferred_pairs, $result, $concurrency, __METHOD__ );

		$this->log( sprintf( 'productInputs.delete batch of %d: %d succeeded, %d failed', count( $inputs ), count( $result['successes'] ), count( $result['failures'] ) ), __METHOD__ );

		return $result;
	}

	/**
	 * Send batched deletes for the inputs that have a resolved data source.
	 *
	 * @param ProductInput[]     $inputs
	 * @param array<int, string> $data_sources Data source resource names, keyed like $inputs.
	 * @param int                $concurrency
	 * @param string             $method       Public method label for debug logs and sub-request failures.
	 *
	 * @return array{successes: array<int, ProductInput>, failures: array<int, MerchantApiException>}
	 */
	private function delete_from_data_sources( array $inputs, array $data_sources, int $concurrency, string $method ): array {
		$paths_by_index = [];
		foreach ( $data_sources as $index => $data_source ) {
			$paths_by_index[ $index ] = $this->build_delete_path( $inputs[ $index ], $data_source );

			$this->log( sprintf( 'productInputs.delete %s', $inputs[ $index ]->get_offer_id() ), $method );
		}

		return $this->run_in_batches(
			array_intersect_key( $inputs, $paths_by_index ),
			$concurrency,
			$method,
			function ( int $index ) use ( $paths_by_index ): array {
				return [
					'method' => 'DELETE',
					'path'   => $paths_by_index[ $index ],
				];
			},
			function ( array $body, ProductInput $input ): ProductInput {
				return $input;
			}
		);
	}

	/**
	 * Retry the deletes that went to a preferred language's source and got a 404 in the stored
	 * language's own source, when that is a different one. A retried input's outcome replaces
	 * its 404. When its own source can't be resolved, the resolution error replaces the 404 (see
	 * as_retry_resolution_failure()), so a product that may still be live is never reported as
	 * already deleted, and the deletes that already succeeded are still returned.
	 *
	 * @param ProductInput[]      $inputs
	 * @param array<int, string>  $data_sources    Data sources the first deletes went to, keyed like $inputs.
	 * @param array<string, bool> $preferred_pairs Pair keys whose first deletes went to a preferred language's source.
	 * @param array               $result          The first deletes' result.
	 * @param int                 $concurrency
	 * @param string              $method          Public method label for debug logs and failures.
	 *
	 * @return array{successes: array<int, ProductInput>, failures: array<int, Exception>}
	 */
	private function retry_not_found_deletes_in_own_data_sources( array $inputs, array $data_sources, array $preferred_pairs, array $result, int $concurrency, string $method ): array {
		$own_by_pair   = [];
		$retry_inputs  = [];
		$retry_sources = [];
		foreach ( $result['failures'] as $index => $failure ) {
			$pair = $this->get_pair_key( $inputs[ $index ] );
			if ( ! isset( $data_sources[ $index ], $preferred_pairs[ $pair ] ) || ! $this->is_not_found( $failure ) ) {
				continue;
			}

			if ( ! array_key_exists( $pair, $own_by_pair ) ) {
				try {
					$own_by_pair[ $pair ] = $this->resolve_own_data_source( $inputs[ $index ] );
				} catch ( Exception $exception ) {
					$own_by_pair[ $pair ] = $this->as_retry_resolution_failure( $exception, $method );
				}
			}

			if ( $own_by_pair[ $pair ] instanceof Exception ) {
				$result['failures'][ $index ] = $own_by_pair[ $pair ];
			} elseif ( $own_by_pair[ $pair ] !== $data_sources[ $index ] ) {
				$retry_inputs[ $index ]  = $inputs[ $index ];
				$retry_sources[ $index ] = $own_by_pair[ $pair ];

				$this->log( sprintf( 'productInputs.delete %s not found in %s, retrying in %s', $inputs[ $index ]->get_offer_id(), $data_sources[ $index ], $own_by_pair[ $pair ] ), $method );
			}
		}

		if ( empty( $retry_sources ) ) {
			return $result;
		}

		$retried = $this->delete_from_data_sources( $retry_inputs, $retry_sources, $concurrency, $method );
		foreach ( $retried['successes'] as $index => $input ) {
			unset( $result['failures'][ $index ] );
			$result['successes'][ $index ] = $input;
		}
		foreach ( $retried['failures'] as $index => $exception ) {
			$result['failures'][ $index ] = $exception;
		}

		return $result;
	}

	/**
	 * The failure to report when the source to retry a not-found delete in can't be resolved. A
	 * 404 from resolving would read as "product not found" to the caller, which then forgets the
	 * product while it may still be live, so it is reported as a retryable server error instead.
	 * Any other failure is reported as it is.
	 *
	 * @param Exception $exception The resolution failure.
	 * @param string    $method    Calling method label.
	 *
	 * @return Exception
	 */
	private function as_retry_resolution_failure( Exception $exception, string $method ): Exception {
		if ( ! $this->is_not_found( $exception ) ) {
			return $exception;
		}

		return new MerchantApiException(
			500,
			[
				'error' => [
					'message' => sprintf( 'Could not resolve the data source to retry the delete in: %s', $exception->getMessage() ),
				],
			],
			$method,
			$exception
		);
	}

	/**
	 * The (contentLanguage, feedLabel) pair key of an input.
	 *
	 * @param ProductInput $input
	 *
	 * @return string
	 */
	private function get_pair_key( ProductInput $input ): string {
		return $input->get_content_language() . '|' . $input->get_feed_label();
	}

	/**
	 * Resolve the data source for each input, once per (contentLanguage, feedLabel) pair. A pair
	 * whose data source can't be resolved fails only its own inputs, with the resolution error,
	 * so the rest of the batch still syncs.
	 *
	 * @param ProductInput[] $inputs
	 * @param callable|null  $resolve fn(ProductInput $input): string, defaults to ensure_data_source_for().
	 *
	 * @return array{data_sources: array<int, string>, failures: array<int, MerchantApiException>}
	 */
	private function resolve_data_sources( array $inputs, ?callable $resolve = null ): array {
		$resolve = $resolve ?? function ( ProductInput $input ): string {
			return $this->resolve_own_data_source( $input );
		};

		$by_pair      = [];
		$data_sources = [];
		$failures     = [];

		foreach ( $inputs as $index => $input ) {
			$pair = $this->get_pair_key( $input );

			if ( ! array_key_exists( $pair, $by_pair ) ) {
				try {
					$by_pair[ $pair ] = $resolve( $input );
				} catch ( MerchantApiException $exception ) {
					$by_pair[ $pair ] = $exception;
				}
			}

			if ( $by_pair[ $pair ] instanceof MerchantApiException ) {
				$failures[ $index ] = $by_pair[ $pair ];
			} else {
				$data_sources[ $index ] = $by_pair[ $pair ];
			}
		}

		return [
			'data_sources' => $data_sources,
			'failures'     => $failures,
		];
	}

	/**
	 * The cached source of the language the stored language prefers for deletes (see
	 * DELETE_PREFERRED_LANGUAGES), as the product was most likely inserted into it. Reads the
	 * cache only.
	 *
	 * @param ProductInput $input
	 *
	 * @return string|null Data source resource name, or null when the stored language has no
	 *                     preferred language or that language has no source cached.
	 */
	private function get_preferred_delete_data_source( ProductInput $input ): ?string {
		$preferred = self::DELETE_PREFERRED_LANGUAGES[ $input->get_content_language() ] ?? null;

		return null === $preferred ? null : $this->data_sources->get_cached_data_source_for( $preferred, $input->get_feed_label() );
	}

	/**
	 * Resolve the data source of the input's own (contentLanguage, feedLabel) pair.
	 *
	 * @param ProductInput $input
	 *
	 * @return string Data source resource name.
	 * @throws MerchantApiException On a non-2xx MAPI response while resolving.
	 */
	private function resolve_own_data_source( ProductInput $input ): string {
		return $this->data_sources->ensure_data_source_for( $input->get_content_language(), $input->get_feed_label() );
	}

	/**
	 * Whether a failure is a Merchant API 404.
	 *
	 * @param mixed $failure
	 *
	 * @return bool
	 */
	private function is_not_found( $failure ): bool {
		return $failure instanceof MerchantApiException && 404 === $failure->get_http_status();
	}

	/**
	 * Run product sub-requests in concurrent multipart batches, demuxing each
	 * sub-response back to a per-input success (ProductInput) or failure
	 * (MerchantApiException). A whole-batch failure marks every input in it as failed.
	 *
	 * @param ProductInput[] $inputs
	 * @param int            $concurrency   Concurrent batch requests.
	 * @param string         $operation     Method label used on sub-request failures.
	 * @param callable       $build_request fn(int $index, ProductInput $input): array{method: string, path: string, body?: array}
	 * @param callable       $on_success    fn(array $body, ProductInput $input): ProductInput
	 *
	 * @return array{successes: array<int, ProductInput>, failures: array<int, MerchantApiException>}
	 */
	private function run_in_batches( array $inputs, int $concurrency, string $operation, callable $build_request, callable $on_success ): array {
		$client        = $this->client;
		$index_batches = array_chunk( array_keys( $inputs ), $this->get_batch_size() );

		$successes = [];
		$failures  = [];

		$promises = function () use ( $index_batches, $inputs, $client, $build_request ) {
			foreach ( $index_batches as $batch_num => $indices ) {
				$requests = [];
				foreach ( $indices as $index ) {
					$requests[ $index ] = $build_request( $index, $inputs[ $index ] );
				}

				yield $batch_num => $client->batch_async( $requests );
			}
		};

		( new EachPromise(
			$promises(),
			[
				'concurrency' => $concurrency,
				'fulfilled'   => function ( array $batch_results, $batch_num ) use ( &$successes, &$failures, $inputs, $index_batches, $on_success, $operation ) {
					foreach ( $batch_results as $index => $result ) {
						// Ignore a sub-response for an id that was not in this batch (guards
						// against a malformed or duplicate Content-ID in the response).
						if ( ! isset( $inputs[ $index ] ) ) {
							continue;
						}

						if ( $result['status'] >= 200 && $result['status'] < 300 ) {
							$successes[ $index ] = $on_success( $result['body'], $inputs[ $index ] );
						} else {
							$failures[ $index ] = new MerchantApiException( $result['status'], $result['body'], $operation );
						}
					}

					// A requested sub-request missing from the parsed response is a retryable
					// failure, never a silent no-op.
					foreach ( array_diff( $index_batches[ $batch_num ], array_keys( $batch_results ) ) as $index ) {
						$failures[ $index ] = new MerchantApiException(
							500,
							[ 'error' => [ 'message' => 'No sub-response returned for this product in the batch response.' ] ],
							$operation
						);
					}
				},
				'rejected'    => function ( $reason, $batch_num ) use ( &$failures, $index_batches ) {
					foreach ( $index_batches[ $batch_num ] as $index ) {
						$failures[ $index ] = $reason;
					}
				},
			]
		) )->promise()->wait();

		return [
			'successes' => $successes,
			'failures'  => $failures,
		];
	}

	/**
	 * Emit a debug-log entry for a Merchant API product write so the payload and outcome of a
	 * push can be verified and troubleshot. Recorded only when GLA debug logging is enabled.
	 *
	 * @param string $message
	 * @param string $method  Calling method, for the debug log's source attribution.
	 */
	private function log( string $message, string $method ): void {
		do_action( 'woocommerce_gla_debug_message', $message, $method );
	}

	/**
	 * Number of product sub-requests to pack into a single batch HTTP request.
	 *
	 * @return int
	 */
	protected function get_batch_size(): int {
		// 100 is the Merchant API's recommended maximum sub-requests per batch.
		return max( 1, (int) apply_filters( 'woocommerce_gla_mapi_batch_size', 100 ) );
	}

	/**
	 * Build the productInputs.insert path with the resolved data source.
	 *
	 * @param string $data_source Data source resource name.
	 *
	 * @return string
	 */
	protected function build_path( string $data_source ): string {
		return sprintf(
			'%s/accounts/%s/productInputs:insert?dataSource=%s',
			MapiPaths::PRODUCTS,
			$this->options->get_merchant_id(),
			rawurlencode( $data_source )
		);
	}

	/**
	 * Build the productInputs.patch path with the resolved data source and mask.
	 *
	 * @param ProductInput $input       The product resource name.
	 * @param string[]     $update_mask Field names to update.
	 * @param string       $data_source Data source resource name.
	 *
	 * @return string
	 */
	protected function build_patch_path( ProductInput $input, array $update_mask, string $data_source ): string {
		return sprintf(
			'%s/accounts/%s/productInputs/%s~%s~%s?dataSource=%s&updateMask=%s',
			MapiPaths::PRODUCTS,
			$this->options->get_merchant_id(),
			$input->get_content_language(),
			$input->get_feed_label(),
			rawurlencode( $input->get_offer_id() ),
			rawurlencode( $data_source ),
			rawurlencode( implode( ',', $update_mask ) )
		);
	}

	/**
	 * Build the productInputs.delete path with the resolved data source.
	 *
	 * @param ProductInput $input       Products to delete.
	 * @param string       $data_source Data source resource name.
	 *
	 * @return string
	 */
	protected function build_delete_path( ProductInput $input, string $data_source ): string {
		return sprintf(
			'%s/accounts/%s/productInputs/%s~%s~%s?dataSource=%s',
			MapiPaths::PRODUCTS,
			$this->options->get_merchant_id(),
			$input->get_content_language(),
			$input->get_feed_label(),
			rawurlencode( $input->get_offer_id() ),
			rawurlencode( $data_source )
		);
	}
}
