<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers;

use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\AccountManagementApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\BusinessInformationApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\Connection as BusinessProfileConnection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\LocationService as BusinessProfileLocationService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\VerificationsApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\BusinessProfile\AccountController as BusinessProfileAccountController;
use Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole\Connection as SearchConsoleConnection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole\SearchAnalyticsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\DisconnectController;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\OnboardingController;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\TagManager\AccountController as TagManagerAccountController;
use Automattic\WooCommerce\GoogleListingsAndAds\API\TagManager\Connection as TagManagerConnection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\SearchConsole\AccountController as SearchConsoleAccountController;
use Automattic\WooCommerce\GoogleListingsAndAds\API\TransportMethods;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\TagManagerSiteTag;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\RefreshTagManagerAdsConversionConflict;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\ServiceBasedMerchantState;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\RESTControllerUnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WP_REST_Response as Response;

/**
 * Class DisconnectControllerTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers
 */
class DisconnectControllerTest extends RESTControllerUnitTest {

	/** @var DisconnectController $controller */
	protected $controller;

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var MockObject|TagManagerConnection $tag_manager_connection */
	protected $tag_manager_connection;

	/** @var MockObject|RefreshTagManagerAdsConversionConflict $tag_manager_conflict_job */
	protected $tag_manager_conflict_job;
	/** @var MockObject|SearchConsoleConnection $search_console_connection */
	protected $search_console_connection;

	/** @var MockObject|ServiceBasedMerchantState $service_based_merchant_state */
	protected $service_based_merchant_state;

	protected const ROUTE_CONNECTIONS                 = '/wc/gla/connections';
	protected const ROUTE_ONBOARDING_COMPLETE         = '/wc/gla/google/onboarding/complete';
	protected const ROUTE_TAG_MANAGER                 = '/wc/gla/tag-manager/connection';
	protected const ROUTE_SEARCH_CONSOLE              = '/wc/gla/search-console/connection';
	protected const ROUTE_BUSINESS_PROFILE_CONNECTION = '/wc/gla/business-profile/connection';

	/**
	 * Service disconnect endpoints called by DisconnectController, other than onboarding complete.
	 */
	protected const SERVICE_DISCONNECT_ROUTES = [
		'ads/connection',
		'mc/connection',
		'google/connect',
		'jetpack/connect',
		'rest-api/authorize',
		'youtube/connection',
		'business-profile/connection',
	];

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		// Register OnboardingController so it can be called by DisconnectController
		$this->options         = $this->createMock( OptionsInterface::class );
		$onboarding_controller = new OnboardingController( $this->server );
		$onboarding_controller->set_options_object( $this->options );
		$onboarding_controller->register();

		// Register the Tag Manager AccountController so its disconnect route can be called by DisconnectController
		$this->tag_manager_connection   = $this->createMock( TagManagerConnection::class );
		$this->tag_manager_conflict_job = $this->createMock( RefreshTagManagerAdsConversionConflict::class );

		$job_repository = $this->createMock( JobRepository::class );
		$job_repository->method( 'get' )
			->with( RefreshTagManagerAdsConversionConflict::class )
			->willReturn( $this->tag_manager_conflict_job );

		$tag_manager_controller = new TagManagerAccountController(
			$this->server,
			$this->tag_manager_connection,
			$this->createMock( TagManagerSiteTag::class ),
			$job_repository
		);
		$tag_manager_controller->register();

		// Register the Search Console AccountController so it can be called by DisconnectController
		$this->search_console_connection = $this->createMock( SearchConsoleConnection::class );
		$search_console_controller       = new SearchConsoleAccountController( $this->server, $this->search_console_connection, $this->createMock( SearchAnalyticsService::class ) );
		$search_console_controller->register();

