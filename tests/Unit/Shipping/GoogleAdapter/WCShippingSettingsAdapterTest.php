<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping\GoogleAdapter;

use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidValue;
use Automattic\WooCommerce\GoogleListingsAndAds\Integration\WPML;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\CountryRatesCollection;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\CountryZone;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter\PostcodeZonesResolver;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter\WCShippingSettingsAdapter;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingLocation;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\LocationRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeRange;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRegion;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;

/**
 * Class WCShippingSettingsAdapterTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping\GoogleAdapter
 */
class WCShippingSettingsAdapterTest extends UnitTest {
	public function test_creates_rate_group_for_country_postal_rates() {
		$region_1        = new ShippingRegion( '123456', 'US', [ new PostcodeRange( '1000' ) ] );
		$location_1      = new ShippingLocation( 1, 'US', null, $region_1 );
		$location_rate_1 = new LocationRate( $location_1, new ShippingRate( 100 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'          => 'USD',
				'rates_collections' => [
					new CountryRatesCollection( 'US', [ $location_rate_1 ] ),
				],
				'delivery_times'    => [
					'US' => [
						'time'     => 2,
						'max_time' => 3,
					],
				],
			]
		);

		$services = $settings->get_services();

		$this->assertCount( 1, $services );
		$this->assertCount( 1, $services[0]['rateGroups'] );
		$this->assertArrayHasKey( 'postalCodeGroupNames', $services[0]['rateGroups'][0]['mainTable']['rowHeaders'] );
		$this->assertArrayHasKey( '123456', $settings->get_regions() );
	}

	public function test_skips_country_without_delivery_time_and_reports_error() {
		$reported = [];
		add_action(
			'woocommerce_gla_error',
			function ( $message ) use ( &$reported ) {
				$reported[] = $message;
			}
		);

		$location_rate_us = new LocationRate( new ShippingLocation( 1, 'US' ), new ShippingRate( 100 ) );

		// The skipped country's rate is limited to a postcode region, proving
		// its postcode list is excluded along with its prices.
		$au_region        = new ShippingRegion( '654321', 'AU', [ new PostcodeRange( '2000' ) ] );
		$location_rate_au = new LocationRate( new ShippingLocation( 2, 'AU', null, $au_region ), new ShippingRate( 50 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'          => 'USD',
				'rates_collections' => [
					new CountryRatesCollection( 'US', [ $location_rate_us ] ),
					new CountryRatesCollection( 'AU', [ $location_rate_au ] ),
				],
				'delivery_times'    => [
					'US' => [
						'time'     => 2,
						'max_time' => 3,
					],
				],
			]
		);

		$services = $settings->get_services();

		// The country without a shipping time is left out with an error naming
		// it; the remaining country's service still syncs, and the skipped
		// country's postcode region is not sent without its service.
		$this->assertCount( 1, $services );
		$this->assertEquals( 'US', $services[0]['deliveryCountries'][0] );
		$this->assertCount( 0, $settings->get_regions() );
		$this->assertCount( 1, $reported );
		$this->assertStringContainsString( 'AU', $reported[0] );
	}

	public function test_creates_rate_group_for_state_rates() {
		$location_1      = new ShippingLocation( 1, 'US', 'CA' );
		$location_rate_1 = new LocationRate( $location_1, new ShippingRate( 100 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'          => 'USD',
				'rates_collections' => [
					new CountryRatesCollection( 'US', [ $location_rate_1 ] ),
				],
				'delivery_times'    => [
					'US' => [
						'time'     => 2,
						'max_time' => 3,
					],
				],
			]
		);

		$services = $settings->get_services();

		$this->assertCount( 1, $services );
		$this->assertCount( 1, $services[0]['rateGroups'] );
		$this->assertArrayHasKey( 'locations', $services[0]['rateGroups'][0]['mainTable']['rowHeaders'] );
		$this->assertEmpty( $settings->get_regions() );
	}

	public function test_creates_separate_services_per_country_and_min_order_amount() {
		$min_order_rate = new ShippingRate( 0 );
		$min_order_rate->set_min_order_amount( 1000 );

		$location_rate_1 = new LocationRate( new ShippingLocation( 1, 'US' ), new ShippingRate( 100 ) );
		$location_rate_2 = new LocationRate( new ShippingLocation( 1, 'US' ), $min_order_rate );
		$location_rate_3 = new LocationRate( new ShippingLocation( 2, 'AU' ), new ShippingRate( 200 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'          => 'USD',
				'rates_collections' => [
					new CountryRatesCollection( 'US', [ $location_rate_1, $location_rate_2 ] ),
					new CountryRatesCollection( 'AU', [ $location_rate_3 ] ),
				],
				'delivery_times'    => [
					'AU' => [
						'time'     => 1,
						'max_time' => 2,
					],
					'US' => [
						'time'     => 2,
						'max_time' => 3,
					],
				],
			]
		);

		$services = $settings->get_services();

		$this->assertCount( 3, $services );

		$min_order_services = array_filter(
			$services,
			function ( array $service ) {
				return isset( $service['minimumOrderValue'] );
			}
		);
		$this->assertCount( 1, $min_order_services );

		$min_order_service = $min_order_services[ array_key_first( $min_order_services ) ];
		$this->assertEquals( 'US', $min_order_service['deliveryCountries'][0] );
		$this->assertEquals( '1000000000', $min_order_service['minimumOrderValue']['amountMicros'] );
		$this->assertEquals( 'USD', $min_order_service['minimumOrderValue']['currencyCode'] );
	}

