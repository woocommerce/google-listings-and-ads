<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Product;

use Automattic\WooCommerce\GoogleListingsAndAds\DB\Query\AttributeMappingRulesQuery;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Table\AttributeMappingRulesTable;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\DeleteProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\ProcessQueuedProductUpdates;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\BatchProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductMetaHandler;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\SyncerHooks;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\WCProductAdapter;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\WCProductInputAdapter;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\ContainerAwareUnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\ProductTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Value\SyncStatus;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use stdClass;
use WC_Helper_Product;
use WC_Product;
use WC_Product_Simple;
use WC_Post_Data;

/**
 * Class SyncerHooksTest
 *
 * @group SyncerHooks
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Product
 */
class SyncerHooksTest extends ContainerAwareUnitTest {

	use ProductTrait;

	/*** @var MockObject|MerchantCenterService $merchant_center */
	protected $merchant_center;

	/** @var BatchProductHelper $batch_helper */
	protected $batch_helper;

	/** @var ProductHelper $product_helper */
	protected $product_helper;

	/** @var MockObject|JobRepository $job_repository */
	protected $job_repository;

	/** @var MockObject|UpdateProducts $update_products_job */
	protected $update_products_job;

	/** @var MockObject|DeleteProducts $delete_products_job */
	protected $delete_products_job;

	/** @var WC $wc */
	protected $wc;

	/** @var SyncerHooks $syncer_hooks */
	protected $syncer_hooks;

	/** @var MockObject|ProcessQueuedProductUpdates $queued_updates_job */
	protected $queued_updates_job;

	/** @var int $batch_size Batch size returned by the mocked update job. */
	protected $batch_size = 25;

	/** @var int $window Batch window returned by the mocked queued updates job. */
	protected $window = 0;

	/** @var bool Whether this class created the mapping table. */
	protected static $created_attribute_mapping_table = false;

	/**
	 * Create the mapping fixture outside individual test transactions.
	 *
	 * @param \WP_UnitTest_Factory $factory WordPress factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		global $wpdb;
		$table = new AttributeMappingRulesTable( new WP(), $wpdb );
		if ( ! $table->exists() ) {
			$table->install();
			self::$created_attribute_mapping_table = true;
		}
	}

	/**
	 * Remove only the table created by this test class.
	 */
	public static function wpTearDownAfterClass(): void {
		global $wpdb;
		if ( self::$created_attribute_mapping_table ) {
			( new AttributeMappingRulesTable( new WP(), $wpdb ) )->delete();
			self::$created_attribute_mapping_table = false;
		}
	}

