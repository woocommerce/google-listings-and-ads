<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping;

use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingLocation;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\LocationRatesProcessor;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeRange;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRegion;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingZone;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ZoneLocationsParser;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ZoneMethodsParser;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Countries;
use WC_Shipping_Zone;
use WC_Shipping_Zones;

/**
 * Class ShippingZoneTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping
 */
class ShippingZoneTest extends UnitTest {

	/**
	 * A country code the fake locations parser treats as unsupported by Merchant Center.
	 */
	private const UNSUPPORTED_COUNTRY = 'XX';

	/** @var MockObject|WC $wc */
	protected $wc;

	/** @var MockObject|ZoneLocationsParser $locations_parser */
	protected $locations_parser;

	/** @var MockObject|ZoneMethodsParser $methods_parser */
	protected $methods_parser;

	/** @var MockObject|LocationRatesProcessor $rates_processor */
	protected $rates_processor;

	/** @var ShippingZone $shipping_zone */
	protected $shipping_zone;

	public function test_returns_shipping_countries() {
		$this->locations_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn(
				[
					new ShippingLocation( 2840, 'US' ),
					new ShippingLocation( 2276, 'DE' ),
				]
			);
		$this->methods_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn( [ new ShippingRate( 0 ) ] );

		$this->assertEqualSets(
			[
				'US',
				'DE',
			],
			$this->shipping_zone->get_shipping_countries()
		);
	}

	public function test_returns_shipping_rates_for_country() {
		$postcodes_1 = [
			new PostcodeRange( '12345' ),
			new PostcodeRange( '67890' ),
		];
		$region_1    = new ShippingRegion( '123456', 'US', $postcodes_1 );

		$postcodes_2 = [
			new PostcodeRange( '23456' ),
			new PostcodeRange( '78901' ),
		];
		$region_2    = new ShippingRegion( '234567', 'AU', $postcodes_2 );
		$this->locations_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn(
				[
					new ShippingLocation( 21137, 'US', 'CA', $region_1 ),
					new ShippingLocation( 20035, 'AU', 'NSW', $region_2 ),
				]
			);
		$this->methods_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn( [ new ShippingRate( 0 ) ] );

		$location_rates = $this->shipping_zone->get_shipping_rates_for_country( 'US' );
		$this->assertCount( 1, $location_rates );
		$this->assertEquals( 0, $location_rates[0]->get_shipping_rate()->get_rate() );
		$this->assertEquals( 'US', $location_rates[0]->get_location()->get_country() );
		$this->assertEquals( 'CA', $location_rates[0]->get_location()->get_state() );
		$this->assertEquals( $region_1, $location_rates[0]->get_location()->get_shipping_region() );

		$location_rates = $this->shipping_zone->get_shipping_rates_for_country( 'AU' );
		$this->assertCount( 1, $location_rates );
		$this->assertEquals( 0, $location_rates[0]->get_shipping_rate()->get_rate() );
		$this->assertEquals( 'AU', $location_rates[0]->get_location()->get_country() );
		$this->assertEquals( 'NSW', $location_rates[0]->get_location()->get_state() );
		$this->assertEquals( $region_2, $location_rates[0]->get_location()->get_shipping_region() );

		// Test non-existent country.
		$location_rates = $this->shipping_zone->get_shipping_rates_for_country( 'XX' );
		$this->assertEmpty( $location_rates );
	}

	public function test_returns_shipping_rates_grouped_by_country() {
		$this->locations_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn(
				[
					new ShippingLocation( 21137, 'US', 'CA' ),
					new ShippingLocation( 20035, 'AU', 'NSW' ),
				]
			);
		$this->methods_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn(
				[
					new ShippingRate( 0 ),
					new ShippingRate( 10 ),
				]
			);

		$location_rates = $this->shipping_zone->get_shipping_rates_grouped_by_country( 'US' );
		$this->assertCount( 2, $location_rates );
		foreach ( $location_rates as $location_rate ) {
			if ( ! in_array( $location_rate->get_shipping_rate()->get_rate(), [ 0.0, 10.0 ], true ) ) {
				$this->fail( 'Expected only free shipping and flat rate shipping rates' );
			}
		}
	}

