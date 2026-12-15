<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Exports\RowBuilder\OrderItemRowBuilder;
use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Exports\Writer\CsvExportWriter;
use Automattic\WooCommerce\GoogleListingsAndAds\API\YouTube\Connection;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\CreateMerchantReportedConversionReport;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Order;

/**
 * Class CreateMerchantReportedConversionReportTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs
 */
class CreateMerchantReportedConversionReportTest extends UnitTest {

	/** @var MockObject|ActionSchedulerInterface $action_scheduler */
	protected $action_scheduler;

	/** @var MockObject|ActionSchedulerJobMonitor $monitor */
	protected $monitor;

	/** @var MockObject|OrderItemRowBuilder $row_builder */
	protected $row_builder;

	/** @var MockObject|CsvExportWriter $writer */
	protected $writer;

	/** @var MockObject|Connection $connection */
	protected $connection;

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var CreateMerchantReportedConversionReport $job */
	protected $job;

	/** @var array $options_store Options kept in memory by use_options_store(). */
	protected $options_store = [];

	protected const TEST_DATE = '2026-01-07';

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->action_scheduler = $this->createMock( ActionSchedulerInterface::class );
		$this->monitor          = $this->createMock( ActionSchedulerJobMonitor::class );
		$this->row_builder      = $this->createMock( OrderItemRowBuilder::class );
		$this->writer           = $this->createMock( CsvExportWriter::class );
		$this->connection       = $this->createMock( Connection::class );
		$this->options          = $this->createMock( OptionsInterface::class );

		$this->job = new CreateMerchantReportedConversionReport(
			$this->action_scheduler,
			$this->monitor,
			$this->row_builder,
			$this->writer,
			$this->connection
		);

		$this->job->set_options_object( $this->options );

