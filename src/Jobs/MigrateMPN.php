<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits\MPNMigrationUtilities;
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
 * @since x.x.x
 */
class MigrateMPN extends AbstractBatchedActionSchedulerJob implements OptionsAwareInterface {
	use OptionsAwareTrait;
	use MPNMigrationUtilities;

	public const MPN_MIGRATION_COMPLETED   = 'completed';
	public const MPN_MIGRATION_STARTED     = 'started';
	public const MPN_MIGRATION_READY       = 'ready';
	public const MPN_MIGRATION_UNAVAILABLE = 'unavailable';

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
		if ( ! $this->is_mpn_available_in_core() ) {
			return;
		}

		// update the product core MPN using G4W MPN
		$products = $this->product_repository->find_by_ids( $items );
		foreach ( $products as $product ) {
			// process variations
			if ( $product instanceof \WC_Product_Variable ) {
				$variations = $product->get_children();
				$this->process_items( $variations );
				continue;
			}

			if ( '' !== trim( (string) $product->get_mpn() ) ) {
				$this->debug( $this->error_mpn_already_set( $product ) );
				continue;
			}

			$mpn          = $this->get_mpn( $product );
			$skip_message = $this->get_mpn_skip_message( $product, $mpn );
			if ( null !== $skip_message ) {
				$this->debug( $skip_message );
				continue;
			}

			$mpn = $this->prepare_mpn( $mpn );

			try {
				$product->set_mpn( $mpn );
				$product->save();
				$this->debug( $this->successful_migrated_mpn( $product, $mpn ) );
			} catch ( Exception $e ) {
				$this->debug( $this->error_mpn_not_saved( $product, $mpn, $e ) );
			}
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
		return $this->product_repository->find_all_product_ids( $this->get_batch_size(), $this->get_query_offset( $batch_number ) );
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