	public function test_create_new_simple_product_schedules_update_job() {
		$this->set_mc_and_notifications();

		$this->update_products_job->expects( $this->once() )
			->method( 'schedule' );

		WC_Helper_Product::create_simple_product( true, [ 'status' => 'publish' ] );

		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_update_simple_product_schedules_update_job() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product( true, [ 'status' => 'draft' ] );

		$this->update_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ $product->get_id() ] ] ) );

		$product->set_status( 'publish' );
		$product->save();

		$this->syncer_hooks->schedule_queued_updates();
	}

	/**
	 * @dataProvider quantity_only_update_methods
	 * @param bool $use_stock_function Whether to use the direct stock helper.
	 */
	public function test_quantity_only_save_skips_update_job( bool $use_stock_function ) {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$this->update_products_job->expects( $this->never() )->method( 'schedule' );
		$this->queued_updates_job->expects( $this->never() )->method( 'queue' );

		$this->save_stock_quantity( $product, 49, $use_stock_function );
		$this->syncer_hooks->schedule_queued_updates();

		$reloaded = wc_get_product( $product->get_id() );
		$this->assertEquals( 49, $reloaded->get_stock_quantity() );
		$this->assertSame( 'instock', $reloaded->get_stock_status() );
		$this->assertSame( SyncStatus::SYNCED, $this->product_helper->get_sync_status( $reloaded ) );
	}

	public static function quantity_only_update_methods(): array {
		return [
			'CRUD setter'             => [ false ],
			'wc_update_product_stock' => [ true ],
		];
	}

	public function test_quantity_only_save_skips_delayed_queue() {
		$product      = $this->create_synced_stock_product();
		$this->window = 60;
		$this->set_mc_and_notifications();
		$this->update_products_job->expects( $this->never() )->method( 'schedule' );
		$this->queued_updates_job->expects( $this->never() )->method( 'queue' );

		wc_update_product_stock( $product, 1, 'decrease' );
		$this->syncer_hooks->schedule_queued_updates();

		$this->assertSame( SyncStatus::SYNCED, $this->product_helper->get_sync_status( wc_get_product( $product->get_id() ) ) );
	}

	/**
	 * @dataProvider quantity_only_update_methods
	 * @param bool $use_stock_function Whether to use the direct stock helper.
	 */
	public function test_quantity_only_save_with_availability_change_still_schedules( bool $use_stock_function ) {
		$product = $this->create_synced_stock_product( 1 );
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		$this->save_stock_quantity( $product, 0, $use_stock_function );
		$this->syncer_hooks->schedule_queued_updates();

		$this->assertSame( 'outofstock', wc_get_product( $product->get_id() )->get_stock_status() );
	}

	/**
	 * @dataProvider quantity_only_mapping_rules
	 * @param string $attribute Mapping destination.
	 * @param string $source Mapping source.
	 * @param bool   $use_stock_function Whether to use the direct stock helper.
	 */
	public function test_quantity_only_save_with_attribute_mapping_still_schedules( string $attribute, string $source, bool $use_stock_function ) {
		$product = $this->create_synced_stock_product();
		$rule    = [
			'attribute'               => $attribute,
			'source'                  => $source,
			'category_condition_type' => 'ALL',
			'categories'              => '',
		];
		$query   = $this->container->get( AttributeMappingRulesQuery::class );
		$this->assertSame( 1, $query->insert( $rule ) );
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		$this->save_stock_quantity( $product, 49, $use_stock_function );
		$this->syncer_hooks->schedule_queued_updates();

		$adapted          = new WCProductAdapter(
			[
				'wc_product'     => wc_get_product( $product->get_id() ),
				'mapping_rules'  => [ $rule ],
				'gla_attributes' => [],
				'targetCountry'  => 'US',
			]
		);
		$input_attributes = ( new WCProductInputAdapter( wc_get_product( $product->get_id() ), 'US', null, [], [], [ $rule ] ) )->get_product_input()->get_attributes();
		if ( 'multipack' === $attribute ) {
			$this->assertEquals( 49, $adapted->getMultipack() );
			$this->assertSame( '49', $input_attributes['multipack'] );
		} else {
			$this->assertSame( 'Example brand', $adapted->getBrand() );
			$this->assertSame( 'Example brand', $input_attributes['brand'] );
		}
	}

	public static function quantity_only_mapping_rules(): array {
		return [
			'quantity mapping, CRUD setter'    => [ 'multipack', 'product:stock_quantity', false ],
			'quantity mapping, stock function' => [ 'multipack', 'product:stock_quantity', true ],
			'other mapping, conservative skip' => [ 'brand', 'Example brand', false ],
		];
	}

	/**
	 * @dataProvider quantity_only_backorders
	 * @param string $backorders Backorders mode.
	 * @param bool   $use_stock_function Whether to use the direct stock helper.
	 */
	public function test_quantity_only_save_with_backorders_still_schedules( string $backorders, bool $use_stock_function ) {
		$product = $this->create_synced_stock_product( 50, $backorders );
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		$this->save_stock_quantity( $product, 49, $use_stock_function );
		$this->syncer_hooks->schedule_queued_updates();

		$this->assertSame( 'instock', $product->get_stock_status() );
	}

	public static function quantity_only_backorders(): array {
		return [
			'yes, CRUD setter'       => [ 'yes', false ],
			'yes, stock function'    => [ 'yes', true ],
			'notify, CRUD setter'    => [ 'notify', false ],
			'notify, stock function' => [ 'notify', true ],
		];
	}

	/**
	 * Availability can change without a stock_status change for fractional stock.
	 *
	 * @dataProvider quantity_only_backorders
	 * @param string $backorders Backorders mode.
	 * @param bool   $use_stock_function Whether to use the direct stock helper.
	 */
	public function test_quantity_only_fractional_backorder_transition_still_schedules( string $backorders, bool $use_stock_function ) {
		$intval_priority = has_filter( 'woocommerce_stock_amount', 'intval' );
		if ( false !== $intval_priority ) {
			remove_filter( 'woocommerce_stock_amount', 'intval', $intval_priority );
		}
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		try {
			$product = $this->create_synced_stock_product( 1, $backorders );
			$this->assertFalse( $product->is_on_backorder( 1 ) );
			$this->assertSame( 'instock', $product->get_stock_status() );
			$this->set_mc_and_notifications();
			$this->expect_product_update( $product );

			$this->save_stock_quantity( $product, 0.5, $use_stock_function );
			$this->syncer_hooks->schedule_queued_updates();

			$reloaded = wc_get_product( $product->get_id() );
			$this->assertEquals( 0.5, $reloaded->get_stock_quantity() );
			$this->assertSame( 'instock', $reloaded->get_stock_status() );
			$this->assertTrue( $reloaded->is_on_backorder( 1 ) );
			$adapted = new WCProductAdapter(
				[
					'wc_product'     => $reloaded,
					'gla_attributes' => [],
					'targetCountry'  => 'US',
				]
			);
			$this->assertSame( WCProductAdapter::AVAILABILITY_BACKORDER, $adapted->getAvailability() );
			$input_attributes = ( new WCProductInputAdapter( $reloaded, 'US' ) )->get_product_input()->get_attributes();
			$this->assertSame( WCProductInputAdapter::AVAILABILITY_BACKORDER, $input_attributes['availability'] );
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			if ( false !== $intval_priority ) {
				add_filter( 'woocommerce_stock_amount', 'intval', $intval_priority );
			}
		}
	}

	/**
	 * @dataProvider quantity_only_metadata_operations
	 * @param string $operation Metadata operation to exercise.
	 */
	public function test_quantity_only_save_with_metadata_changes_still_schedules( string $operation ) {
		$product = $this->create_synced_stock_product();
		$product->update_meta_data( 'quantity_only_test_attribute', 'before' );
		$product->save_meta_data();
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		if ( 'add' === $operation ) {
			$product->add_meta_data( 'quantity_only_new_attribute', 'after' );
		} elseif ( 'update' === $operation ) {
			$product->update_meta_data( 'quantity_only_test_attribute', 'after' );
		} else {
			$product->delete_meta_data( 'quantity_only_test_attribute' );
		}
		$this->save_stock_quantity( $product, 49, false );
		$this->syncer_hooks->schedule_queued_updates();
	}

	public static function quantity_only_metadata_operations(): array {
		return [
			'new metadata'     => [ 'add' ],
			'changed metadata' => [ 'update' ],
			'deleted metadata' => [ 'delete' ],
		];
	}

	public function test_quantity_only_save_after_separate_metadata_write_still_schedules() {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		$product->update_meta_data( 'quantity_only_test_attribute', 'updated separately' );
		$product->save_meta_data();
		wc_update_product_stock( $product, 1, 'decrease' );
		$this->syncer_hooks->schedule_queued_updates();

		$this->assertSame( 'updated separately', wc_get_product( $product->get_id() )->get_meta( 'quantity_only_test_attribute' ) );
	}

	public function test_quantity_only_deferred_stock_write_with_metadata_still_schedules() {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		wc_update_product_stock( $product, 1, 'decrease', true );
		$product->update_meta_data( 'quantity_only_test_attribute', 'updated after stock write' );
		$product->save_meta_data();
		$product->save();
		$this->syncer_hooks->schedule_queued_updates();

		$reloaded = wc_get_product( $product->get_id() );
		$this->assertEquals( 49, $reloaded->get_stock_quantity() );
		$this->assertSame( 'updated after stock write', $reloaded->get_meta( 'quantity_only_test_attribute' ) );
	}

	public function test_quantity_only_save_with_price_change_still_schedules() {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		$product->set_regular_price( '42.00' );
		wc_update_product_stock( $product, 1, 'decrease' );
		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_quantity_only_save_with_late_price_change_still_schedules() {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );
		$callback = static function ( $saving ) use ( $product ) {
			if ( $saving === $product ) {
				$saving->set_regular_price( '42.00' );
			}
		};
		add_action( 'woocommerce_before_product_object_save', $callback, PHP_INT_MAX );
		try {
			wc_update_product_stock( $product, 1, 'decrease' );
			$this->syncer_hooks->schedule_queued_updates();
			$this->assertEquals( '42.00', wc_get_product( $product->get_id() )->get_regular_price() );
		} finally {
			remove_action( 'woocommerce_before_product_object_save', $callback, PHP_INT_MAX );
		}
	}

	public function test_quantity_only_save_keeps_syncer_subclass_overrides() {
		$product = $this->create_synced_stock_product();
		$this->merchant_center->method( 'is_ready_for_syncing' )->willReturn( true );
		// phpcs:ignore Universal.WhiteSpace.AnonClassKeywordSpacing.Incorrect -- Follow the suite's conflicting PSR12 anonymous-class spacing rule.
		$this->syncer_hooks = new class (
			$this->batch_helper,
			$this->product_helper,
			$this->job_repository,
			$this->merchant_center,
			$this->wc
		) extends SyncerHooks {
			public $handled = 0;

			protected function handle_update_products( array $products ) {
				++$this->handled;
				parent::handle_update_products( $products );
			}
		};
		$this->syncer_hooks->register();
		$this->expect_product_update( $product );

		wc_update_product_stock( $product, 1, 'decrease' );
		$this->syncer_hooks->schedule_queued_updates();
		$this->assertSame( 1, $this->syncer_hooks->handled );
	}

	public function test_quantity_only_reentrant_save_preserves_material_edit() {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );
		$nested   = false;
		$callback = static function ( $saving ) use ( $product, &$nested ) {
			if ( $saving === $product && ! $nested ) {
				$nested = true;
				$saving->set_regular_price( '42.00' );
				$saving->save();
			}
		};
		add_action( 'woocommerce_before_product_object_save', $callback, 2 );
		try {
			wc_update_product_stock( $product, 1, 'decrease' );
			$this->syncer_hooks->schedule_queued_updates();
			$this->assertTrue( $nested );
			$this->assertEquals( '42.00', wc_get_product( $product->get_id() )->get_regular_price() );
		} finally {
			remove_action( 'woocommerce_before_product_object_save', $callback, 2 );
		}
	}

	public function test_quantity_only_mapping_query_failure_keeps_update() {
		global $wpdb;
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );
		$failed_queries  = 0;
		$callback        = static function ( $sql ) use ( &$failed_queries ) {
			if ( 0 === strpos( $sql, 'SELECT' ) && false !== strpos( $sql, 'gla_attribute_mapping_rules' ) ) {
				++$failed_queries;
				return 'SELECT * FROM gla_quantity_only_missing_test_table';
			}
			return $sql;
		};
		$suppress_errors = $wpdb->suppress_errors( true );
		add_filter( 'query', $callback );
		try {
			wc_update_product_stock( $product, 1, 'decrease' );
			$this->syncer_hooks->schedule_queued_updates();
			$this->assertGreaterThan( 0, $failed_queries );
		} finally {
			remove_filter( 'query', $callback );
			$wpdb->suppress_errors( $suppress_errors );
		}
	}

	public function test_quantity_only_skip_does_not_suppress_later_price_save() {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$scheduled = $this->record_scheduled_update_jobs();

		wc_update_product_stock( $product, 1, 'decrease' );
		$this->syncer_hooks->schedule_queued_updates();
		$this->assertSame( [], $scheduled->ids );

		$product->set_regular_price( '42.00' );
		$product->save();
		$this->syncer_hooks->schedule_queued_updates();
		$this->assertSame( [ [ $product->get_id() ] ], $scheduled->ids );
	}

	public function test_quantity_only_skip_does_not_suppress_explicit_update_by_id() {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$scheduled = $this->record_scheduled_update_jobs();

		wc_update_product_stock( $product, 1, 'decrease' );
		$this->syncer_hooks->schedule_queued_updates();
		$this->assertSame( [], $scheduled->ids );

		$this->syncer_hooks->update_by_id( $product->get_id() );
		$this->syncer_hooks->schedule_queued_updates();
		$this->assertSame( [ [ $product->get_id() ] ], $scheduled->ids );
	}

	/**
	 * A save without an observed stock change must retain its normal behaviour.
	 */
	public function test_quantity_only_optimization_does_not_skip_unclassified_save() {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		$product->save();
		$this->syncer_hooks->schedule_queued_updates();
	}

	/**
	 * @dataProvider quantity_only_sync_states
	 * @param string $state Sync state that requires the normal update path.
	 */
	public function test_quantity_only_save_without_healthy_sync_still_schedules( string $state ) {
		$product = $this->create_synced_stock_product();
		$meta    = $this->container->get( ProductMetaHandler::class );
		switch ( $state ) {
			case 'pending':
				$meta->update_sync_status( $product, SyncStatus::PENDING );
				break;
			case 'failed':
				$meta->update_sync_status( $product, SyncStatus::HAS_ERRORS );
				break;
			case 'unsynced':
				$meta->update_sync_status( $product, SyncStatus::NOT_SYNCED );
				break;
			case 'stale':
				$meta->update_synced_at( $product, time() - ( ProductRepository::get_resubmit_expiry_days() + 1 ) * DAY_IN_SECONDS );
				break;
			case 'missing hash':
				$meta->delete_sync_hash( $product );
				break;
			case 'legacy hash':
				$product->update_meta_data( '_wc_gla_sync_hash', 'legacy-payload-hash' );
				$product->save_meta_data();
				break;
			case 'numeric hash key':
				$meta->update_sync_hash( $product, [ 'legacy-payload-hash' ] );
				break;
			case 'wrong hash entry':
				$meta->update_sync_hash( $product, [ 'fr|FR' => 'different-market-hash' ] );
				break;
			case 'empty hash value':
				$meta->update_sync_hash( $product, [ 'en|US' => '' ] );
				break;
			case 'missing Google ID':
				$meta->delete_google_ids( $product );
				break;
			case 'errors':
				$meta->update_errors( $product, [ 'Validation failed' ] );
				break;
			case 'failed attempts':
				$meta->update_failed_sync_attempts( $product, 1 );
				break;
			case 'queued':
				$meta->update_sync_queued_at( $product, time() );
				break;
		}
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		wc_update_product_stock( $product, 1, 'decrease' );
		$this->syncer_hooks->schedule_queued_updates();
	}

	public static function quantity_only_sync_states(): array {
		return [
			'pending sync'              => [ 'pending' ],
			'failed sync'               => [ 'failed' ],
			'never synced'              => [ 'unsynced' ],
			'expiry resubmission due'   => [ 'stale' ],
			'missing payload hash'      => [ 'missing hash' ],
			'legacy payload hash'       => [ 'legacy hash' ],
			'numeric legacy hash key'   => [ 'numeric hash key' ],
			'hash for a different feed' => [ 'wrong hash entry' ],
			'empty payload hash'        => [ 'empty hash value' ],
			'missing Google product ID' => [ 'missing Google ID' ],
			'validation errors'         => [ 'errors' ],
			'failed sync attempts'      => [ 'failed attempts' ],
			'already in delayed queue'  => [ 'queued' ],
		];
	}

	/**
	 * @dataProvider quantity_only_extension_filters
	 * @param string $hook Extension filter that can influence the payload.
	 */
	public function test_quantity_only_save_with_extension_filter_still_schedules( string $hook ) {
		$product  = $this->create_synced_stock_product();
		$callback = 'woocommerce_gla_force_product_resync' === $hook ? '__return_true' : static function ( $value ) {
			return $value;
		};
		add_filter( $hook, $callback );
		try {
			$this->set_mc_and_notifications();
			$this->expect_product_update( $product );
			wc_update_product_stock( $product, 1, 'decrease' );
			$this->syncer_hooks->schedule_queued_updates();
		} finally {
			remove_filter( $hook, $callback );
		}
	}

	public static function quantity_only_extension_filters(): array {
		return [
			'force resync'                  => [ 'woocommerce_gla_force_product_resync' ],
			'payload attribute overrides'   => [ 'woocommerce_gla_product_attribute_values' ],
			'individual attribute override' => [ 'woocommerce_gla_product_attribute_value_multipack' ],
			'product getter override'       => [ 'woocommerce_product_get_stock_quantity' ],
			'product availability override' => [ 'woocommerce_product_is_in_stock' ],
			'price including tax override'  => [ 'woocommerce_get_price_including_tax' ],
			'price excluding tax override'  => [ 'woocommerce_get_price_excluding_tax' ],
			'non-base tax price override'   => [ 'woocommerce_adjust_non_base_location_prices' ],
		];
	}

	public function test_quantity_only_throwing_force_filter_keeps_save_and_update() {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );
		$callback = static function () {
			throw new RuntimeException( 'Cannot determine forced product resync.' );
		};
		add_filter( 'woocommerce_gla_force_product_resync', $callback );
		try {
			wc_update_product_stock( $product, 1, 'decrease' );
			$this->syncer_hooks->schedule_queued_updates();
			$this->assertEquals( 49, wc_get_product( $product->get_id() )->get_stock_quantity() );
		} finally {
			remove_filter( 'woocommerce_gla_force_product_resync', $callback );
		}
	}

	public function test_quantity_only_scheduled_sale_keeps_update() {
		$product = $this->create_synced_stock_product();
		$product->set_regular_price( '10.00' );
		$product->set_sale_price( '5.00' );
		$product->set_date_on_sale_from( time() + HOUR_IN_SECONDS );
		$product->save();
		$this->mark_stock_product_synced( $product );
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		wc_update_product_stock( $product, 1, 'decrease' );
		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_quantity_only_custom_hash_freshness_keeps_update() {
		$product = $this->create_synced_stock_product();
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );
		add_filter( 'woocommerce_gla_sync_hash_freshness', '__return_zero' );
		try {
			wc_update_product_stock( $product, 1, 'decrease' );
			$this->syncer_hooks->schedule_queued_updates();
		} finally {
			remove_filter( 'woocommerce_gla_sync_hash_freshness', '__return_zero' );
		}
	}

	public function test_quantity_only_legacy_getter_filter_keeps_normal_path() {
		$product  = $this->create_synced_stock_product();
		$callback = static function ( $value ) {
			return $value;
		};
		add_filter( 'woocommerce_get_stock_quantity', $callback );
		try {
			// Check the guard without firing the legacy getter's deprecation notice.
			$this->assertFalse( $this->batch_helper->can_skip_quantity_only_update( $product ) );
		} finally {
			remove_filter( 'woocommerce_get_stock_quantity', $callback );
		}
	}

	public function test_quantity_only_save_with_custom_product_subclass_still_schedules() {
		$original = $this->create_synced_stock_product();
		// phpcs:ignore Universal.WhiteSpace.AnonClassKeywordSpacing.Incorrect -- Follow the suite's conflicting PSR12 anonymous-class spacing rule.
		$product = new class (
			$original->get_id()
		) extends WC_Product_Simple {};
		$this->set_mc_and_notifications();
		$this->expect_product_update( $product );

		wc_update_product_stock( $product, 1, 'decrease' );
		$this->syncer_hooks->schedule_queued_updates();
	}

	/**
	 * Variations deliberately retain their normal path, including deferred parent sync.
	 *
	 * @dataProvider quantity_only_update_methods
	 * @param bool $use_stock_function Whether to use the direct stock helper.
	 */
	public function test_quantity_only_variation_save_still_schedules( bool $use_stock_function ) {
		$parent    = $this->create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 50 );
		$variation->save();
		$this->mark_stock_product_synced( $variation );
		WC_Post_Data::do_deferred_product_sync();
		$this->set_mc_and_notifications();
		$scheduled = $this->record_scheduled_update_jobs();

		$this->save_stock_quantity( $variation, 49, $use_stock_function );
		WC_Post_Data::do_deferred_product_sync();
		$this->syncer_hooks->schedule_queued_updates();

		$this->assertNotEmpty( $scheduled->ids );
		$this->assertContains( $variation->get_id(), array_merge( ...$scheduled->ids ) );
		$this->assertEquals( 49, wc_get_product( $variation->get_id() )->get_stock_quantity() );
	}

	public function test_quantity_only_parent_managed_variation_stock_still_schedules_children() {
		$parent = $this->create_variation_product(
			null,
			[
				'manage_stock'   => true,
				'stock_quantity' => 50,
			]
		);
		foreach ( $parent->get_children() as $variation_id ) {
			$this->mark_stock_product_synced( wc_get_product( $variation_id ) );
		}
		WC_Post_Data::do_deferred_product_sync();
		$variation = wc_get_product( $parent->get_children()[0] );
		$this->assertSame( $parent->get_id(), $variation->get_stock_managed_by_id() );
		$this->set_mc_and_notifications();
		$scheduled = $this->record_scheduled_update_jobs();

		wc_update_product_stock( $variation, 1, 'decrease' );
		WC_Post_Data::do_deferred_product_sync();
		$this->syncer_hooks->schedule_queued_updates();

		$this->assertNotEmpty( $scheduled->ids );
		$scheduled_ids = array_unique( array_merge( ...$scheduled->ids ) );
		$this->assertEqualsCanonicalizing( $parent->get_children(), $scheduled_ids );
		$this->assertEquals( 49, wc_get_product( $parent->get_id() )->get_stock_quantity() );
	}

	public function test_multiple_update_events_for_same_product_only_schedules_update_job_once() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product( true, [ 'status' => 'draft' ] );

		$this->update_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ $product->get_id() ] ] ) );

		// update #1
		$product->set_status( 'publish' );
		$product->save();

		// update #2
		$product->set_description( 'Sample description' );
		$product->save();

		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_create_variable_product_schedules_update_job_for_all_variations() {
		$this->set_mc_and_notifications();

		$variable_product = $this->create_variation_product( null, [ 'status' => 'draft' ] );
		$variation_ids    = $variable_product->get_children();

		$this->update_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ $variation_ids ] ) );

		$variable_product->set_status( 'publish' );
		$variable_product->save();

		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_adding_variation_schedules_update_job() {
		$this->set_mc_and_notifications();

		$variable_product = $this->create_variation_product();

		$this->update_products_job->expects( $this->once() )
			->method( 'schedule' );

		$this->create_product_variation_object(
			$variable_product->get_id(),
			'DUMMY SKU VARIABLE SMALL BLUE 2',
			10,
			[
				'pa_size'   => 'small',
				'pa_colour' => 'blue',
				'pa_number' => '2',
			]
		);

		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_trashing_product_does_not_schedules_delete_job_if_product_is_not_synced() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product();

		$this->delete_products_job->expects( $this->never() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ $product->get_id() ] ] ) );

		$product->delete();
	}

	public function test_trashing_synced_product_schedules_delete_job() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product();
		$this->product_helper->mark_as_synced( $product, $this->generate_google_product_mock( 'online:en:US:gla_1' ) );

		$this->delete_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ 'online:en:US:gla_1' => $product->get_id() ] ] ) );

		$product->delete();
	}

	public function test_force_deleting_synced_product_schedules_delete_job() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product();
		$this->product_helper->mark_as_synced( $product, $this->generate_google_product_mock( 'online:en:US:gla_1' ) );

		$this->delete_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ 'online:en:US:gla_1' => $product->get_id() ] ] ) );

		$product->delete( true );
	}

	public function test_trashing_synced_variable_schedules_delete_job_for_all_variations() {
		$this->set_mc_and_notifications();

		$variable_product = $this->create_variation_product();

		foreach ( $variable_product->get_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			$this->product_helper->mark_as_synced( $variation, $this->generate_google_product_mock() );
		}

		$this->delete_products_job->expects( $this->exactly( count( $variable_product->get_children() ) ) )
			->method( 'schedule' );

		$variable_product->delete();
	}

	public function test_force_deleting_synced_variable_schedules_delete_job_for_all_variations() {
		$this->set_mc_and_notifications();

		$variable_product = $this->create_variation_product();

		foreach ( $variable_product->get_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			$this->product_helper->mark_as_synced( $variation, $this->generate_google_product_mock() );
		}

		$this->delete_products_job->expects( $this->exactly( count( $variable_product->get_children() ) ) )
			->method( 'schedule' );

		$variable_product->delete( true );
	}

	public function test_trashing_synced_variation_schedules_delete_job() {
		$this->set_mc_and_notifications();

		$variable_product = $this->create_variation_product();

		foreach ( $variable_product->get_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			$this->product_helper->mark_as_synced( $variation, $this->generate_google_product_mock( 'online:en:US:gla_' . $variation_id ) );
		}
		$variation_to_delete = wc_get_product( $variable_product->get_children()[0] );

		$this->delete_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ 'online:en:US:gla_' . $variation_to_delete->get_id() => $variation_to_delete->get_id() ] ] ) );

		$variation_to_delete->delete();
	}

	public function test_force_deleting_synced_variation_schedules_delete_job() {
		$this->set_mc_and_notifications();

		$variable_product = $this->create_variation_product();

		foreach ( $variable_product->get_children() as $variation_id ) {
			$variation = wc_get_product( $variation_id );
			$this->product_helper->mark_as_synced( $variation, $this->generate_google_product_mock( 'online:en:US:gla_' . $variation_id ) );
		}
		$variation_to_delete = wc_get_product( $variable_product->get_children()[0] );

		$this->delete_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ 'online:en:US:gla_' . $variation_to_delete->get_id() => $variation_to_delete->get_id() ] ] ) );

		$variation_to_delete->delete( true );
	}

	public function test_saving_synced_but_not_sync_ready_product_schedules_delete_job() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product( true, [ 'status' => 'draft' ] );

		$this->product_helper->mark_as_synced( $product, $this->generate_google_product_mock( 'online:en:US:gla_1' ) );

		$this->delete_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ 'online:en:US:gla_1' => $product->get_id() ] ] ) );

		$product->save();
	}

	public function test_trashing_synced_product_wp_post_schedules_delete_job() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product();

		$this->product_helper->mark_as_synced( $product, $this->generate_google_product_mock( 'online:en:US:gla_1' ) );

		$this->delete_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ 'online:en:US:gla_1' => $product->get_id() ] ] ) );

		wp_trash_post( $product->get_id() );
	}

	public function test_force_deleting_synced_product_wp_post_schedules_delete_job() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product();

		$this->product_helper->mark_as_synced( $product, $this->generate_google_product_mock( 'online:en:US:gla_1' ) );

		$this->delete_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ 'online:en:US:gla_1' => $product->get_id() ] ] ) );

		wp_delete_post( $product->get_id(), true );
	}

	public function test_creating_and_updating_post_does_not_schedule_update_job() {
		$this->set_mc_and_notifications();

		$this->update_products_job->expects( $this->never() )
			->method( 'schedule' );

		$post = $this->factory()->post->create_and_get();

		// update post
		$this->factory()->post->update_object( $post->ID, [ 'post_title' => 'Sample title' ] );

		// trash post
		wp_trash_post( $post->ID );

		// un-trash post
		wp_untrash_post( $post->ID );

		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_trashing_and_deleting_post_does_not_schedule_delete_job() {
		$this->set_mc_and_notifications();

		$this->delete_products_job->expects( $this->never() )
			->method( 'schedule' );

		$post = $this->factory()->post->create_and_get();

		// trash post
		wp_trash_post( $post->ID );

		// force delete post
		wp_delete_post( $post->ID, true );
	}

	public function test_updating_several_products_schedules_one_update_job() {
		$this->set_mc_and_notifications();

		$products = $this->create_draft_products( 3 );

		$this->update_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ $this->get_ids( $products ) ] ) );

		$this->publish_products( $products );

		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_full_batch_is_scheduled_before_the_request_ends() {
		$this->batch_size = 2;
		$this->set_mc_and_notifications();

		$products  = $this->create_draft_products( 3 );
		$scheduled = $this->record_scheduled_update_jobs();

		$this->publish_products( array_slice( $products, 0, 2 ) );
		$this->assertEquals( [ $this->get_ids( array_slice( $products, 0, 2 ) ) ], $scheduled->ids );

		$this->publish_products( array_slice( $products, 2 ) );
		$this->assertCount( 1, $scheduled->ids );

		$this->syncer_hooks->schedule_queued_updates();
		$this->assertEquals( [ $this->get_ids( array_slice( $products, 0, 2 ) ), [ $products[2]->get_id() ] ], $scheduled->ids );
	}

	public function test_product_saved_after_shutdown_is_scheduled_right_away() {
		$this->set_mc_and_notifications();

		$products  = $this->create_draft_products( 1 );
		$scheduled = $this->record_scheduled_update_jobs();

		// Fire shutdown without its callbacks, so nothing would schedule the queue later.
		remove_all_actions( 'shutdown' );
		do_action( 'shutdown' );

		$this->publish_products( $products );

		$this->assertEquals( [ $this->get_ids( $products ) ], $scheduled->ids );
		$this->assertEquals( SyncStatus::PENDING, $this->product_helper->get_sync_status( wc_get_product( $products[0]->get_id() ) ) );
	}

	public function test_product_is_marked_as_pending_only_when_update_job_is_scheduled() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product( true, [ 'status' => 'draft' ] );
		$product->set_status( 'publish' );
		$product->save();

		$this->assertNotEquals( SyncStatus::PENDING, $this->product_helper->get_sync_status( wc_get_product( $product->get_id() ) ) );

		$this->syncer_hooks->schedule_queued_updates();

		$this->assertEquals( SyncStatus::PENDING, $this->product_helper->get_sync_status( wc_get_product( $product->get_id() ) ) );
	}

	public function test_variation_parent_is_marked_as_pending_when_update_job_is_scheduled() {
		$this->set_mc_and_notifications();

		$variable_product = $this->create_variation_product( null, [ 'status' => 'draft' ] );
		$variable_product->set_status( 'publish' );
		$variable_product->save();

		$this->assertNotEquals( SyncStatus::PENDING, $this->product_helper->get_sync_status( wc_get_product( $variable_product->get_id() ) ) );

		$this->syncer_hooks->schedule_queued_updates();

		$this->assertEquals( SyncStatus::PENDING, $this->product_helper->get_sync_status( wc_get_product( $variable_product->get_id() ) ) );
	}

	public function test_trashing_queued_product_drops_its_update_and_schedules_delete_job() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product( true, [ 'status' => 'draft' ] );
		$this->product_helper->mark_as_synced( $product, $this->generate_google_product_mock( 'online:en:US:gla_1' ) );

		$this->update_products_job->expects( $this->never() )
			->method( 'schedule' );
		$this->delete_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( $this->equalTo( [ [ 'online:en:US:gla_1' => $product->get_id() ] ] ) );

		$product->set_status( 'publish' );
		$product->save();
		$product->delete();

		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_queued_product_no_longer_sync_ready_is_dropped() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product( true, [ 'status' => 'draft' ] );

		$this->update_products_job->expects( $this->never() )
			->method( 'schedule' );

		$product->set_status( 'publish' );
		$product->save();
		$product->set_status( 'draft' );
		$product->save();

		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_failed_batch_does_not_stop_the_remaining_batches() {
		$this->batch_size = 1;
		$this->set_mc_and_notifications();

		$products = $this->create_draft_products( 2 );

		$this->update_products_job->expects( $this->exactly( 2 ) )
			->method( 'schedule' )
			->willReturnOnConsecutiveCalls(
				$this->throwException( new Exception( 'Unable to schedule' ) ),
				null
			);

		$exceptions_logged = did_action( 'woocommerce_gla_exception' );

		$this->publish_products( $products );

		$this->assertEquals( $exceptions_logged + 1, did_action( 'woocommerce_gla_exception' ) );
		$this->assertNotEquals( SyncStatus::PENDING, $this->product_helper->get_sync_status( wc_get_product( $products[0]->get_id() ) ) );
		$this->assertEquals( SyncStatus::PENDING, $this->product_helper->get_sync_status( wc_get_product( $products[1]->get_id() ) ) );
	}

	public function test_window_queues_products_instead_of_scheduling_update_job() {
		$this->window = 60;
		$this->set_mc_and_notifications();

		$products = $this->create_draft_products( 2 );

		$this->update_products_job->expects( $this->never() )
			->method( 'schedule' );
		$this->queued_updates_job->expects( $this->once() )
			->method( 'queue' )
			->with( $this->get_ids( $products ) );

		$this->publish_products( $products );
		$this->syncer_hooks->schedule_queued_updates();

		$this->assertEquals( SyncStatus::PENDING, $this->product_helper->get_sync_status( wc_get_product( $products[0]->get_id() ) ) );
		$this->assertEquals( SyncStatus::PENDING, $this->product_helper->get_sync_status( wc_get_product( $products[1]->get_id() ) ) );
	}

	public function test_window_queues_one_batch_at_a_time() {
		$this->window     = 60;
		$this->batch_size = 2;
		$this->set_mc_and_notifications();

		$products = $this->create_draft_products( 3 );

		$this->queued_updates_job->expects( $this->exactly( 2 ) )
			->method( 'queue' )
			->withConsecutive(
				[ $this->get_ids( array_slice( $products, 0, 2 ) ) ],
				[ [ $products[2]->get_id() ] ]
			);

		$this->publish_products( $products );
		$this->syncer_hooks->schedule_queued_updates();
	}

	public function test_window_failed_queue_does_not_mark_products_as_pending() {
		$this->window = 60;
		$this->set_mc_and_notifications();

		$products = $this->create_draft_products( 1 );

		$this->queued_updates_job->method( 'queue' )
			->willThrowException( new Exception( 'Unable to queue' ) );

		$exceptions_logged = did_action( 'woocommerce_gla_exception' );

		$this->publish_products( $products );
		$this->syncer_hooks->schedule_queued_updates();

		$this->assertEquals( $exceptions_logged + 1, did_action( 'woocommerce_gla_exception' ) );
		$this->assertNotEquals( SyncStatus::PENDING, $this->product_helper->get_sync_status( wc_get_product( $products[0]->get_id() ) ) );
	}

	public function test_trashing_product_removes_it_from_the_delayed_queue() {
		$this->set_mc_and_notifications();

		$product = WC_Helper_Product::create_simple_product();

		$this->queued_updates_job->expects( $this->once() )
			->method( 'dequeue' )
			->with( $product->get_id() );

		wp_trash_post( $product->get_id() );
	}

	public function test_trashing_variation_removes_it_from_the_delayed_queue() {
		$this->set_mc_and_notifications();

		$variation_id = $this->create_variation_product()->get_children()[0];

		$this->queued_updates_job->expects( $this->once() )
			->method( 'dequeue' )
			->with( $variation_id );

		wp_trash_post( $variation_id );
	}

	public function test_trashing_or_deleting_a_post_does_not_touch_the_delayed_queue() {
		$this->set_mc_and_notifications();

		$this->queued_updates_job->expects( $this->never() )
			->method( 'dequeue' );

		$post = $this->factory()->post->create_and_get();
		wp_trash_post( $post->ID );
		wp_delete_post( $post->ID, true );
	}

	public function test_duplicate_product_excludes_queued_update_meta() {
		$this->set_mc_and_notifications();

		$this->assertContains( '_wc_gla_sync_queued_at', $this->syncer_hooks->duplicate_product_exclude_meta( [] ) );
	}

	public function test_actions_not_defined_when_mc_not_ready() {
		$this->set_mc_and_notifications( false );

		$this->assertFalse( has_action( 'woocommerce_new_product', [ $this->syncer_hooks, 'update_by_id' ] ) );
		$this->assertFalse( has_action( 'woocommerce_new_product_variation', [ $this->syncer_hooks, 'update_by_id' ] ) );
		$this->assertFalse( has_action( 'woocommerce_update_product', [ $this->syncer_hooks, 'update_by_object' ] ) );
		$this->assertFalse( has_action( 'woocommerce_update_product_variation', [ $this->syncer_hooks, 'update_by_object' ] ) );
		$this->assertFalse( has_action( 'woocommerce_process_product_meta', [ $this->syncer_hooks, 'update_by_id' ] ) );
		$this->assertFalse( has_action( 'wp_trash_post', [ $this->syncer_hooks, 'pre_delete' ] ) );
		$this->assertFalse( has_action( 'before_delete_post', [ $this->syncer_hooks, 'pre_delete' ] ) );
		$this->assertFalse( has_action( 'woocommerce_before_delete_product_variation', [ $this->syncer_hooks, 'pre_delete' ] ) );
		$this->assertFalse( has_action( 'trashed_post', [ $this->syncer_hooks, 'delete' ] ) );
		$this->assertFalse( has_action( 'deleted_post', [ $this->syncer_hooks, 'delete' ] ) );
		$this->assertFalse( has_action( 'untrashed_post', [ $this->syncer_hooks, 'update_by_id' ] ) );
		$this->assertFalse( has_action( 'shutdown', [ $this->syncer_hooks, 'schedule_queued_updates' ] ) );
		$this->assertFalse( has_filter( 'woocommerce_duplicate_product_exclude_meta', [ $this->syncer_hooks, 'duplicate_product_exclude_meta' ] ) );
	}

	public function test_actions_defined_when_mc_ready() {
		$this->set_mc_and_notifications();

		$this->assertEquals( 90, has_action( 'woocommerce_new_product', [ $this->syncer_hooks, 'update_by_id' ] ) );
		$this->assertEquals( 90, has_action( 'woocommerce_new_product_variation', [ $this->syncer_hooks, 'update_by_id' ] ) );
		$this->assertEquals( 90, has_action( 'woocommerce_update_product', [ $this->syncer_hooks, 'update_by_object' ] ) );
		$this->assertEquals( 90, has_action( 'woocommerce_update_product_variation', [ $this->syncer_hooks, 'update_by_object' ] ) );
		$this->assertEquals( 90, has_action( 'woocommerce_process_product_meta', [ $this->syncer_hooks, 'update_by_id' ] ) );
		$this->assertEquals( 90, has_action( 'wp_trash_post', [ $this->syncer_hooks, 'pre_delete' ] ) );
		$this->assertEquals( 90, has_action( 'before_delete_post', [ $this->syncer_hooks, 'pre_delete' ] ) );
		$this->assertEquals( 90, has_action( 'woocommerce_before_delete_product_variation', [ $this->syncer_hooks, 'pre_delete' ] ) );
		$this->assertEquals( 90, has_action( 'trashed_post', [ $this->syncer_hooks, 'delete' ] ) );
		$this->assertEquals( 90, has_action( 'deleted_post', [ $this->syncer_hooks, 'delete' ] ) );
		$this->assertEquals( 90, has_action( 'untrashed_post', [ $this->syncer_hooks, 'update_by_id' ] ) );
		$this->assertEquals( 1, has_action( 'shutdown', [ $this->syncer_hooks, 'schedule_queued_updates' ] ) );
		$this->assertEquals( 90, has_filter( 'woocommerce_duplicate_product_exclude_meta', [ $this->syncer_hooks, 'duplicate_product_exclude_meta' ] ) );
	}

	/**
	 * Create a persisted product before registering sync hooks, so fixture saves cannot
	 * pre-fill the request's queue and hide a missed quantity-only update.
	 *
	 * @param int|float $quantity  Initial stock quantity.
	 * @param string    $backorders Backorders mode.
	 * @return WC_Product
	 */
	protected function create_synced_stock_product( $quantity = 50, string $backorders = 'no' ): WC_Product {
		$this->container->get( AttributeMappingRulesQuery::class )->reset_results();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $quantity );
		$product->set_backorders( $backorders );
		$product->save();
		$this->mark_stock_product_synced( $product );
		return $product;
	}

	/**
	 * Record a successful sync without contacting Google.
	 *
	 * @param WC_Product $product Product to prepare.
	 */
	protected function mark_stock_product_synced( WC_Product $product ): void {
		$this->product_helper->mark_as_synced( $product, $this->generate_google_product_mock( 'online:en:US:gla_' . $product->get_id(), 'US' ) );
		$this->product_helper->update_sync_hash( $product, 'last-successful-payload', 'en', 'US' );
	}

	/**
	 * @param WC_Product $product Product whose update must be retained.
	 */
	protected function expect_product_update( WC_Product $product ): void {
		$this->update_products_job->expects( $this->once() )
			->method( 'schedule' )
			->with( [ [ $product->get_id() ] ] );
	}

	/**
	 * Exercise both WooCommerce stock write paths rather than simulating their hooks.
	 *
	 * @param WC_Product $product Product to update.
	 * @param int|float  $quantity New stock quantity.
	 * @param bool       $use_stock_function Whether to exercise the direct stock helper.
	 */
	protected function save_stock_quantity( WC_Product $product, $quantity, bool $use_stock_function ): void {
		if ( $use_stock_function ) {
			wc_update_product_stock( $product, $quantity );
		} else {
			$product->set_stock_quantity( $quantity );
			$product->save();
		}
	}

	/**
	 * Set the SyncerHooks class with specific features.
	 *
	 * @param bool $mc_status True if MC is ready. { @see MerchantCenterService::is_ready_for_syncing() }
	 */
	public function set_mc_and_notifications( bool $mc_status = true ) {
		$this->merchant_center->expects( $this->any() )
			->method( 'is_ready_for_syncing' )
			->willReturn( $mc_status );

		$this->syncer_hooks = new SyncerHooks( $this->batch_helper, $this->product_helper, $this->job_repository, $this->merchant_center, $this->wc );
		$this->syncer_hooks->register();
	}

	/**
	 * @param int $count
	 *
	 * @return WC_Product[]
	 */
	protected function create_draft_products( int $count ): array {
		$products = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$products[] = WC_Helper_Product::create_simple_product( true, [ 'status' => 'draft' ] );
		}

		return $products;
	}

	/**
	 * @param WC_Product[] $products
	 */
	protected function publish_products( array $products ): void {
		foreach ( $products as $product ) {
			$product->set_status( 'publish' );
			$product->save();
		}
	}

	/**
	 * @param WC_Product[] $products
	 *
	 * @return int[]
	 */
	protected function get_ids( array $products ): array {
		return array_map(
			function ( WC_Product $product ) {
				return $product->get_id();
			},
			$products
		);
	}

	/**
	 * Record the product IDs of every update job scheduled from now on.
	 *
	 * @return object An object whose `ids` property lists the product IDs of each scheduled job.
	 */
	protected function record_scheduled_update_jobs(): object {
		$scheduled      = new stdClass();
		$scheduled->ids = [];

		$this->update_products_job->method( 'schedule' )
			->willReturnCallback(
				function ( array $args ) use ( $scheduled ) {
					$scheduled->ids[] = $args[0];
				}
			);

		return $scheduled;
	}

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->login_as_administrator();

		$this->merchant_center     = $this->createMock( MerchantCenterService::class );
		$this->update_products_job = $this->createMock( UpdateProducts::class );
		$this->delete_products_job = $this->createMock( DeleteProducts::class );
		$this->job_repository      = $this->createMock( JobRepository::class );
		$this->queued_updates_job  = $this->createMock( ProcessQueuedProductUpdates::class );

		$this->update_products_job->method( 'get_batch_size' )
			->willReturnCallback(
				function () {
					return $this->batch_size;
				}
			);

		$this->queued_updates_job->method( 'get_batch_window' )
			->willReturnCallback(
				function () {
					return $this->window;
				}
			);

		$this->job_repository->expects( $this->any() )
			->method( 'get' )
			->willReturnMap(
				[
					[ UpdateProducts::class, $this->update_products_job ],
					[ DeleteProducts::class, $this->delete_products_job ],
					[ ProcessQueuedProductUpdates::class, $this->queued_updates_job ],
				]
			);

		$this->batch_helper   = $this->container->get( BatchProductHelper::class );
		$this->product_helper = $this->container->get( ProductHelper::class );
		$this->wc             = $this->container->get( WC::class );
	}
}
