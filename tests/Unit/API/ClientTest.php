<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API;

use Automattic\Jetpack\Connection\Manager;
use Automattic\Jetpack\Connection\Tokens;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\JetpackAuthCircuitBreaker;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\MerchantAccessCircuitBreaker;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\AccountReconnect;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\Ads\GoogleAdsClient;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\DependencyManagement\GoogleServiceProvider;
use Automattic\WooCommerce\GoogleListingsAndAds\Notes\ReconnectWordPress;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Client;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\ConnectException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\RequestException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\TransferException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Handler\MockHandler;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\HandlerStack;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Psr7\Request;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Psr7\Response;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Psr\Http\Message\RequestInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Psr\Http\Message\StreamInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Container;
use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/**
 * Class ClientTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API
 */
class ClientTest extends UnitTest {
	use PluginHelper;

	/** @var MockObject|JetpackAuthCircuitBreaker $circuit_breaker */
	protected $circuit_breaker;

	/** @var MockObject|MerchantAccessCircuitBreaker $merchant_access_breaker */
	protected $merchant_access_breaker;

	/** @var MockObject|Manager $manager */
	protected $manager;

	/** @var MockObject|ReconnectWordPress $note */
	protected $note;

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/**
	 * @var Container $container
	 */
	protected $container;

	/**
	 * @var Provider $provider
	 */
	protected $provider;

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->circuit_breaker         = $this->createMock( JetpackAuthCircuitBreaker::class );
		$this->merchant_access_breaker = $this->createMock( MerchantAccessCircuitBreaker::class );
		$this->manager                 = $this->createMock( Manager::class );
		$this->note                    = $this->createMock( ReconnectWordPress::class );
		$this->options                 = $this->createMock( OptionsInterface::class );

		$this->container = new Container();
		$this->container->addShared( JetpackAuthCircuitBreaker::class, $this->circuit_breaker );
		$this->container->addShared( MerchantAccessCircuitBreaker::class, $this->merchant_access_breaker );
		$this->container->addShared( Manager::class, $this->manager );
		$this->container->addShared( ReconnectWordPress::class, $this->note );
		$this->container->addShared( OptionsInterface::class, $this->options );

