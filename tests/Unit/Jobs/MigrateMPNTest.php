<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionScheduler;
use Automattic\WooCommerce\GoogleListingsAndAds\Integration\YoastWooCommerceSeo;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ActionSchedulerJobMonitor;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\MigrateMPN;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\MPN;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Product;
use WC_Product;

/**
 * Class MigrateMPNTest
 *
 * @see MigrateMPN
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs
 */
class MigrateMPNTest extends UnitTest {

	/** @var MockObject|ActionScheduler $action_scheduler */
	protected $action_scheduler;

	/** @var MockObject|ActionSchedulerJobMonitor $monitor */
	protected $monitor;

	/** @var AttributeManager $attribute_manager */
	protected $attribute_manager;

	/** @var MockObject|ProductRepository $product_repository */
	protected $product_repository;

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var MigrateMPN $job */
	protected $job;

	/** @var string[] $debug_messages */
	protected $debug_messages = [];

	protected const JOB_NAME          = 'migrate_mpn';
	protected const CREATE_BATCH_HOOK = 'gla/jobs/' . self::JOB_NAME . '/create_batch';
	protected const PROCESS_ITEM_HOOK = 'gla/jobs/' . self::JOB_NAME . '/process_item';

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->action_scheduler   = $this->createMock( ActionScheduler::class );
		$this->options            = $this->createMock( OptionsInterface::class );
		$this->monitor            = $this->createMock( ActionSchedulerJobMonitor::class );
		$this->product_repository = $this->createMock( ProductRepository::class );
		$this->product_repository->method( 'find_by_ids' )->willReturnCallback(
			function ( array $ids ) {
				return array_values( array_filter( array_map( 'wc_get_product', $ids ) ) );
			}
		);

		$this->create_job( new AttributeManager() );

