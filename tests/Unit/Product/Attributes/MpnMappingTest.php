<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Product\Attributes;

use Automattic\WooCommerce\GoogleListingsAndAds\Product\WCProductAdapter;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\CoreMpnProductStub;
use WC_Helper_Product;
use WC_Product;

/**
 * Class MpnMappingTest
 *
 * Unit tests to confirm that the MPN value is mapped correctly.
 * The value should be prioritised in the following order:
 *
 * 1. Filter:                 woocommerce_gla_product_attribute_values
 * 2. WooCommerce Core:       MPN
 * 3. Google for WooCommerce: MPN attribute
 * 4. Google for WooCommerce: Attribute mapping rules
 */
class MpnMappingTest extends UnitTest {

	/** @var string $core_mpn Mock value to be used as the core MPN field. */
	private $core_mpn = 'CORE-MPN-1';

	/** @var string $gla_mpn Mock value to be used as the Google for WooCommerce MPN field. */
	private $gla_mpn = 'gla-mpn-field';

	/** @var string $mapping_mpn Mock value to be used as the attribute mapping rule MPN value. */
	private $mapping_mpn = 'gla-attribute-mapping-mpn';

	public function test_mpn_populated_from_core_mpn_over_all_other_sources() {
		$product = $this->get_product_with_core_mpn( $this->core_mpn );

		$adapter = $this->map( $product, $this->get_all_sources() );

		$this->assertEquals( $this->core_mpn, $adapter->getMpn() );
	}

	public function test_core_mpn_is_trimmed() {
		$product = $this->get_product_with_core_mpn( "  {$this->core_mpn} " );

		$adapter = $this->map( $product, [] );

		$this->assertEquals( $this->core_mpn, $adapter->getMpn() );
	}

	public function test_whitespace_core_mpn_does_not_override_gla_mpn() {
		$product = $this->get_product_with_core_mpn( '   ' );

		$adapter = $this->map( $product, $this->get_all_sources() );

		$this->assertEquals( $this->gla_mpn, $adapter->getMpn() );
	}

	public function test_mpn_populated_from_gla_attribute_when_core_mpn_empty() {
		$product = $this->get_product_with_core_mpn( '' );

		$adapter = $this->map( $product, $this->get_all_sources() );

		$this->assertEquals( $this->gla_mpn, $adapter->getMpn() );
	}

	public function test_mpn_populated_from_attribute_mapping_rules_when_no_other_source() {
		$product = $this->get_product_with_core_mpn( '' );

		$adapter = $this->map( $product, [ 'mapping_rules' => $this->get_all_sources()['mapping_rules'] ] );

		$this->assertEquals( $this->mapping_mpn, $adapter->getMpn() );
	}

	public function test_core_mpn_overrides_attribute_value_filter() {
		add_filter(
			'woocommerce_gla_product_attribute_value_mpn',
			function () {
				return 'filtered-attribute-value';
			}
		);
		$product = $this->get_product_with_core_mpn( $this->core_mpn );

		$adapter = $this->map( $product, [ 'gla_attributes' => [ 'mpn' => 'placeholder' ] ] );

		$this->assertEquals( $this->core_mpn, $adapter->getMpn() );
	}

	public function test_attribute_values_filter_overrides_core_mpn() {
		add_filter(
			'woocommerce_gla_product_attribute_values',
			function () {
				return [ 'mpn' => 'FILTERED' ];
			}
		);
		$product = $this->get_product_with_core_mpn( $this->core_mpn );

		$adapter = $this->map( $product, [] );

		$this->assertEquals( 'FILTERED', $adapter->getMpn() );
	}

	public function test_mpn_falls_back_without_core_mpn_method() {
		$product = WC_Helper_Product::create_simple_product( false );
		if ( method_exists( $product, 'get_mpn' ) ) {
			$this->markTestSkipped( 'Core MPN is available in this WooCommerce version.' );
		}

		$adapter = $this->map( $product, $this->get_all_sources() );

		$this->assertEquals( $this->gla_mpn, $adapter->getMpn() );
	}

	public function test_mpn_from_real_core_field() {
		$product = WC_Helper_Product::create_simple_product( false );
		if ( ! method_exists( $product, 'set_mpn' ) ) {
			$this->markTestSkipped( 'Core MPN requires WooCommerce 11.4+.' );
		}
		$product->set_mpn( $this->core_mpn );

		$adapter = $this->map( $product, $this->get_all_sources() );

		$this->assertEquals( $this->core_mpn, $adapter->getMpn() );
	}

	public function test_non_scalar_core_mpn_is_ignored() {
		$product                 = $this->get_product_with_core_mpn( '' );
		$product->core_mpn_value = [ 'ABC-1' ];

		$adapter = $this->map( $product, $this->get_all_sources() );

		$this->assertEquals( $this->gla_mpn, $adapter->getMpn() );
	}

	public function test_variation_uses_its_own_core_mpn() {
		$parent = WC_Helper_Product::create_variation_product();
		if ( ! method_exists( $parent, 'set_mpn' ) ) {
			$this->markTestSkipped( 'Core MPN requires WooCommerce 11.4+.' );
		}
		$parent->set_mpn( 'PARENT-MPN' );
		$parent->save();
		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_mpn( 'V-1' );
		$variation->save();

		$adapter = $this->map( $variation, [ 'parent_wc_product' => $parent ] );

		$this->assertEquals( 'V-1', $adapter->getMpn() );
	}

	public function test_variation_does_not_inherit_parent_core_mpn() {
		$parent = WC_Helper_Product::create_variation_product();
		if ( ! method_exists( $parent, 'set_mpn' ) ) {
			$this->markTestSkipped( 'Core MPN requires WooCommerce 11.4+.' );
		}
		$parent->set_mpn( 'PARENT-MPN' );
		$parent->save();
		$variation = wc_get_product( $parent->get_children()[0] );

		$adapter = $this->map( $variation, [ 'parent_wc_product' => $parent ] );

		$this->assertEmpty( $adapter->getMpn() );
	}

	/**
	 * @param WC_Product $product
	 * @param array      $properties
	 *
	 * @return WCProductAdapter
	 */
	private function map( $product, array $properties ): WCProductAdapter {
		$adapter = new WCProductAdapter();
		$adapter->mapTypes(
			array_merge(
				[
					'wc_product'    => $product,
					'targetCountry' => 'US',
				],
				$properties
			)
		);

		return $adapter;
	}

	/**
	 * @return array
	 */
	private function get_all_sources(): array {
		return [
			'mapping_rules'  => [
				[
					'attribute'               => 'mpn',
					'source'                  => 'product:sku',
					'category_condition_type' => 'all',
					'categories'              => '',
				],
			],
			'gla_attributes' => [
				'mpn' => $this->gla_mpn,
			],
		];
	}

	/**
	 * Returns an unsaved simple product whose core MPN getter returns the given value,
	 * regardless of the WooCommerce version under test.
	 *
	 * @param string $core_mpn
	 *
	 * @return CoreMpnProductStub
	 */
	private function get_product_with_core_mpn( string $core_mpn ): CoreMpnProductStub {
		$product = new CoreMpnProductStub();

		$product->core_mpn_value = $core_mpn;
		$product->set_props(
			[
				'name'          => 'Dummy Product',
				'regular_price' => 10,
				'price'         => 10,
				'sku'           => $this->mapping_mpn,
			]
		);

		return $product;
	}
}
