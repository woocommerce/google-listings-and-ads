<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Utility;

use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\ProductDescriptionUtility;
use Error;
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

	protected const ERROR_BLOCK = 'gla-test/errors';

	protected const REGISTERED_SHORTCODE = 'gla_test_registered';

	protected const REGISTERED_WRAPPER_SHORTCODE = 'gla_test_wrapper';

	protected const PAGE_BUILDER_SHORTCODES = [
		'fusion_builder_container',
		'fusion_builder_row',
		'fusion_builder_column',
		'fusion_text',
		'vc_row',
		'vc_column',
		'vc_column_text',
		'vc_single_image',
		'et_pb_section',
		'et_pb_row',
		'et_pb_column',
		'et_pb_text',
		'av_textblock',
	];

	/** @var array $logged_exceptions Exceptions sent to the exception action. */
	protected $logged_exceptions = [];

	/** @var array $logged_errors Messages sent to the error action. */
	protected $logged_errors = [];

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

		register_block_type(
			self::ERROR_BLOCK,
			[
				'render_callback' => static function () {
					throw new Error( 'Block render error.' );
				},
			]
		);

		$this->logged_exceptions = [];
		$this->logged_errors     = [];
		add_action( 'woocommerce_gla_exception', [ $this, 'log_exception' ] );
		add_action( 'woocommerce_gla_error', [ $this, 'log_error' ] );
	}

	/**
	 * Runs after each test is executed.
	 */
	public function tearDown(): void {
		remove_action( 'woocommerce_gla_exception', [ $this, 'log_exception' ] );
		remove_action( 'woocommerce_gla_error', [ $this, 'log_error' ] );

		foreach ( [ self::CONTEXT_BLOCK, self::RAW_MARKUP_BLOCK, self::THROWING_BLOCK, self::ERROR_BLOCK ] as $block_name ) {
			if ( WP_Block_Type_Registry::get_instance()->is_registered( $block_name ) ) {
				unregister_block_type( $block_name );
			}
		}

		remove_shortcode( self::REGISTERED_SHORTCODE );
		remove_shortcode( self::REGISTERED_WRAPPER_SHORTCODE );
		array_map( 'remove_shortcode', self::PAGE_BUILDER_SHORTCODES );

		parent::tearDown();
	}

	/**
	 * Records an exception sent to the exception action.
	 *
	 * @param mixed $exception The logged exception.
	 */
	public function log_exception( $exception ): void {
		$this->logged_exceptions[] = $exception;
	}

	/**
	 * Records a message sent to the error action.
	 *
	 * @param mixed $message The logged message.
	 */
	public function log_error( $message ): void {
		$this->logged_errors[] = $message;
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

	public function test_block_that_throws_renders_empty_and_is_logged() {
		$callback = WP_Block_Type_Registry::get_instance()->get_registered( self::THROWING_BLOCK )->render_callback;
		$before   = has_filter( 'render_block_context' );
		$content  = '<!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph --><!-- wp:gla-test/throws /-->';

		$rendered = ProductDescriptionUtility::render_blocks( $content, $this->post_id );

		$this->assertMatchesRegularExpression( '@^<p[^>]*>Before</p>$@', $rendered );
		$this->assertCount( 1, $this->logged_exceptions );
		$this->assertInstanceOf( RuntimeException::class, $this->logged_exceptions[0] );
		$this->assertSame( [], $this->logged_errors );
		$this->assertSame( $before, has_filter( 'render_block_context' ) );
		$this->assertSame( $callback, WP_Block_Type_Registry::get_instance()->get_registered( self::THROWING_BLOCK )->render_callback );
	}

	public function test_block_error_is_reported_through_error_action() {
		$rendered = ProductDescriptionUtility::render_blocks( '<!-- wp:gla-test/errors /-->', $this->post_id );

		$this->assertSame( '', $rendered );
		$this->assertSame( [], $this->logged_exceptions );
		$this->assertSame( [ 'Block render error.' ], $this->logged_errors );
	}

	public function test_synced_pattern_renders_again_after_inner_block_throws() {
		$pattern_id = $this->create_pattern( '<!-- wp:paragraph --><p>Pattern text</p><!-- /wp:paragraph --><!-- wp:gla-test/throws /-->' );
		$content    = sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id );

		ProductDescriptionUtility::render_blocks( $content, $this->post_id );
		$second = ProductDescriptionUtility::render_blocks( $content, $this->post_id );

		$this->assertStringContainsString( 'Pattern text', $second );
		$this->assertCount( 2, $this->logged_exceptions );
	}

	public function test_failure_outside_block_rendering_falls_back_to_original_content() {
		$throw = static function () {
			throw new RuntimeException( 'Parser failed.' );
		};
		add_filter( 'block_parser_class', $throw );

		$rendered = ProductDescriptionUtility::render_blocks( '<!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph -->', $this->post_id );

		remove_filter( 'block_parser_class', $throw );

		$this->assertSame( '<p>Before</p>', $rendered );
		$this->assertCount( 1, $this->logged_exceptions );
	}

	/**
	 * @dataProvider block_rendering_filters
	 *
	 * @param string $hook_name Filter that throws.
	 */
	public function test_throwing_block_filter_is_skipped_and_logged( string $hook_name ) {
		$throw = static function () {
			throw new RuntimeException( 'Filter failed.' );
		};
		add_filter( $hook_name, $throw );

		$rendered = ProductDescriptionUtility::render_blocks( '<!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph --><!-- wp:gla-test/context-probe /-->', $this->post_id );

		$this->assertSame( 10, has_filter( $hook_name, $throw ) );
		remove_filter( $hook_name, $throw );

		// The dynamic block output shows rendering continued instead of falling back to the original content.
		$this->assertMatchesRegularExpression( sprintf( '@^<p[^>]*>Before</p><p>%d\|product</p>$@', $this->post_id ), $rendered );
		$this->assertNotEmpty( $this->logged_exceptions );
		$this->assertInstanceOf( RuntimeException::class, $this->logged_exceptions[0] );
	}

	/**
	 * Filters that run while each block renders.
	 *
	 * @return array
	 */
	public function block_rendering_filters(): array {
		return [
			'pre_render_block'     => [ 'pre_render_block' ],
			'render_block_data'    => [ 'render_block_data' ],
			'render_block_context' => [ 'render_block_context' ],
			'render_block'         => [ 'render_block' ],
			'render_block_{name}'  => [ 'render_block_core/paragraph' ],
		];
	}

	public function test_synced_pattern_renders_again_after_inner_block_filter_throws() {
		$pattern_id = $this->create_pattern( '<!-- wp:paragraph --><p>Pattern text</p><!-- /wp:paragraph -->' );
		$content    = sprintf( '<!-- wp:block {"ref":%d} /-->', $pattern_id );
		$throw      = static function () {
			throw new RuntimeException( 'Filter failed.' );
		};
		add_filter( 'render_block_core/paragraph', $throw );

		ProductDescriptionUtility::render_blocks( $content, $this->post_id );

		remove_filter( 'render_block_core/paragraph', $throw );

		$second = ProductDescriptionUtility::render_blocks( $content, $this->post_id );

		$this->assertStringContainsString( 'Pattern text', $second );
		$this->assertCount( 1, $this->logged_exceptions );
	}

	public function test_block_filter_callbacks_are_restored_after_rendering() {
		global $wp_filter;

		$filter = static function ( $content ) {
			return $content;
		};
		add_filter( 'render_block', $filter );

		ProductDescriptionUtility::render_blocks( '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->', $this->post_id );

		$functions = array_column( $wp_filter['render_block']->callbacks[10], 'function' );
		remove_filter( 'render_block', $filter );

		$this->assertContains( $filter, $functions );
	}

	public function test_block_filter_removed_during_rendering_stays_removed() {
		$filter = static function ( $content ) {
			return $content;
		};
		$remove = static function ( $content ) use ( $filter ) {
			remove_filter( 'render_block', $filter, 20 );
			return $content;
		};
		add_filter( 'render_block', $remove, 10 );
		add_filter( 'render_block', $filter, 20 );

		ProductDescriptionUtility::render_blocks( '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->', $this->post_id );

		$has_filter = has_filter( 'render_block', $filter );
		remove_filter( 'render_block', $remove, 10 );

		$this->assertFalse( $has_filter );
	}

	/**
	 * @dataProvider context_override_priorities
	 *
	 * @param int $priority Priority of the filter that selects another post.
	 */
	public function test_block_selected_post_context_is_kept( int $priority ) {
		$selected_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
		$select      = static function ( $context, $parsed_block ) {
			if ( isset( $parsed_block['attrs']['selectedId'] ) ) {
				$context['postId']   = $parsed_block['attrs']['selectedId'];
				$context['postType'] = 'product';
			}
			return $context;
		};
		add_filter( 'render_block_context', $select, $priority, 2 );

		$rendered = ProductDescriptionUtility::render_blocks( sprintf( '<!-- wp:gla-test/context-probe {"selectedId":%d} /-->', $selected_id ), $this->post_id );

		remove_filter( 'render_block_context', $select, $priority );

		$this->assertSame( sprintf( '<p>%d|product</p>', $selected_id ), $rendered );
	}

	/**
	 * Priorities used by core's query loop (1) and WooCommerce's Single Product block (10).
	 *
	 * @return array
	 */
	public function context_override_priorities(): array {
		return [
			'query loop'     => [ 1 ],
			'single product' => [ 10 ],
		];
	}

	/**
	 * @dataProvider provide_unregistered_shortcodes
	 *
	 * @param string $content  Content with shortcodes that are not registered.
	 * @param string $expected The content without their tags.
	 */
	public function test_tags_of_unregistered_shortcodes_are_removed( string $content, string $expected ) {
		$this->assertSame( $expected, ProductDescriptionUtility::process_shortcodes( $content, false ) );
		$this->assertSame( $expected, ProductDescriptionUtility::process_shortcodes( $content, true ) );
	}

	public function provide_unregistered_shortcodes(): array {
		return [
			'nested page builder layout'            => [
				'[gla_x_container type="flex" hide_on_mobile="small-visibility,large-visibility"][gla_x_row][gla_x_column type="1_1"]'
				. '[gla_x_text columns=""]<p>Text</p>[/gla_x_text][/gla_x_column][/gla_x_row][/gla_x_container]',
				'<p>Text</p>',
			],
			'layout on several lines'               => [
				"[gla_x_row]\n[gla_x_column width=\"1/2\"]\n<p>Text</p>\n[/gla_x_column]\n[/gla_x_row]",
				'<p>Text</p>',
			],
			'self-closing tag'                      => [ 'Before [gla_x_divider /] after', 'Before  after' ],
			'self-closing tag without a space'      => [ 'Before [gla_x_divider/] after', 'Before  after' ],
			'attribute in double quotes'            => [ 'Before [gla_x_image id="12"] after', 'Before  after' ],
			'attribute in single quotes'            => [ "Before [gla_x_image id='12'] after", 'Before  after' ],
			'closing tag'                           => [ 'Before [gla_x_box]inside[/gla_x_box] after', 'Before inside after' ],
			'closing tag and unquoted attribute'    => [ 'Before [gla_x_link url=/shop/]inside[/gla_x_link] after', 'Before inside after' ],
			'closing tag and value after the name'  => [ 'Before [gla_x_url=https://example.com]inside[/gla_x_url] after', 'Before inside after' ],
			'name with a hyphen'                    => [ '[gla-x-item title="Care"]Wash cold.[/gla-x-item]', 'Wash cold.' ],
			'same name with and without attributes' => [ '[gla_x_col span="6"]One[/gla_x_col][gla_x_col]Two[/gla_x_col]', 'One Two' ],
			'text of neighbouring tags stays apart' => [
				'[gla_x_title size="2"]Heading[/gla_x_title][gla_x_button link="/shop/"]Buy now[/gla_x_button]',
				'Heading Buy now',
			],
			'tag between two words'                 => [ 'Super[gla_x_icon name="star" /]clean', 'Super clean' ],
			'tag after a letter with an accent'     => [ 'Voilà[gla_x_icon name="star" /]texte', 'Voilà texte' ],
			'self-closing tag after a quote'        => [ 'Before [gla_x_icon name="star"/] after', 'Before  after' ],
			'HTML in an attribute value'            => [ 'Before [gla_x_heading text="A <br> B"] after', 'Before  after' ],
			'tags next to bracket text'             => [ '[gla_x_text columns=""]Mug [Limited edition][/gla_x_text]', 'Mug [Limited edition]' ],
			'tags without attributes in a layout'   => [
				'[vc_row][vc_column][vc_column_text]Text A[/vc_column_text][vc_separator][vc_empty_space][vc_row_inner][vc_column_inner]'
				. '[vc_column_text]Text B[/vc_column_text][/vc_column_inner][/vc_row_inner][/vc_column][/vc_row]',
				'Text A Text B',
			],
			'tag without attributes in a column'    => [
				'[gla_x_row][gla_x_column][gla_x_divider][/gla_x_column][gla_x_column]Text[/gla_x_column][/gla_x_row]',
				'Text',
			],
			'tag without attributes, with a hyphen' => [ '[gla-x-item title="Care"]Wash cold.[/gla-x-item][gla-x-gap]', 'Wash cold.' ],
			'other tags without attributes stay'    => [
				'[gla_x_box]Mug[/gla_x_box] in [NEW] colours, with [your_name] and a [spacer]',
				'Mug in [NEW] colours, with [your_name] and a [spacer]',
			],
		];
	}

	/**
	 * @dataProvider provide_text_in_square_brackets
	 *
	 * @param string $content Content without shortcodes.
	 */
	public function test_text_in_square_brackets_is_unchanged( string $content ) {
		$this->assertSame( $content, ProductDescriptionUtility::process_shortcodes( $content, false ) );
		$this->assertSame( $content, ProductDescriptionUtility::process_shortcodes( $content, true ) );
	}

	public function provide_text_in_square_brackets(): array {
		return [
			'no brackets'               => [ "  <p>Classic <strong>text</strong></p>\n<p>Second line</p>\n" ],
			'words'                     => [ 'Mug [Limited edition] in [NEW] colours' ],
			'sizes'                     => [ 'Sizes [S/M/L] and [XL]' ],
			'footnotes'                 => [ 'See note [1] and [2].' ],
			'conversion'                => [ '[1 inch = 2.54 cm]' ],
			'check boxes'               => [ '[ ] to do [x] done' ],
			'tag without attributes'    => [ 'On [sale] with a [spacer] between' ],
			'word with an underscore'   => [ 'Personalise it with [your_name]' ],
			'label and value'           => [ '[size: M] or [size=M]' ],
			'values without quotes'     => [ 'Box [L=20 W=10 H=5] with [gla_x_image id=12]' ],
			'path'                      => [ 'Saved in [/var/www] and [C:/shop/]' ],
			'path like a closing tag'   => [ 'Log in at [/my-account] or open the [/cart]' ],
			'web address with a slash'  => [ 'Manual [see https://example.com/manuals/mug/] included' ],
			'sizes with a slash'        => [ 'Sizes [S/M/L/] and [S/M/L]' ],
			'link in the brackets'      => [ '<p>[See <a href="https://example.com/sizes">the size guide</a>] for sizes</p>' ],
			'styled text in brackets'   => [ '[NEW] mug in [NEW <span style="color:red">colours</span>]' ],
			'image in the brackets'     => [ 'Mug [Photo <img src="mug.jpg" alt="Mug" />] in the box' ],
			'markdown link'             => [ 'A [link](https://example.com) to the shop' ],
			'conditional comment'       => [ '<!--[if lt IE 9]><p>Old browser</p><![endif]-->' ],
			'escaped shortcode'         => [ 'Type [[gla_x_gallery id="1"]] to show a gallery' ],
			'unpaired brackets'         => [ 'Text with ] two [ brackets' ],
			'white space around a word' => [ "\n [Note] keeps its white space \n" ],
		];
	}

	public function test_registered_shortcode_is_stripped_with_its_content() {
		$this->register_shortcode();

		$this->assertSame(
			'Before  after',
			ProductDescriptionUtility::process_shortcodes( 'Before [gla_test_registered]inside[/gla_test_registered] after', false )
		);
	}

	/**
	 * @dataProvider provide_text_in_registered_page_builder_shortcodes
	 *
	 * @param string $content  Content whose text all sits inside the shortcodes of a page builder.
	 * @param string $expected The content with that text kept.
	 */
	public function test_text_is_kept_when_stripping_page_builder_shortcodes_would_leave_none( string $content, string $expected ) {
		$this->register_shortcodes();
		$this->register_page_builder_shortcodes();

		$this->assertSame( $expected, ProductDescriptionUtility::process_shortcodes( $content, false ) );
	}

	public function provide_text_in_registered_page_builder_shortcodes(): array {
		return [
			'Avada layout'                              => [
				'[fusion_builder_container type="flex"][fusion_builder_row][fusion_builder_column type="1_1"]'
				. '[fusion_text columns=""]<p>Text</p>[/fusion_text][/fusion_builder_column][/fusion_builder_row][/fusion_builder_container]',
				'<p>Text</p>',
			],
			'WPBakery layout'                           => [
				'[vc_row][vc_column width="1/1"][vc_column_text]<p>Text</p>[/vc_column_text][/vc_column][/vc_row]',
				'<p>Text</p>',
			],
			'Divi layout'                               => [
				'[et_pb_section fb_built="1"][et_pb_row][et_pb_column type="4_4"][et_pb_text]<p>Text</p>[/et_pb_text][/et_pb_column][/et_pb_row][/et_pb_section]',
				'<p>Text</p>',
			],
			'Enfold element that is not nested'         => [ "[av_textblock size='']<p>Text</p>[/av_textblock]", '<p>Text</p>' ],
			'unregistered element in the layout'        => [
				'[vc_row][vc_column][gla_x_text columns=""]<p>Text</p>[/gla_x_text][/vc_column][/vc_row]',
				'<p>Text</p>',
			],
			'unregistered wrapper around the element'   => [
				'[gla_x_container type="flex"][fusion_text]<p>Text</p>[/fusion_text][/gla_x_container]',
				'<p>Text</p>',
			],
			'only an image is left outside'             => [
				'<img src="a.jpg" />[vc_row][vc_column][vc_column_text]<p>Text</p>[/vc_column_text][/vc_column][/vc_row]',
				'<img src="a.jpg" /> <p>Text</p>',
			],
			'only a non-breaking space is left outside' => [
				"[vc_row][vc_column][vc_column_text]<p>Text</p>[/vc_column_text][/vc_column][/vc_row]\n<p>&nbsp;</p>",
				"<p>Text</p>\n<p>&nbsp;</p>",
			],
			'tag without attributes next to the text'   => [
				'[vc_row][vc_column][vc_column_text]<p>Text [gla_x_spacer]</p>[/vc_column_text][/vc_column][/vc_row]',
				'<p>Text [gla_x_spacer]</p>',
			],
		];
	}

	/**
	 * @dataProvider provide_text_in_other_registered_shortcodes
	 *
	 * @param string $content  Content whose text all sits inside registered shortcodes, and some of it inside one that is not of a page builder.
	 * @param string $expected The content without those shortcodes and their text.
	 */
	public function test_text_in_other_registered_shortcodes_is_stripped_with_them( string $content, string $expected ) {
		$this->register_shortcodes();
		$this->register_page_builder_shortcodes();

		$this->assertSame( $expected, ProductDescriptionUtility::process_shortcodes( $content, false ) );
	}

	public function provide_text_in_other_registered_shortcodes(): array {
		return [
			'one shortcode around all text'        => [ '[gla_test_registered role="member"]<p>Text</p>[/gla_test_registered]', '' ],
			'unregistered inline shortcode inside' => [
				'[gla_test_registered level="gold"]Wholesale price: 5 EUR [gla_x_b]bold[/gla_x_b][/gla_test_registered]',
				'',
			],
			'registered inline shortcode inside'   => [
				'[gla_test_wrapper level="gold"]Wholesale price: 5 EUR [gla_test_registered]bold[/gla_test_registered][/gla_test_wrapper]',
				'',
			],
			'only another shortcode inside'        => [
				'[gla_test_wrapper type="flex"][gla_test_registered]<p>Text</p>[/gla_test_registered][/gla_test_wrapper]',
				'',
			],
			'unregistered wrapper around it'       => [
				'[gla_x_container type="flex"][gla_test_registered]<p>Text</p>[/gla_test_registered][/gla_x_container]',
				'',
			],
			'next to an element of a page builder' => [
				'[fusion_builder_container][fusion_builder_row][fusion_text]Public[/fusion_text][gla_test_registered]Secret[/gla_test_registered][/fusion_builder_row][/fusion_builder_container]',
				'Public',
			],
			'inside an element of a page builder'  => [
				'[vc_row][vc_column][vc_column_text]<p>Public[gla_test_registered] secret[/gla_test_registered]</p>[/vc_column_text][/vc_column][/vc_row]',
				'<p>Public</p>',
			],
			'around a page builder layout'         => [
				'[gla_test_registered][vc_row][vc_column][vc_column_text]<p>Secret</p>[/vc_column_text][/vc_column][/vc_row][/gla_test_registered]',
				'',
			],
			'two shortcodes side by side'          => [
				'[gla_test_registered]<p>One</p>[/gla_test_registered][gla_test_wrapper]<p>Two</p>[/gla_test_wrapper]',
				'',
			],
			'self-closing shortcode inside'        => [ '[gla_test_wrapper]Use [gla_test_registered id="1" /] here[/gla_test_wrapper]', '' ],
			'shortcode next to an image'           => [
				'<img src="a.jpg" />[gla_test_registered]<p>Text</p>[/gla_test_registered]',
				'<img src="a.jpg" />',
			],
		];
	}

	public function test_page_builder_shortcodes_next_to_other_text_are_stripped_with_their_content() {
		$this->register_page_builder_shortcodes();

		$this->assertSame(
			'<p>Intro</p>',
			ProductDescriptionUtility::process_shortcodes( '<p>Intro</p>[vc_row][vc_column][vc_column_text]<p>More</p>[/vc_column_text][/vc_column][/vc_row]', false )
		);
	}

	public function test_filter_on_the_shortcodes_to_strip_is_removed_afterwards() {
		$this->register_page_builder_shortcodes();

		ProductDescriptionUtility::process_shortcodes( '[vc_row][vc_column][vc_column_text]<p>Text</p>[/vc_column_text][/vc_column][/vc_row]', false );

		$this->assertFalse( has_filter( 'strip_shortcodes_tagnames' ) );
	}

	/**
	 * @dataProvider provide_registered_shortcodes_without_text
	 *
	 * @param string $content  Content with registered shortcodes and no text between their tags.
	 * @param string $expected The content without the shortcodes.
	 */
	public function test_registered_shortcodes_without_text_are_stripped( string $content, string $expected ) {
		$this->register_shortcodes();
		$this->register_page_builder_shortcodes();

		$this->assertSame( $expected, ProductDescriptionUtility::process_shortcodes( $content, false ) );
	}

	public function provide_registered_shortcodes_without_text(): array {
		return [
			'self-closing shortcode'       => [ '[gla_test_registered id="1" /]', '' ],
			'shortcode around an image'    => [ '[gla_test_registered]<img src="a.jpg" />[/gla_test_registered]', '' ],
			'shortcode around white space' => [ "<p></p>[gla_test_registered] \n [/gla_test_registered]", '<p></p>' ],
			'nested shortcodes, no text'   => [ '[gla_test_wrapper][gla_test_registered]<img src="a.jpg" />[/gla_test_registered][/gla_test_wrapper]', '' ],
			'page builder layout, no text' => [ '[vc_row][vc_column][vc_single_image image="12"][/vc_column][/vc_row]', '' ],
		];
	}

	/**
	 * @dataProvider provide_page_builder_shortcodes_with_only_a_tag_inside
	 *
	 * @param string $content Content of page builder shortcodes with no text between their tags, only a tag without attributes.
	 */
	public function test_page_builder_shortcodes_with_only_a_tag_inside_leave_no_text( string $content ) {
		$this->register_shortcodes();
		$this->register_page_builder_shortcodes();

		$this->assertSame( '', ProductDescriptionUtility::process_shortcodes( $content, false ) );
	}

	public function provide_page_builder_shortcodes_with_only_a_tag_inside(): array {
		return [
			'unregistered tag in a layout'                => [ '[vc_row][vc_column][gla_x_spacer][/vc_column][/vc_row]' ],
			'unregistered tag in one element'             => [ '[vc_row el_class="wide"][gla_x_spacer][/vc_row]' ],
			'unregistered closing tag'                    => [ '[fusion_text][/gla_x_spacer][/fusion_text]' ],
			'closing tag of another registered shortcode' => [ '[fusion_text][/gla_test_registered][/fusion_text]' ],
			'word in square brackets'                     => [ '[av_textblock][NEW][/av_textblock]' ],
		];
	}

	public function test_applied_shortcodes_that_render_nothing_leave_no_text() {
		add_shortcode( self::REGISTERED_SHORTCODE, '__return_empty_string' );

		$this->assertSame( '', ProductDescriptionUtility::process_shortcodes( '[gla_test_registered]Text[/gla_test_registered]', true ) );
	}

	public function test_registered_shortcode_is_applied() {
		$this->register_shortcode();

		$this->assertSame(
			'Before Rendered inside after',
			ProductDescriptionUtility::process_shortcodes( 'Before [gla_test_registered]inside[/gla_test_registered] after', true )
		);
	}

	public function test_escaped_registered_shortcode_stays_as_text() {
		$this->register_shortcode();

		$content  = 'Type [[gla_test_registered id="1"]] to show it';
		$expected = 'Type [gla_test_registered id="1"] to show it';

		$this->assertSame( $expected, ProductDescriptionUtility::process_shortcodes( $content, false ) );
		$this->assertSame( $expected, ProductDescriptionUtility::process_shortcodes( $content, true ) );
	}

	public function test_unregistered_shortcode_tags_in_applied_shortcode_output_are_removed() {
		add_shortcode(
			self::REGISTERED_SHORTCODE,
			static function () {
				return '[gla_x_text columns=""]From a shortcode[/gla_x_text]';
			}
		);

		$this->assertSame( 'From a shortcode', ProductDescriptionUtility::process_shortcodes( '[gla_test_registered]', true ) );
	}

	/**
	 * Register a shortcode that renders its content, as a plugin does in every request.
	 *
	 * @param string $name The name of the shortcode.
	 */
	protected function register_shortcode( string $name = self::REGISTERED_SHORTCODE ): void {
		add_shortcode(
			$name,
			static function ( $attributes, $content = '' ) {
				return 'Rendered ' . $content;
			}
		);
	}

	/**
	 * Register two shortcodes, so that one can sit inside the other.
	 */
	protected function register_shortcodes(): void {
		$this->register_shortcode();
		$this->register_shortcode( self::REGISTERED_WRAPPER_SHORTCODE );
	}

	/**
	 * Register shortcodes of the known page builders, as in a request that runs with the page builder.
	 */
	protected function register_page_builder_shortcodes(): void {
		foreach ( self::PAGE_BUILDER_SHORTCODES as $name ) {
			add_shortcode( $name, '__return_empty_string' );
		}
	}
}
