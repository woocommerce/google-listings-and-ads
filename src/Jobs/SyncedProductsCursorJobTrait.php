<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs;

use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Pages through all synced products by ID instead of by offset.
 *
 * For batched jobs that unsync or delete products as they go. Each batch then shrinks
 * the list the next one is read from, so an offset would skip as many products as were
 * removed. A cursor only asks for products after the last ID already seen.
 *
 * To be used in classes that extend AbstractProductSyncerBatchedJob.
 *
 * @since x.x.x
 */
trait SyncedProductsCursorJobTrait {

	/**
	 * Enqueue the "create_batch" action, starting the cursor at 0, provided it doesn't already exist.
	 *
	 * @param array $args
	 */
	public function schedule( array $args = [] ) {
		$this->schedule_create_batch_action( 0 );
	}

	/**
	 * Handles batch creation action hook.
	 *
	 * An action queued before this job used a cursor holds a batch number. That is read
	 * as a low product ID, so the run starts over from near the beginning.
	 *
	 * @hooked gla/jobs/{$job_name}/create_batch
	 *
	 * @param int $last_id The highest product ID seen so far (0 on first run).
	 *
	 * @throws Exception If an error occurs.
	 * @throws JobException If the job failure rate is too high.
	 */
	public function handle_create_batch_action( int $last_id ) {
		$create_batch_hook = $this->get_create_batch_hook();
		$create_batch_args = [ $last_id ];

		$this->monitor->validate_failure_rate( $this, $create_batch_hook, $create_batch_args );
		if ( $this->retry_on_timeout ) {
			$this->monitor->attach_timeout_monitor( $create_batch_hook, $create_batch_args );
		}

		$items = $this->get_batch( $last_id );

		if ( empty( $items ) ) {
			// If no more items the job is complete.
			$this->handle_complete( $last_id );
		} else {
			$this->schedule_process_action( $items );
			$this->schedule_create_batch_action( max( $items ) );
		}

		$this->monitor->detach_timeout_monitor( $create_batch_hook, $create_batch_args );
	}

	/**
	 * Get a single batch of items.
	 *
	 * If no items are returned the job will stop.
	 *
	 * @param int $last_id The cursor: fetch products with ID strictly greater than this value.
	 *
	 * @return int[]
	 */
	public function get_batch( int $last_id ): array {
		return $this->product_repository->find_synced_product_ids_after_id( $last_id, $this->get_batch_size() );
	}
}
