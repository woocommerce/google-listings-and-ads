<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs\Update;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Settings as GoogleSettings;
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

	/** @var MockObject|GoogleSettings $google_settings */
	protected $google_settings;

	/** @var MockObject|ShippingZone $shipping_zone */
	protected $shipping_zone;

	/** @var MockObject|UpdateShippingSettings $update_shipping_settings */
	protected $update_shipping_settings;

	/** @var SyncRestOfWorldShipping $job */
	protected $job;

	public function setUp(): void {
		parent::setUp();

		$this->action_scheduler         = $this->createMock( ActionSchedulerInterface::class );
		$this->google_settings          = $this->createMock( GoogleSettings::class );
		$this->shipping_zone            = $this->createMock( ShippingZone::class );
		$this->update_shipping_settings = $this->createMock( UpdateShippingSettings::class );

		$this->job = new SyncRestOfWorldShipping(
			$this->action_scheduler,
			$this->createMock( ActionSchedulerJobMonitor::class ),
			$this->google_settings,
			$this->shipping_zone,
			$this->update_shipping_settings
		);
		$this->job->init();
	}

	public function test_can_be_scheduled_without_checking_the_shipping_sync() {
		// Stores that don't sync shipping from WooCommerce must still be able to schedule it, or the
		// upgrade would keep it pending and retry it every hour.
		$this->update_shipping_settings->expects( $this->never() )->method( 'can_schedule' );
		$this->action_scheduler->method( 'has_scheduled_action' )->willReturn( false );
		$this->action_scheduler->expects( $this->once() )
			->method( 'schedule_immediate' )
			->with( self::PROCESS_HOOK );

		// The upgrade asks with null args before scheduling.
		$this->assertTrue( $this->job->can_schedule( null ) );
		$this->job->schedule();
	}

	public function test_schedules_shipping_sync_when_rest_of_world_adds_rates() {
		$this->stub_store( true, true, true );

		$this->update_shipping_settings->expects( $this->once() )->method( 'schedule' );

		do_action( self::PROCESS_HOOK, [] );
	}

	public function test_does_not_sync_shipping_when_rest_of_world_adds_no_rates() {
		$this->stub_store( true, true, false );

		$this->update_shipping_settings->expects( $this->never() )->method( 'schedule' );

		do_action( self::PROCESS_HOOK, [] );
	}

	public function test_does_not_sync_shipping_when_the_shipping_sync_cannot_run() {
		// Merchant Center is disconnected, shipping isn't synced, or a sync (or its retry) is already queued.
		$this->stub_store( true, false, true );

		$this->update_shipping_settings->expects( $this->never() )->method( 'schedule' );

		do_action( self::PROCESS_HOOK, [] );
	}

	public function test_does_not_sync_shipping_when_rates_are_not_taken_from_woocommerce() {
		// Flat rates entered in the plugin don't read the "Rest of the World" zone, so a sync would change nothing.
		$this->stub_store( false, true, true );

		$this->update_shipping_settings->expects( $this->never() )->method( 'schedule' );

		do_action( self::PROCESS_HOOK, [] );
	}

	/**
	 * @param bool $rates_from_woocommerce Whether the store takes its shipping rates from WooCommerce.
	 * @param bool $sync_can_run           Whether the shipping settings sync can be scheduled with any arguments.
	 * @param bool $rest_of_world_rates    Whether the "Rest of the World" zone adds rates.
	 */
	protected function stub_store( bool $rates_from_woocommerce, bool $sync_can_run, bool $rest_of_world_rates ): void {
		$this->google_settings->method( 'should_get_shipping_rates_from_woocommerce' )->willReturn( $rates_from_woocommerce );
		$this->update_shipping_settings->method( 'can_schedule' )->with( null )->willReturn( $sync_can_run );
		$this->shipping_zone->method( 'has_rest_of_world_rates' )->willReturn( $rest_of_world_rates );
	}
}
