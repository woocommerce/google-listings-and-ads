<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionScheduler;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountShippingSettingsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Settings;
use Automattic\WooCommerce\GoogleListingsAndAds\Integration\WPML;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateShippingSettings;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\WCProductInputAdapter;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\LocationRatesProcessor;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingZone;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\SyncerHooks;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\UnsupportedMethodsIssue;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ZoneLocationsParser;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ZoneMethodsParser;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\ThirdPartyShippingMethodStub;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Container;
use DateTime;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;
use Throwable;
use TypeError;
use WC_Countries;
use WC_Helper_Product;
use WC_Product;
use WC_Shipping_Zone;

/**
 * Class ThirdPartyShippingMethodTest
 *
 * Runs the shipping settings sync with real WooCommerce shipping zones and products, and a shipping extension that uses
 * the integration described in docs/shipping-extensions.md. Only the connection to Google is mocked.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping
 */
class ThirdPartyShippingMethodTest extends UnitTest {

	private const COUNTRIES = [ 'NL', 'DE' ];

	/** @var MockObject|ActionScheduler $action_scheduler */
	protected $action_scheduler;

	/** @var MockObject|MerchantCenterService $merchant_center */
	protected $merchant_center;

	/** @var MockObject|MarketService $market_service */
	protected $market_service;

	/** @var MockObject|MapiAccountShippingSettingsService $shipping_settings_service */
	protected $shipping_settings_service;

	/** @var array[]|null $synced_services The shipping services of the last sync, or null when it sent none. */
	protected $synced_services = null;

	/** @var WC_Shipping_Zone $zone */
	protected $zone;

	public function test_products_in_different_packages_get_their_own_rate_per_country() {
		$this->integrate_extension();
		$this->sync();

		$small_product = $this->create_product( '1' );
		$large_product = $this->create_product( '12' );

		$this->assertSame( 4.95, $this->get_synced_rate( $small_product, 'NL' ) );
		$this->assertSame( 9.95, $this->get_synced_rate( $large_product, 'NL' ) );
		$this->assertSame( 7.5, $this->get_synced_rate( $small_product, 'DE' ) );
		$this->assertSame( 14.25, $this->get_synced_rate( $large_product, 'DE' ) );
	}

	public function test_changed_rates_are_synced_after_the_extension_reports_the_change() {
		$this->integrate_extension();
		$this->sync();
		$product = $this->create_product( '1' );

		$job = $this->create_job();
		$this->register_syncer_hooks( $job );
		$this->action_scheduler->expects( $this->once() )
			->method( 'schedule_immediate' )
			->with( $job->get_process_item_hook() );

		$rates                     = get_option( ThirdPartyShippingMethodStub::RATES_OPTION );
		$rates['NL']['acme-box-s'] = 5.95;
		update_option( ThirdPartyShippingMethodStub::RATES_OPTION, $rates );
		do_action( 'woocommerce_gla_shipping_rates_changed' );

		$this->sync();
		$this->assertSame( 5.95, $this->get_synced_rate( $product, 'NL' ) );
	}

	public function test_removed_rates_are_removed_from_google() {
		$this->integrate_extension();
		$this->sync();
		$this->assertCount( 2, $this->get_rate_groups( 'NL' ) );
		$this->assertCount( 2, $this->get_rate_groups( 'DE' ) );

		// One package and one country less.
		update_option( ThirdPartyShippingMethodStub::RATES_OPTION, [ 'NL' => [ 'acme-box-s' => 4.95 ] ] );
		$this->sync();
		$this->assertCount( 1, $this->get_rate_groups( 'NL' ) );
		$this->assertSame( [], $this->get_rate_groups( 'DE' ) );
	}

