<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits;

use Automattic\Jetpack\Connection\Manager;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Keep the REST and Connection Test flows consistent when checking a shared site connection.
 *
 * @since 3.14.0
 */
trait JetpackConnectionTrait {

	/**
	 * Check the site token independently of the current user's authorization.
	 *
	 * @since 3.14.0
	 *
	 * @param Manager $manager Jetpack connection manager.
	 * @return bool|WP_Error Token health, or an error if the check was inconclusive.
	 */
	private function check_jetpack_blog_token( Manager $manager ) {
		$result = $manager->get_tokens()->validate_blog_token();

		// Jetpack groups rejected tokens with other non-200 responses under blog_token_check_failed.
		// Preserve transport errors such as http_request_failed so callers can retry safely.
		if ( is_wp_error( $result ) && in_array( $result->get_error_code(), [ 'blog_token_check_failed', 'malformed_token' ], true ) ) {
			return false;
		}

		return $result;
	}

	/**
	 * Register or repair the site before requesting user authorization.
	 *
	 * @since 3.14.0
	 *
	 * @param Manager $manager Jetpack connection manager.
	 * @return true|WP_Error
	 */
	private function prepare_jetpack_connection( Manager $manager ) {
		if ( ! $manager->is_connected() ) {
			return $manager->register();
		}

		// Reconnecting clears the site's shared credentials before registration can succeed.
		$valid = $this->check_jetpack_blog_token( $manager );
		if ( is_wp_error( $valid ) ) {
			return new WP_Error( 'jetpack_connection_check_failed', __( 'Unable to verify the WordPress.com connection. Please try again later.', 'google-listings-and-ads' ) );
		}

		return false === $valid ? $manager->reconnect() : true;
	}
}
