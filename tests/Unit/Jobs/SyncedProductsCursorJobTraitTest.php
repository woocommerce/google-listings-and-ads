<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchProductResponse;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\CleanupProductsJob;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\CleanupSyncedProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\DeleteAllProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\Update\CleanupProductTargetCountriesJob;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\BatchProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductMetaHandler;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductSyncer;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\ContainerAwareUnitTest;
use WC_Helper_Product;
use WC_Product;

/**
 * Runs the jobs that use the trait from start to end against products in the database.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs
 */
class SyncedProductsCursorJobTraitTest extends ContainerAwareUnitTest {

	/**
	 * @dataProvider provide_jobs
	 *
	 * @param string $job_class
	 * @param int    $first_batch_argument Argument of the first create_batch action to run, or -1 to schedule the job.
	 */
	public function test_job_reaches_every_synced_product( string $job_class, int $first_batch_argument ) {
		add_filter(
			'woocommerce_gla_batched_job_size',
			function () {
				return 2;
			}
		);

		$product_repository = $this->container->get( ProductRepository::class );
		$product_meta       = $this->container->get( ProductMetaHandler::class );
		for ( $i = 0; $i < 7; $i++ ) {
			$product_meta->update_google_ids( WC_Helper_Product::create_simple_product(), [ 'US' => "en~US~gla_{$i}" ] );
		}

		// A product that is unsynced or deleted from Google loses its Google IDs.
		$remove_google_ids = function ( WC_Product $product ) use ( $product_meta ) {
			$product_meta->delete_google_ids( $product );
		};

		$batch_product_helper = $this->createMock( BatchProductHelper::class );
		$batch_product_helper->method( 'mark_batch_as_unsynced' )->willReturnCallback(
			function ( array $ids ) use ( $remove_google_ids ) {
				array_map( $remove_google_ids, array_map( 'wc_get_product', $ids ) );
			}
		);
		$batch_product_helper->method( 'generate_stale_products_delete_entries' )->willReturnArgument( 0 );
		$batch_product_helper->method( 'generate_stale_countries_delete_entries' )->willReturnArgument( 0 );

		$delete_products = function ( array $products ) use ( $remove_google_ids ) {
			array_map( $remove_google_ids, $products );
			return $this->createMock( BatchProductResponse::class );
		};
		$product_syncer  = $this->createMock( ProductSyncer::class );
		$product_syncer->method( 'delete' )->willReturnCallback( $delete_products );
		$product_syncer->method( 'delete_mapi_entries' )->willReturnCallback( $delete_products );

		$merchant_center = $this->createMock( MerchantCenterService::class );
		$merchant_center->method( 'is_ready_for_syncing' )->willReturn( true );
		$merchant_center->method( 'is_connected' )->willReturn( false );

		$queue            = [];
		$action_scheduler = $this->createMock( ActionSchedulerInterface::class );
		$action_scheduler->method( 'schedule_immediate' )->willReturnCallback(
			function ( string $hook, array $args = [] ) use ( &$queue ) {
				$queue[] = [ $hook, $args ];
				return count( $queue );
			}
		);

		$job = new $job_class(
			$action_scheduler,
			$this->createMock( ActionSchedulerJobMonitor::class ),
			$product_syncer,
			$product_repository,
			$batch_product_helper,
			$merchant_center,
			$this->createMock( MerchantStatuses::class )
		);
		$job->init();

		if ( -1 === $first_batch_argument ) {
			$job->schedule();
		} else {
			$queue[] = [ "gla/jobs/{$job->get_name()}/create_batch", [ $first_batch_argument ] ];
		}

		// Run the queued actions in order, as Action Scheduler does.
		while ( $queue ) {
			[ $hook, $args ] = array_shift( $queue );
			do_action_ref_array( $hook, $args );
		}

		$this->assertSame( [], $product_repository->find_synced_product_ids() );
	}

	public function provide_jobs(): array {
		return [
			'unsync after a disconnect'                 => [ CleanupSyncedProducts::class, -1 ],
			'delete stale products'                     => [ CleanupProductsJob::class, -1 ],
			'delete stale countries'                    => [ CleanupProductTargetCountriesJob::class, -1 ],
			'delete all products'                       => [ DeleteAllProducts::class, -1 ],
			'action queued with a batch number' => [ CleanupSyncedProducts::class, 2 ],
		];
	}
}
