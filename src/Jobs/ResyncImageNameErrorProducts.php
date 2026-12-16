<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductSyncerException;

defined( 'ABSPATH' ) || exit;

/**
 * Re-syncs the products whose last sync failed because image URL validation rejected an image name.
 *
 * Image names with characters such as ™, × or € used to fail validation. Image URLs are now
 * encoded so they pass, but the products that failed carry errors, which keeps them out of the
 * expiring products resubmission. Run once on upgrade, this syncs them again without a full
 * product sync.
 *
 * Batches are keyed by product ID rather than batch number: a product that syncs has its errors
 * cleared and drops out of the query, which would make an offset skip products.
 *
 * @since 3.12.0
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Jobs
 */
class ResyncImageNameErrorProducts extends AbstractProductSyncerBatchedJob {

	/**
	 * Get the name of the job.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'resync_image_name_error_products';
	}

	/**
	 * Handles batch creation action hook.
	 *
	 * The first batch starts at ID 1, the argument every batched job starts with (see
	 * AbstractBatchedActionSchedulerJob::schedule()). Each next batch starts after the highest
	 * ID of the previous one.
	 *
	 * @param int $from_id The lowest product ID to include in this batch.
	 */
	public function handle_create_batch_action( int $from_id ) {
		$create_batch_hook = $this->get_create_batch_hook();
		$create_batch_args = [ $from_id ];

		$this->monitor->validate_failure_rate( $this, $create_batch_hook, $create_batch_args );
		if ( $this->retry_on_timeout ) {
			$this->monitor->attach_timeout_monitor( $create_batch_hook, $create_batch_args );
		}

		$items = $this->get_batch( $from_id );

		if ( empty( $items ) ) {
			$this->handle_complete( $from_id );
		} else {
			$this->schedule_process_action( $items );
			$this->schedule_create_batch_action( max( $items ) + 1 );
		}

		$this->monitor->detach_timeout_monitor( $create_batch_hook, $create_batch_args );
	}

	/**
	 * Get a batch of product IDs, starting at the given ID.
	 *
	 * @param int $from_id The lowest product ID to include.
	 *
	 * @return int[]
	 */
	public function get_batch( int $from_id ): array {
		return $this->product_repository->find_image_name_error_product_ids( $from_id, $this->get_batch_size() );
	}

	/**
	 * Sync the products in a batch that are ready to sync.
	 *
	 * Uses the same lookup as product updates, so the sync-ready filters, channel visibility and
	 * publish status apply as on any other sync. Variable parents are left out: their failing
	 * variations are matched directly, and syncing a parent would sync its variations again.
	 *
	 * @param int[] $items A batch of WooCommerce product IDs from get_batch().
	 *
	 * @throws ProductSyncerException If an error occurs. The exception will be logged by ActionScheduler.
	 */
	protected function process_items( array $items ) {
		$products = $this->product_repository->find_sync_ready_products( [ 'include' => $items ] )->get();

		if ( empty( $products ) ) {
			return;
		}

		$this->product_syncer->update( $products );
	}
}
