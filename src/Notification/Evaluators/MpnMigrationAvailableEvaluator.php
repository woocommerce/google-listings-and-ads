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
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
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
 * @since x.x.x
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators
 */
class MpnMigrationAvailableEvaluator implements NotificationEvaluatorInterface, MerchantCenterAwareInterface, OptionsAwareInterface, Service {

	use MerchantCenterAwareTrait;
	use MPNMigrationUtilities;
	use PluginHelper;

	/**
	 * Yoast WooCommerce SEO meta keys that hold product and variation identifiers, MPN included.
	 */
	protected const YOAST_IDENTIFIER_META_KEYS = [ 'wpseo_global_identifier_values', 'wpseo_variation_global_identifiers_values' ];

	/** @var wpdb */
	protected $wpdb;

	/**
	 * MpnMigrationAvailableEvaluator constructor.
	 *
	 * @param wpdb $wpdb
	 */
	public function __construct( wpdb $wpdb ) {
		$this->wpdb = $wpdb;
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
	 * Whether any post has a non-empty value for the given meta key.
	 *
	 * @param string $meta_key
	 *
	 * @return bool
	 */
	protected function has_meta_value( string $meta_key ): bool {
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- $this->wpdb is the injected wpdb instance and the query is prepared inline.
		$found = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT 1 FROM %i WHERE meta_key = %s AND meta_value <> '' LIMIT 1",
				$this->wpdb->postmeta,
				$meta_key
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		return null !== $found;
	}
}
