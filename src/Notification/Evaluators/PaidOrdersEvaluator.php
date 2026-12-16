<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators;

use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\CachedNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\CachedNotificationEvaluatorTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationPriorities;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationSnoozeDurations;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\RevenueOrdersTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\SiteScopedNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\SuppressibleNotificationEvaluatorInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Class PaidOrdersEvaluator
 *
 * Fires once the merchant has 10 or more paid WooCommerce orders with revenue.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators
 */
class PaidOrdersEvaluator implements CachedNotificationEvaluatorInterface, SiteScopedNotificationEvaluatorInterface, SuppressibleNotificationEvaluatorInterface, Service {

	use CachedNotificationEvaluatorTrait;
	use RevenueOrdersTrait;

	private const MINIMUM_ORDERS = 10;

	/**
	 * Get the notification's unique ID.
	 *
	 * @return string
	 */
	public function get_id(): string {
		return 'paid-orders';
	}

	/**
	 * Evaluate whether the notification condition is met.
	 *
	 * @return bool
	 */
	protected function evaluate_condition(): bool {
		return $this->has_minimum_revenue_orders( self::MINIMUM_ORDERS );
	}

	/**
	 * Get the notification's priority.
	 *
	 * @return int
	 */
	public function get_priority(): int {
		return NotificationPriorities::PAID_ORDERS;
	}

	/**
	 * Get the snooze duration in seconds for temporary dismissals.
	 *
	 * @return int|null
	 */
	public function get_snooze_duration(): ?int {
		return NotificationSnoozeDurations::PAID_ORDERS;
	}

	/**
	 * IDs of the notifications that hide this one while their condition is met.
	 *
	 * A store whose sales are not growing almost always has 10 paid orders too, and both
	 * notifications ask the merchant to set up Google Ads. The campaign without sales notification
	 * only shows when the merchant already runs a campaign, while this notification asks them to set
	 * one up.
	 *
	 * @since x.x.x
	 *
	 * @return string[]
	 */
	public function get_suppressed_by(): array {
		return [ 'sales-not-growing', 'campaign-no-sales' ];
	}
}
