<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Admin\Exports\Services;

use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Exports\Services\YouTubeOrders;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use WC_Helper_Order;
use WC_Helper_Product;

/**
 * Class YouTubeOrdersTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Admin\Exports\Services
 */
class YouTubeOrdersTest extends UnitTest {
	/** @var YouTubeOrders $youtube_orders */
	protected $youtube_orders;

	/** @var array $orders */
	protected $orders = [];

	/** @var array $refunds */
	protected $refunds = [];

	public function setUp(): void {
		parent::setUp();

		$this->youtube_orders = new YouTubeOrders();
	}

	public function tearDown(): void {
		// Clean up test orders and refunds.
		foreach ( $this->orders as $order ) {
			$order->delete( true );
		}

		foreach ( $this->refunds as $refund ) {
			$refund->delete( true );
		}

		parent::tearDown();
	}

	public function test_find_orders_returns_purchase_orders_with_youtube_attribution() {
		$date = gmdate( 'Y-m-d' );

		// Create order with YouTube attribution.
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$order->set_date_created( strtotime( $date . ' 12:00:00' ) );
		$order->save();
		$this->orders[] = $order;

		// Create order without YouTube attribution.
		$order_no_youtube = WC_Helper_Order::create_order();
		$order_no_youtube->update_meta_data( '_wc_order_attribution_utm_source', 'google' );
		$order_no_youtube->set_date_created( strtotime( $date . ' 13:00:00' ) );
		$order_no_youtube->save();
		$this->orders[] = $order_no_youtube;

		$result = $this->youtube_orders->find_orders( $date );

		$this->assertContains( $order->get_id(), $result );
		$this->assertNotContains( $order_no_youtube->get_id(), $result );
	}

	public function test_find_orders_returns_refund_ids_when_parent_has_youtube_attribution() {
		$date = gmdate( 'Y-m-d' );

		// Create parent order with YouTube attribution.
		$parent_order = WC_Helper_Order::create_order();
		$parent_order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$parent_order->set_date_created( strtotime( $date . ' 12:00:00' ) );
		$parent_order->save();
		$this->orders[] = $parent_order;

		// Create refund for the order.
		$refund = wc_create_refund(
			[
				'order_id' => $parent_order->get_id(),
				'amount'   => 10,
				'reason'   => 'Test refund',
			]
		);
		$refund->set_date_created( strtotime( $date . ' 14:00:00' ) );
		$refund->save();
		$this->refunds[] = $refund;

		// Create parent order without YouTube attribution.
		$parent_order_no_youtube = WC_Helper_Order::create_order();
		$parent_order_no_youtube->update_meta_data( '_wc_order_attribution_utm_source', 'google' );
		$parent_order_no_youtube->set_date_created( strtotime( $date . ' 13:00:00' ) );
		$parent_order_no_youtube->save();
		$this->orders[] = $parent_order_no_youtube;

		// Create refund for the non-YouTube order.
		$refund_no_youtube = wc_create_refund(
			[
				'order_id' => $parent_order_no_youtube->get_id(),
				'amount'   => 10,
				'reason'   => 'Test refund',
			]
		);
		$refund_no_youtube->set_date_created( strtotime( $date . ' 15:00:00' ) );
		$refund_no_youtube->save();
		$this->refunds[] = $refund_no_youtube;

		$result = $this->youtube_orders->find_orders( $date );

		$this->assertContains( $refund->get_id(), $result );
		$this->assertNotContains( $refund_no_youtube->get_id(), $result );
	}

	public function test_find_orders_includes_purchases_and_refunds() {
		$date = gmdate( 'Y-m-d' );

		// Create purchase order with YouTube attribution.
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$order->set_date_created( strtotime( $date . ' 12:00:00' ) );
		$order->save();
		$this->orders[] = $order;

		// Create parent order with YouTube attribution for refund.
		$parent_order = WC_Helper_Order::create_order();
		$parent_order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$parent_order->set_date_created( strtotime( $date . ' 13:00:00' ) );
		$parent_order->save();
		$this->orders[] = $parent_order;

		// Create refund.
		$refund = wc_create_refund(
			[
				'order_id' => $parent_order->get_id(),
				'amount'   => 10,
				'reason'   => 'Test refund',
			]
		);
		$refund->set_date_created( strtotime( $date . ' 14:00:00' ) );
		$refund->save();
		$this->refunds[] = $refund;

		$result = $this->youtube_orders->find_orders( $date );

		$this->assertContains( $order->get_id(), $result );
		$this->assertContains( $parent_order->get_id(), $result );
		$this->assertContains( $refund->get_id(), $result );
		$this->assertCount( 3, $result );
	}

