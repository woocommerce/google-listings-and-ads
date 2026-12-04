<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\Google;

defined( 'ABSPATH' ) || exit;

/**
 * Trait GrantedScopesTrait
 *
 * For features that request their own scopes on the shared Google connection, so the request
 * also keeps the scopes other features were already granted. See {@see ScopesInterface}.
 *
 * Requires the using class to be container-aware.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\Google
 */
trait GrantedScopesTrait {

	/**
	 * Add the feature scopes already granted on the shared Google connection to the given scopes.
	 *
	 * @param string[] $scopes The scopes the request needs for its own feature.
	 *
	 * @return string[] The given scopes, followed by the granted ones, without duplicates.
	 */
	protected function with_granted_feature_scopes( array $scopes ): array {
		$granted = $this->container->has( Connection::class )
			? $this->container->get( Connection::class )->get_granted_feature_scopes()
			: [];

		return array_values( array_unique( array_merge( $scopes, $granted ) ) );
	}
}
