<?php
/**
 * Plugin name: GLA Test Snippets
 * Description: A plugin to provide some PHP snippets used in E2E tests.
 *
 * Intended to function as a plugin while tests are running.
 * It hopefully goes without saying, this should not be used in a production environment.
 */

namespace Automattic\WooCommerce\GoogleListingsAndAds\Snippets;

/*
 * Customize/disable the gtag consent mode, to make testing easier by granting everything by default.
 * It's a hack to avoid specifying region for E2E environment, but it tests the customization of consent mode.
 */
add_filter(
	'woocommerce_gla_gtag_consent',
	function ( $old_config ) {
		$status = 'granted';
		// Optional: Set the default consent state for tests via the `consent_default` URL parameter.
		if ( isset( $_GET['consent_default'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$status = sanitize_text_field( wp_unslash( $_GET['consent_default'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		return sprintf( 'gtag( "consent", "default", {
			analytics_storage: "%1$s",
			ad_storage: "%1$s",
			ad_user_data: "%1$s",
			ad_personalization: "%1$s",
		} );', $status);
	}
);

/*
 * Declare an "optin" consent type for the WP Consent API, the same way a real
 * consent-management plugin (Complianz, CookieYes, etc.) would. Per the WP
 * Consent API's own docs, `wp_has_consent()` fails open (returns true for
 * every category, regardless of any cookie) whenever no plugin declares a
 * consent type — none of the CMPs it's designed to integrate with are
 * installed in this E2E environment, so without this, marketing-consent
 * gating (e.g. GOOGLE_CUSTOMER_REVIEWS's storefront scripts) could never be
 * tested as anything other than always-allowed.
 */
add_filter(
	'wp_get_consent_type',
	function () {
		// Allow tests to simulate an opt-out store or a store without a banner.
		$type = sanitize_key( wp_unslash( $_GET['consent_type'] ?? 'optin' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'none' === $type ) {
			return '';
		}

		return 'optout' === $type ? 'optout' : 'optin';
	}
);

// Simulate a banner that determines the shopper's region in the browser.
if ( isset( $_GET['wait_for_consent_type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	add_filter( 'wp_consent_api_waitfor_consent_hook', '__return_true' );
}

/*
 * Mimic the `WooCommerceBrands` class to test plugin integration in product editor.
 */
add_filter(
	'woocommerce_gla_product_attribute_value_options_brand',
	function ( array $value_options ) {
		$value_options[ 'e2e_test_woocommerce_brands' ] = 'E2E test: From WooCommerce Brands';
		return $value_options;
	}
);

/**
 * Increment the admin-menu notification count for testing, or force it to 0
 * when the `no_notifications` URL parameter is present.
 *
 * Priority PHP_INT_MAX so this always runs *after* NotificationManager's own
 * `notifications_count()` (added at the default priority) — otherwise the
 * `no_notifications=true` → `return 0` here would run first, and the real
 * filter would just add its own count right back on top afterward, silently
 * undoing the override.
 *
 * @param integer $current_count
 * @return integer
 */
add_filter(
	'google_for_woocommerce_admin_menu_notification_count',
	function( int $current_count ) {
		if ( isset( $_GET['no_notifications'] ) && $_GET['no_notifications'] === 'true' ) {
			return 0;
		}

		return ++$current_count;
	},
	PHP_INT_MAX
);

/**
 * Point the Connect Server at an address nothing listens on while the `gla_e2e_block_connect_server`
 * option is set, so a test that exercises a flow ending in a call to Google can never reach it.
 * The plugin sends through its own HTTP client, not the WordPress HTTP API, so the URL is the one
 * place to cut it off. The option is set and cleared through the GLA Test Data plugin.
 *
 * @param string $url
 * @return string
 */
add_filter(
	'woocommerce_gla_wcs_url',
	function ( $url ) {
		if ( 'yes' === get_option( 'gla_e2e_block_connect_server' ) ) {
			return 'http://127.0.0.1:9';
		}

		return $url;
	}
);

/**
 * Open posts in the Classic Editor for a browser that sends the `gla_e2e_classic_editor` cookie,
 * so a test can use either editor without installing another plugin. The block editor stays the
 * default for everything else.
 *
 * @param bool $use_block_editor
 * @return bool
 */
add_filter(
	'use_block_editor_for_post',
	function ( $use_block_editor ) {
		if ( isset( $_COOKIE['gla_e2e_classic_editor'] ) ) {
			return false;
		}

		return $use_block_editor;
	}
);

/**
 * Get the E2E minimum purchase quantity set on a product, or 0 when there is none.
 *
 * @param mixed $product Product object or ID.
 * @return int
 */
function get_e2e_minimum_quantity( $product ): int {
	$product = $product instanceof \WC_Product ? $product : wc_get_product( $product );

	return $product ? absint( $product->get_meta( 'gla_e2e_minimum_quantity' ) ) : 0;
}

/*
 * Give products with the `gla_e2e_minimum_quantity` meta that minimum purchase quantity,
 * and make catalog Add to Cart buttons add it on every WooCommerce version. WooCommerce
 * 11.4 adds the minimum itself and sets both button types from the loop args; earlier
 * versions add 1 unless the loop args (classic) or `woocommerce_add_to_cart_quantity`
 * (Product Button block) raise it.
 */
add_filter(
	'woocommerce_quantity_input_min',
	function ( $min, $product ) {
		return max( (int) $min, get_e2e_minimum_quantity( $product ) );
	},
	10,
	2
);

add_filter(
	'woocommerce_loop_add_to_cart_args',
	function ( $args, $product ) {
		$minimum = get_e2e_minimum_quantity( $product );
		if ( $minimum > 0 && is_array( $args ) ) {
			$args['quantity'] = max( (int) ( $args['quantity'] ?? 1 ), $minimum );
		}

		return $args;
	},
	10,
	2
);

add_filter(
	'woocommerce_add_to_cart_quantity',
	function ( $quantity, $product_id ) {
		return max( (int) $quantity, get_e2e_minimum_quantity( $product_id ) );
	},
	10,
	2
);
