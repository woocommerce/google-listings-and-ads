<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiException;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountRegionsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountShippingSettingsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Settings;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Query\ShippingRateQuery;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Query\ShippingTimeQuery;
use Automattic\WooCommerce\GoogleListingsAndAds\Integration\WPML;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\TargetAudience;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\CountryZone;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter\DBShippingSettingsAdapter;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter\WCShippingSettingsAdapter;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\LocationRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeRange;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingLocation;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingZone;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Container;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionClass;
use ReflectionMethod;

defined( 'ABSPATH' ) || exit;

/**
 * Class SettingsTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google
 */
class SettingsTest extends UnitTest {

	/** @var MockObject|MapiAccountRegionsService */
	protected $regions_service;

	/** @var MockObject|MapiAccountShippingSettingsService */
	protected $shipping_service;

	/** @var MockObject|MarketService */
	protected $market_service;

	/** @var MockObject|OptionsInterface */
	protected $options;

	/** @var MockObject|WC */
	protected $wc_proxy;

	/** @var MockObject|TargetAudience */
	protected $target_audience;

	/** @var MockObject|ShippingTimeQuery */
	protected $shipping_time_query;

	/** @var MockObject|ShippingRateQuery */
	protected $shipping_rate_query;

	/** @var MockObject|ShippingZone */
	protected $shipping_zone;

	/** @var MockObject|WPML */
	protected $wpml;

	/** @var bool Whether the WPML mock converts amounts; false leaves only the fixed rate. */
	protected $wpml_can_convert = true;

	/** @var Container */
	protected $container;

	/** @var Settings */
	protected $settings;

	public function setUp(): void {
		parent::setUp();

		$this->regions_service     = $this->createMock( MapiAccountRegionsService::class );
		$this->shipping_service    = $this->createMock( MapiAccountShippingSettingsService::class );
		$this->market_service      = $this->createMock( MarketService::class );
		$this->options             = $this->createMock( OptionsInterface::class );
		$this->wc_proxy            = $this->createMock( WC::class );
		$this->target_audience     = $this->createMock( TargetAudience::class );
		$this->shipping_time_query = $this->createMock( ShippingTimeQuery::class );
		$this->shipping_rate_query = $this->createMock( ShippingRateQuery::class );
		$this->shipping_zone       = $this->createMock( ShippingZone::class );

		// Amounts convert one-to-one so currency assertions stay readable;
		// tests exercising WPML conversion arithmetic live in the adapter tests.
		$this->wpml = $this->createMock( WPML::class );
		$this->wpml->method( 'convert_amount' )->willReturnCallback(
			function ( float $amount ): ?float {
				return $this->wpml_can_convert ? $amount : null;
			}
		);

		// Mirrors MarketService::get_participating_currencies() with every
		// configured currency treated as convertible.
		$this->market_service->method( 'get_participating_currencies' )->willReturnCallback(
			static function ( array $market ): array {
				$configured = is_array( $market['currency'] ?? null ) ? $market['currency'] : [];

				return array_values( array_unique( array_filter( array_map( 'strval', $configured ) ) ) );
			}
		);

		$this->container = new Container();
		$this->container->addShared( MapiAccountRegionsService::class, $this->regions_service );
		$this->container->addShared( MapiAccountShippingSettingsService::class, $this->shipping_service );
		$this->container->addShared( MarketService::class, $this->market_service );
		$this->container->addShared( OptionsInterface::class, $this->options );
		$this->container->addShared( WC::class, $this->wc_proxy );
		$this->container->addShared( TargetAudience::class, $this->target_audience );
		$this->container->addShared( ShippingTimeQuery::class, $this->shipping_time_query );
		$this->container->addShared( ShippingRateQuery::class, $this->shipping_rate_query );
		$this->container->addShared( ShippingZone::class, $this->shipping_zone );
		$this->container->addShared( WPML::class, $this->wpml );

		$this->settings = new Settings();
		$this->settings->set_container( $this->container );
	}

	/**
	 * Invoke the protected sync_shipping_regions().
	 *
	 * @param array $regions
	 */
	protected function sync_regions( array $regions ): void {
		$method = new ReflectionMethod( Settings::class, 'sync_shipping_regions' );
		$method->setAccessible( true );
		$method->invoke( $this->settings, $regions );
	}