		// Override date for testing.
		add_filter(
			'woocommerce_gla_youtube_order_ids_job_date',
			function () {
				return self::TEST_DATE;
			}
		);
	}

	public function tearDown(): void {
		remove_all_filters( 'woocommerce_gla_youtube_order_ids_job_date' );
		parent::tearDown();
	}

	/**
	 * Create an order whose payment has been recorded.
	 *
	 * @param string $source Attribution source.
	 *
	 * @return \WC_Order
	 */
	protected function create_paid_order( string $source = 'youtube' ): \WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wc_order_attribution_utm_source', $source );
		$order->set_status( 'processing' );
		$order->set_date_paid( time() );
		$order->save();

		return $order;
	}

	/**
	 * Create a YouTube-attributed order that hasn't been paid.
	 *
	 * @return \WC_Order
	 */
	protected function create_unpaid_order(): \WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wc_order_attribution_utm_source', 'youtube' );
		$order->save();

		return $order;
	}

	public function test_get_batch_returns_order_ids_from_cache() {
		$order_ids = [ 100, 101, 102, 103, 104 ];

		$this->options->method( 'get' )
			->with( OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, [] )
			->willReturn( [ self::TEST_DATE => $order_ids ] );

		$batch = $this->job->get_batch( 1 );

		$this->assertEquals( $order_ids, $batch );
	}

	public function test_get_batch_returns_empty_when_no_cache() {
		$this->options->method( 'get' )
			->with( OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, [] )
			->willReturn( [] );

		$batch = $this->job->get_batch( 1 );

		$this->assertEquals( [], $batch );
	}

	public function test_process_items_stores_first_file_in_new_subfolder() {
		$this->options->method( 'get' )
			->with( OptionsInterface::YOUTUBE_EXPORT_FILES, [] )
			->willReturn( [] );

		$this->writer->expects( $this->once() )
			->method( 'create_file' )
			->with(
				'youtube-merchant-conversion-report-' . self::TEST_DATE,
				$this->matchesRegularExpression( '/^[0-9a-f]{32}$/' )
			)
			->willReturnCallback(
				function ( $filename, $subfolder ) {
					return "/path/to/gla-exports/{$subfolder}/{$filename}.csv";
				}
			);

		$saved_states = [];
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->willReturnCallback(
				function ( $key, $value ) use ( &$saved_states ) {
					$saved_states[] = $value;
					return true;
				}
			);

		$this->writer->expects( $this->never() )->method( 'move_file' );

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'process_items' );
		$method->setAccessible( true );
		$method->invoke( $this->job, [ $this->create_paid_order()->get_id() ] );

		// The subfolder is saved before the first file is created.
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $saved_states[0][ self::TEST_DATE ]['subfolder'] );
		$this->assertSame( '', $saved_states[0][ self::TEST_DATE ]['current_file'] );

		$saved_state = $saved_states[1];

		$state = $saved_state[ self::TEST_DATE ];
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $state['subfolder'] );
		$this->assertEquals(
			"/path/to/gla-exports/{$state['subfolder']}/youtube-merchant-conversion-report-" . self::TEST_DATE . '.csv',
			$state['current_file']
		);
		$this->assertEquals( [ $state['current_file'] ], $state['files'] );
	}

	public function test_process_items_keeps_subfolder_on_size_rollover() {
		$subfolder  = str_repeat( 'a', 32 );
		$first_file = "/path/to/gla-exports/{$subfolder}/youtube-merchant-conversion-report-" . self::TEST_DATE . '.csv';

		$this->options->method( 'get' )
			->with( OptionsInterface::YOUTUBE_EXPORT_FILES, [] )
			->willReturn(
				[
					self::TEST_DATE => [
						'files'        => [ $first_file ],
						'current_file' => $first_file,
						'current_part' => 0,
						'subfolder'    => $subfolder,
					],
				]
			);

		$this->writer->method( 'get_file_size' )->willReturn( 9961472 );

		// Files already in the subfolder aren't moved.
		$this->writer->expects( $this->never() )->method( 'move_file' );

		$this->writer->expects( $this->once() )
			->method( 'create_file' )
			->with( 'youtube-merchant-conversion-report-' . self::TEST_DATE . '-1', $subfolder )
			->willReturnCallback(
				function ( $filename, $subfolder ) {
					return "/path/to/gla-exports/{$subfolder}/{$filename}.csv";
				}
			);

		$saved_state = null;
		$this->options->expects( $this->once() )
			->method( 'update' )
			->willReturnCallback(
				function ( $key, $value ) use ( &$saved_state ) {
					$saved_state = $value;
					return true;
				}
			);

		$order = $this->create_paid_order();

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'process_items' );
		$method->setAccessible( true );
		$method->invoke( $this->job, [ $order->get_id() ] );

		$state = $saved_state[ self::TEST_DATE ];
		$this->assertEquals( $subfolder, $state['subfolder'] );
		$this->assertEquals( 1, $state['current_part'] );
		$this->assertEquals(
			[
				$first_file,
				"/path/to/gla-exports/{$subfolder}/youtube-merchant-conversion-report-" . self::TEST_DATE . '-1.csv',
			],
			$state['files']
		);
	}

	public function test_process_items_moves_files_of_existing_state_into_new_subfolder() {
		$legacy_files = [
			'/path/to/gla-exports/youtube-merchant-conversion-report-' . self::TEST_DATE . '.csv',
			'/path/to/gla-exports/youtube-merchant-conversion-report-' . self::TEST_DATE . '-1.csv',
		];

		$this->options->method( 'get' )
			->with( OptionsInterface::YOUTUBE_EXPORT_FILES, [] )
			->willReturn(
				[
					self::TEST_DATE => [
						'files'        => $legacy_files,
						'current_file' => $legacy_files[1],
						'current_part' => 1,
					],
				]
			);

		$this->writer->expects( $this->exactly( 2 ) )
			->method( 'move_file' )
			->with(
				$this->logicalOr( $legacy_files[0], $legacy_files[1] ),
				$this->matchesRegularExpression( '/^[0-9a-f]{32}$/' )
			)
			->willReturnCallback(
				function ( $file_path, $subfolder ) {
					return "/path/to/gla-exports/{$subfolder}/" . basename( $file_path );
				}
			);

		// No size rollover, so no new file is created.
		$this->writer->method( 'get_file_size' )->willReturn( 0 );
		$this->writer->expects( $this->never() )->method( 'create_file' );

		$saved_states = [];
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->willReturnCallback(
				function ( $key, $value ) use ( &$saved_states ) {
					$saved_states[] = $value;
					return true;
				}
			);

		$this->row_builder->method( 'build_row' )->willReturn( [ 'column' => 'value' ] );

		$appended_to = [];
		$this->writer->method( 'append_row' )->willReturnCallback(
			function ( $file_path ) use ( &$appended_to ) {
				$appended_to[] = $file_path;
			}
		);

		$order = $this->create_paid_order();

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'process_items' );
		$method->setAccessible( true );
		$method->invoke( $this->job, [ $order->get_id() ] );

		// The subfolder is saved before any file is moved.
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $saved_states[0][ self::TEST_DATE ]['subfolder'] );
		$this->assertEquals( $legacy_files, $saved_states[0][ self::TEST_DATE ]['files'] );

		$state     = $saved_states[1][ self::TEST_DATE ];
		$subfolder = $state['subfolder'];
		$this->assertEquals( $saved_states[0][ self::TEST_DATE ]['subfolder'], $subfolder );
		$this->assertEquals(
			[
				"/path/to/gla-exports/{$subfolder}/youtube-merchant-conversion-report-" . self::TEST_DATE . '.csv',
				"/path/to/gla-exports/{$subfolder}/youtube-merchant-conversion-report-" . self::TEST_DATE . '-1.csv',
			],
			$state['files']
		);
		$this->assertEquals( $state['files'][1], $state['current_file'] );
		$this->assertEquals( 1, $state['current_part'] );

		// Rows keep going to the moved file.
		$this->assertNotEmpty( $appended_to );
		$this->assertEquals( [ $state['current_file'] ], array_unique( $appended_to ) );
	}

	public function test_process_items_reuses_saved_subfolder_after_failed_move() {
		$subfolder    = str_repeat( 'b', 32 );
		$legacy_files = [
			'/path/to/gla-exports/youtube-merchant-conversion-report-' . self::TEST_DATE . '.csv',
			'/path/to/gla-exports/youtube-merchant-conversion-report-' . self::TEST_DATE . '-1.csv',
		];

		// A previous run saved the subfolder, then failed partway through the move.
		$this->options->method( 'get' )
			->with( OptionsInterface::YOUTUBE_EXPORT_FILES, [] )
			->willReturn(
				[
					self::TEST_DATE => [
						'files'        => $legacy_files,
						'current_file' => $legacy_files[1],
						'current_part' => 1,
						'subfolder'    => $subfolder,
					],
				]
			);

		$this->writer->expects( $this->exactly( 2 ) )
			->method( 'move_file' )
			->with( $this->logicalOr( $legacy_files[0], $legacy_files[1] ), $subfolder )
			->willReturnCallback(
				function ( $file_path, $subfolder ) {
					return "/path/to/gla-exports/{$subfolder}/" . basename( $file_path );
				}
			);

		$this->writer->method( 'get_file_size' )->willReturn( 0 );
		$this->writer->expects( $this->never() )->method( 'create_file' );

		$saved_state = null;
		$this->options->expects( $this->once() )
			->method( 'update' )
			->willReturnCallback(
				function ( $key, $value ) use ( &$saved_state ) {
					$saved_state = $value;
					return true;
				}
			);

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'process_items' );
		$method->setAccessible( true );
		$method->invoke( $this->job, [ $this->create_paid_order()->get_id() ] );

		$state = $saved_state[ self::TEST_DATE ];
		$this->assertEquals( $subfolder, $state['subfolder'] );
		$this->assertEquals(
			[
				"/path/to/gla-exports/{$subfolder}/youtube-merchant-conversion-report-" . self::TEST_DATE . '.csv',
				"/path/to/gla-exports/{$subfolder}/youtube-merchant-conversion-report-" . self::TEST_DATE . '-1.csv',
			],
			$state['files']
		);
		$this->assertEquals( $state['files'][1], $state['current_file'] );
	}

	public function test_handle_complete_uploads_files_and_cleans_up_on_success() {
		$file_paths = [
			'/path/to/gla-exports/0123456789abcdef0123456789abcdef/youtube-merchant-conversion-report-2026-01-07.csv',
			'/path/to/gla-exports/0123456789abcdef0123456789abcdef/youtube-merchant-conversion-report-2026-01-07-1.csv',
		];

		$export_state = [
			self::TEST_DATE => [
				'files'        => $file_paths,
				'current_file' => $file_paths[1],
				'current_part' => 1,
				'paid_only'    => true,
				'subfolder'    => '0123456789abcdef0123456789abcdef',
			],
		];

		$youtube_cache = [
			self::TEST_DATE => [ 100, 101, 102 ],
		];

		$this->options->method( 'get' )
			->willReturnMap(
				[
					[ OptionsInterface::YOUTUBE_EXPORT_FILES, [], $export_state ],
					[ OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, [], $youtube_cache ],
				]
			);

		// Successful upload.
		$this->connection->expects( $this->once() )
			->method( 'upload_reports' )
			->with( $file_paths, self::TEST_DATE )
			->willReturn(
				[
					'success'  => true,
					'uploaded' => 2,
					'failed'   => 0,
					'errors'   => [],
				]
			);

		// Should delete files and their subfolder.
		$this->writer->expects( $this->exactly( 2 ) )
			->method( 'delete_file' );

		$this->writer->expects( $this->once() )
			->method( 'delete_directory' )
			->with( '0123456789abcdef0123456789abcdef' );

		// Should update options (remove date entries).
		$update_count = 0;
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->willReturnCallback(
				function ( $key, $value ) use ( &$update_count ) {
					++$update_count;
					if ( 1 === $update_count ) {
						$this->assertEquals( OptionsInterface::YOUTUBE_EXPORT_FILES, $key );
						$this->assertArrayNotHasKey( self::TEST_DATE, $value );
					}
					if ( 2 === $update_count ) {
						$this->assertEquals( OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, $key );
						$this->assertArrayNotHasKey( self::TEST_DATE, $value );
					}
					return true;
				}
			);

		// Call handle_complete through reflection since it's protected.
		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'handle_complete' );
		$method->setAccessible( true );
		$method->invoke( $this->job, 5 );
	}

	public function test_handle_complete_retains_files_on_upload_failure() {
		$file_paths = [ '/path/to/gla-exports/0123456789abcdef0123456789abcdef/youtube-merchant-conversion-report-2026-01-07.csv' ];

		$export_state = [
			self::TEST_DATE => [
				'files'        => $file_paths,
				'current_file' => $file_paths[0],
				'current_part' => 0,
				'paid_only'    => true,
				'subfolder'    => '0123456789abcdef0123456789abcdef',
			],
		];

		$this->options->method( 'get' )
			->willReturnMap(
				[
					[ OptionsInterface::YOUTUBE_EXPORT_FILES, [], $export_state ],
				]
			);

		// Failed upload.
		$this->connection->expects( $this->once() )
			->method( 'upload_reports' )
			->willReturn(
				[
					'success'  => false,
					'uploaded' => 0,
					'failed'   => 1,
					'errors'   => [ 'Connection error' ],
				]
			);

		// Should NOT delete files or their subfolder.
		$this->writer->expects( $this->never() )
			->method( 'delete_file' );

		$this->writer->expects( $this->never() )
			->method( 'delete_directory' );

		// Should NOT update export state or cache (no cleanup).
		$this->options->expects( $this->never() )
			->method( 'update' );

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'handle_complete' );
		$method->setAccessible( true );
		$method->invoke( $this->job, 5 );
	}

	public function test_handle_complete_respects_filter_when_deletion_disabled() {
		$file_paths = [
			'/path/to/gla-exports/0123456789abcdef0123456789abcdef/youtube-merchant-conversion-report-2026-01-07.csv',
			'/path/to/gla-exports/0123456789abcdef0123456789abcdef/youtube-merchant-conversion-report-2026-01-07-1.csv',
		];

		$export_state = [
			self::TEST_DATE => [
				'files'        => $file_paths,
				'current_file' => $file_paths[1],
				'current_part' => 1,
				'paid_only'    => true,
				'subfolder'    => '0123456789abcdef0123456789abcdef',
			],
		];

		$youtube_cache = [
			self::TEST_DATE => [ 100, 101, 102 ],
		];

		$this->options->method( 'get' )
			->willReturnMap(
				[
					[ OptionsInterface::YOUTUBE_EXPORT_FILES, [], $export_state ],
					[ OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, [], $youtube_cache ],
				]
			);

		// Successful upload.
		$this->connection->expects( $this->once() )
			->method( 'upload_reports' )
			->with( $file_paths, self::TEST_DATE )
			->willReturn(
				[
					'success'  => true,
					'uploaded' => 2,
					'failed'   => 0,
					'errors'   => [],
				]
			);

		// Add filter to disable deletion.
		add_filter(
			'woocommerce_gla_youtube_orders_csv_delete_on_complete',
			'__return_false'
		);

		// Should NOT delete files when filter returns false.
		$this->writer->expects( $this->never() )
			->method( 'delete_file' );

		$this->writer->expects( $this->never() )
			->method( 'delete_directory' );

		// Should still update options (remove date entries).
		$update_count = 0;
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'update' )
			->willReturnCallback(
				function ( $key, $value ) use ( &$update_count ) {
					++$update_count;
					if ( 1 === $update_count ) {
						$this->assertEquals( OptionsInterface::YOUTUBE_EXPORT_FILES, $key );
						$this->assertArrayNotHasKey( self::TEST_DATE, $value );
					}
					if ( 2 === $update_count ) {
						$this->assertEquals( OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, $key );
						$this->assertArrayNotHasKey( self::TEST_DATE, $value );
					}
					return true;
				}
			);

		// Call handle_complete through reflection since it's protected.
		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'handle_complete' );
		$method->setAccessible( true );
		$method->invoke( $this->job, 5 );

		// Clean up filter.
		remove_filter(
			'woocommerce_gla_youtube_orders_csv_delete_on_complete',
			'__return_false'
		);
	}

	public function test_get_name_returns_correct_job_name() {
		$this->assertEquals(
			'create_youtube_merchant_reported_conversions_report',
			$this->job->get_name()
		);
	}

	public function test_get_in_progress_date_returns_null_when_idle() {
		$this->action_scheduler->method( 'has_scheduled_action' )->willReturn( false );

		$this->assertNull( $this->job->get_in_progress_date() );
	}

	public function test_get_in_progress_date_returns_date_when_a_batch_is_pending() {
		$this->action_scheduler->method( 'has_scheduled_action' )->willReturnCallback(
			function ( $hook, $args ) {
				$this->assertNull( $args, 'Any args should match, since batch actions carry the batch number.' );
				return 'gla/jobs/create_youtube_merchant_reported_conversions_report/create_batch' === $hook;
			}
		);

		$this->assertSame( self::TEST_DATE, $this->job->get_in_progress_date() );
	}

	public function test_get_in_progress_date_returns_date_when_items_are_processing() {
		$this->action_scheduler->method( 'has_scheduled_action' )->willReturnCallback(
			function ( $hook ) {
				return 'gla/jobs/create_youtube_merchant_reported_conversions_report/process_item' === $hook;
			}
		);

		$this->assertSame( self::TEST_DATE, $this->job->get_in_progress_date() );
	}

	public function test_process_items_logs_error_on_exception() {
		$order_ids = [ $this->create_paid_order()->get_id() ];

		// Set up empty export state.
		$this->options->method( 'get' )
			->with( OptionsInterface::YOUTUBE_EXPORT_FILES, [] )
			->willReturn( [] );

		// Make writer throw an exception when creating file.
		$this->writer->method( 'create_file' )
			->willThrowException( new \Exception( 'Failed to create CSV file: Permission denied' ) );

		// Track that do_action was called with the error.
		$error_logged = false;
		add_action(
			'woocommerce_gla_error',
			function ( $message, $method ) use ( &$error_logged ) {
				$error_logged = true;
				$this->assertStringContainsString( 'YouTube merchant conversion report generation failed', $message );
				$this->assertStringContainsString( self::TEST_DATE, $message );
				$this->assertStringContainsString( 'Permission denied', $message );
				$this->assertEquals( 'Automattic\WooCommerce\GoogleListingsAndAds\Jobs\CreateMerchantReportedConversionReport::process_items', $method );
			},
			10,
			2
		);

		// Call process_items through reflection since it's protected.
		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'process_items' );
		$method->setAccessible( true );

		// Expect exception to be re-thrown after logging.
		$this->expectException( \Exception::class );
		$this->expectExceptionMessage( 'Failed to create CSV file: Permission denied' );

		try {
			$method->invoke( $this->job, $order_ids );
		} finally {
			// Verify error was logged.
			$this->assertTrue( $error_logged, 'Error should be logged via do_action' );
			remove_all_actions( 'woocommerce_gla_error' );
		}
	}

	public function test_process_items_logs_error_when_options_update_fails() {
		$order_ids = [ $this->create_paid_order()->get_id() ];

		// Make options->get work initially.
		$this->options->method( 'get' )
			->with( OptionsInterface::YOUTUBE_EXPORT_FILES, [] )
			->willReturn( [] );

		// Make create_file succeed but options->update throw exception.
		$this->writer->method( 'create_file' )
			->willReturn( '/path/to/report.csv' );

		$this->options->method( 'update' )
			->willThrowException( new \Exception( 'Failed to update options in database' ) );

		// Track that error was logged.
		$error_logged = false;
		add_action(
			'woocommerce_gla_error',
			function ( $message ) use ( &$error_logged ) {
				$error_logged = true;
				$this->assertStringContainsString( 'YouTube merchant conversion report generation failed', $message );
				$this->assertStringContainsString( 'Failed to update options in database', $message );
			},
			10,
			2
		);

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'process_items' );
		$method->setAccessible( true );

		$this->expectException( \Exception::class );

		try {
			$method->invoke( $this->job, $order_ids );
		} finally {
			$this->assertTrue( $error_logged, 'Options update error should be logged' );
			remove_all_actions( 'woocommerce_gla_error' );
		}
	}

	/**
	 * Refund one item of an order.
	 *
	 * @param \WC_Order $order Order to refund.
	 *
	 * @return \WC_Order_Refund
	 */
	protected function refund_first_item( \WC_Order $order ): \WC_Order_Refund {
		$item_id = array_key_first( $order->get_items() );

		return wc_create_refund(
			[
				'order_id'   => $order->get_id(),
				'amount'     => 1,
				'line_items' => [
					$item_id => [
						'qty'          => 1,
						'refund_total' => 1,
					],
				],
			]
		);
	}

	/**
	 * Keep options in memory, so a test can follow the state the job saves.
	 *
	 * @param array $store Initial options. The job's saves land in $this->options_store.
	 */
	protected function use_options_store( array $store ): void {
		$this->options_store = $store;

		$this->options->method( 'get' )->willReturnCallback(
			function ( $key, $default_value = null ) {
				return $this->options_store[ $key ] ?? $default_value;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $key, $value ) {
				$this->options_store[ $key ] = $value;
				return true;
			}
		);
	}

	public function test_process_items_skips_a_batch_with_nothing_to_report() {
		$on_hold = $this->create_unpaid_order();
		$on_hold->set_status( 'on-hold' );
		$on_hold->save();

		$this->writer->expects( $this->never() )->method( 'create_file' );
		$this->writer->expects( $this->never() )->method( 'append_row' );
		$this->options->expects( $this->never() )->method( 'update' );

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'process_items' );
		$method->setAccessible( true );
		$method->invoke( $this->job, [ $on_hold->get_id(), 999999 ] );
	}

	public function test_process_items_writes_only_paid_orders_and_refunds_of_paid_orders() {
		$unpaid              = $this->create_unpaid_order();
		$paid                = $this->create_paid_order();
		$paid_then_cancelled = $this->create_paid_order();
		$paid_then_cancelled->set_status( 'cancelled' );
		$paid_then_cancelled->save();
		$refund_of_paid   = $this->refund_first_item( $this->create_paid_order() );
		$refund_of_unpaid = $this->refund_first_item( $this->create_unpaid_order() );

		$this->use_options_store( [] );
		$this->writer->method( 'create_file' )->willReturn( '/path/to/report.csv' );
		$this->writer->method( 'get_file_size' )->willReturn( 0 );

		$built_for = [];
		$this->row_builder->method( 'build_row' )->willReturnCallback(
			function ( $item ) use ( &$built_for ) {
				$built_for[] = $item->get_order_id();
				return [ 'column' => 'value' ];
			}
		);

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'process_items' );
		$method->setAccessible( true );
		$method->invoke(
			$this->job,
			[ $unpaid->get_id(), $paid->get_id(), $paid_then_cancelled->get_id(), $refund_of_paid->get_id(), $refund_of_unpaid->get_id() ]
		);

		$this->assertEquals(
			[ $paid->get_id(), $paid_then_cancelled->get_id(), $refund_of_paid->get_id() ],
			array_values( array_unique( $built_for ) )
		);
	}

	public function test_process_items_writes_only_orders_and_refunds_attributed_exactly_to_youtube() {
		$youtube = $this->create_paid_order();
		$other   = $this->create_paid_order( 'google' );
		$variant = $this->create_paid_order( 'YouTube' );

		$youtube_refund = $this->refund_first_item( $this->create_paid_order() );

		$this->use_options_store( [] );
		$this->writer->method( 'create_file' )->willReturn( '/path/to/report.csv' );
		$this->writer->method( 'get_file_size' )->willReturn( 0 );

		$built_for = [];
		$this->row_builder->method( 'build_row' )->willReturnCallback(
			function ( $item ) use ( &$built_for ) {
				$built_for[] = $item->get_order_id();
				return [ 'column' => 'value' ];
			}
		);

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'process_items' );
		$method->setAccessible( true );
		$method->invoke(
			$this->job,
			[
				$youtube->get_id(),
				$other->get_id(),
				$variant->get_id(),
				$youtube_refund->get_id(),
				$this->refund_first_item( $other )->get_id(),
				$this->refund_first_item( $variant )->get_id(),
			]
		);

		$this->assertEquals( [ $youtube->get_id(), $youtube_refund->get_id() ], array_values( array_unique( $built_for ) ) );
	}

	public function test_process_items_ignores_a_filtered_payment_date() {
		$unpaid = $this->create_unpaid_order();

		$this->writer->expects( $this->never() )->method( 'create_file' );

		add_filter( 'woocommerce_order_get_date_paid', '__return_true' );

		try {
			$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'process_items' );
			$method->setAccessible( true );
			$method->invoke( $this->job, [ $unpaid->get_id() ] );
		} finally {
			remove_filter( 'woocommerce_order_get_date_paid', '__return_true' );
		}
	}

	public function test_handle_complete_rebuilds_a_report_started_by_an_earlier_version() {
		$paid        = $this->create_paid_order();
		$unpaid      = $this->create_unpaid_order();
		$subfolder   = str_repeat( 'c', 32 );
		$legacy_file = "/path/to/gla-exports/{$subfolder}/youtube-merchant-conversion-report-" . self::TEST_DATE . '.csv';
		$new_file    = null;

		$this->use_options_store(
			[
				OptionsInterface::YOUTUBE_EXPORT_FILES    => [
					self::TEST_DATE => [
						'files'        => [ $legacy_file ],
						'current_file' => $legacy_file,
						'current_part' => 0,
						'subfolder'    => $subfolder,
					],
				],
				OptionsInterface::YOUTUBE_ORDER_IDS_CACHE => [
					self::TEST_DATE => [ $unpaid->get_id(), $paid->get_id() ],
				],
			]
		);

		$deleted = [];
		$this->writer->method( 'delete_file' )->willReturnCallback(
			function ( $file_path ) use ( &$deleted ) {
				$deleted[] = $file_path;
				return true;
			}
		);
		$deleted_directories = [];
		$this->writer->method( 'delete_directory' )->willReturnCallback(
			function ( $directory ) use ( &$deleted_directories ) {
				$deleted_directories[] = $directory;
				return true;
			}
		);

		// The rebuilt file goes in a new subfolder, so a legacy file that remains is never reused.
		$this->writer->expects( $this->once() )
			->method( 'create_file' )
			->with( 'youtube-merchant-conversion-report-' . self::TEST_DATE, $this->logicalNot( $this->equalTo( $subfolder ) ) )
			->willReturnCallback(
				function ( $filename, $new_subfolder ) use ( &$new_file ) {
					$new_file = "/path/to/gla-exports/{$new_subfolder}/{$filename}.csv";
					return $new_file;
				}
			);
		$this->writer->method( 'get_file_size' )->willReturn( 0 );

		$built_for = [];
		$this->row_builder->method( 'build_row' )->willReturnCallback(
			function ( $item ) use ( &$built_for ) {
				$built_for[] = $item->get_order_id();
				return [ 'column' => 'value' ];
			}
		);

		$uploaded = [];
		$this->connection->expects( $this->once() )
			->method( 'upload_reports' )
			->willReturnCallback(
				function ( $file_paths, $date ) use ( &$uploaded ) {
					$uploaded[ $date ] = $file_paths;
					return [
						'success'  => true,
						'uploaded' => 1,
						'failed'   => 0,
						'errors'   => [],
					];
				}
			);

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'handle_complete' );
		$method->setAccessible( true );
		$method->invoke( $this->job, 1 );

		$this->assertEquals( [ $paid->get_id() ], array_values( array_unique( $built_for ) ) );
		$this->assertEquals( [ self::TEST_DATE => [ $new_file ] ], $uploaded );
		$this->assertEquals( [ $legacy_file, $new_file ], $deleted );
		$this->assertEquals( [ $subfolder, basename( dirname( $new_file ) ) ], $deleted_directories );
		$this->assertArrayNotHasKey( self::TEST_DATE, $this->options_store[ OptionsInterface::YOUTUBE_EXPORT_FILES ] );
		$this->assertArrayNotHasKey( self::TEST_DATE, $this->options_store[ OptionsInterface::YOUTUBE_ORDER_IDS_CACHE ] );
	}

	public function test_handle_complete_starts_over_a_rebuild_that_failed_partway() {
		$first       = $this->create_paid_order();
		$second      = $this->create_paid_order();
		$legacy_file = '/path/to/gla-exports/' . str_repeat( 'e', 32 ) . '/youtube-merchant-conversion-report-' . self::TEST_DATE . '.csv';

		$this->use_options_store(
			[
				OptionsInterface::YOUTUBE_EXPORT_FILES    => [
					self::TEST_DATE => [
						'files'        => [ $legacy_file ],
						'current_file' => $legacy_file,
						'current_part' => 0,
						'subfolder'    => str_repeat( 'e', 32 ),
					],
				],
				OptionsInterface::YOUTUBE_ORDER_IDS_CACHE => [
					self::TEST_DATE => [ $first->get_id(), $second->get_id() ],
				],
			]
		);

		add_filter( 'woocommerce_gla_batched_job_size', [ $this, 'one_item_batches' ] );

		$this->writer->method( 'create_file' )->willReturnCallback(
			function ( $filename, $subfolder ) {
				return "/path/to/gla-exports/{$subfolder}/{$filename}.csv";
			}
		);
		$this->writer->method( 'get_file_size' )->willReturn( 0 );

		// The second batch of the first rebuild fails after the first batch wrote its file.
		$fail_for  = $second->get_id();
		$built_for = [];
		$this->row_builder->method( 'build_row' )->willReturnCallback(
			function ( $item ) use ( &$fail_for, &$built_for ) {
				if ( $item->get_order_id() === $fail_for ) {
					$fail_for = null;
					throw new \Exception( 'Write failed' );
				}
				$built_for[] = $item->get_order_id();
				return [ 'column' => 'value' ];
			}
		);

		$uploaded = [];
		$this->connection->method( 'upload_reports' )->willReturnCallback(
			function ( $file_paths ) use ( &$uploaded ) {
				$uploaded[] = $file_paths;
				return [
					'success'  => true,
					'uploaded' => 1,
					'failed'   => 0,
					'errors'   => [],
				];
			}
		);

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'handle_complete' );
		$method->setAccessible( true );

		try {
			try {
				$method->invoke( $this->job, 1 );
				$this->fail( 'The failed rebuild should throw.' );
			} catch ( \Exception $e ) {
				$this->assertSame( 'Write failed', $e->getMessage() );
			}

			$this->assertSame( [], $uploaded );

			$built_for = [];
			$method->invoke( $this->job, 1 );
		} finally {
			remove_filter( 'woocommerce_gla_batched_job_size', [ $this, 'one_item_batches' ] );
		}

		// The next attempt writes every cached order again before uploading.
		$this->assertEquals( [ $first->get_id(), $second->get_id() ], array_values( array_unique( $built_for ) ) );
		$this->assertCount( 1, $uploaded );
		$this->assertArrayNotHasKey( self::TEST_DATE, $this->options_store[ OptionsInterface::YOUTUBE_EXPORT_FILES ] );
	}

	/**
	 * Batch size filter callback that makes every batch hold one item.
	 *
	 * @return int
	 */
	public function one_item_batches(): int {
		return 1;
	}

	public function test_handle_complete_with_empty_file_state_clears_date_and_uploads_nothing() {
		$this->use_options_store(
			[
				OptionsInterface::YOUTUBE_EXPORT_FILES    => [
					self::TEST_DATE => [
						'files'        => [],
						'current_file' => '',
						'current_part' => 0,
						'subfolder'    => str_repeat( 'd', 32 ),
						'paid_only'    => true,
					],
				],
				OptionsInterface::YOUTUBE_ORDER_IDS_CACHE => [
					self::TEST_DATE => [ 100 ],
				],
			]
		);

		$this->connection->expects( $this->never() )->method( 'upload_reports' );

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'handle_complete' );
		$method->setAccessible( true );
		$method->invoke( $this->job, 1 );

		$this->assertSame( [], $this->options_store[ OptionsInterface::YOUTUBE_EXPORT_FILES ] );
		$this->assertSame( [], $this->options_store[ OptionsInterface::YOUTUBE_ORDER_IDS_CACHE ] );
	}

	public function test_handle_complete_without_files_clears_date_and_uploads_nothing() {
		$other_date = '2026-01-06';

		$this->options->method( 'get' )->willReturnMap(
			[
				[ OptionsInterface::YOUTUBE_EXPORT_FILES, [], [] ],
				[
					OptionsInterface::YOUTUBE_ORDER_IDS_CACHE,
					[],
					[
						self::TEST_DATE => [ 100, 101 ],
						$other_date     => [ 102 ],
					],
				],
			]
		);

		$this->connection->expects( $this->never() )->method( 'upload_reports' );

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, [ $other_date => [ 102 ] ] );

		$method = new \ReflectionMethod( CreateMerchantReportedConversionReport::class, 'handle_complete' );
		$method->setAccessible( true );
		$method->invoke( $this->job, 1 );
	}
}