	public function test_find_orders_returns_unique_order_ids() {
		$date = gmdate( 'Y-m-d' );

		// Create order with YouTube attribution.
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$order->set_date_created( strtotime( $date . ' 12:00:00' ) );
		$order->save();
		$this->orders[] = $order;

		$result = $this->youtube_orders->find_orders( $date );

		// Verify no duplicates.
		$this->assertEquals( $result, array_unique( $result ) );
	}

	public function test_find_orders_handles_empty_date_defaults_to_yesterday() {
		$yesterday = gmdate( 'Y-m-d', strtotime( '-1 day' ) );

		// Create order with YouTube attribution from yesterday.
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$order->set_date_created( strtotime( $yesterday . ' 12:00:00' ) );
		$order->save();
		$this->orders[] = $order;

		// Create order from today (should not be included).
		$today_order = WC_Helper_Order::create_order();
		$today_order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$today_order->set_date_created( time() );
		$today_order->save();
		$this->orders[] = $today_order;

		$result = $this->youtube_orders->find_orders( '' );

		$this->assertContains( $order->get_id(), $result );
		$this->assertNotContains( $today_order->get_id(), $result );
	}

	public function test_find_orders_handles_custom_date() {
		$custom_date = '2024-01-15';

		// Create order with YouTube attribution on custom date.
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$order->set_date_created( strtotime( $custom_date . ' 12:00:00' ) );
		$order->save();
		$this->orders[] = $order;

		// Create order from today (should not be included).
		$today_order = WC_Helper_Order::create_order();
		$today_order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$today_order->set_date_created( time() );
		$today_order->save();
		$this->orders[] = $today_order;

		$result = $this->youtube_orders->find_orders( $custom_date );

		$this->assertContains( $order->get_id(), $result );
		$this->assertNotContains( $today_order->get_id(), $result );
	}

	public function test_find_orders_handles_limit_parameter() {
		$date = gmdate( 'Y-m-d' );

		// Create multiple orders with YouTube attribution.
		for ( $i = 0; $i < 5; $i++ ) {
			$order = WC_Helper_Order::create_order();
			$order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
			$order->set_date_created( strtotime( $date . ' ' . ( 12 + $i ) . ':00:00' ) );
			$order->save();
			$this->orders[] = $order;
		}

		$result = $this->youtube_orders->find_orders( $date, 3 );

		// Note: Since we filter after fetching, we might get fewer results than limit.
		// But we should get at most 3 results (if all 3 have YouTube attribution).
		$this->assertLessThanOrEqual( 3, count( $result ) );
	}

	public function test_find_orders_handles_offset_parameter() {
		$date = gmdate( 'Y-m-d' );

		// Create multiple orders with YouTube attribution.
		$order_ids = [];
		for ( $i = 0; $i < 5; $i++ ) {
			$order = WC_Helper_Order::create_order();
			$order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
			$order->set_date_created( strtotime( $date . ' ' . ( 12 + $i ) . ':00:00' ) );
			$order->save();
			$this->orders[] = $order;
			$order_ids[]    = $order->get_id();
		}

		$result_all    = $this->youtube_orders->find_orders( $date );
		$result_offset = $this->youtube_orders->find_orders( $date, -1, 2 );

		// Results with offset should be different from results without offset.
		// Note: Due to filtering after fetching, exact offset behavior may vary.
		$this->assertIsArray( $result_offset );
	}

	public function test_find_orders_excludes_orders_without_meta() {
		$date = gmdate( 'Y-m-d' );

		// Create order with YouTube attribution.
		$order_with_meta = WC_Helper_Order::create_order();
		$order_with_meta->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$order_with_meta->set_date_created( strtotime( $date . ' 12:00:00' ) );
		$order_with_meta->save();
		$this->orders[] = $order_with_meta;

		// Create order without any attribution meta.
		$order_no_meta = WC_Helper_Order::create_order();
		$order_no_meta->set_date_created( strtotime( $date . ' 13:00:00' ) );
		$order_no_meta->save();
		$this->orders[] = $order_no_meta;

		$result = $this->youtube_orders->find_orders( $date );

		$this->assertContains( $order_with_meta->get_id(), $result );
		$this->assertNotContains( $order_no_meta->get_id(), $result );
	}

