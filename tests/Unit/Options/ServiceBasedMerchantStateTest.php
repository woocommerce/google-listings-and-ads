<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Options;

use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\ServiceBasedMerchantState;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\ContainerAwareUnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Product;

/**
 * Class ServiceBasedMerchantStateTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Options
 */
class ServiceBasedMerchantStateTest extends ContainerAwareUnitTest {

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var ServiceBasedMerchantState $service_based_merchant_state */
	protected $service_based_merchant_state;

	/**
	 * Mirrors ServiceBasedMerchantState::BATCH_SIZE, which is private.
	 */
	private const BATCH_SIZE = 100;

	public function setUp(): void {
		parent::setUp();

		$this->options                      = $this->createMock( OptionsInterface::class );
		$this->service_based_merchant_state = new ServiceBasedMerchantState();
		$this->service_based_merchant_state->set_options_object( $this->options );
	}

	public function test_is_service_based_merchant_returns_cached_value_when_option_exists() {
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED ],
				[ OptionsInterface::IS_SERVICE_BASED_MERCHANT ]
			)
			->willReturnOnConsecutiveCalls( null, 'yes' );

		$result = $this->service_based_merchant_state->is_service_based_merchant();

		$this->assertTrue( $result );
	}

	public function test_is_service_based_merchant_returns_false() {
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED ],
				[ OptionsInterface::IS_SERVICE_BASED_MERCHANT ]
			)
			->willReturnOnConsecutiveCalls( null, 'no' );

		$result = $this->service_based_merchant_state->is_service_based_merchant();

		$this->assertFalse( $result );
	}

	public function test_is_service_based_merchant_calculates_when_option_is_null() {
		// Create a physical product that requires shipping
		$physical_product = WC_Helper_Product::create_simple_product();
		$physical_product->set_virtual( false );
		$physical_product->save();

		$this->options->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED ],
				[ OptionsInterface::IS_SERVICE_BASED_MERCHANT ]
			)
			->willReturnOnConsecutiveCalls( null, null );

		// Should calculate and save when option is null
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::IS_SERVICE_BASED_MERCHANT, 'no' );

		$result = $this->service_based_merchant_state->is_service_based_merchant();

		// Has physical products, so NOT service-based
		$this->assertFalse( $result );

		// Cleanup
		$physical_product->delete( true );
	}

	public function test_supported_products_confirmation_overrides_service_based_status() {
		$this->options->expects( $this->once() )
			->method( 'get' )
			->with( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED )
			->willReturn( 'yes' );

		$this->assertFalse( $this->service_based_merchant_state->is_service_based_merchant() );
	}

	public function test_confirm_supported_products_updates_confirmation_option() {
		$this->options->expects( $this->once() )
			->method( 'get' )
			->with( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED )
			->willReturn( null );

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED, 'yes' )
			->willReturn( true );

		$this->assertTrue( $this->service_based_merchant_state->confirm_supported_products() );
	}

	public function test_confirm_supported_products_returns_true_when_already_confirmed() {
		$this->options->expects( $this->once() )
			->method( 'get' )
			->with( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED )
			->willReturn( 'yes' );

		$this->options->expects( $this->never() )
			->method( 'update' );

		$this->assertTrue( $this->service_based_merchant_state->confirm_supported_products() );
	}

	public function test_confirm_supported_products_returns_false_when_update_fails() {
		$this->options->expects( $this->once() )
			->method( 'get' )
			->with( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED )
			->willReturn( null );

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED, 'yes' )
			->willReturn( false );

		$this->assertFalse( $this->service_based_merchant_state->confirm_supported_products() );
	}

	public function test_reset_supported_products_confirmation_deletes_confirmation_and_cached_status_options() {
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'delete' )
			->withConsecutive(
				[ OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED ],
				[ OptionsInterface::IS_SERVICE_BASED_MERCHANT ]
			);

		$this->service_based_merchant_state->reset_supported_products_confirmation();
	}

	public function test_reset_service_based_merchant_status_preserves_supported_products_confirmation() {
		$this->options->expects( $this->once() )
			->method( 'delete' )
			->with( OptionsInterface::IS_SERVICE_BASED_MERCHANT );

		$this->service_based_merchant_state->reset_service_based_merchant_status();
	}

	public function test_has_physical_products_returns_true_when_physical_products_exist() {
		// Create a physical product that requires shipping
		$physical_product = WC_Helper_Product::create_simple_product();
		$physical_product->set_virtual( false );
		$physical_product->save();

		$result = $this->service_based_merchant_state->has_physical_products();

		$this->assertTrue( $result );

		// Cleanup
		$physical_product->delete( true );
	}

	public function test_has_physical_products_returns_false_when_no_physical_products_exist() {
		// Create a virtual product
		$virtual_product = WC_Helper_Product::create_simple_product();
		$virtual_product->set_virtual( true );
		$virtual_product->save();

		$result = $this->service_based_merchant_state->has_physical_products();

		$this->assertFalse( $result );

		// Cleanup
		$virtual_product->delete( true );
	}

	public function test_has_physical_products_ignores_virtual_products() {
		$virtual_product = WC_Helper_Product::create_simple_product();
		$virtual_product->set_virtual( true );
		$virtual_product->save();

		$result = $this->service_based_merchant_state->has_physical_products();

		$this->assertFalse( $result );

		// Cleanup
		$virtual_product->delete( true );
	}

	public function test_has_physical_products_exits_early_when_match_is_found() {
		// Create a physical product
		$physical_product = WC_Helper_Product::create_simple_product();
		$physical_product->set_virtual( false );
		$physical_product->save();

		// Create a virtual product
		$virtual_product = WC_Helper_Product::create_simple_product();
		$virtual_product->set_virtual( true );
		$virtual_product->save();

		$result = $this->service_based_merchant_state->has_physical_products();

		// Should return true as soon as physical product is found
		$this->assertTrue( $result );

		// Cleanup
		$physical_product->delete( true );
		$virtual_product->delete( true );
	}

	public function test_has_physical_products_handles_batch_processing() {
		// The only physical product is the oldest one, so the scan reaches it in the second batch.
		$physical_product = WC_Helper_Product::create_simple_product();
		$physical_product->set_virtual( false );
		$physical_product->set_date_created( '2020-01-01 00:00:00' );
		$physical_product->save();

		// Fill the first batch with virtual products.
		$this->create_products( self::BATCH_SIZE, true );

		$offsets        = [];
		$record_offsets = function ( $args ) use ( &$offsets ) {
			$offsets[] = (int) ( $args['offset'] ?? 0 );

			return $args;
		};

		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $record_offsets );

		$result = $this->service_based_merchant_state->has_physical_products();

		remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $record_offsets );

		// The first batch holds no physical product, so the scan must ask for the next one.
		$this->assertSame( [ 0, self::BATCH_SIZE ], $offsets );
		$this->assertTrue( $result );
	}

	public function test_has_physical_products_returns_false_when_the_catalog_fills_whole_batches_exactly() {
		$this->create_products( self::BATCH_SIZE, true );

		$offsets        = [];
		$record_offsets = function ( $args ) use ( &$offsets ) {
			$offsets[] = (int) ( $args['offset'] ?? 0 );

			return $args;
		};

		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $record_offsets );

		$result = $this->service_based_merchant_state->has_physical_products();

		remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $record_offsets );

		// A full batch means another query, which comes back empty and ends a complete scan.
		$this->assertSame( [ 0, self::BATCH_SIZE ], $offsets );
		$this->assertFalse( $result );
	}

	public function test_has_physical_products_stops_when_the_query_keeps_returning_the_same_batch() {
		// More products than a single batch, none of them reporting that they need shipping.
		$this->create_products( self::BATCH_SIZE + 1 );

		$queries       = 0;
		$ignore_offset = function ( $args ) use ( &$queries ) {
			$this->fail_on_endless_scan( ++$queries );
			$args['offset'] = 0;

			return $args;
		};

		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $ignore_offset );
		add_filter( 'woocommerce_product_needs_shipping', '__return_false' );

		$result = $this->service_based_merchant_state->has_physical_products();

		remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $ignore_offset );
		remove_filter( 'woocommerce_product_needs_shipping', '__return_false' );

		// The second batch repeats the first one, so the loop must end instead of running forever.
		$this->assertSame( 2, $queries );

		// The scan could not complete, so the store must not be classified as service-based.
		$this->assertTrue( $result );
	}

	public function test_has_physical_products_stops_when_the_query_cycles_between_batches() {
		// Enough products for two full batches, none of them reporting that they need shipping.
		$this->create_products( 2 * self::BATCH_SIZE + 1 );

		$queries          = 0;
		$alternate_offset = function ( $args ) use ( &$queries ) {
			// Batches cycle A, B, A, B... so no batch ever equals the one right before it.
			$args['offset'] = ( 0 === $queries % 2 ) ? 0 : self::BATCH_SIZE;
			$this->fail_on_endless_scan( ++$queries );

			return $args;
		};

		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $alternate_offset );
		add_filter( 'woocommerce_product_needs_shipping', '__return_false' );

		$result = $this->service_based_merchant_state->has_physical_products();

		remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $alternate_offset );
		remove_filter( 'woocommerce_product_needs_shipping', '__return_false' );

		// The third batch brings no product that was not seen already, so the loop must end there.
		$this->assertSame( 3, $queries );

		// The scan could not complete, so the store must not be classified as service-based.
		$this->assertTrue( $result );
	}

	public function test_has_physical_products_returns_true_when_the_scan_cannot_reach_the_physical_product() {
		// The only physical product is the oldest one, so it is the last one a full scan would reach.
		$physical_product = WC_Helper_Product::create_simple_product();
		$physical_product->set_virtual( false );
		$physical_product->set_date_created( '2020-01-01 00:00:00' );
		$physical_product->save();

		// More virtual products than a single batch.
		$this->create_products( self::BATCH_SIZE + 1, true );

		$queries       = 0;
		$ignore_offset = function ( $args ) use ( &$queries ) {
			$this->fail_on_endless_scan( ++$queries );
			$args['offset'] = 0;

			return $args;
		};

		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', $ignore_offset );

		$result = $this->service_based_merchant_state->has_physical_products();

		remove_filter( 'woocommerce_product_data_store_cpt_get_products_query', $ignore_offset );

		// The physical product is never reached, but an incomplete scan must not report a store without physical products.
		$this->assertTrue( $result );
	}

	/**
	 * Fails the test when a scan whose pagination is overridden keeps querying, so that a scan
	 * that never ends shows up as a failed test and not as a job that runs out of time.
	 *
	 * @param int $queries Number of queries the scan has made so far.
	 */
	private function fail_on_endless_scan( int $queries ): void {
		if ( $queries > 10 ) {
			$this->fail( 'The scan did not stop after 10 queries.' );
		}
	}

	/**
	 * Creates published simple products straight from posts.
	 *
	 * The scan only reads each product's ID and whether it needs shipping, so the tests that
	 * have to fill whole batches skip WC_Helper_Product, which saves every product twice and
	 * takes most of the time of this test class. The products are removed with the rest of the
	 * test's database changes when the test ends.
	 *
	 * @param int  $count   Number of products to create.
	 * @param bool $virtual Whether the products are virtual.
	 */
	private function create_products( int $count, bool $virtual = false ): void {
		$product_ids = self::factory()->post->create_many( $count, [ 'post_type' => 'product' ] );

		foreach ( $product_ids as $product_id ) {
			wp_set_object_terms( $product_id, 'simple', 'product_type' );

			if ( $virtual ) {
				update_post_meta( $product_id, '_virtual', 'yes' );
			}
		}
	}
}