	public function test_sync_shipping_regions_noop_when_empty() {
		$this->regions_service->expects( $this->never() )->method( 'insert_region' );
		$this->regions_service->expects( $this->never() )->method( 'update_region' );

		$this->sync_regions( [] );
	}

	public function test_sync_shipping_regions_inserts_new_regions() {
		$region = [ 'displayName' => '90210' ];

		$this->regions_service->expects( $this->once() )
			->method( 'insert_region' )
			->with( '90210', $region );
		$this->regions_service->expects( $this->never() )
			->method( 'update_region' );

		$this->sync_regions( [ '90210' => $region ] );
	}

	public function test_sync_shipping_regions_updates_existing_region_on_400() {
		$region = [ 'displayName' => '90210' ];

		$this->regions_service->expects( $this->once() )
			->method( 'insert_region' )
			->willThrowException( new MerchantApiException( 400, [], __METHOD__ ) );
		$this->regions_service->expects( $this->once() )
			->method( 'update_region' )
			->with( '90210', $region, 'displayName,postalCodeArea' );

		$this->sync_regions( [ '90210' => $region ] );
	}

	public function test_sync_shipping_regions_rethrows_non_400() {
		$this->regions_service->expects( $this->once() )
			->method( 'insert_region' )
			->willThrowException( new MerchantApiException( 401, [], __METHOD__ ) );
		$this->regions_service->expects( $this->never() )
			->method( 'update_region' );

		$this->expectException( MerchantApiException::class );
		$this->sync_regions( [ '90210' => [ 'displayName' => '90210' ] ] );
	}

	public function test_should_sync_shipping_returns_true_when_market_service_has_syncable_markets(): void {
		$this->market_service->method( 'has_syncable_markets' )->willReturn( true );

		$this->assertTrue( $this->invoke( 'should_sync_shipping' ) );
	}

	public function test_should_sync_shipping_returns_false_when_market_service_has_no_syncable_markets(): void {
		$this->market_service->method( 'has_syncable_markets' )->willReturn( false );

		$this->assertFalse( $this->invoke( 'should_sync_shipping' ) );
	}

