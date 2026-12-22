<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits\MPNMigrationCopy;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Class MigrateMPN
 *
 * Schedules MPN migration for all the products in the store.
 * Copies the MPN stored by Google for WooCommerce into the WooCommerce core MPN field
 * when the core field is empty. The Google for WooCommerce value is left in place.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Jobs
 * @since 3.14.0
 */
class MigrateMPN extends AbstractBatchedActionSchedulerJob implements OptionsAwareInterface {
	use OptionsAwareTrait;
	use MPNMigrationCopy;

	public const MPN_MIGRATION_COMPLETED   = 'completed';
	public const MPN_MIGRATION_STARTED     = 'started';
	public const MPN_MIGRATION_READY       = 'ready';
	public const MPN_MIGRATION_UNAVAILABLE = 'unavailable';

	/**
	 * The product statuses the migration covers: every status except trash and auto-draft.
	 */
	public const PRODUCT_STATUSES = [ 'publish', 'draft', 'pending', 'private', 'future' ];

	/**
	 * @var ProductRepository
	 */
	protected $product_repository;

	/**
	 * @var AttributeManager
	 */
	protected $attribute_manager;

	/**
	 * MigrateMPN constructor.
	 *
	 * @param ActionSchedulerInterface  $action_scheduler
	 * @param ActionSchedulerJobMonitor $monitor
	 * @param ProductRepository         $product_repository
	 * @param AttributeManager          $attribute_manager
	 */
	public function __construct( ActionSchedulerInterface $action_scheduler, ActionSchedulerJobMonitor $monitor, ProductRepository $product_repository, AttributeManager $attribute_manager ) {
		parent::__construct( $action_scheduler, $monitor );
		$this->product_repository = $product_repository;
		$this->attribute_manager  = $attribute_manager;
	}

	/**
	 * Get the name of the job.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'migrate_mpn';
	}

	/**
	 * Can the job be scheduled.
	 *
	 * @param array|null $args
	 *
	 * @return bool Returns true if the job can be scheduled.
	 */
	public function can_schedule( $args = [] ): bool {
		return ! parent::is_running( $args ) && $this->is_mpn_available_in_core();
	}

	/**
	 * Process batch items.
	 *
	 * @param int[] $items A single batch of WooCommerce product IDs from the get_batch() method.
	 */
	protected function process_items( array $items ) {
		// A batch queued before WooCommerce was rolled back to a version without the core MPN field.
		// Its products are skipped, so offer the migration again once WooCommerce has the field.
		if ( ! $this->is_mpn_available_in_core() ) {
			$this->options->update( OptionsInterface::MPN_MIGRATION_STATUS, self::MPN_MIGRATION_READY );
			return;
		}

		foreach ( $this->find_mpn_migration_products( $items ) as $product ) {
			$this->migrate_product_mpn( $product );
		}
	}

	/**
	 * Tweak schedule function for adding a start flag.
	 *
	 * @param array $args
	 */
	public function schedule( array $args = [] ) {
		$this->options->update( OptionsInterface::MPN_MIGRATION_STATUS, self::MPN_MIGRATION_STARTED );
		parent::schedule( $args );
	}

	/**
	 * To run when the job is completed.
	 *
	 * @param int $final_batch_number
	 */
	public function handle_complete( int $final_batch_number ) {
		// Products were skipped while WooCommerce had no core MPN field, so the migration isn't complete.
		if ( ! $this->is_mpn_available_in_core() || self::MPN_MIGRATION_READY === $this->options->get( OptionsInterface::MPN_MIGRATION_STATUS ) ) {
			$this->options->update( OptionsInterface::MPN_MIGRATION_STATUS, self::MPN_MIGRATION_READY );
			return;
		}

		$this->options->update( OptionsInterface::MPN_MIGRATION_STATUS, self::MPN_MIGRATION_COMPLETED );
	}

	/**
	 * Get a single batch of items.
	 *
	 * If no items are returned the job will stop.
	 *
	 * @param int $batch_number The batch number increments for each new batch in the job cycle.
	 *
	 * @return array
	 *
	 * @throws Exception If an error occurs. The exception will be logged by ActionScheduler.
	 */
	protected function get_batch( int $batch_number ): array {
		// End the job while WooCommerce has no core MPN field; handle_complete() offers it again.
		if ( ! $this->is_mpn_available_in_core() ) {
			return [];
		}

		return $this->get_mpn_migration_product_ids( $this->get_batch_size(), $this->get_query_offset( $batch_number ) );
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
	 * Debug info in the logs.
	 *
	 * @param string $message
	 *
	 * @return void
	 */
	protected function debug( string $message ): void {
		do_action(
			'woocommerce_gla_debug_message',
			$message,
			__METHOD__
		);
	}
}
