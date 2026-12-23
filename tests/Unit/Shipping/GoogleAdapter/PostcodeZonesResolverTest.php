<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping\GoogleAdapter;

use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\CountryRatesCollection;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\CountryZone;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter\PostcodeZonesResolver;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\LocationRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeRange;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeTableRatesCollection;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingLocation;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRegion;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;

/**
 * Class PostcodeZonesResolverTest
 *
 * Zones are listed in WooCommerce order: the checkout uses the first zone that matches an address.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping\GoogleAdapter
 */
class PostcodeZonesResolverTest extends UnitTest {

	/** @var PostcodeZonesResolver */
	protected $resolver;

	public function setUp(): void {
		parent::setUp();
		$this->resolver = new PostcodeZonesResolver();
	}

	public function test_sends_a_postcode_zone_as_a_region_and_the_country_rate_for_all_other_locations() {
		$today  = $this->today( 'GB', [ $this->rate( 5 ) ] );
		$result = $this->resolver->resolve(
			$today,
			[
				$this->zone( [ 'BT*', 'IV*' ], [ $this->rate( 15 ) ] ),
				$this->zone( [], [ $this->rate( 5 ) ] ),
			]
		);

		$this->assertInstanceOf( PostcodeTableRatesCollection::class, $result['collection'] );
		$this->assertSame( 'GB', $result['collection']->get_country() );
		$this->assertNull( $result['reason'] );
		$this->assertSame( [], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[
					'min_order_amount' => null,
					'rows'             => [
						[ [ 'BT*', 'IV*' ], 15.0 ],
						[ null, 5.0 ],
					],
				],
			],
			$this->describe( $result['collection'] )
		);

		$location_rates = $result['collection']->get_location_rates();
		$this->assertCount( 2, $location_rates );

		// The region is a new location of the same country with the same Google id.
		$region_location = $location_rates[0]->get_location();
		$this->assertSame( 2826, $region_location->get_google_id() );
		$this->assertSame( 'GB', $region_location->get_country() );
		$this->assertNull( $region_location->get_state() );
		$this->assertSame( 'GB', $region_location->get_shipping_region()->get_country() );
		$this->assertNotSame( '', $region_location->get_shipping_region()->get_id() );

