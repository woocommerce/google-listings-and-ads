<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Product;

use Automattic\WooCommerce\GoogleListingsAndAds\DB\Table\MerchantIssueTable;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductAbilityFields;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductMetaHandler;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\ContainerAwareUnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Product;

/**
 * Class ProductAbilityFieldsTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Product
 */
class ProductAbilityFieldsTest extends ContainerAwareUnitTest {

	/** @var ProductAbilityFields $fields */
	protected $fields;

	/** @var MockObject|MerchantIssueTable $issue_table */
	protected $issue_table;

	public function test_attribute_write_stays_in_memory_until_the_save() {
		$product = WC_Helper_Product::create_simple_product();
		$field   = $this->get_field( 'multipack' );

		$field['stage_callback']( $product, 3 );

		$this->assertSame( 3, $field['get_callback']( $product ) );
		$this->assertEmpty( get_post_meta( $product->get_id(), '_wc_gla_multipack', true ) );

		$field['stage_callback']( $product, null );

		$this->assertNull( $field['get_callback']( $product ) );
	}

	public function test_gtin_reports_the_woocommerce_value_before_the_older_attribute() {
		$product = WC_Helper_Product::create_simple_product();
		$field   = $this->get_field( 'gtin' );

		$product->update_meta_data( '_wc_gla_gtin', '12345670' );
		$this->assertSame( '12345670', $field['get_callback']( $product ) );

		$product->set_global_unique_id( '4006381-333931' );
		$this->assertSame( '4006381333931', $field['get_callback']( $product ) );
	}

	public function test_fields_that_woocommerce_replaces_are_read_only() {
		foreach ( [ 'gtin', 'mpn' ] as $name ) {
			$this->assertArrayNotHasKey( 'input_schema', $this->get_field( $name ) );
			$this->assertArrayNotHasKey( 'stage_callback', $this->get_field( $name ) );
		}
	}

	public function test_availability_date_is_stored_in_utc() {
		$product = WC_Helper_Product::create_simple_product();
		$field   = $this->get_field( 'availability_date' );

		$field['stage_callback']( $product, '2030-01-01T00:00:00' );
		$this->assertSame( '2030-01-01T00:00:00+00:00', $field['get_callback']( $product ) );

		$field['stage_callback']( $product, '2030-01-01T00:00:00+03:00' );
		$this->assertSame( '2029-12-31T21:00:00+00:00', $field['get_callback']( $product ) );
	}

	public function test_variation_only_accepts_the_visibility_of_its_parent() {
		$variable  = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );
		$field     = $this->get_field( 'visibility' );

		$this->assertNull( $field['validate_callback']( $variation, 'sync-and-show' ) );
		$this->assertSame( 'visibility_on_parent', $field['validate_callback']( $variation, 'dont-sync-and-show' )->get_error_code() );
		$this->assertNull( $field['validate_callback']( $variable, 'dont-sync-and-show' ) );
	}

	public function test_sync_errors_include_the_errors_of_the_variations() {
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data(
			'_wc_gla_errors',
			[
				'image' => 'Image is required.',
				123     => [ 'price' => 'Price is required.' ],
				124     => [ 'price' => 'Price is required.' ],
			]
		);

		$this->assertSame( [ 'Image is required.', 'Price is required.' ], $this->get_field( 'sync_errors' )['get_callback']( $product ) );
	}

	public function test_hiding_a_product_deletes_its_issues_and_those_of_its_variations() {
		$variable = WC_Helper_Product::create_variation_product();
		$deleted  = [];
		$this->issue_table->method( 'exists' )->willReturn( true );
		$this->issue_table->method( 'delete_specific_product_issues' )->willReturnCallback(
			function ( array $ids, string $source = 'mc' ) use ( &$deleted ) {
				$deleted[ $source ] = $ids;
			}
		);
		$after_save = $this->get_field( 'visibility' )['after_save_callback'];

		$after_save( $variable, 'sync-and-show' );
		$after_save( $variable, null );
		$this->assertSame( [], $deleted );

		$after_save( $variable, 'dont-sync-and-show' );
		$ids = array_merge( [ $variable->get_id() ], $variable->get_children() );
		$this->assertSame(
			[
				'mc'       => $ids,
				'pre-sync' => $ids,
			],
			$deleted
		);
	}

	public function test_no_query_runs_while_the_issues_table_does_not_exist() {
		$product = WC_Helper_Product::create_simple_product();
		$this->issue_table->expects( $this->once() )->method( 'exists' )->willReturn( false );
		$this->issue_table->expects( $this->never() )->method( 'get_product_issues' );
		$this->issue_table->expects( $this->never() )->method( 'get_product_ids_with_issues' );
		$this->issue_table->expects( $this->never() )->method( 'delete_specific_product_issues' );

		$this->assertNull( $this->get_field( 'merchant_issues' )['get_callback']( $product, null ) );
		$this->assertSame( [ 'include_ids' => [] ], $this->get_filter( 'has_issues' )( true ) );
		$this->get_field( 'visibility' )['after_save_callback']( $product, 'dont-sync-and-show' );
	}

	public function test_status_filter_matches_products_without_the_meta_only_for_the_default_value() {
		$this->assertCount( 1, $this->get_filter( 'sync_status' )( 'synced' )['meta_query'] );

		$unsynced = $this->get_filter( 'sync_status' )( 'not-synced' )['meta_query'];
		$this->assertSame( 'OR', $unsynced['relation'] );
		$this->assertSame( 'NOT EXISTS', $unsynced[1]['compare'] );
	}

	public function test_missing_attributes_filter_also_checks_the_woocommerce_fields() {
		$clauses = $this->get_filter( 'missing_attributes' )( [ 'gtin', 'mpn', 'availability_date' ] )['meta_query'];

		$this->assertSame( [ '_wc_gla_gtin', '_global_unique_id' ], [ $clauses[0][0][0]['key'], $clauses[0][1][0]['key'] ] );
		$this->assertSame( [ '_wc_gla_mpn', '_mpn' ], [ $clauses[1][0][0]['key'], $clauses[1][1][0]['key'] ] );
		$this->assertSame( '_wc_gla_availabilityDate', $clauses[2][0]['key'] );
	}

	/**
	 * Get a field by name.
	 *
	 * @param string $name Field name.
	 *
	 * @return array
	 */
	protected function get_field( string $name ): array {
		return array_column( $this->fields->get_fields(), null, 'field' )[ $name ];
	}

	/**
	 * Get a filter callback by name.
	 *
	 * @param string $name Filter name.
	 *
	 * @return callable
	 */
	protected function get_filter( string $name ): callable {
		return array_column( $this->fields->get_filters(), 'callback', 'filter' )[ $name ];
	}

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->issue_table = $this->createMock( MerchantIssueTable::class );
		$this->fields      = new ProductAbilityFields(
			$this->container->get( AttributeManager::class ),
			$this->container->get( ProductHelper::class ),
			$this->container->get( ProductMetaHandler::class ),
			$this->issue_table
		);
	}
}
