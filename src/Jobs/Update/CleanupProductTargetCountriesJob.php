<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs\Update;

use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\AbstractProductSyncerBatchedJob;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\NonRetryableJobException;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\SyncedProductsCursorJobTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductSyncerException;

defined( 'ABSPATH' ) || exit;

/**
 * Class CleanupProductTargetCountriesJob
 *
 * Deletes the previous list of target countries which was in use before the
 * Global Offers option became available.
 *
 * @since 1.1.0
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Jobs\Update
 */
class CleanupProductTargetCountriesJob extends AbstractProductSyncerBatchedJob {

	use SyncedProductsCursorJobTrait;

	/**
	 * Get the name of the job.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'cleanup_product_target_countries';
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
		$products      = $this->product_repository->find_by_ids( $items );
		$stale_entries = $this->batch_product_helper->generate_stale_countries_delete_entries( $products );
		NonRetryableJobException::throw_if_delete_failed( $this->product_syncer->delete_mapi_entries( $stale_entries ) );
	}
}
