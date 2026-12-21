<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\Ads;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsReport;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\CampaignStatus;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\BaseReportsController;
use Automattic\WooCommerce\GoogleListingsAndAds\API\TransportMethods;
use DateTime;
use Exception;
use WP_Error;
use WP_REST_Request as Request;

defined( 'ABSPATH' ) || exit;

/**
 * Class ReportsController
 *
 * ContainerAware used for:
 * - AdsReport
 * - WP (in parent class)
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\Ads
 */
class ReportsController extends BaseReportsController {

	/**
	 * Maximum span, in days, allowed for a per-product report segmented by day.
	 *
	 * A product×day report's row volume scales with catalog size × this span, so an
	 * unbounded range is expensive to fetch and produces sparse, truncated data once the
	 * per_page row cap is applied. Requests beyond this are rejected. Tune as needed.
	 *
	 * 366 rather than 365 so a full year that includes a leap day is still accepted.
	 */
	protected const MAX_PRODUCT_DAY_INTERVAL_DAYS = 366;

	/**
	 * Maximum span, in days, allowed for a programs report segmented by day.
	 *
	 * The chart query returns one row per day for the whole date range, and the Google Ads
	 * client holds every row of a response in memory, so a range of several years exhausts
	 * PHP memory. Requests beyond this are rejected.
	 *
	 * 366 rather than 365 so a full year that includes a leap day is still accepted.
	 *
	 * @since 3.14.0
	 */
	protected const MAX_PROGRAM_DAY_INTERVAL_DAYS = 366;

	/**
	 * Most chart rows a report filtered by product or campaign IDs may need: the number of
	 * products or campaigns times the number of intervals (days, weeks...) in the date range.
	 *
	 * AdsReport fetches these rows in batches to bound memory use, so this limit keeps the
	 * number of Google Ads API calls, and the time the request takes, reasonable.
	 *
	 * @since 3.14.0
	 */
	protected const MAX_INTERVAL_ROWS = 10000;

	/**
	 * ID the Programs report page sends for free listings. It is not an Ads campaign.
	 *
	 * @since 3.14.0
	 */
	protected const FREE_LISTINGS_PROGRAM_ID = '0';

	/**
	 * Register rest routes with WordPress.
	 */
	public function register_routes(): void {
		$this->register_route(
			'ads/reports/programs',
			[
				[
					'methods'             => TransportMethods::READABLE,
					'callback'            => $this->get_programs_report_callback(),
					'permission_callback' => $this->get_permission_callback(),
					'args'                => $this->get_collection_params(),
				],
				'schema' => $this->get_api_response_schema_callback(),
			]
		);

		$this->register_route(
			'ads/reports/products',
			[
				[
					'methods'             => TransportMethods::READABLE,
					'callback'            => $this->get_products_report_callback(),
					'permission_callback' => $this->get_permission_callback(),
					'args'                => $this->get_collection_params(),
				],
				'schema' => $this->get_api_response_schema_callback(),
			]
		);
	}

	/**
	 * Get the callback function for the programs report request.
	 *
	 * @return callable
	 */
	protected function get_programs_report_callback(): callable {
		return function ( Request $request ) {
			try {
				$args  = $this->prepare_query_arguments( $request );
				$error = $this->validate_program_day_interval_range( $args ) ?? $this->validate_interval_rows( $args, 'campaigns' );
				if ( null !== $error ) {
					return $error;
				}

				/** @var AdsReport $ads */
				$ads  = $this->container->get( AdsReport::class );
				$data = $ads->get_report_data( 'campaigns', $args );
				return $this->prepare_item_for_response( $data, $request );
			} catch ( Exception $e ) {
				return $this->response_from_exception( $e );
			}
		};
	}

	/**
	 * Get the callback function for the products report request.
	 *
	 * @return callable
	 */
	protected function get_products_report_callback(): callable {
		return function ( Request $request ) {
			try {
				$args  = $this->prepare_query_arguments( $request );
				$error = $this->validate_product_day_interval_range( $args ) ?? $this->validate_interval_rows( $args, 'products' );
				if ( null !== $error ) {
					return $error;
				}

				/** @var AdsReport $ads */
				$ads  = $this->container->get( AdsReport::class );
				$data = $ads->get_report_data( 'products', $args );
				return $this->prepare_item_for_response( $data, $request );
			} catch ( Exception $e ) {
				return $this->response_from_exception( $e );
			}
		};
	}

