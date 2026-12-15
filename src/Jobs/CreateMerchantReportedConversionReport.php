<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Exports\RowBuilder\OrderItemRowBuilder;
use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Exports\Writer\CsvExportWriter;
use Automattic\WooCommerce\GoogleListingsAndAds\API\YouTube\Connection;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\AbstractBatchedActionSchedulerJob;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use WC_Abstract_Order;
use WC_DateTime;
use WC_Order;
use WC_Order_Refund;

defined( 'ABSPATH' ) || exit;

/**
 * Class CreateMerchantReportedConversionReport
 *
 * Create a cache of Order IDs for a specific day that have a YouTube attribution source.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Jobs
 * @since 2.2.0
 */
class CreateMerchantReportedConversionReport extends AbstractBatchedActionSchedulerJob implements OptionsAwareInterface {
	use OptionsAwareTrait;

	/**
	 * Maximum file size in bytes (10MB).
	 */
	protected const MAX_FILE_SIZE = 10485760;

	/**
	 * File size threshold to trigger new file creation (~9.5MB safety margin).
	 */
	protected const FILE_SIZE_THRESHOLD = 9961472;

	/**
	 * @var OrderItemRowBuilder
	 */
	protected $row_builder;

	/**
	 * @var CsvExportWriter
	 */
	protected $writer;

	/**
	 * @var Connection
	 */
	protected $connection;

	/**
	 * CreateMerchantReportedConversionReport constructor.
	 *
	 * @param ActionSchedulerInterface  $action_scheduler
	 * @param ActionSchedulerJobMonitor $monitor
	 * @param OrderItemRowBuilder       $row_builder
	 * @param CsvExportWriter           $writer
	 * @param Connection                $connection
	 */
	public function __construct( ActionSchedulerInterface $action_scheduler, ActionSchedulerJobMonitor $monitor, OrderItemRowBuilder $row_builder, CsvExportWriter $writer, Connection $connection ) {
		parent::__construct( $action_scheduler, $monitor );
		$this->row_builder = $row_builder;
		$this->writer      = $writer;
		$this->connection  = $connection;
	}

	/**
	 * Get the name of the job.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'create_youtube_merchant_reported_conversions_report';
	}

	/**
	 * Get job batch size.
	 *
	 * @return int
	 */
	protected function get_batch_size(): int {
		/**
		 * Filters the batch size for the job.
		 *
		 * @param string Job's name
		 */
		return apply_filters( 'woocommerce_gla_batched_job_size', 100, $this->get_name() );
	}

	/**
	 * Get the date to create a report for.
	 *
	 * @return string
	 */
	protected function get_date(): string {
		/**
		 * Filters the YouTube orders query date value.
		 *
		 * @param string Date string formatted YYYY-MM-DD
		 */
		return apply_filters( 'woocommerce_gla_youtube_order_ids_job_date', gmdate( 'Y-m-d', strtotime( '-1 day' ) ) );
	}

	/**
	 * Get the date of the report being built, if the job has a batch pending or running.
	 *
	 * Passing null args matches the job's actions whatever their arguments.
	 *
	 * @since 3.11.0
	 *
	 * @return string|null Date formatted YYYY-MM-DD, or null when the job is idle.
	 */
	public function get_in_progress_date(): ?string {
		$in_progress = $this->action_scheduler->has_scheduled_action( $this->get_create_batch_hook(), null )
			|| $this->action_scheduler->has_scheduled_action( $this->get_process_item_hook(), null );

		return $in_progress ? $this->get_date() : null;
	}

