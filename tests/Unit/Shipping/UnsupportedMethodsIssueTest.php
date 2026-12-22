<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Settings as GoogleSettings;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingZone;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\UnsupportedMethodsIssue;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use DateTime;
use Error;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Shipping_Method;
use WC_Shipping_Zone;

/**
 * Class UnsupportedMethodsIssueTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping
 */
class UnsupportedMethodsIssueTest extends UnitTest {

	/** @var MockObject|MerchantCenterService $merchant_center */
	protected $merchant_center;

	/** @var MockObject|GoogleSettings $google_settings */
	protected $google_settings;

	/** @var MockObject|MarketService $market_service */
	protected $market_service;

	/** @var MockObject|ShippingZone $shipping_zone */
	protected $shipping_zone;

	/** @var UnsupportedMethodsIssue $issue */
	protected $issue;

	public function test_adds_one_warning_that_names_the_unsupported_methods() {
		$this->mock_sync_ready_flags( true, true, true );

		$zone = $this->create_zone( 'Benelux' );
		$this->shipping_zone->expects( $this->once() )
			->method( 'get_unsupported_methods' )
			->with( [ 'NL', 'BE' ] )
			->willReturn(
				[
					[
						'method' => $this->create_method( '<b>Parcel</b>' ),
						'zone'   => $zone,
					],
					[
						'method' => $this->create_method( '<b>Parcel</b>' ),
						'zone'   => $zone,
					],
					// Not every shipping method has a title.
					[
						'method' => (object) [ 'id' => 'untitled_method' ],
						'zone'   => $zone,
					],
				]
			);

		$existing_issue = [ 'code' => 'existing_issue' ];
		$issues         = $this->issue->maybe_add_issue( [ $existing_issue ], new DateTime( '2026-07-09 11:00:00' ) );

		$this->assertCount( 2, $issues );
		$this->assertSame( $existing_issue, $issues[0] );
		$this->assertSame( 'unsupported_shipping_methods', $issues[1]['code'] );
		$this->assertSame( MerchantStatuses::SEVERITY_WARNING, $issues[1]['severity'] );
		$this->assertSame( MerchantStatuses::TYPE_ACCOUNT, $issues[1]['type'] );
		$this->assertSame( '2026-07-09 11:00:00', $issues[1]['created_at'] );
		$this->assertStringContainsString( ': Parcel (Benelux), untitled_method (Benelux).', $issues[1]['action'] );
	}

	public function test_adds_no_issue_when_every_method_has_rates() {
		$this->mock_sync_ready_flags( true, true, true );
		$this->shipping_zone->method( 'get_unsupported_methods' )->willReturn( [] );

		$this->assertSame( [], $this->issue->maybe_add_issue( [], new DateTime() ) );
	}

	/**
	 * @testWith [false, true, true]
	 *           [true, false, true]
	 *           [true, true, false]
	 *
	 * @param bool $mc_connected
	 * @param bool $automatic_rates
	 * @param bool $syncable_markets
	 */
	public function test_does_not_check_the_methods_when_rates_are_not_synced( bool $mc_connected, bool $automatic_rates, bool $syncable_markets ) {
		$this->mock_sync_ready_flags( $mc_connected, $automatic_rates, $syncable_markets );
		$this->shipping_zone->expects( $this->never() )->method( 'get_unsupported_methods' );

		$this->assertSame( [], $this->issue->maybe_add_issue( [], new DateTime() ) );
	}

	public function test_error_in_third_party_code_keeps_the_other_issues() {
		$this->mock_sync_ready_flags( true, true, true );
		$this->shipping_zone->method( 'get_unsupported_methods' )->willThrowException( new Error( 'Broken extension.' ) );

		$errors = [];
		add_action(
			'woocommerce_gla_error',
			function ( $message ) use ( &$errors ) {
				$errors[] = $message;
			}
		);

		$existing_issues = [ [ 'code' => 'existing_issue' ] ];

		$this->assertSame( $existing_issues, $this->issue->maybe_add_issue( $existing_issues, new DateTime() ) );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'Broken extension.', $errors[0] );
	}

	public function test_service_is_registered_in_the_container() {
		// The plugin registers its services when it loads, so the filter has a callback of this class.
		$callbacks = [];
		foreach ( $GLOBALS['wp_filter']['woocommerce_gla_custom_merchant_issues']->callbacks as $priority_callbacks ) {
			foreach ( $priority_callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof UnsupportedMethodsIssue ) {
					$callbacks[] = $callback['function'][1];
				}
			}
		}

		$this->assertSame( [ 'maybe_add_issue' ], $callbacks );
	}

	/**
	 * Mocks the checks that decide whether the shipping rates are synced from WooCommerce.
	 *
	 * @param bool $mc_connected
	 * @param bool $automatic_rates
	 * @param bool $syncable_markets
	 */
	private function mock_sync_ready_flags( bool $mc_connected, bool $automatic_rates, bool $syncable_markets ): void {
		$this->merchant_center->method( 'is_connected' )->willReturn( $mc_connected );
		$this->google_settings->method( 'should_get_shipping_rates_from_woocommerce' )->willReturn( $automatic_rates );
		$this->market_service->method( 'has_syncable_markets' )->willReturn( $syncable_markets );
	}

	/**
	 * @param string $title
	 *
	 * @return MockObject|WC_Shipping_Method
	 */
	private function create_method( string $title ): WC_Shipping_Method {
		$method     = $this->createMock( WC_Shipping_Method::class );
		$method->id = 'parcel';
		$method->method( 'get_title' )->willReturn( $title );

		return $method;
	}

	/**
	 * @param string $name
	 *
	 * @return MockObject|WC_Shipping_Zone
	 */
	private function create_zone( string $name ): WC_Shipping_Zone {
		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->method( 'get_zone_name' )->willReturn( $name );

		return $zone;
	}

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->merchant_center = $this->createMock( MerchantCenterService::class );
		$this->google_settings = $this->createMock( GoogleSettings::class );
		$this->market_service  = $this->createMock( MarketService::class );
		$this->shipping_zone   = $this->createMock( ShippingZone::class );
		$this->market_service->method( 'get_shipping_sync_countries' )->willReturn( [ 'NL', 'BE' ] );

		$this->issue = new UnsupportedMethodsIssue( $this->merchant_center, $this->google_settings, $this->market_service, $this->shipping_zone );
	}
}
