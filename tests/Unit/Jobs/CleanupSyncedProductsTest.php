<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionScheduler;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\CleanupSyncedProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\BatchProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductSyncer;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\ProductTrait;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Class CleanupSyncedProductsTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs
 */
class CleanupSyncedProductsTest extends UnitTest {

	use ProductTrait;

	/** @var MockObject|ActionScheduler $action_scheduler */
	protected $action_scheduler;

	/** @var MockObject|ActionSchedulerJobMonitor $monitor */
	protected $monitor;

	/** @var MockObject|ProductSyncer $product_syncer */
	protected $product_syncer;

	/** @var MockObject|ProductRepository $product_repository */
	protected $product_repository;

	/** @var MockObject|BatchProductHelper $batch_product_helper */
	protected $batch_product_helper;

	/** @var MockObject|MerchantCenterService $merchant_center */
	protected $merchant_center;

	/** @var CleanupSyncedProducts $job */
	protected $job;

	/**
	 * @var MerchantStatuses|MockObject
	 */
	protected $merchant_statuses;

	protected const JOB_NAME          = 'cleanup_synced_products';
	protected const CREATE_BATCH_HOOK = 'gla/jobs/' . self::JOB_NAME . '/create_batch';
	protected const PROCESS_ITEM_HOOK = 'gla/jobs/' . self::JOB_NAME . '/process_item';
	protected const BATCH_SIZE        = 100;

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->action_scheduler     = $this->createMock( ActionScheduler::class );
		$this->monitor              = $this->createMock( ActionSchedulerJobMonitor::class );
		$this->product_syncer       = $this->createMock( ProductSyncer::class );
		$this->product_repository   = $this->createMock( ProductRepository::class );
		$this->batch_product_helper = $this->createMock( BatchProductHelper::class );
		$this->merchant_center      = $this->createMock( MerchantCenterService::class );
		$this->merchant_statuses    = $this->createMock( MerchantStatuses::class );
		$this->job                  = new CleanupSyncedProducts(
			$this->action_scheduler,
			$this->monitor,
			$this->product_syncer,
			$this->product_repository,
			$this->batch_product_helper,
			$this->merchant_center,
			$this->merchant_statuses
		);

		$this->job->init();
	}

	public function test_job_name() {
		$this->assertEquals( self::JOB_NAME, $this->job->get_name() );
	}

	public function test_schedule_one_batch() {
		$ids = [ 1, 2 ];

		$this->product_repository->expects( $this->once() )
			->method( 'find_synced_product_ids_after_id' )
			->willReturn( $ids );

		$this->action_scheduler->expects( $this->exactly( 3 ) )
			->method( 'schedule_immediate' )
			->withConsecutive(
				[ self::CREATE_BATCH_HOOK, [ 0 ] ],
				[ self::PROCESS_ITEM_HOOK, [ $ids ] ]
			);

		$this->job->schedule();

		// Trigger first batch
		do_action( self::CREATE_BATCH_HOOK, 0 );
	}

	public function test_schedule_multiple_batches() {
		$ids = range( 1, self::BATCH_SIZE * 5 );

		$first_batch  = array_slice( $ids, 0, self::BATCH_SIZE );
		$second_batch = array_slice( $ids, self::BATCH_SIZE, self::BATCH_SIZE );

		$this->product_repository->expects( $this->exactly( 2 ) )
			->method( 'find_synced_product_ids_after_id' )
			->will(
				$this->onConsecutiveCalls(
					$first_batch,
					$second_batch
				)
			);

		$this->action_scheduler->expects( $this->exactly( 5 ) )
			->method( 'schedule_immediate' )
			->withConsecutive(
				[ self::CREATE_BATCH_HOOK, [ 0 ] ],
				[ self::PROCESS_ITEM_HOOK, [ $first_batch ] ],
				[ self::CREATE_BATCH_HOOK, [ max( $first_batch ) ] ],
				[ self::PROCESS_ITEM_HOOK, [ $second_batch ] ],
				[ self::CREATE_BATCH_HOOK, [ max( $second_batch ) ] ]
			);

		$this->job->schedule();

		// Trigger first two batches
		do_action( self::CREATE_BATCH_HOOK, 0 );
		do_action( self::CREATE_BATCH_HOOK, max( $first_batch ) );
	}

	public function test_process_items() {
		$ids = [ 1, 2 ];

		$this->batch_product_helper->expects( $this->once() )
			->method( 'mark_batch_as_unsynced' )
			->with( $ids );

		do_action( self::PROCESS_ITEM_HOOK, $ids );
	}

	public function test_process_items_with_merchant_center_connected() {
		$ids = [ 1, 2 ];

		$this->merchant_center->expects( $this->once() )
			->method( 'is_connected' )
			->willReturn( true );

		$this->batch_product_helper->expects( $this->never() )
			->method( 'mark_batch_as_unsynced' );

		do_action( self::PROCESS_ITEM_HOOK, $ids );

		$this->assertEquals( 1, did_action( 'woocommerce_gla_debug_message' ) );
	}

	public function test_merchant_center_connected() {
		$this->merchant_center->expects( $this->once() )
			->method( 'is_connected' )
			->willReturn( true );

		$this->action_scheduler->expects( $this->never() )
			->method( 'schedule_immediate' );

		$this->job->schedule();
	}
}
