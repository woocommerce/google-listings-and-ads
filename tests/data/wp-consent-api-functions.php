<?php
declare( strict_types=1 );

/**
 * Stand-in for the WP Consent API plugin's global function, so a test can model
 * a store with that plugin active. Load it only from a test that runs in a
 * separate process: a global function cannot be removed once declared.
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wp_has_consent' ) ) {
	/**
	 * @param string $category Consent category.
	 *
	 * @return mixed The filtered value as is, like WP Consent API 1.x. Version 2 declares a bool return type.
	 */
	function wp_has_consent( $category ) {
		return apply_filters( 'wp_has_consent', true, $category );
	}
}
