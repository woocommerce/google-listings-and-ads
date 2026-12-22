<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Utility;

use Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits\MPNMigrationCopy;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Conditional;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Registerable;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\MigrateMPN;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Class WPCLIMigrationMPN
 * Creates a set of utility commands in WP CLI for MPN Migration
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Utility
 *
 * @since 3.14.0
 */
class WPCLIMigrationMPN implements Service, Registerable, Conditional {
	use MPNMigrationCopy;

	/** @var AttributeManager  */
	public AttributeManager $attribute_manager;

	/** @var ProductRepository  */
	public ProductRepository $product_repository;

	/** @var int The number of products whose MPN couldn't be saved in the current run. */
	private int $failed_count = 0;

	/**
	 * Constructor
	 *
	 * @param ProductRepository $product_repository
	 * @param AttributeManager  $attribute_manager
	 */
	public function __construct( ProductRepository $product_repository, AttributeManager $attribute_manager ) {
		$this->product_repository = $product_repository;
		$this->attribute_manager  = $attribute_manager;
	}

	/**
	 * Register service and initialize hooks.
	 */
	public function register(): void {
		WP_CLI::add_hook( 'after_wp_load', [ $this, 'register_commands' ] );
	}

	/**
	 * Register the commands
	 */
	public function register_commands(): void {
		WP_CLI::add_command( 'wc g4wc mpn-migration start', [ $this, 'mpn_migration_start' ] );
	}

	/**
	 * Starts the MPN migration in batches
	 */
	public function mpn_migration_start(): void {
		if ( ! $this->is_mpn_available_in_core() ) {
			WP_CLI::warning( __( 'This WooCommerce version has no MPN field. Update to WooCommerce 11.4 or later to copy MPNs.', 'google-listings-and-ads' ) );
			return;
		}

		$this->failed_count = 0;

		$batch_size   = $this->get_batch_size();
		$num_products = $this->get_total_products_count();
		WP_CLI::log( sprintf( 'Starting MPN migration for %s products in the store.', $num_products ) );
		$progress     = WP_CLI\Utils\make_progress_bar( 'MPN Migration', $num_products / $batch_size );
		$processed    = 0;
		$batch_number = 1;
		$start_time   = microtime( true );

		// First batch
		$items      = $this->get_items( $batch_number );
		$processed += $this->process_items( $items );
		$progress->tick();

		// Next batches
		while ( ! empty( $items ) ) {
			++$batch_number;
			$items      = $this->get_items( $batch_number );
			$processed += $this->process_items( $items );
			$progress->tick();
		}

		$progress->finish();
		$total_time = microtime( true ) - $start_time;

		// Keep the status while a background migration still has batches to run, so its notice stays,
		// and after a failed save, so the migration is still offered for the MPNs that weren't copied.
		$status = $this->options()->get( OptionsInterface::MPN_MIGRATION_STATUS );
		if ( 0 === $this->failed_count && MigrateMPN::MPN_MIGRATION_STARTED !== $status ) {
			$this->options()->update( OptionsInterface::MPN_MIGRATION_STATUS, MigrateMPN::MPN_MIGRATION_COMPLETED );
		}

		// Issue a warning if nothing is migrated.
		if ( ! $processed ) {
			WP_CLI::warning( __( 'No MPNs were copied.', 'google-listings-and-ads' ) );
			return;
		}

		WP_CLI::success(
			sprintf(
			/* Translators: %1$d is the number of migrated MPNs and %2$d is the execution time in seconds. */
				_n(
					'%1$d MPN was migrated in %2$d seconds.',
					'%1$d MPNs were migrated in %2$d seconds.',
					$processed,
					'google-listings-and-ads'
				),
				$processed,
				$total_time
			)
		);
	}

	/**
	 * Get total of products in the store to be migrated.
	 *
	 * @return int The total number of products.
	 */
	private function get_total_products_count(): int {
		$args = [
			'status' => MigrateMPN::PRODUCT_STATUSES,
			'return' => 'ids',
			'type'   => [ 'simple', 'variation' ],
		];

		return count( $this->product_repository->find_ids( $args ) );
	}


	/**
	 * Get the items for the current batch
	 *
	 * @param int $batch_number
	 * @return int[] Array of WooCommerce product IDs
	 */
	private function get_items( int $batch_number ): array {
		return $this->get_mpn_migration_product_ids( $this->get_batch_size(), $this->get_query_offset( $batch_number ) );
	}

	/**
	 * Get the query offset based on a given batch number and the specified batch size.
	 *
	 * @param int $batch_number
	 *
	 * @return int
	 */
	protected function get_query_offset( int $batch_number ): int {
		return $this->get_batch_size() * ( $batch_number - 1 );
	}

	/**
	 * Get the batch size. By default, 100.
	 *
	 * @return int The batch size.
	 */
	private function get_batch_size(): int {
		$batch_size = (int) apply_filters( 'woocommerce_gla_batched_cli_size', 100 );

		return $batch_size > 0 ? $batch_size : 100;
	}

	/**
	 * Process batch items.
	 *
	 * @param int[] $items A single batch of WooCommerce product IDs from the get_batch() method.
	 * @return int The number of items processed.
	 */
	protected function process_items( array $items ): int {
		$processed = 0;
		foreach ( $this->find_mpn_migration_products( $items ) as $product ) {
			$processed += $this->migrate_product_mpn( $product );
		}

		return $processed;
	}

	/**
	 * Check if this Service is needed.
	 *
	 * @see https://make.wordpress.org/cli/handbook/guides/commands-cookbook/#include-in-a-plugin-or-theme
	 * @return bool
	 */
	public static function is_needed(): bool {
		return defined( 'WP_CLI' ) && WP_CLI;
	}

	/**
	 * @return ProductRepository
	 */
	protected function get_product_repository(): ProductRepository {
		return $this->product_repository;
	}

	/**
	 * @return AttributeManager
	 */
	protected function get_attribute_manager(): AttributeManager {
		return $this->attribute_manager;
	}

	/**
	 * Add some info in the debug console.
	 * Add --debug to see these logs in WP CLI
	 *
	 * @param string $message
	 * @return void
	 */
	protected function debug( string $message ): void {
		WP_CLI::debug( $message );
	}

	/**
	 * Add some info in the error console.
	 *
	 * @param string $message
	 * @return void
	 */
	protected function report_mpn_not_saved( string $message ): void {
		++$this->failed_count;
		$this->error( $message );
	}

	/**
	 * Add some info in the error console.
	 *
	 * @param string $message
	 * @return void
	 */
	protected function error( string $message ): void {
		WP_CLI::error( $message, false );
	}
}