	public function test_removed_method_is_removed_from_google() {
		$instance_id = $this->zone->add_shipping_method( 'flat_rate' );
		update_option( "woocommerce_flat_rate_{$instance_id}_settings", [ 'cost' => '6' ] );
		$this->integrate_extension();
		$this->sync();
		$this->assertCount( 3, $this->get_rate_groups( 'NL' ) );

		$job = $this->create_job();
		$this->register_syncer_hooks( $job );
		$this->action_scheduler->expects( $this->once() )
			->method( 'schedule_immediate' )
			->with( $job->get_process_item_hook() );

		foreach ( $this->zone->get_shipping_methods() as $method_instance_id => $method ) {
			if ( ThirdPartyShippingMethodStub::METHOD_ID === $method->id ) {
				$this->zone->delete_shipping_method( $method_instance_id );
			}
		}

		$this->sync();
		$rate_groups = $this->get_rate_groups( 'NL' );
		$this->assertCount( 1, $rate_groups );
		$this->assertSame( '6000000', $rate_groups[0]['singleValue']['flatRate']['amountMicros'] );
	}

	public function test_free_rate_is_synced_as_zero() {
		update_option( ThirdPartyShippingMethodStub::RATES_OPTION, [ 'NL' => [ 'acme-box-s' => 0.0 ] ] );
		$this->integrate_extension();
		$this->sync();

		$rate_groups = $this->get_rate_groups( 'NL' );
		$this->assertCount( 1, $rate_groups );
		$this->assertSame( '0', $rate_groups[0]['singleValue']['flatRate']['amountMicros'] );
		$this->assertSame( [ 'acme-box-s' ], $rate_groups[0]['applicableShippingLabels'] );
		$this->assertSame( [], $this->get_unsupported_methods_issues() );
	}

	public function test_rates_for_other_countries_are_not_synced_and_the_method_is_reported() {
		// A country outside of the zone, one that the merchant doesn't sell to on Google, and one that doesn't exist.
		$this->zone->add_location( 'FR', 'country' );
		$this->zone->save();
		update_option(
			ThirdPartyShippingMethodStub::RATES_OPTION,
			[
				'BE' => [ 'acme-box-s' => 5.0 ],
				'FR' => [ 'acme-box-s' => 6.0 ],
				'XX' => [ 'acme-box-s' => 7.0 ],
			]
		);
		$this->integrate_extension();
		$this->sync();

		$this->assertEmpty( $this->synced_services );
		$this->assertCount( 1, $this->get_unsupported_methods_issues() );
	}

	public function test_method_is_not_reported_when_an_earlier_zone_is_used_for_the_country() {
		$this->zone->set_zone_order( 2 );
		$this->zone->save();

		// These zones have a higher ID, but the merchant put them first.
		foreach ( self::COUNTRIES as $country ) {
			$this->assertCount( 1, $this->get_unsupported_methods_issues() );

			$first_zone = new WC_Shipping_Zone();
			$first_zone->set_zone_name( $country );
			$first_zone->set_zone_order( 1 );
			$first_zone->add_location( $country, 'country' );
			$first_zone->save();
			$first_zone->add_shipping_method( 'flat_rate' );
		}

		$this->assertSame( [], $this->get_unsupported_methods_issues() );
	}

