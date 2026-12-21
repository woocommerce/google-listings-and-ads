<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\Google;

defined( 'ABSPATH' ) || exit;

/**
 * Interface ScopesInterface
 *
 * Implemented by features that add OAuth scopes to the shared Google connection, on top of its
 * base scopes. Every authorization on that connection grants only the base scopes plus the
 * scopes it requests, so each request asks again for the scopes listed here that are
 * already granted, or the other features lose their access.
 *
 * Implementations must be registered with tags in the container to be found.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\Google
 */
interface ScopesInterface {

	/**
	 * Get the scopes this feature adds to the shared Google connection.
	 *
	 * @return string[] Fully-qualified Google OAuth scope URLs.
	 */
	public function get_scopes(): array;
}