		$this->service_based_merchant_state = $this->createMock( ServiceBasedMerchantState::class );
		$this->controller                   = new DisconnectController( $this->server, $this->service_based_merchant_state );
		$this->controller->register();
	}

	/**
	 * Test that the route is registered correctly.
	 */
	public function test_route_registered(): void {
		$routes = $this->server->get_routes();
		$this->assertArrayHasKey( self::ROUTE_CONNECTIONS, $routes );
	}

	/**
	 * Test that disconnect calls the onboarding complete DELETE endpoint.
	 *
	 * Note: The actual DELETE endpoint behavior is tested in OnboardingControllerTest.
	 * This test only verifies that DisconnectController includes it in the disconnect flow.
	 */
	public function test_disconnect_calls_onboarding_complete_endpoint(): void {
		// Expect the delete method to be called exactly once
		$this->options->expects( $this->once() )
			->method( 'delete' )
			->with( OptionsInterface::ONBOARDING_COMPLETED_AT )
			->willReturn( true );

		$response = $this->do_request( self::ROUTE_CONNECTIONS, 'DELETE' );

		// Verify the response structure
		$data = $response->get_data();
		$this->assertArrayHasKey( 'errors', $data );
		$this->assertArrayHasKey( 'responses', $data );

		// Verify that the onboarding complete endpoint was successfully called
		$this->assertArrayHasKey(
			self::ROUTE_ONBOARDING_COMPLETE,
			$data['responses'],
			'The onboarding complete endpoint should be successfully called by disconnect'
		);
	}

	/**
	 * Test that disconnect calls the Tag Manager connection DELETE endpoint.
	 *
	 * Note: The actual DELETE endpoint behavior is tested in the Tag Manager AccountControllerTest.
	 * This test only verifies that DisconnectController includes it in the disconnect flow.
	 */
	public function test_disconnect_calls_tag_manager_connection_endpoint(): void {
		$this->tag_manager_connection->expects( $this->once() )
			->method( 'disconnect' )
			->willReturn( 'Successfully disconnected.' );

		$response = $this->do_request( self::ROUTE_CONNECTIONS, 'DELETE' );

		$this->assertArrayHasKey(
			self::ROUTE_TAG_MANAGER,
			$response->get_data()['responses'],
			'The Tag Manager connection endpoint should be successfully called by disconnect'
		);
	}

	/**
	 * Test that disconnect calls the Search Console disconnect endpoint.
	 *
	 * Note: The actual DELETE endpoint behavior is tested in
	 * SearchConsole\AccountControllerTest. This test only verifies that
	 * DisconnectController includes it in the disconnect flow.
	 */
	public function test_disconnect_calls_search_console_endpoint(): void {
		$this->search_console_connection->expects( $this->once() )
			->method( 'disconnect' );

		$response = $this->do_request( self::ROUTE_CONNECTIONS, 'DELETE' );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'errors', $data );
		$this->assertArrayHasKey( 'responses', $data );

		$this->assertArrayHasKey(
			self::ROUTE_SEARCH_CONSOLE,
			$data['responses'],
			'The Search Console connection endpoint should be successfully called by disconnect'
		);
	}

	/**
	 * Test that disconnect clears the stored Business Profile location.
	 */
	public function test_disconnect_clears_business_profile_location(): void {
		$business_profile_options = $this->createMock( OptionsInterface::class );
		$business_profile_options->expects( $this->once() )
			->method( 'delete' )
			->with( OptionsInterface::BUSINESS_PROFILE )
			->willReturn( true );

		$location_service = new BusinessProfileLocationService(
			$this->createMock( AccountManagementApiClient::class ),
			$this->createMock( BusinessInformationApiClient::class ),
			$this->createMock( VerificationsApiClient::class )
		);
		$location_service->set_options_object( $business_profile_options );
		$connection = new BusinessProfileConnection( $location_service );
		( new BusinessProfileAccountController( $this->server, $connection ) )->register();

		$response = $this->do_request( self::ROUTE_CONNECTIONS, 'DELETE' );

		$this->assertArrayHasKey(
			self::ROUTE_BUSINESS_PROFILE_CONNECTION,
			$response->get_data()['responses'],
			'The Business Profile connection endpoint should be successfully called by disconnect'
		);
	}

	public function test_disconnect_resets_supported_products_confirmation_when_all_services_disconnect(): void {
		$this->register_service_disconnect_routes();

		$this->service_based_merchant_state->expects( $this->once() )
			->method( 'reset_supported_products_confirmation' );

		$response = $this->do_request( self::ROUTE_CONNECTIONS, 'DELETE' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEmpty( $response->get_data()['errors'] );
	}

	public function test_disconnect_keeps_supported_products_confirmation_when_a_service_fails_to_disconnect(): void {
		$this->register_service_disconnect_routes( 'mc/connection' );

		$this->service_based_merchant_state->expects( $this->never() )
			->method( 'reset_supported_products_confirmation' );

		$response = $this->do_request( self::ROUTE_CONNECTIONS, 'DELETE' );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertArrayHasKey( '/wc/gla/mc/connection', $response->get_data()['errors'] );
	}

	/**
	 * Register stub DELETE routes for the services DisconnectController disconnects.
	 *
	 * @param string|null $failing_route Route that should respond with an error.
	 */
	protected function register_service_disconnect_routes( ?string $failing_route = null ): void {
		foreach ( self::SERVICE_DISCONNECT_ROUTES as $route ) {
			$this->server->register_route(
				'wc/gla',
				$route,
				[
					[
						'methods'             => TransportMethods::DELETABLE,
						'callback'            => function () use ( $route, $failing_route ) {
							return $route === $failing_route
								? new Response( [ 'message' => 'error' ], 400 )
								: new Response( [ 'status' => 'success' ], 200 );
						},
						'permission_callback' => '__return_true',
					],
				]
			);
		}

		$this->options->method( 'delete' )->willReturn( true );
	}
}
