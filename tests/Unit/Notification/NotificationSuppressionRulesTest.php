<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Notification;

use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationEvaluatorInterface;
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
}