	/**
	 * Get a single batch of items.
	 *
	 * If no items are returned the job will stop.
	 *
	 * @param int $batch_number The batch number increments for each new batch in the job cycle.
	 *
	 * @return int[]
	 */
	public function get_batch( int $batch_number ): array {
		// Get the order IDs from the Options.
		$youtube_cache = $this->options->get( OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, [] );
		$date          = $this->get_date();

		// Return empty array if cache doesn't exist for this date.
		if ( ! isset( $youtube_cache[ $date ] ) || ! is_array( $youtube_cache[ $date ] ) ) {
			return [];
		}

		// Return the current batch to process.
		return array_slice( $youtube_cache[ $date ], $this->get_query_offset( $batch_number ), $this->get_batch_size() );
	}

	/**
	 * Process batch items.
	 *
	 * Handles file state persistence across batches and creates new files
	 * when the size threshold is exceeded.
	 *
	 * @param int[] $items A single batch of WooCommerce Order IDs from the get_batch() method.
	 *
	 * @throws \Exception If an error occurs during CSV creation or writing.
	 */
	protected function process_items( array $items ) {
		$date = $this->get_date();

		try {
			$order_ids = $this->get_reportable_order_ids( $items );

			// Nothing to write for this batch, so don't create a file or touch the export state.
			if ( empty( $order_ids ) ) {
				return;
			}

			// Get or initialise file state.
			$export_state = $this->options->get( OptionsInterface::YOUTUBE_EXPORT_FILES, [] );
			if ( ! isset( $export_state[ $date ] ) ) {
				$export_state[ $date ] = [
					'files'        => [],
					'current_file' => '',
					'current_part' => 0,
					'paid_only'    => true,
				];
			}

			// Store every file for this date in the same unguessable subfolder.
			// Saved before any file is moved, so a retry after a failed move reuses it.
			if ( empty( $export_state[ $date ]['subfolder'] ) ) {
				$export_state[ $date ]['subfolder'] = bin2hex( random_bytes( 16 ) );

				$this->options->update( OptionsInterface::YOUTUBE_EXPORT_FILES, $export_state );
			}

			$subfolder = $export_state[ $date ]['subfolder'];

			// Move files of a report started before subfolders were used.
			$moved_files = [];
			foreach ( $export_state[ $date ]['files'] as $file_path ) {
				if ( basename( dirname( $file_path ) ) !== $subfolder ) {
					$moved_files[ $file_path ] = $this->writer->move_file( $file_path, $subfolder );
				}
			}

			if ( ! empty( $moved_files ) ) {
				$current_file = $export_state[ $date ]['current_file'];

				$export_state[ $date ]['files'] = array_map(
					function ( $file_path ) use ( $moved_files ) {
						return $moved_files[ $file_path ] ?? $file_path;
					},
					$export_state[ $date ]['files']
				);

				$export_state[ $date ]['current_file'] = $moved_files[ $current_file ] ?? $current_file;

				$this->options->update( OptionsInterface::YOUTUBE_EXPORT_FILES, $export_state );
			}

			// Create first file if needed.
			if ( empty( $export_state[ $date ]['current_file'] ) ) {
				$filename  = 'youtube-merchant-conversion-report-' . $date;
				$file_path = $this->writer->create_file( $filename, $subfolder );

				$export_state[ $date ]['current_file'] = $file_path;
				$export_state[ $date ]['files'][]      = $file_path;

				$this->options->update( OptionsInterface::YOUTUBE_EXPORT_FILES, $export_state );
			}

			foreach ( $order_ids as $order_id ) {
				$order = wc_get_order( $order_id );

				if ( ! $order ) {
					continue;
				}

				// Check file size before processing this order.
				$current_file = $export_state[ $date ]['current_file'];
				$file_size    = $this->writer->get_file_size( $current_file );

				if ( $file_size >= self::FILE_SIZE_THRESHOLD ) {
					// Create new file with part suffix.
					++$export_state[ $date ]['current_part'];
					$part     = $export_state[ $date ]['current_part'];
					$filename = 'youtube-merchant-conversion-report-' . $date . '-' . $part;

					$file_path = $this->writer->create_file( $filename, $subfolder );

					$export_state[ $date ]['current_file'] = $file_path;
					$export_state[ $date ]['files'][]      = $file_path;

					$this->options->update( OptionsInterface::YOUTUBE_EXPORT_FILES, $export_state );
				}

				// Get items from the order.
				$line_items = $order->get_items();

				foreach ( $line_items as $line_item ) {
					$row = $this->row_builder->build_row( $line_item );

					if ( is_array( $row ) ) {
						$this->writer->append_row( $export_state[ $date ]['current_file'], $row );
					}
				}
			}
		} catch ( \Exception $e ) {
			// Log error to WooCommerce logs before re-throwing.
			do_action(
				'woocommerce_gla_error',
				sprintf(
					'YouTube merchant conversion report generation failed for %s: %s',
					$date,
					$e->getMessage()
				),
				__METHOD__
			);

			// Re-throw so Action Scheduler marks the job as failed.
			throw $e;
		}
	}