		// The rate for all other locations sits on the location that is sent today.
		$this->assertSame( $today->get_location_rates()[0]->get_location(), $location_rates[1]->get_location() );
	}

	public function test_sends_one_table_for_each_minimum_order_amount() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 5 ), $this->rate( 0, 50 ) ] ),
			[
				$this->zone( [ 'BT*', 'IV*' ], [ $this->rate( 15 ) ] ),
				$this->zone( [], [ $this->rate( 5 ), $this->rate( 0, 50 ) ] ),
			]
		);

		$this->assertNull( $result['reason'] );
		$this->assertSame(
			[
				[
					'min_order_amount' => null,
					'rows'             => [
						[ [ 'BT*', 'IV*' ], 15.0 ],
						[ null, 5.0 ],
					],
				],
				[
					'min_order_amount' => 50.0,
					'rows'             => [
						[ [ 'BT*', 'IV*' ], 15.0 ],
						[ null, 0.0 ],
					],
				],
			],
			$this->describe( $result['collection'] )
		);
	}

	public function test_fills_each_table_with_the_lowest_rate_that_applies_at_its_minimum_order_amount() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 5 ), $this->rate( 0, 50 ) ] ),
			[
				$this->zone( [ 'BT*' ], [ $this->rate( 15 ), $this->rate( 0, 100 ) ] ),
				$this->zone( [], [ $this->rate( 5 ), $this->rate( 0, 50 ) ] ),
			]
		);

		$this->assertNull( $result['reason'] );
		$this->assertSame(
			[
				[
					'min_order_amount' => null,
					'rows'             => [
						[ [ 'BT*' ], 15.0 ],
						[ null, 5.0 ],
					],
				],
				[
					'min_order_amount' => 50.0,
					'rows'             => [
						[ [ 'BT*' ], 15.0 ],
						[ null, 0.0 ],
					],
				],
				[
					'min_order_amount' => 100.0,
					'rows'             => [
						[ [ 'BT*' ], 0.0 ],
						[ null, 0.0 ],
					],
				],
			],
			$this->describe( $result['collection'] )
		);
	}

	public function test_treats_a_minimum_order_amount_of_zero_as_no_minimum() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 5 ) ] ),
			[
				$this->zone( [ 'BT*' ], [ $this->rate( 15 ), $this->rate( 0, 0 ) ] ),
				$this->zone( [], [ $this->rate( 5 ) ] ),
			]
		);

		$this->assertSame(
			[
				[
					'min_order_amount' => null,
					'rows'             => [
						[ [ 'BT*' ], 0.0 ],
						[ null, 5.0 ],
					],
				],
			],
			$this->describe( $result['collection'] )
		);
	}

	public function test_keeps_a_rate_as_it_is_and_does_not_format_it_again() {
		$region_rate = $this->rate( 15 );
		$region_rate->set_rate( 1500.5 );

		$result = $this->resolver->resolve(
			$this->today( 'IN', [ $this->rate( 5 ) ], 2356 ),
			[
				$this->zone( [ '110001' ], [ $region_rate ] ),
				$this->zone( [], [ $this->rate( 5 ) ] ),
			]
		);

		$this->assertSame( [ [ '110001' ], 1500.5 ], $this->describe( $result['collection'] )[0]['rows'][0] );
	}

	public function test_sends_only_the_entries_that_have_a_google_form_and_names_the_others() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 5 ) ] ),
			[
				$this->zone( [ 'IV*', 'CB23 6GH', 'IV1...IV28', 'AB3*' ], [ $this->rate( 15 ) ] ),
				$this->zone( [], [ $this->rate( 5 ) ] ),
			]
		);

		$this->assertNull( $result['reason'] );
		$this->assertSame( [ 'CB23 6GH', 'IV1...IV28', 'AB3*' ], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ 'IV*' ], 15.0 ],
				[ null, 5.0 ],
			],
			$this->describe( $result['collection'] )[0]['rows']
		);
	}

	public function test_converts_entries_to_their_google_form() {
		$result = $this->resolver->resolve(
			$this->today( 'CA', [ $this->rate( 12 ) ], 2124 ),
			[
				$this->zone( [ 'M4W*', 'M5*', 'M5H*' ], [ $this->rate( 9 ) ] ),
				$this->zone( [], [ $this->rate( 12 ) ] ),
			]
		);

		$this->assertSame( [], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ 'M4W', 'M5*', 'M5H' ], 9.0 ],
				[ null, 12.0 ],
			],
			$this->describe( $result['collection'] )[0]['rows']
		);
	}

	public function test_sends_brazilian_ranges_as_five_digit_codes() {
		$result = $this->resolver->resolve(
			$this->today( 'BR', [ $this->rate( 10 ) ], 2076 ),
			[
				$this->zone( [ '01000-000...05999-999', '30260-070' ], [ $this->rate( 20 ) ] ),
				$this->zone( [], [ $this->rate( 10 ) ] ),
			]
		);

		$this->assertSame( [ '30260-070' ], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ '01000...05999' ], 20.0 ],
				[ null, 10.0 ],
			],
			$this->describe( $result['collection'] )[0]['rows']
		);
	}

	public function test_sends_german_ranges_and_wildcards() {
		$result = $this->resolver->resolve(
			$this->today( 'DE', [ $this->rate( 5 ) ], 2276 ),
			[
				$this->zone( [ '02000...02500', '101*' ], [ $this->rate( 8 ) ] ),
				$this->zone( [], [ $this->rate( 5 ) ] ),
			]
		);

		$this->assertSame( [], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ '02000...02500', '101*' ], 8.0 ],
				[ null, 5.0 ],
			],
			$this->describe( $result['collection'] )[0]['rows']
		);
	}

	public function test_leaves_out_an_entry_that_an_earlier_zone_can_take() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 5 ) ] ),
			[
				$this->zone( [ 'IV27*' ], [ $this->rate( 25 ) ] ),
				$this->zone( [ 'IV*', 'KW*' ], [ $this->rate( 15 ) ] ),
				$this->zone( [], [ $this->rate( 5 ) ] ),
			]
		);

		$this->assertSame( [ 'IV*' ], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ 'IV27' ], 25.0 ],
				[ [ 'KW*' ], 15.0 ],
				[ null, 5.0 ],
			],
			$this->describe( $result['collection'] )[0]['rows']
		);
	}

	public function test_leaves_out_an_entry_that_an_earlier_zone_repeats() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 5 ) ] ),
			[
				$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
				$this->zone( [ 'BT*', 'IV*' ], [ $this->rate( 20 ) ] ),
				$this->zone( [], [ $this->rate( 5 ) ] ),
			]
		);

		$this->assertSame( [ 'BT*' ], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ 'BT*' ], 15.0 ],
				[ [ 'IV*' ], 20.0 ],
				[ null, 5.0 ],
			],
			$this->describe( $result['collection'] )[0]['rows']
		);
	}

	public function test_an_entry_that_is_not_sent_still_keeps_its_addresses_from_later_zones() {
		// The checkout uses 15 for AB31, so the later, cheaper "AB*" must not be sent.
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 8 ) ] ),
			[
				$this->zone( [ 'AB3*' ], [ $this->rate( 15 ) ] ),
				$this->zone( [ 'AB*', 'DD*' ], [ $this->rate( 4 ) ] ),
				$this->zone( [], [ $this->rate( 8 ) ] ),
			]
		);

		$this->assertSame( [ 'AB3*', 'AB*' ], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ 'DD*' ], 4.0 ],
				[ null, 8.0 ],
			],
			$this->describe( $result['collection'] )[0]['rows']
		);
	}

	public function test_a_zone_whose_only_entry_is_taken_is_not_a_region() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 5 ) ] ),
			[
				$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
				$this->zone( [ 'BT1*' ], [ $this->rate( 20 ) ] ),
				$this->zone( [ 'IV*' ], [ $this->rate( 25 ) ] ),
				$this->zone( [], [ $this->rate( 5 ) ] ),
			]
		);

		$this->assertSame( [ 'BT1*' ], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ 'BT*' ], 15.0 ],
				[ [ 'IV*' ], 25.0 ],
				[ null, 5.0 ],
			],
			$this->describe( $result['collection'] )[0]['rows']
		);
	}

	public function test_a_postcode_zone_without_a_rate_takes_its_addresses_and_is_not_a_region() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 8 ) ] ),
			[
				$this->zone( [ 'IV27*' ], [] ),
				$this->zone( [ 'IV*', 'KW*' ], [ $this->rate( 4 ) ] ),
				$this->zone( [], [ $this->rate( 8 ) ] ),
			]
		);

		$this->assertSame( [ 'IV*' ], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ 'KW*' ], 4.0 ],
				[ null, 8.0 ],
			],
			$this->describe( $result['collection'] )[0]['rows']
		);
	}

	public function test_a_zone_with_only_postcodes_takes_its_addresses_and_is_not_a_region() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 8 ) ] ),
			[
				$this->zone( [ 'IV*' ], [ $this->rate( 15 ) ], CountryZone::SCOPE_ANY ),
				$this->zone( [ 'IV*', 'AB*' ], [ $this->rate( 4 ) ] ),
				$this->zone( [], [ $this->rate( 8 ) ] ),
			]
		);

		$this->assertSame( [ 'IV*' ], $result['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ 'AB*' ], 4.0 ],
				[ null, 8.0 ],
			],
			$this->describe( $result['collection'] )[0]['rows']
		);
	}

	public function test_does_not_name_an_entry_that_matches_no_address_of_the_country() {
		// One zone names Great Britain and France and lists postcodes of both.
		$shared_zone = $this->zone( [ 'CB23*', '75*' ], [ $this->rate( 4 ) ] );

		$gb = $this->resolver->resolve( $this->today( 'GB', [ $this->rate( 6 ) ] ), [ $shared_zone, $this->zone( [], [ $this->rate( 6 ) ] ) ] );
		$fr = $this->resolver->resolve( $this->today( 'FR', [ $this->rate( 7 ) ], 2250 ), [ $shared_zone, $this->zone( [], [ $this->rate( 7 ) ] ) ] );

		$this->assertSame( [], $gb['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ 'CB23' ], 4.0 ],
				[ null, 6.0 ],
			],
			$this->describe( $gb['collection'] )[0]['rows']
		);

		$this->assertSame( [], $fr['entries_not_sent'] );
		$this->assertSame(
			[
				[ [ '75*' ], 4.0 ],
				[ null, 7.0 ],
			],
			$this->describe( $fr['collection'] )[0]['rows']
		);
	}

	public function test_sends_an_entry_once_when_a_zone_repeats_it() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 5 ) ] ),
			[
				$this->zone( [ 'CB23*', 'CB23 *', 'CB23*', 'AB3*', 'AB3*' ], [ $this->rate( 15 ) ] ),
				$this->zone( [], [ $this->rate( 5 ) ] ),
			]
		);

		$this->assertSame( [ 'AB3*' ], $result['entries_not_sent'] );
		$this->assertSame( [ [ 'CB23' ], 15.0 ], $this->describe( $result['collection'] )[0]['rows'][0] );
	}

	public function test_names_a_range_without_an_end_and_still_sends_the_same_code_without_dots() {
		$result = $this->resolver->resolve(
			$this->today( 'DE', [ $this->rate( 5 ) ], 2276 ),
			[
				$this->zone( [ '10115...', '10115' ], [ $this->rate( 8 ) ] ),
				$this->zone( [], [ $this->rate( 5 ) ] ),
			]
		);

		$this->assertSame( [ '10115...' ], $result['entries_not_sent'] );
		$this->assertSame( [ [ '10115' ], 8.0 ], $this->describe( $result['collection'] )[0]['rows'][0] );
	}

	/**
	 * @param CountryRatesCollection $today
	 * @param array                  $zones
	 * @param string                 $reason
	 *
	 * @dataProvider return_set_ups_sent_as_today_with_a_reason
	 */
	public function test_returns_the_given_collection_and_a_reason( CountryRatesCollection $today, array $zones, string $reason ) {
		$result = $this->resolver->resolve( $today, $zones );

		$this->assertSame( $today, $result['collection'] );
		$this->assertSame( $reason, $result['reason'] );
		$this->assertSame( [], $result['entries_not_sent'] );
	}

	/**
	 * @return array
	 */
	public function return_set_ups_sent_as_today_with_a_reason(): array {
		$bulky_rate = $this->rate( 8 );
		$bulky_rate->set_applicable_classes( [ 'bulky' ] );

		$many_zones = [];
		for ( $i = 0; $i < 150; $i++ ) {
			$many_zones[] = $this->zone( [ sprintf( '%05d', 10000 + $i ) ], [ $this->rate( 15 ) ] );
		}
		$many_zones[] = $this->zone( [], [ $this->rate( 5 ) ] );

		return [
			'no zone for the whole country'          => [
				$this->today( 'GB', [ $this->rate( 15 ) ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
				],
				PostcodeZonesResolver::REASON_NO_COUNTRY_ZONE,
			],
			'a postcode zone after the country zone' => [
				$this->today( 'GB', [ $this->rate( 15 ) ] ),
				[
					$this->zone( [], [ $this->rate( 5 ) ] ),
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
				],
				PostcodeZonesResolver::REASON_NO_COUNTRY_ZONE,
			],
			'a country zone without a rate'          => [
				$this->today( 'GB', [ $this->rate( 15 ) ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
					$this->zone( [], [] ),
				],
				PostcodeZonesResolver::REASON_NO_COUNTRY_ZONE,
			],
			'a zone with only postcodes comes last'  => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
					$this->zone( [ 'IV*' ], [ $this->rate( 20 ) ], CountryZone::SCOPE_ANY ),
				],
				PostcodeZonesResolver::REASON_NO_COUNTRY_ZONE,
			],
			'a zone for a state comes last'          => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
					$this->zone( [], [ $this->rate( 10 ) ], CountryZone::SCOPE_STATE ),
				],
				PostcodeZonesResolver::REASON_NO_COUNTRY_ZONE,
			],
			'a zone that names no place comes last'  => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
					$this->zone( [], [ $this->rate( 10 ) ], CountryZone::SCOPE_ANY ),
				],
				PostcodeZonesResolver::REASON_NO_COUNTRY_ZONE,
			],
			'a second zone without postcodes'        => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [], [ $this->rate( 7 ) ] ),
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
				PostcodeZonesResolver::REASON_OTHER_ZONE,
			],
			'a zone for a state'                     => [
				$this->today( 'CA', [ $this->rate( 30 ) ], 2124 ),
				[
					$this->zone( [], [ $this->rate( 10 ) ], CountryZone::SCOPE_STATE ),
					$this->zone( [ 'X*', 'Y*' ], [ $this->rate( 40 ) ] ),
					$this->zone( [], [ $this->rate( 30 ) ] ),
				],
				PostcodeZonesResolver::REASON_OTHER_ZONE,
			],
			'a zone for a state with postcodes'      => [
				$this->today( 'CA', [ $this->rate( 30 ) ], 2124 ),
				[
					$this->zone( [ 'M5H*' ], [ $this->rate( 10 ) ], CountryZone::SCOPE_STATE ),
					$this->zone( [ 'X*', 'Y*' ], [ $this->rate( 40 ) ] ),
					$this->zone( [], [ $this->rate( 30 ) ] ),
				],
				PostcodeZonesResolver::REASON_OTHER_ZONE,
			],
			'a shipping class in the country zone'   => [
				$this->today( 'GB', [ $this->rate( 5 ), $bulky_rate ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
					$this->zone( [], [ $this->rate( 5 ), $bulky_rate ] ),
				],
				PostcodeZonesResolver::REASON_SHIPPING_CLASS,
			],
			'a shipping class in a postcode zone'    => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ), $bulky_rate ] ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
				PostcodeZonesResolver::REASON_SHIPPING_CLASS,
			],
			'no entry can be sent'                   => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ 'CB23 6GH', 'CB2*' ], [ $this->rate( 15 ) ] ),
					$this->zone( [ 'CB*' ], [ $this->rate( 20 ) ] ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
				PostcodeZonesResolver::REASON_NO_REGION,
			],
			'a postcode zone without a rate'         => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ 'CB23*' ], [] ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
				PostcodeZonesResolver::REASON_NO_ZONE_FOR_REGION,
			],
			'no postcode is of the country'          => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ '75*' ], [ $this->rate( 15 ) ] ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
				PostcodeZonesResolver::REASON_NO_ZONE_FOR_REGION,
			],
			'150 regions'                            => [
				$this->today( 'DE', [ $this->rate( 5 ) ], 2276 ),
				$many_zones,
				PostcodeZonesResolver::REASON_TOO_MANY_REGIONS,
			],
			'four minimum order amounts'             => [
				$this->today( 'GB', [ $this->rate( 5 ), $this->rate( 0, 50 ) ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ), $this->rate( 0, 100 ) ] ),
					$this->zone( [ 'IV*' ], [ $this->rate( 15 ), $this->rate( 0, 150 ) ] ),
					$this->zone( [ 'KW*' ], [ $this->rate( 15 ), $this->rate( 0, 200 ) ] ),
					$this->zone( [], [ $this->rate( 5 ), $this->rate( 0, 50 ) ] ),
				],
				PostcodeZonesResolver::REASON_TOO_MANY_MINIMUMS,
			],
			'no rate without a minimum order amount' => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( 15, 30 ) ] ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
				PostcodeZonesResolver::REASON_NO_RATE_WITHOUT_MINIMUM,
			],
			'a negative rate in a postcode zone'     => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( -3 ) ] ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
				PostcodeZonesResolver::REASON_NEGATIVE_RATE,
			],
		];
	}

	public function test_sends_149_regions() {
		$zones = [];
		for ( $i = 0; $i < 149; $i++ ) {
			$zones[] = $this->zone( [ sprintf( '%05d', 10000 + $i ) ], [ $this->rate( 15 ) ] );
		}
		$zones[] = $this->zone( [], [ $this->rate( 5 ) ] );

		$result = $this->resolver->resolve( $this->today( 'DE', [ $this->rate( 5 ) ], 2276 ), $zones );

		$this->assertNull( $result['reason'] );
		$this->assertCount( 150, $this->describe( $result['collection'] )[0]['rows'] );
	}

	public function test_sends_three_minimum_order_amounts() {
		$result = $this->resolver->resolve(
			$this->today( 'GB', [ $this->rate( 5 ), $this->rate( 0, 50 ) ] ),
			[
				$this->zone( [ 'BT*' ], [ $this->rate( 15 ), $this->rate( 0, 100 ) ] ),
				$this->zone( [ 'IV*' ], [ $this->rate( 15 ), $this->rate( 0, 150 ) ] ),
				$this->zone( [], [ $this->rate( 5 ), $this->rate( 0, 50 ) ] ),
			]
		);

		$this->assertNull( $result['reason'] );
		$this->assertSame( [ null, 50.0, 100.0, 150.0 ], array_column( $this->describe( $result['collection'] ), 'min_order_amount' ) );
	}

	/**
	 * @param CountryRatesCollection $today
	 * @param array                  $zones
	 *
	 * @dataProvider return_set_ups_sent_as_today_without_a_reason
	 */
	public function test_returns_the_given_collection_and_no_reason( CountryRatesCollection $today, array $zones ) {
		$result = $this->resolver->resolve( $today, $zones );

		$this->assertSame( $today, $result['collection'] );
		$this->assertNull( $result['reason'] );
		$this->assertSame( [], $result['entries_not_sent'] );
	}

	/**
	 * @return array
	 */
	public function return_set_ups_sent_as_today_without_a_reason(): array {
		$region_location = new ShippingLocation( 2840, 'US', null, new ShippingRegion( '123456', 'US', [ new PostcodeRange( '902*' ) ] ) );
		$zones           = [
			$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
			$this->zone( [], [ $this->rate( 5 ) ] ),
		];

		return [
			'no zones'                                     => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[],
			],
			'no zone that names the country has postcodes' => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ 'IV*' ], [ $this->rate( 15 ) ], CountryZone::SCOPE_ANY ),
					$this->zone( [], [ $this->rate( 7 ) ], CountryZone::SCOPE_STATE ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
			],
			'a country without postcode rules'             => [
				$this->today( 'IT', [ $this->rate( 5 ) ], 2380 ),
				[
					$this->zone( [ '00100' ], [ $this->rate( 15 ) ] ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
			],
			'no rate is sent today'                        => [
				$this->today( 'GB', [] ),
				$zones,
			],
			'a rate on a postcode region is sent today'    => [
				new CountryRatesCollection( 'US', [ new LocationRate( $region_location, $this->rate( 20 ) ), new LocationRate( new ShippingLocation( 2840, 'US' ), $this->rate( 5 ) ) ] ),
				[
					$this->zone( [ '902*' ], [ $this->rate( 20 ) ] ),
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
			],
			'rates on two locations are sent today'        => [
				new CountryRatesCollection( 'GB', [ new LocationRate( new ShippingLocation( 2826, 'GB' ), $this->rate( 5 ) ), new LocationRate( new ShippingLocation( 2826, 'GB', 'ENG' ), $this->rate( 6 ) ) ] ),
				$zones,
			],
			'something that is not a zone in the list'     => [
				$this->today( 'GB', [ $this->rate( 5 ) ] ),
				[
					$this->zone( [ 'BT*' ], [ $this->rate( 15 ) ] ),
					[ 'scope' => 'country' ],
					$this->zone( [], [ $this->rate( 5 ) ] ),
				],
			],
		];
	}

	public function test_does_not_change_what_it_is_given() {
		$create_today = function () {
			return $this->today( 'GB', [ $this->rate( 5 ), $this->rate( 0, 50 ) ] );
		};
		$create_zones = function () {
			return [
				$this->zone( [ 'BT*', 'CB23 *' ], [ $this->rate( 15 ), $this->rate( 0, 100 ) ] ),
				$this->zone( [], [ $this->rate( 5 ), $this->rate( 0, 50 ) ] ),
			];
		};

		$today = $create_today();
		$zones = $create_zones();

		$result = $this->resolver->resolve( $today, $zones );

		$this->assertNotSame( $today, $result['collection'] );
		$this->assertEquals( $create_today(), $today );
		$this->assertEquals( $create_zones(), $zones );
	}

	/**
	 * A zone that names the country, unless another scope is given.
	 *
	 * @param string[]       $entries Postcode entries as WooCommerce stores them.
	 * @param ShippingRate[] $rates
	 * @param string         $scope
	 *
	 * @return CountryZone
	 */
	protected function zone( array $entries, array $rates, string $scope = CountryZone::SCOPE_COUNTRY ): CountryZone {
		return new CountryZone( $scope, array_map( [ PostcodeRange::class, 'from_string' ], $entries ), $rates );
	}

	/**
	 * @param float      $amount
	 * @param float|null $min_order_amount
	 *
	 * @return ShippingRate
	 */
	protected function rate( float $amount, ?float $min_order_amount = null ): ShippingRate {
		$rate = new ShippingRate( $amount );
		$rate->set_min_order_amount( $min_order_amount );

		return $rate;
	}

	/**
	 * What is sent for a country today: its rates on one location without a state or a region.
	 *
	 * @param string         $country
	 * @param ShippingRate[] $rates
	 * @param int            $google_id
	 *
	 * @return CountryRatesCollection
	 */
	protected function today( string $country, array $rates, int $google_id = 2826 ): CountryRatesCollection {
		$location = new ShippingLocation( $google_id, $country );

		return new CountryRatesCollection(
			$country,
			array_map(
				function ( ShippingRate $rate ) use ( $location ) {
					return new LocationRate( $location, $rate );
				},
				$rates
			)
		);
	}

	/**
	 * Describes the tables of a collection: per service its minimum order amount and its rows, each row with the
	 * postal codes of its region (null for the rest of the country) and its rate.
	 *
	 * @param CountryRatesCollection $collection
	 *
	 * @return array
	 */
	protected function describe( CountryRatesCollection $collection ): array {
		$tables = [];
		foreach ( $collection->get_rates_grouped_by_service() as $service ) {
			$this->assertSame( ShippingLocation::POSTCODE_AREA, $service->get_shipping_area() );

			$rows = [];
			foreach ( $service->get_location_rates() as $location_rate ) {
				$this->assertSame( [], $location_rate->get_shipping_rate()->get_applicable_classes() );
				$this->assertSame( $service->get_min_order_amount(), $location_rate->get_shipping_rate()->get_min_order_amount() );

				$region = $location_rate->get_location()->get_shipping_region();
				$rows[] = [
					null === $region ? null : array_map( 'strval', $region->get_postcode_ranges() ),
					$location_rate->get_shipping_rate()->get_rate(),
				];
			}

			$tables[] = [
				'min_order_amount' => $service->get_min_order_amount(),
				'rows'             => $rows,
			];
		}

		return $tables;
	}
}
