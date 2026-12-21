<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators;

use Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits\MPNMigrationUtilities;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Integration\YoastWooCommerceSeo;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\MigrateMPN;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\CachedNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\CachedNotificationEvaluatorTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationPriorities;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationSnoozeDurations;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\SiteScopedNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\ServiceBasedMerchantState;
use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\MPN;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Class MpnMigrationAvailableEvaluator
 *
 * Fires when the store can migrate its Google for WooCommerce MPNs to the WooCommerce core
 * MPN field: Merchant Center is connected, the migration is ready (WooCommerce 11.4+ on a
 * store that had the Google for WooCommerce MPN field) and at least one product has an MPN
 * the migration could copy. It stops firing once the migration starts.
 *
 * Looking for a product to copy can scan every stored MPN, so that check is cached and refreshed
 * in the background. The cheaper checks run on every request, so the notification hides as soon
 * as the migration starts.
 *
 * The migration belongs to the store, so the notification's state is stored per site, not per user.
 *
 * @since 3.14.0
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators
 */
class MpnMigrationAvailableEvaluator implements CachedNotificationEvaluatorInterface, SiteScopedNotificationEvaluatorInterface, MerchantCenterAwareInterface, OptionsAwareInterface, Service {

	use CachedNotificationEvaluatorTrait {
		should_show as protected get_stored_result;
		needs_refresh as protected stored_result_needs_refresh;
	}
	use MerchantCenterAwareTrait;
	use MPNMigrationUtilities;
	use PluginHelper;

	/**
	 * Yoast WooCommerce SEO meta keys that hold product and variation identifiers, MPN included.
	 */
	protected const YOAST_IDENTIFIER_META_KEYS = [ 'wpseo_global_identifier_values', 'wpseo_variation_global_identifiers_values' ];

	/** @var wpdb */
	protected $wpdb;

	/** @var ServiceBasedMerchantState */
	protected $service_based_merchant_state;

	/** @var AttributeManager */
	protected $attribute_manager;

	/**
	 * MpnMigrationAvailableEvaluator constructor.
	 *
	 * @param wpdb                      $wpdb
	 * @param ServiceBasedMerchantState $service_based_merchant_state
	 * @param AttributeManager          $attribute_manager
	 */
	public function __construct( wpdb $wpdb, ServiceBasedMerchantState $service_based_merchant_state, AttributeManager $attribute_manager ) {
		$this->wpdb                         = $wpdb;
		$this->service_based_merchant_state = $service_based_merchant_state;
		$this->attribute_manager            = $attribute_manager;
	}

	/**
	 * Get the notification's unique ID.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'mpn-migration-available';
	}

	/**
	 * Whether the notification's condition is currently met.
	 *
	 * The migration checks run before the stored result, so the notification hides as soon as
	 * the migration starts, without waiting for a refresh.
	 *
	 * @return bool
	 */
	public function should_show(): bool {
		return $this->is_migration_offerable() && $this->get_stored_result();
	}

	/**
	 * Whether the stored result is missing or stale and should be recalculated.
	 *
	 * A store that can't start the migration never needs the product lookup.
	 *
	 * @return bool
	 */
	public function needs_refresh(): bool {
		return $this->is_migration_offerable() && $this->stored_result_needs_refresh();
	}

	/**
	 * Evaluate whether the notification condition is met.
	 *
	 * @return bool
	 */
	protected function evaluate_condition(): bool {
		return $this->has_mpn_to_migrate();
	}

	/**
	 * Whether the store can start the migration: it is ready, the store isn't service-based,
	 * and Merchant Center is connected.
	 *
	 * @return bool
	 */
	protected function is_migration_offerable(): bool {
		if ( MigrateMPN::MPN_MIGRATION_READY !== $this->get_mpn_migration_status() ) {
			return false;
		}

		// Service-based stores have no Product Feed page to open the migration from.
		if ( $this->service_based_merchant_state->is_service_based_merchant() ) {
			return false;
		}

		return $this->merchant_center->is_connected();
	}

	/**
	 * Get the notification's priority.
	 *
	 * @return int
	 */
	public function get_priority(): int {
		return NotificationPriorities::MPN_MIGRATION_AVAILABLE;
	}

	/**
	 * Get the snooze duration in seconds for temporary dismissals.
	 *
	 * @return int|null
	 */
	public function get_snooze_duration(): ?int {
		return NotificationSnoozeDurations::MPN_MIGRATION_AVAILABLE;
	}

