<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits;

use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\MigrateMPN;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Trait MPNMigrationUtilities
 *
 * Whether the MPN migration is available, and its status. The copy step lives in MPNMigrationCopy.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits
 *
 * @since 3.14.0
 */
trait MPNMigrationUtilities {

	use OptionsAwareTrait;

	/**
	 * Whether WooCommerce core has its own MPN field (added in WooCommerce 11.4).
	 *
	 * @return bool
	 */
	protected function is_mpn_available_in_core(): bool {
		return method_exists( WC_Product::class, 'get_mpn' );
	}

	/**
	 * Whether the MPN field should be hidden in the Google for WooCommerce product tab.
	 *
	 * The field is hidden only when Google for WooCommerce was first installed on a WooCommerce
	 * version that already had the core MPN field, so the store never had a reason to use ours.
	 * Stores that installed earlier keep a read-only field, so they can still see and migrate their values.
	 *
	 * @return bool
	 */
	protected function should_hide_mpn(): bool {
		// Don't hide in case MPN is not available in core.
		if ( ! $this->is_mpn_available_in_core() ) {
			return false;
		}

		$install_wc_version = $this->options()->get( OptionsInterface::INSTALL_WC_VERSION );

		// The "-dev" suffix makes 11.4 pre-releases (betas, RCs) count as 11.4.
		return is_string( $install_wc_version ) && '' !== $install_wc_version && version_compare( $install_wc_version, '11.4.0-dev', '>=' );
	}

	/**
	 * Get the status for the migration of MPN.
	 *
	 * MPN_MIGRATION_UNAVAILABLE: MPN is not available in core, or the MPN field is hidden in the extension.
	 * MPN_MIGRATION_READY: MPN is available in core and read-only in the extension. It's ready for migration.
	 * MPN_MIGRATION_STARTED: MPN migration is started.
	 * MPN_MIGRATION_COMPLETED: MPN migration is completed.
	 *
	 * @return string
	 */
	protected function get_mpn_migration_status(): string {
		if ( ! $this->is_mpn_available_in_core() || $this->should_hide_mpn() ) {
			return MigrateMPN::MPN_MIGRATION_UNAVAILABLE;
		}

		return $this->options()->get( OptionsInterface::MPN_MIGRATION_STATUS, MigrateMPN::MPN_MIGRATION_READY );
	}

	/**
	 * Get the options object.
	 * Notice classes with OptionsAwareTrait only get the options object auto-loaded if
	 * they are registered in the Container class.
	 * If they are instantiated on the fly (like the input fields), then this won't get done.
	 * That's why we need to fetch it from the container in case options field is null.
	 *
	 * @return OptionsInterface
	 */
	protected function options(): OptionsInterface {
		return $this->options ?? woogle_get_container()->get( OptionsInterface::class );
	}
}
