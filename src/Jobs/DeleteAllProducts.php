<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductSyncerException;

defined( 'ABSPATH' ) || exit;

/**
 * Class DeleteAllProducts
 *
 * Deletes all WooCommerce products from Google Merchant Center.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Jobs
 */
class DeleteAllProducts extends AbstractProductSyncerBatchedJob {

	use SyncedProductsCursorJobTrait;

	/**
	 * Get the name of the job.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'delete_all_products';
	}

	/**
	 * Process batch items.
	 *
	 * @param int[] $items A single batch of WooCommerce product IDs from the get_batch() method.
	 *
	 * @throws ProductSyncerException If an error occurs. The exception will be logged by ActionScheduler.
	 * @throws NonRetryableJobException If a product fails to delete for a reason that will not be retried.
	 */
	protected function process_items( array $items ) {
		$products = $this->product_repository->find_by_ids( $items );
		NonRetryableJobException::throw_if_delete_failed( $this->product_syncer->delete( $products ) );
	}

	/**
	 * Called when the job is completed.
	 *
	 * @since 2.6.4
	 *
	 * @param int $final_batch_number The last product ID the job reached. If equal to 0 then no items
	 *                                were processed by the job.
	 */
	protected function handle_complete( int $final_batch_number ) {
		$this->merchant_statuses->maybe_refresh_status_data( true );
	}
}
