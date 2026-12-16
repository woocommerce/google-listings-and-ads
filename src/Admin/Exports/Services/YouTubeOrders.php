<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Admin\Exports\Services;

use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\Utilities\OrderUtil;
use DateTime;
use Exception;
use WC_Order_Refund;

defined( 'ABSPATH' ) || exit;

/**
 * Class YouTubeOrders
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Admin\Exports\Contracts
 */
class YouTubeOrders implements Service {
	/**
	 * Return an array of WooCommerce order IDs for the Merchant Conversions Report CSV.
	 *
	 * Selects orders by creation date, whatever their status, so the result includes unpaid orders.
	 * The report uses find_report_orders(), which only selects paid orders.
	 *
	 * @see YouTubeOrders::find_report_orders()
	 *
	 * @param string  $date
	 * @param integer $limit
	 * @param integer $offset
	 * @return array
	 */
	public function find_orders( string $date = '', int $limit = -1, int $offset = 0 ): array {
		// Use yesterdays date if no date passed.
		$date = empty( $date ) ? gmdate( 'Y-m-d', strtotime( '-1 day' ) ) : $date;

		$query = [
			'date_created' => $date,
			'limit'        => $limit,
			'offset'       => $offset,
			'return'       => 'ids',
			'type'         => [ 'shop_order', 'shop_order_refund' ],
		];

		// Get all orders and refunds for the specific day.
		$order_ids      = wc_get_orders( $query );
		$youtube_orders = [];

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );

			if ( ! $order ) {
				continue;
			}

			$source = $order->get_meta( '_wc_order_attribution_utm_source' );

			// Check refund parent orders for youtube attribution meta.
			if ( $order instanceof WC_Order_Refund ) {
				$parent = wc_get_order( $order->get_parent_id() );
				$source = $parent->get_meta( '_wc_order_attribution_utm_source' );
			}

			if ( 'youtube' === $source ) {
				$youtube_orders[] = $order_id;
			}
		}

		return $youtube_orders;
	}

	/**
	 * Return the WooCommerce order and refund IDs to consider for the Merchant Conversions Report of a day.
	 *
	 * Purchases are the YouTube-attributed orders paid on that day, so an order is reported once,
	 * on the day its payment is recorded, and an order that is never paid is never reported.
	 * Refunds are all those created on that day. Purchases come first, then refunds, and
	 * $limit / $offset page over that combined list in the database.
	 *
	 * The list can include IDs that must not be reported, so code that writes the report checks
	 * each one again. The database can match the attribution source ignoring case and trailing
	 * spaces, and a refund doesn't store the attribution of its parent order, which also has to
	 * have been paid. Those checks aren't made here, so a page is never emptied by them and a
	 * batched job never ends before its later pages.
	 *
	 * @since 3.13.0
	 *
	 * @param string  $date   Date formatted YYYY-MM-DD, read as a day in the site's timezone. Defaults to yesterday.
	 * @param integer $limit  Maximum number of IDs to return, -1 for all.
	 * @param integer $offset Number of IDs to skip.
	 *
	 * @return int[]
	 */
	public function find_report_orders( string $date = '', int $limit = -1, int $offset = 0 ): array {
		// Use yesterdays date if no date passed.
		$date   = empty( $date ) ? gmdate( 'Y-m-d', strtotime( '-1 day' ) ) : $date;
		$range  = $this->get_day_range( $date );
		$offset = max( 0, $offset );

		if ( null === $range ) {
			return [];
		}

		$purchase_query = [
			'type'      => 'shop_order',
			'date_paid' => $range,
			'return'    => 'ids',
			'orderby'   => 'ID',
			'order'     => 'ASC',
		];

		// Filter on the attribution source in the query, so pages aren't filled with other orders.
		// The posts order store doesn't accept meta_query and passes meta_key/meta_value to WP_Query.
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$purchase_query['meta_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				[
					'key'   => '_wc_order_attribution_utm_source',
					'value' => 'youtube',
				],
			];
		} else {
			$purchase_query['meta_key']   = '_wc_order_attribution_utm_source'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$purchase_query['meta_value'] = 'youtube'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}

		$refund_query = [
			'type'         => 'shop_order_refund',
			'date_created' => $range,
			'return'       => 'ids',
			'orderby'      => 'ID',
			'order'        => 'ASC',
		];

		// A negative limit returns every row, and the query ignores the offset in that case.
		if ( $limit < 0 ) {
			$order_ids = array_merge(
				$this->query_order_ids( $purchase_query, -1, 0 ),
				$this->query_order_ids( $refund_query, -1, 0 )
			);

			return array_slice( $order_ids, $offset );
		}

		$purchase_page = $this->query_order_ids( $purchase_query, $limit, $offset );

		// The page is full of purchases, so refunds aren't reached yet.
		if ( count( $purchase_page ) >= $limit ) {
			return $purchase_page;
		}

		// A page that isn't full ends the purchases. An empty one doesn't say how many there were.
		$purchases_total = empty( $purchase_page )
			? $this->count_purchases( $purchase_query )
			: $offset + count( $purchase_page );

		$refund_page = $this->query_order_ids(
			$refund_query,
			$limit - count( $purchase_page ),
			max( 0, $offset - $purchases_total )
		);

		return array_merge( $purchase_page, $refund_page );
	}

	/**
	 * Run an order query for one page of IDs.
	 *
	 * @param array $query  Query arguments for wc_get_orders(), without paging.
	 * @param int   $limit  Maximum number of IDs to return, -1 for all.
	 * @param int   $offset Number of IDs to skip, ignored when $limit is -1.
	 *
	 * @return int[]
	 */
	protected function query_order_ids( array $query, int $limit, int $offset ): array {
		$query['limit'] = $limit;

		if ( $limit >= 0 ) {
			$query['offset'] = $offset;
		}

		return array_map( 'intval', wc_get_orders( $query ) );
	}

	/**
	 * Count the purchases a purchase query matches, ignoring its paging.
	 *
	 * @param array $purchase_query Query arguments for wc_get_orders().
	 *
	 * @return int
	 */
	protected function count_purchases( array $purchase_query ): int {
		$result = wc_get_orders(
			array_merge(
				$purchase_query,
				[
					'limit'    => 1,
					'offset'   => 0,
					'paginate' => true,
				]
			)
		);

		return (int) $result->total;
	}

	/**
	 * Get the range of timestamps that covers a day in the site's timezone.
	 *
	 * Built here rather than passing the date to the order query, so both order stores and all
	 * supported WooCommerce versions match the same day, including the 23 and 25 hour days
	 * around a daylight saving change.
	 *
	 * @param string $date Date formatted YYYY-MM-DD.
	 *
	 * @return string|null Range "start...end" with both ends inclusive, or null for an invalid date.
	 */
	protected function get_day_range( string $date ): ?string {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return null;
		}

		try {
			$start = new DateTime( $date . ' 00:00:00', wp_timezone() );
		} catch ( Exception $e ) {
			return null;
		}

		// The next local midnight, not start + 24 hours, so a day across a DST change is matched in full.
		$end = clone $start;
		$end->modify( 'tomorrow' );

		return $start->getTimestamp() . '...' . ( $end->getTimestamp() - 1 );
	}
}
