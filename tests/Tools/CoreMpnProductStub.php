<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools;

use WC_Product_Simple;

defined( 'ABSPATH' ) || exit;

/**
 * Simple product whose core MPN getter returns a preset value, so the core MPN
 * code paths can be tested on WooCommerce versions without the core MPN field.
 */
class CoreMpnProductStub extends WC_Product_Simple {

	/**
	 * The value the core MPN getter returns. Not always a string, to test filtered values.
	 *
	 * @var mixed
	 */
	public $core_mpn_value = '';

	/**
	 * Returns the preset core MPN value.
	 *
	 * @param string $context What the value is for. Unused.
	 *
	 * @return mixed
	 */
	public function get_mpn( $context = 'view' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return $this->core_mpn_value;
	}
}