	public function test_sets_regions() {
		$region_1        = new ShippingRegion(
			'123456',
			'US',
			[
				new PostcodeRange( '1000' ),
				new PostcodeRange( '2000', '2001' ),
			]
		);
		$location_1      = new ShippingLocation( 1, 'US', null, $region_1 );
		$location_rate_1 = new LocationRate( $location_1, new ShippingRate( 100 ) );

		$region_2        = new ShippingRegion( '234567', 'US', [ new PostcodeRange( '9000', '9001' ) ] );
		$location_2      = new ShippingLocation( 2, 'US', 'CA', $region_2 );
		$location_rate_2 = new LocationRate( $location_2, new ShippingRate( 200 ) );

		$region_3        = new ShippingRegion( '345678', 'AU', [ new PostcodeRange( '9000', '9001' ) ] );
		$location_3      = new ShippingLocation( 3, 'AU', 'NSW', $region_3 );
		$location_rate_3 = new LocationRate( $location_3, new ShippingRate( 300 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'          => 'USD',
				'rates_collections' => [
					new CountryRatesCollection( 'US', [ $location_rate_1, $location_rate_2 ] ),
					new CountryRatesCollection( 'AU', [ $location_rate_3 ] ),
				],
				'delivery_times'    => [
					'AU' => [
						'time'     => 1,
						'max_time' => 2,
					],
					'US' => [
						'time'     => 2,
						'max_time' => 3,
					],
				],
			]
		);

		$regions = $settings->get_regions();

		$this->assertCount( 3, $regions );
		$this->assertEqualSets(
			[
				'123456',
				'234567',
				'345678',
			],
			array_keys( $regions )
		);

		foreach ( $regions as $region_id => $region ) {
			switch ( $region_id ) {
				case '123456':
					$this->assertEquals( 'US', $region['postalCodeArea']['regionCode'] );
					$this->assertCount( 2, $region['postalCodeArea']['postalCodes'] );
					foreach ( $region['postalCodeArea']['postalCodes'] as $postal_code ) {
						if ( '2000' === $postal_code['begin'] ) {
							$this->assertEquals( '2001', $postal_code['end'] );
						} else {
							$this->assertEquals( '1000', $postal_code['begin'] );
						}
					}
					break;
				case '234567':
					$this->assertEquals( 'US', $region['postalCodeArea']['regionCode'] );
					$this->assertCount( 1, $region['postalCodeArea']['postalCodes'] );
					$this->assertEquals( '9000', $region['postalCodeArea']['postalCodes'][0]['begin'] );
					$this->assertEquals( '9001', $region['postalCodeArea']['postalCodes'][0]['end'] );
					break;
				case '345678':
					$this->assertEquals( 'AU', $region['postalCodeArea']['regionCode'] );
					$this->assertCount( 1, $region['postalCodeArea']['postalCodes'] );
					$this->assertEquals( '9000', $region['postalCodeArea']['postalCodes'][0]['begin'] );
					$this->assertEquals( '9001', $region['postalCodeArea']['postalCodes'][0]['end'] );
					break;
				default:
					break;
			}
		}
	}

	public function test_sets_delivery_time_for_country() {
		$location_rate_1 = new LocationRate( new ShippingLocation( 1, 'US' ), new ShippingRate( 100 ) );
		$location_rate_2 = new LocationRate( new ShippingLocation( 2, 'AU' ), new ShippingRate( 200 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'          => 'USD',
				'rates_collections' => [
					new CountryRatesCollection( 'US', [ $location_rate_1 ] ),
					new CountryRatesCollection( 'AU', [ $location_rate_2 ] ),
				],
				'delivery_times'    => [
					'AU' => [
						'time'     => 5,
						'max_time' => 6,
					],
					'US' => [
						'time'     => 10,
						'max_time' => 10,
					],
				],
			]
		);

		$services = $settings->get_services();

		$this->assertCount( 2, $services );

		$us_services = array_filter(
			$services,
			function ( array $service ) {
				return 'US' === $service['deliveryCountries'][0];
			}
		);
		$us_service  = $us_services[ array_key_first( $us_services ) ];
		$this->assertEquals( 10, $us_service['deliveryTime']['minTransitDays'] );
		$this->assertEquals( 10, $us_service['deliveryTime']['maxTransitDays'] );

		$au_services = array_filter(
			$services,
			function ( array $service ) {
				return 'AU' === $service['deliveryCountries'][0];
			}
		);
		$au_service  = $au_services[ array_key_first( $au_services ) ];
		$this->assertEquals( 5, $au_service['deliveryTime']['minTransitDays'] );
		$this->assertEquals( 6, $au_service['deliveryTime']['maxTransitDays'] );
	}