	/**
	 * Get the IDs of the orders and refunds of a batch that may be reported.
	 *
	 * Only IDs are kept, so a batch doesn't hold every loaded order in memory while its rows are written.
	 *
	 * @since 3.13.0
	 *
	 * @param int[] $items WooCommerce order and refund IDs.
	 *
	 * @return int[]
	 */
	protected function get_reportable_order_ids( array $items ): array {
		$order_ids = [];

		foreach ( $items as $order_id ) {
			$order = wc_get_order( $order_id );

			if ( $order && $this->is_reportable_order( $order ) ) {
				$order_ids[] = (int) $order_id;
			}
		}

		return $order_ids;
	}

	/**
	 * Whether an order or refund may be reported as a conversion.
	 *
	 * A purchase is reported only when it is attributed to YouTube and its payment has been
	 * recorded. A refund is reported only when its parent order is. Order IDs cached by earlier
	 * plugin versions can include unpaid orders, and the order query can match the attribution
	 * source loosely, so both are checked again when the report is built.
	 *
	 * @since 3.13.0
	 *
	 * @param WC_Abstract_Order $order Order or refund.
	 *
	 * @return bool
	 */
	protected function is_reportable_order( WC_Abstract_Order $order ): bool {
		if ( $order instanceof WC_Order_Refund ) {
			$order = wc_get_order( $order->get_parent_id() );
		}

		if ( ! $order instanceof WC_Order || 'youtube' !== $order->get_meta( '_wc_order_attribution_utm_source' ) ) {
			return false;
		}

		// The edit context reads the stored value, which display filters can't change.
		return $order->get_date_paid( 'edit' ) instanceof WC_DateTime;
	}

	/**
	 * Rebuild the files of a report that an earlier plugin version started.
	 *
	 * Those files can hold rows for orders that were never paid, so they are deleted and the
	 * date's cached order IDs are written again, keeping only the orders that may be reported.
	 * The new files go in a new subfolder, so a file that couldn't be deleted is never written
	 * to or uploaded again. The date is marked as rebuilt only once every cached ID has been
	 * processed, so a rebuild that fails partway starts over on the next attempt.
	 *
	 * @since 3.13.0
	 *
	 * @param string $date Date formatted YYYY-MM-DD.
	 */
	protected function rebuild_report( string $date ): void {
		$export_state = $this->options->get( OptionsInterface::YOUTUBE_EXPORT_FILES, [] );
		$state        = $export_state[ $date ] ?? [];

		foreach ( $state['files'] ?? [] as $file_path ) {
			$this->writer->delete_file( $file_path );
		}

		if ( ! empty( $state['subfolder'] ) ) {
			$this->writer->delete_directory( $state['subfolder'] );
		}

		// Without a subfolder, the first processed batch creates a new one.
		$export_state[ $date ] = [
			'files'        => [],
			'current_file' => '',
			'current_part' => 0,
			'rebuilding'   => true,
		];

		$this->options->update( OptionsInterface::YOUTUBE_EXPORT_FILES, $export_state );

		$youtube_cache = $this->options->get( OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, [] );
		$order_ids     = isset( $youtube_cache[ $date ] ) && is_array( $youtube_cache[ $date ] ) ? $youtube_cache[ $date ] : [];

		foreach ( array_chunk( $order_ids, max( 1, $this->get_batch_size() ) ) as $batch ) {
			$this->process_items( $batch );
		}

		$export_state = $this->options->get( OptionsInterface::YOUTUBE_EXPORT_FILES, [] );
		unset( $export_state[ $date ]['rebuilding'] );
		$export_state[ $date ]['paid_only'] = true;

		$this->options->update( OptionsInterface::YOUTUBE_EXPORT_FILES, $export_state );
	}