	public function test_warning_uses_the_latest_zones_in_the_same_process() {
		$this->zone->delete();
		$rest_of_the_world = new WC_Shipping_Zone( 0 );
		$rest_of_the_world->add_shipping_method( ThirdPartyShippingMethodStub::METHOD_ID );
		$issue = $this->create_unsupported_methods_issue();
		$this->assertCount( 1, $issue->maybe_add_issue( [], new DateTime() ) );

		// The "Rest of the World" zone is no longer used for the countries that the merchant sells to.
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'New zone' );
		foreach ( self::COUNTRIES as $country ) {
			$zone->add_location( $country, 'country' );
		}
		$zone->save();
		$zone->add_shipping_method( 'flat_rate' );
		$this->assertSame( [], $issue->maybe_add_issue( [], new DateTime() ) );
	}

	public function test_reported_changes_schedule_one_sync_until_it_has_run() {
		$this->action_scheduler = woogle_get_container()->get( ActionScheduler::class );
		$hook                   = $this->create_job()->get_process_item_hook();

		// Other requests have their own instances of the services.
		$this->register_syncer_hooks( $this->create_job() );
		$this->register_syncer_hooks( $this->create_job() );
		do_action( 'woocommerce_gla_shipping_rates_changed' );
		do_action( 'woocommerce_gla_shipping_rates_changed' );
		$this->assertSame( 1, $this->count_pending_actions( $hook ) );

		// The sync has run, and the same process reports another change.
		as_unschedule_all_actions( $hook );
		$this->assertSame( 0, $this->count_pending_actions( $hook ) );
		do_action( 'woocommerce_gla_shipping_rates_changed' );
		$this->assertSame( 1, $this->count_pending_actions( $hook ) );
	}

	public function test_second_sync_in_the_same_process_sends_the_latest_rates() {
		$this->integrate_extension();
		$product = $this->create_product( '1' );
		$job     = $this->create_job();

		$job->process_items( [] );
		$this->assertSame( 4.95, $this->get_synced_rate( $product, 'NL' ) );

		update_option( ThirdPartyShippingMethodStub::RATES_OPTION, [ 'NL' => [ 'acme-box-s' => 5.95 ] ] );
		$job->process_items( [] );
		$this->assertSame( 5.95, $this->get_synced_rate( $product, 'NL' ) );
	}

	/**
	 * @dataProvider return_third_party_errors
	 *
	 * @param Throwable $error
	 */
	public function test_failing_extension_keeps_the_rates_at_google_and_is_reported( Throwable $error ) {
		$this->integrate_extension();
		$this->shipping_settings_service->expects( $this->never() )->method( 'insert_shipping_settings' );

		$options = $this->createMock( OptionsInterface::class );
		$options->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->with( OptionsInterface::SHIPPING_SYNC_FAILURE, $this->callback( fn( $failure ) => 'Broken extension.' === $failure['message'] ) );
		$job = $this->create_job();
		$job->set_options_object( $options );

		// The first zone has rates, and the extension fails in the second one.
		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'Second zone' );
		$zone->set_zone_order( 9 );
		$zone->add_location( 'FR', 'country' );
		$zone->save();
		$zone->add_shipping_method( ThirdPartyShippingMethodStub::METHOD_ID );
		add_filter(
			'woocommerce_gla_handle_shipping_method_to_rates',
			function ( $rates, $method, $zone ) use ( $error ) {
				if ( 'Second zone' === $zone->get_zone_name() ) {
					throw $error;
				}

				return $rates;
			},
			10,
			3
		);

		// The queue can run the retry in the same process, with the same instances of the services.
		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$message = null;
			try {
				$job->process_items( [] );
			} catch ( Exception $exception ) {
				$message = $exception->getMessage();
			}
			$this->assertSame( 'Broken extension.', $message );
		}
	}

	/**
	 * @return array
	 */
	public function return_third_party_errors(): array {
		return [
			'exception' => [ new Exception( 'Broken extension.' ) ],
			'PHP error' => [ new TypeError( 'Broken extension.' ) ],
		];
	}

	public function test_core_methods_in_the_same_zone_keep_their_rates() {
		$instance_id = $this->zone->add_shipping_method( 'flat_rate' );
		update_option( "woocommerce_flat_rate_{$instance_id}_settings", [ 'cost' => '6' ] );

		$this->sync();
		$rate_groups_without_extension = $this->get_rate_groups( 'NL' );

		$this->integrate_extension();
		$this->sync();
		$rate_groups_with_extension = $this->get_rate_groups( 'NL' );

		$this->assertCount( 1, $rate_groups_without_extension );
		$this->assertCount( 3, $rate_groups_with_extension );
		// The rate for all other products has no labels, and Google needs it to be the last one.
		$this->assertSame( $rate_groups_without_extension[0], end( $rate_groups_with_extension ) );
		$this->assertArrayNotHasKey( 'applicableShippingLabels', end( $rate_groups_with_extension ) );
	}

	public function test_method_without_integration_is_reported_and_not_synced_as_free_shipping() {
		$this->sync();
		$this->assertEmpty( $this->synced_services );

		$issues = $this->get_unsupported_methods_issues();
		$this->assertCount( 1, $issues );
		$this->assertStringContainsString( 'Test parcel (Europe)', $issues[0]['action'] );

		$this->integrate_extension();
		$this->assertSame( [], $this->get_unsupported_methods_issues() );
	}

	/**
	 * Hooks up the shipping extension, in the same way as the example in docs/shipping-extensions.md.
	 */
	private function integrate_extension(): void {
		add_filter(
			'woocommerce_gla_handle_shipping_method_to_rates',
			function ( $rates, $method ) {
				if ( ThirdPartyShippingMethodStub::METHOD_ID !== $method->id ) {
					return $rates;
				}

				foreach ( get_option( ThirdPartyShippingMethodStub::RATES_OPTION ) as $country => $box_rates ) {
					foreach ( $box_rates as $label => $cost ) {
						$rate = new ShippingRate( $cost );
						$rate->set_applicable_countries( [ $country ] );
						$rate->set_applicable_classes( [ $label ] );
						$rates[] = $rate;
					}
				}

				return $rates;
			},
			10,
			2
		);

		add_filter(
			'woocommerce_gla_product_attribute_values',
			function ( $attributes, $product ) {
				$attributes['shippingLabel'] = $product->get_weight() > 10 ? 'acme-box-l' : 'acme-box-s';

				return $attributes;
			},
			10,
			2
		);
	}

	/**
	 * Runs the job that syncs the shipping settings. It gets new services, like it would in a new request.
	 */
	private function sync(): void {
		$this->synced_services = null;
		$this->create_job()->process_items( [] );
	}

	/**
	 * @return UpdateShippingSettings
	 */
	private function create_job(): UpdateShippingSettings {
		$job = new UpdateShippingSettings(
			$this->action_scheduler,
			$this->createMock( ActionSchedulerJobMonitor::class ),
			$this->merchant_center,
			$this->create_google_settings(),
			$this->market_service,
			$this->createMock( MerchantStatuses::class )
		);
		$job->set_options_object( $this->createMock( OptionsInterface::class ) );

		return $job;
	}

	/**
	 * @return Settings
	 */
	private function create_google_settings(): Settings {
		$options = $this->createMock( OptionsInterface::class );
		$options->method( 'get' )->willReturnCallback(
			function ( $key, $fallback = null ) {
				switch ( $key ) {
					case OptionsInterface::MERCHANT_CENTER:
						return [ 'shipping_rate' => 'automatic' ];
					case OptionsInterface::MERCHANT_ID:
						return 1234567890;
					default:
						return $fallback;
				}
			}
		);

		$container = new Container();
		$container->addShared( MarketService::class, $this->market_service );
		$container->addShared( OptionsInterface::class, $options );
		$container->addShared( WC::class, new WC( new WC_Countries() ) );
		$container->addShared( WPML::class, $this->createMock( WPML::class ) );
		$container->addShared( ShippingZone::class, $this->create_shipping_zone_service() );
		$container->addShared( MapiAccountShippingSettingsService::class, $this->shipping_settings_service );

		// The parent class keeps the shipping times of the first test that reads them.
		$settings = $this->getMockBuilder( Settings::class )->onlyMethods( [ 'get_shipping_times' ] )->getMock();
		$settings->method( 'get_shipping_times' )->willReturn(
			array_fill_keys(
				self::COUNTRIES,
				[
					'time'     => 1,
					'max_time' => 3,
				]
			)
		);
		$settings->set_container( $container );

		return $settings;
	}

	/**
	 * @return ShippingZone
	 */
	private function create_shipping_zone_service(): ShippingZone {
		$wc = new WC( new WC_Countries() );

		return new ShippingZone(
			$wc,
			woogle_get_container()->get( ZoneLocationsParser::class ),
			new ZoneMethodsParser( $wc ),
			new LocationRatesProcessor()
		);
	}

	/**
	 * @param string $hook
	 *
	 * @return int
	 */
	private function count_pending_actions( string $hook ): int {
		return count(
			$this->action_scheduler->search(
				[
					'hook'   => $hook,
					'status' => 'pending',
				],
				'ids'
			)
		);
	}

	/**
	 * @param UpdateShippingSettings $job
	 */
	private function register_syncer_hooks( UpdateShippingSettings $job ): void {
		$job_repository = $this->createMock( JobRepository::class );
		$job_repository->method( 'get' )->with( UpdateShippingSettings::class )->willReturn( $job );

		( new SyncerHooks( $this->merchant_center, $this->create_google_settings(), $job_repository ) )->register();
	}

	/**
	 * @return array[]
	 */
	private function get_unsupported_methods_issues(): array {
		return $this->create_unsupported_methods_issue()->maybe_add_issue( [], new DateTime() );
	}

	/**
	 * @return UnsupportedMethodsIssue
	 */
	private function create_unsupported_methods_issue(): UnsupportedMethodsIssue {
		return new UnsupportedMethodsIssue(
			$this->merchant_center,
			$this->create_google_settings(),
			$this->market_service,
			$this->create_shipping_zone_service()
		);
	}

	/**
	 * @param string $weight
	 *
	 * @return WC_Product
	 */
	private function create_product( string $weight ): WC_Product {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_virtual( false );
		$product->set_weight( $weight );
		$product->save();

		return $product;
	}

	/**
	 * Returns the rate groups that were synced for a country.
	 *
	 * @param string $country
	 *
	 * @return array[]
	 */
	private function get_rate_groups( string $country ): array {
		foreach ( (array) $this->synced_services as $service ) {
			if ( [ $country ] === $service['deliveryCountries'] ) {
				return $service['rateGroups'];
			}
		}

		return [];
	}

	/**
	 * Returns the synced shipping rate that Google finds for a product, by its shipping label.
	 *
	 * @param WC_Product $product
	 * @param string     $country
	 *
	 * @return float|null
	 */
	private function get_synced_rate( WC_Product $product, string $country ): ?float {
		$attributes = ( new WCProductInputAdapter( $product, $country ) )->get_product_input()->get_attributes();

		foreach ( $this->get_rate_groups( $country ) as $rate_group ) {
			if ( in_array( $attributes['shippingLabel'], $rate_group['applicableShippingLabels'], true ) ) {
				return (int) $rate_group['singleValue']['flatRate']['amountMicros'] / 1000000;
			}
		}

		return null;
	}

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter(
			'woocommerce_shipping_methods',
			function ( $methods ) {
				$methods[ ThirdPartyShippingMethodStub::METHOD_ID ] = ThirdPartyShippingMethodStub::class;

				return $methods;
			}
		);
		update_option(
			ThirdPartyShippingMethodStub::RATES_OPTION,
			[
				'NL' => [
					'acme-box-s' => 4.95,
					'acme-box-l' => 9.95,
				],
				'DE' => [
					'acme-box-s' => 7.5,
					'acme-box-l' => 14.25,
				],
			]
		);

		$this->zone = new WC_Shipping_Zone();
		$this->zone->set_zone_name( 'Europe' );
		foreach ( self::COUNTRIES as $country ) {
			$this->zone->add_location( $country, 'country' );
		}
		$this->zone->save();
		$this->zone->add_shipping_method( ThirdPartyShippingMethodStub::METHOD_ID );

		$this->action_scheduler = $this->createMock( ActionScheduler::class );
		$this->merchant_center  = $this->createMock( MerchantCenterService::class );
		$this->merchant_center->method( 'is_connected' )->willReturn( true );

		$this->market_service = $this->createMock( MarketService::class );
		$this->market_service->method( 'has_syncable_markets' )->willReturn( true );
		$this->market_service->method( 'get_shipping_sync_countries' )->willReturn( self::COUNTRIES );
		$this->market_service->method( 'get_participating_markets' )->willReturn( [] );
		$this->market_service->method( 'get_participating_currencies' )->willReturn( [] );
		$this->market_service->method( 'get_primary_market' )->willReturn( [ 'countries' => self::COUNTRIES ] );

		$this->shipping_settings_service = $this->createMock( MapiAccountShippingSettingsService::class );
		$this->shipping_settings_service->method( 'insert_shipping_settings' )->willReturnCallback(
			function ( array $settings ) {
				$this->synced_services = $settings['services'];

				return [];
			}
		);
	}
}
