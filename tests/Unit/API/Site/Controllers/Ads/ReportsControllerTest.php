<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers\Ads;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsReport;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\Ads\ReportsController;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\RESTControllerUnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Container;
use DateTime;
use DateTimeZone;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionMethod;
use WP_REST_Request;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class ReportsControllerTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers\Ads
 */
class ReportsControllerTest extends RESTControllerUnitTest {

	protected const ROUTE_PROGRAMS = '/wc/gla/ads/reports/programs';
	protected const ROUTE_PRODUCTS = '/wc/gla/ads/reports/products';

	/** @var ReportsController $controller */
	protected $controller;

	/** @var MockObject|AdsReport $ads_report */
	protected $ads_report;

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->ads_report = $this->createMock( AdsReport::class );

		$wp = $this->createMock( WP::class );
		$wp->method( 'wp_timezone' )->willReturn( new DateTimeZone( 'UTC' ) );

		$container = new Container();
		$container->addShared( AdsReport::class, $this->ads_report );
		$container->addShared( WP::class, $wp );

		$this->controller = new ReportsController( $this->server );
		$this->controller->set_container( $container );
		$this->controller->register();
	}

	/**
	 * Run the shared query argument preparation with the given query params.
	 *
	 * @param array $params
	 *
	 * @return array
	 */
	private function prepare( array $params ): array {
		$request = new WP_REST_Request( 'GET', '/wc/gla/ads/reports/campaigns' );
		$request->set_query_params( $params );

		$method = new ReflectionMethod( $this->controller, 'prepare_query_arguments' );
		$method->setAccessible( true );

		return $method->invoke( $this->controller, $request );
	}

	/**
	 * Run the date-range validation with the given prepared args.
	 *
	 * @param array $args
	 *
	 * @return WP_Error|null
	 */
	private function validate( array $args ) {
		return $this->controller->validate_product_day_interval_range( $args );
	}

	/**
	 * Run the protected chart row validation with the given prepared args.
	 *
	 * @param array  $args Prepared query arguments.
	 * @param string $type Report type: 'products' or 'campaigns'.
	 *
	 * @return WP_Error|null
	 */
	private function validate_rows( array $args, string $type ) {
		$method = new ReflectionMethod( $this->controller, 'validate_interval_rows' );
		$method->setAccessible( true );

		return $method->invoke( $this->controller, $args, $type );
	}

	public function test_rejects_day_interval_range_over_the_max() {
		$result = $this->validate(
			[
				'interval' => 'day',
				'after'    => new DateTime( '2024-01-01' ),
				'before'   => new DateTime( '2025-06-01' ),
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gla_report_date_range_too_large', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	public function test_allows_day_interval_range_within_the_max() {
		$result = $this->validate(
			[
				'interval' => 'day',
				'after'    => new DateTime( '2024-01-01' ),
				'before'   => new DateTime( '2024-03-01' ),
			]
		);

		$this->assertNull( $result );
	}

	public function test_ignores_non_day_intervals_regardless_of_span() {
		$result = $this->validate(
			[
				'interval' => 'month',
				'after'    => new DateTime( '2020-01-01' ),
				'before'   => new DateTime( '2025-01-01' ),
			]
		);

		$this->assertNull( $result );
	}

	public function test_ignores_args_without_datetime_range() {
		$this->assertNull( $this->validate( [ 'interval' => 'day' ] ) );
	}

	/**
	 * Run the protected programs date-range validation with the given prepared args.
	 *
	 * @param array $args Prepared query arguments.
	 *
	 * @return WP_Error|null
	 */
	private function validate_program( array $args ) {
		$method = new ReflectionMethod( $this->controller, 'validate_program_day_interval_range' );
		$method->setAccessible( true );

		return $method->invoke( $this->controller, $args );
	}

	public function test_rejects_program_day_interval_range_over_the_max() {
		$result = $this->validate_program(
			[
				'interval' => 'day',
				'after'    => new DateTime( '2024-01-01' ),
				'before'   => new DateTime( '2025-01-02' ),
			]
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gla_report_date_range_too_large', $result->get_error_code() );
		$this->assertStringContainsString( 'daily programs report', $result->get_error_message() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	public function test_allows_program_day_interval_range_at_the_max() {
		// 2024 is a leap year, so this full year spans 366 days.
		$result = $this->validate_program(
			[
				'interval' => 'day',
				'after'    => new DateTime( '2024-01-01' ),
				'before'   => new DateTime( '2025-01-01' ),
			]
		);

		$this->assertNull( $result );
	}

	public function test_program_day_interval_range_ignores_non_day_intervals_regardless_of_span() {
		$result = $this->validate_program(
			[
				'interval' => 'week',
				'after'    => new DateTime( '2020-01-01' ),
				'before'   => new DateTime( '2025-01-01' ),
			]
		);

		$this->assertNull( $result );
	}

	public function test_programs_report_rejects_day_interval_range_over_the_max() {
		$this->ads_report->expects( $this->never() )->method( 'get_report_data' );

		$response = $this->do_request(
			self::ROUTE_PROGRAMS,
			'GET',
			[
				'interval' => 'day',
				'after'    => '2018-01-01T00:00:00',
				'before'   => '2026-01-01T00:00:00',
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'gla_report_date_range_too_large', $response->get_data()['code'] );
	}

	/**
	 * Build a list of product IDs.
	 *
	 * @param int $count Number of IDs.
	 *
	 * @return string[]
	 */
	private function product_ids( int $count ): array {
		return array_map(
			function ( $n ) {
				return "gla_{$n}";
			},
			range( 1, $count )
		);
	}

	/**
	 * Build a list of campaign IDs.
	 *
	 * @param int $count Number of IDs.
	 *
	 * @return string[]
	 */
	private function campaign_ids( int $count ): array {
		return array_map( 'strval', range( 1001, 1000 + $count ) );
	}

	public function test_rejects_product_comparison_with_too_many_chart_rows() {
		// 28 products × 366 days = 10,248 rows.
		$result = $this->validate_rows(
			[
				'interval' => 'day',
				'after'    => new DateTime( '2024-01-01' ),
				'before'   => new DateTime( '2024-12-31' ),
				'ids'      => $this->product_ids( 28 ),
			],
			'products'
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gla_report_too_many_rows', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	public function test_allows_product_comparison_within_the_chart_row_limit() {
		// 27 products × 366 days = 9,882 rows.
		$result = $this->validate_rows(
			[
				'interval' => 'day',
				'after'    => new DateTime( '2024-01-01' ),
				'before'   => new DateTime( '2024-12-31' ),
				'ids'      => $this->product_ids( 27 ),
			],
			'products'
		);

		$this->assertNull( $result );
	}

	public function test_allows_many_products_with_a_coarser_interval() {
		// 200 products × 12 months = 2,400 rows.
		$result = $this->validate_rows(
			[
				'interval' => 'month',
				'after'    => new DateTime( '2024-01-01' ),
				'before'   => new DateTime( '2024-12-31' ),
				'ids'      => $this->product_ids( 200 ),
			],
			'products'
		);

		$this->assertNull( $result );
	}

	public function test_chart_row_limit_ignores_requests_without_ids_or_interval() {
		$range = [
			'after'  => new DateTime( '2024-01-01' ),
			'before' => new DateTime( '2024-12-31' ),
		];

		$this->assertNull( $this->validate_rows( $range + [ 'interval' => 'day' ], 'products' ) );
		$this->assertNull( $this->validate_rows( $range + [ 'ids' => $this->product_ids( 200 ) ], 'products' ) );
	}

	public function test_products_report_rejects_too_many_chart_rows() {
		$this->ads_report->expects( $this->never() )->method( 'get_report_data' );

		$response = $this->do_request(
			self::ROUTE_PRODUCTS,
			'GET',
			[
				'interval' => 'day',
				'after'    => '2024-01-01T00:00:00',
				'before'   => '2024-12-31T00:00:00',
				'ids'      => $this->product_ids( 28 ),
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'gla_report_too_many_rows', $response->get_data()['code'] );
	}

	public function test_rejects_campaign_comparison_with_too_many_chart_rows() {
		// 28 campaigns × 366 days = 10,248 rows.
		$result = $this->validate_rows(
			[
				'interval' => 'day',
				'after'    => new DateTime( '2024-01-01' ),
				'before'   => new DateTime( '2024-12-31' ),
				'ids'      => $this->campaign_ids( 28 ),
			],
			'campaigns'
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'gla_report_too_many_rows', $result->get_error_code() );
		$this->assertStringContainsString( 'compare these campaigns', $result->get_error_message() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	public function test_campaign_chart_row_limit_ignores_the_free_listings_id() {
		// 27 campaigns × 366 days = 9,882 rows. The free listings ID 0 adds no Ads rows.
		$result = $this->validate_rows(
			[
				'interval' => 'day',
				'after'    => new DateTime( '2024-01-01' ),
				'before'   => new DateTime( '2024-12-31' ),
				'ids'      => array_merge( [ '0' ], $this->campaign_ids( 27 ) ),
			],
			'campaigns'
		);

		$this->assertNull( $result );
	}

	public function test_programs_report_rejects_too_many_chart_rows() {
		$this->ads_report->expects( $this->never() )->method( 'get_report_data' );

		$response = $this->do_request(
			self::ROUTE_PROGRAMS,
			'GET',
			[
				'interval' => 'day',
				'after'    => '2024-01-01T00:00:00',
				'before'   => '2024-12-31T00:00:00',
				'ids'      => $this->campaign_ids( 28 ),
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'gla_report_too_many_rows', $response->get_data()['code'] );
	}

	public function test_schema_includes_truncated() {
		$properties = $this->controller->get_item_schema()['properties'];

		$this->assertArrayHasKey( 'truncated', $properties );
		$this->assertSame( 'boolean', $properties['truncated']['type'] );
		$this->assertArrayHasKey( 'per_page', $properties );
		$this->assertSame( 'integer', $properties['per_page']['type'] );
	}

	public function test_programs_report_passes_truncated_through() {
		$this->ads_report->expects( $this->once() )
			->method( 'get_report_data' )
			->with( 'campaigns', $this->anything() )
			->willReturn(
				[
					'campaigns' => [],
					'totals'    => [ 'clicks' => 10 ],
					'truncated' => true,
					'per_page'  => 200,
				]
			);

		$response = $this->do_request( self::ROUTE_PROGRAMS, 'GET', [ 'fields' => [ 'clicks' ] ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['truncated'] );
		$this->assertSame( 200, $response->get_data()['per_page'] );
		$this->assertSame( [ 'clicks' => 10 ], $response->get_data()['totals'] );
	}

	public function test_products_report_defaults_truncated_to_false() {
		$this->ads_report->expects( $this->once() )
			->method( 'get_report_data' )
			->with( 'products', $this->anything() )
			->willReturn(
				[
					'products' => [],
					'totals'   => [ 'clicks' => 10 ],
				]
			);

		$response = $this->do_request( self::ROUTE_PRODUCTS, 'GET', [ 'fields' => [ 'clicks' ] ] );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $response->get_data()['truncated'] );
	}

	public function test_prepare_query_arguments_rejects_an_unparseable_date() {
		$this->expectException( Exception::class );
		$this->expectExceptionCode( 400 );
		$this->expectExceptionMessage( 'Invalid parameter(s): after' );

		$this->prepare( [ 'after' => 'bad' ] );
	}

	public function test_prepare_query_arguments_rejects_an_inverted_date_range() {
		$this->expectException( Exception::class );
		$this->expectExceptionCode( 400 );
		$this->expectExceptionMessage( '`after` must not be later than `before`.' );

		$this->prepare(
			[
				'after'  => '2026-08-07',
				'before' => '2026-08-01',
			]
		);
	}

	public function test_prepare_query_arguments_accepts_a_valid_date_range() {
		$args = $this->prepare(
			[
				'after'  => '2026-08-01',
				'before' => '2026-08-07',
			]
		);

		$this->assertSame( '2026-08-01', $args['after']->format( 'Y-m-d' ) );
		$this->assertSame( '2026-08-07', $args['before']->format( 'Y-m-d' ) );
	}
}
