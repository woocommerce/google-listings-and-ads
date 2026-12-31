<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\Product\FilteredProductList;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\JobException;
use Exception;
use WC_Product;

/*
 * Contains AbstractBatchedActionSchedulerJob methods.
 *
 * @since 2.2.0
 */
trait SyncableProductsBatchedActionSchedulerJobTrait {

	/**
	 * Get a single batch of items.
	 *
	 * If no items are returned the job will stop.
	 *
	 * @param int $batch_number The batch number increments for each new batch in the job cycle.
	 *
	 * @return WC_Product[]
	 */
	public function get_batch( int $batch_number ): array {
		return $this->get_filtered_batch( $batch_number )->get();
	}

	/**
	 * Get a single filtered batch of items.
	 *
	 * If no items are returned the job will stop.
	 *
	 * @since 1.4.0
	 *
	 * @param int $batch_number The batch number increments for each new batch in the job cycle.
	 *
	 * @return FilteredProductList
	 */
	protected function get_filtered_batch( int $batch_number ): FilteredProductList {
		// Keep get_batch( N ) random-access and queued offset pages from older plugin versions intact.
		$last_id = func_get_args()[1] ?? null;
		$offset  = $this->get_query_offset( $batch_number );
		$args    = [];
		if ( is_int( $last_id ) && $last_id >= 0 ) {
			$args   = [ 'gla_after_id' => $last_id ];
			$offset = 0;
		}

		return $this->product_repository->find_sync_ready_products( $args, $this->get_batch_size(), $offset );
	}

	/**
	 * Handles batch creation action hook.
	 *
	 * @hooked gla/jobs/{$job_name}/create_batch
	 *
	 * Schedules an action to run immediately for the items in the batch.
	 * Uses the unfiltered count to check if there are additional batches.
	 *
	 * @since 1.4.0
	 *
	 * @param int $batch_number The batch number increments for each new batch in the job cycle.
	 *
	 * @throws Exception If an error occurs.
	 * @throws JobException If the job failure rate is too high.
	 */
	public function handle_create_batch_action( int $batch_number ) {
		$create_batch_hook = $this->get_create_batch_hook();
		// Preserve the one-parameter signature for subclasses and the original arguments for retries.
		$create_batch_args = func_get_args();
		$last_id           = $create_batch_args[1] ?? null;
		if ( 1 === $batch_number && ! has_filter( 'woocommerce_gla_product_query_args' ) ) {
			// A custom order cannot safely be paged by ascending ID.
			$last_id = 0;
		}

		$this->monitor->validate_failure_rate( $this, $create_batch_hook, $create_batch_args );
		if ( $this->retry_on_timeout ) {
			$this->monitor->attach_timeout_monitor( $create_batch_hook, $create_batch_args );
		}

		$items = $this->get_filtered_batch( $batch_number, $last_id );

		if ( 0 === $items->get_unfiltered_count() ) {
			// if no more items the job is complete
			$this->handle_complete( $batch_number );
		} else {
			// if items, schedule the process action
			if ( count( $items ) ) {
				$this->schedule_process_action( $items->get_product_ids() );
			}

			// Add another "create_batch" action to handle unfiltered items.
			// The last batch created here will be an empty batch, it
			// will call "handle_complete" to finish the job.
			$next_id = $items->get_sync_cursor();
			if ( null !== $next_id && $next_id > $last_id ) {
				$this->schedule_create_batch_action( $batch_number + 1, $next_id );
			} else {
				$this->schedule_create_batch_action( $batch_number + 1 );
			}
		}

		$this->monitor->detach_timeout_monitor( $create_batch_hook, $create_batch_args );
	}
}
