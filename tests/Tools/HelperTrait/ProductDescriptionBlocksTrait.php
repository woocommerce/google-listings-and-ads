<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait;

use WC_Helper_Product;
use WC_Product;
use WP_Block_Type_Registry;

/**
 * Trait ProductDescriptionBlocksTrait
 *
 * Shared tests for how a product adapter renders blocks in product descriptions.
 * The test class must call unregister_context_block() in its tearDown().
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait
 */
trait ProductDescriptionBlocksTrait {

	/**
	 * Gets the description the adapter builds for a product.
	 *
	 * @param WC_Product      $product        Product to adapt.
	 * @param WC_Product|null $parent_product Parent product for a variation.
	 *
	 * @return string
	 */
	abstract protected function get_adapted_description( WC_Product $product, ?WC_Product $parent_product = null ): string;

	public function test_description_renders_synced_pattern() {
		$pattern_id = $this->create_synced_pattern( '<!-- wp:paragraph --><p>Pattern text</p><!-- /wp:paragraph -->' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_description( sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ) );
		$product->save();

		$description = $this->get_adapted_description( $product );

		$this->assertSame( '<p>Pattern text</p>', $description );
		$this->assertStringNotContainsString( '<!-- wp:', $description );
	}

	public function test_description_renders_nested_synced_pattern() {
		$inner_id = $this->create_synced_pattern( '<!-- wp:paragraph --><p>Inner text</p><!-- /wp:paragraph -->' );
		$outer_id = $this->create_synced_pattern(
			sprintf( '<!-- wp:paragraph --><p>Outer text</p><!-- /wp:paragraph --><!-- wp:block {"ref":%d} /-->', $inner_id )
		);

		$product = WC_Helper_Product::create_simple_product();
		$product->set_description( sprintf( '<!-- wp:block {"ref":%d} /-->', $outer_id ) );
		$product->save();

		$description = $this->get_adapted_description( $product );

		$this->assertStringContainsString( 'Outer text', $description );
		$this->assertStringContainsString( 'Inner text', $description );
		$this->assertStringNotContainsString( '<!-- wp:', $description );
	}

	public function test_description_with_self_referencing_synced_pattern_finishes() {
		$pattern_id = $this->create_synced_pattern( '' );
		wp_update_post(
			[
				'ID'           => $pattern_id,
				'post_content' => sprintf( '<!-- wp:paragraph --><p>Loop text</p><!-- /wp:paragraph --><!-- wp:block {"ref":%d} /-->', $pattern_id ),
			]
		);

		$product = WC_Helper_Product::create_simple_product();
		$product->set_description( sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ) );
		$product->save();

		$description = $this->get_adapted_description( $product );

		$this->assertStringContainsString( 'Loop text', $description );
		$this->assertStringNotContainsString( '<!-- wp:', $description );
	}

	public function test_description_with_draft_synced_pattern_is_empty() {
		$pattern_id = $this->create_synced_pattern( '<!-- wp:paragraph --><p>Draft text</p><!-- /wp:paragraph -->', 'draft' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_description( sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ) );
		$product->save();

		$this->assertSame( '', $this->get_adapted_description( $product ) );
	}

	public function test_description_dynamic_block_gets_product_context() {
		$this->register_context_block();

		$product = WC_Helper_Product::create_simple_product();
		$product->set_description( '<!-- wp:gla-test/context-probe /-->' );
		$product->save();

		$this->assertSame( sprintf( '<p>%d|product</p>', $product->get_id() ), $this->get_adapted_description( $product ) );
	}

	public function test_description_paragraph_block_keeps_text_and_drops_delimiters() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_description( "<!-- wp:paragraph -->\n<p>Paragraph text</p>\n<!-- /wp:paragraph -->" );
		$product->save();

		$this->assertSame( '<p>Paragraph text</p>', $this->get_adapted_description( $product ) );
	}

	public function test_classic_description_is_unchanged_by_block_rendering() {
		$classic = "<p>Classic <strong>text</strong></p>\n<p>Second line</p>";

		$product = WC_Helper_Product::create_simple_product();
		$product->set_description( $classic );
		$product->save();

		$this->assertSame( $classic, $this->get_adapted_description( $product ) );
	}

	public function test_variation_description_renders_parent_and_variation_blocks_separately() {
		$pattern_id = $this->create_synced_pattern( '<!-- wp:paragraph --><p>Parent pattern text</p><!-- /wp:paragraph -->' );

		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_description( sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ) );
		$parent->save();

		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_description( 'Variation text' );
		$variation->save();

		$this->assertSame( '<p>Parent pattern text</p>' . PHP_EOL . 'Variation text', $this->get_adapted_description( $variation, $parent ) );
	}

	public function test_variation_description_blocks_get_their_own_product_context() {
		$this->register_context_block();

		$parent = WC_Helper_Product::create_variation_product();
		$parent->set_description( '<!-- wp:gla-test/context-probe /-->' );
		$parent->save();

		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_description( '<!-- wp:gla-test/context-probe /-->' );
		$variation->save();

		$this->assertSame(
			sprintf( '<p>%d|product</p>', $parent->get_id() ) . PHP_EOL . sprintf( '<p>%d|product_variation</p>', $variation->get_id() ),
			$this->get_adapted_description( $variation, $parent )
		);
	}

	public function test_short_description_with_blocks_is_rendered() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_description( '' );
		$product->set_short_description( '<!-- wp:paragraph --><p>Short block text</p><!-- /wp:paragraph -->' );
		$product->save();

		$this->assertSame( '<p>Short block text</p>', $this->get_adapted_description( $product ) );
	}

	public function test_rendered_block_description_is_trimmed_to_5000_chars() {
		$long_text = str_repeat( 'a', 6000 );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_description( sprintf( '<!-- wp:paragraph --><p>%s</p><!-- /wp:paragraph -->', $long_text ) );
		$product->save();

		$description = $this->get_adapted_description( $product );

		$this->assertSame( 5000, mb_strlen( $description, 'utf-8' ) );
		$this->assertSame( '<p>' . str_repeat( 'a', 4997 ), $description );
	}

	/**
	 * Creates a synced pattern.
	 *
	 * @param string $content Pattern content.
	 * @param string $status  Pattern post status.
	 *
	 * @return int Pattern ID.
	 */
	protected function create_synced_pattern( string $content, string $status = 'publish' ): int {
		return self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => $status,
				'post_content' => $content,
			]
		);
	}

	/**
	 * Registers a dynamic test block that prints its postId and postType context.
	 */
	protected function register_context_block(): void {
		register_block_type(
			'gla-test/context-probe',
			[
				'uses_context'    => [ 'postId', 'postType' ],
				'render_callback' => static function ( $attributes, $content, $block ) {
					return sprintf( '<p>%s|%s</p>', $block->context['postId'] ?? '', $block->context['postType'] ?? '' );
				},
			]
		);
	}

	/**
	 * Unregisters the dynamic test block if a test registered it.
	 */
	protected function unregister_context_block(): void {
		if ( WP_Block_Type_Registry::get_instance()->is_registered( 'gla-test/context-probe' ) ) {
			unregister_block_type( 'gla-test/context-probe' );
		}
	}
}
