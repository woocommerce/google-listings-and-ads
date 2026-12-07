<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\MPNMigrationController;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\MigrateMPN;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\RESTControllerUnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Product;

/**
 * Test suite for MPNMigrationController
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers
 */
class MPNMigrationControllerTest extends RESTControllerUnitTest {

	protected const ROUTE = '/wc/gla/mpn-migration';

	/**
	 * @var MockObject|OptionsInterface
	 */
	private $options;

	/**
	 * @var MockObject|JobRepository
	 */
	private $job_repository;

	/**
	 * @var MockObject|MigrateMPN
	 */
	private $job;

	/**
	 * @var array Stored option values by name.
	 */
	private $stored_options = [];

	public function setUp(): void {
		parent::setUp();
		$this->options = $this->createMock( OptionsInterface::class );
		$this->options->method( 'get' )->willReturnCallback(
			function ( $name, $default_value = null ) {
				return $this->stored_options[ $name ] ?? $default_value;
			}
		);

		$this->job            = $this->createMock( MigrateMPN::class );
		$this->job_repository = $this->createMock( JobRepository::class );
		$this->job_repository->method( 'get' )->with( MigrateMPN::class )->willReturn( $this->job );

		$this->controller = new MPNMigrationController( $this->server, $this->job_repository );
		$this->controller->register();
		$this->controller->set_options_object( $this->options );
	}

	public function test_get_status_is_ready_on_an_existing_install() {
		$this->login_as_role( 'shop_manager' );

		$response = $this->do_request( self::ROUTE );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( [ 'status' => $this->with_core_mpn( MigrateMPN::MPN_MIGRATION_READY ) ], $response->get_data() );
	}

	public function test_get_status_returns_the_stored_status() {
		$this->login_as_role( 'shop_manager' );
		$this->stored_options[ OptionsInterface::INSTALL_WC_VERSION ]   = '11.3.1';
		$this->stored_options[ OptionsInterface::MPN_MIGRATION_STATUS ] = MigrateMPN::MPN_MIGRATION_STARTED;

		$response = $this->do_request( self::ROUTE );

		$this->assertEquals( [ 'status' => $this->with_core_mpn( MigrateMPN::MPN_MIGRATION_STARTED ) ], $response->get_data() );

		$this->stored_options[ OptionsInterface::MPN_MIGRATION_STATUS ] = MigrateMPN::MPN_MIGRATION_COMPLETED;

		$response = $this->do_request( self::ROUTE );

		$this->assertEquals( [ 'status' => $this->with_core_mpn( MigrateMPN::MPN_MIGRATION_COMPLETED ) ], $response->get_data() );
	}

	public function test_get_status_is_unavailable_when_the_field_is_hidden() {
		$this->login_as_role( 'shop_manager' );
		$this->stored_options[ OptionsInterface::INSTALL_WC_VERSION ]   = '11.4.0';
		$this->stored_options[ OptionsInterface::MPN_MIGRATION_STATUS ] = MigrateMPN::MPN_MIGRATION_READY;

		$response = $this->do_request( self::ROUTE );

		$this->assertEquals( [ 'status' => MigrateMPN::MPN_MIGRATION_UNAVAILABLE ], $response->get_data() );
	}

	public function test_start_migration_schedules_the_job() {
		$this->login_as_role( 'shop_manager' );
		$this->job->method( 'can_schedule' )->with( [ 1 ] )->willReturn( true );
		$this->job->expects( $this->once() )->method( 'schedule' );

		$response = $this->do_request( self::ROUTE, 'POST' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals(
			[
				'status'  => 'success',
				'message' => 'The MPN copy has started.',
			],
			$response->get_data()
		);
	}

	public function test_start_migration_fails_when_the_job_cannot_be_scheduled() {
		$this->login_as_role( 'shop_manager' );
		$this->job->method( 'can_schedule' )->willReturn( false );
		$this->job->expects( $this->never() )->method( 'schedule' );

		$response = $this->do_request( self::ROUTE, 'POST' );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals(
			[
				'status'  => 'error',
				'message' => 'The MPN copy can\'t be scheduled. It may already be running, or this WooCommerce version has no MPN field.',
			],
			$response->get_data()
		);
	}

	public function test_requests_from_anonymous_users_are_rejected() {
		wp_set_current_user( 0 );
		$this->job->expects( $this->never() )->method( 'schedule' );

		$this->assertEquals( 401, $this->do_request( self::ROUTE )->get_status() );
		$this->assertEquals( 401, $this->do_request( self::ROUTE, 'POST' )->get_status() );
	}

	public function test_requests_from_users_who_cannot_manage_woocommerce_are_rejected() {
		$this->login_as_role( 'customer' );
		$this->job->expects( $this->never() )->method( 'schedule' );

		$this->assertEquals( 403, $this->do_request( self::ROUTE )->get_status() );
		$this->assertEquals( 403, $this->do_request( self::ROUTE, 'POST' )->get_status() );
	}

	/**
	 * The status a store gets, which is always unavailable without a core MPN field.
	 *
	 * @param string $status Status with a core MPN field.
	 *
	 * @return string
	 */
	private function with_core_mpn( string $status ): string {
		return method_exists( WC_Product::class, 'get_mpn' ) ? $status : MigrateMPN::MPN_MIGRATION_UNAVAILABLE;
	}
}
