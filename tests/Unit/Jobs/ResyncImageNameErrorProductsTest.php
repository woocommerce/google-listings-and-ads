<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ResyncImageNameErrorProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\BatchProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductSyncer;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Product;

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

	public function test_job_name_does_not_count_as_a_product_sync_in_progress() {
		$this->assertSame( self::JOB_NAME, $this->job->get_name() );
		$this->assertStringNotContainsString( 'update_products', $this->job->get_name() );
	}

	public function test_schedule_starts_at_the_first_batch() {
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

	public function test_process_items_syncs_products_but_not_variable_parents() {
		$simple    = WC_Helper_Product::create_simple_product();
		$variable  = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );
		$ids       = [ $simple->get_id(), $variable->get_id(), $variation->get_id() ];

		$this->product_repository->method( 'find_by_ids' )
			->with( $ids )
			->willReturn( [ $simple, $variable, $variation ] );

		$this->product_syncer->expects( $this->once() )
			->method( 'update' )
			->with( [ $simple, $variation ] );

		do_action( self::PROCESS_ITEM_HOOK, $ids );
	}

	public function test_process_items_skips_the_sync_when_only_variable_parents_are_left() {
		$variable = WC_Helper_Product::create_variation_product();

		$this->product_repository->method( 'find_by_ids' )->willReturn( [ $variable ] );

		$this->product_syncer->expects( $this->never() )->method( 'update' );

		do_action( self::PROCESS_ITEM_HOOK, [ $variable->get_id() ] );
	}
}
