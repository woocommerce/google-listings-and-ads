<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs\Update;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\AbstractActionSchedulerJob;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateShippingSettings;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingZone;

defined( 'ABSPATH' ) || exit;

/**
 * Class SyncRestOfWorldShipping
 *
 * Syncs the shipping settings once for stores whose "Rest of the World" shipping zone now adds rates, so countries
 * covered only by that zone get their shipping without waiting for the next shipping settings change.
 *
 * The job itself can always be scheduled, so a store that doesn't sync shipping automatically isn't kept waiting
 * for it. When it runs, it only schedules the shipping settings sync if that sync can run.
 *
 * @since x.x.x
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Jobs\Update
 */
class SyncRestOfWorldShipping extends AbstractActionSchedulerJob {

	/**
	 * @var ShippingZone
	 */
	protected $shipping_zone;

	/**
	 * @var UpdateShippingSettings
	 */
	protected $update_shipping_settings;

	/**
	 * SyncRestOfWorldShipping constructor.
	 *
	 * @param ActionSchedulerInterface  $action_scheduler
	 * @param ActionSchedulerJobMonitor $monitor
	 * @param ShippingZone              $shipping_zone
	 * @param UpdateShippingSettings    $update_shipping_settings
	 */
	public function __construct(
		ActionSchedulerInterface $action_scheduler,
		ActionSchedulerJobMonitor $monitor,
		ShippingZone $shipping_zone,
		UpdateShippingSettings $update_shipping_settings
	) {
		parent::__construct( $action_scheduler, $monitor );
		$this->shipping_zone            = $shipping_zone;
		$this->update_shipping_settings = $update_shipping_settings;
	}

	/**
	 * Get the name of the job.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'sync_rest_of_world_shipping';
	}

	/**
	 * Schedule the job.
	 *
	 * @param array $args - arguments.
	 */
	public function schedule( array $args = [] ) {
		if ( $this->can_schedule() ) {
			$this->action_scheduler->schedule_immediate( $this->get_process_item_hook() );
		}
	}

	/**
	 * Schedules the shipping settings sync when the "Rest of the World" zone adds rates.
	 *
	 * The shipping settings sync can only be scheduled when Merchant Center is connected and shipping is synced
	 * automatically, so stores that set up shipping manually are left alone. A sync that is already queued runs
	 * with the updated code, so it isn't queued again.
	 *
	 * @param array $items Unused.
	 */
	protected function process_items( array $items ) {
		if ( ! $this->update_shipping_settings->can_schedule() || ! $this->shipping_zone->has_rest_of_world_rates() ) {
			return;
		}

		$this->update_shipping_settings->schedule();
	}
}