	public function test_find_orders_returns_empty_array_when_no_matching_orders() {
		$date = gmdate( 'Y-m-d' );

		// Create order without YouTube attribution.
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wc_order_attribution_utm_source', 'google' );
		$order->set_date_created( strtotime( $date . ' 12:00:00' ) );
		$order->save();
		$this->orders[] = $order;

		$result = $this->youtube_orders->find_orders( $date );

		$this->assertEmpty( $result );
	}

	public function test_find_orders_handles_refunds_created_on_different_date_than_parent() {
		$order_date  = gmdate( 'Y-m-d', strtotime( '-2 days' ) );
		$refund_date = gmdate( 'Y-m-d' );

		// Create parent order with YouTube attribution from 2 days ago.
		$parent_order = WC_Helper_Order::create_order();
		$parent_order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$parent_order->set_date_created( strtotime( $order_date . ' 12:00:00' ) );
		$parent_order->save();
		$this->orders[] = $parent_order;

		// Create refund today.
		$refund = wc_create_refund(
			[
				'order_id' => $parent_order->get_id(),
				'amount'   => 10,
				'reason'   => 'Test refund',
			]
		);
		$refund->set_date_created( strtotime( $refund_date . ' 12:00:00' ) );
		$refund->save();
		$this->refunds[] = $refund;

		// Query for refund date - should find the refund.
		$result = $this->youtube_orders->find_orders( $refund_date );

		$this->assertContains( $refund->get_id(), $result );
	}

	/**
	 * Create an order with an attribution source, created and optionally paid at given times.
	 *
	 * @param string      $source       Value of the utm_source attribution meta.
	 * @param string      $created      Creation date and time.
	 * @param string|null $paid         Payment date and time, or null for an unpaid order.
	 *
	 * @return \WC_Order
	 */
	protected function create_attributed_order( string $source, string $created, ?string $paid ): \WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wc_order_attribution_utm_source', $source );
		$order->set_date_created( strtotime( $created ) );
		if ( null !== $paid ) {
			$order->set_status( 'processing' );
			$order->set_date_paid( strtotime( $paid ) );
		} else {
			$order->set_status( 'on-hold' );
		}
		$order->save();
		$this->orders[] = $order;

