<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping;

use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;

/**
 * Class ShippingRateTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping
 */
class ShippingRateTest extends UnitTest {

	public function test_rate_applies_to_every_country_by_default() {
		$rate = new ShippingRate( 5 );

		$this->assertSame( [], $rate->get_applicable_countries() );
		$this->assertTrue( $rate->applies_to_country( 'NL' ) );
	}

	public function test_rate_only_applies_to_its_applicable_countries() {
		$rate = ( new ShippingRate( 5 ) )->set_applicable_countries( [ 'NL', 'be' ] );

		$this->assertSame( [ 'NL', 'BE' ], $rate->get_applicable_countries() );
		$this->assertTrue( $rate->applies_to_country( 'NL' ) );
		$this->assertTrue( $rate->applies_to_country( 'BE' ) );
		$this->assertTrue( $rate->applies_to_country( 'nl' ) );
		$this->assertFalse( $rate->applies_to_country( 'DE' ) );
	}

	public function test_empty_country_code_does_not_remove_the_limit() {
		$rate = ( new ShippingRate( 5 ) )->set_applicable_countries( [ null ] );

		$this->assertFalse( $rate->applies_to_country( 'NL' ) );
	}

	public function test_empty_array_removes_the_limit() {
		$rate = ( new ShippingRate( 5 ) )->set_applicable_countries( [ 'NL' ] )->set_applicable_countries( [] );

		$this->assertTrue( $rate->applies_to_country( 'DE' ) );
	}
}
