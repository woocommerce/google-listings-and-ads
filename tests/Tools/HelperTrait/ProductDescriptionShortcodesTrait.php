<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait;

use WC_Helper_Product;
use WC_Product;

/**
 * Trait ProductDescriptionShortcodesTrait
 *
 * Shared tests for how a product adapter handles shortcodes in product descriptions.
 * The test class must call remove_description_shortcodes() in its tearDown().
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait
 */
trait ProductDescriptionShortcodesTrait {

	/**
	 * Gets the description the adapter builds for a product.
	 *
	 * @param WC_Product      $product        Product to adapt.
	 * @param WC_Product|null $parent_product Parent product for a variation.
	 *
	 * @return string
	 */
	abstract protected function get_adapted_description( WC_Product $product, ?WC_Product $parent_product = null ): string;

	public function test_description_drops_tags_of_unregistered_shortcodes() {
		$product = $this->create_product_with_description( $this->get_page_builder_description( 'Page builder text' ) );

		$this->assertSame( '<p>Page builder text</p>', $this->get_adapted_description( $product ) );
	}

	public function test_description_drops_tags_of_unregistered_shortcodes_when_shortcodes_are_applied() {
		add_filter( 'woocommerce_gla_product_description_apply_shortcodes', '__return_true' );

		$product = $this->create_product_with_description( $this->get_page_builder_description( 'Page builder text' ) );

		$this->assertSame( '<p>Page builder text</p>', $this->get_adapted_description( $product ) );
	}

	public function test_description_keeps_text_in_square_brackets() {
		$description = 'Mug [Limited edition] in sizes [S/M/L], see note [1].';

		$product = $this->create_product_with_description( $description );

		$this->assertSame( $description, $this->get_adapted_description( $product ) );
	}

	public function test_description_strips_registered_shortcode_next_to_unregistered_ones() {
		$this->register_description_shortcode();

		$product = $this->create_product_with_description(
			'Intro [gla_test_registered]Inner[/gla_test_registered] ' . $this->get_page_builder_description( 'Page builder text' )
		);

		$this->assertSame( 'Intro  <p>Page builder text</p>', $this->get_adapted_description( $product ) );
	}

	public function test_description_applies_registered_shortcode_next_to_unregistered_ones() {
		$this->register_description_shortcode();
		add_filter( 'woocommerce_gla_product_description_apply_shortcodes', '__return_true' );

		$product = $this->create_product_with_description(
			'Intro [gla_test_registered]Inner[/gla_test_registered] ' . $this->get_page_builder_description( 'Page builder text' )
		);

		$this->assertSame( 'Intro Rendered Inner <p>Page builder text</p>', $this->get_adapted_description( $product ) );
	}

	public function test_description_keeps_text_of_registered_page_builder_shortcodes() {
		$this->register_page_builder_shortcodes();

		$product = $this->create_product_with_description( $this->get_page_builder_description( 'Page builder text' ) );

		$this->assertSame( '<p>Page builder text</p>', $this->get_adapted_description( $product ) );
	}

	public function test_description_strips_registered_shortcode_inside_registered_page_builder_shortcodes() {
		$this->register_page_builder_shortcodes();
		$this->register_description_shortcode();

		$product = $this->create_product_with_description(
			$this->get_page_builder_description( 'Page builder text[gla_test_registered] for members[/gla_test_registered]' )
		);

		$this->assertSame( '<p>Page builder text</p>', $this->get_adapted_description( $product ) );
	}

	public function test_description_strips_text_in_registered_shortcode_that_has_a_shortcode_inside() {
		$this->register_description_shortcode();

		$product = $this->create_product_with_description(
			'[gla_test_registered level="gold"]Wholesale price: 5 EUR [gla_test_inline]bold[/gla_test_inline][/gla_test_registered]'
		);

		$this->assertSame( '', $this->get_adapted_description( $product ) );
	}

	public function test_variation_description_drops_tags_of_unregistered_shortcodes() {
		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_description( $this->get_page_builder_description( 'Parent text' ) );
		$parent->save();

		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_description( $this->get_page_builder_description( 'Variation text' ) );
		$variation->save();

		$this->assertSame( '<p>Parent text</p>' . PHP_EOL . '<p>Variation text</p>', $this->get_adapted_description( $variation, $parent ) );
	}

	/**
	 * Gets a description as the page builder of Avada saves it: the text sits inside nested shortcodes.
	 *
	 * These shortcodes are not registered, as in a background sync that runs without the page builder,
	 * unless the test calls register_page_builder_shortcodes().
	 *
	 * @param string $text The text of the description.
	 *
	 * @return string
	 */
	protected function get_page_builder_description( string $text ): string {
		return '[fusion_builder_container type="flex" hide_on_mobile="small-visibility,large-visibility"][fusion_builder_row][fusion_builder_column type="1_1"]'
			. sprintf( '[fusion_text columns=""]<p>%s</p>[/fusion_text]', $text )
			. '[fusion_separator style_type="none" /]'
			. '[/fusion_builder_column][/fusion_builder_row][/fusion_builder_container]';
	}

	/**
	 * Creates a simple product with the given description.
	 *
	 * @param string $description Product description.
	 *
	 * @return WC_Product
	 */
	protected function create_product_with_description( string $description ): WC_Product {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_description( $description );
		$product->save();

		return $product;
	}

	/**
	 * Registers a shortcode that renders its content, as a plugin does in every request.
	 */
	protected function register_description_shortcode(): void {
		add_shortcode(
			'gla_test_registered',
			static function ( $attributes, $content = '' ) {
				return 'Rendered ' . $content;
			}
		);
	}

	/**
	 * Registers the shortcodes of get_page_builder_description(), as in a request that runs with the page builder.
	 */
	protected function register_page_builder_shortcodes(): void {
		foreach ( $this->get_page_builder_shortcodes() as $name ) {
			add_shortcode( $name, '__return_empty_string' );
		}
	}

	/**
	 * Gets the names of the shortcodes in get_page_builder_description().
	 *
	 * @return string[]
	 */
	protected function get_page_builder_shortcodes(): array {
		return [ 'fusion_builder_container', 'fusion_builder_row', 'fusion_builder_column', 'fusion_text', 'fusion_separator' ];
	}

	/**
	 * Removes the shortcodes and the filter these tests add.
	 */
	protected function remove_description_shortcodes(): void {
		array_map( 'remove_shortcode', $this->get_page_builder_shortcodes() );
		remove_shortcode( 'gla_test_registered' );
		remove_all_filters( 'woocommerce_gla_product_description_apply_shortcodes' );
	}
}
