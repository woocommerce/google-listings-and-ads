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

	/**
	 * @dataProvider rates
	 *
	 * @param float $rate
	 * @param float $expected
	 */
	public function test_rate_is_rounded_to_two_decimals( float $rate, float $expected ) {
		$this->assertSame( $expected, ( new ShippingRate( $rate ) )->get_rate() );
	}

	/**
	 * @return array[]
	 */
	public function rates(): array {
		return [
			'free'                    => [ 0.0, 0.0 ],
			'rounded down'            => [ 4.994, 4.99 ],
			'rounded up'              => [ 4.996, 5.0 ],
			'below one thousand'      => [ 999.99, 999.99 ],
			'one thousand'            => [ 1000.0, 1000.0 ],
			'thousands with decimals' => [ 1250.5, 1250.5 ],
			'more than one million'   => [ 1234567.891, 1234567.89 ],
		];
	}
}
