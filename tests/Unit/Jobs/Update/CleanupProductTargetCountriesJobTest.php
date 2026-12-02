<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs\Update;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchInvalidProductEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchProductResponse;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleProductService;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\NonRetryableJobException;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\Update\CleanupProductTargetCountriesJob;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\BatchProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductSyncer;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Class CleanupProductTargetCountriesJobTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs\Update
 */
class CleanupProductTargetCountriesJobTest extends UnitTest {

	/** @var MockObject|ActionSchedulerInterface $action_scheduler */
	protected $action_scheduler;

	/** @var MockObject|ProductSyncer $product_syncer */
	protected $product_syncer;

	/** @var MockObject|ProductRepository $product_repository */
	protected $product_repository;

	/** @var MockObject|BatchProductHelper $batch_product_helper */
	protected $batch_product_helper;

	/** @var CleanupProductTargetCountriesJob $job */
	protected $job;

	protected const PROCESS_ITEM_HOOK = 'gla/jobs/cleanup_product_target_countries/process_item';

	public function setUp(): void {
		parent::setUp();

		$this->action_scheduler     = $this->createMock( ActionSchedulerInterface::class );
		$this->product_syncer       = $this->createMock( ProductSyncer::class );
		$this->product_repository   = $this->createMock( ProductRepository::class );
		$this->batch_product_helper = $this->createMock( BatchProductHelper::class );

		$this->job = new CleanupProductTargetCountriesJob(
			$this->action_scheduler,
			$this->createMock( ActionSchedulerJobMonitor::class ),
			$this->product_syncer,
			$this->product_repository,
			$this->batch_product_helper,
			$this->createMock( MerchantCenterService::class ),
			$this->createMock( MerchantStatuses::class )
		);

		$this->job->init();
	}

	public function test_job_name() {
		$this->assertEquals( 'cleanup_product_target_countries', $this->job->get_name() );
	}

	public function test_process_items_deletes_stale_entries() {
		$entries = [ [ 'wc_product_id' => 7 ] ];

		$this->product_repository->method( 'find_by_ids' )->with( [ 7 ] )->willReturn( [] );
		$this->batch_product_helper->method( 'generate_stale_countries_delete_entries' )->willReturn( $entries );

		$this->product_syncer->expects( $this->once() )
			->method( 'delete_mapi_entries' )
			->with( $entries )
			->willReturn(
				new BatchProductResponse(
					[],
					[ new BatchInvalidProductEntry( 7, 'NO~gla_7', [ GoogleProductService::NOT_FOUND_ERROR_REASON => 'Not found' ] ) ]
				)
			);

		$this->action_scheduler->expects( $this->never() )->method( 'schedule_immediate' );

		do_action( self::PROCESS_ITEM_HOOK, [ 7 ] );
	}

	public function test_process_items_fails_without_rescheduling_on_non_retryable_error() {
		$this->product_syncer->method( 'delete_mapi_entries' )
			->willReturn(
				new BatchProductResponse(
					[],
					[ new BatchInvalidProductEntry( 7, 'NO~gla_7', [ 'invalid' => 'Bad request' ] ) ]
				)
			);

		$this->action_scheduler->expects( $this->never() )->method( 'schedule_immediate' );

		$this->expectException( NonRetryableJobException::class );

		do_action( self::PROCESS_ITEM_HOOK, [ 7 ] );
	}
}