	public function test_sets_the_currency_provided() {
		$location_rate_1 = new LocationRate( new ShippingLocation( 1, 'US' ), new ShippingRate( 100 ) );
		$location_rate_2 = new LocationRate( new ShippingLocation( 2, 'AU' ), new ShippingRate( 200 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'          => 'EUR',
				'rates_collections' => [
					new CountryRatesCollection( 'US', [ $location_rate_1 ] ),
					new CountryRatesCollection( 'AU', [ $location_rate_2 ] ),
				],
				'delivery_times'    => [
					'AU' => [
						'time'     => 5,
						'max_time' => 6,
					],
					'US' => [
						'time'     => 10,
						'max_time' => 10,
					],
				],
			]
		);

		$this->assertCount( 2, $settings->get_services() );
		$this->assertEquals( 'EUR', $settings->get_services()[0]['currencyCode'] );
		$this->assertEquals( 'EUR', $settings->get_services()[1]['currencyCode'] );
	}

	public function test_fails_if_no_rates_collections_provided() {
		$this->expectException( InvalidValue::class );

		new WCShippingSettingsAdapter(
			[
				'currency'       => 'USD',
				'delivery_times' => [
					'US' => [
						'time'     => 1,
						'max_time' => 1,
					],
				],
			]
		);
	}

	public function test_fails_if_no_currency_provided() {
		$this->expectException( InvalidValue::class );

		new WCShippingSettingsAdapter(
			[
				'rates_collections' => [ new CountryRatesCollection( 'US', [] ) ],
				'delivery_times'    => [
					'US' => [
						'time'     => 1,
						'max_time' => 1,
					],
				],
			]
		);
	}

	public function test_fails_if_no_delivery_times_provided() {
		$this->expectException( InvalidValue::class );

		new WCShippingSettingsAdapter(
			[
				'currency'          => 'USD',
				'rates_collections' => [ new CountryRatesCollection( 'US', [] ) ],
			]
		);
	}

	public function test_fails_if_invalid_rates_collections_provided() {
		$this->expectException( InvalidValue::class );

		new WCShippingSettingsAdapter(
			[
				'currency'          => 'USD',
				'delivery_times'    => [
					'US' => [
						'time'     => 1,
						'max_time' => 1,
					],
				],
				'rates_collections' => [ new \stdClass() ],
			]
		);
	}

