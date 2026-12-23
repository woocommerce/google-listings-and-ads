<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping\GoogleAdapter;

use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidValue;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter\PostcodesRateGroupAdapter;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingLocation;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\LocationRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeRange;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRegion;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;

/**
 * Class PostcodesRateGroupAdapterTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping\GoogleAdapter
 */
class PostcodesRateGroupAdapterTest extends UnitTest {

	public function test_maps_location_rates() {
		$region_1 = new ShippingRegion( '123456', 'US', [ new PostcodeRange( '4000', '4001' ) ] );
		$region_2 = new ShippingRegion( '234567', 'AU', [ new PostcodeRange( '1000', '1001' ) ] );

		$location_rates = [
			new LocationRate( new ShippingLocation( 0, 'US', null, $region_1 ), new ShippingRate( 110 ) ),
			new LocationRate( new ShippingLocation( 4, 'AU', null, $region_2 ), new ShippingRate( 410 ) ),
		];

		$rate_group = new PostcodesRateGroupAdapter(
			[
				'location_rates' => $location_rates,
				'currency'       => 'USD',
			]
		);

		$table = $rate_group->to_array()['mainTable'];

		$this->assertCount( 2, $table['rowHeaders']['postalCodeGroupNames'] );
		$this->assertCount( 2, $table['rows'] );

		$this->assertEqualSets(
			[
				'123456',
				'234567',
			],
			$table['rowHeaders']['postalCodeGroupNames']
		);

		$rates = array_map(
			function ( array $row ) {
				$this->assertCount( 1, $row['cells'] );

				return $row['cells'][0]['flatRate']['amountMicros'];
			},
			$table['rows']
		);

		$this->assertEqualSets(
			[
				'110000000',
				'410000000',
			],
			$rates
		);
	}

	public function test_maps_a_rate_without_a_region_as_the_last_row_for_all_other_locations() {
		$table = $this->create_table( $this->create_gb_location_rates() );

		$this->assertSame( [ '123456', '234567', 'all other locations' ], $table['rowHeaders']['postalCodeGroupNames'] );
		$this->assertSame( [ '15000000', '20000000', '5000000' ], $this->get_row_amounts( $table ) );
	}

	public function test_maps_a_rate_without_a_region_as_the_last_row_wherever_it_is_in_the_input() {
		$location_rates = $this->create_gb_location_rates();
		array_unshift( $location_rates, array_pop( $location_rates ) );

		$table = $this->create_table( $location_rates );

		$this->assertSame( [ '123456', '234567', 'all other locations' ], $table['rowHeaders']['postalCodeGroupNames'] );
		$this->assertSame( [ '15000000', '20000000', '5000000' ], $this->get_row_amounts( $table ) );
	}

	public function test_maps_only_the_first_rate_without_a_region() {
		$location_rates   = $this->create_gb_location_rates();
		$location_rates[] = new LocationRate( new ShippingLocation( 2826, 'GB' ), new ShippingRate( 9 ) );

		$table = $this->create_table( $location_rates );

		$this->assertSame( [ '123456', '234567', 'all other locations' ], $table['rowHeaders']['postalCodeGroupNames'] );
		$this->assertSame( [ '15000000', '20000000', '5000000' ], $this->get_row_amounts( $table ) );
	}

	public function test_maps_region_rates_alone_without_a_row_for_all_other_locations() {
		$location_rates = array_slice( $this->create_gb_location_rates(), 0, 2 );

		$rate_group = ( new PostcodesRateGroupAdapter(
			[
				'location_rates'           => $location_rates,
				'currency'                 => 'GBP',
				'applicableShippingLabels' => [ 'bulky' ],
			]
		) )->to_array();

		$this->assertSame(
			[
				'applicableShippingLabels' => [ 'bulky' ],
				'mainTable'                => [
					'rowHeaders' => [ 'postalCodeGroupNames' => [ '123456', '234567' ] ],
					'rows'       => [
						[
							'cells' => [
								[
									'flatRate' => [
										'amountMicros' => '15000000',
										'currencyCode' => 'GBP',
									],
								],
							],
						],
						[
							'cells' => [
								[
									'flatRate' => [
										'amountMicros' => '20000000',
										'currencyCode' => 'GBP',
									],
								],
							],
						],
					],
				],
			],
			$rate_group
		);
	}

	/**
	 * Returns one rate for each of two British postcode regions, then one for the whole country.
	 *
	 * @return LocationRate[]
	 */
	protected function create_gb_location_rates(): array {
		$region_1 = new ShippingRegion( '123456', 'GB', [ new PostcodeRange( 'BT*' ) ] );
		$region_2 = new ShippingRegion( '234567', 'GB', [ new PostcodeRange( 'IV*' ) ] );

		return [
			new LocationRate( new ShippingLocation( 2826, 'GB', null, $region_1 ), new ShippingRate( 15 ) ),
			new LocationRate( new ShippingLocation( 2826, 'GB', null, $region_2 ), new ShippingRate( 20 ) ),
			new LocationRate( new ShippingLocation( 2826, 'GB' ), new ShippingRate( 5 ) ),
		];
	}

	/**
	 * @param LocationRate[] $location_rates
	 *
	 * @return array The main table of the rate group.
	 */
	protected function create_table( array $location_rates ): array {
		$rate_group = new PostcodesRateGroupAdapter(
			[
				'location_rates' => $location_rates,
				'currency'       => 'GBP',
			]
		);

		return $rate_group->to_array()['mainTable'];
	}

	/**
	 * @param array $table
	 *
	 * @return string[] The amount of each row, in row order.
	 */
	protected function get_row_amounts( array $table ): array {
		return array_map(
			function ( array $row ) {
				$this->assertCount( 1, $row['cells'] );

				return $row['cells'][0]['flatRate']['amountMicros'];
			},
			$table['rows']
		);
	}

	public function test_fails_if_no_rates_provided() {
		$this->expectException( InvalidValue::class );

		new PostcodesRateGroupAdapter(
			[
				'currency' => 'USD',
			]
		);
	}

	public function test_fails_if_no_currency_provided() {
		$this->expectException( InvalidValue::class );

		$region_1 = new ShippingRegion( '123456', 'US', [ new PostcodeRange( '4000', '4001' ) ] );

		new PostcodesRateGroupAdapter(
			[
				'location_rates' => [
					new LocationRate( new ShippingLocation( 0, 'US', null, $region_1 ), new ShippingRate( 110 ) ),
				],
			]
		);
	}
}
