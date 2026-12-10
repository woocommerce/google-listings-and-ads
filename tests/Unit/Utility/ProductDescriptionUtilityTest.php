<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Utility;

use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\ProductDescriptionUtility;
use RuntimeException;
use WP_Block_Type_Registry;

/**
 * Class ProductDescriptionUtilityTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Utility
 */
class ProductDescriptionUtilityTest extends UnitTest {

	protected const CONTEXT_BLOCK = 'gla-test/context-probe';

	protected const RAW_MARKUP_BLOCK = 'gla-test/raw-markup';

	protected const THROWING_BLOCK = 'gla-test/throws';

	/** @var int $post_id */
	protected $post_id;

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->post_id = self::factory()->post->create( [ 'post_type' => 'product' ] );

		register_block_type(
			self::CONTEXT_BLOCK,
			[
				'uses_context'    => [ 'postId', 'postType' ],
				'render_callback' => static function ( $attributes, $content, $block ) {
					return sprintf( '<p>%s|%s</p>', $block->context['postId'] ?? '', $block->context['postType'] ?? '' );
				},
			]
		);

		register_block_type(
			self::RAW_MARKUP_BLOCK,
			[
				'render_callback' => static function () {
					return '<p>Text</p><!-- wp:paragraph {"a":1} --><!-- /wp:paragraph -->';
				},
			]
		);

