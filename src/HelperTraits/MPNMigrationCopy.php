<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits;

use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidValue;
use Automattic\WooCommerce\GoogleListingsAndAds\Integration\YoastWooCommerceSeo;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\MigrateMPN;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\CoreMpnUtility;
use Exception;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Trait MPNMigrationCopy
 *
 * The copy step of the MPN migration, shared by the background job and the WP-CLI command.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits
 *
 * @since 3.14.0
 */
trait MPNMigrationCopy {

	use MPNMigrationUtilities;

	/**
	 * Logs a message about the migration of a product.
	 *
	 * @param string $message
	 *
	 * @return void
	 */
	abstract protected function debug( string $message ): void;

	/**
	 * @return ProductRepository
	 */
	abstract protected function get_product_repository(): ProductRepository;

	/**
	 * @return AttributeManager
	 */
	abstract protected function get_attribute_manager(): AttributeManager;

	/**
	 * Load the products of a migration batch, whatever their status.
	 *
	 * @param int[] $ids
	 *
	 * @return WC_Product[]
	 */
	protected function find_mpn_migration_products( array $ids ): array {
		return $this->get_product_repository()->find_by_ids( $ids, [ 'status' => MigrateMPN::PRODUCT_STATUSES ] );
	}

	/**
	 * Get the IDs of the products to migrate: every product that isn't trashed, in a stable order.
	 *
	 * Variations are not included; they are processed through their variable product.
	 *
	 * @param int $limit  Maximum number of IDs to return.
	 * @param int $offset Number of IDs to skip.
	 *
	 * @return int[]
	 */
	protected function get_mpn_migration_product_ids( int $limit, int $offset ): array {
		return $this->get_product_repository()->find_ids(
			[
				'status'  => MigrateMPN::PRODUCT_STATUSES,
				'type'    => 'any',
				'orderby' => 'ID',
				'order'   => 'ASC',
			],
			$limit,
			$offset
		);
	}

	/**
	 * Copies the Google for WooCommerce MPN of a product into its core MPN field, when that field is empty.
	 *
	 * Variable products are processed through their variations.
	 *
	 * @param WC_Product $product
	 *
	 * @return int The number of products whose MPN was copied.
	 */
	protected function migrate_product_mpn( WC_Product $product ): int {
		if ( $product instanceof WC_Product_Variable ) {
			$migrated = 0;
			// Not get_children(): it leaves out draft, pending and scheduled variations.
			$variations = $this->get_product_repository()->find(
				[
					'parent'  => $product->get_id(),
					'type'    => 'variation',
					'status'  => MigrateMPN::PRODUCT_STATUSES,
					'orderby' => 'ID',
					'order'   => 'ASC',
				]
			);
			foreach ( $variations as $variation ) {
				$migrated += $this->migrate_product_mpn( $variation );
			}

			return $migrated;
		}

		if ( $this->has_core_mpn( $product ) ) {
			$this->debug( $this->error_mpn_already_set( $product ) );
			return 0;
		}

		try {
			$mpn = $this->get_mpn( $product );
		} catch ( InvalidValue $e ) {
			// The MPN attribute doesn't apply to this product type.
			$this->debug( $this->error_mpn_not_found( $product ) );
			return 0;
		}

		$skip_message = $this->get_mpn_skip_message( $product, $mpn );
		if ( null !== $skip_message ) {
			$this->debug( $skip_message );
			return 0;
		}

		$mpn = $this->prepare_mpn( $mpn );

		// The product may have been edited since it was loaded. Check the stored value again right before writing.
		wp_cache_delete( $product->get_id(), 'post_meta' );
		if ( '' !== trim( (string) get_post_meta( $product->get_id(), '_mpn', true ) ) ) {
			$this->debug( $this->error_mpn_already_set( $product ) );
			return 0;
		}

		try {
			$product->set_mpn( $mpn );
			$product->save();
			$this->debug( $this->successful_migrated_mpn( $product, $mpn ) );
			return 1;
		} catch ( Exception $e ) {
			$this->report_mpn_not_saved( $this->error_mpn_not_saved( $product, $mpn, $e ) );
			return 0;
		}
	}

	/**
	 * Whether the product already has a core MPN, ignoring filters on the getter.
	 *
	 * @param WC_Product $product
	 *
	 * @return bool
	 */
	protected function has_core_mpn( WC_Product $product ): bool {
		return null !== CoreMpnUtility::get_core_mpn( $product, 'edit' );
	}

	/**
	 * Reports a product whose MPN couldn't be saved.
	 *
	 * @param string $message
	 *
	 * @return void
	 */
	protected function report_mpn_not_saved( string $message ): void {
		$this->debug( $message );
	}

	/**
	 * Gets the MPN value to copy into the core MPN field, before validation.
	 *
	 * A variation without its own value uses its parent's value, the same way
	 * the parent's attributes are merged into a variation when it is synced.
	 * By default the MPN attribute doesn't apply to variable products, so the parent has
	 * no value; this only applies when a site adds `variable` through the
	 * `woocommerce_gla_attribute_applicable_product_types_mpn` filter.
	 *
	 * @param WC_Product $product The product
	 *
	 * @return mixed The value as returned by the filter. Validate it before use.
	 */
	protected function get_mpn( WC_Product $product ) {
		$mpn = $this->get_attribute_manager()->get_value( $product, 'mpn' );

		if ( ( null === $mpn || '' === $mpn ) && $product instanceof WC_Product_Variation ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent instanceof WC_Product ) {
				$mpn = $this->get_attribute_manager()->get_all_values( $parent )['mpn'] ?? null;
			}
		}

		/**
		 * Filters the value of the MPN before performing the migration.
		 * This value will be the one that we copy inside the Product Inventory MPN.
		 *
		 * @since 3.14.0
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
		if ( YoastWooCommerceSeo::SOURCE_VALUE === $mpn || 0 === strpos( $mpn, YoastWooCommerceSeo::SOURCE_VALUE . ':' ) ) {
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
