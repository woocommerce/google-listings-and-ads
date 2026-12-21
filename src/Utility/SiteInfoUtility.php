<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Utility;

defined( 'ABSPATH' ) || exit;

/**
 * A class of utilities for reading the site title and tagline as plain text.
 *
 * WordPress stores both with their HTML entities encoded, so an apostrophe is saved as `&#039;`,
 * and `get_bloginfo()` returns them that way.
 *
 * @since 3.14.0
 */
class SiteInfoUtility {

	/**
	 * Get the site title as plain text, the way the store displays it.
	 *
	 * @return string
	 */
	public static function get_site_name(): string {
		return self::get_plain_text( 'name' );
	}

	/**
	 * Get the site tagline as plain text, the way the store displays it.
	 *
	 * @return string
	 */
	public static function get_site_description(): string {
		return self::get_plain_text( 'description' );
	}

	/**
	 * Read a site info value and decode its HTML entities once.
	 *
	 * @param string $show The `get_bloginfo()` value to read.
	 *
	 * @return string The plain text, or an empty string when the value isn't a string.
	 */
	private static function get_plain_text( string $show ): string {
		$value = get_bloginfo( $show );

		// A filter on the option can return anything.
		return is_string( $value ) ? html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
	}
}