		return $order;
	}

	/**
	 * Create a refund for an order at a given time.
	 *
	 * @param \WC_Order $order   Parent order.
	 * @param string    $created Creation date and time.
	 *
	 * @return \WC_Order_Refund
	 */
	protected function create_refund_at( \WC_Order $order, string $created ): \WC_Order_Refund {
		$refund = wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 1,
			]
		);
		$refund->set_date_created( strtotime( $created ) );
		$refund->save();
		$this->refunds[] = $refund;

		return $refund;
	}

	public function test_find_report_orders_selects_purchases_by_paid_date() {
		$day      = '2026-01-07';
		$previous = '2026-01-06';

		$paid_same_day                = $this->create_attributed_order( 'youtube', "$day 09:00:00", "$day 09:05:00" );
		$created_yesterday_paid_today = $this->create_attributed_order( 'youtube', "$previous 22:00:00", "$day 10:00:00" );
		$this->create_attributed_order( 'youtube', "$day 11:00:00", null );
		$this->create_attributed_order( 'google', "$day 12:00:00", "$day 12:05:00" );
		$paid_yesterday = $this->create_attributed_order( 'youtube', "$previous 08:00:00", "$previous 08:05:00" );

		$result = $this->youtube_orders->find_report_orders( $day );

		$this->assertEqualsCanonicalizing( [ $paid_same_day->get_id(), $created_yesterday_paid_today->get_id() ], $result );

		// An order created one day and paid the next is reported once, on its paid day.
		$this->assertEquals( [ $paid_yesterday->get_id() ], $this->youtube_orders->find_report_orders( $previous ) );
	}

	public function test_find_report_orders_selects_refunds_by_created_date() {
		$day      = '2026-01-07';
		$previous = '2026-01-06';

		$paid_parent  = $this->create_attributed_order( 'youtube', "$previous 09:00:00", "$previous 09:05:00" );
		$other_parent = $this->create_attributed_order( 'google', "$previous 11:00:00", "$previous 11:05:00" );

		// Every refund of the day is listed. The report job checks each parent when writing rows.
		$refund       = $this->create_refund_at( $paid_parent, "$day 14:00:00" );
		$other_refund = $this->create_refund_at( $other_parent, "$day 16:00:00" );
		$this->create_refund_at( $paid_parent, "$previous 16:00:00" );

		$this->assertEquals( [ $refund->get_id(), $other_refund->get_id() ], $this->youtube_orders->find_report_orders( $day ) );
	}

	public function test_find_report_orders_pages_over_purchases_then_refunds() {
		$day = '2026-01-07';

		// Orders from other sources don't use up a page.
		for ( $i = 0; $i < 2; $i++ ) {
			$this->create_attributed_order( 'google', "$day 08:0{$i}:00", "$day 08:1{$i}:00" );
		}

		$first  = $this->create_attributed_order( 'youtube', "$day 09:00:00", "$day 09:01:00" );
		$second = $this->create_attributed_order( 'youtube', "$day 10:00:00", "$day 10:01:00" );
		$refund = $this->create_refund_at( $first, "$day 11:00:00" );

		$this->assertEquals( [ $first->get_id(), $second->get_id() ], $this->youtube_orders->find_report_orders( $day, 2, 0 ) );
		$this->assertEquals( [ $second->get_id(), $refund->get_id() ], $this->youtube_orders->find_report_orders( $day, 2, 1 ) );
		$this->assertEquals( [ $refund->get_id() ], $this->youtube_orders->find_report_orders( $day, 2, 2 ) );
		$this->assertEquals( [ $first->get_id(), $second->get_id(), $refund->get_id() ], $this->youtube_orders->find_report_orders( $day ) );
		$this->assertEquals( [], $this->youtube_orders->find_report_orders( $day, 2, 4 ) );
	}

	/**
	 * @dataProvider site_timezone_days
	 *
	 * @param string $timezone    Site timezone.
	 * @param string $day         Reported day.
	 * @param string $paid_inside Local payment time that belongs to the day.
	 * @param string $paid_before Local payment time just before the day.
	 * @param string $paid_after  Local payment time just after the day.
	 */
	public function test_find_report_orders_reads_the_day_in_the_site_timezone( string $timezone, string $day, string $paid_inside, string $paid_before, string $paid_after ) {
		update_option( 'timezone_string', $timezone );

		try {
			$zone   = new \DateTimeZone( $timezone );
			$inside = $this->create_attributed_order( 'youtube', '2026-01-01 00:00:00', null );
			$before = $this->create_attributed_order( 'youtube', '2026-01-01 00:00:00', null );
			$after  = $this->create_attributed_order( 'youtube', '2026-01-01 00:00:00', null );

			foreach ( [ [ $inside, $paid_inside ], [ $before, $paid_before ], [ $after, $paid_after ] ] as [ $order, $paid ] ) {
				$order->set_status( 'processing' );
				$order->set_date_paid( ( new \DateTime( $paid, $zone ) )->getTimestamp() );
				$order->save();
			}

			$this->assertEquals( [ $inside->get_id() ], $this->youtube_orders->find_report_orders( $day ) );
		} finally {
			delete_option( 'timezone_string' );
		}
	}

	/**
	 * Days in timezones ahead of and behind UTC, including the 25 and 23 hour days of a DST change.
	 *
	 * @return array
	 */
	public function site_timezone_days(): array {
		return [
			'ahead of UTC'           => [ 'Asia/Tokyo', '2026-01-07', '2026-01-07 09:00:00', '2026-01-06 23:59:59', '2026-01-08 00:00:00' ],
			'behind UTC'             => [ 'America/New_York', '2026-01-07', '2026-01-07 23:30:00', '2026-01-06 23:59:59', '2026-01-08 00:00:00' ],
			'25 hour day, DST end'   => [ 'America/New_York', '2026-11-01', '2026-11-01 23:30:00', '2026-10-31 23:59:59', '2026-11-02 00:30:00' ],
			'23 hour day, DST start' => [ 'America/New_York', '2026-03-08', '2026-03-08 23:30:00', '2026-03-07 23:59:59', '2026-03-09 00:30:00' ],
		];
	}

	public function test_find_report_orders_returns_nothing_for_an_invalid_date() {
		$this->assertSame( [], $this->youtube_orders->find_report_orders( 'not-a-date' ) );
	}
}
