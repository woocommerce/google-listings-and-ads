<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google\Mapi\Services;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiException;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiDataSourcesService;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\TransientsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class MapiDataSourcesServiceTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google\Mapi\Services
 */
class MapiDataSourcesServiceTest extends UnitTest {

	protected const MERCHANT_ID = 12345;
	protected const LIST_PATH   = 'datasources/v1/accounts/12345/dataSources';

	/** How long a confirmed data source stays trusted before the next check. */
	protected const VERIFY_TTL = 12 * HOUR_IN_SECONDS;

	/** @var MockObject|MerchantApiClient */
	protected $client;

	/** @var MockObject|OptionsInterface */
	protected $options;

	/** @var MockObject|TransientsInterface */
	protected $transients;

	/** @var array Backing store for the stateful transients mock. */
	protected $stored_transients = [];

	/** @var MapiDataSourcesService */
	protected $service;

	public function setUp(): void {
		parent::setUp();

		$this->client  = $this->createMock( MerchantApiClient::class );
		$this->options = $this->createMock( OptionsInterface::class );
		$this->options->method( 'get_merchant_id' )->willReturn( self::MERCHANT_ID );

		// Stateful, so a verification recorded by one resolution is visible to the next.
		$this->stored_transients = [];
		$this->transients        = $this->createMock( TransientsInterface::class );
		$this->transients->method( 'get' )->willReturnCallback(
			function ( string $name, $default_value = null ) {
				return $this->stored_transients[ $name ] ?? $default_value;
			}
		);
		$this->transients->method( 'set' )->willReturnCallback(
			function ( string $name, $value ) {
				$this->stored_transients[ $name ] = $value;
				return true;
			}
		);
		$this->transients->method( 'delete' )->willReturnCallback(
			function ( string $name ) {
				unset( $this->stored_transients[ $name ] );
				return true;
			}
		);

		$this->service = new MapiDataSourcesService( $this->client );
		$this->service->set_options_object( $this->options );
		$this->service->set_transients_object( $this->transients );
	}

	/**
	 * @return array<string, int> Verification timestamps currently stored, keyed by data source name.
	 */
	protected function verified_timestamps(): array {
		return $this->stored_transients[ TransientsInterface::MAPI_DATA_SOURCES_VERIFIED ] ?? [];
	}

