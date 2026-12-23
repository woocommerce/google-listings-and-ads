<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping;

use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\LocationRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeRange;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeTableRatesCollection;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingLocation;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRegion;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;

/**
 * Class PostcodeTableRatesCollectionTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping
 */
class PostcodeTableRatesCollectionTest extends UnitTest {

	public function test_groups_region_rates_and_the_country_rate_into_one_postcode_service() {
		$collection = new PostcodeTableRatesCollection( 'GB', $this->create_location_rates( 15, 20, 5 ) );

		$services = $collection->get_rates_grouped_by_service();

		$this->assertCount( 1, $services );
		$this->assertSame( 'GB', $services[0]->get_country() );
		$this->assertSame( ShippingLocation::POSTCODE_AREA, $services[0]->get_shipping_area() );
		$this->assertNull( $services[0]->get_min_order_amount() );
		$this->assertCount( 3, $services[0]->get_location_rates() );
	}

	public function test_groups_rates_into_one_postcode_service_per_minimum_order_amount() {
		$collection = new PostcodeTableRatesCollection(
			'GB',
			array_merge(
				$this->create_location_rates( 15, 20, 5 ),
				$this->create_location_rates( 15, 20, 0, 50.0 )
			)
		);

		$services = $collection->get_rates_grouped_by_service();

		$this->assertCount( 2, $services );

		$this->assertSame( ShippingLocation::POSTCODE_AREA, $services[0]->get_shipping_area() );
		$this->assertNull( $services[0]->get_min_order_amount() );
		$this->assertCount( 3, $services[0]->get_location_rates() );

		$this->assertSame( ShippingLocation::POSTCODE_AREA, $services[1]->get_shipping_area() );
		$this->assertSame( 50.0, $services[1]->get_min_order_amount() );
		$this->assertCount( 3, $services[1]->get_location_rates() );
	}

	/**
	 * Returns one rate for each of two postcode regions and one for the whole country.
	 *
	 * @param float      $region_1_rate
	 * @param float      $region_2_rate
	 * @param float      $country_rate
	 * @param float|null $min_order_amount
	 *
	 * @return LocationRate[]
	 */
	protected function create_location_rates( float $region_1_rate, float $region_2_rate, float $country_rate, ?float $min_order_amount = null ): array {
		$region_1 = new ShippingRegion( '123456', 'GB', [ new PostcodeRange( 'BT*' ) ] );
		$region_2 = new ShippingRegion( '234567', 'GB', [ new PostcodeRange( 'IV*' ) ] );

		$locations = [
			[ new ShippingLocation( 2826, 'GB', null, $region_1 ), $region_1_rate ],
			[ new ShippingLocation( 2826, 'GB', null, $region_2 ), $region_2_rate ],
			[ new ShippingLocation( 2826, 'GB' ), $country_rate ],
		];

		return array_map(
			function ( array $location ) use ( $min_order_amount ) {
				$shipping_rate = new ShippingRate( $location[1] );
				$shipping_rate->set_min_order_amount( $min_order_amount );

				return new LocationRate( $location[0], $shipping_rate );
			},
			$locations
		);
	}
}
