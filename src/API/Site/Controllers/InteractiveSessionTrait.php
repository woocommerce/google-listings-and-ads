<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers;

use WP_Error;
use WP_REST_Request as Request;

defined( 'ABSPATH' ) || exit;

/**
 * Trait InteractiveSessionTrait
 *
 * Permission helpers for REST routes that must only be reachable from an
 * interactive admin session in the browser. Requests authenticated by
 * WooCommerce REST API keys or Application Passwords are refused.
 *
 * Mirrors the checks WooCommerce core performs for its own Jetpack
 * authorization URL endpoint, without depending on core's internal classes.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers
 */
trait InteractiveSessionTrait {

	/**
	 * Check that the request comes from a cookie-authenticated user and carries
	 * a valid `wp_rest` nonce, either as a `_wpnonce` parameter or an
	 * `X-WP-Nonce` header.
	 *
	 * @param Request $request The REST request.
	 *
	 * @return bool
	 */
	protected function is_interactive_session( Request $request ): bool {
		global $wp_rest_auth_cookie;

		$nonce = $request->get_param( '_wpnonce' ) ?? $request->get_header( 'X-WP-Nonce' );

		return is_user_logged_in()
			&& true === $wp_rest_auth_cookie
			&& is_string( $nonce )
			&& false !== wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * Get a permission callback that requires the `manage_woocommerce`
	 * capability and an interactive session.
	 *
	 * @return callable
	 */
	protected function get_interactive_permission_callback(): callable {
		return function ( Request $request ) {
			if ( ! $this->can_manage() ) {
				return false;
			}

			if ( ! $this->is_interactive_session( $request ) ) {
				return new WP_Error(
					'gla_rest_missing_session',
					__( 'Sorry, you cannot perform this action without an interactive admin session.', 'google-listings-and-ads' ),
					[ 'status' => rest_authorization_required_code() ]
				);
			}

			return true;
		};
	}
}