	public function test_returns_cached_value_after_verifying_it_exists() {
		$this->options->method( 'get' )->willReturn(
			[
				'product|en|US' => 'accounts/12345/dataSources/999',
			]
		);
		// A cache hit is verified once with a dataSources.get before it is trusted.
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( 'datasources/v1/accounts/12345/dataSources/999' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/999' ] );
		$this->client->expects( $this->never() )->method( 'post' );

		$this->assertSame(
			'accounts/12345/dataSources/999',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
		// The verification is recorded so later requests skip the dataSources.get.
		$this->assertArrayHasKey( 'accounts/12345/dataSources/999', $this->verified_timestamps() );
	}

	public function test_get_cached_data_source_for_reads_the_cache_without_api_calls() {
		$this->options->method( 'get' )->willReturn(
			[
				'product|nb|NO'   => 'accounts/12345/dataSources/999',
				'product|no|SE'   => '',
				'promotion|no|NO' => 'accounts/12345/dataSources/555',
			]
		);
		$this->client->expects( $this->never() )->method( 'get' );
		$this->client->expects( $this->never() )->method( 'post' );

		$this->assertSame( 'accounts/12345/dataSources/999', $this->service->get_cached_data_source_for( 'nb', 'NO' ) );
		$this->assertNull( $this->service->get_cached_data_source_for( 'no', 'NO' ), 'A promotion entry is not a product source.' );
		$this->assertNull( $this->service->get_cached_data_source_for( 'no', 'SE' ), 'An empty entry counts as not cached.' );
	}

	public function test_cache_hit_verified_within_ttl_makes_no_api_call() {
		$this->options->method( 'get' )->willReturn(
			[
				'product|en|US' => 'accounts/12345/dataSources/999',
			]
		);
		$this->stored_transients[ TransientsInterface::MAPI_DATA_SOURCES_VERIFIED ] = [
			'accounts/12345/dataSources/999' => time() - self::VERIFY_TTL + HOUR_IN_SECONDS,
		];

		$this->client->expects( $this->never() )->method( 'get' );
		$this->client->expects( $this->never() )->method( 'post' );
		$this->transients->expects( $this->never() )->method( 'set' );

		$this->assertSame(
			'accounts/12345/dataSources/999',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_cache_hit_verified_longer_ago_than_ttl_is_verified_again() {
		$this->options->method( 'get' )->willReturn(
			[
				'product|en|US' => 'accounts/12345/dataSources/999',
			]
		);
		$expired = time() - self::VERIFY_TTL - 1;
		$this->stored_transients[ TransientsInterface::MAPI_DATA_SOURCES_VERIFIED ] = [
			'accounts/12345/dataSources/999'  => $expired,
			'accounts/12345/dataSources/gone' => $expired,
		];

		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( 'datasources/v1/accounts/12345/dataSources/999' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/999' ] );

		$this->assertSame(
			'accounts/12345/dataSources/999',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);

		// The re-verified name gets a fresh timestamp; other expired entries are pruned.
		$timestamps = $this->verified_timestamps();
		$this->assertSame( [ 'accounts/12345/dataSources/999' ], array_keys( $timestamps ) );
		$this->assertGreaterThan( $expired, $timestamps['accounts/12345/dataSources/999'] );
	}

	public function test_failed_verification_other_than_404_keeps_the_name_but_does_not_record_it() {
		$this->options->method( 'get' )->willReturn(
			[
				'product|en|US' => 'accounts/12345/dataSources/999',
			]
		);
		$this->client->expects( $this->once() )
			->method( 'get' )
			->willThrowException( new MerchantApiException( 503, [], 'get' ) );
		$this->options->expects( $this->never() )->method( 'update' );

		$this->assertSame(
			'accounts/12345/dataSources/999',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
		$this->assertSame( [], $this->verified_timestamps() );
	}

	public function test_clear_verifications_makes_the_next_cache_hit_check_the_account_again() {
		$this->options->method( 'get' )->willReturn(
			[
				'product|en|US' => 'accounts/12345/dataSources/999',
			]
		);
		$this->stored_transients[ TransientsInterface::MAPI_DATA_SOURCES_VERIFIED ] = [
			'accounts/12345/dataSources/999' => time() - HOUR_IN_SECONDS,
		];

		// Only the resolution after clear_verifications() checks the account.
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( 'datasources/v1/accounts/12345/dataSources/999' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/999' ] );
		$this->client->expects( $this->never() )->method( 'post' );

		$this->service->ensure_data_source_for( 'en', 'US' );
		$this->service->clear_verifications();

		$this->assertSame(
			'accounts/12345/dataSources/999',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
		// The cached name is kept, and the new check is recorded again.
		$this->assertGreaterThan( time() - HOUR_IN_SECONDS, $this->verified_timestamps()['accounts/12345/dataSources/999'] );
	}

	public function test_verifies_cached_name_only_once_per_request() {
		$this->options->method( 'get' )->willReturn(
			[
				'product|en|US' => 'accounts/12345/dataSources/999',
			]
		);
		// Two resolutions of the same pair in one request verify the name only once.
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( 'datasources/v1/accounts/12345/dataSources/999' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/999' ] );

		$this->service->ensure_data_source_for( 'en', 'US' );
		$this->service->ensure_data_source_for( 'en', 'US' );
	}

	public function test_drops_cached_name_and_re_resolves_when_verification_returns_404() {
		$this->options->method( 'get' )->willReturnMap(
			[
				[ OptionsInterface::MAPI_DATA_SOURCES, [], [ 'product|en|US' => 'accounts/12345/dataSources/stale' ] ],
				[ OptionsInterface::MAPI_FAILED_DATA_SOURCES, [], [] ],
			]
		);

		// Verification 404s (source gone), then discovery lists the real source.
		$this->client->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->withConsecutive(
				[ 'datasources/v1/accounts/12345/dataSources/stale' ],
				[ self::LIST_PATH ]
			)
			->willReturnOnConsecutiveCalls(
				$this->throwException( new MerchantApiException( 404, [ 'error' => [ 'message' => 'Data source with id stale was not found.' ] ], 'get' ) ),
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/fresh',
							'displayName'              => 'Google for WooCommerce (en/US)',
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
							],
						],
					],
				]
			);

		// The stale entry is cleared, then the re-resolved name is written back.
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->withConsecutive(
				[ OptionsInterface::MAPI_DATA_SOURCES, [] ],
				[ OptionsInterface::MAPI_DATA_SOURCES, [ 'product|en|US' => 'accounts/12345/dataSources/fresh' ] ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/fresh',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_forget_data_source_for_removes_entry_so_next_resolution_bypasses_cache() {
		// Stateful option so forget()'s write is visible to the following resolution.
		$stored = [ OptionsInterface::MAPI_DATA_SOURCES => [ 'product|en|US' => 'accounts/12345/dataSources/999' ] ];
		$this->options->method( 'get' )->willReturnCallback(
			function ( string $key, $fallback = false ) use ( &$stored ) {
				return $stored[ $key ] ?? $fallback;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( string $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);

		// forget() also drops the name's verification, so the transient keeps no stale names.
		$this->stored_transients[ TransientsInterface::MAPI_DATA_SOURCES_VERIFIED ] = [
			'accounts/12345/dataSources/999' => time(),
		];

		// forget() clears the entry; the next resolution then discovers rather than verifying a cache hit.
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/new',
							'displayName'              => 'Google for WooCommerce (en/US)',
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
							],
						],
					],
				]
			);

		$this->service->forget_data_source_for( 'en', 'US' );

		$this->assertSame(
			'accounts/12345/dataSources/new',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
		$this->assertSame(
			[ 'product|en|US' => 'accounts/12345/dataSources/new' ],
			$stored[ OptionsInterface::MAPI_DATA_SOURCES ]
		);
		$this->assertSame( [ 'accounts/12345/dataSources/new' ], array_keys( $this->verified_timestamps() ) );
	}

	public function test_forget_promotion_data_source_for_removes_only_the_promotion_entry() {
		$stored = [
			OptionsInterface::MAPI_DATA_SOURCES => [
				'product|en|US'   => 'accounts/12345/dataSources/100',
				'promotion|en|US' => 'accounts/12345/dataSources/300',
			],
		];
		$this->options->method( 'get' )->willReturnCallback(
			function ( string $key, $fallback = false ) use ( &$stored ) {
				return $stored[ $key ] ?? $fallback;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( string $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);

		$this->service->forget_promotion_data_source_for( 'en', 'US' );

		$this->assertSame(
			[ 'product|en|US' => 'accounts/12345/dataSources/100' ],
			$stored[ OptionsInterface::MAPI_DATA_SOURCES ]
		);
	}

	public function test_is_missing_data_source_failure_only_matches_data_source_404s() {
		$this->assertTrue(
			MapiDataSourcesService::is_missing_data_source_failure(
				new MerchantApiException( 404, [ 'error' => [ 'message' => '[dataSource] Data source with id 999 was not found.' ] ], __METHOD__ )
			)
		);
		// A 404 that is not about the data source, and a non-404, are both left alone.
		$this->assertFalse(
			MapiDataSourcesService::is_missing_data_source_failure(
				new MerchantApiException( 404, [ 'error' => [ 'message' => 'The resource was not found.' ] ], __METHOD__ )
			)
		);
		$this->assertFalse(
			MapiDataSourcesService::is_missing_data_source_failure(
				new MerchantApiException( 500, [ 'error' => [ 'message' => 'data source blew up' ] ], __METHOD__ )
			)
		);
		$this->assertFalse( MapiDataSourcesService::is_missing_data_source_failure( null ) );
	}

	public function test_is_channel_mismatch_failure_only_matches_the_channel_mismatch_400() {
		$this->assertTrue(
			MapiDataSourcesService::is_channel_mismatch_failure(
				new MerchantApiException( 400, [ 'error' => [ 'message' => '[dataSource] The provided data source channel does not match product channel.' ] ], __METHOD__ )
			)
		);
		// A 400 about something else, and a non-400, are both left alone.
		$this->assertFalse(
			MapiDataSourcesService::is_channel_mismatch_failure(
				new MerchantApiException( 400, [ 'error' => [ 'message' => 'Invalid price.' ] ], __METHOD__ )
			)
		);
		$this->assertFalse(
			MapiDataSourcesService::is_channel_mismatch_failure(
				new MerchantApiException( 404, [ 'error' => [ 'message' => 'The provided data source channel does not match product channel.' ] ], __METHOD__ )
			)
		);
		$this->assertFalse( MapiDataSourcesService::is_channel_mismatch_failure( null ) );
	}

	public function test_recreate_data_source_for_bypasses_discovery_and_forces_a_fresh_online_source() {
		// A channel-mismatch 400 means the cached/matched source cannot be trusted,
		// but simply forgetting the cache and re-resolving would deterministically re-list and
		// re-adopt the exact same undetectable-as-local-only source again. recreate_data_source_for()
		// skips discovery entirely and forces a fresh API-created source with explicit online
		// destinations, guaranteeing forward progress.
		$stored = [
			OptionsInterface::MAPI_DATA_SOURCES => [ 'product|en|US' => 'accounts/12345/dataSources/500' ],
		];
		$this->options->method( 'get' )->willReturnCallback(
			function ( string $key, $fallback = false ) use ( &$stored ) {
				return $stored[ $key ] ?? $fallback;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( string $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);
		$this->client->expects( $this->never() )->method( 'get' );
		$this->client->expects( $this->once() )
			->method( 'post' )
			->with(
				self::LIST_PATH,
				$this->callback(
					function ( $body ) {
						return 'en' === ( $body['primaryProductDataSource']['contentLanguage'] ?? null )
							&& 'US' === ( $body['primaryProductDataSource']['feedLabel'] ?? null )
							&& ! empty( $body['primaryProductDataSource']['destinations'] );
					}
				)
			)
			->willReturn( [ 'name' => 'accounts/12345/dataSources/700' ] );

		$this->assertSame(
			'accounts/12345/dataSources/700',
			$this->service->recreate_data_source_for( 'en', 'US' )
		);
		$this->assertSame(
			[ 'product|en|US' => 'accounts/12345/dataSources/700' ],
			$stored[ OptionsInterface::MAPI_DATA_SOURCES ]
		);
		$this->assertArrayHasKey( 'product|en|US', $stored[ OptionsInterface::MAPI_RECREATED_DATA_SOURCES ] );
	}

	public function test_recreate_data_source_for_does_not_create_again_within_the_rate_limit_window() {
		// An explicit-destinations source that still mismatches (e.g. some other cause) must not
		// accumulate a fresh duplicate on every batch/sync. Within the rate-limit window,
		// recreate_data_source_for() logs and returns null instead of creating another source.
		$stored = [
			OptionsInterface::MAPI_DATA_SOURCES           => [ 'product|en|US' => 'accounts/12345/dataSources/700' ],
			OptionsInterface::MAPI_RECREATED_DATA_SOURCES => [ 'product|en|US' => time() - 10 ],
		];
		$this->options->method( 'get' )->willReturnCallback(
			function ( string $key, $fallback = false ) use ( &$stored ) {
				return $stored[ $key ] ?? $fallback;
			}
		);
		$this->client->expects( $this->never() )->method( 'post' );
		$this->options->expects( $this->never() )->method( 'update' );

		$logged   = [];
		$callback = static function ( $message ) use ( &$logged ) {
			$logged[] = $message;
		};
		add_action( 'woocommerce_gla_error', $callback );

		$this->assertNull( $this->service->recreate_data_source_for( 'en', 'US' ) );

		remove_action( 'woocommerce_gla_error', $callback );
		$this->assertNotEmpty( $logged );
	}

	public function test_recreate_data_source_for_creates_again_once_the_rate_limit_window_has_passed() {
		$stored = [
			OptionsInterface::MAPI_DATA_SOURCES           => [ 'product|en|US' => 'accounts/12345/dataSources/700' ],
			OptionsInterface::MAPI_RECREATED_DATA_SOURCES => [ 'product|en|US' => time() - ( DAY_IN_SECONDS + 10 ) ],
		];
		$this->options->method( 'get' )->willReturnCallback(
			function ( string $key, $fallback = false ) use ( &$stored ) {
				return $stored[ $key ] ?? $fallback;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( string $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/800' ] );

		$this->assertSame(
			'accounts/12345/dataSources/800',
			$this->service->recreate_data_source_for( 'en', 'US' )
		);
	}

	public function test_recreate_data_source_for_clears_the_rate_limit_mark_when_create_fails() {
		// A failed create must not lock the pair out of recovery for the rest of the window: the
		// mark written before the call is cleared again when create_data_source() throws.
		$stored = [];
		$this->options->method( 'get' )->willReturnCallback(
			function ( string $key, $fallback = false ) use ( &$stored ) {
				return $stored[ $key ] ?? $fallback;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( string $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);
		$call = 0;
		$this->client->method( 'post' )->willReturnCallback(
			function () use ( &$call ) {
				++$call;
				if ( 1 === $call ) {
					throw new MerchantApiException( 500, [], 'post' );
				}
				return [ 'name' => 'accounts/12345/dataSources/800' ];
			}
		);

		try {
			$this->service->recreate_data_source_for( 'en', 'US' );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			$this->assertSame( 500, $exception->get_http_status() );
		}

		$this->assertSame(
			'accounts/12345/dataSources/800',
			$this->service->recreate_data_source_for( 'en', 'US' )
		);
		$this->assertSame( 2, $call );
	}

	public function test_reuses_existing_data_source_matching_language_and_feed() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/100',
							'displayName'              => 'Google for WooCommerce (en/US)',
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
							],
						],
					],
				]
			);
		// Already the plugin's own source: adopted without a rename.
		$this->client->expects( $this->never() )->method( 'patch' );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'product|en|US' => 'accounts/12345/dataSources/100' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/100',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_adopts_and_renames_a_foreign_primary_source() {
		// GOOWOO-805: a pre-existing primary source (e.g. the legacy "Content API" one) is adopted
		// and renamed in place, not duplicated into a new source, so its products keep their place
		// and get re-attributed to the Merchant API.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					[
						'name'                     => 'accounts/12345/dataSources/100',
						'displayName'              => 'Content API',
						'primaryProductDataSource' => [
							'contentLanguage' => 'en',
							'feedLabel'       => 'US',
						],
					],
				],
			]
		);
		$this->client->expects( $this->never() )->method( 'post' );
		$this->client->expects( $this->once() )
			->method( 'patch' )
			->with(
				self::LIST_PATH . '/100?updateMask=displayName',
				[ 'displayName' => 'Google for WooCommerce (en/US)' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/100',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_still_returns_the_source_when_the_rename_fails() {
		// GOOWOO-805 follow-up: a failed rename (e.g. transient MAPI error) must not fail the
		// sync — the pre-existing source is still usable, only its label update is skipped.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					[
						'name'                     => 'accounts/12345/dataSources/100',
						'displayName'              => 'Content API',
						'primaryProductDataSource' => [
							'contentLanguage' => 'en',
							'feedLabel'       => 'US',
						],
					],
				],
			]
		);
		$this->client->method( 'patch' )->willThrowException(
			new MerchantApiException( 500, [], 'patch' )
		);
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'product|en|US' => 'accounts/12345/dataSources/100' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/100',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_skips_existing_sources_with_different_language_or_feed() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					[
						'name'                     => 'accounts/12345/dataSources/100',
						'displayName'              => 'Other market',
						'primaryProductDataSource' => [
							'contentLanguage' => 'fr',
							'feedLabel'       => 'CA',
						],
					],
					[
						'name'        => 'accounts/12345/dataSources/200',
						'displayName' => 'Some File Feed',
						'fileInput'   => [],
					],
				],
			]
		);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->with(
				self::LIST_PATH,
				$this->callback(
					function ( $body ) {
						return 'Google for WooCommerce (en/US)' === $body['displayName']
							&& 'en' === $body['primaryProductDataSource']['contentLanguage']
							&& 'US' === $body['primaryProductDataSource']['feedLabel']
							&& ! isset( $body['fileInput'] );
					}
				)
			)
			->willReturn( [ 'name' => 'accounts/12345/dataSources/777' ] );

		$this->assertSame(
			'accounts/12345/dataSources/777',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_creates_new_source_when_none_match() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/777' ] );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'product|fr|CA' => 'accounts/12345/dataSources/777' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/777',
			$this->service->ensure_data_source_for( 'fr', 'CA' )
		);
	}

	public function test_prefers_an_exact_match_over_a_catch_all_source() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					[
						'name'                     => 'accounts/12345/dataSources/100',
						'displayName'              => 'Catch-all',
						'primaryProductDataSource' => [],
					],
					[
						'name'                     => 'accounts/12345/dataSources/200',
						'displayName'              => 'Google for WooCommerce (en/US)',
						'primaryProductDataSource' => [
							'contentLanguage' => 'en',
							'feedLabel'       => 'US',
						],
					],
				],
			]
		);
		$this->client->expects( $this->never() )->method( 'post' );

		$this->assertSame(
			'accounts/12345/dataSources/200',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	/**
	 * GOOWOO-1349: Google lists a source created with `he` as `iw`, and one created with `nb` as `no`.
	 *
	 * @dataProvider relabelled_languages
	 *
	 * @param string $language   Language the plugin creates the source with.
	 * @param string $relabelled Language Google lists it with.
	 */
	public function test_reuses_its_own_source_when_google_relabelled_the_language( string $language, string $relabelled ) {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					[
						'name'                     => 'accounts/12345/dataSources/100',
						'displayName'              => 'Catch-all',
						'primaryProductDataSource' => [],
					],
					$this->product_source( '200', "Google for WooCommerce ($language/US)", $relabelled, 'US' ),
					$this->product_source( '300', "Google for WooCommerce ($language/IL)", $relabelled, 'IL' ),
				],
			]
		);
		$this->client->expects( $this->never() )->method( 'post' );
		$this->client->expects( $this->never() )->method( 'patch' );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ "product|$language|IL" => 'accounts/12345/dataSources/300' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/300',
			$this->service->ensure_data_source_for( $language, 'IL' )
		);
	}

	public function relabelled_languages(): array {
		return [
			'Hebrew'           => [ 'he', 'iw' ],
			'Norwegian Bokmal' => [ 'nb', 'no' ],
		];
	}

	/**
	 * @dataProvider duplicate_hebrew_sources
	 *
	 * @param array $sources Source IDs and display names, in the order Google lists them.
	 */
	public function test_prefers_the_relabelled_source_with_the_plugins_he_name( array $sources ) {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => array_map(
					function ( $id, $display_name ) {
						return $this->product_source( (string) $id, $display_name, 'iw', 'IL' );
					},
					array_keys( $sources ),
					$sources
				),
			]
		);
		$this->client->expects( $this->never() )->method( 'post' );
		$this->client->expects( $this->never() )->method( 'patch' );

		$this->assertSame(
			'accounts/12345/dataSources/200',
			$this->service->ensure_data_source_for( 'he', 'IL' )
		);
	}

	public function duplicate_hebrew_sources(): array {
		$iw = 'Google for WooCommerce (iw/IL)';
		$he = 'Google for WooCommerce (he/IL)';

		return [
			'he name listed last'  => [
				[
					100 => $iw,
					200 => $he,
				],
			],
			'he name listed first' => [
				[
					200 => $he,
					100 => $iw,
				],
			],
		];
	}

	public function test_skips_an_unusable_relabelled_source() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					array_merge( $this->product_source( '100', 'File feed', 'iw', 'IL' ), [ 'fileInput' => [ 'fileInputType' => 'UPLOAD' ] ] ),
				],
			]
		);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/777' ] );

		$this->assertSame(
			'accounts/12345/dataSources/777',
			$this->service->ensure_data_source_for( 'he', 'IL' )
		);
	}

	/**
	 * A product data source, as Google lists it.
	 *
	 * @param string $id
	 * @param string $display_name
	 * @param string $content_language
	 * @param string $feed_label
	 *
	 * @return array
	 */
	private function product_source( string $id, string $display_name, string $content_language, string $feed_label ): array {
		return [
			'name'                     => 'accounts/12345/dataSources/' . $id,
			'displayName'              => $display_name,
			'primaryProductDataSource' => [
				'contentLanguage' => $content_language,
				'feedLabel'       => $feed_label,
			],
		];
	}

	public function test_adopts_a_catch_all_source_without_renaming_it_when_no_exact_match() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					[
						'name'                     => 'accounts/12345/dataSources/100',
						'displayName'              => 'Other market',
						'primaryProductDataSource' => [
							'contentLanguage' => 'fr',
							'feedLabel'       => 'CA',
						],
					],
					[
						'name'                     => 'accounts/12345/dataSources/200',
						'displayName'              => 'Catch-all',
						'primaryProductDataSource' => [],
					],
				],
			]
		);
		$this->client->expects( $this->never() )->method( 'post' );
		$this->client->expects( $this->never() )->method( 'patch' );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'product|sr|DZ' => 'accounts/12345/dataSources/200' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/200',
			$this->service->ensure_data_source_for( 'sr', 'DZ' )
		);
	}

	public function test_skips_an_unusable_catch_all_source() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					[
						'name'                     => 'accounts/12345/dataSources/100',
						'displayName'              => 'Catch-all file feed',
						'input'                    => 'FILE',
						'primaryProductDataSource' => [],
					],
				],
			]
		);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/777' ] );

		$this->assertSame(
			'accounts/12345/dataSources/777',
			$this->service->ensure_data_source_for( 'sr', 'DZ' )
		);
	}

	public function test_promotion_lookup_never_adopts_a_catch_all_source() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					[
						'name'                     => 'accounts/12345/dataSources/100',
						'primaryProductDataSource' => [],
					],
					[
						'name'                => 'accounts/12345/dataSources/200',
						'promotionDataSource' => [],
					],
				],
			]
		);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/888' ] );

		$this->assertSame(
			'accounts/12345/dataSources/888',
			$this->service->ensure_promotion_data_source_for( 'sr', 'DZ' )
		);
	}

	public function test_preserves_other_market_cache_entries_when_resolving_a_new_market() {
		$this->options->method( 'get' )->willReturn(
			[ 'product|en|US' => 'accounts/12345/dataSources/100' ]
		);
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );
		$this->client->method( 'post' )->willReturn(
			[ 'name' => 'accounts/12345/dataSources/200' ]
		);
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[
					'product|en|US' => 'accounts/12345/dataSources/100',
					'product|fr|CA' => 'accounts/12345/dataSources/200',
				]
			);

		$this->assertSame(
			'accounts/12345/dataSources/200',
			$this->service->ensure_data_source_for( 'fr', 'CA' )
		);
	}

	public function test_finds_matching_data_source_on_a_later_page() {
		$this->options->method( 'get' )->willReturn( [] );

		$this->client->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->withConsecutive(
				[ self::LIST_PATH ],
				[ self::LIST_PATH . '?pageToken=page-2' ]
			)
			->willReturnOnConsecutiveCalls(
				[
					'dataSources'   => [
						[
							'name'                     => 'accounts/12345/dataSources/100',
							'primaryProductDataSource' => [
								'contentLanguage' => 'fr',
								'feedLabel'       => 'CA',
							],
						],
					],
					'nextPageToken' => 'page-2',
				],
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/200',
							'displayName'              => 'Google for WooCommerce (en/US)',
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
							],
						],
					],
				]
			);

		// A match on a later page must be reused, never duplicated.
		$this->client->expects( $this->never() )->method( 'post' );

		$this->assertSame(
			'accounts/12345/dataSources/200',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_returns_cached_promotion_data_source_after_verifying_it_exists() {
		$this->options->method( 'get' )->willReturn(
			[
				'promotion|en|US' => 'accounts/12345/dataSources/300',
			]
		);
		// The shared verification runs for promotion sources too.
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( 'datasources/v1/accounts/12345/dataSources/300' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/300' ] );
		$this->client->expects( $this->never() )->method( 'post' );

		$this->assertSame(
			'accounts/12345/dataSources/300',
			$this->service->ensure_promotion_data_source_for( 'en', 'US' )
		);
	}

	public function test_reuses_existing_promotion_data_source_matching_language_and_country() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                => 'accounts/12345/dataSources/300',
							'displayName'         => 'Google for WooCommerce (en/US)',
							'promotionDataSource' => [
								'contentLanguage' => 'en',
								'targetCountry'   => 'US',
							],
						],
					],
				]
			);
		// Already the plugin's own source: adopted without a rename.
		$this->client->expects( $this->never() )->method( 'patch' );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'promotion|en|US' => 'accounts/12345/dataSources/300' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/300',
			$this->service->ensure_promotion_data_source_for( 'en', 'US' )
		);
	}

	public function test_adopts_and_renames_a_foreign_promotion_source() {
		// GOOWOO-805: a pre-existing promotion source that is not the plugin's own is adopted and
		// renamed in place, mirroring the product-source behavior.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					[
						'name'                => 'accounts/12345/dataSources/300',
						'displayName'         => 'Content API promotions',
						'promotionDataSource' => [
							'contentLanguage' => 'en',
							'targetCountry'   => 'US',
						],
					],
				],
			]
		);
		$this->client->expects( $this->never() )->method( 'post' );
		$this->client->expects( $this->once() )
			->method( 'patch' )
			->with(
				self::LIST_PATH . '/300?updateMask=displayName',
				[ 'displayName' => 'Google for WooCommerce (en/US)' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/300',
			$this->service->ensure_promotion_data_source_for( 'en', 'US' )
		);
	}

	public function test_promotion_lookup_ignores_product_data_sources() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn(
			[
				'dataSources' => [
					[
						'name'                     => 'accounts/12345/dataSources/100',
						'primaryProductDataSource' => [
							'contentLanguage' => 'en',
							'feedLabel'       => 'US',
						],
					],
				],
			]
		);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->with(
				self::LIST_PATH,
				$this->callback(
					function ( $body ) {
						return 'Google for WooCommerce (en/US)' === $body['displayName']
							&& 'en' === $body['promotionDataSource']['contentLanguage']
							&& 'US' === $body['promotionDataSource']['targetCountry']
							&& ! isset( $body['primaryProductDataSource'] );
					}
				)
			)
			->willReturn( [ 'name' => 'accounts/12345/dataSources/888' ] );

		$this->assertSame(
			'accounts/12345/dataSources/888',
			$this->service->ensure_promotion_data_source_for( 'en', 'US' )
		);
	}

	public function test_creates_new_promotion_data_source_when_none_match() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/888' ] );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'promotion|fr|CA' => 'accounts/12345/dataSources/888' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/888',
			$this->service->ensure_promotion_data_source_for( 'fr', 'CA' )
		);
	}

	public function test_drops_cached_promotion_data_source_when_its_verification_404s() {
		$this->options->method( 'get' )->willReturnMap(
			[
				[ OptionsInterface::MAPI_DATA_SOURCES, [], [ 'promotion|en|US' => 'accounts/12345/dataSources/300' ] ],
				[ OptionsInterface::MAPI_FAILED_DATA_SOURCES, [], [] ],
			]
		);
		// The shared verification runs for promotion sources too, and a 404 falls through to a list.
		$this->client->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->withConsecutive(
				[ 'datasources/v1/accounts/12345/dataSources/300' ],
				[ self::LIST_PATH ]
			)
			->willReturnOnConsecutiveCalls(
				$this->throwException( new MerchantApiException( 404, [ 'error' => [ 'message' => 'Promotion data source 300 was not found.' ] ], 'get' ) ),
				[ 'dataSources' => [] ]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/777' ] );
		// The stale entry is cleared, then the re-resolved name is written back.
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->withConsecutive(
				[ OptionsInterface::MAPI_DATA_SOURCES, [] ],
				[ OptionsInterface::MAPI_DATA_SOURCES, [ 'promotion|en|US' => 'accounts/12345/dataSources/777' ] ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/777',
			$this->service->ensure_promotion_data_source_for( 'en', 'US' )
		);
	}

	public function test_ignores_file_input_data_sources_when_matching_product_sources() {
		// A pre-existing legacy file-feed data source matching the
		// (language, country) pair is skipped in favor of a new API-created source
		// rather than being adopted, since MAPI item inserts are rejected with a 400
		// ("API data sources cannot have a fileInput field set") on a file-input source.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/500',
							'displayName'              => 'Legacy file feed (en/US)',
							'fileInput'                => [ 'latestUploadedSource' => [] ] ,
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/600' ] );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'product|en|US' => 'accounts/12345/dataSources/600' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/600',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_ignores_a_non_api_source_with_no_file_input_field() {
		// A source whose `input` is `UI` (or `AUTOFEED`) is also rejected with
		// "the data source must have an API input type", but carries no `fileInput` field at all.
		// Checking `input` directly (not just falling back to fileInput) catches this too.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/505',
							'displayName'              => 'Added via Merchant Center UI (en/US)',
							'input'                    => 'UI',
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/605' ] );

		$this->assertSame(
			'accounts/12345/dataSources/605',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_drops_cached_file_input_product_data_source_and_re_resolves() {
		// Recovery side: a cache entry pointing to a file-input source
		// — the bug scenario, where a pre-store-upgrade file feed had been cached as the
		// plugin's own product source — is replaced with a fresh API-created source
		// rather than being trusted, so the first write no longer 400s.
		$this->options->method( 'get' )->willReturnMap(
			[
				[ OptionsInterface::MAPI_DATA_SOURCES, [], [ 'product|en|US' => 'accounts/12345/dataSources/500' ] ],
				[ OptionsInterface::MAPI_FAILED_DATA_SOURCES, [], [] ],
			]
		);
		// The cache-hit check queries the stale entry by name; the source is still on the
		// account with fileInput set, so the entry is evicted and a new API source is created
		// instead of adopting the file source (which would 400 on the next insert).
		$this->client->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->withConsecutive(
				[ 'datasources/v1/accounts/12345/dataSources/500' ],
				[ self::LIST_PATH ]
			)
			->willReturnOnConsecutiveCalls(
				[
					'name'                     => 'accounts/12345/dataSources/500',
					'displayName'              => 'Legacy file feed (en/US)',
					'fileInput'                => [
						'latestUploadedSource' => [],
					],
					'primaryProductDataSource' => [
						'contentLanguage' => 'en',
						'feedLabel'       => 'US',
					],
				],
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/500',
							'displayName'              => 'Legacy file feed (en/US)',
							'fileInput'                => [
								'latestUploadedSource' => [],
							],
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/600' ] );
		// The stale entry is cleared, then the re-resolved name is written back.
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->withConsecutive(
				[ OptionsInterface::MAPI_DATA_SOURCES, [] ],
				[ OptionsInterface::MAPI_DATA_SOURCES, [ 'product|en|US' => 'accounts/12345/dataSources/600' ] ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/600',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
		// The unusable source was reachable but must not be trusted for the verify window; only the new one is.
		$this->assertSame( [ 'accounts/12345/dataSources/600' ], array_keys( $this->verified_timestamps() ) );
	}

	public function test_ignores_file_input_data_sources_when_matching_promotion_sources() {
		// A legacy file-feed data source matching the promotion
		// (language, country) pair must not be adopted, since promotion inserts are rejected
		// with a 400 ("API data sources cannot have a fileInput field set") on a file-input source.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                => 'accounts/12345/dataSources/550',
							'displayName'         => 'Legacy promo file feed (en/US)',
							'fileInput'           => [
								'latestUploadedSource' => [],
							],
							'promotionDataSource' => [
								'contentLanguage' => 'en',
								'targetCountry'   => 'US',
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/650' ] );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'promotion|en|US' => 'accounts/12345/dataSources/650' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/650',
			$this->service->ensure_promotion_data_source_for( 'en', 'US' )
		);
	}

	public function test_drops_cached_file_input_promotion_data_source_and_re_resolves() {
		// Recovery side, for the promotion path: a cache entry pointing
		// to a file-input source is replaced with a fresh API-created promotion source.
		$this->options->method( 'get' )->willReturnMap(
			[
				[ OptionsInterface::MAPI_DATA_SOURCES, [], [ 'promotion|en|US' => 'accounts/12345/dataSources/550' ] ],
				[ OptionsInterface::MAPI_FAILED_DATA_SOURCES, [], [] ],
			]
		);
		// The cache-hit check queries the stale entry by name; the source is still on the
		// account with fileInput set, so the entry is evicted and a new API source is created
		// instead of adopting the file source.
		$this->client->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->withConsecutive(
				[ 'datasources/v1/accounts/12345/dataSources/550' ],
				[ self::LIST_PATH ]
			)
			->willReturnOnConsecutiveCalls(
				[
					'name'                => 'accounts/12345/dataSources/550',
					'displayName'         => 'Legacy promo file feed (en/US)',
					'fileInput'           => [
						'latestUploadedSource' => [],
					],
					'promotionDataSource' => [
						'contentLanguage' => 'en',
						'targetCountry'   => 'US',
					],
				],
				[
					'dataSources' => [
						[
							'name'                => 'accounts/12345/dataSources/550',
							'displayName'         => 'Legacy promo file feed (en/US)',
							'fileInput'           => [
								'latestUploadedSource' => [],
							],
							'promotionDataSource' => [
								'contentLanguage' => 'en',
								'targetCountry'   => 'US',
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/650' ] );
		// The stale entry is cleared, then the re-resolved name is written back.
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->withConsecutive(
				[ OptionsInterface::MAPI_DATA_SOURCES, [] ],
				[ OptionsInterface::MAPI_DATA_SOURCES, [ 'promotion|en|US' => 'accounts/12345/dataSources/650' ] ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/650',
			$this->service->ensure_promotion_data_source_for( 'en', 'US' )
		);
	}

	public function test_keeps_cached_source_with_an_explicit_api_input_type() {
		// Regression check: a source with input explicitly set to 'API' must still be trusted,
		// not caught by the (now input-aware) non-API-source check.
		$this->options->method( 'get' )->willReturn(
			[ 'product|en|US' => 'accounts/12345/dataSources/901' ]
		);
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( 'datasources/v1/accounts/12345/dataSources/901' )
			->willReturn(
				[
					'name'                     => 'accounts/12345/dataSources/901',
					'displayName'              => 'Google for WooCommerce (en/US)',
					'input'                    => 'API',
					'primaryProductDataSource' => [
						'contentLanguage' => 'en',
						'feedLabel'       => 'US',
					],
				]
			);
		$this->client->expects( $this->never() )->method( 'post' );

		$this->assertSame(
			'accounts/12345/dataSources/901',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_keeps_cached_source_which_has_no_file_input() {
		// A cached source without fileInput is trusted as-is: the file-input skip must not
		// regress the standard cache-hit path (no rename, no re-creation — it was already
		// settled when it was first discovered/adopted).
		$this->options->method( 'get' )->willReturn(
			[ 'product|en|US' => 'accounts/12345/dataSources/900' ]
		);
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( 'datasources/v1/accounts/12345/dataSources/900' )
			->willReturn(
				[
					'name'                     => 'accounts/12345/dataSources/900',
					'displayName'              => 'Google for WooCommerce (en/US)',
					'primaryProductDataSource' => [
						'contentLanguage' => 'en',
						'feedLabel'       => 'US',
					],
				]
			);
		$this->client->expects( $this->never() )->method( 'patch' );
		$this->client->expects( $this->never() )->method( 'post' );

		$this->assertSame(
			'accounts/12345/dataSources/900',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_ignores_local_channel_data_sources_when_matching_product_sources() {
		// A pre-existing data source whose destinations are all local (e.g. Google
		// inferred LOCAL_PRODUCTS at creation because the account has local inventory) is skipped
		// in favor of a new API-created source, since MAPI item inserts into it are rejected with
		// a 400 ("The provided data source channel does not match product channel").
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/500',
							'displayName'              => 'Google for WooCommerce (en/US)',
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
								'destinations'    => [
									[
										'destination' => 'LOCAL_INVENTORY_ADS',
										'state'       => 'ENABLED',
									],
									[
										'destination' => 'FREE_LOCAL_LISTINGS',
										'state'       => 'ENABLED',
									],
								],
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/600' ] );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'product|en|US' => 'accounts/12345/dataSources/600' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/600',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_ignores_a_local_source_carrying_an_unrecognised_destination() {
		// Local-only detection takes an enabled destination as proof of
		// online capability only when it is one Google is known to serve online products
		// through. A destination outside both lists (here a hypothetical future one) is no
		// evidence either way, so a source that is otherwise all-local is still skipped.
		// Reading "not local" as "online" would re-adopt the source and kill sync again.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/500',
							'displayName'              => 'Google for WooCommerce (en/US)',
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
								'destinations'    => [
									[
										'destination' => 'LOCAL_INVENTORY_ADS',
										'state'       => 'ENABLED',
									],
									[
										'destination' => 'FREE_LOCAL_LISTINGS',
										'state'       => 'ENABLED',
									],
									[
										'destination' => 'SOME_FUTURE_SURFACE',
										'state'       => 'ENABLED',
									],
								],
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/600' ] );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'product|en|US' => 'accounts/12345/dataSources/600' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/600',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_adopts_a_source_whose_online_destination_is_one_the_plugin_never_requests() {
		// The flip side: a merchant-configured source may reach online shoppers through a
		// destination the plugin would never ask for when creating one of its own. That is still
		// positive evidence of online capability, so the source is adopted rather than skipped.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/500',
							'displayName'              => 'Google for WooCommerce (en/US)',
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
								'destinations'    => [
									[
										'destination' => 'FREE_LOCAL_LISTINGS',
										'state'       => 'ENABLED',
									],
									[
										'destination' => 'YOUTUBE_SHOPPING',
										'state'       => 'ENABLED',
									],
								],
							],
						],
					],
				]
			);
		$this->client->expects( $this->never() )->method( 'post' );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[ 'product|en|US' => 'accounts/12345/dataSources/500' ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/500',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_ignores_legacy_local_data_sources_when_matching_product_sources() {
		// A data source flagged legacyLocal (Google's own "products of this data
		// source are only targeting local destinations" marker) is skipped even without an
		// explicit destinations list, since it is unusable for online item inserts either way.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/510',
							'displayName'              => 'Local Feed Partnership',
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
								'legacyLocal'     => true,
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/610' ] );

		$this->assertSame(
			'accounts/12345/dataSources/610',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_ignores_a_source_that_is_both_file_input_and_local_only() {
		// is_unusable_data_source() composes the non-API-source check and the local-only check
		// with OR. This locks in that
		// the composition still skips a source exhibiting both properties at once, so a future
		// change to either sub-check can't silently stop covering this combination.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturn(
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/520',
							'displayName'              => 'Legacy local file feed (en/US)',
							'fileInput'                => [ 'latestUploadedSource' => [] ],
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
								'legacyLocal'     => true,
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/620' ] );

		$this->assertSame(
			'accounts/12345/dataSources/620',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_drops_cached_local_channel_product_data_source_and_re_resolves() {
		// Recovery side: a cache entry pointing to a data source that turns out to
		// be local-only is replaced with a fresh API-created source rather than trusted, so the
		// first write no longer 400s on a channel mismatch.
		$this->options->method( 'get' )->willReturnMap(
			[
				[ OptionsInterface::MAPI_DATA_SOURCES, [], [ 'product|en|US' => 'accounts/12345/dataSources/500' ] ],
				[ OptionsInterface::MAPI_FAILED_DATA_SOURCES, [], [] ],
			]
		);
		$this->client->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->withConsecutive(
				[ 'datasources/v1/accounts/12345/dataSources/500' ],
				[ self::LIST_PATH ]
			)
			->willReturnOnConsecutiveCalls(
				[
					'name'                     => 'accounts/12345/dataSources/500',
					'displayName'              => 'Google for WooCommerce (en/US)',
					'primaryProductDataSource' => [
						'contentLanguage' => 'en',
						'feedLabel'       => 'US',
						'destinations'    => [
							[
								'destination' => 'LOCAL_INVENTORY_ADS',
								'state'       => 'ENABLED',
							],
						],
					],
				],
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/500',
							'displayName'              => 'Google for WooCommerce (en/US)',
							'primaryProductDataSource' => [
								'contentLanguage' => 'en',
								'feedLabel'       => 'US',
								'destinations'    => [
									[
										'destination' => 'LOCAL_INVENTORY_ADS',
										'state'       => 'ENABLED',
									],
								],
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/600' ] );
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->withConsecutive(
				[ OptionsInterface::MAPI_DATA_SOURCES, [] ],
				[ OptionsInterface::MAPI_DATA_SOURCES, [ 'product|en|US' => 'accounts/12345/dataSources/600' ] ]
			);

		$this->assertSame(
			'accounts/12345/dataSources/600',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_creates_new_product_data_source_with_online_destinations_only() {
		// Without an explicit destinations list, Google may infer local-only
		// destinations at creation time on an account with local inventory. Explicitly requesting
		// only the online destinations prevents that inheritance.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );
		$this->client->expects( $this->once() )
			->method( 'post' )
			->with(
				self::LIST_PATH,
				$this->callback(
					function ( $body ) {
						return [
							[
								'destination' => 'SHOPPING_ADS',
								'state'       => 'ENABLED',
							],
							[
								'destination' => 'FREE_LISTINGS',
								'state'       => 'ENABLED',
							],
						] === ( $body['primaryProductDataSource']['destinations'] ?? null );
					}
				)
			)
			->willReturn( [ 'name' => 'accounts/12345/dataSources/700' ] );

		$this->assertSame(
			'accounts/12345/dataSources/700',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_creates_product_data_source_with_shopping_ads_only_when_free_listings_is_rejected() {
		// An account that can't use free listings rejects the FREE_LISTINGS destination (reported
		// by Google under its internal name ORGANIC_EXPERIENCES) and creates nothing. Retrying
		// with the online destination it does accept keeps product sync working.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );

		$requested = [];
		$this->client->expects( $this->exactly( 2 ) )
			->method( 'post' )
			->willReturnCallback(
				function ( $path, $body ) use ( &$requested ) {
					$requested[] = array_column( $body['primaryProductDataSource']['destinations'], 'destination' );
					if ( 1 === count( $requested ) ) {
						throw $this->invalid_destinations_exception();
					}
					return [ 'name' => 'accounts/12345/dataSources/720' ];
				}
			);

		$logged   = [];
		$callback = static function ( $message ) use ( &$logged ) {
			$logged[] = $message;
		};
		add_action( 'woocommerce_gla_error', $callback );

		$this->assertSame(
			'accounts/12345/dataSources/720',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);

		remove_action( 'woocommerce_gla_error', $callback );
		$this->assertSame( [ [ 'SHOPPING_ADS', 'FREE_LISTINGS' ], [ 'SHOPPING_ADS' ] ], $requested );
		$this->assertCount( 1, $logged );
		$this->assertStringContainsString( 'retrying with [SHOPPING_ADS]', $logged[0] );
	}

	public function test_throws_without_a_no_destinations_attempt_when_every_online_destination_is_rejected() {
		// A create without destinations is what produced local-only sources, and an account that
		// rejects even SHOPPING_ADS would likely get one, so the error surfaces instead.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );

		$requested = [];
		$this->client->expects( $this->exactly( 2 ) )
			->method( 'post' )
			->willReturnCallback(
				function ( $path, $body ) use ( &$requested ) {
					$requested[] = array_column( $body['primaryProductDataSource']['destinations'], 'destination' );
					throw $this->invalid_destinations_exception(
						2 === count( $requested ) ? 'SHOPPING_ADS' : 'ORGANIC_EXPERIENCES'
					);
				}
			);

		$logged   = [];
		$callback = static function ( $message ) use ( &$logged ) {
			$logged[] = $message;
		};
		add_action( 'woocommerce_gla_error', $callback );

		try {
			$this->service->ensure_data_source_for( 'en', 'US' );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			$this->assertSame( 400, $exception->get_http_status() );
		} finally {
			remove_action( 'woocommerce_gla_error', $callback );
		}

		$this->assertSame( [ [ 'SHOPPING_ADS', 'FREE_LISTINGS' ], [ 'SHOPPING_ADS' ] ], $requested );
		$this->assertCount( 3, $logged );
		$this->assertStringContainsString(
			'rejected every destination list tried for data source en|US ([SHOPPING_ADS, FREE_LISTINGS], [SHOPPING_ADS])',
			$logged[1]
		);
		// The final rejection is a non-retryable 4xx, so the pair also cools down.
		$this->assertStringContainsString( 'Data source product|en|US could not be created', $logged[2] );
	}

	public function test_rethrows_a_different_error_from_the_fallback_create_without_retrying_again() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );

		$call = 0;
		$this->client->expects( $this->exactly( 2 ) )
			->method( 'post' )
			->willReturnCallback(
				function () use ( &$call ) {
					++$call;
					if ( 1 === $call ) {
						throw $this->invalid_destinations_exception();
					}
					throw new MerchantApiException( 500, [], 'post' );
				}
			);

		try {
			$this->service->ensure_data_source_for( 'en', 'US' );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			$this->assertSame( 500, $exception->get_http_status() );
		}
	}

	public function test_does_not_retry_product_data_source_creation_for_other_errors() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willThrowException(
				new MerchantApiException( 400, [ 'error' => [ 'message' => '[displayName] Invalid display name.' ] ], 'post' )
			);

		$this->expectException( MerchantApiException::class );

		$this->service->ensure_data_source_for( 'en', 'US' );
	}

	public function test_does_not_retry_for_a_400_that_mentions_destinations_outside_the_destinations_field() {
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willThrowException(
				new MerchantApiException( 400, [ 'error' => [ 'message' => '[primaryProductDataSource.feedLabel] Feed label is not valid for the requested destinations.' ] ], 'post' )
			);

		$this->expectException( MerchantApiException::class );

		$this->service->ensure_data_source_for( 'en', 'US' );
	}

	public function test_recreate_data_source_for_falls_back_to_shopping_ads_when_free_listings_is_rejected() {
		$stored = [];
		$this->options->method( 'get' )->willReturnCallback(
			function ( string $key, $fallback = false ) use ( &$stored ) {
				return $stored[ $key ] ?? $fallback;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( string $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);

		$requested = [];
		$this->client->expects( $this->exactly( 2 ) )
			->method( 'post' )
			->willReturnCallback(
				function ( $path, $body ) use ( &$requested ) {
					$requested[] = array_column( $body['primaryProductDataSource']['destinations'], 'destination' );
					if ( 1 === count( $requested ) ) {
						throw $this->invalid_destinations_exception();
					}
					return [ 'name' => 'accounts/12345/dataSources/740' ];
				}
			);

		$this->assertSame(
			'accounts/12345/dataSources/740',
			$this->service->recreate_data_source_for( 'en', 'US' )
		);
		$this->assertSame( [ [ 'SHOPPING_ADS', 'FREE_LISTINGS' ], [ 'SHOPPING_ADS' ] ], $requested );
		$this->assertSame(
			[ 'product|en|US' => 'accounts/12345/dataSources/740' ],
			$stored[ OptionsInterface::MAPI_DATA_SOURCES ]
		);
	}

	public function test_creates_new_promotion_data_source_without_destinations_field() {
		// PromotionDataSource has no destinations field in the Merchant API; sending one would be
		// an invalid request, so promotion creation must never include it.
		$this->options->method( 'get' )->willReturn( [] );
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );
		$this->client->expects( $this->once() )
			->method( 'post' )
			->with(
				self::LIST_PATH,
				$this->callback(
					function ( $body ) {
						return ! isset( $body['promotionDataSource']['destinations'] );
					}
				)
			)
			->willReturn( [ 'name' => 'accounts/12345/dataSources/710' ] );

		$this->assertSame(
			'accounts/12345/dataSources/710',
			$this->service->ensure_promotion_data_source_for( 'en', 'US' )
		);
	}

	public function test_keeps_cached_name_when_verification_returns_a_non_404_error() {
		// The "only a 404 proves absence" contract on verify_cached_source() must hold even with
		// the composed unusable-source check now sitting next to the exception handling: a
		// transient error (auth, 5xx) must not evict a cached name that might otherwise be usable.
		$this->options->method( 'get' )->willReturn(
			[
				'product|en|US' => 'accounts/12345/dataSources/999',
			]
		);
		$this->client->expects( $this->once() )
			->method( 'get' )
			->with( 'datasources/v1/accounts/12345/dataSources/999' )
			->willThrowException( new MerchantApiException( 500, [], 'get' ) );
		$this->client->expects( $this->never() )->method( 'post' );
		$this->options->expects( $this->never() )->method( 'update' );

		$this->assertSame(
			'accounts/12345/dataSources/999',
			$this->service->ensure_data_source_for( 'en', 'US' )
		);
	}

	public function test_promotion_and_product_caches_do_not_collide() {
		// A product data source is cached under 'product|en|US'; resolving a promotion for the
		// same language/country must use a distinct key and never return the product source.
		$this->options->method( 'get' )->willReturn(
			[ 'product|en|US' => 'accounts/12345/dataSources/100' ]
		);
		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );
		$this->client->method( 'post' )->willReturn(
			[ 'name' => 'accounts/12345/dataSources/300' ]
		);
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::MAPI_DATA_SOURCES,
				[
					'product|en|US'   => 'accounts/12345/dataSources/100',
					'promotion|en|US' => 'accounts/12345/dataSources/300',
				]
			);

		$this->assertSame(
			'accounts/12345/dataSources/300',
			$this->service->ensure_promotion_data_source_for( 'en', 'US' )
		);
	}

	public function test_adopts_the_conflicting_source_when_create_fails_with_failed_precondition() {
		$stored = [];
		$this->use_stored_options( $stored );

		// The first listing finds nothing; after the rejected create, the second finds the source.
		$this->client->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->with( self::LIST_PATH )
			->willReturnOnConsecutiveCalls(
				[ 'dataSources' => [] ],
				[
					'dataSources' => [
						[
							'name'                     => 'accounts/12345/dataSources/100',
							'displayName'              => 'Google for WooCommerce (sr/DZ)',
							'primaryProductDataSource' => [
								'contentLanguage' => 'sr',
								'feedLabel'       => 'DZ',
							],
						],
					],
				]
			);
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willThrowException( $this->failed_precondition_exception() );

		$logged = $this->capture_errors();

		$this->assertSame(
			'accounts/12345/dataSources/100',
			$this->service->ensure_data_source_for( 'sr', 'DZ' )
		);
		$this->assertSame( 'accounts/12345/dataSources/100', $stored[ OptionsInterface::MAPI_DATA_SOURCES ]['product|sr|DZ'] );
		$this->assertArrayNotHasKey( OptionsInterface::MAPI_FAILED_DATA_SOURCES, $stored );
		$this->assertSame( [], $logged->getArrayCopy() );
	}

	public function test_stores_and_logs_a_rejected_create_when_the_second_listing_finds_nothing() {
		$stored = [];
		$this->use_stored_options( $stored );

		$this->client->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->willReturn( [ 'dataSources' => [] ] );
		$this->client->method( 'post' )->willThrowException( $this->failed_precondition_exception() );

		$logged = $this->capture_errors();

		try {
			$this->service->ensure_data_source_for( 'sr', 'DZ' );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			$this->assertSame( 400, $exception->get_http_status() );
		}

		$failed = $stored[ OptionsInterface::MAPI_FAILED_DATA_SOURCES ]['product|sr|DZ'];
		$this->assertSame( 400, $failed['status'] );
		$this->assertSame( 'FAILED_PRECONDITION', $failed['body']['error']['status'] );
		$this->assertCount( 1, $logged );
		$this->assertStringContainsString( 'product|sr|DZ', $logged[0] );
		$this->assertStringContainsString( 'INVALID_STATE_PRIMARY_DATA_SOURCE_UPDATE', $logged[0] );
	}

	public function test_fails_from_the_stored_rejection_without_calling_the_api_within_the_cooldown() {
		$stored = [
			OptionsInterface::MAPI_FAILED_DATA_SOURCES => [
				'product|sr|DZ' => [
					'time'   => time() - 10,
					'status' => 400,
					'body'   => $this->failed_precondition_exception()->get_response_body(),
				],
			],
		];
		$this->use_stored_options( $stored );

		$this->client->expects( $this->never() )->method( 'get' );
		$this->client->expects( $this->never() )->method( 'post' );

		try {
			$this->service->ensure_data_source_for( 'sr', 'DZ' );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			$this->assertSame( 400, $exception->get_http_status() );
			$this->assertStringContainsString( 'INVALID_STATE_PRIMARY_DATA_SOURCE_UPDATE', $exception->getMessage() );
		}
	}

	public function test_retries_the_create_and_clears_the_stored_rejection_once_the_cooldown_has_passed() {
		$stored = [
			OptionsInterface::MAPI_FAILED_DATA_SOURCES => [
				'product|sr|DZ' => [
					'time'   => time() - ( DAY_IN_SECONDS + 10 ),
					'status' => 400,
					'body'   => [],
				],
				'product|ka|GE' => [
					'time'   => time() - 10,
					'status' => 400,
					'body'   => [],
				],
			],
		];
		$this->use_stored_options( $stored );

		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );
		$this->client->expects( $this->once() )
			->method( 'post' )
			->willReturn( [ 'name' => 'accounts/12345/dataSources/777' ] );

		$this->assertSame(
			'accounts/12345/dataSources/777',
			$this->service->ensure_data_source_for( 'sr', 'DZ' )
		);
		$this->assertSame( [ 'product|ka|GE' ], array_keys( $stored[ OptionsInterface::MAPI_FAILED_DATA_SOURCES ] ) );
	}

	/**
	 * @dataProvider transient_create_failures
	 *
	 * @param int $status The HTTP status of the rejected create.
	 */
	public function test_does_not_store_a_transient_create_failure( int $status ) {
		$stored = [];
		$this->use_stored_options( $stored );

		$this->client->method( 'get' )->willReturn( [ 'dataSources' => [] ] );
		$this->client->method( 'post' )->willThrowException( new MerchantApiException( $status, [], 'post' ) );

		$logged = $this->capture_errors();

		try {
			$this->service->ensure_data_source_for( 'sr', 'DZ' );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			$this->assertSame( $status, $exception->get_http_status() );
		}

		$this->assertArrayNotHasKey( OptionsInterface::MAPI_FAILED_DATA_SOURCES, $stored );
		$this->assertSame( [], $logged->getArrayCopy() );
	}

	public function transient_create_failures(): array {
		return [
			'rate limited' => [ 429 ],
			'server error' => [ 500 ],
		];
	}

	/**
	 * Back the options mock with an array, so writes are visible to later reads.
	 *
	 * @param array $stored Option values keyed by option name.
	 */
	private function use_stored_options( array &$stored ): void {
		$this->options->method( 'get' )->willReturnCallback(
			function ( string $key, $fallback = false ) use ( &$stored ) {
				return $stored[ $key ] ?? $fallback;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( string $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);
	}

	/**
	 * Collect woocommerce_gla_error messages fired for the rest of the test.
	 *
	 * @return \ArrayObject The logged messages.
	 */
	private function capture_errors(): \ArrayObject {
		$logged = new \ArrayObject();
		add_action(
			'woocommerce_gla_error',
			static function ( $message ) use ( $logged ) {
				$logged[] = $message;
			}
		);

		return $logged;
	}

	private function failed_precondition_exception(): MerchantApiException {
		return new MerchantApiException(
			400,
			[
				'error' => [
					'code'    => 400,
					'message' => 'INVALID_STATE_PRIMARY_DATA_SOURCE_UPDATE',
					'status'  => 'FAILED_PRECONDITION',
				],
			],
			'post'
		);
	}

	/**
	 * The rejection Google returns when a data source requests a destination the account can't
	 * use. The ORGANIC_EXPERIENCES form is the one reported by merchants; other destination names
	 * follow the same shape.
	 *
	 * @param string $destination The destination Google names as invalid.
	 *
	 * @return MerchantApiException
	 */
	private function invalid_destinations_exception( string $destination = 'ORGANIC_EXPERIENCES' ): MerchantApiException {
		return new MerchantApiException(
			400,
			[ 'error' => [ 'message' => "[primaryProductDataSource.destinations] Destinations of the data source are invalid: {$destination}." ] ],
			'post'
		);
	}
}