	public function test_generate_shipping_settings_produces_db_adapter_with_per_country_currency(): void {
		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'primary' => [
					'country'       => 'US',
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'flat',
					'shipping_time' => 'flat',
				],
				'fr'      => [
					'country'       => 'FR',
					'currency'      => [ 'EUR' ],
					'shipping_rate' => 'flat',
					'shipping_time' => 'flat',
				],
			]
		);

		$this->options->method( 'get' )->willReturnCallback(
			function ( $key, $fallback = null ) {
				switch ( $key ) {
					case OptionsInterface::MERCHANT_CENTER:
						return [ 'shipping_rate' => 'flat' ];
					case OptionsInterface::MERCHANT_ID:
						return 1234567890;
					default:
						return $fallback;
				}
			}
		);
		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 2,
				],
				'FR' => [
					'time'     => 2,
					'max_time' => 4,
				],
			]
		);
		$this->shipping_rate_query->method( 'get_results' )->willReturn(
			[
				[
					'country' => 'US',
					'rate'    => 10,
					'options' => [],
				],
				[
					'country' => 'FR',
					'rate'    => 5,
					'options' => [],
				],
			]
		);

		$adapter = $this->invoke( 'generate_shipping_settings' );

		$this->assertInstanceOf( DBShippingSettingsAdapter::class, $adapter );

		$by_country = [];
		foreach ( $adapter->get_services() as $service ) {
			$by_country[ $service['deliveryCountries'][0] ] = $service;
		}

		$this->assertSame( 'USD', $by_country['US']['currencyCode'] );
		$this->assertSame( 'EUR', $by_country['FR']['currencyCode'] );
	}

	/**
	 * The shipping method is global, so MarketService::get_markets() returns the same
	 * method for every market (GOOWOO-773) — a mix of `manual` and non-`manual` markets
	 * is no longer representable. When the global method is `manual`, every market is
	 * skipped and the currency map is empty. build_country_currency_map keeps the guard
	 * defensively so a stray manual market can never leak into the synced services.
	 */
	public function test_generate_shipping_settings_skips_manual_markets_from_currency_map(): void {
		$this->market_service->method( 'get_primary_market' )->willReturn(
			[
				'countries'     => [ 'US' ],
				'country'       => null,
				'currency'      => [ 'USD' ],
				'shipping_rate' => 'flat',
			]
		);
		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'primary' => [
					'country'       => null,
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'manual',
					'shipping_time' => 'flat',
				],
				'fr'      => [
					'country'       => 'FR',
					'currency'      => [ 'EUR' ],
					'shipping_rate' => 'manual',
					'shipping_time' => 'flat',
				],
			]
		);

		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );

		$map = $this->invoke( 'build_country_currency_map' );

		$this->assertSame( [ 'US' => [ 'USD' ] ], $map );
	}

	public function test_exchange_rate_map_contains_secondary_markets_with_a_positive_rate(): void {
		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'primary' => [
					'country'       => 'US',
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'flat',
				],
				'fr'      => [
					'country'       => 'FR',
					'currency'      => [ 'EUR' ],
					'exchange_rate' => '0.9',
					'shipping_rate' => 'flat',
				],
			]
		);

		// The primary market never carries a rate, so only the secondary one is mapped.
		$this->assertSame( [ 'FR' => 0.9 ], $this->invoke( 'build_country_exchange_rate_map' ) );
	}

	/**
	 * Markets that cannot use a rate are left out: manual shipping gets no Merchant Center
	 * service at all, and a missing, zero, negative or non-numeric rate is not a rate.
	 */
	public function test_exchange_rate_map_skips_manual_and_non_positive_rates(): void {
		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'manual'      => [
					'country'       => 'DE',
					'exchange_rate' => '1.1',
					'shipping_rate' => 'manual',
				],
				'zero'        => [
					'country'       => 'ES',
					'exchange_rate' => '0',
					'shipping_rate' => 'flat',
				],
				'negative'    => [
					'country'       => 'IT',
					'exchange_rate' => '-1',
					'shipping_rate' => 'flat',
				],
				'not_numeric' => [
					'country'       => 'NL',
					'exchange_rate' => 'abc',
					'shipping_rate' => 'flat',
				],
				'absent'      => [
					'country'       => 'PT',
					'shipping_rate' => 'flat',
				],
				'no_country'  => [
					'country'       => null,
					'exchange_rate' => '2.0',
					'shipping_rate' => 'flat',
				],
			]
		);

		$this->assertSame( [], $this->invoke( 'build_country_exchange_rate_map' ) );
	}

	/**
	 * Without WPML conversion, the market's fixed rate is the only way to price the secondary
	 * market's service, so this fails if the rate never reaches the adapter.
	 */
	public function test_flat_mode_converts_secondary_market_shipping_at_its_fixed_rate_without_wpml(): void {
		$this->wpml_can_convert = false;

		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'primary' => [
					'country'       => 'US',
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'flat',
					'shipping_time' => 'flat',
				],
				'fr'      => [
					'country'       => 'FR',
					'currency'      => [ 'EUR' ],
					'exchange_rate' => '0.9',
					'shipping_rate' => 'flat',
					'shipping_time' => 'flat',
				],
			]
		);

		$this->options->method( 'get' )->willReturnCallback(
			function ( $key, $fallback = null ) {
				switch ( $key ) {
					case OptionsInterface::MERCHANT_CENTER:
						return [ 'shipping_rate' => 'flat' ];
					case OptionsInterface::MERCHANT_ID:
						return 1234567890;
					default:
						return $fallback;
				}
			}
		);
		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 2,
				],
				'FR' => [
					'time'     => 2,
					'max_time' => 4,
				],
			]
		);
		$this->shipping_rate_query->method( 'get_results' )->willReturn(
			[
				[
					'country' => 'US',
					'rate'    => 10,
					'options' => [],
				],
				[
					'country' => 'FR',
					'rate'    => 5,
					'options' => [],
				],
			]
		);

		$adapter = $this->invoke( 'generate_shipping_settings' );

		$this->assertInstanceOf( DBShippingSettingsAdapter::class, $adapter );

		$by_country = [];
		foreach ( $adapter->get_services() as $service ) {
			$by_country[ $service['deliveryCountries'][0] ] = $service;
		}

		$this->assertEqualsCanonicalizing( [ 'US', 'FR' ], array_keys( $by_country ) );

		// The store currency needs no conversion.
		$this->assertSame( 'USD', $by_country['US']['currencyCode'] );
		$this->assertSame( '10000000', $by_country['US']['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );

		// 5 USD at the fixed rate of 0.9.
		$this->assertSame( 'EUR', $by_country['FR']['currencyCode'] );
		$this->assertSame( '4500000', $by_country['FR']['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );
	}

	/**
	 * The automatic path builds its services from WooCommerce shipping zones through a different
	 * adapter, so it needs its own proof that Settings passes the fixed rate through.
	 */
	public function test_automatic_mode_converts_secondary_market_shipping_at_its_fixed_rate_without_wpml(): void {
		$this->wpml_can_convert = false;

		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'primary' => [
					'country'       => null,
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'automatic',
					'shipping_time' => 'flat',
				],
				'fr'      => [
					'country'       => 'FR',
					'currency'      => [ 'EUR' ],
					'feed_label'    => 'FR',
					'exchange_rate' => '0.9',
					'shipping_rate' => 'automatic',
					'shipping_time' => 'flat',
				],
			]
		);

		$this->options->method( 'get' )->willReturnCallback(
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
		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->market_service->method( 'get_shipping_sync_countries' )->willReturn( [ 'US', 'FR' ] );
		$this->shipping_zone->method( 'get_shipping_rates_for_country' )->willReturnCallback(
			static function ( string $country ) {
				return [
					new LocationRate( new ShippingLocation( 1, $country ), new ShippingRate( 10 ) ),
				];
			}
		);
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 3,
				],
				'FR' => [
					'time'     => 0,
					'max_time' => 2,
				],
			]
		);

		$adapter = $this->invoke( 'generate_shipping_settings' );

		$this->assertInstanceOf( WCShippingSettingsAdapter::class, $adapter );

		$by_country = [];
		foreach ( $adapter->get_services() as $service ) {
			$by_country[ $service['deliveryCountries'][0] ] = $service;
		}

		$this->assertArrayHasKey( 'US', $by_country );
		$this->assertArrayHasKey( 'FR', $by_country );

		// 10 USD at the fixed rate of 0.9.
		$this->assertSame( 'EUR', $by_country['FR']['currencyCode'] );
		$this->assertSame( '9000000', $by_country['FR']['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );
	}

	/**
	 * With a non-manual global method every market contributes to the currency map,
	 * each with its own currency.
	 */
	public function test_generate_shipping_settings_includes_every_market_in_currency_map(): void {
		$this->market_service->method( 'get_primary_market' )->willReturn(
			[
				'countries'     => [ 'US' ],
				'country'       => null,
				'currency'      => [ 'USD' ],
				'shipping_rate' => 'flat',
			]
		);
		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'primary' => [
					'country'       => 'US',
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'flat',
					'shipping_time' => 'flat',
				],
				'fr'      => [
					'country'       => 'FR',
					'currency'      => [ 'EUR' ],
					'shipping_rate' => 'flat',
					'shipping_time' => 'flat',
				],
			]
		);

		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );

		$map = $this->invoke( 'build_country_currency_map' );

		$this->assertSame(
			[
				'US' => [ 'USD' ],
				'FR' => [ 'EUR' ],
			],
			$map
		);
	}

	public function test_country_currency_map_includes_primary_countries_with_extra_currencies(): void {
		$this->market_service->method( 'get_primary_market' )->willReturn(
			[
				'countries'     => [ 'US', 'GB' ],
				'country'       => null,
				'currency'      => [ 'USD', 'EUR' ],
				'shipping_rate' => 'flat',
			]
		);
		$this->market_service->method( 'get_participating_markets' )->willReturn( [] );

		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );

		$map = $this->invoke( 'build_country_currency_map' );

		$this->assertSame(
			[
				'US' => [ 'USD', 'EUR' ],
				'GB' => [ 'USD', 'EUR' ],
			],
			$map
		);
	}

	public function test_country_currency_map_lists_every_participating_currency_of_a_market(): void {
		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'ae' => [
					'country'       => 'AE',
					'currency'      => [ 'USD', 'AED' ],
					'shipping_rate' => 'flat',
					'shipping_time' => 'flat',
				],
			]
		);

		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );

		$map = $this->invoke( 'build_country_currency_map' );

		$this->assertSame( [ 'AE' => [ 'USD', 'AED' ] ], $map );
	}

	public function test_flat_mode_leaves_out_service_when_row_currency_conflicts_with_market_currencies(): void {
		// MarketService says FR sells in USD, but the DB row for FR carries EUR
		// amounts. There is no conversion path between the two, so no FR
		// service is synced (a mislabelled or mismatched service would cause
		// disapprovals) and the conflict is reported.
		$reported = [];
		add_action(
			'woocommerce_gla_error',
			function ( $message ) use ( &$reported ) {
				$reported[] = $message;
			}
		);

		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'primary' => [
					'country'       => 'US',
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'flat',
					'shipping_time' => 'flat',
				],
				'fr'      => [
					'country'       => 'FR',
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'flat',
					'shipping_time' => 'flat',
				],
			]
		);

		$this->options->method( 'get' )->willReturnCallback(
			function ( $key, $fallback = null ) {
				switch ( $key ) {
					case OptionsInterface::MERCHANT_CENTER:
						return [ 'shipping_rate' => 'flat' ];
					case OptionsInterface::MERCHANT_ID:
						return 1234567890;
					default:
						return $fallback;
				}
			}
		);
		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 2,
				],
				'FR' => [
					'time'     => 2,
					'max_time' => 4,
				],
			]
		);
		$this->shipping_rate_query->method( 'get_results' )->willReturn(
			[
				[
					'country'  => 'US',
					'currency' => 'USD',
					'rate'     => 10,
					'options'  => [],
				],
				[
					'country'  => 'FR',
					'currency' => 'EUR',
					'rate'     => 5,
					'options'  => [],
				],
			]
		);

		$adapter = $this->invoke( 'generate_shipping_settings' );

		$this->assertInstanceOf( DBShippingSettingsAdapter::class, $adapter );

		$countries = array_map(
			static function ( array $service ): string {
				return $service['deliveryCountries'][0];
			},
			$adapter->get_services()
		);

		$this->assertSame( [ 'US' ], $countries );
		$this->assertCount( 1, $reported );
		$this->assertStringContainsString( 'FR', $reported[0] );
	}

	public function test_generate_shipping_settings_routes_automatic_mode_through_wc_adapter(): void {
		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'primary' => [
					'country'       => 'US',
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'automatic',
					'shipping_time' => 'flat',
				],
			]
		);

		$this->options->method( 'get' )->willReturnCallback(
			function ( $key, $fallback = null ) {
				switch ( $key ) {
					case OptionsInterface::MERCHANT_CENTER:
						return [ 'shipping_rate' => 'automatic' ];
					case OptionsInterface::TARGET_AUDIENCE:
						return [ 'countries' => [ 'US' ] ];
					case OptionsInterface::MERCHANT_ID:
						return 1234567890;
					default:
						return $fallback;
				}
			}
		);

		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->market_service->method( 'get_shipping_sync_countries' )->willReturn( [ 'US' ] );
		$this->shipping_zone->method( 'get_shipping_rates_for_country' )->willReturn( [] );
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 3,
				],
			]
		);
		// Automatic mode is gated, so the DB rate query must never be touched.
		$this->shipping_rate_query->expects( $this->never() )->method( 'get_results' );

		$adapter = $this->invoke( 'generate_shipping_settings' );

		$this->assertInstanceOf( WCShippingSettingsAdapter::class, $adapter );
		$this->assertNotInstanceOf( DBShippingSettingsAdapter::class, $adapter );
	}

	public function test_automatic_mode_builds_services_for_secondary_market_countries(): void {
		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'primary' => [
					'country'       => null,
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'automatic',
					'shipping_time' => 'flat',
				],
				'fr'      => [
					'country'       => 'FR',
					'currency'      => [ 'EUR' ],
					'feed_label'    => 'FR',
					'shipping_rate' => 'automatic',
					'shipping_time' => 'flat',
				],
			]
		);

		$this->options->method( 'get' )->willReturnCallback(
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

		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		// France's country is removed from the target audience when the market
		// is added, so the country list must come from the market-aware method.
		$this->market_service->method( 'get_shipping_sync_countries' )->willReturn( [ 'US', 'FR' ] );
		$this->shipping_zone->method( 'get_shipping_rates_for_country' )->willReturnCallback(
			static function ( string $country ) {
				return [
					new LocationRate( new ShippingLocation( 1, $country ), new ShippingRate( 10 ) ),
				];
			}
		);
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 3,
				],
				'FR' => [
					'time'     => 0,
					'max_time' => 2,
				],
			]
		);

		$adapter = $this->invoke( 'generate_shipping_settings' );

		$countries = array_map(
			static function ( array $service ) {
				return $service['deliveryCountries'][0];
			},
			$adapter->get_services()
		);

		$this->assertContains( 'US', $countries );
		$this->assertContains( 'FR', $countries );

		$by_country = [];
		foreach ( $adapter->get_services() as $service ) {
			$by_country[ $service['deliveryCountries'][0] ] = $service;
		}

		// The France service carries the market's own currency.
		$this->assertSame( 'EUR', $by_country['FR']['currencyCode'] );
	}

	public function test_automatic_mode_sends_the_postcode_zones_of_a_country_as_regions(): void {
		$this->set_up_automatic_shipping_for_us_fr_and_it();

		// Italy and the United States are not asked for: their postcode zones are not sent this way.
		$this->shipping_zone->expects( $this->once() )
			->method( 'get_country_zones' )
			->with( 'FR' )
			->willReturn(
				[
					new CountryZone( CountryZone::SCOPE_COUNTRY, [ new PostcodeRange( '75*' ) ], [ new ShippingRate( 4 ) ] ),
					new CountryZone( CountryZone::SCOPE_COUNTRY, [], [ new ShippingRate( 7 ) ] ),
				]
			);

		$adapter = $this->invoke( 'generate_shipping_settings' );

		$this->assertInstanceOf( WCShippingSettingsAdapter::class, $adapter );

		$by_country = [];
		foreach ( $adapter->get_services() as $service ) {
			$by_country[ $service['deliveryCountries'][0] ] = $service;
		}

		$regions = $adapter->get_regions();
		$this->assertCount( 1, $regions );
		$region_id = (string) array_key_first( $regions );
		$this->assertSame(
			[
				'regionCode'  => 'FR',
				'postalCodes' => [ [ 'begin' => '75*' ] ],
			],
			$regions[ $region_id ]['postalCodeArea']
		);

		$table = $by_country['FR']['rateGroups'][0]['mainTable'];
		$this->assertSame( [ $region_id, 'all other locations' ], $table['rowHeaders']['postalCodeGroupNames'] );
		$this->assertSame( '4000000', $table['rows'][0]['cells'][0]['flatRate']['amountMicros'] );
		$this->assertSame( '7000000', $table['rows'][1]['cells'][0]['flatRate']['amountMicros'] );

		$this->assertSame( '7000000', $by_country['US']['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );
	}

	public function test_automatic_mode_sends_a_country_as_before_when_its_zones_cannot_be_listed(): void {
		$this->set_up_automatic_shipping_for_us_fr_and_it();

		$this->shipping_zone->expects( $this->once() )
			->method( 'get_country_zones' )
			->with( 'FR' )
			->willReturn( null );

		$adapter = $this->invoke( 'generate_shipping_settings' );

		$by_country = [];
		foreach ( $adapter->get_services() as $service ) {
			$by_country[ $service['deliveryCountries'][0] ] = $service;
		}

		$this->assertSame( [], $adapter->get_regions() );
		$this->assertSame( '7000000', $by_country['FR']['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );
		$this->assertSame( '7000000', $by_country['US']['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );
	}

	public function test_flat_mode_does_not_read_the_shipping_zones(): void {
		$primary_market = [
			'countries'     => [ 'US', 'FR' ],
			'currency'      => [ 'USD' ],
			'shipping_rate' => 'flat',
			'shipping_time' => 'flat',
		];
		$this->market_service->method( 'get_participating_markets' )->willReturn( [ 'primary' => $primary_market ] );
		$this->market_service->method( 'get_shipping_sync_countries' )->willReturn( [ 'US', 'FR' ] );
		$this->options->method( 'get' )->willReturnCallback(
			function ( $key, $fallback = null ) {
				switch ( $key ) {
					case OptionsInterface::MERCHANT_CENTER:
						return [ 'shipping_rate' => 'flat' ];
					case OptionsInterface::MERCHANT_ID:
						return 1234567890;
					default:
						return $fallback;
				}
			}
		);
		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 2,
				],
				'FR' => [
					'time'     => 2,
					'max_time' => 4,
				],
			]
		);
		$this->shipping_rate_query->method( 'get_results' )->willReturn(
			[
				[
					'country' => 'FR',
					'rate'    => 5,
					'options' => [],
				],
			]
		);

		$this->shipping_zone->expects( $this->never() )->method( 'get_country_zones' );

		$this->assertInstanceOf( DBShippingSettingsAdapter::class, $this->invoke( 'generate_shipping_settings' ) );
	}

	public function test_flat_mode_excludes_rate_rows_for_excluded_market_countries(): void {
		$this->market_service->method( 'get_participating_markets' )->willReturn(
			[
				'primary' => [
					'country'       => null,
					'currency'      => [ 'USD' ],
					'shipping_rate' => 'flat',
					'shipping_time' => 'flat',
				],
			]
		);
		// France's market is excluded (non-store currency, conversion unavailable),
		// so its rate row must not produce a Merchant Center shipping service.
		$this->market_service->method( 'get_excluded_market_countries' )->willReturn( [ 'FR' ] );

		$this->options->method( 'get' )->willReturnCallback(
			function ( $key, $fallback = null ) {
				switch ( $key ) {
					case OptionsInterface::MERCHANT_CENTER:
						return [ 'shipping_rate' => 'flat' ];
					case OptionsInterface::MERCHANT_ID:
						return 1234567890;
					default:
						return $fallback;
				}
			}
		);
		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 2,
				],
				'FR' => [
					'time'     => 2,
					'max_time' => 4,
				],
			]
		);
		$this->shipping_rate_query->method( 'get_results' )->willReturn(
			[
				[
					'country' => 'US',
					'rate'    => 10,
					'options' => [],
				],
				[
					'country' => 'FR',
					'rate'    => 5,
					'options' => [],
				],
			]
		);

		$adapter = $this->invoke( 'generate_shipping_settings' );

		$countries = array_map(
			static function ( $service ) {
				return $service['deliveryCountries'][0];
			},
			$adapter->get_services()
		);

		$this->assertSame( [ 'US' ], $countries );
	}

	public function test_sync_shipping_skips_insert_when_no_services_are_generated(): void {
		// Zones the plugin cannot read, such as postcode-only ones, yield no rates for the country.
		$this->set_up_automatic_shipping_for_us( [] );

		$this->shipping_service->expects( $this->never() )->method( 'insert_shipping_settings' );

		$skipped = $this->count_skipped_sync_messages();

		$this->assertFalse( $this->settings->sync_shipping() );

		$this->assertSame( 1, $skipped() );
	}

	public function test_sync_shipping_skips_insert_when_no_flat_rate_gives_a_service(): void {
		// The flat rate method: the store's only rate is for a country without a shipping time, so
		// its service is left out and none remains. No test in this class may give this country a
		// shipping time, because Settings::get_shipping_times() keeps its first result.
		$primary_market = [
			'countries'     => [ 'GB' ],
			'currency'      => [ 'GBP' ],
			'shipping_rate' => 'flat',
			'shipping_time' => 'flat',
		];

		$this->market_service->method( 'has_syncable_markets' )->willReturn( true );
		$this->market_service->method( 'get_primary_market' )->willReturn( $primary_market );
		$this->market_service->method( 'get_participating_markets' )->willReturn( [ 'primary' => $primary_market ] );
		$this->market_service->method( 'get_excluded_market_countries' )->willReturn( [] );

		$this->options->method( 'get' )->willReturnCallback(
			function ( $key, $fallback = null ) {
				switch ( $key ) {
					case OptionsInterface::MERCHANT_CENTER:
						return [ 'shipping_rate' => 'flat' ];
					case OptionsInterface::MERCHANT_ID:
						return 1234567890;
					default:
						return $fallback;
				}
			}
		);

		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'GBP' );
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 3,
				],
			]
		);
		$this->shipping_rate_query->method( 'get_results' )->willReturn(
			[
				[
					'country' => 'GB',
					'rate'    => 5,
					'options' => [],
				],
			]
		);

		$this->assertInstanceOf( DBShippingSettingsAdapter::class, $this->invoke( 'generate_shipping_settings' ) );

		$this->shipping_service->expects( $this->never() )->method( 'insert_shipping_settings' );

		$skipped = $this->count_skipped_sync_messages();

		$this->assertFalse( $this->settings->sync_shipping() );

		$this->assertSame( 1, $skipped() );
	}

	public function test_sync_shipping_inserts_the_generated_services(): void {
		$this->set_up_automatic_shipping_for_us(
			[
				new LocationRate( new ShippingLocation( 1, 'US' ), new ShippingRate( 10 ) ),
			]
		);

		$this->shipping_service->expects( $this->once() )
			->method( 'insert_shipping_settings' )
			->with(
				$this->callback(
					static function ( array $settings ): bool {
						return [ 'services' ] === array_keys( $settings )
							&& 1 === count( $settings['services'] )
							&& [ 'US' ] === $settings['services'][0]['deliveryCountries'];
					}
				)
			);

		$skipped = $this->count_skipped_sync_messages();

		$this->assertTrue( $this->settings->sync_shipping() );

		$this->assertSame( 0, $skipped() );
	}

	public function test_sync_shipping_returns_false_when_no_market_needs_a_sync(): void {
		$this->market_service->method( 'has_syncable_markets' )->willReturn( false );

		$this->shipping_service->expects( $this->never() )->method( 'insert_shipping_settings' );

		$skipped = $this->count_skipped_sync_messages();

		$this->assertFalse( $this->settings->sync_shipping() );

		$this->assertSame( 0, $skipped() );
	}

	/**
	 * Starts counting the errors sync_shipping() logs when it skips the sync.
	 *
	 * @return callable(): int Returns the number of errors logged so far.
	 */
	private function count_skipped_sync_messages(): callable {
		$count = 0;

		add_action(
			'woocommerce_gla_error',
			static function ( $message, $method ) use ( &$count ) {
				if ( Settings::class . '::sync_shipping' === $method ) {
					++$count;
				}
			},
			10,
			2
		);

		return static function () use ( &$count ): int {
			return $count;
		};
	}

	/**
	 * Sets up a syncable US store that takes its shipping rates from WooCommerce.
	 *
	 * The country has to be one the earlier tests in this class also give a shipping time,
	 * because Settings::get_shipping_times() keeps its first result for the whole process.
	 *
	 * @param LocationRate[] $location_rates Rates the WooCommerce shipping zones yield for the US.
	 */
	private function set_up_automatic_shipping_for_us( array $location_rates ): void {
		$primary_market = [
			'countries'     => [ 'US' ],
			'currency'      => [ 'USD' ],
			'shipping_rate' => 'automatic',
			'shipping_time' => 'flat',
		];

		$this->market_service->method( 'has_syncable_markets' )->willReturn( true );
		$this->market_service->method( 'get_primary_market' )->willReturn( $primary_market );
		$this->market_service->method( 'get_participating_markets' )->willReturn( [ 'primary' => $primary_market ] );
		$this->market_service->method( 'get_shipping_sync_countries' )->willReturn( [ 'US' ] );

		$this->options->method( 'get' )->willReturnCallback(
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

		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->shipping_zone->method( 'get_shipping_rates_for_country' )->willReturn( $location_rates );
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 3,
				],
			]
		);
	}

	/**
	 * Sets up a store that takes its shipping rates from WooCommerce and syncs the United States, France and
	 * Italy, each with one rate of 7 for the whole country.
	 *
	 * France has postcode rules and a shipping time in the earlier tests of this class (see
	 * set_up_automatic_shipping_for_us() for why that matters); the United States and Italy have no postcode rules.
	 */
	private function set_up_automatic_shipping_for_us_fr_and_it(): void {
		$primary_market = [
			'countries'     => [ 'US', 'FR', 'IT' ],
			'currency'      => [ 'USD' ],
			'shipping_rate' => 'automatic',
			'shipping_time' => 'flat',
		];

		$this->market_service->method( 'get_participating_markets' )->willReturn( [ 'primary' => $primary_market ] );
		$this->market_service->method( 'get_shipping_sync_countries' )->willReturn( [ 'US', 'FR', 'IT' ] );

		$this->options->method( 'get' )->willReturnCallback(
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

		$this->wc_proxy->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->shipping_zone->method( 'get_shipping_rates_for_country' )->willReturnCallback(
			static function ( string $country ) {
				return [
					new LocationRate( new ShippingLocation( 1, $country ), new ShippingRate( 7 ) ),
				];
			}
		);
		$this->shipping_time_query->method( 'get_all_shipping_times' )->willReturn(
			[
				'US' => [
					'time'     => 1,
					'max_time' => 3,
				],
				'FR' => [
					'time'     => 0,
					'max_time' => 2,
				],
			]
		);
	}

	/**
	 * Invokes a protected method on the Settings instance via reflection so we
	 * can test the multi-market gates without exposing internals.
	 *
	 * @param string $method
	 * @return mixed
	 */
	private function invoke( string $method ) {
		$ref = ( new ReflectionClass( Settings::class ) )->getMethod( $method );
		$ref->setAccessible( true );
		return $ref->invoke( $this->settings );
	}
}