	public function test_country_currency_map_overrides_per_service_currency() {
		$min_order_rate = new ShippingRate( 0 );
		$min_order_rate->set_min_order_amount( 1000 );

		$us_rate = new LocationRate( new ShippingLocation( 1, 'US' ), new ShippingRate( 100 ) );
		$fr_rate = new LocationRate( new ShippingLocation( 2, 'FR' ), new ShippingRate( 50 ) );
		$fr_min  = new LocationRate( new ShippingLocation( 2, 'FR' ), $min_order_rate );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'             => 'USD',
				'country_currency_map' => [
					'FR' => 'EUR',
				],
				'wpml'                 => $this->create_wpml_doubling_converter(),
				'rates_collections'    => [
					new CountryRatesCollection( 'US', [ $us_rate ] ),
					new CountryRatesCollection( 'FR', [ $fr_rate, $fr_min ] ),
				],
				'delivery_times'       => [
					'US' => [
						'time'     => 1,
						'max_time' => 1,
					],
					'FR' => [
						'time'     => 1,
						'max_time' => 1,
					],
				],
			]
		);

		$services   = $settings->get_services();
		$by_country = [];
		foreach ( $services as $service ) {
			$by_country[ $service['deliveryCountries'][0] ][] = $service;
		}

		$this->assertNotEmpty( $by_country['US'] );
		$this->assertNotEmpty( $by_country['FR'] );

		foreach ( $by_country['US'] as $service ) {
			$this->assertEquals( 'USD', $service['currencyCode'] );
			if ( isset( $service['minimumOrderValue'] ) ) {
				$this->assertEquals( 'USD', $service['minimumOrderValue']['currencyCode'] );
			}
		}

		foreach ( $by_country['FR'] as $service ) {
			$this->assertEquals( 'EUR', $service['currencyCode'] );
			if ( isset( $service['minimumOrderValue'] ) ) {
				$this->assertEquals( 'EUR', $service['minimumOrderValue']['currencyCode'] );
			}
		}
	}

	public function test_rate_group_prices_use_the_service_currency_for_overridden_countries() {
		$fr_country_rate = new LocationRate( new ShippingLocation( 2, 'FR' ), new ShippingRate( 50 ) );

		$fr_region        = new ShippingRegion( '654321', 'FR', [ new PostcodeRange( '75000' ) ] );
		$fr_postcode_rate = new LocationRate( new ShippingLocation( 2, 'FR', null, $fr_region ), new ShippingRate( 60 ) );

		$fr_state_rate = new LocationRate( new ShippingLocation( 2, 'FR', 'IDF' ), new ShippingRate( 70 ) );

		$us_country_rate = new LocationRate( new ShippingLocation( 1, 'US' ), new ShippingRate( 100 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'             => 'USD',
				'country_currency_map' => [
					'FR' => 'EUR',
				],
				'wpml'                 => $this->create_wpml_doubling_converter(),
				'rates_collections'    => [
					new CountryRatesCollection( 'US', [ $us_country_rate ] ),
					new CountryRatesCollection( 'FR', [ $fr_country_rate, $fr_postcode_rate, $fr_state_rate ] ),
				],
				'delivery_times'       => [
					'US' => [
						'time'     => 1,
						'max_time' => 1,
					],
					'FR' => [
						'time'     => 1,
						'max_time' => 1,
					],
				],
			]
		);

		foreach ( $settings->get_services() as $service ) {
			$expected_currency = 'FR' === $service['deliveryCountries'][0] ? 'EUR' : 'USD';

			foreach ( $service['rateGroups'] as $rate_group ) {
				if ( isset( $rate_group['singleValue'] ) ) {
					$this->assertEquals(
						$expected_currency,
						$rate_group['singleValue']['flatRate']['currencyCode']
					);

					// Non-store-currency amounts are the converted values, not
					// the store-currency amounts relabelled: 50 USD doubles to
					// 100 EUR under the test converter.
					if ( 'EUR' === $expected_currency ) {
						$this->assertSame( '100000000', $rate_group['singleValue']['flatRate']['amountMicros'] );
					}
				}

				if ( isset( $rate_group['mainTable'] ) ) {
					foreach ( $rate_group['mainTable']['rows'] as $row ) {
						foreach ( $row['cells'] as $cell ) {
							$this->assertEquals(
								$expected_currency,
								$cell['flatRate']['currencyCode']
							);
						}
					}
				}
			}
		}
	}

	public function test_creates_one_service_per_currency_for_a_multi_currency_country() {
		$ae_rate = new LocationRate( new ShippingLocation( 1, 'AE' ), new ShippingRate( 50 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'             => 'USD',
				'country_currency_map' => [
					'AE' => [ 'USD', 'AED' ],
				],
				'wpml'                 => $this->create_wpml_doubling_converter(),
				'rates_collections'    => [
					new CountryRatesCollection( 'AE', [ $ae_rate ] ),
				],
				'delivery_times'       => [
					'AE' => [
						'time'     => 1,
						'max_time' => 1,
					],
				],
			]
		);

		$services = $settings->get_services();

		$this->assertCount( 2, $services );

		$by_currency = [];
		foreach ( $services as $service ) {
			$by_currency[ $service['currencyCode'] ] = $service;
			$this->assertEquals( 'AE', $service['deliveryCountries'][0] );
		}

		// The store-currency service keeps the WooCommerce amount; the AED
		// service carries the converted amount (50 doubled to 100).
		$this->assertSame( '50000000', $by_currency['USD']['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );
		$this->assertSame( '100000000', $by_currency['AED']['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );

		// Service names must be unique within the Merchant Center account.
		$this->assertNotEquals( $by_currency['USD']['serviceName'], $by_currency['AED']['serviceName'] );
	}

	public function test_fixed_exchange_rate_produces_a_service_without_wpml_conversion() {
		$ae_rate = new LocationRate( new ShippingLocation( 1, 'AE' ), new ShippingRate( 50 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'               => 'USD',
				'country_currency_map'   => [
					'AE' => [ 'AED' ],
				],
				'country_exchange_rates' => [
					'AE' => 3.67,
				],
				'rates_collections'      => [
					new CountryRatesCollection( 'AE', [ $ae_rate ] ),
				],
				'delivery_times'         => [
					'AE' => [
						'time'     => 1,
						'max_time' => 1,
					],
				],
			]
		);

		$services = $settings->get_services();

		$this->assertCount( 1, $services );
		$this->assertEquals( 'AED', $services[0]['currencyCode'] );
		$this->assertSame( '183500000', $services[0]['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );
	}

	public function test_fixed_rate_is_used_when_wpml_is_present_but_cannot_convert() {
		$ae_rate = new LocationRate( new ShippingLocation( 1, 'AE' ), new ShippingRate( 50 ) );

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'convert_amount' )->willReturn( null );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'               => 'USD',
				'country_currency_map'   => [
					'AE' => [ 'AED' ],
				],
				'country_exchange_rates' => [
					'AE' => 3.67,
				],
				'wpml'                   => $wpml,
				'rates_collections'      => [
					new CountryRatesCollection( 'AE', [ $ae_rate ] ),
				],
				'delivery_times'         => [
					'AE' => [
						'time'     => 1,
						'max_time' => 1,
					],
				],
			]
		);

		$services = $settings->get_services();

		$this->assertCount( 1, $services );
		$this->assertEquals( 'AED', $services[0]['currencyCode'] );
		$this->assertSame( '183500000', $services[0]['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );
	}

	public function test_wpml_conversion_still_wins_over_the_fixed_rate() {
		// An unchanged market: WPML is available, so the configured rate is not consulted.
		$ae_rate = new LocationRate( new ShippingLocation( 1, 'AE' ), new ShippingRate( 50 ) );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'               => 'USD',
				'country_currency_map'   => [
					'AE' => [ 'AED' ],
				],
				'country_exchange_rates' => [
					'AE' => 3.67,
				],
				'wpml'                   => $this->create_wpml_doubling_converter(),
				'rates_collections'      => [
					new CountryRatesCollection( 'AE', [ $ae_rate ] ),
				],
				'delivery_times'         => [
					'AE' => [
						'time'     => 1,
						'max_time' => 1,
					],
				],
			]
		);

		$services = $settings->get_services();

		$this->assertCount( 1, $services );
		$this->assertEquals( 100.0, $services[0]['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] / 1000000 );
	}

	public function test_leaves_out_non_store_currency_service_when_conversion_unavailable() {
		$reported = [];
		add_action(
			'woocommerce_gla_error',
			function ( $message ) use ( &$reported ) {
				$reported[] = $message;
			}
		);

		$ae_rate = new LocationRate( new ShippingLocation( 1, 'AE' ), new ShippingRate( 50 ) );

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'convert_amount' )->willReturn( null );

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'             => 'USD',
				'country_currency_map' => [
					'AE' => [ 'USD', 'AED' ],
				],
				'wpml'                 => $wpml,
				'rates_collections'    => [
					new CountryRatesCollection( 'AE', [ $ae_rate ] ),
				],
				'delivery_times'       => [
					'AE' => [
						'time'     => 1,
						'max_time' => 1,
					],
				],
			]
		);

		$services = $settings->get_services();

		// The store-currency service still syncs; the unconvertible AED
		// service is left out with an error naming the country and currency.
		$this->assertCount( 1, $services );
		$this->assertEquals( 'USD', $services[0]['currencyCode'] );
		$this->assertCount( 1, $reported );
		$this->assertStringContainsString( 'AED', $reported[0] );
		$this->assertStringContainsString( 'AE', $reported[0] );
	}

	public function test_sends_postcode_zones_as_a_region_with_the_country_rate_for_all_other_locations() {
		$reported = $this->capture_reported_errors();

		$settings = $this->create_gb_adapter(
			[ $this->create_rate( 5 ) ],
			[
				$this->create_zone( [ 'BT*', 'IV*' ], [ $this->create_rate( 15 ) ] ),
				$this->create_zone( [], [ $this->create_rate( 5 ) ] ),
			]
		);

		$services = $settings->get_services();
		$regions  = $settings->get_regions();

		$this->assertCount( 1, $services );
		$this->assertSame( [ 'GB' ], $services[0]['deliveryCountries'] );
		$this->assertArrayNotHasKey( 'minimumOrderValue', $services[0] );
		$this->assertCount( 1, $services[0]['rateGroups'] );

		$this->assertCount( 1, $regions );
		$region_id = (string) array_key_first( $regions );

		$table = $services[0]['rateGroups'][0]['mainTable'];
		$this->assertSame( [ $region_id, 'all other locations' ], $table['rowHeaders']['postalCodeGroupNames'] );
		$this->assertSame( [ '15000000', '5000000' ], $this->get_table_amounts( $table ) );

		$this->assertSame(
			[
				'displayName'    => $region_id,
				'postalCodeArea' => [
					'regionCode'  => 'GB',
					'postalCodes' => [
						[ 'begin' => 'BT*' ],
						[ 'begin' => 'IV*' ],
					],
				],
			],
			$regions[ $region_id ]
		);

		$this->assertCount( 0, $reported );
	}

	public function test_sends_a_postcode_range_with_its_begin_and_end() {
		$settings = $this->create_gb_adapter(
			[ $this->create_rate( 10 ) ],
			[
				$this->create_zone( [ '01000-000...05999-999' ], [ $this->create_rate( 20 ) ] ),
				$this->create_zone( [], [ $this->create_rate( 10 ) ] ),
			],
			'BR'
		);

		$regions = $settings->get_regions();

		$this->assertCount( 1, $regions );
		$this->assertSame(
			[
				'regionCode'  => 'BR',
				'postalCodes' => [
					[
						'begin' => '01000',
						'end'   => '05999',
					],
				],
			],
			reset( $regions )['postalCodeArea']
		);
	}

	public function test_sends_one_postcode_table_for_each_minimum_order_amount() {
		$country_rates = [ $this->create_rate( 5 ), $this->create_rate( 0, 50 ) ];

		$settings = $this->create_gb_adapter(
			$country_rates,
			[
				$this->create_zone( [ 'BT*', 'IV*' ], [ $this->create_rate( 15 ) ] ),
				$this->create_zone( [], $country_rates ),
			]
		);

		$services = $settings->get_services();

		$this->assertCount( 2, $services );
		$this->assertCount( 1, $settings->get_regions() );
		$region_id = (string) array_key_first( $settings->get_regions() );

		$this->assertArrayNotHasKey( 'minimumOrderValue', $services[0] );
		$this->assertSame( [ $region_id, 'all other locations' ], $services[0]['rateGroups'][0]['mainTable']['rowHeaders']['postalCodeGroupNames'] );
		$this->assertSame( [ '15000000', '5000000' ], $this->get_table_amounts( $services[0]['rateGroups'][0]['mainTable'] ) );

		$this->assertSame( '50000000', $services[1]['minimumOrderValue']['amountMicros'] );
		$this->assertSame( [ $region_id, 'all other locations' ], $services[1]['rateGroups'][0]['mainTable']['rowHeaders']['postalCodeGroupNames'] );
		$this->assertSame( [ '15000000', '0' ], $this->get_table_amounts( $services[1]['rateGroups'][0]['mainTable'] ) );
	}

	public function test_sends_a_country_as_before_and_reports_why_its_postcode_zones_are_not_regions() {
		$reported = $this->capture_reported_errors();

		// No zone serves the rest of the country.
		$settings = $this->create_gb_adapter(
			[ $this->create_rate( 15 ) ],
			[
				$this->create_zone( [ 'BT*' ], [ $this->create_rate( 15 ) ] ),
			]
		);

		$this->assertSame(
			$this->without_service_names( $this->create_gb_adapter( [ $this->create_rate( 15 ) ], null )->get_services() ),
			$this->without_service_names( $settings->get_services() )
		);
		$this->assertSame( [], $settings->get_regions() );

		$this->assertCount( 1, $reported );
		$this->assertStringContainsString( 'Skipping the postcode regions for country GB', $reported[0] );
		$this->assertStringContainsString( PostcodeZonesResolver::REASON_NO_COUNTRY_ZONE, $reported[0] );
	}

	public function test_reports_the_postcode_entries_that_are_not_sent() {
		$reported = $this->capture_reported_errors();

		$settings = $this->create_gb_adapter(
			[ $this->create_rate( 5 ) ],
			[
				$this->create_zone( [ 'IV*', 'CB23 6GH', 'IV1...IV28', 'AB3*' ], [ $this->create_rate( 15 ) ] ),
				$this->create_zone( [], [ $this->create_rate( 5 ) ] ),
			]
		);

		$this->assertCount( 1, $settings->get_regions() );
		$this->assertCount( 1, $reported );
		$this->assertStringContainsString( 'Skipping 3 postcode entries of the shipping zones for country GB', $reported[0] );
		$this->assertStringContainsString( 'CB23 6GH, IV1...IV28, AB3*.', $reported[0] );
	}

	public function test_reports_at_most_ten_of_the_postcode_entries_that_are_not_sent() {
		$reported = $this->capture_reported_errors();

		$entries = [ 'IV*' ];
		for ( $i = 1; $i <= 12; $i++ ) {
			$entries[] = sprintf( 'CB23 %dAA', $i );
		}

		$this->create_gb_adapter(
			[ $this->create_rate( 5 ) ],
			[
				$this->create_zone( $entries, [ $this->create_rate( 15 ) ] ),
				$this->create_zone( [], [ $this->create_rate( 5 ) ] ),
			]
		);

		$this->assertCount( 1, $reported );
		$this->assertStringContainsString( 'Skipping 12 postcode entries of the shipping zones for country GB', $reported[0] );
		$this->assertStringContainsString( 'CB23 1AA, CB23 2AA, CB23 3AA, CB23 4AA, CB23 5AA, CB23 6AA, CB23 7AA, CB23 8AA, CB23 9AA, CB23 10AA and 2 more.', $reported[0] );
		$this->assertStringNotContainsString( 'CB23 11AA', $reported[0] );
	}

	/**
	 * @param mixed $country_zones The value of the "country_zones" option, or null to leave the option out.
	 *
	 * @dataProvider return_country_zones_without_zones_for_the_country
	 */
	public function test_sends_a_country_as_before_without_zones_for_it( $country_zones ) {
		$reported = $this->capture_reported_errors();

		$create_adapter = function ( $country_zones ) {
			$us_region  = new ShippingRegion( '123456', 'US', [ new PostcodeRange( '902*' ) ] );
			$properties = [
				'currency'          => 'USD',
				'rates_collections' => [
					new CountryRatesCollection( 'GB', [ new LocationRate( new ShippingLocation( 2826, 'GB' ), $this->create_rate( 5 ) ) ] ),
					new CountryRatesCollection(
						'US',
						[
							new LocationRate( new ShippingLocation( 2840, 'US', null, $us_region ), $this->create_rate( 20 ) ),
							new LocationRate( new ShippingLocation( 2840, 'US' ), $this->create_rate( 5 ) ),
						]
					),
				],
				'delivery_times'    => [
					'GB' => [
						'time'     => 2,
						'max_time' => 3,
					],
					'US' => [
						'time'     => 2,
						'max_time' => 3,
					],
				],
			];
			if ( null !== $country_zones ) {
				$properties['country_zones'] = $country_zones;
			}

			return new WCShippingSettingsAdapter( $properties );
		};

		$settings = $create_adapter( $country_zones );
		$expected = $create_adapter( null );

		$this->assertSame( $this->without_service_names( $expected->get_services() ), $this->without_service_names( $settings->get_services() ) );
		$this->assertSame( $expected->get_regions(), $settings->get_regions() );
		$this->assertCount( 0, $reported );

		// Great Britain as one rate, the United States as a table of its own region and one rate.
		$services = $settings->get_services();
		$this->assertCount( 3, $services );
		$this->assertSame( '5000000', $services[0]['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );
		$this->assertSame( [ '123456' ], $services[1]['rateGroups'][0]['mainTable']['rowHeaders']['postalCodeGroupNames'] );
		$this->assertSame( '5000000', $services[2]['rateGroups'][0]['singleValue']['flatRate']['amountMicros'] );
	}

	/**
	 * @return array
	 */
	public function return_country_zones_without_zones_for_the_country(): array {
		$french_zones = [
			$this->create_zone( [ '75*' ], [ $this->create_rate( 15 ) ] ),
			$this->create_zone( [], [ $this->create_rate( 5 ) ] ),
		];

		return [
			'no option'                     => [ null ],
			'an empty list'                 => [ [] ],
			'not a list'                    => [ 'GB' ],
			'zones of another country'      => [ [ 'FR' => $french_zones ] ],
			'not a list for the country'    => [ [ 'GB' => 'zones' ] ],
			'an empty list for the country' => [ [ 'GB' => [] ] ],
		];
	}

	public function test_sends_no_postcode_region_for_a_country_without_a_shipping_time() {
		$reported = $this->capture_reported_errors();

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'          => 'USD',
				'rates_collections' => [
					new CountryRatesCollection( 'GB', [ new LocationRate( new ShippingLocation( 2826, 'GB' ), $this->create_rate( 5 ) ) ] ),
				],
				'delivery_times'    => [
					'US' => [
						'time'     => 2,
						'max_time' => 3,
					],
				],
				'country_zones'     => [
					'GB' => [
						$this->create_zone( [ 'IV*', 'CB23 6GH' ], [ $this->create_rate( 15 ) ] ),
						$this->create_zone( [], [ $this->create_rate( 5 ) ] ),
					],
				],
			]
		);

		$this->assertSame( [], $settings->get_services() );
		$this->assertSame( [], $settings->get_regions() );
		$this->assertCount( 1, $reported );
		$this->assertStringContainsString( 'no shipping time', $reported[0] );
	}

	public function test_sends_the_postcode_table_in_each_currency_of_the_country_and_reports_once() {
		$reported = $this->capture_reported_errors();

		$settings = new WCShippingSettingsAdapter(
			[
				'currency'             => 'USD',
				'country_currency_map' => [
					'GB' => [ 'USD', 'GBP' ],
				],
				'wpml'                 => $this->create_wpml_doubling_converter(),
				'rates_collections'    => [
					new CountryRatesCollection( 'GB', [ new LocationRate( new ShippingLocation( 2826, 'GB' ), $this->create_rate( 5 ) ) ] ),
				],
				'delivery_times'       => [
					'GB' => [
						'time'     => 2,
						'max_time' => 3,
					],
				],
				'country_zones'        => [
					'GB' => [
						$this->create_zone( [ 'IV*', 'CB23 6GH' ], [ $this->create_rate( 15 ) ] ),
						$this->create_zone( [], [ $this->create_rate( 5 ) ] ),
					],
				],
			]
		);

		$services = $settings->get_services();

		$this->assertCount( 2, $services );
		$this->assertCount( 1, $settings->get_regions() );
		$region_id = (string) array_key_first( $settings->get_regions() );

		$this->assertSame( 'USD', $services[0]['currencyCode'] );
		$this->assertSame( [ $region_id, 'all other locations' ], $services[0]['rateGroups'][0]['mainTable']['rowHeaders']['postalCodeGroupNames'] );
		$this->assertSame( [ '15000000', '5000000' ], $this->get_table_amounts( $services[0]['rateGroups'][0]['mainTable'] ) );

		$this->assertSame( 'GBP', $services[1]['currencyCode'] );
		$this->assertSame( [ $region_id, 'all other locations' ], $services[1]['rateGroups'][0]['mainTable']['rowHeaders']['postalCodeGroupNames'] );
		$this->assertSame( [ '30000000', '10000000' ], $this->get_table_amounts( $services[1]['rateGroups'][0]['mainTable'] ) );

		$this->assertCount( 1, $reported );
		$this->assertStringContainsString( 'CB23 6GH', $reported[0] );
	}

	/**
	 * Collects the messages reported through the "woocommerce_gla_error" action.
	 *
	 * @return \ArrayObject
	 */
	private function capture_reported_errors(): \ArrayObject {
		$reported = new \ArrayObject();
		add_action(
			'woocommerce_gla_error',
			function ( $message ) use ( $reported ) {
				$reported[] = $message;
			}
		);

		return $reported;
	}

	/**
	 * Returns an adapter for one country (Great Britain unless given) whose rates sit on the whole country.
	 *
	 * @param ShippingRate[]     $country_rates The rates that are sent for the country without regions.
	 * @param CountryZone[]|null $zones         The zones of the country, or null to give the adapter no zones.
	 * @param string             $country
	 *
	 * @return WCShippingSettingsAdapter
	 */
	private function create_gb_adapter( array $country_rates, ?array $zones, string $country = 'GB' ): WCShippingSettingsAdapter {
		$location   = new ShippingLocation( 2826, $country );
		$properties = [
			'currency'          => 'GBP',
			'rates_collections' => [
				new CountryRatesCollection(
					$country,
					array_map(
						function ( ShippingRate $rate ) use ( $location ) {
							return new LocationRate( $location, $rate );
						},
						$country_rates
					)
				),
			],
			'delivery_times'    => [
				$country => [
					'time'     => 2,
					'max_time' => 3,
				],
			],
		];
		if ( null !== $zones ) {
			$properties['country_zones'] = [ $country => $zones ];
		}

		return new WCShippingSettingsAdapter( $properties );
	}

	/**
	 * @param string[]       $entries Postcode entries as WooCommerce stores them.
	 * @param ShippingRate[] $rates
	 *
	 * @return CountryZone A zone that names the country.
	 */
	private function create_zone( array $entries, array $rates ): CountryZone {
		return new CountryZone( CountryZone::SCOPE_COUNTRY, array_map( [ PostcodeRange::class, 'from_string' ], $entries ), $rates );
	}

	/**
	 * @param float      $amount
	 * @param float|null $min_order_amount
	 *
	 * @return ShippingRate
	 */
	private function create_rate( float $amount, ?float $min_order_amount = null ): ShippingRate {
		$rate = new ShippingRate( $amount );
		$rate->set_min_order_amount( $min_order_amount );

		return $rate;
	}

	/**
	 * @param array $table The main table of a rate group.
	 *
	 * @return string[] The amount of each row, in row order.
	 */
	private function get_table_amounts( array $table ): array {
		return array_map(
			function ( array $row ) {
				return $row['cells'][0]['flatRate']['amountMicros'];
			},
			$table['rows']
		);
	}

	/**
	 * @param array $services
	 *
	 * @return array The services without their names, which hold a random part.
	 */
	private function without_service_names( array $services ): array {
		return array_map(
			function ( array $service ) {
				unset( $service['serviceName'] );

				return $service;
			},
			$services
		);
	}

	/**
	 * Returns a WPML mock whose convert_amount() doubles the amount, making
	 * converted values visible in assertions.
	 *
	 * @return WPML
	 */
	private function create_wpml_doubling_converter(): WPML {
		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'convert_amount' )->willReturnCallback(
			static function ( float $amount ): float {
				return $amount * 2;
			}
		);

		return $wpml;
	}
}
