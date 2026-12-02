<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchInvalidProductEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchProductEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchProductResponse;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleProductService;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\DeleteProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\NonRetryableJobException;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductSyncer;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductSyncerException;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Class DeleteProductsTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs
 */
class DeleteProductsTest extends UnitTest {

	/** @var MockObject|ActionSchedulerInterface $action_scheduler */
	protected $action_scheduler;

	/** @var MockObject|ActionSchedulerJobMonitor $monitor */
	protected $monitor;

	/** @var MockObject|ProductSyncer $product_syncer */
	protected $product_syncer;

	/** @var DeleteProducts $job */
	protected $job;

	protected const PROCESS_ITEM_HOOK = 'gla/jobs/delete_products/process_item';
	protected const ID_MAP            = [ 'no~NO~gla_7' => 7 ];

	public function setUp(): void {
		parent::setUp();

		$this->action_scheduler = $this->createMock( ActionSchedulerInterface::class );
		$this->monitor          = $this->createMock( ActionSchedulerJobMonitor::class );
		$this->product_syncer   = $this->createMock( ProductSyncer::class );

		$this->job = new DeleteProducts(
			$this->action_scheduler,
			$this->monitor,
			$this->product_syncer,
			$this->createMock( ProductRepository::class ),
			$this->createMock( MerchantCenterService::class )
		);

		$this->job->init();
	}

	public function test_process_items_completes_when_all_products_are_deleted() {
		$this->product_syncer->expects( $this->once() )
			->method( 'delete_by_id_map' )
			->with( self::ID_MAP )
			->willReturn( new BatchProductResponse( [ new BatchProductEntry( 7, null ) ], [] ) );

		$this->action_scheduler->expects( $this->never() )->method( 'schedule_immediate' );

		do_action( self::PROCESS_ITEM_HOOK, self::ID_MAP );
	}

	public function test_process_items_completes_when_failures_are_not_found_or_retried() {
		$this->product_syncer->method( 'delete_by_id_map' )
			->willReturn(
				new BatchProductResponse(
					[],
					[
						new BatchInvalidProductEntry( 7, 'no~NO~gla_7', [ GoogleProductService::NOT_FOUND_ERROR_REASON => 'Not found' ] ),
						new BatchInvalidProductEntry( 8, 'no~NO~gla_8', [ GoogleProductService::INTERNAL_ERROR_REASON => 'Service unavailable' ] ),
					]
				)
			);

		$this->action_scheduler->expects( $this->never() )->method( 'schedule_immediate' );

		do_action( self::PROCESS_ITEM_HOOK, self::ID_MAP );
	}

	public function test_process_items_fails_without_rescheduling_on_non_retryable_error() {
		$this->product_syncer->method( 'delete_by_id_map' )
			->willReturn(
				new BatchProductResponse(
					[],
					[ new BatchInvalidProductEntry( 7, 'no~NO~gla_7', [ 'invalid' => 'The item does not belong to the given data source.' ] ) ]
				)
			);

		$this->action_scheduler->expects( $this->never() )->method( 'schedule_immediate' );
		$this->monitor->expects( $this->once() )
			->method( 'detach_timeout_monitor' )
			->with( self::PROCESS_ITEM_HOOK, [ self::ID_MAP ] );

		$this->expectException( NonRetryableJobException::class );
		$this->expectExceptionMessage( 'WooCommerce product 7 (Google ID "no~NO~gla_7"): The item does not belong to the given data source.' );

		do_action( self::PROCESS_ITEM_HOOK, self::ID_MAP );
	}

	public function test_process_items_reschedules_on_other_exceptions() {
		$this->product_syncer->method( 'delete_by_id_map' )
			->willThrowException( new ProductSyncerException( 'Error deleting Google products: timeout' ) );

		$this->action_scheduler->expects( $this->once() )
			->method( 'schedule_immediate' )
			->with( self::PROCESS_ITEM_HOOK, [ self::ID_MAP ] );

		$this->expectException( ProductSyncerException::class );

		do_action( self::PROCESS_ITEM_HOOK, self::ID_MAP );
	}
}