		add_action(
			'woocommerce_gla_debug_message',
			function ( $message ) {
				$this->debug_messages[] = $message;
			}
		);
	}

	public function test_schedule_updates_status_to_started() {
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::MPN_MIGRATION_STATUS, MigrateMPN::MPN_MIGRATION_STARTED );
		$this->job->schedule();
	}

	public function test_completed_job_updates_status_to_completed() {
		$this->product_repository->method( 'find_ids' )->willReturn( [] );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::MPN_MIGRATION_STATUS, MigrateMPN::MPN_MIGRATION_COMPLETED );

		do_action( self::CREATE_BATCH_HOOK, 2 );
	}

	public function test_can_schedule_only_with_core_mpn() {
		$this->action_scheduler->method( 'has_scheduled_action' )->willReturn( false );

		$this->assertSame( method_exists( WC_Product::class, 'get_mpn' ), $this->job->can_schedule( [ 1 ] ) );
	}

	public function test_can_not_schedule_while_running() {
		$this->action_scheduler->method( 'has_scheduled_action' )->willReturn( true );

		$this->assertFalse( $this->job->can_schedule( [ 1 ] ) );
	}

	public function test_single_batch() {
		$this->skip_without_core_mpn();
		$batch = [ 1, 2, 3 ];

		$this->product_repository->expects( $this->once() )
			->method( 'find_ids' )
			->with(
				$this->callback(
					function ( array $args ) {
						// Every product that isn't trashed, in a stable order.
						return [ 'publish', 'draft', 'pending', 'private', 'future' ] === $args['status']
							&& 'any' === $args['type']
							&& 'ID' === $args['orderby'];
					}
				)
			)
			->willReturn( $batch );

		$this->action_scheduler->expects( $this->exactly( 3 ) )
			->method( 'has_scheduled_action' )->willReturn( false );

		$this->action_scheduler->expects( $this->exactly( 3 ) )
			->method( 'schedule_immediate' )
			->withConsecutive(
				[ self::CREATE_BATCH_HOOK, [ 1 ] ],
				[ self::PROCESS_ITEM_HOOK, [ $batch ] ]
			);

		$this->job->schedule();

		do_action( self::CREATE_BATCH_HOOK, 1 );
	}

	public function test_process_items_copies_the_mpn_into_core() {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'XYZ' );

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$saved = wc_get_product( $product->get_id() );
		$this->assertSame( 'XYZ', $saved->get_mpn() );
		// The Google for WooCommerce value stays in place.
		$this->assertSame( 'XYZ', $saved->get_meta( '_wc_gla_mpn' ) );
	}

	public function test_process_items_migrates_when_core_mpn_is_only_whitespace() {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'XYZ' );
		$product->set_mpn( '   ' );
		$product->save();

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'XYZ', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_trims_the_mpn() {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'XYZ' );
		add_filter(
			'woocommerce_gla_mpn_migration_value',
			function () {
				return '  XYZ-1 ';
			}
		);

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'XYZ-1', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_skips_a_product_with_a_core_mpn() {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'XYZ' );
		$product->set_mpn( 'ABC-1' );
		$product->save();

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'ABC-1', wc_get_product( $product->get_id() )->get_mpn() );
		$this->assertStringContainsString( 'MPN was found in Product Inventory tab', implode( "\n", $this->debug_messages ) );
	}

	public function test_process_items_skips_a_product_without_an_mpn() {
		$this->skip_without_core_mpn();
		$product = WC_Helper_Product::create_simple_product();

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( '', wc_get_product( $product->get_id() )->get_mpn() );
		$this->assertStringContainsString( 'No MPN was found', implode( "\n", $this->debug_messages ) );
	}

	public function test_process_items_uses_the_filtered_value() {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'XYZ' );
		add_filter(
			'woocommerce_gla_mpn_migration_value',
			function ( $mpn, $filtered_product ) use ( $product ) {
				$this->assertSame( 'XYZ', $mpn );
				$this->assertSame( $product->get_id(), $filtered_product->get_id() );
				return 'FILT';
			},
			10,
			2
		);

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'FILT', wc_get_product( $product->get_id() )->get_mpn() );
	}

	/**
	 * @dataProvider invalid_filtered_value_provider
	 *
	 * @param mixed $value
	 */
	public function test_process_items_skips_an_invalid_filtered_value( $value ) {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'XYZ' );
		add_filter(
			'woocommerce_gla_mpn_migration_value',
			function () use ( $value ) {
				return $value;
			}
		);

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( '', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function invalid_filtered_value_provider(): array {
		return [
			'array'  => [ [ 'XYZ' ] ],
			'object' => [ new \stdClass() ],
			'true'   => [ true ],
			'null'   => [ null ],
			'empty'  => [ '   ' ],
		];
	}

	/**
	 * Picking "From Yoast WooCommerce SEO" stores a placeholder that only that plugin resolves.
	 *
	 * @dataProvider unresolved_yoast_value_provider
	 *
	 * @param string $value
	 */
	public function test_process_items_skips_an_unresolved_yoast_value( string $value ) {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( $value );

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( '', wc_get_product( $product->get_id() )->get_mpn() );
		$this->assertStringContainsString( 'Invalid MPN was found', implode( "\n", $this->debug_messages ) );
	}

	public function unresolved_yoast_value_provider(): array {
		return [
			'value option'      => [ 'yoast_seo' ],
			'attribute mapping' => [ 'yoast_seo:mpn' ],
		];
	}

	public function test_process_items_copies_a_draft_product() {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'XYZ' );
		$product->set_status( 'draft' );
		$product->save();

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'XYZ', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_loads_scheduled_products() {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'XYZ' );

		// WooCommerce leaves scheduled products out of a query without an explicit status.
		$this->product_repository = $this->createMock( ProductRepository::class );
		$this->product_repository->expects( $this->once() )
			->method( 'find_by_ids' )
			->with( [ $product->get_id() ], [ 'status' => [ 'publish', 'draft', 'pending', 'private', 'future' ] ] )
			->willReturn( [ $product ] );
		$this->create_job( $this->attribute_manager );

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'XYZ', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_ignores_filters_on_the_core_mpn() {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'LEGACY' );
		$product->set_mpn( 'EXISTING' );
		$product->save();
		add_filter( 'woocommerce_product_get_mpn', '__return_empty_string' );

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		remove_filter( 'woocommerce_product_get_mpn', '__return_empty_string' );
		$this->assertSame( 'EXISTING', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_keeps_a_core_mpn_saved_after_the_product_was_loaded() {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'LEGACY' );
		$stale   = wc_get_product( $product->get_id() );

		// The merchant saves a core MPN after the batch loaded the product.
		$fresh = wc_get_product( $product->get_id() );
		$fresh->set_mpn( 'NEW-EDIT' );
		$fresh->save();

		$this->product_repository = $this->createMock( ProductRepository::class );
		$this->product_repository->method( 'find_by_ids' )->willReturn( [ $stale ] );
		$this->create_job( $this->attribute_manager );

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'NEW-EDIT', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_skips_a_product_type_without_the_mpn_attribute() {
		$this->skip_without_core_mpn();
		$external = new \WC_Product_External();
		$external->set_name( 'External product' );
		$external->save();
		$external->update_meta_data( '_wc_gla_mpn', 'XYZ' );
		$external->save();

		$this->job->handle_process_items_action( [ $external->get_id() ] );

		$this->assertSame( '', wc_get_product( $external->get_id() )->get_mpn() );
		$this->assertStringContainsString( 'No MPN was found', implode( "\n", $this->debug_messages ) );
	}

	public function test_process_items_copies_a_literal_value_starting_with_the_yoast_key() {
		$this->skip_without_core_mpn();
		$product = $this->create_simple_product_with_mpn( 'yoast_seo-123' );

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'yoast_seo-123', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_copies_the_yoast_mpn_when_no_mpn_is_set() {
		$this->skip_without_core_mpn();
		( new YoastWooCommerceSeo() )->init();
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( 'wpseo_global_identifier_values', [ 'mpn' => 'Y-1' ] );
		$product->save();

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'Y-1', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_prefers_the_google_for_woocommerce_mpn_over_yoast() {
		$this->skip_without_core_mpn();
		( new YoastWooCommerceSeo() )->init();
		$product = $this->create_simple_product_with_mpn( 'G4W-1' );
		$product->update_meta_data( 'wpseo_global_identifier_values', [ 'mpn' => 'Y-1' ] );
		$product->save();

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'G4W-1', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_copies_the_mpn_from_a_yoast_mapping_source_value() {
		$this->skip_without_core_mpn();
		( new YoastWooCommerceSeo() )->init();
		$product = $this->create_simple_product_with_mpn( 'yoast_seo:mpn' );
		$product->update_meta_data( 'wpseo_global_identifier_values', [ 'mpn' => 'Y-1' ] );
		$product->save();

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'Y-1', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_copies_the_mpn_from_yoast() {
		$this->skip_without_core_mpn();
		( new YoastWooCommerceSeo() )->init();
		$product = $this->create_simple_product_with_mpn( 'yoast_seo' );
		$product->update_meta_data( 'wpseo_global_identifier_values', [ 'mpn' => 'Y-1' ] );
		$product->save();

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( 'Y-1', wc_get_product( $product->get_id() )->get_mpn() );
	}

	public function test_process_items_migrates_variations_only() {
		$this->skip_without_core_mpn();
		$variable                         = WC_Helper_Product::create_variation_product();
		[ $with_mpn_id, $without_mpn_id ] = $variable->get_children();
		$this->attribute_manager->update( wc_get_product( $with_mpn_id ), new MPN( 'VAR-1' ) );

		$this->job->handle_process_items_action( [ $variable->get_id() ] );

		$this->assertSame( 'VAR-1', wc_get_product( $with_mpn_id )->get_mpn() );
		$this->assertSame( '', wc_get_product( $without_mpn_id )->get_mpn() );
		$this->assertSame( '', get_post_meta( $variable->get_id(), '_mpn', true ) );
	}

	public function test_process_items_migrates_the_parent_mpn_into_variations() {
		$this->skip_without_core_mpn();
		// The parent can only hold an MPN when a site makes the attribute available for variable products.
		add_filter(
			'woocommerce_gla_attribute_applicable_product_types_mpn',
			function ( array $types ) {
				$types[] = 'variable';
				return $types;
			}
		);
		$this->create_job( new AttributeManager() );

		$variable = WC_Helper_Product::create_variation_product();
		$this->attribute_manager->update( $variable, new MPN( 'PAR' ) );
		$variation_ids = array_slice( $variable->get_children(), 0, 2 );

		$this->job->handle_process_items_action( [ $variable->get_id() ] );

		foreach ( $variation_ids as $variation_id ) {
			$this->assertSame( 'PAR', wc_get_product( $variation_id )->get_mpn() );
		}
		$this->assertSame( '', get_post_meta( $variable->get_id(), '_mpn', true ) );
		$this->assertSame( 'PAR', get_post_meta( $variable->get_id(), '_wc_gla_mpn', true ) );
	}

	public function test_process_items_prefers_the_variation_mpn_over_the_parent() {
		$this->skip_without_core_mpn();
		add_filter(
			'woocommerce_gla_attribute_applicable_product_types_mpn',
			function ( array $types ) {
				$types[] = 'variable';
				return $types;
			}
		);
		$this->create_job( new AttributeManager() );

		$variable = WC_Helper_Product::create_variation_product();
		$this->attribute_manager->update( $variable, new MPN( 'PAR' ) );
		$variation_id = $variable->get_children()[0];
		$this->attribute_manager->update( wc_get_product( $variation_id ), new MPN( 'VAR-1' ) );

		$this->job->handle_process_items_action( [ $variation_id ] );

		$this->assertSame( 'VAR-1', wc_get_product( $variation_id )->get_mpn() );
	}

	public function test_process_items_does_nothing_without_core_mpn() {
		if ( method_exists( WC_Product::class, 'get_mpn' ) ) {
			$this->markTestSkipped( 'Covers batches left over after WooCommerce is rolled back to a version without a core MPN field.' );
		}
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_wc_gla_mpn', 'XYZ' );
		$product->save();

		$this->job->handle_process_items_action( [ $product->get_id() ] );

		$this->assertSame( '', get_post_meta( $product->get_id(), '_mpn', true ) );
	}

	/**
	 * @param AttributeManager $attribute_manager
	 */
	private function create_job( AttributeManager $attribute_manager ): void {
		$this->attribute_manager = $attribute_manager;
		$this->job               = new MigrateMPN(
			$this->action_scheduler,
			$this->monitor,
			$this->product_repository,
			$this->attribute_manager
		);
		$this->job->set_options_object( $this->options );
		$this->job->init();
	}

	/**
	 * @param string $mpn The Google for WooCommerce MPN.
	 *
	 * @return WC_Product
	 */
	private function create_simple_product_with_mpn( string $mpn ): WC_Product {
		$product = WC_Helper_Product::create_simple_product();
		$this->attribute_manager->update( $product, new MPN( $mpn ) );

		return wc_get_product( $product->get_id() );
	}

	private function skip_without_core_mpn(): void {
		if ( ! method_exists( WC_Product::class, 'set_mpn' ) ) {
			$this->markTestSkipped( 'WooCommerce has no core MPN field before 11.4.' );
		}
	}
}