		$this->provider = new GoogleServiceProvider();
		$this->provider->setContainer( $this->container );
	}

	/**
	 * Confirm that the client handler stack includes the following handlers:
	 * - `http_errors`
	 * - `auth_header`
	 * - `plugin_version_header`
	 */
	public function test_handlers_in_stack(): void {
		// Get string representation of the handler stack (fetches handlers from main container).
		$handlers = (string) woogle_get_container()->get( Client::class )->getConfig( 'handler' );

		$this->assertStringContainsString( 'auth_failure_short_circuit', $handlers );
		$this->assertStringContainsString( 'http_errors', $handlers );
		$this->assertStringContainsString( 'auth_header', $handlers );
		$this->assertStringContainsString( 'plugin_version_header', $handlers );

		// By default we should not have a http URL.
		$this->assertStringNotContainsString( 'override_http_url', $handlers );
	}

	/**
	 * Confirm that service classes are available from the container after registering.
	 */
	public function test_registering_provided_services() {
		$this->provider->register();

		$this->assertNotNull( $this->container->get( GoogleAdsClient::class ) );
	}

	public function test_client_has_default_timeouts() {
		$this->provider->register();

		$client = $this->container->get( Client::class );

		$this->assertSame( $this->get_provider_constant( 'REQUEST_TIMEOUT' ), $client->getConfig( 'timeout' ) );
		$this->assertSame( $this->get_provider_constant( 'CONNECT_TIMEOUT' ), $client->getConfig( 'connect_timeout' ) );
	}

	public function test_client_timeouts_can_be_filtered() {
		add_filter(
			'woocommerce_gla_request_timeout',
			function () {
				return 45;
			}
		);
		add_filter(
			'woocommerce_gla_connect_timeout',
			function () {
				return '5';
			}
		);

		try {
			$this->provider->register();

			$client = $this->container->get( Client::class );

			$this->assertSame( 45.0, $client->getConfig( 'timeout' ) );
			$this->assertSame( 5.0, $client->getConfig( 'connect_timeout' ) );
		} finally {
			remove_all_filters( 'woocommerce_gla_request_timeout' );
			remove_all_filters( 'woocommerce_gla_connect_timeout' );
		}
	}

	public function test_client_timeouts_fall_back_to_the_default_for_invalid_values() {
		add_filter(
			'woocommerce_gla_request_timeout',
			function () {
				return 0;
			}
		);
		add_filter(
			'woocommerce_gla_connect_timeout',
			function () {
				return 'invalid';
			}
		);

		try {
			$this->provider->register();

			$client = $this->container->get( Client::class );

			// Zero would remove the limit, so it falls back to the default too.
			$this->assertSame( $this->get_provider_constant( 'REQUEST_TIMEOUT' ), $client->getConfig( 'timeout' ) );
			$this->assertSame( $this->get_provider_constant( 'CONNECT_TIMEOUT' ), $client->getConfig( 'connect_timeout' ) );
		} finally {
			remove_all_filters( 'woocommerce_gla_request_timeout' );
			remove_all_filters( 'woocommerce_gla_connect_timeout' );
		}
	}

	/**
	 * Confirm that the response status handler does not intervene for regular responses.
	 */
	public function test_handle_response_status_regular_response() {
		$mocked_responses = [
			new Response( 200, [], 'response' ),
		];

		$client   = $this->mock_client_with_handler( 'handle_response_status', $mocked_responses );
		$response = $client->request( 'GET', 'https://testing.local' );

		$this->assertEquals( 200, $response->getStatusCode() );
		$this->assertEquals( 'response', $response->getBody() );
	}

	/**
	 * Confirm that an accepted response is what marks Jetpack as connected and ends a sync pause.
	 */
	public function test_handle_response_status_regular_response_marks_jetpack_connected() {
		// Set Jetpack as previously disconnected to trigger removal of note.
		$this->options->expects( $this->once() )->method( 'get' )->with( OptionsInterface::JETPACK_CONNECTED )->willReturn( false );
		$this->options->expects( $this->once() )->method( 'update' )->with( OptionsInterface::JETPACK_CONNECTED, true );
		$this->note->expects( $this->once() )->method( 'delete' );
		$this->circuit_breaker->expects( $this->once() )->method( 'reset' );

		$client = $this->mock_client_with_handler( 'handle_response_status', [ new Response( 200, [], 'response' ) ] );
		$client->request( 'GET', 'https://testing.local' );
	}

	/**
	 * Confirm that an accepted response does not rewrite an unchanged connected state.
	 */
	public function test_handle_response_status_regular_response_skips_unchanged_state() {
		$this->options->method( 'get' )->with( OptionsInterface::JETPACK_CONNECTED )->willReturn( true );
		$this->options->expects( $this->never() )->method( 'update' );
		$this->note->expects( $this->never() )->method( 'delete' );

		$client = $this->mock_client_with_handler( 'handle_response_status', [ new Response( 200, [], 'response' ) ] );
		$client->request( 'GET', 'https://testing.local' );
	}

	/**
	 * Confirm that once the Jetpack token was rejected in this request, later requests are not sent.
	 */
	public function test_short_circuit_after_auth_failure_rejects_without_sending() {
		$this->circuit_breaker->method( 'was_tripped_in_request' )->willReturn( true );

		$mock     = new MockHandler( [ new Response( 200, [], 'never sent' ) ] );
		$handlers = HandlerStack::create( $mock );
		$handlers->push( $this->invoke_handler( 'short_circuit_after_auth_failure' ) );
		$client = new Client( [ 'handler' => $handlers ] );

		try {
			$client->request( 'GET', 'https://testing.local' );
			$this->fail( 'Expected AccountReconnect to be thrown.' );
		} catch ( AccountReconnect $exception ) {
			$this->assertEquals( AccountReconnect::jetpack_disconnected()->getMessage(), $exception->getMessage() );
		}

		// The mocked response is still queued: nothing reached the transport.
		$this->assertSame( 1, $mock->count() );
	}

	/**
	 * Confirm that the short circuit is transparent while no failure was recorded.
	 */
	public function test_short_circuit_after_auth_failure_passes_requests_through() {
		$this->circuit_breaker->method( 'was_tripped_in_request' )->willReturn( false );

		$client   = $this->mock_client_with_handler( 'short_circuit_after_auth_failure', [ new Response( 200, [], 'sent' ) ] );
		$response = $client->request( 'GET', 'https://testing.local' );

		$this->assertEquals( 'sent', $response->getBody() );
	}

	public function test_retry_on_transient_error_retries_transient_status() {
		$client   = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				new Response( 429, [], 'rate limited' ),
				new Response( 200, [], 'ok' ),
			]
		);
		$response = $client->request( 'GET', 'https://testing.local' );

		// The 429 is retried and the following success is returned.
		$this->assertEquals( 200, $response->getStatusCode() );
	}

	public function test_retry_on_transient_error_ignores_client_errors() {
		$client = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				new Response( 400, [], 'bad request' ),
				new Response( 200, [], 'ok' ),
			]
		);

		// A 400 is not retried: it surfaces instead of consuming the queued success.
		$this->expectException( RequestException::class );
		$client->request( 'GET', 'https://testing.local' );
	}

	public function test_retry_runs_before_the_response_status_handler_on_the_full_stack() {
		// Real stack order: handle_response_status pushed first (outermost), retry last (innermost). This
		// POST is one is_retryable_request() rejects, so a 429 can only retry via the response
		// branch, proving retry sees the response before handle_response_status throws.
		$handler_stack = HandlerStack::create(
			$this->mock_handler_without_delay(
				[
					new Response( 429, [], 'rate limited' ),
					new Response( 200, [], 'ok' ),
				]
			)
		);
		$handler_stack->remove( 'http_errors' );
		$handler_stack->push( $this->invoke_handler( 'handle_response_status' ), 'http_errors' );
		$handler_stack->push( $this->invoke_handler( 'retry_on_transient_error' ), 'retry_on_transient_error' );

		$response = ( new Client( [ 'handler' => $handler_stack ] ) )
			->request( 'POST', 'https://testing.local/datasources/v1/accounts/1/dataSources' );

		$this->assertEquals( 200, $response->getStatusCode() );
	}

	public function test_retry_on_transient_error_retries_5xx_on_product_insert() {
		$client = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				new Response( 503, [], 'unavailable' ),
				new Response( 200, [], 'ok' ),
			]
		);

		// productInputs.insert is an upsert, so a 5xx POST is safe to retry.
		$response = $client->request( 'POST', 'https://testing.local/products/v1/accounts/1/productInputs:insert' );

		$this->assertEquals( 200, $response->getStatusCode() );
	}

	public function test_retry_on_transient_error_does_not_retry_5xx_on_non_idempotent_post() {
		$client = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				new Response( 503, [], 'unavailable' ),
				new Response( 200, [], 'ok' ),
			]
		);

		// A 5xx on a non-idempotent, non-product POST is not retried: it surfaces.
		$this->expectException( RequestException::class );
		$client->request( 'POST', 'https://testing.local/datasources/v1/accounts/1/dataSources' );
	}

	public function test_retry_on_transient_error_retries_connection_errors() {
		$client = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				new ConnectException( 'connection timed out', new Request( 'GET', 'https://testing.local' ) ),
				new Response( 200, [], 'ok' ),
			]
		);

		// A connection error (no response) is retried.
		$response = $client->request( 'GET', 'https://testing.local' );

		$this->assertEquals( 200, $response->getStatusCode() );
	}

	/**
	 * @dataProvider data_provider_transient_failures
	 *
	 * @param Response|ConnectException $failure
	 */
	public function test_retry_on_transient_error_never_retries_a_business_profile_post_create( $failure ) {
		$client = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				$failure,
				new Response( 200, [], 'ok' ),
			]
		);

		// The first failure surfaces instead of consuming the queued success.
		$this->expectException( TransferException::class );
		$client->request( 'POST', 'https://testing.local/google/google-gbp/v4/accounts/1/locations/2/localPosts' );
	}

	/**
	 * @return array
	 */
	public function data_provider_transient_failures(): array {
		return [
			'rate limited'     => [ new Response( 429, [], 'rate limited' ) ],
			'server error'     => [ new Response( 503, [], 'unavailable' ) ],
			'connection error' => [ new ConnectException( 'connection refused', new Request( 'POST', 'https://testing.local' ) ) ],
		];
	}

	/**
	 * @dataProvider data_provider_transient_failures
	 *
	 * @param Response|ConnectException $failure
	 */
	public function test_retry_on_transient_error_never_retries_a_business_profile_verification_read( $failure ) {
		$client = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				$failure,
				new Response( 200, [], 'ok' ),
			]
		);

		// The first failure surfaces instead of consuming the queued success.
		$this->expectException( TransferException::class );
		$client->request( 'GET', 'https://testing.local/google/google-gbp-verifications/v1/locations/2/VoiceOfMerchantState' );
	}

	public function test_retry_on_transient_error_still_retries_a_rate_limited_post_to_the_verification_path() {
		$client = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				new Response( 429, [], 'rate limited' ),
				new Response( 200, [], 'ok' ),
			]
		);

		// Only the GET read is excluded, so a 429 on any other method retries as usual.
		$response = $client->request( 'POST', 'https://testing.local/google/google-gbp-verifications/v1/locations/2/VoiceOfMerchantState' );

		$this->assertEquals( 200, $response->getStatusCode() );
	}

	public function test_retry_on_transient_error_still_retries_a_business_profile_location_read() {
		$client = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				new Response( 429, [], 'rate limited' ),
				new Response( 200, [], 'ok' ),
			]
		);

		$response = $client->request( 'GET', 'https://testing.local/google/google-gbp-business-information/v1/accounts/1/locations' );

		$this->assertEquals( 200, $response->getStatusCode() );
	}

	public function test_retry_on_transient_error_retries_connect_timeouts_for_any_method() {
		$request = new Request( 'POST', 'https://testing.local/datasources/v1/accounts/1/dataSources' );
		$client  = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				$this->timeout_exception( $request, 0 ),
				new Response( 200, [], 'ok' ),
			]
		);

		// Nothing was sent before the limit ran out, so even a non-idempotent POST is retried.
		$response = $client->send( $request );

		$this->assertEquals( 200, $response->getStatusCode() );
	}

	public function test_retry_on_transient_error_retries_response_timeouts_on_idempotent_requests() {
		$request = new Request( 'GET', 'https://testing.local/products/v1/accounts/1/products' );
		$client  = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				$this->timeout_exception( $request ),
				new Response( 200, [], 'ok' ),
			]
		);

		$response = $client->send( $request );

		$this->assertEquals( 200, $response->getStatusCode() );
	}

	public function test_retry_on_transient_error_retries_response_timeouts_on_product_insert() {
		$request = new Request( 'POST', 'https://testing.local/products/v1/accounts/1/productInputs:insert' );
		$client  = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				$this->timeout_exception( $request ),
				new Response( 200, [], 'ok' ),
			]
		);

		// productInputs.insert is an upsert, so a timed-out POST is safe to retry.
		$response = $client->send( $request );

		$this->assertEquals( 200, $response->getStatusCode() );
	}

	public function test_retry_on_transient_error_does_not_retry_response_timeouts_on_non_idempotent_post() {
		$request = new Request( 'POST', 'https://testing.local/datasources/v1/accounts/1/dataSources' );
		$client  = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				$this->timeout_exception( $request ),
				new Response( 200, [], 'never sent' ),
			]
		);

		// The POST may have been applied before the response timed out, so it surfaces.
		$this->expectException( ConnectException::class );
		$this->expectExceptionMessage( 'Operation timed out' );
		$client->send( $request );
	}

	public function test_retry_on_transient_error_retries_a_response_timeout_only_once() {
		$request = new Request( 'GET', 'https://testing.local/products/v1/accounts/1/products' );
		$client  = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				$this->timeout_exception( $request ),
				$this->timeout_exception( $request ),
				new Response( 200, [], 'never sent' ),
			]
		);

		// A second slow response surfaces, even though the general retry limit allows more.
		$this->expectException( ConnectException::class );
		$client->send( $request );
	}

	public function test_retry_on_transient_error_does_not_retry_a_response_timeout_after_another_retry() {
		$request = new Request( 'GET', 'https://testing.local/products/v1/accounts/1/products' );
		$client  = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				new Response( 503, [], 'unavailable' ),
				$this->timeout_exception( $request ),
				new Response( 200, [], 'never sent' ),
			]
		);

		$this->expectException( ConnectException::class );
		$client->send( $request );
	}

	public function test_retry_on_transient_error_retries_connect_timeouts_up_to_the_retry_limit() {
		$request = new Request( 'GET', 'https://testing.local/products/v1/accounts/1/products' );
		$client  = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				$this->timeout_exception( $request, 0 ),
				$this->timeout_exception( $request, 0 ),
				$this->timeout_exception( $request, 0 ),
				new Response( 200, [], 'ok' ),
			]
		);

		// Timing out while connecting fails fast, so it keeps the general retry limit.
		$response = $client->send( $request );

		$this->assertEquals( 200, $response->getStatusCode() );
	}

	public function test_retry_on_transient_error_gives_up_after_the_retry_limit() {
		add_filter(
			'woocommerce_gla_mapi_retry_limit',
			function () {
				return 1;
			}
		);

		try {
			$client = $this->mock_client_with_handler(
				'retry_on_transient_error',
				[
					new Response( 503, [], 'unavailable' ),
					new Response( 503, [], 'unavailable' ),
				]
			);

			// With a retry limit of 1, a persistent 5xx surfaces after the single retry.
			$this->expectException( RequestException::class );
			$client->request( 'GET', 'https://testing.local' );
		} finally {
			remove_all_filters( 'woocommerce_gla_mapi_retry_limit' );
		}
	}

	public function test_retry_delay_caps_a_large_retry_after() {
		$method = new ReflectionMethod( GoogleServiceProvider::class, 'retry_delay' );
		$method->setAccessible( true );

		// Retry-After: 3600 would be 3,600,000ms uncapped; must be clamped to 30s so a
		// large value can't stall the background sync job.
		$delay = $method->invoke( $this->provider, 1, new Response( 503, [ 'Retry-After' => '3600' ] ) );

		$this->assertSame( 30000, $delay );
	}

	public function test_retry_delay_caps_the_backoff() {
		$method = new ReflectionMethod( GoogleServiceProvider::class, 'retry_delay' );
		$method->setAccessible( true );

		// A high retry count is clamped to the 30s cap (jitter is added inside the cap).
		$delay = $method->invoke( $this->provider, 20, null );

		$this->assertSame( 30000, $delay );
	}

	public function test_retry_on_transient_error_retries_no_response_transport_errors() {
		$request = new Request( 'GET', 'https://testing.local' );
		$client  = $this->mock_client_with_handler(
			'retry_on_transient_error',
			[
				new RequestException( 'connection reset', $request ),
				new Response( 200, [], 'ok' ),
			]
		);

		// A transport error with no response on an idempotent request is retried.
		$response = $client->request( 'GET', 'https://testing.local' );

		$this->assertEquals( 200, $response->getStatusCode() );
	}

	/**
	 * Confirm that the response status handler throws an error to reconnect Jetpack when the header is not included.
	 */
	public function test_handle_response_status_reconnect_jetpack() {
		$mocked_responses = [
			new Response( 401, [ 'www-authenticate' => 'X_JP_Auth' ], 'error' ),
		];

		// Set Jetpack as previously connected to trigger change note.
		$this->options->expects( $this->once() )->method( 'get' )->with( OptionsInterface::JETPACK_CONNECTED )->willReturn( true );

		// Expect Jetpack to be marked as disconnected.
		$this->options->expects( $this->once() )->method( 'update' )->with( OptionsInterface::JETPACK_CONNECTED, false );

		// Expect ReconnectWordPress note to be triggered.
		$this->note->expects( $this->once() )->method( 'get_entry' );

		// Expect syncing to be paused.
		$this->circuit_breaker->expects( $this->once() )->method( 'trip' );

		$this->expectException( AccountReconnect::class );
		$this->expectExceptionMessage( AccountReconnect::jetpack_disconnected()->getMessage() );

		$client   = $this->mock_client_with_handler( 'handle_response_status', $mocked_responses );
		$response = $client->request( 'GET', 'https://testing.local' );
	}

	/**
	 * Confirm that the response status handler throws an error to reconnect Google with a permission denied status.
	 */
	public function test_handle_response_status_reconnect_google() {
		$mocked_responses = [
			new Response( 401, [], 'error' ),
		];

		// Expect Google to be marked as disconnected.
		$this->options->expects( $this->once() )->method( 'update' )->with( OptionsInterface::GOOGLE_CONNECTED, false );

		$this->expectException( AccountReconnect::class );
		$this->expectExceptionMessage( AccountReconnect::google_disconnected()->getMessage() );

		$client   = $this->mock_client_with_handler( 'handle_response_status', $mocked_responses );
		$response = $client->request( 'GET', 'https://testing.local' );
	}

	/**
	 * Confirm that a Merchant API reply saying the Google account has no access to the
	 * Merchant Center account keeps Google connected and sends the merchant to the reconnect page.
	 */
	public function test_handle_response_status_merchant_account_access_denied() {
		$body = wp_json_encode(
			[
				'error' => [
					'code'    => 401,
					'message' => 'The caller does not have access to the accounts: [1234567890]',
					'status'  => 'UNAUTHENTICATED',
					'details' => [
						[
							'@type'    => 'type.googleapis.com/google.rpc.ErrorInfo',
							'reason'   => 'unauthorized',
							'domain'   => 'merchantapi.googleapis.com',
							'metadata' => [
								'ACCOUNT_IDS' => '[1234567890]',
								'REASON'      => 'PERMISSION_DENIED_ACCOUNTS',
							],
						],
					],
				],
			]
		);

		$this->options->expects( $this->never() )->method( 'update' );
		$this->merchant_access_breaker->expects( $this->once() )->method( 'trip' );

		$client = $this->mock_client_with_handler( 'handle_response_status', [ new Response( 401, [], $body ) ] );

		try {
			$client->request( 'GET', 'https://testing.local/google/google-merchant/accounts/v1/accounts/1234567890/users/me' );
			$this->fail( 'Expected an AccountReconnect exception.' );
		} catch ( AccountReconnect $e ) {
			$this->assertTrue( $e->is_google_account_no_access() );
			// The admin pages redirect to the Google account reconnect page on this code.
			$this->assertSame( 'GOOGLE_DISCONNECTED', $e->get_response_data()['code'] );
		}
	}

	/**
	 * Confirm that a 401 whose body isn't a Merchant API no-access reply still marks Google as disconnected.
	 *
	 * @dataProvider provide_other_unauthorized_bodies
	 *
	 * @param string $body
	 */
	public function test_handle_response_status_other_unauthorized_body_reconnects_google( string $body ) {
		$this->options->expects( $this->once() )->method( 'update' )->with( OptionsInterface::GOOGLE_CONNECTED, false );
		$this->merchant_access_breaker->expects( $this->never() )->method( 'trip' );

		$this->expectExceptionMessage( AccountReconnect::google_disconnected()->getMessage() );

		$client = $this->mock_client_with_handler( 'handle_response_status', [ new Response( 401, [], $body ) ] );
		$client->request( 'GET', 'https://testing.local/google/google-merchant/accounts/v1/accounts/1234567890/users/me' );
	}

	/**
	 * @return array
	 */
	public function provide_other_unauthorized_bodies(): array {
		return [
			'empty body'          => [ '' ],
			'not JSON'            => [ 'Unauthorized' ],
			'JSON scalar'         => [ '"Unauthorized"' ],
			'expired sign-in'     => [ '{"error":{"code":401,"status":"UNAUTHENTICATED","message":"Request had invalid authentication credentials."}}' ],
			'details not a list'  => [ '{"error":{"details":"PERMISSION_DENIED_ACCOUNTS"}}' ],
			'detail not an array' => [ '{"error":{"details":["PERMISSION_DENIED_ACCOUNTS"]}}' ],
			'metadata a string'   => [ '{"error":{"details":[{"domain":"merchantapi.googleapis.com","metadata":"PERMISSION_DENIED_ACCOUNTS"}]}}' ],
			'other domain'        => [ '{"error":{"details":[{"domain":"googleads.googleapis.com","metadata":{"REASON":"PERMISSION_DENIED_ACCOUNTS"}}]}}' ],
		];
	}

	/**
	 * Confirm that a 401 body that can't be read still marks Google as disconnected.
	 */
	public function test_handle_response_status_unreadable_body_reconnects_google() {
		$stream = $this->createMock( StreamInterface::class );
		$stream->method( '__toString' )->willThrowException( new RuntimeException( 'Unable to read from stream' ) );

		$this->options->expects( $this->once() )->method( 'update' )->with( OptionsInterface::GOOGLE_CONNECTED, false );

		$this->expectExceptionMessage( AccountReconnect::google_disconnected()->getMessage() );

		$client = $this->mock_client_with_handler( 'handle_response_status', [ ( new Response( 401 ) )->withBody( $stream ) ] );
		$client->request( 'GET', 'https://testing.local/google/google-merchant/accounts/v1/accounts/1234567890/users/me' );
	}

	/**
	 * Confirm that a request to listAccessibleCustomers does not return a redirect error.
	 */
	public function test_handle_response_status_list_accessible_customers() {
		$mocked_responses = [
			new Response( 401, [], 'error' ),
		];

		$this->expectException( RequestException::class );
		$this->expectExceptionMessage( 'error' );

		$client   = $this->mock_client_with_handler( 'handle_response_status', $mocked_responses );
		$response = $client->request( 'GET', 'https://testing.local/google/google-ads/customers:listAccessibleCustomers' );
	}

	/**
	 * Confirm that the response status handler throws a generic error when the status code is higher than 400 except a 401.
	 */
	public function test_handle_response_status_generic_error_response() {
		$mocked_responses = [
			new Response( 404, [], 'not found' ),
		];

		$this->expectException( RequestException::class );
		$this->expectExceptionMessage( 'not found' );

		$client   = $this->mock_client_with_handler( 'handle_response_status', $mocked_responses );
		$response = $client->request( 'GET', 'https://testing.local' );
	}

	/**
	 * Confirm that an auth header is added to the request.
	 */
	public function test_add_auth_header() {
		$request = new Request( 'GET', 'https://testing.local' );

		// Mock JetPack tokens.
		$tokens = $this->createMock( Tokens::class );
		$tokens->method( 'get_access_token' )->willReturn(
			(object) [
				'secret'           => 'secret.token',
				'external_user_id' => 123,
			]
		);
		$this->manager->expects( $this->once() )->method( 'get_tokens' )->willReturn( $tokens );

		// Having a token locally proves nothing about its validity: the connected state is left alone.
		$this->options->expects( $this->never() )->method( 'update' );
		$this->note->expects( $this->never() )->method( 'delete' );

		$this->invoke_handler( 'add_auth_header' )(
			function ( $request, $options ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
				unset( $options );
				$this->assertStringStartsWith( 'X_JP_Auth token=', $request->getHeader( 'Authorization' )[0] );
			}
		)( $request, [] );
	}

	/**
	 * Confirm that an auth header fails when no token is available.
	 */
	public function test_add_auth_header_no_token() {
		$request = new Request( 'GET', 'https://testing.local' );

		// Mock empty JetPack tokens.
		$this->manager->expects( $this->once() )->method( 'get_tokens' )->willReturn( new Tokens() );

		$this->expectException( AccountReconnect::class );
		$this->expectExceptionMessage( AccountReconnect::jetpack_disconnected()->getMessage() );

		$this->invoke_handler( 'add_auth_header' )(
			function ( $request, $options ) {}
		)( $request, [] );
	}

	/**
	 * Confirm that `add_plugin_version_header` adds the correct headers to the request.
	 *
	 * @return void
	 */
	public function test_plugin_version_headers(): void {
		$request = new Request( 'GET', 'https://testing.local' );

		$this->invoke_handler( 'add_plugin_version_header' )(
			function ( $request, $options ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
				unset( $options );
				$this->assertEquals( $this->get_client_name(), $request->getHeader( 'x-client-name' )[0] );
				$this->assertEquals( $this->get_version(), $request->getHeader( 'x-client-version' )[0] );
			}
		)( $request, [] );
	}

	/**
	 * Calls a handler function through ReflectionMethod to allow testing protected handlers.
	 *
	 * @param string $handler_function
	 * @return callable Handler callback.
	 */
	protected function invoke_handler( string $handler_function ) {
		$handler = new ReflectionMethod( GoogleServiceProvider::class, $handler_function );
		$handler->setAccessible( true );

		return $handler->invoke( $this->provider );
	}

	/**
	 * Returns one of the provider's default constants.
	 *
	 * @param string $name The constant name.
	 *
	 * @return mixed
	 */
	protected function get_provider_constant( string $name ) {
		return ( new ReflectionClass( GoogleServiceProvider::class ) )->getConstant( $name );
	}

	/**
	 * Returns the exception Guzzle's cURL handler raises when a timeout runs out.
	 *
	 * @param Request $request      The request that timed out.
	 * @param int     $request_size Bytes sent before the timeout. Zero means it timed out while connecting.
	 *
	 * @return ConnectException
	 */
	protected function timeout_exception( Request $request, int $request_size = 250 ): ConnectException {
		return new ConnectException(
			'cURL error 28: Operation timed out after 30000 milliseconds with 0 bytes received',
			$request,
			null,
			[
				'errno'        => 28,
				'request_size' => $request_size,
			]
		);
	}

	/**
	 * Returns a mock client with an individual handler attached to the stack.
	 *
	 * @param string $handler_function Handler function name to include in stack.
	 * @param array  $mocked_responses List of responses to return.
	 *
	 * @return Client Mock client.
	 */
	protected function mock_client_with_handler( string $handler_function, array $mocked_responses ) {
		$handlers = HandlerStack::create( $this->mock_handler_without_delay( $mocked_responses ) );
		$handlers->push( $this->invoke_handler( $handler_function ) );
		return new Client( [ 'handler' => $handlers ] );
	}

	/**
	 * Returns a mock handler that answers without pausing for the `delay` request option.
	 *
	 * Guzzle's handlers sleep for that delay, which is how the retry middleware backs off.
	 * The retry tests only check which requests are retried, so waiting out each backoff
	 * adds seconds per test and proves nothing. The tests about the length of the delay
	 * call `retry_delay()` directly.
	 *
	 * @param array $mocked_responses List of responses to return.
	 *
	 * @return callable Handler callback.
	 */
	protected function mock_handler_without_delay( array $mocked_responses ): callable {
		$mock = new MockHandler( $mocked_responses );

		return function ( RequestInterface $request, array $options ) use ( $mock ) {
			unset( $options['delay'] );

			return $mock( $request, $options );
		};
	}
}