	public function test_ignores_zones_with_no_methods() {
		$this->locations_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn( [ new ShippingLocation( 2840, 'US' ) ] );
		$this->methods_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn( [] );

		$this->assertEmpty( $this->shipping_zone->get_shipping_countries() );
	}

	public function test_ignores_zones_with_no_locations() {
		$this->locations_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn( [] );
		$this->methods_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn( [ new ShippingRate( 0 ) ] );

		$this->assertEmpty( $this->shipping_zone->get_shipping_countries() );
	}

	public function test_get_shipping_rates_count() {
		$this->wc->expects( $this->exactly( 1 ) )
			->method( 'get_shipping_zones' )
			->willReturn( [ [ 'zone_id' => 1 ] ] );

			$this->locations_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn(
				[
					new ShippingLocation( 21137, 'US', 'CA' ),
				]
			);
		$this->methods_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn(
				[
					new ShippingRate( 10 ),
				]
			);

		$this->assertEquals( 1, $this->shipping_zone->get_shipping_rates_count() );
	}

	public function test_get_shipping_rates_count_with_no_rates() {
		$this->wc->expects( $this->exactly( 1 ) )
			->method( 'get_shipping_zones' )
			->willReturn( [ [ 'zone_id' => 1 ] ] );

			$this->locations_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn(
				[
					new ShippingLocation( 21137, 'US', 'CA' ),
				]
			);
		$this->methods_parser->expects( $this->once() )
			->method( 'parse' )
			->willReturn(
				[]
			);

		$this->assertEquals( 0, $this->shipping_zone->get_shipping_rates_count() );
	}

