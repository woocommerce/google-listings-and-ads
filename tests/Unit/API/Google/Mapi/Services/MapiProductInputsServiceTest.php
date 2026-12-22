<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google\Mapi\Services;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiException;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Models\ProductInput;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Models\ProductInputPatch;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiDataSourcesService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiProductInputsService;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\ConnectException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Promise\Create;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class MapiProductInputsServiceTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google\Mapi\Services
 */
class MapiProductInputsServiceTest extends UnitTest {

	protected const MERCHANT_ID = 12345;
	protected const DS_EN_US    = 'accounts/12345/dataSources/777';
	protected const DS_FR_CA    = 'accounts/12345/dataSources/888';
	protected const DS_NB_NO    = 'accounts/12345/dataSources/601';
	protected const DS_NO_NO    = 'accounts/12345/dataSources/602';
	protected const DS_HE_IL    = 'accounts/12345/dataSources/701';
	protected const DS_IW_IL    = 'accounts/12345/dataSources/702';

	/** @var MockObject|MerchantApiClient */
	protected $client;

	/** @var MockObject|MapiDataSourcesService */
	protected $data_sources;

	/** @var MockObject|OptionsInterface */
	protected $options;

	/** @var MapiProductInputsService */
	protected $service;

	/** @var string[] Paths requested through record_deletes(), in order. */
	protected $delete_paths = [];

	public function setUp(): void {
		parent::setUp();

		$this->client       = $this->createMock( MerchantApiClient::class );
		$this->data_sources = $this->createMock( MapiDataSourcesService::class );
		$this->data_sources->method( 'ensure_data_source_for' )
			->willReturnCallback(
				function ( string $language, string $feed ) {
					if ( 'en' === $language && 'US' === $feed ) {
						return self::DS_EN_US;
					}
					if ( 'fr' === $language && 'CA' === $feed ) {
						return self::DS_FR_CA;
					}
					return 'accounts/12345/dataSources/unknown';
				}
			);

		$this->options = $this->createMock( OptionsInterface::class );
		$this->options->method( 'get_merchant_id' )->willReturn( self::MERCHANT_ID );

		$this->service = new MapiProductInputsService( $this->client, $this->data_sources );
		$this->service->set_options_object( $this->options );
	}

	protected function expected_path( string $data_source ): string {
		return 'products/v1/accounts/12345/productInputs:insert?dataSource=' . rawurlencode( $data_source );
	}

	protected function expected_patch_path( ProductInput $input, array $mask, string $data_source ): string {
		return sprintf(
			'products/v1/accounts/12345/productInputs/%s~%s~%s?dataSource=%s&updateMask=%s',
			$input->get_content_language(),
			$input->get_feed_label(),
			rawurlencode( $input->get_offer_id() ),
			rawurlencode( $data_source ),
			rawurlencode( implode( ',', $mask ) )
		);
	}

	protected function expected_delete_path( ProductInput $input, string $data_source ): string {
		return sprintf(
			'products/v1/accounts/12345/productInputs/%s~%s~%s?dataSource=%s',
			$input->get_content_language(),
			$input->get_feed_label(),
			rawurlencode( $input->get_offer_id() ),
			rawurlencode( $data_source )
		);
	}

	protected function make_input( string $offer_id = 'sku42', string $language = 'en', string $feed = 'US' ): ProductInput {
		return new ProductInput( $offer_id, $language, $feed, [ 'title' => 'Test' ] );
	}

	public function test_insert_resolves_data_source_from_input_and_posts() {
		$input = $this->make_input();

		$this->client->expects( $this->once() )
			->method( 'post' )
			->with( $this->expected_path( self::DS_EN_US ), $input->to_array() )
			->willReturn(
				[
					'name'    => 'accounts/12345/productInputs/online~en~US~sku42',
					'offerId' => 'sku42',
				]
			);

		$result = $this->service->insert( $input );

		$this->assertInstanceOf( ProductInput::class, $result );
		$this->assertSame( 'accounts/12345/productInputs/online~en~US~sku42', $result->get_name() );
		$this->assertSame( 'sku42', $result->get_offer_id() );
	}

	public function test_insert_logs_the_payload_via_debug_message() {
		// The Merchant API push must be logged so syncs can be verified/troubleshot.
		$input = $this->make_input();
		$this->client->method( 'post' )->willReturn(
			[
				'name'    => 'accounts/12345/productInputs/online~en~US~sku42',
				'offerId' => 'sku42',
			]
		);

		$messages = [];
		$callback = static function ( $message ) use ( &$messages ) {
			$messages[] = $message;
		};
		add_action( 'woocommerce_gla_debug_message', $callback );

		$this->service->insert( $input );

		remove_action( 'woocommerce_gla_debug_message', $callback );

		$logged = implode( "\n", $messages );
		$this->assertStringContainsString( 'productInputs.insert sku42', $logged );
		$this->assertStringContainsString( '"title":"Test"', $logged );
	}

	public function test_insert_routes_different_market_to_a_different_data_source() {
		$input = $this->make_input( 'sku42', 'fr', 'CA' );

		$this->client->expects( $this->once() )
			->method( 'post' )
			->with( $this->expected_path( self::DS_FR_CA ), $input->to_array() )
			->willReturn(
				[
					'name'    => 'accounts/12345/productInputs/online~fr~CA~sku42',
					'offerId' => 'sku42',
				]
			);

		$this->service->insert( $input );
	}

	public function test_insert_propagates_merchant_api_exception() {
		$this->client->method( 'post' )
			->willThrowException( new MerchantApiException( 400, [], __METHOD__ ) );

		$this->expectException( MerchantApiException::class );

		$this->service->insert( $this->make_input() );
	}

	public function test_insert_many_keys_successes_and_failures_by_index() {
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) {
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$offer_id = $sub['body']['offerId'];
						if ( 'bad' === $offer_id ) {
							$results[ $index ] = [
								'status' => 500,
								'body'   => [],
							];
						} else {
							$results[ $index ] = [
								'status' => 200,
								'body'   => [
									'name'    => 'accounts/12345/productInputs/' . $offer_id,
									'offerId' => $offer_id,
								],
							];
						}
					}

					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many(
			[
				$this->make_input( 'good1' ),
				$this->make_input( 'bad' ),
				$this->make_input( 'good2' ),
			]
		);