	/**
	 * Called when the job is completed.
	 *
	 * Uploads generated CSV files to the WCS endpoint, then cleans up
	 * local files and cached data on success.
	 *
	 * @param int $final_batch_number The final batch number when the job was completed.
	 *                                If equal to 1 then no items were processed by the job.
	 */
	protected function handle_complete( int $final_batch_number ) {
		$date = $this->get_date();

		// Get file state.
		$export_state = $this->options->get( OptionsInterface::YOUTUBE_EXPORT_FILES, [] );

		// Files an earlier plugin version wrote may hold unpaid orders, so build them again first.
		// A rebuild that didn't finish is started over.
		$state = $export_state[ $date ] ?? [];
		if ( empty( $state['paid_only'] ) && ( ! empty( $state['files'] ) || ! empty( $state['rebuilding'] ) ) ) {
			$this->rebuild_report( $date );

			$export_state = $this->options->get( OptionsInterface::YOUTUBE_EXPORT_FILES, [] );
		}

		if ( empty( $export_state[ $date ]['files'] ) ) {
			// No order of this date could be reported, so there is nothing to upload.
			$this->clear_date( $date );
			return;
		}

		$file_paths = $export_state[ $date ]['files'];

		// Upload files to WCS endpoint.
		$results = $this->connection->upload_reports( $file_paths, $date );

		if ( ! $results['success'] ) {
			// Log upload errors but don't delete files (keep for debugging).
			do_action(
				'woocommerce_gla_error',
				sprintf(
					'Conversion report upload failed: %s',
					implode( '; ', $results['errors'] )
				),
				__METHOD__
			);
			return;
		}

		// Delete CSV files.
		if ( apply_filters( 'woocommerce_gla_youtube_orders_csv_delete_on_complete', true ) ) {
			foreach ( $file_paths as $file_path ) {
				$this->writer->delete_file( $file_path );
			}

			if ( ! empty( $export_state[ $date ]['subfolder'] ) ) {
				$this->writer->delete_directory( $export_state[ $date ]['subfolder'] );
			}
		}

		$this->clear_date( $date );
	}

	/**
	 * Remove the file state and the order IDs cache of a date.
	 *
	 * @since 3.13.0
	 *
	 * @param string $date Date formatted YYYY-MM-DD.
	 */
	protected function clear_date( string $date ): void {
		$export_state = $this->options->get( OptionsInterface::YOUTUBE_EXPORT_FILES, [] );
		if ( isset( $export_state[ $date ] ) ) {
			unset( $export_state[ $date ] );
			$this->options->update( OptionsInterface::YOUTUBE_EXPORT_FILES, $export_state );
		}

		$youtube_cache = $this->options->get( OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, [] );
		if ( isset( $youtube_cache[ $date ] ) ) {
			unset( $youtube_cache[ $date ] );
			$this->options->update( OptionsInterface::YOUTUBE_ORDER_IDS_CACHE, $youtube_cache );
		}
	}

	/**
	 * Get the name of an action hook to attach the job's start method to.
	 *
	 * @return StartHook
	 */
	public function get_start_hook(): StartHook {
		return new StartHook( "{$this->get_hook_base_name()}start" );
	}
}
