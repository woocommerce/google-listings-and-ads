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
 * Name only notifications that can't be dismissed for good, since one that is would hide this one
 * for as long as its condition is met. The rules must not form a cycle either, or the
 * notifications in it hide each other.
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
