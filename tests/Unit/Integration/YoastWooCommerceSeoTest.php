<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Integration;

use Automattic\WooCommerce\GoogleListingsAndAds\Integration\YoastWooCommerceSeo;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\WCProductAdapter;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use WC_Helper_Product;

/**
 * Class YoastWooCommerceSeoTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Integration
 */
class YoastWooCommerceSeoTest extends UnitTest {

	/** @var YoastWooCommerceSeo $integration */
	protected $integration;

	protected const TEST_MPN  = '1234567';
	protected const TEST_GTIN = '34567890';

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->integration = new YoastWooCommerceSeo();
		$this->integration->init();
	}

	public function test_mpn_options() {
		$options = apply_filters( 'woocommerce_gla_product_attribute_value_options_mpn', [] );
		$this->assertEquals(
			[ 'yoast_seo' => 'From Yoast WooCommerce SEO' ],
			$options
		);
	}

	public function test_gtin_options() {
		$options = apply_filters( 'woocommerce_gla_product_attribute_value_options_gtin', [] );
		$this->assertEquals(
			[ 'yoast_seo' => 'From Yoast WooCommerce SEO' ],
			$options
		);
	}

	public function test_get_mpn() {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->update_meta_data(
			'wpseo_global_identifier_values',
			[ 'mpn' => self::TEST_MPN ]
		);
		$product->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'     => $product,
				'gla_attributes' => [ 'mpn' => 'yoast_seo' ],
				'targetCountry'  => 'US',
			]
		);

		$this->assertEquals( self::TEST_MPN, $adapted_product->getMpn() );
	}

	public function test_mpn_migration_value_resolves_the_yoast_placeholder() {
		$product = $this->create_product_with_yoast_mpn();

		$this->assertEquals( self::TEST_MPN, apply_filters( 'woocommerce_gla_mpn_migration_value', 'yoast_seo', $product ) );
	}

	public function test_mpn_migration_value_resolves_the_yoast_mapping_source() {
		$product = $this->create_product_with_yoast_mpn();

		$this->assertEquals( self::TEST_MPN, apply_filters( 'woocommerce_gla_mpn_migration_value', 'yoast_seo:mpn', $product ) );
	}

	public function test_mpn_migration_value_uses_the_yoast_mpn_when_empty() {
		$product = $this->create_product_with_yoast_mpn();

		$this->assertEquals( self::TEST_MPN, apply_filters( 'woocommerce_gla_mpn_migration_value', null, $product ) );
		$this->assertEquals( self::TEST_MPN, apply_filters( 'woocommerce_gla_mpn_migration_value', '', $product ) );
		$this->assertEquals( self::TEST_MPN, apply_filters( 'woocommerce_gla_mpn_migration_value', '  ', $product ) );
	}

	public function test_mpn_migration_value_stays_empty_without_a_yoast_mpn() {
		$product = WC_Helper_Product::create_simple_product();

		$this->assertNull( apply_filters( 'woocommerce_gla_mpn_migration_value', null, $product ) );
		$this->assertNull( apply_filters( 'woocommerce_gla_mpn_migration_value', '', $product ) );
	}

	public function test_mpn_migration_value_resolves_the_yoast_mpn_of_a_variation_parent() {
		$variable = WC_Helper_Product::create_variation_product();
		$variable->update_meta_data( 'wpseo_global_identifier_values', [ 'mpn' => self::TEST_MPN ] );
		$variable->save();
		$variation = wc_get_product( $variable->get_children()[0] );

		$this->assertEquals( self::TEST_MPN, apply_filters( 'woocommerce_gla_mpn_migration_value', 'yoast_seo', $variation ) );
	}

	public function test_mpn_migration_value_keeps_a_real_value() {
		$product = $this->create_product_with_yoast_mpn();

		$this->assertEquals( 'XYZ', apply_filters( 'woocommerce_gla_mpn_migration_value', 'XYZ', $product ) );
	}

	public function test_mpn_migration_value_keeps_a_real_value_that_starts_like_the_placeholder() {
		$product = $this->create_product_with_yoast_mpn();

		$this->assertEquals( 'yoast_seo-123', apply_filters( 'woocommerce_gla_mpn_migration_value', 'yoast_seo-123', $product ) );
	}

	public function test_mpn_migration_value_ignores_a_value_without_a_product() {
		$this->assertEquals( 'yoast_seo', apply_filters( 'woocommerce_gla_mpn_migration_value', 'yoast_seo', null ) );
	}

	public function test_get_gtin() {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->update_meta_data(
			'wpseo_global_identifier_values',
			[ 'gtin8' => self::TEST_GTIN ]
		);
		$product->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'     => $product,
				'gla_attributes' => [ 'gtin' => 'yoast_seo' ],
				'targetCountry'  => 'US',
			]
		);

		$this->assertEquals( self::TEST_GTIN, $adapted_product->getGtin() );
	}

	public function test_get_gtin_no_meta() {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'     => $product,
				'gla_attributes' => [ 'gtin' => 'yoast_seo' ],
				'targetCountry'  => 'US',
			]
		);

		$this->assertNull( $adapted_product->getGtin() );
	}

	public function test_get_gtin_variation_product() {
		$variable  = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );

		// Set identifier in variation meta.
		$variation->update_meta_data(
			'wpseo_variation_global_identifiers_values',
			[ 'gtin8' => self::TEST_GTIN ]
		);
		$variation->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $variation,
				'parent_wc_product' => $variable,
				'gla_attributes'    => [ 'gtin' => 'yoast_seo' ],
				'targetCountry'     => 'US',
			]
		);

		$this->assertEquals( self::TEST_GTIN, $adapted_product->getGtin() );
	}

	public function test_get_gtin_variation_product_parent_fallback() {
		$variable  = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );

		// Set identifier meta in parent product.
		$variable->update_meta_data(
			'wpseo_global_identifier_values',
			[ 'gtin8' => self::TEST_GTIN ]
		);
		$variable->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $variation,
				'parent_wc_product' => $variable,
				'gla_attributes'    => [ 'gtin' => 'yoast_seo' ],
				'targetCountry'     => 'US',
			]
		);

		$this->assertEquals( self::TEST_GTIN, $adapted_product->getGtin() );
	}

	public function test_get_gtin_variation_product_parent_fallback_empty_array() {
		$variable  = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );

		// Set empty set of identifiers in variation meta.
		$variation->update_meta_data(
			'wpseo_variation_global_identifiers_values',
			[
				'gtin8'  => '',
				'gtin13' => '',
			]
		);
		$variation->save();

		// Set identifier meta in parent product.
		$variable->update_meta_data(
			'wpseo_global_identifier_values',
			[ 'gtin8' => self::TEST_GTIN ]
		);
		$variable->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $variation,
				'parent_wc_product' => $variable,
				'gla_attributes'    => [ 'gtin' => 'yoast_seo' ],
				'targetCountry'     => 'US',
			]
		);

		$this->assertEquals( self::TEST_GTIN, $adapted_product->getGtin() );
	}

	public function test_get_gtin_multiple_products() {
		$product_one = WC_Helper_Product::create_simple_product( false );
		$product_one->update_meta_data(
			'wpseo_global_identifier_values',
			[ 'gtin8' => self::TEST_GTIN ]
		);
		$product_one->save();
		$adapted_one = new WCProductAdapter(
			[
				'wc_product'     => $product_one,
				'gla_attributes' => [ 'gtin' => 'yoast_seo' ],
				'targetCountry'  => 'US',
			]
		);

		$product_two = WC_Helper_Product::create_simple_product( false );
		$product_two->update_meta_data(
			'wpseo_global_identifier_values',
			[ 'gtin8' => '78901234' ]
		);
		$product_two->save();
		$adapted_two = new WCProductAdapter(
			[
				'wc_product'     => $product_two,
				'gla_attributes' => [ 'gtin' => 'yoast_seo' ],
				'targetCountry'  => 'US',
			]
		);

		$this->assertEquals( self::TEST_GTIN, $adapted_one->getGtin() );
		$this->assertEquals( '78901234', $adapted_two->getGtin() );
	}

	/**
	 * @return \WC_Product A simple product with an MPN in Yoast WooCommerce SEO.
	 */
	private function create_product_with_yoast_mpn() {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->update_meta_data( 'wpseo_global_identifier_values', [ 'mpn' => self::TEST_MPN ] );
		$product->save();

		return $product;
	}
}
