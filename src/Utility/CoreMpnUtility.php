<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Utility;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * A class of utilities for dealing with the WooCommerce core MPN field.
 *
 * @since 3.14.0
 */
class CoreMpnUtility {

	/**
	 * Get the product's WooCommerce core MPN, trimmed.
	 *
	 * @param WC_Product $product The product to read the MPN from.
	 * @param string     $context What the value is for. Valid values are view and edit.
	 *
	 * @return string|null The MPN, or null when the core MPN field isn't available or has no usable value.
	 */
	public static function get_core_mpn( WC_Product $product, string $context = 'view' ): ?string {
		// compatibility-code "WC < 11.4" -- Core MPN field was added in 11.4.
		if ( ! method_exists( $product, 'get_mpn' ) ) {
			return null;
		}

		$mpn = $product->get_mpn( $context );
		if ( ! is_scalar( $mpn ) || is_bool( $mpn ) ) {
			return null;
		}

		$mpn = trim( (string) $mpn );

		return '' === $mpn ? null : $mpn;
	}
}