		register_block_type(
			self::THROWING_BLOCK,
			[
				'render_callback' => static function () {
					throw new RuntimeException( 'Block render failed.' );
				},
			]
		);
	}

	/**
	 * Runs after each test is executed.
	 */
	public function tearDown(): void {
		foreach ( [ self::CONTEXT_BLOCK, self::RAW_MARKUP_BLOCK, self::THROWING_BLOCK ] as $block_name ) {
			if ( WP_Block_Type_Registry::get_instance()->is_registered( $block_name ) ) {
				unregister_block_type( $block_name );
			}
		}

		parent::tearDown();
	}

	/**
	 * Create a synced pattern.
	 *
	 * @param string $content Pattern content.
	 * @param string $status  Post status.
	 *
	 * @return int Pattern ID.
	 */
	protected function create_pattern( string $content, string $status = 'publish' ): int {
		return self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_status'  => $status,
				'post_content' => $content,
			]
		);
	}

	public function test_classic_content_is_unchanged() {
		$content = "<p>Classic <strong>text</strong></p>\n<script>alert(1)</script> <!-- a comment -->";

		$this->assertSame( $content, ProductDescriptionUtility::render_blocks( $content, $this->post_id ) );
	}

	public function test_paragraph_block_keeps_text_and_drops_delimiters() {
		$content = "<!-- wp:paragraph -->\n<p>Paragraph text</p>\n<!-- /wp:paragraph -->";

		// Newer WordPress versions add a class to the paragraph. The adapters remove attributes later with wp_kses().
		$this->assertMatchesRegularExpression( '@^<p[^>]*>Paragraph text</p>$@', ProductDescriptionUtility::render_blocks( $content, $this->post_id ) );
	}

	public function test_synced_pattern_is_rendered() {
		$pattern_id = $this->create_pattern( '<!-- wp:paragraph --><p>Pattern text</p><!-- /wp:paragraph -->' );

		$rendered = ProductDescriptionUtility::render_blocks( sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ), $this->post_id );

		$this->assertStringContainsString( 'Pattern text', $rendered );
		$this->assertStringNotContainsString( '<!-- wp:', $rendered );
	}

	public function test_nested_synced_pattern_is_rendered() {
		$inner_id = $this->create_pattern( '<!-- wp:paragraph --><p>Inner text</p><!-- /wp:paragraph -->' );
		$outer_id = $this->create_pattern(
			sprintf( '<!-- wp:paragraph --><p>Outer text</p><!-- /wp:paragraph --><!-- wp:block {"ref":%d} /-->', $inner_id )
		);

		$rendered = ProductDescriptionUtility::render_blocks( sprintf( '<!-- wp:block {"ref":%d} /-->', $outer_id ), $this->post_id );

		$this->assertStringContainsString( 'Outer text', $rendered );
		$this->assertStringContainsString( 'Inner text', $rendered );
		$this->assertStringNotContainsString( '<!-- wp:', $rendered );
	}

	public function test_self_referencing_synced_pattern_finishes() {
		$pattern_id = $this->create_pattern( '' );
		wp_update_post(
			[
				'ID'           => $pattern_id,
				'post_content' => sprintf( '<!-- wp:paragraph --><p>Loop text</p><!-- /wp:paragraph --><!-- wp:block {"ref":%d} /-->', $pattern_id ),
			]
		);

		$rendered = ProductDescriptionUtility::render_blocks( sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ), $this->post_id );

		$this->assertStringContainsString( 'Loop text', $rendered );
		$this->assertStringNotContainsString( '<!-- wp:', $rendered );
	}

	public function test_draft_synced_pattern_renders_empty() {
		$pattern_id = $this->create_pattern( '<!-- wp:paragraph --><p>Draft text</p><!-- /wp:paragraph -->', 'draft' );

		$this->assertSame( '', ProductDescriptionUtility::render_blocks( sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ), $this->post_id ) );
	}

	public function test_dynamic_block_gets_post_context() {
		$rendered = ProductDescriptionUtility::render_blocks( '<!-- wp:gla-test/context-probe /-->', $this->post_id );

		$this->assertSame( sprintf( '<p>%d|product</p>', $this->post_id ), $rendered );
	}

	public function test_dynamic_block_in_synced_pattern_gets_post_context() {
		$pattern_id = $this->create_pattern( '<!-- wp:gla-test/context-probe /-->' );

		$rendered = ProductDescriptionUtility::render_blocks( sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id ), $this->post_id );

		$this->assertStringContainsString( sprintf( '<p>%d|product</p>', $this->post_id ), $rendered );
	}

	public function test_dynamic_block_ignores_global_post() {
		global $post;
		$previous_post = $post;
		$post          = get_post( self::factory()->post->create() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$rendered = ProductDescriptionUtility::render_blocks( '<!-- wp:gla-test/context-probe /-->', $this->post_id );

		$post = $previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame( sprintf( '<p>%d|product</p>', $this->post_id ), $rendered );
	}

	public function test_context_filter_is_removed_after_rendering() {
		$before = has_filter( 'render_block_context' );

		ProductDescriptionUtility::render_blocks( '<!-- wp:gla-test/context-probe /-->', $this->post_id );

		$this->assertSame( $before, has_filter( 'render_block_context' ) );
	}

	public function test_script_and_style_are_removed_from_block_content() {
		$content = '<!-- wp:html --><p>Text</p><script>alert(1)</script><style>p{color:red}</style><!-- /wp:html -->';

		$this->assertSame( '<p>Text</p>', ProductDescriptionUtility::render_blocks( $content, $this->post_id ) );
	}

	public function test_leftover_block_delimiters_are_removed() {
		$this->assertSame( '<p>Text</p>', ProductDescriptionUtility::render_blocks( '<!-- wp:gla-test/raw-markup /-->', $this->post_id ) );
	}

	public function test_block_that_throws_falls_back_to_original_content() {
		$exceptions = [];
		$log        = static function ( $exception ) use ( &$exceptions ) {
			$exceptions[] = $exception;
		};
		add_action( 'woocommerce_gla_exception', $log );

		$before  = has_filter( 'render_block_context' );
		$content = '<!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph --><!-- wp:gla-test/throws /-->';

		$rendered = ProductDescriptionUtility::render_blocks( $content, $this->post_id );

		remove_action( 'woocommerce_gla_exception', $log );

		$this->assertSame( '<p>Before</p>', $rendered );
		$this->assertCount( 1, $exceptions );
		$this->assertInstanceOf( RuntimeException::class, $exceptions[0] );
		$this->assertSame( $before, has_filter( 'render_block_context' ) );
	}
}