	public function test_uncovered_country_uses_rest_of_world_rates() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		foreach ( [ 'get_shipping_rates_for_country', 'get_shipping_rates_grouped_by_country' ] as $method ) {
			$location_rates = $shipping_zone->$method( 'MZ' );
			$this->assertCount( 1, $location_rates, $method );
			$this->assertEquals( 10, $location_rates[0]->get_shipping_rate()->get_rate(), $method );
			$this->assertEquals( 'MZ', $location_rates[0]->get_location()->get_country(), $method );
		}
	}

	public function test_covered_country_keeps_its_zone_rates_when_rest_of_world_has_rates() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		foreach ( [ 'get_shipping_rates_for_country', 'get_shipping_rates_grouped_by_country' ] as $method ) {
			$location_rates = $shipping_zone->$method( 'MU' );
			$this->assertCount( 1, $location_rates, $method );
			$this->assertEquals( 5, $location_rates[0]->get_shipping_rate()->get_rate(), $method );
		}
	}

	public function test_country_in_zone_without_supported_rates_does_not_use_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MZ' ] ],
					'rates'     => [],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[ 'MZ' => 'Mozambique' ]
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );
		$this->assertEmpty( $shipping_zone->get_shipping_rates_grouped_by_country( 'MZ' ) );
	}

	public function test_country_in_continent_zone_does_not_use_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'continent', 'AF' ] ],
					'rates'     => [],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MZ' => 'Mozambique',
				'FR' => 'France',
			]
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );

		$location_rates = $shipping_zone->get_shipping_rates_for_country( 'FR' );
		$this->assertCount( 1, $location_rates );
		$this->assertEquals( 10, $location_rates[0]->get_shipping_rate()->get_rate() );
	}

	public function test_country_woocommerce_does_not_ship_to_does_not_use_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[ 0 => [ 'rates' => [ new ShippingRate( 10 ) ] ] ],
			[ 'MU' => 'Mauritius' ]
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );
		$this->assertEmpty( $shipping_zone->get_shipping_rates_grouped_by_country( 'MZ' ) );
	}

	public function test_no_country_uses_rest_of_world_when_shipping_is_disabled() {
		$shipping_zone = $this->create_shipping_zone(
			[ 0 => [ 'rates' => [ new ShippingRate( 10 ) ] ] ],
			[]
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );
		$this->assertEquals( 0, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_country_covered_by_state_zone_does_not_use_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'state', 'US:CA' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[ 'US' => 'United States (US)' ]
		);

		$location_rates = $shipping_zone->get_shipping_rates_for_country( 'US' );
		$this->assertCount( 1, $location_rates );
		$this->assertEquals( 5, $location_rates[0]->get_shipping_rate()->get_rate() );
		$this->assertEquals( 'CA', $location_rates[0]->get_location()->get_state() );
	}

	public function test_zone_without_area_locations_disables_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				2 => [
					'locations' => [ [ 'postcode', '12345' ] ],
					'rates'     => [ new ShippingRate( 7 ) ],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );
		$this->assertEquals( 1, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_rest_of_world_without_rates_returns_no_rates() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				0 => [ 'rates' => [] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );
		$this->assertEmpty( $shipping_zone->get_shipping_rates_grouped_by_country( 'MZ' ) );
		$this->assertEquals( 1, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_unsupported_country_does_not_use_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[ 0 => [ 'rates' => [ new ShippingRate( 10 ) ] ] ],
			[ self::UNSUPPORTED_COUNTRY => 'Unsupported' ]
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( self::UNSUPPORTED_COUNTRY ) );
		$this->assertEquals( 0, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_rest_of_world_does_not_change_shipping_countries() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		$this->assertEquals( [ 'MU' ], $shipping_zone->get_shipping_countries() );
	}

	public function test_rest_of_world_zone_is_parsed_once() {
		$rest_of_world_parse_count = 0;

		$shipping_zone = $this->create_shipping_zone(
			[ 0 => [ 'rates' => [ new ShippingRate( 10 ) ] ] ],
			[
				'MZ' => 'Mozambique',
				'EG' => 'Egypt',
			],
			$rest_of_world_parse_count
		);

		$shipping_zone->get_shipping_rates_for_country( 'MZ' );
		$shipping_zone->get_shipping_rates_for_country( 'EG' );
		$shipping_zone->get_shipping_rates_grouped_by_country( 'MZ' );
		$shipping_zone->get_shipping_rates_count();

		$this->assertEquals( 1, $rest_of_world_parse_count );
	}

	public function test_shipping_rates_count_includes_reachable_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		$this->assertEquals( 2, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_shipping_rates_count_for_store_with_only_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[ 0 => [ 'rates' => [ new ShippingRate( 10 ) ] ] ],
			[ 'MZ' => 'Mozambique' ]
		);

		$this->assertEquals( 1, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_has_rest_of_world_rates_when_an_uncovered_country_uses_them() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		$this->assertTrue( $shipping_zone->has_rest_of_world_rates() );
	}

	public function test_has_no_rest_of_world_rates_when_every_shipping_country_is_covered() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[ 'MU' => 'Mauritius' ]
		);

		$this->assertFalse( $shipping_zone->has_rest_of_world_rates() );
	}

	public function test_zone_criteria_filter_disables_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		add_filter( 'woocommerce_get_zone_criteria', '__return_empty_array' );

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );
		$this->assertEmpty( $shipping_zone->get_shipping_rates_grouped_by_country( 'MZ' ) );
		$this->assertEquals( 1, $shipping_zone->get_shipping_rates_count() );
		$this->assertCount( 1, $shipping_zone->get_shipping_rates_for_country( 'MU' ) );
	}

	public function test_lowercase_zone_location_codes_still_cover_their_countries() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'mu' ] ],
					'rates'     => [],
				],
				2 => [
					'locations' => [ [ 'continent', 'af' ] ],
					'rates'     => [],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MU' ) );
		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );
	}

	public function test_zone_without_any_location_disables_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [],
					'rates'     => [],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[ 'MZ' => 'Mozambique' ]
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );
		$this->assertEquals( 0, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_country_covered_by_state_zone_without_supported_rates_does_not_use_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'state', 'US:CA' ] ],
					'rates'     => [],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[ 'US' => 'United States (US)' ]
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'US' ) );
	}

	public function test_shipping_rates_count_excludes_rest_of_world_when_its_rates_are_all_discarded() {
		$conditional_free_rate = new ShippingRate( 0 );
		$conditional_free_rate->set_min_order_amount( 50 );
		$rest_of_world_parse_count = 0;

		$shipping_zone = $this->create_shipping_zone(
			[ 0 => [ 'rates' => [ $conditional_free_rate ] ] ],
			[ 'MZ' => 'Mozambique' ],
			$rest_of_world_parse_count,
			new LocationRatesProcessor()
		);

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );
		$this->assertEquals( 0, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_shipping_rates_count_excludes_rest_of_world_when_every_shipping_country_is_covered() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				2 => [
					'locations' => [ [ 'continent', 'AF' ] ],
					'rates'     => [],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		$this->assertEquals( 1, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_real_rest_of_world_zone_rates_are_used_for_uncovered_country() {
		update_option( 'woocommerce_ship_to_countries', 'specific' );
		update_option( 'woocommerce_specific_ship_to_countries', [ 'AU' ] );

		$instance_id = WC_Shipping_Zones::get_zone( 0 )->add_shipping_method( 'flat_rate' );
		update_option( "woocommerce_flat_rate_{$instance_id}_settings", [ 'cost' => '12' ] );

		$wc            = new WC( new WC_Countries() );
		$shipping_zone = new ShippingZone(
			$wc,
			woogle_get_container()->get( ZoneLocationsParser::class ),
			new ZoneMethodsParser( $wc ),
			new LocationRatesProcessor()
		);

		$location_rates = $shipping_zone->get_shipping_rates_for_country( 'AU' );
		$this->assertCount( 1, $location_rates );
		$this->assertEquals( 12, $location_rates[0]->get_shipping_rate()->get_rate() );
		$this->assertEquals( 'AU', $location_rates[0]->get_location()->get_country() );

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'FR' ) );
		$this->assertEquals( 1, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_syncs_the_rate_of_the_zone_the_checkout_uses_when_zones_overlap() {
		$this->create_real_zones(
			[
				[
					'locations' => [ [ 'NL', 'country' ] ],
					'cost'      => '5',
				],
				[
					'locations' => [ [ 'NL', 'country' ] ],
					'cost'      => '9',
				],
			]
		);

		$checkout_zone    = WC_Shipping_Zones::get_zone_matching_package(
			[
				'destination' => [
					'country'  => 'NL',
					'state'    => '',
					'postcode' => '1012 AB',
				],
			]
		);
		$checkout_methods = array_values( $checkout_zone->get_shipping_methods( true ) );
		$this->assertCount( 1, $checkout_methods );
		$this->assertEquals( 5, $checkout_methods[0]->get_option( 'cost' ) );

		$shipping_zone = $this->create_shipping_zone_with_real_zones();
		foreach ( [ 'get_shipping_rates_for_country', 'get_shipping_rates_grouped_by_country' ] as $method ) {
			$location_rates = $shipping_zone->$method( 'NL' );
			$this->assertCount( 1, $location_rates, $method );
			$this->assertEquals( 5, $location_rates[0]->get_shipping_rate()->get_rate(), $method );
		}
	}

	/**
	 * @dataProvider provide_overlapping_zones
	 *
	 * @param array   $zones          Zones in the order WooCommerce matches them, see `create_real_zones()`.
	 * @param string  $country_code   The country to get the rates for.
	 * @param float[] $expected_rates The expected rates, keyed by location.
	 */
	public function test_overlapping_zones( array $zones, string $country_code, array $expected_rates ) {
		$this->create_real_zones( $zones );

		$rates = [];
		foreach ( $this->create_shipping_zone_with_real_zones()->get_shipping_rates_for_country( $country_code ) as $location_rate ) {
			$rates[ (string) $location_rate->get_location() ] = $location_rate->get_shipping_rate()->get_rate();
		}

		$this->assertEquals( $expected_rates, $rates );
	}

	/**
	 * @return array[]
	 */
	public function provide_overlapping_zones(): array {
		$netherlands           = [ [ 'NL', 'country' ] ];
		$netherlands_postcodes = [ [ 'NL', 'country' ], [ '1000...1099', 'postcode' ] ];
		$california            = [ [ 'US:CA', 'state' ] ];
		$united_states         = [ [ 'US', 'country' ] ];

		return [
			'country before its continent'                => [
				[
					[
						'locations' => $netherlands,
						'cost'      => '5',
					],
					[
						'locations' => [ [ 'EU', 'continent' ] ],
						'cost'      => '9',
					],
				],
				'NL',
				[ 'NL' => 5 ],
			],
			'continent before one of its countries'       => [
				[
					[
						'locations' => [ [ 'EU', 'continent' ] ],
						'cost'      => '5',
					],
					[
						'locations' => $netherlands,
						'cost'      => '9',
					],
				],
				'NL',
				[ 'NL' => 5 ],
			],
			'same state twice'                            => [
				[
					[
						'locations' => $california,
						'cost'      => '5',
					],
					[
						'locations' => $california,
						'cost'      => '9',
					],
				],
				'US',
				[ 'US_CA' => 5 ],
			],
			'country before one of its states'            => [
				[
					[
						'locations' => $united_states,
						'cost'      => '5',
					],
					[
						'locations' => $california,
						'cost'      => '9',
					],
				],
				'US',
				[ 'US' => 5 ],
			],
			'state before its country'                    => [
				[
					[
						'locations' => $california,
						'cost'      => '5',
					],
					[
						'locations' => $united_states,
						'cost'      => '9',
					],
				],
				'US',
				[
					'US_CA' => 5,
					'US'    => 9,
				],
			],
			'postcodes before their country, with regional shipping' => [
				[
					[
						'locations' => [ [ 'US', 'country' ], [ '90210', 'postcode' ] ],
						'cost'      => '5',
					],
					[
						'locations' => $united_states,
						'cost'      => '9',
					],
				],
				'US',
				[
					'US::US90210' => 5,
					'US'          => 9,
				],
			],
			'postcodes before their country, without regional shipping' => [
				[
					[
						'locations' => $netherlands_postcodes,
						'cost'      => '5',
					],
					[
						'locations' => $netherlands,
						'cost'      => '9',
					],
				],
				'NL',
				[ 'NL' => 9 ],
			],
			'state before its country, without regional shipping' => [
				[
					[
						'locations' => [ [ 'ES:B', 'state' ] ],
						'cost'      => '5',
					],
					[
						'locations' => [ [ 'ES', 'country' ] ],
						'cost'      => '9',
					],
				],
				'ES',
				[ 'ES' => 9 ],
			],
			'country between two zones with some of its postcodes' => [
				[
					[
						'locations' => $netherlands_postcodes,
						'cost'      => '5',
					],
					[
						'locations' => $netherlands,
						'cost'      => '9',
					],
					[
						'locations' => $netherlands_postcodes,
						'cost'      => '7',
					],
				],
				'NL',
				[ 'NL' => 9 ],
			],
			'first zone has no supported shipping method' => [
				[
					[ 'locations' => $netherlands ],
					[
						'locations' => $netherlands,
						'cost'      => '9',
					],
				],
				'NL',
				[ 'NL' => 9 ],
			],
			'zone without supported shipping method after some postcodes' => [
				[
					[
						'locations' => $netherlands_postcodes,
						'cost'      => '5',
					],
					[ 'locations' => $netherlands ],
					[
						'locations' => $netherlands,
						'cost'      => '9',
					],
				],
				'NL',
				[ 'NL' => 9 ],
			],
			'first zone only has free shipping from a minimum amount' => [
				[
					[
						'locations'  => $netherlands,
						'min_amount' => '50',
					],
					[
						'locations' => $netherlands,
						'cost'      => '9',
					],
				],
				'NL',
				[ 'NL' => 9 ],
			],
		];
	}

	public function test_overlapping_zones_do_not_change_the_use_of_rest_of_world() {
		$shipping_zone = $this->create_shipping_zone(
			[
				1 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 5 ) ],
				],
				2 => [
					'locations' => [ [ 'country', 'MU' ] ],
					'rates'     => [ new ShippingRate( 9 ) ],
				],
				0 => [ 'rates' => [ new ShippingRate( 10 ) ] ],
			],
			[
				'MU' => 'Mauritius',
				'MZ' => 'Mozambique',
			]
		);

		$this->assertEquals( 5, $shipping_zone->get_shipping_rates_for_country( 'MU' )[0]->get_shipping_rate()->get_rate() );
		$this->assertEquals( 10, $shipping_zone->get_shipping_rates_for_country( 'MZ' )[0]->get_shipping_rate()->get_rate() );
		$this->assertEquals( 2, $shipping_zone->get_shipping_rates_count() );
	}

	public function test_subclass_parsing_zones_without_coverage_does_not_use_rest_of_world() {
		$wc = $this->createMock( WC::class );
		$wc->method( 'get_shipping_countries' )->willReturn( [ 'MZ' => 'Mozambique' ] );
		$wc->method( 'get_shipping_zone' )->willReturn( $this->createMock( WC_Shipping_Zone::class ) );

		$this->methods_parser->method( 'parse' )->willReturn( [ new ShippingRate( 10 ) ] );
		$this->locations_parser->method( 'create_location_for_country' )->willReturn( new ShippingLocation( 100, 'MZ' ) );

		$shipping_zone = $this->getMockBuilder( ShippingZone::class )
			->setConstructorArgs( [ $wc, $this->locations_parser, $this->methods_parser, $this->rates_processor ] )
			->onlyMethods( [ 'parse_shipping_zones' ] )
			->getMock();

		$this->assertEmpty( $shipping_zone->get_shipping_rates_for_country( 'MZ' ) );
		$this->assertEquals( 0, $shipping_zone->get_shipping_rates_count() );
	}

	/**
	 * Saves WooCommerce shipping zones. The zones are saved last to first, so that only their order, and not their ID,
	 * puts them in the given sequence.
	 *
	 * @param array[] $zones Zones in the order WooCommerce matches them, each with `locations` (a list of `[ code, type ]`
	 *                       pairs) and either `cost` (flat rate), `min_amount` (free shipping from that amount), or
	 *                       neither (local pickup, which has no rate to sync).
	 */
	private function create_real_zones( array $zones ): void {
		foreach ( array_reverse( $zones, true ) as $order => $zone_data ) {
			$zone = new WC_Shipping_Zone();
			$zone->set_zone_name( "Zone {$order}" );
			$zone->set_zone_order( $order );
			foreach ( $zone_data['locations'] as [ $code, $type ] ) {
				$zone->add_location( $code, $type );
			}
			$zone->save();

			if ( isset( $zone_data['cost'] ) ) {
				$instance_id = $zone->add_shipping_method( 'flat_rate' );
				update_option( "woocommerce_flat_rate_{$instance_id}_settings", [ 'cost' => $zone_data['cost'] ] );
			} elseif ( isset( $zone_data['min_amount'] ) ) {
				$instance_id = $zone->add_shipping_method( 'free_shipping' );
				update_option(
					"woocommerce_free_shipping_{$instance_id}_settings",
					[
						'requires'   => 'min_amount',
						'min_amount' => $zone_data['min_amount'],
					]
				);
			} else {
				$zone->add_shipping_method( 'local_pickup' );
			}
		}
	}

	/**
	 * Creates a ShippingZone instance that reads the saved WooCommerce shipping zones.
	 *
	 * @return ShippingZone
	 */
	private function create_shipping_zone_with_real_zones(): ShippingZone {
		$wc = new WC( new WC_Countries() );

		return new ShippingZone(
			$wc,
			woogle_get_container()->get( ZoneLocationsParser::class ),
			new ZoneMethodsParser( $wc ),
			new LocationRatesProcessor()
		);
	}

	/**
	 * Creates a ShippingZone instance backed by fake WooCommerce shipping zones.
	 *
	 * @param array                       $zones                     Zones keyed by zone ID, each with `locations` (a list of
	 *                                                               `[ type, code ]` pairs) and `rates` (ShippingRate[]). Zone ID 0 is the
	 *                                                               "Rest of the World" zone.
	 * @param array                       $shipping_countries        Country names keyed by country code, as WooCommerce returns them.
	 * @param int                         $rest_of_world_parse_count Counts how many times the "Rest of the World" zone methods are parsed.
	 * @param LocationRatesProcessor|null $rates_processor Rates processor to use instead of the pass-through mock.
	 *
	 * @return ShippingZone
	 */
	private function create_shipping_zone( array $zones, array $shipping_countries, int &$rest_of_world_parse_count = 0, ?LocationRatesProcessor $rates_processor = null ): ShippingZone {
		$zone_mocks = [];
		foreach ( $zones as $zone_id => $zone ) {
			$zone_mock = $this->createMock( WC_Shipping_Zone::class );
			$zone_mock->method( 'get_id' )->willReturn( $zone_id );
			$locations = array_map(
				fn( array $location ) => (object) [
					'type' => $location[0],
					'code' => $location[1],
				],
				$zone['locations'] ?? []
			);
			// Filtered ("view") locations are empty, so only code that reads the stored ("edit") locations sees them.
			$zone_mock->method( 'get_zone_locations' )->willReturnCallback(
				function ( ...$args ) use ( $locations ) {
					return 'edit' === ( $args[0] ?? 'view' ) ? $locations : [];
				}
			);
			$zone_mocks[ $zone_id ] = $zone_mock;
		}

		$wc = $this->createMock( WC::class );
		$wc->method( 'get_shipping_zones' )->willReturn(
			array_map(
				fn( int $zone_id ) => [ 'zone_id' => $zone_id ],
				array_values( array_diff( array_keys( $zone_mocks ), [ 0 ] ) )
			)
		);
		$wc->method( 'get_shipping_zone' )->willReturnCallback(
			fn( int $zone_id ) => $zone_mocks[ $zone_id ] ?? null
		);
		$wc->method( 'get_shipping_countries' )->willReturn( $shipping_countries );
		$wc->method( 'get_continents' )->willReturn( [ 'AF' => [ 'countries' => [ 'CI', 'EG', 'MZ' ] ] ] );

		$locations_parser = $this->createMock( ZoneLocationsParser::class );
		$locations_parser->method( 'parse' )->willReturnCallback(
			function ( WC_Shipping_Zone $zone ) {
				$locations = [];
				foreach ( $zone->get_zone_locations( 'edit' ) as $location ) {
					if ( 'country' === $location->type ) {
						$locations[] = new ShippingLocation( 1, $location->code );
					} elseif ( 'state' === $location->type ) {
						[ $country, $state ] = explode( ':', $location->code );
						$locations[]         = new ShippingLocation( 2, $country, $state );
					}
				}
				return $locations;
			}
		);
		$locations_parser->method( 'create_location_for_country' )->willReturnCallback(
			fn( string $country_code ) => self::UNSUPPORTED_COUNTRY === $country_code ? null : new ShippingLocation( 100, $country_code )
		);

		$methods_parser = $this->createMock( ZoneMethodsParser::class );
		$methods_parser->method( 'parse' )->willReturnCallback(
			function ( WC_Shipping_Zone $zone ) use ( $zones, &$rest_of_world_parse_count ) {
				$zone_id = $zone->get_id();
				if ( 0 === $zone_id ) {
					++$rest_of_world_parse_count;
				}
				return $zones[ $zone_id ]['rates'] ?? [];
			}
		);

		return new ShippingZone( $wc, $locations_parser, $methods_parser, $rates_processor ?? $this->rates_processor );
	}

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->wc = $this->createMock( WC::class );

		$this->wc->expects( $this->any() )
			->method( 'get_shipping_zones' )
			->willReturn( [ [ 'zone_id' => 1 ] ] );
		$this->wc->expects( $this->any() )
			->method( 'get_shipping_zone' )
			->willReturn( $this->createMock( WC_Shipping_Zone::class ) );

		$this->locations_parser = $this->createMock( ZoneLocationsParser::class );
		$this->methods_parser   = $this->createMock( ZoneMethodsParser::class );

		$this->rates_processor = $this->createMock( LocationRatesProcessor::class );
		$this->rates_processor->expects( $this->any() )
			->method( 'process' )
			->willReturnCallback(
				function ( $location_rates ) {
					return $location_rates;
				}
			);

		$this->shipping_zone = new ShippingZone( $this->wc, $this->locations_parser, $this->methods_parser, $this->rates_processor );
	}
}
