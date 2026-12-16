<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ResyncImageNameErrorProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\BatchProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\FilteredProductList;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductSyncer;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Product;

/**
 * Class ResyncImageNameErrorProductsTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs
 */
class ResyncImageNameErrorProductsTest extends UnitTest {

	/** @var MockObject|ActionSchedulerInterface $action_scheduler */
	protected $action_scheduler;

	/** @var MockObject|ProductSyncer $product_syncer */
	protected $product_syncer;

	/** @var MockObject|ProductRepository $product_repository */
	protected $product_repository;

	/** @var ResyncImageNameErrorProducts $job */
	protected $job;

	protected const JOB_NAME          = 'resync_image_name_error_products';
	protected const CREATE_BATCH_HOOK = 'gla/jobs/' . self::JOB_NAME . '/create_batch';
	protected const PROCESS_ITEM_HOOK = 'gla/jobs/' . self::JOB_NAME . '/process_item';

	public function setUp(): void {
		parent::setUp();

		$this->action_scheduler   = $this->createMock( ActionSchedulerInterface::class );
		$this->product_syncer     = $this->createMock( ProductSyncer::class );
		$this->product_repository = $this->createMock( ProductRepository::class );
		$merchant_center          = $this->createMock( MerchantCenterService::class );
		$merchant_center->method( 'is_ready_for_syncing' )->willReturn( true );

		$this->job = new ResyncImageNameErrorProducts(
			$this->action_scheduler,
			$this->createMock( ActionSchedulerJobMonitor::class ),
			$this->product_syncer,
			$this->product_repository,
			$this->createMock( BatchProductHelper::class ),
			$merchant_center,
			$this->createMock( MerchantStatuses::class )
		);

		add_filter(
			'woocommerce_gla_batched_job_size',
			function ( $batch_size, $job_name ) {
				return self::JOB_NAME === $job_name ? 2 : $batch_size;
			},
			10,
			2
		);

		$this->action_scheduler->method( 'has_scheduled_action' )->willReturn( false );

		$this->job->init();
	}

	public function test_schedule_starts_at_the_first_batch() {
		// PluginUpdate::is_queued_from_first_batch() checks for a queued run by this argument.
		$this->action_scheduler->expects( $this->once() )
			->method( 'schedule_immediate' )
			->with( self::CREATE_BATCH_HOOK, [ 1 ] );

		$this->job->schedule();
	}

	public function test_batches_start_after_the_highest_id_of_the_previous_batch() {
		$batch_a = [ 10, 20 ];
		$batch_b = [ 30 ];

		$this->product_repository->expects( $this->exactly( 3 ) )
			->method( 'find_image_name_error_product_ids' )
			->withConsecutive( [ 1, 2 ], [ 21, 2 ], [ 31, 2 ] )
			->willReturnOnConsecutiveCalls( $batch_a, $batch_b, [] );

		$this->action_scheduler->expects( $this->exactly( 4 ) )
			->method( 'schedule_immediate' )
			->withConsecutive(
				[ self::PROCESS_ITEM_HOOK, [ $batch_a ] ],
				[ self::CREATE_BATCH_HOOK, [ 21 ] ],
				[ self::PROCESS_ITEM_HOOK, [ $batch_b ] ],
				[ self::CREATE_BATCH_HOOK, [ 31 ] ]
			);

		do_action( self::CREATE_BATCH_HOOK, 1 );
		do_action( self::CREATE_BATCH_HOOK, 21 );
		do_action( self::CREATE_BATCH_HOOK, 31 );
	}

	public function test_process_items_syncs_the_products_ready_to_sync() {
		$ids      = [ 10, 20, 30 ];
		$products = [ $this->createMock( WC_Product::class ), $this->createMock( WC_Product::class ) ];

		$this->product_repository->method( 'find_sync_ready_products' )
			->with( [ 'include' => $ids ] )
			->willReturn( new FilteredProductList( $products, 3 ) );

		$this->product_syncer->expects( $this->once() )
			->method( 'update' )
			->with( $products );

		do_action( self::PROCESS_ITEM_HOOK, $ids );
	}

	public function test_process_items_skips_the_sync_when_no_product_is_ready() {
		$this->product_repository->method( 'find_sync_ready_products' )
			->willReturn( new FilteredProductList( [], 1 ) );

		$this->product_syncer->expects( $this->never() )->method( 'update' );

		do_action( self::PROCESS_ITEM_HOOK, [ 10 ] );
	}
}
