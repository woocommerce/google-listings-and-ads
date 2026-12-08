<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators;

use Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits\MPNMigrationUtilities;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\MigrateMPN;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationPriorities;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationSnoozeDurations;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\SiteScopedNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\ServiceBasedMerchantState;
use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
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
 * The migration belongs to the store, so the notification's state is stored per site, not per user.
 *
 * @since x.x.x
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators
 */
class MpnMigrationAvailableEvaluator implements SiteScopedNotificationEvaluatorInterface, MerchantCenterAwareInterface, OptionsAwareInterface, Service {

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

	/**
	 * MpnMigrationAvailableEvaluator constructor.
	 *
	 * @param wpdb                      $wpdb
	 * @param ServiceBasedMerchantState $service_based_merchant_state
	 */
	public function __construct( wpdb $wpdb, ServiceBasedMerchantState $service_based_merchant_state ) {
		$this->wpdb                         = $wpdb;
		$this->service_based_merchant_state = $service_based_merchant_state;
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
	 * @return bool
	 */
	public function should_show(): bool {
		if ( MigrateMPN::MPN_MIGRATION_READY !== $this->get_mpn_migration_status() ) {
			return false;
		}

		// Service-based stores have no Product Feed page to open the migration from.
		if ( $this->service_based_merchant_state->is_service_based_merchant() ) {
			return false;
		}

		if ( ! $this->merchant_center->is_connected() ) {
			return false;
		}

		return $this->has_mpn_to_migrate();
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
	 * or, with Yoast WooCommerce SEO active, Yoast identifiers. The Yoast check doesn't look
	 * inside the stored identifiers, so a store with only Yoast GTINs also counts.
	 *
	 * @return bool
	 */
	protected function has_mpn_to_migrate(): bool {
		if ( $this->has_meta_value( $this->prefix_meta_key( 'mpn' ) ) ) {
			return true;
		}

		if ( ! defined( 'WPSEO_WOO_VERSION' ) ) {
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
	 * Whether any product or variation the migration covers has a non-empty value for the given meta key.
	 *
	 * @param string $meta_key
	 *
	 * @return bool
	 */
	protected function has_meta_value( string $meta_key ): bool {
		// Same statuses as the migration job, so trashed products don't count.
		$statuses = $this->get_mpn_migration_statuses();

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $this->wpdb is the injected wpdb instance; only one %s placeholder per status is interpolated, and the query is prepared inline.
		$status_placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$found               = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT 1 FROM %i AS pm INNER JOIN %i AS p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s AND pm.meta_value <> ''
				AND p.post_type IN ( 'product', 'product_variation' ) AND p.post_status IN ( {$status_placeholders} )
				LIMIT 1",
				$this->wpdb->postmeta,
				$this->wpdb->posts,
				$meta_key,
				...$statuses
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return null !== $found;
	}
}