		$this->assertCount( 2, $result['successes'] );
		$this->assertCount( 1, $result['failures'] );
		$this->assertArrayHasKey( 0, $result['successes'] );
		$this->assertArrayHasKey( 2, $result['successes'] );
		$this->assertArrayHasKey( 1, $result['failures'] );
		$this->assertInstanceOf( ProductInput::class, $result['successes'][0] );
		$this->assertInstanceOf( MerchantApiException::class, $result['failures'][1] );
		$this->assertSame( 'good1', $result['successes'][0]->get_offer_id() );
	}

	public function test_insert_many_routes_each_input_to_its_own_data_source() {
		$paths_seen = [];

		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$paths_seen ) {
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$offer_id                = $sub['body']['offerId'];
						$paths_seen[ $offer_id ] = $sub['path'];
						$results[ $index ]       = [
							'status' => 200,
							'body'   => [
								'name'    => 'accounts/12345/productInputs/' . $offer_id,
								'offerId' => $offer_id,
							],
						];
					}

					return Create::promiseFor( $results );
				}
			);

		$this->service->insert_many(
			[
				$this->make_input( 'us_sku', 'en', 'US' ),
				$this->make_input( 'ca_sku', 'fr', 'CA' ),
			]
		);

		$this->assertSame( $this->expected_path( self::DS_EN_US ), $paths_seen['us_sku'] );
		$this->assertSame( $this->expected_path( self::DS_FR_CA ), $paths_seen['ca_sku'] );
	}

	public function test_insert_many_marks_missing_batch_subresponses_as_failures() {
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) {
					// Simulate the parser yielding no sub-response for 'bad'.
					$results = [];
					foreach ( $requests as $index => $sub ) {
						if ( 'bad' === $sub['body']['offerId'] ) {
							continue;
						}
						$results[ $index ] = [
							'status' => 200,
							'body'   => [ 'offerId' => $sub['body']['offerId'] ],
						];
					}

					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many(
			[
				$this->make_input( 'good1' ),
				$this->make_input( 'bad' ),
				$this->make_input( 'good2' ),
			]
		);

		$this->assertCount( 2, $result['successes'] );
		$this->assertCount( 1, $result['failures'] );
		$this->assertArrayHasKey( 1, $result['failures'] );
		// A missing sub-response is a retryable failure (>= 500), never a silent no-op.
		$this->assertGreaterThanOrEqual( 500, $result['failures'][1]->get_http_status() );
	}

	public function test_insert_many_marks_all_inputs_failed_when_the_batch_request_rejects() {
		$this->client->method( 'batch_async' )
			->willReturn( Create::rejectionFor( new MerchantApiException( 503, [], __METHOD__ ) ) );

		$result = $this->service->insert_many(
			[
				$this->make_input( 'a' ),
				$this->make_input( 'b' ),
				$this->make_input( 'c' ),
			]
		);

		$this->assertCount( 0, $result['successes'] );
		$this->assertCount( 3, $result['failures'] );
		$this->assertInstanceOf( MerchantApiException::class, $result['failures'][0] );
		$this->assertSame( 503, $result['failures'][0]->get_http_status() );
	}

	public function test_default_batch_size_is_100() {
		$method = new \ReflectionMethod( MapiProductInputsService::class, 'get_batch_size' );
		$method->setAccessible( true );

		$this->assertSame( 100, $method->invoke( $this->service ) );
	}

	public function test_insert_many_chunks_into_multiple_batches_and_keys_by_original_index() {
		add_filter(
			'woocommerce_gla_mapi_batch_size',
			function () {
				return 2;
			}
		);

		$batch_calls = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$batch_calls ) {
					++$batch_calls;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = [
							'status' => 200,
							'body'   => [ 'offerId' => $sub['body']['offerId'] ],
						];
					}

					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many(
			[
				$this->make_input( 's0' ),
				$this->make_input( 's1' ),
				$this->make_input( 's2' ),
				$this->make_input( 's3' ),
				$this->make_input( 's4' ),
			]
		);
		remove_all_filters( 'woocommerce_gla_mapi_batch_size' );

		// 5 inputs at batch_size 2 => 3 batches (2 + 2 + 1), demuxed back to the original indices.
		$this->assertSame( 3, $batch_calls );
		$this->assertCount( 5, $result['successes'] );
		foreach ( range( 0, 4 ) as $i ) {
			$this->assertArrayHasKey( $i, $result['successes'] );
			$this->assertSame( "s{$i}", $result['successes'][ $i ]->get_offer_id() );
		}
	}

	public function test_delete_many_ignores_a_subresponse_for_an_unrequested_id() {
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) {
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = [
							'status' => 200,
							'body'   => [],
						];
					}
					// A stray sub-response for an id that was never requested.
					$results[999] = [
						'status' => 200,
						'body'   => [],
					];

					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->delete_many( [ $this->make_input( 'a' ) ] );

		// The typed delete callback must not receive a null input: the stray id is ignored.
		$this->assertCount( 1, $result['successes'] );
		$this->assertArrayNotHasKey( 999, $result['successes'] );
	}

	public function test_patch_resolves_data_source_and_builds_correct_path() {
		$input = $this->make_input();
		$mask  = [ 'productAttributes.title' ];

		$this->client->expects( $this->once() )
			->method( 'patch' )
			->with( $this->expected_patch_path( $input, $mask, self::DS_EN_US ), $input->to_array() )
			->willReturn(
				[
					'name'    => 'accounts/12345/productInputs/en~US~sku42',
					'offerId' => 'sku42',
				]
			);

		$result = $this->service->patch( new ProductInputPatch( $input, $mask ) );

		$this->assertInstanceOf( ProductInput::class, $result );
		$this->assertSame( 'sku42', $result->get_offer_id() );
	}

	public function test_patch_routes_different_market_to_a_different_data_source() {
		$input = $this->make_input( 'sku42', 'fr', 'CA' );
		$mask  = [ 'productAttributes.title' ];

		$this->client->expects( $this->once() )
			->method( 'patch' )
			->with( $this->expected_patch_path( $input, $mask, self::DS_FR_CA ), $input->to_array() )
			->willReturn( [ 'offerId' => 'sku42' ] );

		$this->service->patch( new ProductInputPatch( $input, $mask ) );
	}

	public function test_patch_throws_on_empty_update_mask_without_http_call() {
		$this->client->expects( $this->never() )->method( 'patch' );
		$this->data_sources->expects( $this->never() )->method( 'ensure_data_source_for' );

		$this->expectException( \InvalidArgumentException::class );

		$this->service->patch( new ProductInputPatch( $this->make_input(), [] ) );
	}

	public function test_patch_propagates_merchant_api_exception() {
		$this->client->method( 'patch' )
			->willThrowException( new MerchantApiException( 404, [], __METHOD__ ) );

		$this->expectException( MerchantApiException::class );

		$this->service->patch( new ProductInputPatch( $this->make_input(), [ 'productAttributes.title' ] ) );
	}

	public function test_patch_many_keys_successes_and_failures_by_index() {
		$this->client->method( 'request_async' )
			->willReturnCallback(
				function ( string $method, string $path, array $body ) {
					if ( 'bad' === $body['offerId'] ) {
						return Create::rejectionFor( new MerchantApiException( 500, [], __METHOD__ ) );
					}

					return Create::promiseFor(
						[
							'name'    => 'accounts/12345/productInputs/' . $body['offerId'],
							'offerId' => $body['offerId'],
						]
					);
				}
			);

		$mask   = [ 'productAttributes.title' ];
		$result = $this->service->patch_many(
			[
				new ProductInputPatch( $this->make_input( 'good1' ), $mask ),
				new ProductInputPatch( $this->make_input( 'bad' ), $mask ),
				new ProductInputPatch( $this->make_input( 'good2' ), $mask ),
			]
		);

		$this->assertCount( 2, $result['successes'] );
		$this->assertCount( 1, $result['failures'] );
		$this->assertArrayHasKey( 0, $result['successes'] );
		$this->assertArrayHasKey( 2, $result['successes'] );
		$this->assertArrayHasKey( 1, $result['failures'] );
		$this->assertInstanceOf( MerchantApiException::class, $result['failures'][1] );
	}

	public function test_patch_many_routes_each_input_to_its_own_data_source() {
		$paths_seen = [];

		$this->client->method( 'request_async' )
			->willReturnCallback(
				function ( string $method, string $path, array $body ) use ( &$paths_seen ) {
					$paths_seen[ $body['offerId'] ] = [ $method, $path ];

					return Create::promiseFor( [ 'offerId' => $body['offerId'] ] );
				}
			);

		$mask     = [ 'productAttributes.title' ];
		$us_input = $this->make_input( 'us_sku', 'en', 'US' );
		$ca_input = $this->make_input( 'ca_sku', 'fr', 'CA' );

		$this->service->patch_many(
			[
				new ProductInputPatch( $us_input, $mask ),
				new ProductInputPatch( $ca_input, $mask ),
			]
		);

		$this->assertSame( 'PATCH', $paths_seen['us_sku'][0] );
		$this->assertSame( $this->expected_patch_path( $us_input, $mask, self::DS_EN_US ), $paths_seen['us_sku'][1] );
		$this->assertSame( $this->expected_patch_path( $ca_input, $mask, self::DS_FR_CA ), $paths_seen['ca_sku'][1] );
	}

	public function test_patch_many_throws_on_empty_update_mask_without_http_call() {
		$this->client->expects( $this->never() )->method( 'request_async' );

		$this->expectException( \InvalidArgumentException::class );

		$this->service->patch_many(
			[
				new ProductInputPatch( $this->make_input( 'good' ), [ 'productAttributes.title' ] ),
				new ProductInputPatch( $this->make_input( 'bad' ), [] ),
			]
		);
	}

	public function test_delete_resolves_data_source_and_calls_expected_path() {
		$input = $this->make_input();

		$this->client->expects( $this->once() )
			->method( 'delete' )
			->with( $this->expected_delete_path( $input, self::DS_EN_US ) )
			->willReturn( [] );

		$this->service->delete( $input );
	}

	public function test_delete_routes_different_market_to_a_different_data_source() {
		$input = $this->make_input( 'sku42', 'fr', 'CA' );

		$this->client->expects( $this->once() )
			->method( 'delete' )
			->with( $this->expected_delete_path( $input, self::DS_FR_CA ) )
			->willReturn( [] );

		$this->service->delete( $input );
	}

	public function test_delete_propagates_merchant_api_exception() {
		$this->client->method( 'delete' )
			->willThrowException( new MerchantApiException( 404, [], __METHOD__ ) );

		$this->expectException( MerchantApiException::class );

		$this->service->delete( $this->make_input() );
	}

	public function test_delete_many_keys_successes_and_failures_by_index() {
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) {
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = false !== strpos( $sub['path'], 'bad' )
							? [
								'status' => 404,
								'body'   => [],
							]
							: [
								'status' => 200,
								'body'   => [],
							];
					}

					return Create::promiseFor( $results );
				}
			);

		$inputs = [
			$this->make_input( 'good1' ),
			$this->make_input( 'bad' ),
			$this->make_input( 'good2' ),
		];

		$result = $this->service->delete_many( $inputs );

		$this->assertCount( 2, $result['successes'] );
		$this->assertCount( 1, $result['failures'] );
		$this->assertArrayHasKey( 0, $result['successes'] );
		$this->assertArrayHasKey( 2, $result['successes'] );
		$this->assertArrayHasKey( 1, $result['failures'] );
		$this->assertInstanceOf( MerchantApiException::class, $result['failures'][1] );
	}

	public function test_delete_many_routes_each_input_to_its_own_data_source() {
		$paths_seen = [];

		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$paths_seen ) {
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$paths_seen[]      = [ $sub['method'], $sub['path'] ];
						$results[ $index ] = [
							'status' => 200,
							'body'   => [],
						];
					}

					return Create::promiseFor( $results );
				}
			);

		$us_input = $this->make_input( 'us_sku', 'en', 'US' );
		$ca_input = $this->make_input( 'ca_sku', 'fr', 'CA' );

		$this->service->delete_many( [ $us_input, $ca_input ] );

		$this->assertSame( 'DELETE', $paths_seen[0][0] );
		$this->assertSame( $this->expected_delete_path( $us_input, self::DS_EN_US ), $paths_seen[0][1] );
		$this->assertSame( $this->expected_delete_path( $ca_input, self::DS_FR_CA ), $paths_seen[1][1] );
	}

	/**
	 * A "data source not found" 404, as run_in_batches records it. The real rejection names the
	 * data source, not the product, so this takes no offer id.
	 *
	 * @return array
	 */
	protected function data_source_404(): array {
		return [
			'status' => 404,
			'body'   => [ 'error' => [ 'message' => '[dataSource] Data source with id 999 was not found.' ] ],
		];
	}

	/**
	 * A channel-mismatch 400, as run_in_batches records it: the resolved data source cannot
	 * accept online product writes.
	 *
	 * @return array
	 */
	protected function channel_mismatch_400(): array {
		return [
			'status' => 400,
			'body'   => [ 'error' => [ 'message' => '[dataSource] The provided data source channel does not match product channel.' ] ],
		];
	}

	/**
	 * A successful insert sub-response for the given offer id.
	 *
	 * @param string $offer_id
	 *
	 * @return array
	 */
	protected function insert_ok( string $offer_id ): array {
		return [
			'status' => 200,
			'body'   => [
				'name'    => 'accounts/12345/productInputs/' . $offer_id,
				'offerId' => $offer_id,
			],
		];
	}

	public function test_insert_many_retries_after_data_source_re_resolution() {
		$forgotten = [];
		$this->data_sources->expects( $this->once() )
			->method( 'forget_data_source_for' )
			->with( 'en', 'US' )
			->willReturnCallback(
				function ( string $language, string $feed ) use ( &$forgotten ) {
					$forgotten[] = $language . '|' . $feed;
				}
			);

		$call = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$call ) {
					++$call;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						// First pass: the data source 404s. Retry pass: it succeeds.
						$results[ $index ] = 1 === $call
							? $this->data_source_404()
							: $this->insert_ok( $sub['body']['offerId'] );
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many( [ $this->make_input( 'sku42', 'en', 'US' ) ] );

		$this->assertSame( 2, $call, 'One retry round only.' );
		$this->assertSame( [ 'en|US' ], $forgotten );
		$this->assertCount( 1, $result['successes'] );
		$this->assertCount( 0, $result['failures'] );
		$this->assertSame( 'sku42', $result['successes'][0]->get_offer_id() );
	}

	public function test_insert_many_retry_that_fails_again_is_returned_as_failure() {
		$this->data_sources->expects( $this->once() )->method( 'forget_data_source_for' );

		$call = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$call ) {
					++$call;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = $this->data_source_404();
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many( [ $this->make_input( 'sku42', 'en', 'US' ) ] );

		$this->assertSame( 2, $call, 'Exactly one retry, then it stays failed.' );
		$this->assertCount( 0, $result['successes'] );
		$this->assertCount( 1, $result['failures'] );
		$this->assertInstanceOf( MerchantApiException::class, $result['failures'][0] );
	}

	public function test_insert_many_does_not_retry_non_404_failures() {
		$this->data_sources->expects( $this->never() )->method( 'forget_data_source_for' );

		$call = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$call ) {
					++$call;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = [
							'status' => 500,
							'body'   => [ 'error' => [ 'message' => 'Internal error' ] ],
						];
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many( [ $this->make_input( 'sku42', 'en', 'US' ) ] );

		$this->assertSame( 1, $call, 'A 500 is not a data source problem, so no retry.' );
		$this->assertCount( 1, $result['failures'] );
	}

	public function test_insert_many_does_not_retry_404_not_mentioning_data_source() {
		$this->data_sources->expects( $this->never() )->method( 'forget_data_source_for' );

		$call = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$call ) {
					++$call;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = [
							'status' => 404,
							'body'   => [ 'error' => [ 'message' => 'Some other resource was not found.' ] ],
						];
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many( [ $this->make_input( 'sku42', 'en', 'US' ) ] );

		$this->assertSame( 1, $call, 'A 404 that is not about the data source is not retried.' );
		$this->assertCount( 1, $result['failures'] );
	}

	public function test_insert_many_keeps_original_failure_when_re_resolution_throws() {
		$this->data_sources->method( 'forget_data_source_for' );
		// The upfront resolution succeeds so the batch runs and 404s; the retry re-resolution then
		// fails, so the input keeps its original failure and is not retried.
		$resolve_calls = 0;
		$this->data_sources->method( 'ensure_data_source_for' )
			->willReturnCallback(
				function () use ( &$resolve_calls ) {
					if ( 0 === $resolve_calls++ ) {
						return self::DS_EN_US;
					}
					throw new MerchantApiException( 500, [ 'error' => [ 'message' => 'list failed' ] ], 'test' );
				}
			);

		$call = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$call ) {
					++$call;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = $this->data_source_404();
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many( [ $this->make_input( 'sku42', 'en', 'US' ) ] );

		$this->assertSame( 1, $call, 'A failed re-resolution means no retry batch.' );
		$this->assertCount( 1, $result['failures'] );
		$this->assertSame( 404, $result['failures'][0]->get_http_status() );
	}

	public function test_insert_many_retries_after_channel_mismatch_by_recreating_the_data_source() {
		// A channel-mismatch 400 means the resolved source can't be trusted, but
		// unlike a 404 it can't be fixed by forgetting the cache and re-resolving (the same
		// undetectable-as-local-only source would just be found again) — recreate_data_source_for()
		// forces a fresh source instead.
		$this->data_sources->expects( $this->never() )->method( 'forget_data_source_for' );
		$this->data_sources->expects( $this->once() )
			->method( 'recreate_data_source_for' )
			->with( 'en', 'US' )
			->willReturn( 'accounts/12345/dataSources/999' );

		$call = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$call ) {
					++$call;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						// First pass: channel mismatch. Retry pass: it succeeds.
						$results[ $index ] = 1 === $call
							? $this->channel_mismatch_400()
							: $this->insert_ok( $sub['body']['offerId'] );
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many( [ $this->make_input( 'sku42', 'en', 'US' ) ] );

		$this->assertSame( 2, $call, 'One retry round only.' );
		$this->assertCount( 1, $result['successes'] );
		$this->assertCount( 0, $result['failures'] );
		$this->assertSame( 'sku42', $result['successes'][0]->get_offer_id() );
	}

	public function test_insert_many_does_not_retry_when_recreate_is_rate_limited() {
		// When recreate_data_source_for() is rate-limited it returns null (no source was
		// created), so there is nothing to retry against: the batch must not be resent, and the
		// original channel-mismatch failure must stand.
		$this->data_sources->expects( $this->once() )
			->method( 'recreate_data_source_for' )
			->with( 'en', 'US' )
			->willReturn( null );

		$call = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$call ) {
					++$call;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = $this->channel_mismatch_400();
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many( [ $this->make_input( 'sku42', 'en', 'US' ) ] );

		$this->assertSame( 1, $call, 'Rate-limited recovery means no retry batch is sent.' );
		$this->assertCount( 0, $result['successes'] );
		$this->assertCount( 1, $result['failures'] );
		$this->assertSame( 400, $result['failures'][0]->get_http_status() );
	}

	public function test_insert_many_retry_that_fails_again_after_recreate_is_returned_as_failure() {
		$this->data_sources->expects( $this->once() )
			->method( 'recreate_data_source_for' )
			->willReturn( 'accounts/12345/dataSources/999' );

		$call = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$call ) {
					++$call;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = $this->channel_mismatch_400();
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many( [ $this->make_input( 'sku42', 'en', 'US' ) ] );

		$this->assertSame( 2, $call, 'Exactly one retry, then it stays failed.' );
		$this->assertCount( 0, $result['successes'] );
		$this->assertCount( 1, $result['failures'] );
	}

	public function test_insert_many_keeps_original_failure_when_recreate_throws() {
		$this->data_sources->expects( $this->once() )
			->method( 'recreate_data_source_for' )
			->willThrowException( new MerchantApiException( 500, [ 'error' => [ 'message' => 'create failed' ] ], 'test' ) );

		$call = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$call ) {
					++$call;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = $this->channel_mismatch_400();
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many( [ $this->make_input( 'sku42', 'en', 'US' ) ] );

		$this->assertSame( 1, $call, 'A failed recreate means no retry batch.' );
		$this->assertCount( 1, $result['failures'] );
		$this->assertSame( 400, $result['failures'][0]->get_http_status() );
	}

	public function test_insert_many_recovers_both_failure_kinds_independently_for_the_same_pair() {
		// A 404 and a channel-mismatch failure for the SAME (language, feed) pair in one batch
		// must each trigger their own recovery — the per-pair recovery cache must not let
		// whichever failure is seen first decide the recovery for the other kind too.
		$this->data_sources->expects( $this->once() )->method( 'forget_data_source_for' )->with( 'en', 'US' );
		$this->data_sources->expects( $this->once() )
			->method( 'recreate_data_source_for' )
			->with( 'en', 'US' )
			->willReturn( 'accounts/12345/dataSources/999' );

		$call = 0;
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$call ) {
					++$call;
					$results = [];
					foreach ( $requests as $index => $sub ) {
						if ( 1 === $call ) {
							// First pass: one input 404s, the other hits a channel mismatch.
							$results[ $index ] = 0 === $index ? $this->data_source_404() : $this->channel_mismatch_400();
						} else {
							$results[ $index ] = $this->insert_ok( $sub['body']['offerId'] );
						}
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $this->service->insert_many(
			[
				$this->make_input( 'sku1', 'en', 'US' ),
				$this->make_input( 'sku2', 'en', 'US' ),
			]
		);

		$this->assertSame( 2, $call, 'One retry round only.' );
		$this->assertCount( 2, $result['successes'] );
		$this->assertCount( 0, $result['failures'] );
	}

	public function test_insert_many_fails_only_the_inputs_of_a_pair_whose_data_source_is_rejected() {
		$service = $this->service_with_rejected_pair();

		$requested = [];
		$this->client->expects( $this->once() )
			->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$requested ) {
					$requested = array_keys( $requests );
					$results   = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = $this->insert_ok( $sub['body']['offerId'] );
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $service->insert_many( $this->mixed_inputs() );

		$this->assertSame( [ 0, 2 ], $requested );
		$this->assert_only_rejected_pair_failed( $result );
	}

	public function test_patch_many_fails_only_the_inputs_of_a_pair_whose_data_source_is_rejected() {
		$service = $this->service_with_rejected_pair();

		$this->client->expects( $this->exactly( 2 ) )
			->method( 'request_async' )
			->willReturnCallback(
				function ( string $method, string $path, array $body ) {
					return Create::promiseFor( $this->insert_ok( $body['offerId'] ) );
				}
			);

		$mask    = [ 'productAttributes.title' ];
		$patches = array_map(
			static function ( ProductInput $input ) use ( $mask ): ProductInputPatch {
				return new ProductInputPatch( $input, $mask );
			},
			$this->mixed_inputs()
		);

		$this->assert_only_rejected_pair_failed( $service->patch_many( $patches ) );
	}

	public function test_delete_many_fails_only_the_inputs_of_a_pair_whose_data_source_is_rejected() {
		$service = $this->service_with_rejected_pair();

		$requested = [];
		$this->client->expects( $this->once() )
			->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$requested ) {
					$requested = array_keys( $requests );
					$results   = [];
					foreach ( $requests as $index => $sub ) {
						$results[ $index ] = [
							'status' => 200,
							'body'   => [],
						];
					}
					return Create::promiseFor( $results );
				}
			);

		$result = $service->delete_many( $this->mixed_inputs() );

		$this->assertSame( [ 0, 2 ], $requested );
		$this->assert_only_rejected_pair_failed( $result );
	}

	/**
	 * A service whose data source resolution rejects the sr/DZ pair, and expects each of the two
	 * pairs in mixed_inputs() to be resolved exactly once.
	 *
	 * @return MapiProductInputsService
	 */
	protected function service_with_rejected_pair(): MapiProductInputsService {
		$data_sources = $this->createMock( MapiDataSourcesService::class );
		$data_sources->expects( $this->exactly( 2 ) )
			->method( 'ensure_data_source_for' )
			->willReturnCallback(
				function ( string $language, string $feed ) {
					if ( 'sr' === $language && 'DZ' === $feed ) {
						throw new MerchantApiException( 400, [ 'error' => [ 'message' => 'INVALID_STATE_PRIMARY_DATA_SOURCE_UPDATE' ] ], 'post' );
					}
					return self::DS_EN_US;
				}
			);

		$service = new MapiProductInputsService( $this->client, $data_sources );
		$service->set_options_object( $this->options );

		return $service;
	}

	/**
	 * @return ProductInput[] en/US inputs at indexes 0 and 2, sr/DZ inputs at indexes 1 and 3.
	 */
	protected function mixed_inputs(): array {
		return [
			$this->make_input( 'us1', 'en', 'US' ),
			$this->make_input( 'dz1', 'sr', 'DZ' ),
			$this->make_input( 'us2', 'en', 'US' ),
			$this->make_input( 'dz2', 'sr', 'DZ' ),
		];
	}

	/**
	 * @param array $result The batch result for mixed_inputs().
	 */
	protected function assert_only_rejected_pair_failed( array $result ): void {
		$this->assertSame( [ 0, 2 ], array_keys( $result['successes'] ) );
		$this->assertEqualsCanonicalizing( [ 1, 3 ], array_keys( $result['failures'] ) );
		$this->assertSame( 400, $result['failures'][1]->get_http_status() );
		$this->assertSame( 400, $result['failures'][3]->get_http_status() );
	}

	public function test_delete_many_deletes_a_no_id_from_the_cached_nb_source() {
		$service = $this->service_with_cached_sources( [ 'nb|NO' => self::DS_NB_NO ], 0 );
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_deletes( [ 200 ] );

		$result = $service->delete_many( [ $input ] );

		$this->assertSame( [ $this->expected_delete_path( $input, self::DS_NB_NO ) ], $this->delete_paths );
		$this->assertSame( [ 0 ], array_keys( $result['successes'] ) );
		$this->assertSame( [], $result['failures'] );
	}

	public function test_delete_many_prefers_the_nb_source_over_a_cached_no_source() {
		// An empty `no` source, e.g. one an earlier delete resolved for the stored language.
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NO_NO,
			],
			0
		);
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_deletes( [ 200 ] );

		$service->delete_many( [ $input ] );

		$this->assertSame( [ $this->expected_delete_path( $input, self::DS_NB_NO ) ], $this->delete_paths );
	}

	public function test_delete_many_uses_the_no_source_when_no_nb_source_is_cached() {
		// A store inserting as `no` (e.g. WPML's Bokmal code) only has the `no` source cached.
		$service = $this->service_with_cached_sources( [ 'no|NO' => self::DS_NO_NO ], 1 );
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_deletes( [ 200 ] );

		$result = $service->delete_many( [ $input ] );

		$this->assertSame( [ $this->expected_delete_path( $input, self::DS_NO_NO ) ], $this->delete_paths );
		$this->assertSame( [ 0 ], array_keys( $result['successes'] ) );
	}

	public function test_delete_many_keeps_an_nb_ids_own_source() {
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NO_NO,
			],
			1
		);
		$input   = $this->make_input( 'gla_1', 'nb', 'NO' );

		$this->record_deletes( [ 200 ] );

		$service->delete_many( [ $input ] );

		$this->assertSame( [ $this->expected_delete_path( $input, self::DS_NB_NO ) ], $this->delete_paths );
	}

	public function test_delete_many_resolves_the_stored_language_when_neither_source_is_cached() {
		$service = $this->service_with_cached_sources( [], 1 );
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_deletes( [ 200 ] );

		$service->delete_many( [ $input ] );

		$this->assertSame( [ $this->expected_delete_path( $input, 'accounts/12345/dataSources/created' ) ], $this->delete_paths );
	}

	public function test_delete_deletes_a_no_id_from_the_cached_nb_source() {
		$service = $this->service_with_cached_sources( [ 'nb|NO' => self::DS_NB_NO ], 0 );
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->client->expects( $this->once() )
			->method( 'delete' )
			->with( $this->expected_delete_path( $input, self::DS_NB_NO ) );

		$service->delete( $input );
	}

	public function test_delete_uses_the_no_source_when_no_nb_source_is_cached() {
		$service = $this->service_with_cached_sources( [ 'no|NO' => self::DS_NO_NO ], 1 );
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->client->expects( $this->once() )
			->method( 'delete' )
			->with( $this->expected_delete_path( $input, self::DS_NO_NO ) );

		$service->delete( $input );
	}

	public function test_delete_retries_a_not_found_no_id_in_the_no_source() {
		// A product inserted as `no` (e.g. by WPML) into a `no` source, while an `nb` source is cached.
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NO_NO,
			],
			1
		);
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_single_deletes( [ 404, 200 ] );

		$service->delete( $input );

		$this->assertSame(
			[
				$this->expected_delete_path( $input, self::DS_NB_NO ),
				$this->expected_delete_path( $input, self::DS_NO_NO ),
			],
			$this->delete_paths
		);
	}

	public function test_delete_throws_the_no_sources_not_found() {
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NO_NO,
			],
			1
		);
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_single_deletes( [ [ 404, 'Not in nb' ], [ 404, 'Not in no' ] ] );

		try {
			$service->delete( $input );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			$this->assertSame( 404, $exception->get_http_status() );
			$this->assertSame( 'Not in no', $exception->getMessage() );
		}

		$this->assertCount( 2, $this->delete_paths );
	}

	public function test_delete_does_not_retry_when_the_no_source_is_the_nb_source() {
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NB_NO,
			],
			1
		);
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_single_deletes( [ 404 ] );

		try {
			$service->delete( $input );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			$this->assertSame( 404, $exception->get_http_status() );
		}

		$this->assertSame( [ $this->expected_delete_path( $input, self::DS_NB_NO ) ], $this->delete_paths );
	}

	public function test_delete_does_not_retry_a_failure_other_than_not_found() {
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NO_NO,
			],
			0
		);
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_single_deletes( [ 400 ] );

		try {
			$service->delete( $input );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			$this->assertSame( 400, $exception->get_http_status() );
		}

		$this->assertCount( 1, $this->delete_paths );
	}

	public function test_delete_throws_the_resolution_error_when_the_no_source_cannot_be_resolved() {
		$service = $this->service_with_unresolvable_own_sources( [ 'nb|NO' => self::DS_NB_NO ] );
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_single_deletes( [ 404 ] );

		try {
			$service->delete( $input );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			$this->assertSame( 503, $exception->get_http_status() );
		}

		$this->assertCount( 1, $this->delete_paths );
	}

	public function test_delete_reports_a_not_found_resolution_as_retryable() {
		$service = $this->service_with_unresolvable_own_sources( [ 'nb|NO' => self::DS_NB_NO ], 404 );
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_single_deletes( [ 404 ] );

		try {
			$service->delete( $input );
			$this->fail( 'Expected a MerchantApiException.' );
		} catch ( MerchantApiException $exception ) {
			// A 404 would read as "product not found" and the product would be forgotten.
			$this->assertSame( 500, $exception->get_http_status() );
			$this->assertSame( 404, $exception->getPrevious()->get_http_status() );
		}
	}

	public function test_delete_many_retries_not_found_no_ids_in_the_no_source() {
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NO_NO,
			],
			1
		);
		$inputs  = [
			$this->make_input( 'gla_1', 'no', 'NO' ),
			$this->make_input( 'gla_2', 'no', 'NO' ),
		];

		// gla_1 is in the `nb` source, gla_2 in the `no` source.
		$this->record_deletes( [ 200, 404, 200 ] );

		$result = $service->delete_many( $inputs );

		$this->assertSame(
			[
				$this->expected_delete_path( $inputs[0], self::DS_NB_NO ),
				$this->expected_delete_path( $inputs[1], self::DS_NB_NO ),
				$this->expected_delete_path( $inputs[1], self::DS_NO_NO ),
			],
			$this->delete_paths
		);
		$this->assertEqualsCanonicalizing( [ 0, 1 ], array_keys( $result['successes'] ) );
		$this->assertSame( [], $result['failures'] );
	}

	public function test_delete_many_returns_the_no_sources_not_found() {
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NO_NO,
			],
			1
		);
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_deletes( [ [ 404, 'Not in nb' ], [ 404, 'Not in no' ] ] );

		$result = $service->delete_many( [ $input ] );

		$this->assertCount( 2, $this->delete_paths );
		$this->assertSame( [], $result['successes'] );
		$this->assertSame( 404, $result['failures'][0]->get_http_status() );
		$this->assertSame( 'Not in no', $result['failures'][0]->getMessage() );
	}

	public function test_delete_many_does_not_retry_when_the_no_source_is_the_nb_source() {
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NB_NO,
			],
			1
		);
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_deletes( [ 404 ] );

		$result = $service->delete_many( [ $input ] );

		$this->assertSame( [ $this->expected_delete_path( $input, self::DS_NB_NO ) ], $this->delete_paths );
		$this->assertSame( 404, $result['failures'][0]->get_http_status() );
	}

	public function test_delete_many_does_not_retry_failures_other_than_not_found() {
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NO_NO,
			],
			0
		);
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_deletes( [ 400 ] );

		$result = $service->delete_many( [ $input ] );

		$this->assertCount( 1, $this->delete_paths );
		$this->assertSame( 400, $result['failures'][0]->get_http_status() );
	}

	public function test_delete_many_does_not_retry_a_not_found_nb_id() {
		$service = $this->service_with_cached_sources(
			[
				'nb|NO' => self::DS_NB_NO,
				'no|NO' => self::DS_NO_NO,
			],
			1
		);
		$input   = $this->make_input( 'gla_1', 'nb', 'NO' );

		$this->record_deletes( [ 404 ] );

		$result = $service->delete_many( [ $input ] );

		$this->assertCount( 1, $this->delete_paths );
		$this->assertSame( 404, $result['failures'][0]->get_http_status() );
	}

	public function test_delete_many_fails_with_the_resolution_error_when_the_no_source_cannot_be_resolved() {
		$service = $this->service_with_unresolvable_own_sources( [ 'nb|NO' => self::DS_NB_NO ] );
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_deletes( [ 404 ] );

		$result = $service->delete_many( [ $input ] );

		$this->assertCount( 1, $this->delete_paths );
		$this->assertSame( [], $result['successes'] );
		$this->assertSame( 503, $result['failures'][0]->get_http_status() );
	}

	public function test_delete_many_reports_a_not_found_resolution_as_retryable() {
		$service = $this->service_with_unresolvable_own_sources( [ 'nb|NO' => self::DS_NB_NO ], 404 );
		$input   = $this->make_input( 'gla_1', 'no', 'NO' );

		$this->record_deletes( [ 404 ] );

		$result = $service->delete_many( [ $input ] );

		$this->assertSame( 500, $result['failures'][0]->get_http_status() );
		$this->assertSame( 404, $result['failures'][0]->getPrevious()->get_http_status() );
	}

	public function test_delete_many_keeps_successes_when_the_no_source_lookup_cannot_connect() {
		$data_sources = $this->createMock( MapiDataSourcesService::class );
		$data_sources->method( 'get_cached_data_source_for' )->willReturn( self::DS_NB_NO );
		$data_sources->method( 'ensure_data_source_for' )
			->willThrowException( new ConnectException( 'Connection timed out', new Request( 'GET', 'https://example.test' ) ) );

		$service = new MapiProductInputsService( $this->client, $data_sources );
		$service->set_options_object( $this->options );

		$inputs = [
			$this->make_input( 'gla_1', 'no', 'NO' ),
			$this->make_input( 'gla_2', 'no', 'NO' ),
		];

		$this->record_deletes( [ 200, 404 ] );

		$result = $service->delete_many( $inputs );

		$this->assertSame( [ 0 ], array_keys( $result['successes'] ) );
		$this->assertInstanceOf( ConnectException::class, $result['failures'][1] );
	}

	public function test_delete_many_retries_when_another_pair_refreshes_the_nb_source() {
		// The `nb` input re-resolves `nb|NO` to a new source after the `no` input was routed to the old one.
		$cached       = [
			'nb|NO' => self::DS_NB_NO,
			'no|NO' => self::DS_NO_NO,
		];
		$data_sources = $this->createMock( MapiDataSourcesService::class );
		$data_sources->method( 'get_cached_data_source_for' )
			->willReturnCallback(
				function ( string $language, string $feed ) use ( &$cached ) {
					return $cached[ $language . '|' . $feed ] ?? null;
				}
			);
		$data_sources->method( 'ensure_data_source_for' )
			->willReturnCallback(
				function ( string $language, string $feed ) use ( &$cached ) {
					if ( 'nb' === $language ) {
						$cached['nb|NO'] = 'accounts/12345/dataSources/603';
					}
					return $cached[ $language . '|' . $feed ];
				}
			);

		$service = new MapiProductInputsService( $this->client, $data_sources );
		$service->set_options_object( $this->options );

		$inputs = [
			$this->make_input( 'gla_1', 'no', 'NO' ),
			$this->make_input( 'gla_2', 'nb', 'NO' ),
		];

		$this->record_deletes( [ 404, 200, 200 ] );

		$result = $service->delete_many( $inputs );

		$this->assertSame( $this->expected_delete_path( $inputs[0], self::DS_NO_NO ), $this->delete_paths[2] );
		$this->assertEqualsCanonicalizing( [ 0, 1 ], array_keys( $result['successes'] ) );
		$this->assertSame( [], $result['failures'] );
	}

	public function test_delete_many_deletes_an_iw_id_from_the_he_source_over_a_cached_iw_source() {
		// The empty `iw` source an earlier delete created for the stored language.
		$service = $this->service_with_cached_sources(
			[
				'he|IL' => self::DS_HE_IL,
				'iw|IL' => self::DS_IW_IL,
			],
			0
		);
		$input   = $this->make_input( 'gla_1', 'iw', 'IL' );

		$this->record_deletes( [ 200 ] );

		$result = $service->delete_many( [ $input ] );

		$this->assertSame( [ $this->expected_delete_path( $input, self::DS_HE_IL ) ], $this->delete_paths );
		$this->assertSame( [ 0 ], array_keys( $result['successes'] ) );
		$this->assertSame( [], $result['failures'] );
	}

	public function test_delete_deletes_an_iw_id_from_the_cached_he_source() {
		$service = $this->service_with_cached_sources( [ 'he|IL' => self::DS_HE_IL ], 0 );
		$input   = $this->make_input( 'gla_1', 'iw', 'IL' );

		$this->client->expects( $this->once() )
			->method( 'delete' )
			->with( $this->expected_delete_path( $input, self::DS_HE_IL ) );

		$service->delete( $input );
	}

	/**
	 * A service whose data source cache holds the given sources, keyed "language|feed", and whose
	 * ensure_data_source_for() always fails with the given status.
	 *
	 * @param array<string, string> $cached Cached data sources.
	 * @param int                   $status HTTP status of the resolution failure.
	 *
	 * @return MapiProductInputsService
	 */
	protected function service_with_unresolvable_own_sources( array $cached, int $status = 503 ): MapiProductInputsService {
		$data_sources = $this->createMock( MapiDataSourcesService::class );
		$data_sources->method( 'get_cached_data_source_for' )
			->willReturnCallback(
				function ( string $language, string $feed ) use ( $cached ) {
					return $cached[ $language . '|' . $feed ] ?? null;
				}
			);
		$data_sources->expects( $this->once() )
			->method( 'ensure_data_source_for' )
			->willThrowException( new MerchantApiException( $status, [ 'error' => [ 'message' => 'Resolution failed' ] ], 'get' ) );

		$service = new MapiProductInputsService( $this->client, $data_sources );
		$service->set_options_object( $this->options );

		return $service;
	}

	/**
	 * Answer each single delete with the next status in turn, throwing for a non-2xx status and
	 * recording the requested paths in $this->delete_paths. A delete beyond the given statuses
	 * fails the test.
	 *
	 * @param array<int|array{0: int, 1: string}> $statuses Status, or [status, error message].
	 */
	protected function record_single_deletes( array $statuses ): void {
		$this->delete_paths = [];
		$this->client->method( 'delete' )
			->willReturnCallback(
				function ( string $path ) use ( &$statuses ) {
					$this->delete_paths[] = $path;

					[ $status, $body ] = $this->next_response( $statuses );
					if ( $status >= 300 ) {
						throw new MerchantApiException( $status, $body, 'delete' );
					}

					return [];
				}
			);
	}

	/**
	 * Take the next status (and optional error message) for a recorded delete, failing the test
	 * when none is left.
	 *
	 * @param array $statuses Remaining statuses, shifted in place.
	 *
	 * @return array{0: int, 1: array} Status and response body.
	 */
	protected function next_response( array &$statuses ): array {
		if ( empty( $statuses ) ) {
			$this->fail( 'Unexpected delete request.' );
		}

		$next = array_shift( $statuses );
		if ( is_array( $next ) ) {
			return [ $next[0], [ 'error' => [ 'message' => $next[1] ] ] ];
		}

		return [ $next, $next >= 300 ? [ 'error' => [ 'message' => 'Failed' ] ] : [] ];
	}

	/**
	 * A service whose data source cache holds the given sources, keyed "language|feed", and whose
	 * ensure_data_source_for() returns the cached source as the real service would.
	 *
	 * @param array<string, string> $cached       Cached data sources.
	 * @param int|null              $ensure_calls Expected ensure_data_source_for() calls, or null for any.
	 *
	 * @return MapiProductInputsService
	 */
	protected function service_with_cached_sources( array $cached, ?int $ensure_calls = null ): MapiProductInputsService {
		$data_sources = $this->createMock( MapiDataSourcesService::class );
		$data_sources->method( 'get_cached_data_source_for' )
			->willReturnCallback(
				function ( string $language, string $feed ) use ( $cached ) {
					return $cached[ $language . '|' . $feed ] ?? null;
				}
			);
		$data_sources->expects( null === $ensure_calls ? $this->any() : $this->exactly( $ensure_calls ) )
			->method( 'ensure_data_source_for' )
			->willReturnCallback(
				function ( string $language, string $feed ) use ( $cached ) {
					return $cached[ $language . '|' . $feed ] ?? 'accounts/12345/dataSources/created';
				}
			);

		$service = new MapiProductInputsService( $this->client, $data_sources );
		$service->set_options_object( $this->options );

		return $service;
	}

	/**
	 * Answer each batched delete with the next status in turn, recording the requested paths
	 * in $this->delete_paths. A delete beyond the given statuses fails the test.
	 *
	 * @param array<int|array{0: int, 1: string}> $statuses Status, or [status, error message].
	 */
	protected function record_deletes( array $statuses ): void {
		$this->delete_paths = [];
		$this->client->method( 'batch_async' )
			->willReturnCallback(
				function ( array $requests ) use ( &$statuses ) {
					$results = [];
					foreach ( $requests as $index => $sub ) {
						$this->delete_paths[] = $sub['path'];

						[ $status, $body ] = $this->next_response( $statuses );
						$results[ $index ] = [
							'status' => $status,
							'body'   => $body,
						];
					}
					return Create::promiseFor( $results );
				}
			);
	}
}
