<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Utility;

use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\CoreMpnProductStub;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\CoreMpnUtility;

defined( 'ABSPATH' ) || exit;

/**
 * Class CoreMpnUtilityTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Utility
 */
class CoreMpnUtilityTest extends UnitTest {

	/**
	 * @dataProvider core_mpn_values
	 *
	 * @param mixed       $value    The value the core MPN getter returns.
	 * @param string|null $expected The expected MPN.
	 */
	public function test_get_core_mpn( $value, ?string $expected ) {
		$product                 = new CoreMpnProductStub();
		$product->core_mpn_value = $value;

		$this->assertSame( $expected, CoreMpnUtility::get_core_mpn( $product ) );
	}

	public function core_mpn_values(): array {
		return [
			'string'          => [ 'CORE-MPN-1', 'CORE-MPN-1' ],
			'padded string'   => [ '  CORE-MPN-1  ', 'CORE-MPN-1' ],
			'integer'         => [ 12345, '12345' ],
			'empty string'    => [ '', null ],
			'whitespace only' => [ '   ', null ],
			'null'            => [ null, null ],
			'boolean'         => [ true, null ],
			'array'           => [ [ 'CORE-MPN-1' ], null ],
		];
	}

	public function test_get_core_mpn_passes_the_context_to_the_getter() {
		$product = $this->createPartialMock( CoreMpnProductStub::class, [ 'get_mpn' ] );
		$product->expects( $this->once() )
			->method( 'get_mpn' )
			->with( 'edit' )
			->willReturn( 'CORE-MPN-1' );

		$this->assertSame( 'CORE-MPN-1', CoreMpnUtility::get_core_mpn( $product, 'edit' ) );
	}
}