	/**
	 * Whether any product has a value the migration could copy: a Google for WooCommerce MPN,
	 * or, with Yoast WooCommerce SEO active, Yoast identifiers. Products that already have a
	 * core MPN, and product types the MPN attribute doesn't apply to (variable products by default),
	 * don't count for the Google for WooCommerce MPN. The Yoast check doesn't look
	 * inside the stored identifiers or at the core MPN, since a variation can take its
	 * parent's Yoast identifiers, so a store with only Yoast GTINs also counts.
	 *
	 * @return bool
	 */
	protected function has_mpn_to_migrate(): bool {
		if ( $this->has_meta_value( $this->prefix_meta_key( 'mpn' ), true ) ) {
			return true;
		}

		if ( ! $this->is_yoast_active() ) {
			return false;
		}

		foreach ( self::YOAST_IDENTIFIER_META_KEYS as $meta_key ) {
			if ( $this->has_meta_value( $meta_key ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get the product types the MPN attribute doesn't apply to. The migration copies nothing for them.
	 *
	 * @return string[]
	 */
	protected function get_product_types_without_mpn(): array {
		$product_types = array_merge( array_keys( wc_get_product_types() ), [ 'variation' ] );

		return array_values(
			array_filter(
				$product_types,
				function ( string $product_type ) {
					return ! isset( $this->attribute_manager->get_attribute_types_for_product_types( [ $product_type ] )[ MPN::get_id() ] );
				}
			)
		);
	}

	/**
	 * Whether Yoast WooCommerce SEO is active.
	 *
	 * @return bool
	 */
	protected function is_yoast_active(): bool {
		return defined( 'WPSEO_WOO_VERSION' );
	}

	/**
	 * Whether any product or variation the migration covers has a non-empty value for the given meta key.
	 *
	 * @param string $meta_key
	 * @param bool   $is_mpn_source Whether the meta key holds the Google for WooCommerce MPN. Its value is
	 *                              copied only to the same product, so products with a core MPN are skipped,
	 *                              and so are values that select Yoast WooCommerce SEO as the source, which
	 *                              are resolved from the Yoast meta, and product types without the MPN attribute.
	 *
	 * @return bool
	 */
	protected function has_meta_value( string $meta_key, bool $is_mpn_source = false ): bool {
		// Same statuses as the migration job, so trashed products don't count.
		$statuses = MigrateMPN::PRODUCT_STATUSES;
		$args     = [ $this->wpdb->postmeta, $this->wpdb->posts, $meta_key ];

		$mpn_source_clause = '';
		if ( $is_mpn_source ) {
			// Compared as binary, case-sensitive like the migration's own check.
			$mpn_source_clause = "AND NOT EXISTS ( SELECT 1 FROM %i AS core WHERE core.post_id = pm.post_id AND core.meta_key = '_mpn' AND TRIM( core.meta_value ) <> '' )
				AND CAST( pm.meta_value AS BINARY ) <> %s AND CAST( pm.meta_value AS BINARY ) NOT LIKE %s";
			$args[]            = $this->wpdb->postmeta;
			$args[]            = YoastWooCommerceSeo::SOURCE_VALUE;
			$args[]            = $this->wpdb->esc_like( YoastWooCommerceSeo::SOURCE_VALUE . ':' ) . '%';

			$excluded_types = $this->get_product_types_without_mpn();
			if ( in_array( 'variation', $excluded_types, true ) ) {
				$mpn_source_clause .= " AND p.post_type <> 'product_variation'";
			}

			// Products store their type as a product_type term. Variations have none.
			$excluded_types = array_values( array_diff( $excluded_types, [ 'variation' ] ) );
			if ( ! empty( $excluded_types ) ) {
				$type_placeholders  = implode( ', ', array_fill( 0, count( $excluded_types ), '%s' ) );
				$mpn_source_clause .= " AND NOT EXISTS ( SELECT 1 FROM %i AS tr INNER JOIN %i AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = tt.term_id
					WHERE tr.object_id = pm.post_id AND tt.taxonomy = 'product_type' AND t.slug IN ( {$type_placeholders} ) )";
				array_push( $args, $this->wpdb->term_relationships, $this->wpdb->term_taxonomy, $this->wpdb->terms, ...$excluded_types );
			}
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $this->wpdb is the injected wpdb instance; the interpolated clauses hold only %i and %s placeholders, and the query is prepared inline.
		$status_placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$found               = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT 1 FROM %i AS pm INNER JOIN %i AS p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s AND TRIM( pm.meta_value ) <> '' {$mpn_source_clause}
				AND p.post_type IN ( 'product', 'product_variation' ) AND p.post_status IN ( {$status_placeholders} )
				LIMIT 1",
				...array_merge( $args, $statuses )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return null !== $found;
	}
}
