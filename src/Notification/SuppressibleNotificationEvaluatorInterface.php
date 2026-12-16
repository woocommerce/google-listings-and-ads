<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Notification;

defined( 'ABSPATH' ) || exit;

/**
 * Interface SuppressibleNotificationEvaluatorInterface
 *
 * Opt-in for evaluators whose notification overlaps with other notifications. NotificationService
 * hides the notification while the condition of any notification it names is met, even when that
 * notification is dismissed or snoozed.
 *
 * @since x.x.x
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Notification
 */
interface SuppressibleNotificationEvaluatorInterface extends NotificationEvaluatorInterface {

	/**
	 * IDs of the notifications that hide this one while their condition is met.
	 *
	 * @return string[]
	 */
	public function get_suppressed_by(): array;
}
