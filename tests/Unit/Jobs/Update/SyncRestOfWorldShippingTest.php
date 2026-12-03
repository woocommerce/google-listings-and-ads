<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs\Update;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\Update\SyncRestOfWorldShipping;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateShippingSettings;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingZone;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Class SyncRestOfWorldShippingTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs\Update
 */
class SyncRestOfWorldShippingTest extends UnitTest {

	protected const PROCESS_HOOK = 'gla/jobs/sync_rest_of_world_shipping/process_item';

	/** @var MockObject|ActionSchedulerInterface $action_scheduler */
	protected $action_scheduler;

	/** @var MockObject|ShippingZone $shipping_zone */
	protected $shipping_zone;

	/** @var MockObject|UpdateShippingSettings $update_shipping_settings */
	protected $update_shipping_settings;

	/** @var SyncRestOfWorldShipping $job */
	protected $job;

	public function setUp(): void {
		parent::setUp();

		$this->action_scheduler         = $this->createMock( ActionSchedulerInterface::class );
		$this->shipping_zone            = $this->createMock( ShippingZone::class );
		$this->update_shipping_settings = $this->createMock( UpdateShippingSettings::class );

		$this->job = new SyncRestOfWorldShipping(
			$this->action_scheduler,
			$this->createMock( ActionSchedulerJobMonitor::class ),
			$this->shipping_zone,
			$this->update_shipping_settings
		);
		$this->job->init();
	}

	public function test_schedule_does_not_depend_on_the_shipping_sync() {
		// Stores that don't sync shipping automatically must still be able to schedule it, or the
		// upgrade would keep it pending and retry it every hour.
		$this->update_shipping_settings->expects( $this->never() )->method( 'can_schedule' );
		$this->action_scheduler->method( 'has_scheduled_action' )->willReturn( false );
		$this->action_scheduler->expects( $this->once() )
			->method( 'schedule_immediate' )
			->with( self::PROCESS_HOOK );

		$this->assertTrue( $this->job->can_schedule( null ) );
		$this->job->schedule();
	}

	public function test_schedules_shipping_sync_when_rest_of_world_adds_rates() {
		$this->update_shipping_settings->method( 'can_schedule' )->willReturn( true );
		$this->shipping_zone->method( 'has_rest_of_world_rates' )->willReturn( true );

		$this->update_shipping_settings->expects( $this->once() )->method( 'schedule' );

		do_action( self::PROCESS_HOOK, [] );
	}

	public function test_does_not_sync_shipping_when_rest_of_world_adds_no_rates() {
		$this->update_shipping_settings->method( 'can_schedule' )->willReturn( true );
		$this->shipping_zone->method( 'has_rest_of_world_rates' )->willReturn( false );

		$this->update_shipping_settings->expects( $this->never() )->method( 'schedule' );

		do_action( self::PROCESS_HOOK, [] );
	}

	public function test_does_not_sync_shipping_when_the_shipping_sync_cannot_run() {
		// Shipping is set up manually, Merchant Center is disconnected, or a sync is already queued.
		$this->update_shipping_settings->method( 'can_schedule' )->willReturn( false );

		$this->shipping_zone->expects( $this->never() )->method( 'has_rest_of_world_rates' );
		$this->update_shipping_settings->expects( $this->never() )->method( 'schedule' );

		do_action( self::PROCESS_HOOK, [] );
	}
}