	/**
	 * Reject a per-product report segmented by day whose date range is too wide.
	 *
	 * Only applies to the day interval — coarser intervals (week/month/quarter/year) keep
	 * row volume low regardless of span.
	 *
	 * @param array $args Prepared query arguments (after/before as DateTime, interval).
	 *
	 * @return WP_Error|null WP_Error when the range exceeds the allowed span, otherwise null.
	 */
	public function validate_product_day_interval_range( array $args ): ?WP_Error {
		$days = $this->get_day_interval_span( $args );

		if ( null !== $days && $days > self::MAX_PRODUCT_DAY_INTERVAL_DAYS ) {
			return new WP_Error(
				'gla_report_date_range_too_large',
				sprintf(
					/* translators: %d number of days */
					__( 'The date range for a daily product report cannot exceed %d days. Use a shorter range or a coarser interval.', 'google-listings-and-ads' ),
					self::MAX_PRODUCT_DAY_INTERVAL_DAYS
				),
				[ 'status' => 400 ]
			);
		}

		return null;
	}

	/**
	 * Reject a programs report segmented by day whose date range is too wide.
	 *
	 * Only applies to the day interval. Coarser intervals (week/month/quarter/year) keep
	 * the number of chart rows low regardless of span.
	 *
	 * @since 3.14.0
	 *
	 * @param array $args Prepared query arguments (after/before as DateTime, interval).
	 *
	 * @return WP_Error|null WP_Error when the range exceeds the allowed span, otherwise null.
	 */
	protected function validate_program_day_interval_range( array $args ): ?WP_Error {
		$days = $this->get_day_interval_span( $args );

		if ( null !== $days && $days > self::MAX_PROGRAM_DAY_INTERVAL_DAYS ) {
			return new WP_Error(
				'gla_report_date_range_too_large',
				sprintf(
					/* translators: %d number of days */
					__( 'The date range for a daily programs report cannot exceed %d days. Use a shorter range or a coarser interval.', 'google-listings-and-ads' ),
					self::MAX_PROGRAM_DAY_INTERVAL_DAYS
				),
				[ 'status' => 400 ]
			);
		}

		return null;
	}

	/**
	 * Get the span, in days, of a report segmented by day.
	 *
	 * @since 3.14.0
	 *
	 * @param array $args Prepared query arguments (after/before as DateTime, interval).
	 *
	 * @return int|null Days between after and before, or null when the report is not
	 *                  segmented by day or has no DateTime range.
	 */
	protected function get_day_interval_span( array $args ): ?int {
		if ( 'day' !== ( $args['interval'] ?? '' ) ) {
			return null;
		}

		$after  = $args['after'] ?? null;
		$before = $args['before'] ?? null;

		if ( ! $after instanceof DateTime || ! $before instanceof DateTime ) {
			return null;
		}

		return (int) $after->diff( $before )->format( '%a' );
	}

	/**
	 * Reject a report filtered by product or campaign IDs whose chart needs too many rows.
	 *
	 * Google Ads returns one chart row per selected product or campaign per interval, so
	 * comparing many of them over a long range needs many Google Ads API calls.
	 *
	 * @since 3.14.0
	 *
	 * @param array  $args Prepared query arguments (ids, interval, after/before as DateTime).
	 * @param string $type Report type (campaigns or products).
	 *
	 * @return WP_Error|null WP_Error when the chart needs more rows than allowed, otherwise null.
	 */
	protected function validate_interval_rows( array $args, string $type ): ?WP_Error {
		$ids = array_values( (array) ( $args['ids'] ?? [] ) );

		// The Programs report page also sends the free listings ID, which adds no Ads rows.
		if ( 'campaigns' === $type ) {
			$ids = array_diff( $ids, [ self::FREE_LISTINGS_PROGRAM_ID ] );
		}

		if ( empty( $ids ) ) {
			return null;
		}

		$rows = count( $ids ) * AdsReport::get_interval_count( $args );

		if ( $rows <= self::MAX_INTERVAL_ROWS ) {
			return null;
		}

		$message = 'campaigns' === $type
			? __( 'There is too much data to compare these campaigns. Compare fewer campaigns or choose a shorter date range.', 'google-listings-and-ads' )
			: __( 'There is too much data to compare these products. Compare fewer products or choose a shorter date range.', 'google-listings-and-ads' );

		return new WP_Error( 'gla_report_too_many_rows', $message, [ 'status' => 400 ] );
	}

