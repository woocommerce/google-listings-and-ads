<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits;

use Automattic\WooCommerce\GoogleListingsAndAds\Integration\YoastWooCommerceSeo;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\MigrateMPN;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Exception;
use WC_Product;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Trait MPNMigrationUtilities
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits
 *
 * @since x.x.x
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

	/**
	 * Gets the MPN value to copy into the core MPN field, before validation.
	 *
	 * A variation without its own value uses its parent's value, the same way
	 * the parent's attributes are merged into a variation when it is synced.
	 *
	 * @param WC_Product $product The product
	 *
	 * @return mixed The value as returned by the filter. Validate it before use.
	 */
	protected function get_mpn( WC_Product $product ) {
		$mpn = $this->attribute_manager->get_value( $product, 'mpn' );

		if ( ( null === $mpn || '' === $mpn ) && $product instanceof WC_Product_Variation ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof WC_Product ) {
				$mpn = $this->attribute_manager->get_all_values( $parent )['mpn'] ?? null;
			}
		}

		/**
		 * Filters the value of the MPN before performing the migration.
		 * This value will be the one that we copy inside the Product Inventory MPN.
		 *
		 * @since x.x.x
		 *
		 * @param mixed      $mpn     The MPN stored by Google for WooCommerce, or null when there is none.
		 * @param WC_Product $product The product or variation being migrated.
		 */
		return apply_filters( 'woocommerce_gla_mpn_migration_value', $mpn, $product );
	}

	/**
	 * Returns the reason to skip a value from `get_mpn()`, or null when it can be migrated.
	 *
	 * @param WC_Product $product
	 * @param mixed      $mpn
	 *
	 * @return string|null
	 */
	protected function get_mpn_skip_message( WC_Product $product, $mpn ): ?string {
		if ( null === $mpn ) {
			return $this->error_mpn_not_found( $product );
		}

		if ( ! is_scalar( $mpn ) || is_bool( $mpn ) ) {
			return $this->error_mpn_invalid( $product, gettype( $mpn ) );
		}

		$mpn = $this->prepare_mpn( $mpn );
		if ( '' === $mpn ) {
			return $this->error_mpn_not_found( $product );
		}

		// The Yoast WooCommerce SEO placeholder is left as is when that plugin is not active to resolve it.
		if ( 0 === strpos( $mpn, YoastWooCommerceSeo::SOURCE_VALUE ) ) {
			return $this->error_mpn_invalid( $product, $mpn );
		}

		return null;
	}

	/**
	 * Prepares an MPN that passed `get_mpn_skip_message()` to be saved.
	 *
	 * @param int|float|string $mpn
	 *
	 * @return string
	 */
	protected function prepare_mpn( $mpn ): string {
		return trim( (string) $mpn );
	}

	/**
	 * Gets the message when the MPN is invalid.
	 *
	 * @param WC_Product $product
	 * @param string     $mpn
	 *
	 * @return string
	 */
	protected function error_mpn_invalid( WC_Product $product, string $mpn ): string {
		return sprintf( 'MPN [ %s ] has been skipped for Product ID: %s - %s. Invalid MPN was found.', $mpn, $product->get_id(), $product->get_name() );
	}

	/**
	 * Gets the message when the MPN is already in the Product Inventory.
	 *
	 * @param WC_Product $product
	 *
	 * @return string
	 */
	protected function error_mpn_already_set( WC_Product $product ): string {
		return sprintf( 'MPN has been skipped for Product ID: %s - %s. MPN was found in Product Inventory tab.', $product->get_id(), $product->get_name() );
	}

	/**
	 * Gets the message when the MPN is not found.
	 *
	 * @param WC_Product $product
	 *
	 * @return string
	 */
	protected function error_mpn_not_found( WC_Product $product ): string {
		return sprintf( 'MPN has been skipped for Product ID: %s - %s. No MPN was found', $product->get_id(), $product->get_name() );
	}

	/**
	 * Gets the message when the MPN had an error when saving.
	 *
	 * @param WC_Product $product
	 * @param string     $mpn
	 * @param Exception  $e
	 *
	 * @return string
	 */
	protected function error_mpn_not_saved( WC_Product $product, string $mpn, Exception $e ): string {
		return sprintf( 'MPN [ %s ] for Product ID: %s - %s has an error - %s', $mpn, $product->get_id(), $product->get_name(), $e->getMessage() );
	}

	/**
	 * Gets the message when the MPN is successfully migrated.
	 *
	 * @param WC_Product $product
	 * @param string     $mpn
	 *
	 * @return string
	 */
	protected function successful_migrated_mpn( WC_Product $product, string $mpn ): string {
		return sprintf( 'MPN [ %s ] has been migrated for Product ID: %s - %s', $mpn, $product->get_id(), $product->get_name() );
	}
}
