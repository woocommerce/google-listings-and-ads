<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Notification;

use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationSnoozeDurations;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\SuppressibleNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\ContainerAwareUnitTest;

defined( 'ABSPATH' ) || exit;

/**
 * Class NotificationSuppressionRulesTest
 *
 * Checks the hiding rules of the registered notification evaluators, since an ID that doesn't
 * match a registered notification turns its rule off without any other test failing.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Notification
 */
class NotificationSuppressionRulesTest extends ContainerAwareUnitTest {

	public function test_every_suppressing_id_is_another_registered_notification() {
		$evaluators   = $this->container->get( NotificationEvaluatorInterface::class );
		$ids          = array_map(
			static function ( NotificationEvaluatorInterface $evaluator ): string {
				return $evaluator->get_id();
			},
			$evaluators
		);
		$suppressible = array_filter(
			$evaluators,
			static function ( NotificationEvaluatorInterface $evaluator ): bool {
				return $evaluator instanceof SuppressibleNotificationEvaluatorInterface;
			}
		);

		$this->assertNotEmpty( $suppressible );

		foreach ( $suppressible as $evaluator ) {
			foreach ( $evaluator->get_suppressed_by() as $suppressing_id ) {
				$this->assertContains( $suppressing_id, $ids, "{$evaluator->get_id()} is hidden by an unregistered notification." );
				$this->assertNotSame( $evaluator->get_id(), $suppressing_id, "{$evaluator->get_id()} hides itself." );
			}
		}
	}

	public function test_no_notification_hides_itself_through_other_notifications() {
		$suppressed_by = [];

		foreach ( $this->get_evaluators_by_id() as $id => $evaluator ) {
			if ( $evaluator instanceof SuppressibleNotificationEvaluatorInterface ) {
				$suppressed_by[ $id ] = $evaluator->get_suppressed_by();
			}
		}

		foreach ( array_keys( $suppressed_by ) as $id ) {
			$this->assertNotContains( $id, $this->get_all_suppressing_ids( $id, $suppressed_by ), "{$id} hides itself through other notifications." );
		}
	}

	public function test_every_suppressing_notification_can_not_be_dismissed_for_good() {
		$evaluators = $this->get_evaluators_by_id();

		foreach ( $evaluators as $evaluator ) {
			if ( ! $evaluator instanceof SuppressibleNotificationEvaluatorInterface ) {
				continue;
			}

			foreach ( $evaluator->get_suppressed_by() as $suppressing_id ) {
				$this->assertArrayHasKey( $suppressing_id, $evaluators );

				$snooze = $evaluators[ $suppressing_id ]->get_snooze_duration();

				$this->assertTrue(
					NotificationSnoozeDurations::UNTIL_NEXT_LOGIN === $snooze || ( is_int( $snooze ) && $snooze > 0 ),
					"{$suppressing_id} can be dismissed for good, so it would hide {$evaluator->get_id()} for as long as its condition is met."
				);
			}
		}
	}

	/**
	 * Get the registered notification evaluators, keyed by ID.
	 *
	 * @return NotificationEvaluatorInterface[]
	 */
	private function get_evaluators_by_id(): array {
		$evaluators = [];

		foreach ( $this->container->get( NotificationEvaluatorInterface::class ) as $evaluator ) {
			$evaluators[ $evaluator->get_id() ] = $evaluator;
		}

		return $evaluators;
	}

	/**
	 * Get the IDs of every notification that hides the given one, directly or through others.
	 *
	 * @param string     $id            The notification ID.
	 * @param string[][] $suppressed_by The IDs that hide each notification, keyed by ID.
	 *
	 * @return string[]
	 */
	private function get_all_suppressing_ids( string $id, array $suppressed_by ): array {
		$found = [];
		$queue = $suppressed_by[ $id ] ?? [];

		while ( ! empty( $queue ) ) {
			$next = array_shift( $queue );

			if ( in_array( $next, $found, true ) ) {
				continue;
			}

			$found[] = $next;
			$queue   = array_merge( $queue, $suppressed_by[ $next ] ?? [] );
		}

		return $found;
	}
}