	/**
	 * Get the query params for collections.
	 *
	 * @return array
	 */
	public function get_collection_params(): array {
		$params = parent::get_collection_params();

		$params['interval'] = [
			'description'       => __( 'Time interval to use for segments in the returned data.', 'google-listings-and-ads' ),
			'type'              => 'string',
			'enum'              => [
				'day',
				'week',
				'month',
				'quarter',
				'year',
			],
			'validate_callback' => 'rest_validate_request_arg',
		];
		return $params;
	}

	/**
	 * Get the item schema for the controller.
	 *
	 * @return array
	 */
	protected function get_schema_properties(): array {
		return [
			'products'  => [
				'type'  => 'array',
				'items' => [
					'type'       => 'object',
					'properties' => [
						'id'        => [
							'type'        => 'string',
							'description' => __( 'Product ID.', 'google-listings-and-ads' ),
							'context'     => [ 'view' ],
						],
						'name'      => [
							'type'        => 'string',
							'description' => __( 'Product name.', 'google-listings-and-ads' ),
							'context'     => [ 'view', 'edit' ],
						],
						'subtotals' => $this->get_totals_schema(),
					],
				],
			],
			'campaigns' => [
				'type'  => 'array',
				'items' => [
					'type'       => 'object',
					'properties' => [
						'id'          => [
							'type'        => 'integer',
							'description' => __( 'ID number.', 'google-listings-and-ads' ),
							'context'     => [ 'view' ],
						],
						'name'        => [
							'type'        => 'string',
							'description' => __( 'Campaign name.', 'google-listings-and-ads' ),
							'context'     => [ 'view', 'edit' ],
						],
						'status'      => [
							'type'        => 'string',
							'enum'        => CampaignStatus::labels(),
							'description' => __( 'Campaign status.', 'google-listings-and-ads' ),
							'context'     => [ 'view' ],
						],
						'isConverted' => [
							'type'        => 'boolean',
							'description' => __( 'Whether the campaign has been converted', 'google-listings-and-ads' ),
							'context'     => [ 'view' ],
						],
						'subtotals'   => $this->get_totals_schema(),
					],
				],
			],
			'intervals' => [
				'type'  => 'array',
				'items' => [
					'type'       => 'object',
					'properties' => [
						'interval'  => [
							'type'        => 'string',
							'description' => __( 'ID of this report segment.', 'google-listings-and-ads' ),
							'context'     => [ 'view' ],
						],
						'subtotals' => $this->get_totals_schema(),
					],
				],
			],
			'totals'    => $this->get_totals_schema(),
			'next_page' => [
				'type'        => 'string',
				'description' => __( 'Token to retrieve the next page of results.', 'google-listings-and-ads' ),
				'context'     => [ 'view' ],
			],
			'truncated' => [
				'type'        => 'boolean',
				'description' => __( 'Whether the products or campaigns list was cut off at the per_page row limit. The totals and intervals always cover the whole date range.', 'google-listings-and-ads' ),
				'context'     => [ 'view' ],
				'default'     => false,
			],
			'per_page'  => [
				'type'        => 'integer',
				'description' => __( 'Row limit the products or campaigns list was cut off at. Null when the list is not truncated.', 'google-listings-and-ads' ),
				'context'     => [ 'view' ],
			],
		];
	}

	/**
	 * Return schema for total fields.
	 *
	 * @return array
	 */
	protected function get_totals_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'clicks'      => [
					'type'        => 'integer',
					'description' => __( 'Clicks.', 'google-listings-and-ads' ),
					'context'     => [ 'view' ],
				],
				'impressions' => [
					'type'        => 'integer',
					'description' => __( 'Impressions.', 'google-listings-and-ads' ),
					'context'     => [ 'view' ],
				],
				'sales'       => [
					'type'        => 'number',
					'description' => __( 'Sales amount.', 'google-listings-and-ads' ),
					'context'     => [ 'view' ],
				],
				'spend'       => [
					'type'        => 'number',
					'description' => __( 'Spend amount.', 'google-listings-and-ads' ),
					'context'     => [ 'view' ],
				],
				'conversions' => [
					'type'        => 'number',
					'description' => __( 'Conversions.', 'google-listings-and-ads' ),
					'context'     => [ 'view' ],
				],
			],
		];
	}

	/**
	 * Get the item schema name for the controller.
	 *
	 * Used for building the API response schema.
	 *
	 * @return string
	 */
	protected function get_schema_title(): string {
		return 'reports';
	}
}
