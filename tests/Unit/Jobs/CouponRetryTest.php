<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Coupon\CouponHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Coupon\CouponSyncer;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\InvalidCouponEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\DeleteCoupon;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateCoupon;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use WC_Coupon;

class CouponRetryTest extends UnitTest {
	public function test_retry_only_the_failed_coupon_once() {
		$scheduler = $this->createMock( ActionSchedulerInterface::class );
		$helper    = $this->createMock( CouponHelper::class );
		$syncer    = $this->createMock( CouponSyncer::class );
		$wc        = $this->createMock( WC::class );
		$job       = new UpdateCoupon( $scheduler, $this->createMock( ActionSchedulerJobMonitor::class ), $helper, $syncer, $wc );

		$wc->method( 'maybe_get_coupon' )->willReturn( new WC_Coupon() );
		$helper->method( 'is_sync_ready' )->willReturn( true );
		$syncer->method( 'update' )->willReturnCallback(
			static function () {
				do_action( 'woocommerce_gla_retry_update_coupons', [ 42 => 'NL' ] );
			}
		);
		$retry = [
			42,
			'gla_retry' => true,
		];
		$scheduler->expects( $this->once() )->method( 'schedule_single' )
			->with( $this->greaterThan( time() ), $job->get_process_item_hook(), [ $retry ] )->willReturn( 1 );
		$job->process_items( [ 42, 43 ] );
		$job->process_items( $retry );
	}

	public function test_retry_does_not_remove_a_restored_coupon() {
		$wc     = $this->createMock( WC::class );
		$helper = $this->createMock( CouponHelper::class );
		$syncer = $this->createMock( CouponSyncer::class );
		$wc->method( 'maybe_get_coupon' )->willReturn( new WC_Coupon() );
		$helper->method( 'is_sync_ready' )->willReturn( true );
		$syncer->expects( $this->never() )->method( 'delete' );
		$job = new DeleteCoupon(
			$this->createMock( ActionSchedulerInterface::class ),
			$this->createMock( ActionSchedulerJobMonitor::class ),
			$helper,
			$syncer,
			$wc
		);
		$job->process_items(
			[
				42,
				[ 'promotionId' => 'expired' ],
				[ 'NL' => 'id1' ],
				'gla_retry' => true,
			]
		);
	}

	public function test_retry_delete_only_for_internal_errors() {
		$scheduler = $this->createMock( ActionSchedulerInterface::class );
		$syncer    = $this->createMock( CouponSyncer::class );
		$job       = new DeleteCoupon(
			$scheduler,
			$this->createMock( ActionSchedulerJobMonitor::class ),
			$this->createMock( CouponHelper::class ),
			$syncer,
			$this->createMock( WC::class )
		);
		$syncer->method( 'delete' )->willReturnCallback(
			static function () {
				do_action( 'woocommerce_gla_retry_delete_coupons', [ 42 => 'id2' ] );
				do_action(
					'woocommerce_gla_deleted_promotions',
					[],
					[
						new InvalidCouponEntry( 42, [ 500 => 'Error' ], 'NL', 'id1' ),
						new InvalidCouponEntry( 42, [ 500 => 'Error' ], 'DE', 'id2' ),
						new InvalidCouponEntry( 42, [ 400 => 'Invalid' ], 'US', 'id3' ),
					]
				);
			}
		);
		$promotion = [ 'promotionId' => 'expired' ];
		$retry     = [
			42,
			$promotion,
			[
				'NL' => 'id1',
				'DE' => 'id2',
			],
			'gla_retry' => true,
		];
		$scheduler->expects( $this->once() )->method( 'schedule_single' )
			->with( $this->greaterThan( time() ), $job->get_process_item_hook(), [ $retry ] )->willReturn( 1 );
		$job->process_items(
			[
				42,
				$promotion,
				[
					'NL' => 'id1',
					'DE' => 'id2',
					'US' => 'id3',
				],
			]
		);
		$job->process_items( $retry );
	}
}
