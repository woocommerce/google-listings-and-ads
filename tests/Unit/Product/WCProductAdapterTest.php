<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Product;

use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidValue;
use Automattic\WooCommerce\GoogleListingsAndAds\Integration\WPML;
use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\Brand;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\GTIN;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\MPN;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\WCProductAdapter;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\DataTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\ProductTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Google\Service\ShoppingContent\ProductShipping;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Symfony\Component\Validator\Mapping\ClassMetadata;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Symfony\Component\Validator\ConstraintViolation;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Symfony\Component\Validator\Validation;
use WC_DateTime;
use WC_Helper_Product;
use WC_Product;
use WC_Tax;
use WP_Block_Type_Registry;

/**
 * Class WCProductAdapterTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Product
 */
class WCProductAdapterTest extends UnitTest {
	use ProductTrait;
	use PluginHelper;
	use DataTrait;

	protected const CONTEXT_BLOCK = 'gla-test/context-probe';

	public function test_throws_exception_if_wc_product_not_provided() {
		$this->expectException( InvalidValue::class );
		new WCProductAdapter( [ 'targetCountry' => 'US' ] );
	}

	public function test_throws_exception_if_invalid_wc_product_provided() {
		$this->expectException( InvalidValue::class );
		new WCProductAdapter(
			[
				'wc_product'    => new \stdClass(),
				'targetCountry' => 'US',
			]
		);
	}

	public function test_throws_exception_if_wc_product_is_variation_but_parent_not_provided() {
		$this->expectException( InvalidValue::class );
		new WCProductAdapter(
			[
				'wc_product'    => $this->generate_variation_product_mock(),
				'targetCountry' => 'US',
			]
		);
	}

	public function test_throws_exception_if_wc_product_is_variation_but_provided_parent_is_invalid() {
		$this->expectException( InvalidValue::class );
		new WCProductAdapter(
			[
				'wc_product'        => $this->generate_variation_product_mock(),
				'parent_wc_product' => new \stdClass(),
				'targetCountry'     => 'US',
			]
		);
	}

	public function test_throws_exception_if_target_country_empty() {
		$this->expectException( InvalidValue::class );
		new WCProductAdapter(
			[
				'wc_product'    => $this->generate_simple_product_mock(),
				'targetCountry' => '',
			]
		);
	}

	public function test_throws_exception_if_target_country_not_provided() {
		$this->expectException( InvalidValue::class );
		new WCProductAdapter(
			[
				'wc_product' => $this->generate_simple_product_mock(),
			]
		);
	}

	public function test_maps_extra_gla_attributes() {
		$attributes = $this->get_sample_attributes();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'     => WC_Helper_Product::create_simple_product( false ),
				'mapping_rules'  => [],
				'gla_attributes' => $attributes,
				'targetCountry'  => 'US',
			]
		);

		$this->assertEquals( $attributes['gtin'], $adapted_product->getGtin() );
		$this->assertEquals( $attributes['mpn'], $adapted_product->getMpn() );
		$this->assertEquals( $attributes['brand'], $adapted_product->getBrand() );
		$this->assertEquals( $attributes['condition'], $adapted_product->getCondition() );
		$this->assertEquals( $attributes['gender'], $adapted_product->getGender() );
		$this->assertContains( $attributes['size'], $adapted_product->getSizes() );
		$this->assertEquals( $attributes['sizeSystem'], $adapted_product->getSizeSystem() );
		$this->assertEquals( $attributes['sizeType'], $adapted_product->getSizeType() );
		$this->assertEquals( $attributes['color'], $adapted_product->getColor() );
		$this->assertEquals( $attributes['material'], $adapted_product->getMaterial() );
		$this->assertEquals( $attributes['pattern'], $adapted_product->getPattern() );
		$this->assertEquals( $attributes['ageGroup'], $adapted_product->getAgeGroup() );
		$this->assertEquals( $attributes['multipack'], $adapted_product->getMultipack() );
		$this->assertEquals( $attributes['isBundle'], $adapted_product->getIsBundle() );
		$this->assertEquals( $attributes['adult'], $adapted_product->getAdult() );
	}

	public function test_attribute_value_can_be_overridden_via_filter() {
		add_filter(
			'woocommerce_gla_product_attribute_value_brand',
			function () {
				return 'Noodle';
			}
		);

		add_filter(
			'woocommerce_gla_product_attribute_value_gtin',
			function () {
				return '1234';
			}
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'     => WC_Helper_Product::create_simple_product( false ),
				'gla_attributes' => [
					Brand::get_id() => 'Google',
				],
				'targetCountry'  => 'US',
			]
		);

		$this->assertEquals( 'Noodle', $adapted_product->getBrand() );

		// if an attribute isn't previously set its value won't be overridden
		$this->assertNull( $adapted_product->getGtin() );
	}

	public function test_basic_attributes_can_be_overridden_via_filter() {
		add_filter(
			'woocommerce_gla_product_attribute_values',
			function ( array $attributes, WC_Product $product, WCProductAdapter $google_product ) {
				$attributes['imageLink']   = 'https://example.com/image_overide.png?prev=' . $google_product->getImageLink();
				$attributes['description'] = 'Overridden description!';
				$attributes['id']          = 'override_' . $product->get_id();

				return $attributes;
			},
			10,
			3
		);

		$product = WC_Helper_Product::create_simple_product(
			[
				'description' => 'Some long product description containing lorem ipsum and such.',
			]
		);

		$image = $this->factory()->attachment->create_upload_object( $this->get_data_file_path( 'test-image-1.png' ), $product->get_id() );

		$product->set_image_id( $image );
		$product->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals(
			'https://example.com/image_overide.png?prev=' . wp_get_attachment_image_url( $image ),
			$adapted_product->getImageLink()
		);
		$this->assertEquals(
			'Overridden description!',
			$adapted_product->getDescription()
		);
		$this->assertEquals(
			'override_' . $product->get_id(),
			$adapted_product->getId()
		);
	}

	public function test_attribute_values_filter_takes_precedence() {
		add_filter(
			'woocommerce_gla_product_attribute_value_gtin',
			function () {
				return '1234';
			}
		);

		add_filter(
			'woocommerce_gla_product_attribute_values',
			function ( array $attributes ) {
				$attributes['gtin'] = '56789';

				return $attributes;
			}
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'     => WC_Helper_Product::create_simple_product( false ),
				'gla_attributes' => [
					Brand::get_id() => 'Google',
				],
				'targetCountry'  => 'US',
			]
		);

		$this->assertEquals( '56789', $adapted_product->getGtin() );
	}

	public function test_get_google_product_offer_id_with_custom_mapping_filter() {
		add_filter(
			'woocommerce_gla_get_google_product_offer_id',
			function ( $mc_product_id, $woo_product_id ) {
				if ( $woo_product_id === 25 ) {
					$mc_product_id = 'custom_mapped_id';
				}
				return $mc_product_id;
			},
			10,
			2
		);
		// Successful map
		$this->assertEquals( 'custom_mapped_id', WCProductAdapter::get_google_product_offer_id( 'gla', 25 ) );
		// No custom map present
		$this->assertEquals( 'gla_30', WCProductAdapter::get_google_product_offer_id( 'gla', 30 ) );
	}

	public function test_channel_is_always_set_to_online() {
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => WC_Helper_Product::create_simple_product( false ),
				'targetCountry' => 'US',
				'channel'       => 'local',
			]
		);

		$this->assertEquals( 'online', $adapted_product->getChannel() );
	}

	public function test_content_language_is_set_by_default_to_en() {
		add_filter(
			'locale',
			function () {
				return null;
			}
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => WC_Helper_Product::create_simple_product( false ),
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( 'en', $adapted_product->getContentLanguage() );
	}

	public function test_content_language_is_set_to_wp_locale() {
		add_filter(
			'locale',
			function () {
				return 'fr_BE';
			}
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => WC_Helper_Product::create_simple_product( false ),
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( 'fr', $adapted_product->getContentLanguage() );
	}

	public function test_content_language_falls_back_to_en_for_unsupported_locale() {
		add_filter(
			'locale',
			function () {
				return 'als';
			}
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => WC_Helper_Product::create_simple_product( false ),
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( 'en', $adapted_product->getContentLanguage() );
	}

	public function test_set_language_falls_back_to_en_for_unsupported_code() {
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => WC_Helper_Product::create_simple_product( false ),
				'targetCountry' => 'US',
			]
		);

		$adapted_product->set_language( 'sr' );

		$this->assertSame( 'en', $adapted_product->getContentLanguage() );
	}

	public function test_set_feed_label_sets_feed_label() {
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => WC_Helper_Product::create_simple_product( false ),
				'targetCountry' => 'US',
			]
		);

		$adapted_product->set_feed_label( 'US' );

		$this->assertSame( 'US', $adapted_product->getFeedLabel() );
		$this->assertNotEmpty( $adapted_product->getContentLanguage() );
	}

	public function test_set_feed_label_keeps_target_country_when_label_matches_it() {
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => WC_Helper_Product::create_simple_product( false ),
				'targetCountry' => 'US',
			]
		);

		$adapted_product->set_feed_label( 'US' );

		$this->assertSame( 'US', $adapted_product->getTargetCountry() );
		$this->assertArrayHasKey( 'targetCountry', (array) $adapted_product->toSimpleObject() );
	}

	public function test_set_feed_label_with_language_suffix_clears_target_country_from_payload() {
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => WC_Helper_Product::create_simple_product( false ),
				'targetCountry' => 'US',
			]
		);

		$adapted_product->set_feed_label( 'US-FR' );

		$this->assertSame( 'US-FR', $adapted_product->getFeedLabel() );
		$this->assertNull( $adapted_product->getTargetCountry() );
		$this->assertArrayNotHasKey( 'targetCountry', (array) $adapted_product->toSimpleObject() );
	}

	public function test_set_language_sets_content_language_when_no_feed_label() {
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => WC_Helper_Product::create_simple_product( false ),
				'targetCountry' => 'US',
			]
		);

		$adapted_product->set_language( 'fr' );

		$this->assertSame( 'fr', $adapted_product->getContentLanguage() );
		$this->assertNull( $adapted_product->getFeedLabel() );
	}

	public function test_set_language_after_set_feed_label_overrides_cleared_content_language() {
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => WC_Helper_Product::create_simple_product( false ),
				'targetCountry' => 'US',
			]
		);

		$adapted_product->set_feed_label( 'US' );
		$adapted_product->set_language( 'fr' );

		$this->assertSame( 'US', $adapted_product->getFeedLabel() );
		$this->assertSame( 'fr', $adapted_product->getContentLanguage() );
	}

	public function test_offer_id_is_set() {
		$product         = WC_Helper_Product::create_simple_product( false );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( "{$this->get_slug()}_{$product->get_id()}", $adapted_product->getOfferId() );
	}

	public function test_title_and_link_are_set() {
		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'name' => 'Sample Name',
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( 'Sample Name', $adapted_product->getTitle() );
		$this->assertEquals( $product->get_permalink(), $adapted_product->getLink() );
	}

	public function test_item_group_id_is_set_for_variations() {
		$variable        = WC_Helper_Product::create_variation_product();
		$variation       = wc_get_product( $variable->get_children()[0] );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $variation,
				'parent_wc_product' => $variable,
				'targetCountry'     => 'US',
			]
		);
		$this->assertEquals( $variable->get_id(), $adapted_product->getItemGroupId() );
	}

	public function test_description_is_set() {
		$invalid_chars   = "\x00 \x08\x0B\x0C\x0E";
		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'description'       =>
					'<h1>Sample product</h1> description with some valid ⏰⌛⊗⊝Ɋ❤😍 and <strong data-title="what?">invalid</strong> unicode chars' . $invalid_chars .
					' and some registered short code like [video mp4="source.mp4"] and [gallery order="DESC" orderby="ID"] that ' .
					'will get <i>stripped out</i>, along with an unregistered short code [some-test-short-code id=1] that will remain intact.' .
					'<script>window.alert("this should be plain text!")</script><style>h1 {font-size: 2em;}</style>',
				'short_description' => 'Short description.',
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$expected_description = '<h1>Sample product</h1> description with some valid ⏰⌛⊗⊝Ɋ❤😍 and <strong>invalid</strong> unicode chars  and some registered short code like ' .
								' and  that ' .
								'will get <i>stripped out</i>, along with an unregistered short code [some-test-short-code id=1] that will remain intact.';

		// Before WordPress 7.2, wp_kses() kept the text inside <script> and <style> tags. From 7.2 it drops it.
		$this->assertContains(
			$adapted_product->getDescription(),
			[
				$expected_description . 'window.alert("this should be plain text!")h1 {font-size: 2em;}',
				$expected_description,
			]
		);
	}

	public function test_description_shortcodes_are_applied() {
		add_filter(
			'woocommerce_gla_product_description_apply_shortcodes',
			function () {
				return true;
			}
		);

		// add a sample shortcode to test
		add_shortcode(
			'wc_gla_sample_test_shortcode',
			function () {
				return 'sample-shortcode-rendered-result';
			}
		);

		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'description' => 'This product has a shortcode like [wc_gla_sample_test_shortcode] that will not get stripped out, ' .
					'along with an unregistered short code [some-test-short-code id=1] that will also remain intact.',
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$expected_description = 'This product has a shortcode like sample-shortcode-rendered-result that will not get stripped out, ' .
								'along with an unregistered short code [some-test-short-code id=1] that will also remain intact.';

		$this->assertEquals( $expected_description, $adapted_product->getDescription() );
	}

	public function test_short_description_is_set_if_description_empty() {
		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'description'       => '',
				'short_description' => 'Short description.',
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( 'Short description.', $adapted_product->getDescription() );
	}

	public function test_short_description_is_set_if_filter_used() {
		add_filter(
			'woocommerce_gla_use_short_description',
			function () {
				return true;
			}
		);

		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'description'       => 'Long description.',
				'short_description' => 'Short description.',
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( 'Short description.', $adapted_product->getDescription() );
	}

	public function test_description_can_be_modified_using_filter() {
		add_filter(
			'woocommerce_gla_product_attribute_value_description',
			function () {
				return 'Modified description!';
			}
		);

		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'description' => 'Long description.',
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( 'Modified description!', $adapted_product->getDescription() );
	}

	public function test_description_is_trimmed_if_more_than_5000_chars() {
		$long_description = rand_long_str( 10000 );

		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'description' => $long_description,
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( 5000, mb_strlen( $adapted_product->getDescription(), 'utf-8' ) );
		$this->assertEquals( mb_substr( $long_description, 0, 5000, 'utf-8' ), $adapted_product->getDescription() );
	}

	public function test_parent_description_is_included_in_variation_description() {
		$variable = WC_Helper_Product::create_variation_product();
		$variable->set_description( 'Parent description.' );

		$variation = wc_get_product( $variable->get_children()[0] );
		$variation->set_description( 'Variation description.' );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $variation,
				'parent_wc_product' => $variable,
				'targetCountry'     => 'US',
			]
		);

		$expected_description = "Parent description.\nVariation description.";

		$this->assertEquals( $expected_description, $adapted_product->getDescription() );
	}

	public function test_parent_short_description_is_included_in_variation_description() {
		$variable = WC_Helper_Product::create_variation_product();
		$variable->set_description( '' );
		$variable->set_short_description( 'Parent short description.' );

		$variation = wc_get_product( $variable->get_children()[0] );
		$variation->set_description( 'Variation description.' );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $variation,
				'parent_wc_product' => $variable,
				'targetCountry'     => 'US',
			]
		);

		$expected_description = "Parent short description.\nVariation description.";

		$this->assertEquals( $expected_description, $adapted_product->getDescription() );
	}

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

	public function test_product_types_are_set_when_categories_defined() {
		$product    = WC_Helper_Product::create_simple_product();
		$category_1 = wp_insert_term( 'Zulu Category', 'product_cat' );
		$category_2 = wp_insert_term( 'Alpha Category', 'product_cat' );
		$category_3 = wp_insert_term(
			'Beta Category',
			'product_cat',
			[ 'parent' => $category_2['term_id'] ]
		);
		$category_4 = wp_insert_term(
			'Charlie Category',
			'product_cat',
			[ 'parent' => $category_3['term_id'] ]
		);
		$category_5 = wp_insert_term( 'Delta Category', 'product_cat' );

		$product->set_category_ids(
			[
				$category_1['term_id'], // Zulu
				$category_3['term_id'], // Beta
				$category_4['term_id'], // Charlie
			]
		);
		$product->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		// Confirm the selected categories Zulu, Beta and Charlie are included (with their parent types).
		$this->assertContains( 'Alpha Category > Beta Category', $adapted_product->getProductTypes() );
		$this->assertContains( 'Alpha Category > Beta Category > Charlie Category', $adapted_product->getProductTypes() );
		$this->assertContains( 'Zulu Category', $adapted_product->getProductTypes() );

		// Confirm Alpha is not included as it should only be included as a parent of Beta and Charlie.
		$this->assertNotContains( 'Alpha Category', $adapted_product->getProductTypes() );

		// Confirm unrelated category is not included.
		$this->assertNotContains( 'Delta Category', $adapted_product->getProductTypes() );
	}

	public function test_product_types_are_limited_to_five_categories() {
		$product     = WC_Helper_Product::create_simple_product();
		$category_1  = wp_insert_term( 'Zulu Category', 'product_cat' );
		$category_2  = wp_insert_term( 'Alpha Category', 'product_cat' );
		$category_3  = wp_insert_term( 'Beta Category', 'product_cat' );
		$category_4  = wp_insert_term( 'Charlie Category', 'product_cat' );
		$category_5  = wp_insert_term( 'Delta Category', 'product_cat' );
		$category_6  = wp_insert_term( 'Echo Category', 'product_cat' );
		$category_7  = wp_insert_term( 'Foxtrot Category', 'product_cat' );
		$category_8  = wp_insert_term( 'Golf Category', 'product_cat' );
		$category_9  = wp_insert_term( 'Hotel Category', 'product_cat' );
		$category_10 = wp_insert_term( 'India Category', 'product_cat' );
		$category_11 = wp_insert_term( 'Juliet Category', 'product_cat' );

		$product->set_category_ids(
			[
				$category_1['term_id'], // Zulu
				$category_2['term_id'], // Alpha
				$category_3['term_id'], // Beta
				$category_4['term_id'], // Charlie
				$category_5['term_id'], // Delta
				$category_6['term_id'], // Echo
				$category_7['term_id'], // Foxtrot
				$category_8['term_id'], // Golf
				$category_9['term_id'], // Hotel
				$category_10['term_id'], // India
				$category_11['term_id'], // Juliet
			]
		);
		$product->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		// Confirm only 10 categories are included.
		$this->assertCount( 10, $adapted_product->getProductTypes() );
	}

	public function test_images_are_set() {
		$product = WC_Helper_Product::create_simple_product();

		$main_image = $this->factory()->attachment->create_upload_object( $this->get_data_file_path( 'test-image-1.png' ), $product->get_id() );

		$additional_images = [];
		// Intentionally add more than 10 images to test the limiting functionality.
		for ( $i = 0; $i < 12; $i++ ) {
			$additional_images[ $i ] = $this->factory()->attachment->create_upload_object( $this->get_data_file_path( 'test-image-2.png' ), $product->get_id() );
		}

		$product->set_image_id( $main_image );
		$product->set_gallery_image_ids( $additional_images );
		$product->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( wp_get_attachment_image_url( $main_image ), $adapted_product->getImageLink() );

		// Assert that only up to 10 additional images are added.
		$additional_images = array_slice( $additional_images, 0, 10 );
		$this->assertEqualSets(
			array_map( 'wp_get_attachment_image_url', $additional_images ),
			$adapted_product->getAdditionalImageLinks()
		);
	}

	public function test_gallery_image_is_set_as_main_image_if_none_provided() {
		$product = WC_Helper_Product::create_simple_product();

		$image_1 = $this->factory()->attachment->create_upload_object( $this->get_data_file_path( 'test-image-1.png' ), $product->get_id() );

		$product->set_gallery_image_ids( [ $image_1 ] );
		$product->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( wp_get_attachment_image_url( $image_1 ), $adapted_product->getImageLink() );
		$this->assertEmpty( $adapted_product->getAdditionalImageLinks() );
	}

	public function test_parent_images_are_set_for_variation_if_it_doesnt_have_any() {
		$variable         = WC_Helper_Product::create_variation_product();
		$variable_image_1 = $this->factory()->attachment->create_upload_object( $this->get_data_file_path( 'test-image-1.png' ), $variable->get_id() );
		$variable_image_2 = $this->factory()->attachment->create_upload_object( $this->get_data_file_path( 'test-image-2.png' ), $variable->get_id() );

		$variable->set_image_id( $variable_image_1 );
		$variable->set_gallery_image_ids( [ $variable_image_2 ] );
		$variable->save();

		$variation = wc_get_product( $variable->get_children()[0] );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $variation,
				'parent_wc_product' => $variable,
				'targetCountry'     => 'US',
			]
		);

		$this->assertEquals( wp_get_attachment_image_url( $variable_image_1 ), $adapted_product->getImageLink() );
		$this->assertEqualSets(
			[
				wp_get_attachment_image_url( $variable_image_2 ),
			],
			$adapted_product->getAdditionalImageLinks()
		);
	}

	public function test_availability_is_set_if_out_of_stock() {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->set_stock_status( 'outofstock' );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( WCProductAdapter::AVAILABILITY_OUT_OF_STOCK, $adapted_product->getAvailability() );
	}

	public function test_availability_is_set_if_in_stock() {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->set_stock_status( 'instock' );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( WCProductAdapter::AVAILABILITY_IN_STOCK, $adapted_product->getAvailability() );
	}

	public function test_availability_is_set_to_backorder_if_0_stock_and_backorder_enabled() {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->set_manage_stock( true );

		$product->set_stock_status( 'instock' );
		$product->set_backorders( 'yes' );
		$product->set_stock_quantity( 0 );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( WCProductAdapter::AVAILABILITY_BACKORDER, $adapted_product->getAvailability() );
	}

	public function test_shipping_country_is_set_based_on_target_country() {
		$product = WC_Helper_Product::create_simple_product( false );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertCount( 1, $adapted_product->getShipping() );
		$this->assertEquals( 'US', $adapted_product->getShipping()[0]->getCountry() );
	}

	public function test_shipping_price_is_zero_for_virtual_products() {
		$product = WC_Helper_Product::create_simple_product( false, [ 'virtual' => true ] );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertCount( 1, $adapted_product->getShipping() );
		$this->assertNotNull( $adapted_product->getShipping()[0]->getPrice() );
		$this->assertEquals( 0, $adapted_product->getShipping()[0]->getPrice()->getValue() );
	}

	public function test_no_shipping_dimensions_and_weight_set_for_virtual_products() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'virtual' => true,
				'height'  => '3',
				'length'  => '3',
				'width'   => '3',
				'weight'  => '1.1',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertNull( $adapted_product->getShippingHeight() );
		$this->assertNull( $adapted_product->getShippingLength() );
		$this->assertNull( $adapted_product->getShippingWidth() );
		$this->assertNull( $adapted_product->getShippingWeight() );
	}

	public function test_shipping_dimensions_and_weight_are_set() {
		$dimensions_unit = get_option( 'woocommerce_dimension_unit' );
		$weight_unit     = get_option( 'woocommerce_weight_unit' );

		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'height' => '30.5',
				'length' => '40.2',
				'width'  => '50.99',
				'weight' => '4.19',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( $dimensions_unit, $adapted_product->getShippingHeight()->getUnit() );
		$this->assertEquals( 30.5, $adapted_product->getShippingHeight()->getValue() );

		$this->assertEquals( $dimensions_unit, $adapted_product->getShippingLength()->getUnit() );
		$this->assertEquals( 40.2, $adapted_product->getShippingLength()->getValue() );

		$this->assertEquals( $dimensions_unit, $adapted_product->getShippingWidth()->getUnit() );
		$this->assertEquals( 50.99, $adapted_product->getShippingWidth()->getValue() );

		$this->assertEquals( $weight_unit, $adapted_product->getShippingWeight()->getUnit() );
		$this->assertEquals( 4.19, $adapted_product->getShippingWeight()->getValue() );
	}

	public function test_shipping_dimensions_and_weight_units_can_be_changed_via_filter() {
		add_filter(
			'woocommerce_gla_dimension_unit',
			function () {
				return 'in';
			}
		);
		add_filter(
			'woocommerce_gla_weight_unit',
			function () {
				return 'oz';
			}
		);

		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'height' => '30',
				'length' => '40',
				'width'  => '50',
				'weight' => '2.5',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( 'in', $adapted_product->getShippingHeight()->getUnit() );
		$this->assertEquals( 'in', $adapted_product->getShippingLength()->getUnit() );
		$this->assertEquals( 'in', $adapted_product->getShippingWidth()->getUnit() );
		$this->assertEquals( 'oz', $adapted_product->getShippingWeight()->getUnit() );

		// Check that the values are also converted to the newly set unit
		$this->assertEquals( wc_get_dimension( 30, 'in' ), $adapted_product->getShippingHeight()->getValue() );
		$this->assertEquals( wc_get_dimension( 40, 'in' ), $adapted_product->getShippingLength()->getValue() );
		$this->assertEquals( wc_get_dimension( 50, 'in' ), $adapted_product->getShippingWidth()->getValue() );
		$this->assertEquals( wc_get_weight( 2.5, 'oz' ), $adapted_product->getShippingWeight()->getValue() );
	}

	public function test_shipping_dimensions_and_weight_units_use_default_if_invalid_value_provided_via_filters() {
		add_filter(
			'woocommerce_gla_dimension_unit',
			function () {
				return 'some-non-existing-unit';
			}
		);
		add_filter(
			'woocommerce_gla_weight_unit',
			function () {
				return 'some-other-non-existing-unit';
			}
		);

		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'height' => '30',
				'length' => '40',
				'width'  => '50',
				'weight' => '2.5',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( 'cm', $adapted_product->getShippingHeight()->getUnit() );
		$this->assertEquals( 'cm', $adapted_product->getShippingLength()->getUnit() );
		$this->assertEquals( 'cm', $adapted_product->getShippingWidth()->getUnit() );
		$this->assertEquals( 'g', $adapted_product->getShippingWeight()->getUnit() );
	}

	public function test_shipping_dimensions_and_weight_units_use_default_if_wc_options_are_not_supported() {
		update_option( 'woocommerce_dimension_unit', 'm' );
		update_option( 'woocommerce_weight_unit', 'kg' );

		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'height' => '3',
				'length' => '4',
				'width'  => '5',
				'weight' => '1',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( 'cm', $adapted_product->getShippingHeight()->getUnit() );
		$this->assertEquals( 'cm', $adapted_product->getShippingLength()->getUnit() );
		$this->assertEquals( 'cm', $adapted_product->getShippingWidth()->getUnit() );
		$this->assertEquals( 'g', $adapted_product->getShippingWeight()->getUnit() );

		// Check that the values are also converted to the newly set unit
		$this->assertEquals( 300, $adapted_product->getShippingHeight()->getValue() );
		$this->assertEquals( 400, $adapted_product->getShippingLength()->getValue() );
		$this->assertEquals( 500, $adapted_product->getShippingWidth()->getValue() );
		$this->assertEquals( 1000, $adapted_product->getShippingWeight()->getValue() );
	}

	public function test_shipping_weight_unit_uses_lb_if_wc_option_is_lbs() {
		update_option( 'woocommerce_weight_unit', 'lbs' );

		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'height' => '3',
				'length' => '4',
				'width'  => '5',
				'weight' => '1',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( 'lb', $adapted_product->getShippingWeight()->getUnit() );
	}

	/**
	 * @param array $shipping_dimensions
	 *
	 * @dataProvider provide_incomplete_shipping_dimensions
	 */
	public function test_shipping_dimensions_are_not_set_if_any_not_provided( array $shipping_dimensions ) {
		$product = WC_Helper_Product::create_simple_product( false, $shipping_dimensions );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertNull( $adapted_product->getShippingHeight() );
		$this->assertNull( $adapted_product->getShippingLength() );
		$this->assertNull( $adapted_product->getShippingWidth() );
	}

	public function test_identifier_exists_is_null_if_gtin_and_mpn_not_provided() {
		$product         = WC_Helper_Product::create_simple_product( false );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertNull( $adapted_product->getIdentifierExists() );
	}

	public function test_identifier_exists_is_null_if_gtin_provided() {
		$product         = WC_Helper_Product::create_simple_product( false );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'     => $product,
				'targetCountry'  => 'US',
				'gla_attributes' => [
					GTIN::get_id() => '12345678',
				],
			]
		);
		$this->assertNull( $adapted_product->getIdentifierExists() );
	}

	public function test_identifier_exists_is_null_if_mpn_provided() {
		$product         = WC_Helper_Product::create_simple_product( false );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'     => $product,
				'targetCountry'  => 'US',
				'gla_attributes' => [
					MPN::get_id() => '12345678',
				],
			]
		);
		$this->assertNull( $adapted_product->getIdentifierExists() );
	}

	public function test_product_price_is_set() {
		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'             => 100,
				'regular_price'     => 100,
				'sale_price'        => 50,
				'date_on_sale_from' => '2021-01-01',
				'date_on_sale_to'   => '2099-01-01',
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( get_option( 'woocommerce_currency' ), $adapted_product->getPrice()->getCurrency() );
		$this->assertEquals( 100, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 50, $adapted_product->getSalePrice()->getValue() );
		$this->assertEquals(
			sprintf( '%s/%s', (string) $product->get_date_on_sale_from(), (string) $product->get_date_on_sale_to() ),
			$adapted_product->getSalePriceEffectiveDate()
		);
	}

	public function test_product_price_can_be_modified_via_filter() {
		add_filter(
			'woocommerce_gla_product_attribute_value_price',
			function () {
				return 50;
			}
		);
		add_filter(
			'woocommerce_gla_product_attribute_value_sale_price',
			function () {
				return 20;
			}
		);

		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 100,
				'regular_price' => 100,
				'sale_price'    => 50,
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( 50, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 20, $adapted_product->getSalePrice()->getValue() );
	}

	public function test_product_is_virtual_can_be_modified_via_filter() {
		add_filter(
			'woocommerce_gla_product_property_value_is_virtual',
			function () {
				return true;
			}
		);

		$product         = WC_Helper_Product::create_simple_product( false, [ 'virtual' => false ] );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertFalse( $product->is_virtual() );
		$this->assertTrue( $adapted_product->is_virtual() );
	}


	public function test_product_price_includes_or_excludes_tax_based_on_target_country() {
		add_filter(
			'wc_tax_enabled',
			function () {
				return true;
			}
		);
		add_filter(
			'woocommerce_prices_include_tax',
			function () {
				return false;
			}
		);
		WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			]
		);

		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 100,
				'regular_price' => 100,
				'sale_price'    => 50,
				'tax_status'    => 'taxable',
				'tax_class'     => 'standard',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'DE',
			]
		);
		$this->assertEquals( 120, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 60, $adapted_product->getSalePrice()->getValue() );

		$adapted_product_2 = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( 100, $adapted_product_2->getPrice()->getValue() );
		$this->assertEquals( 50, $adapted_product_2->getSalePrice()->getValue() );

		$adapted_product_3 = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'CA',
			]
		);
		$this->assertEquals( 100, $adapted_product_3->getPrice()->getValue() );
		$this->assertEquals( 50, $adapted_product_3->getSalePrice()->getValue() );
	}

	public function test_product_price_excludes_tax_can_be_modified_via_filter() {
		add_filter(
			'wc_tax_enabled',
			function () {
				return true;
			}
		);
		add_filter(
			'woocommerce_prices_include_tax',
			function () {
				return false;
			}
		);
		add_filter(
			'woocommerce_gla_tax_excluded',
			function () {
				return false;
			}
		);
		WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			]
		);

		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 100,
				'regular_price' => 100,
				'sale_price'    => 50,
				'tax_status'    => 'taxable',
				'tax_class'     => 'standard',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'DE',
			]
		);
		$this->assertEquals( 120, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 60, $adapted_product->getSalePrice()->getValue() );

		$adapted_product_2 = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( 120, $adapted_product_2->getPrice()->getValue() );
		$this->assertEquals( 60, $adapted_product_2->getSalePrice()->getValue() );

		$adapted_product_3 = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'CA',
			]
		);
		$this->assertEquals( 120, $adapted_product_3->getPrice()->getValue() );
		$this->assertEquals( 60, $adapted_product_3->getSalePrice()->getValue() );
	}

	public function test_product_sale_price_is_set_to_active_price_if_empty() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 50,
				'regular_price' => 100,
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( 100, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 50, $adapted_product->getSalePrice()->getValue() );
	}

	public function test_product_sale_price_is_set_to_active_price_if_its_less() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 40,
				'regular_price' => 100,
				'sale_price'    => 50,
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( 100, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 40, $adapted_product->getSalePrice()->getValue() );
	}

	public function test_product_sale_price_is_not_set_if_empty() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 100,
				'regular_price' => 100,
				'sale_price'    => '',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertNull( $adapted_product->getSalePrice() );
		$this->assertNull( $adapted_product->getSalePriceEffectiveDate() );
	}

	public function test_product_sale_price_is_not_set_if_null() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 100,
				'regular_price' => 100,
				'sale_price'    => null,
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertNull( $adapted_product->getSalePrice() );
		$this->assertNull( $adapted_product->getSalePriceEffectiveDate() );
	}

	public function test_product_sale_price_is_set_if_zero() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 100,
				'regular_price' => 100,
				'sale_price'    => 0,
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertEquals( 0, $adapted_product->getSalePrice()->getValue() );
	}

	public function test_product_sale_price_is_not_set_if_sale_end_date_passed() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'           => 100,
				'regular_price'   => 100,
				'sale_price'      => 50,
				'date_on_sale_to' => '0000-01-01',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertNull( $adapted_product->getSalePrice() );
		$this->assertNull( $adapted_product->getSalePriceEffectiveDate() );
	}

	public function test_product_sale_price_effective_date_start_is_set_to_now_if_empty() {
		$now = (string) ( new WC_DateTime( 'now' ) );

		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'           => 100,
				'regular_price'   => 100,
				'sale_price'      => 50,
				'date_on_sale_to' => '2099-01-01',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertNotNull( $adapted_product->getSalePriceEffectiveDate() );
		$dates = explode( '/', $adapted_product->getSalePriceEffectiveDate() );
		$this->assertCount( 2, $dates );

		// start date
		$this->assertNotEmpty( $dates[0] );
		$this->assertGreaterThanOrEqual( new WC_DateTime( $now ), new WC_DateTime( $dates[0] ) );

		// end date
		$this->assertNotEmpty( $dates[1] );
		$this->assertEquals( (string) new WC_DateTime( '2099-01-01' ), $dates[1] );
	}

	public function test_product_sale_price_effective_date_start_is_not_set_if_in_past_and_no_end_date() {
		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'             => 100,
				'regular_price'     => 100,
				'sale_price'        => 50,
				'date_on_sale_from' => '0000-01-01',
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertNull( $adapted_product->getSalePriceEffectiveDate() );
	}

	public function test_product_sale_price_effective_date_end_is_set_to_one_day_if_start_in_future_but_no_end() {
		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'             => 100,
				'regular_price'     => 100,
				'sale_price'        => 50,
				'date_on_sale_from' => '2099-01-01',
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals(
			sprintf( '%s/%s', (string) new WC_DateTime( '2099-01-01' ), (string) new WC_DateTime( '2099-01-02' ) ),
			$adapted_product->getSalePriceEffectiveDate()
		);
	}

	public function test_product_sale_price_effective_date_is_null_if_not_set() {
		$product         = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 100,
				'regular_price' => 100,
				'sale_price'    => 50,
			]
		);
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertNull( $adapted_product->getSalePriceEffectiveDate() );
	}

	public function test_is_variation() {
		$product         = WC_Helper_Product::create_simple_product( false );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertFalse( $adapted_product->is_variation() );

		$variable        = WC_Helper_Product::create_variation_product();
		$variation       = wc_get_product( $variable->get_children()[0] );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $variation,
				'parent_wc_product' => $variable,
				'targetCountry'     => 'US',
			]
		);
		$this->assertTrue( $adapted_product->is_variation() );
	}

	public function test_is_virtual() {
		$product         = WC_Helper_Product::create_simple_product( false, [ 'virtual' => false ] );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertFalse( $adapted_product->is_virtual() );

		$product         = WC_Helper_Product::create_simple_product( false, [ 'virtual' => true ] );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);
		$this->assertTrue( $adapted_product->is_virtual() );
	}

	public function test_get_wc_product() {
		$product         = WC_Helper_Product::create_simple_product( false, [ 'virtual' => false ] );
		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( $product, $adapted_product->get_wc_product() );
	}

	public function test_set_target_country_recalculates_prices() {
		add_filter(
			'wc_tax_enabled',
			function () {
				return true;
			}
		);
		add_filter(
			'woocommerce_prices_include_tax',
			function () {
				return false;
			}
		);
		WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			]
		);

		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 100,
				'regular_price' => 100,
				'tax_status'    => 'taxable',
				'tax_class'     => 'standard',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'DE',
			]
		);
		$this->assertEquals( 120, $adapted_product->getPrice()->getValue() );

		$adapted_product->setTargetCountry( 'US' );
		$this->assertEquals( 100, $adapted_product->getPrice()->getValue() );
	}

	public function test_set_target_country_sets_shipping_country() {
		$product = WC_Helper_Product::create_simple_product( false );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'DE',
			]
		);
		$this->assertCount( 1, $adapted_product->getShipping() );
		$this->assertEquals( 'DE', $adapted_product->getShipping()[0]->getCountry() );

		$adapted_product->setTargetCountry( 'US' );
		$this->assertCount( 1, $adapted_product->getShipping() );
		$this->assertEquals( 'US', $adapted_product->getShipping()[0]->getCountry() );
	}

	public function test_add_shipping_country() {
		$product = WC_Helper_Product::create_simple_product( false );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'DE',
			]
		);

		$adapted_product->add_shipping_country( 'US' );

		// add it a second time to make sure it doesn't add duplicates
		$adapted_product->add_shipping_country( 'US' );

		$this->assertCount( 2, $adapted_product->getShipping() );

		$shipping_countries = array_map(
			function ( ProductShipping $shipping ) {
				return $shipping->getCountry();
			},
			$adapted_product->getShipping()
		);

		$this->assertCount( 2, $shipping_countries );
		$this->assertContains( 'US', $shipping_countries );
		$this->assertContains( 'DE', $shipping_countries );
	}

	public function test_add_shipping_country_sets_price_zero_for_virtual_products() {
		$product = WC_Helper_Product::create_simple_product( false, [ 'virtual' => true ] );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'DE',
			]
		);

		$adapted_product->add_shipping_country( 'US' );

		$this->assertCount( 2, $adapted_product->getShipping() );

		$this->assertEquals( 0, $adapted_product->getShipping()[0]->getPrice()->getValue() );
		$this->assertEquals( 0, $adapted_product->getShipping()[1]->getPrice()->getValue() );
	}

	public function test_remove_shipping_country() {
		$product = WC_Helper_Product::create_simple_product( false );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$adapted_product->remove_shipping_country( 'US' );

		$this->assertCount( 0, $adapted_product->getShipping() );
	}

	public function test_load_validator_metadata() {
		$metadata = new ClassMetadata( WCProductAdapter::class );
		WCProductAdapter::load_validator_metadata( $metadata );
		$this->assertTrue( $metadata->hasConstraints() );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'offerId' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'title' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'description' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'link' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'imageLink' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'additionalImageLinks' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'price' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'salePrice' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'gtin' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'mpn' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'sizes' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'sizeSystem' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'sizeType' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'color' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'material' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'pattern' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'ageGroup' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'adult' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'condition' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'multipack' ) );
		$this->assertTrue( $metadata->hasPropertyMetadata( 'isBundle' ) );
	}

	public function test_valid_image_name_with_utf8_nfd() {
		$adapted_product            = new WCProductAdapter();
		$adapted_product->imageLink = 'https://domain.com/ïmágê-ñåmè.jpg'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$violation = $this->validate_product_property( $adapted_product, 'imageLink' );
		$this->assertNull( $violation );
	}

	public function test_image_names_with_symbols_are_encoded_and_pass_validation() {
		$product = WC_Helper_Product::create_simple_product();

		$main_image        = $this->generate_mock_image_attachment( $product->get_id(), '600-×-300.png' );
		$additional_images = [
			$this->generate_mock_image_attachment( $product->get_id(), 'æą€.jpg' ),
			$this->generate_mock_image_attachment( $product->get_id(), 'Pads-–-100-sheet-pad.jpg' ),
		];

		$product->set_image_id( $main_image );
		$product->set_gallery_image_ids( $additional_images );
		$product->save();

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertStringEndsWith( '/600-%C3%97-300.png', $adapted_product->getImageLink() );
		$this->assertCount( 2, $adapted_product->getAdditionalImageLinks() );
		$this->assertStringEndsWith( '/æą%E2%82%AC.jpg', $adapted_product->getAdditionalImageLinks()[0] );
		$this->assertStringEndsWith( '/Pads-%E2%80%93-100-sheet-pad.jpg', $adapted_product->getAdditionalImageLinks()[1] );

		$this->assertNull( $this->validate_product_property( $adapted_product, 'imageLink' ) );
		$this->assertNull( $this->validate_product_property( $adapted_product, 'additionalImageLinks' ) );
	}

	public function test_image_link_from_attribute_values_filter_is_used_as_given() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $this->generate_mock_image_attachment( $product->get_id(), 'plain-name.jpg' ) );
		$product->save();

		$override = static function ( array $attributes ): array {
			$attributes['imageLink']            = 'https://example.com/Sample™.jpg';
			$attributes['additionalImageLinks'] = [ 'https://example.com/Gallery™.jpg' ];
			return $attributes;
		};
		add_filter( 'woocommerce_gla_product_attribute_values', $override );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		remove_filter( 'woocommerce_gla_product_attribute_values', $override );

		$this->assertEquals( 'https://example.com/Sample™.jpg', $adapted_product->getImageLink() );
		$this->assertEquals( [ 'https://example.com/Gallery™.jpg' ], $adapted_product->getAdditionalImageLinks() );
		$this->assertEquals(
			'Product image "Sample™.jpg" is not a valid name.',
			$this->validate_product_property( $adapted_product, 'imageLink' )->getMessage()
		);
		$this->assertEquals(
			'Product image "Gallery™.jpg" is not a valid name.',
			$this->validate_product_property( $adapted_product, 'additionalImageLinks' )->getMessage()
		);
	}

	public function test_malformed_image_url_still_fails_validation() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $this->generate_mock_image_attachment( $product->get_id(), 'plain-name.jpg' ) );
		$product->save();

		$malformed = static function ( $image ) {
			if ( is_array( $image ) ) {
				$image[0] = 'not-a-url™.jpg';
			}
			return $image;
		};
		add_filter( 'wp_get_attachment_image_src', $malformed );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		remove_filter( 'wp_get_attachment_image_src', $malformed );

		$this->assertEquals( 'not-a-url™.jpg', $adapted_product->getImageLink() );
		$this->assertEquals(
			'Product image "not-a-url™.jpg" is not a valid name.',
			$this->validate_product_property( $adapted_product, 'imageLink' )->getMessage()
		);
	}

	/**
	 * Validate a product property and return the first violation.
	 *
	 * @param WCProductAdapter $adapted_product Product to validate.
	 * @param string           $property        Property to check for violations.
	 * @return null|ConstraintViolation
	 */
	protected function validate_product_property( WCProductAdapter $adapted_product, string $property ) {
		$validator = Validation::createValidatorBuilder()
			->addMethodMapping( 'load_validator_metadata' )
			->getValidator();

		foreach ( $validator->validate( $adapted_product ) as $violation ) {
			if ( str_starts_with( $violation->getPropertyPath(), $property ) ) {
				return $violation;
			}
		}

		return null;
	}

	/**
	 * @return array
	 */
	public function provide_incomplete_shipping_dimensions(): array {
		return [
			[
				[
					'height' => '3',
					'length' => '4',
				],
			],
			[
				[
					'height' => '3',
					'width'  => '5',
				],
			],
			[
				[
					'length' => '4',
					'width'  => '5',
				],
			],
		];
	}

	public function test_currency_override_applies_to_variation_product() {
		$variable  = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( 8.0 );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( 6.4 );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $variation,
				'parent_wc_product' => $variable,
				'targetCountry'     => 'FR',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
			]
		);

		$this->assertEquals( 'EUR', $adapted_product->getPrice()->getCurrency() );
		$this->assertEquals( 8.0, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 'EUR', $adapted_product->getSalePrice()->getCurrency() );
		$this->assertEquals( 6.4, $adapted_product->getSalePrice()->getValue() );
	}

	public function test_currency_override_emits_zero_price_for_free_product_not_omitted() {
		// Free product (regular price 0) with an active EUR override should still emit
		// the price in EUR with value 0, not be omitted from the feed entirely.
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 0,
				'regular_price' => 0,
			]
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( 0.0 );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'FR',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
			]
		);

		$this->assertNotNull( $adapted_product->getPrice() );
		$this->assertEquals( 'EUR', $adapted_product->getPrice()->getCurrency() );
		$this->assertEquals( 0, $adapted_product->getPrice()->getValue() );
	}

	public function test_currency_override_with_wpml_converts_regular_price() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
			]
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( 8.0 );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'FR',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
			]
		);

		$this->assertEquals( 'EUR', $adapted_product->getPrice()->getCurrency() );
		$this->assertEquals( 8.0, $adapted_product->getPrice()->getValue() );
		$this->assertNull( $adapted_product->getSalePrice() );
	}

	public function test_currency_override_with_wpml_converts_sale_price() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 8,
				'regular_price' => 10,
				'sale_price'    => 8,
			]
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( 8.0 );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( 6.4 );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'FR',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
			]
		);

		$this->assertEquals( 'EUR', $adapted_product->getPrice()->getCurrency() );
		$this->assertEquals( 8.0, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 'EUR', $adapted_product->getSalePrice()->getCurrency() );
		$this->assertEquals( 6.4, $adapted_product->getSalePrice()->getValue() );
	}

	public function test_currency_override_leaves_price_unset_when_wpml_returns_null() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
				'sale_price'    => 8,
			]
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'FR',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
			]
		);

		// No converted price in the override currency: price and sale price are left unset so the
		// NotNull constraint fails and this currency's feed is skipped, not emitted mislabelled.
		$this->assertNull( $adapted_product->getPrice() );
		$this->assertNull( $adapted_product->getSalePrice() );
	}

	public function test_currency_override_without_wpml_instance_falls_back_to_store_currency() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'FR',
				'currency_override' => 'EUR',
			]
		);

		$this->assertEquals( get_woocommerce_currency(), $adapted_product->getPrice()->getCurrency() );
		$this->assertEquals( 10, $adapted_product->getPrice()->getValue() );
	}

	public function test_currency_override_uses_exchange_rate_when_wpml_returns_null() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 55.61,
				'regular_price' => 55.61,
			]
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( null );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'CZ',
				'wpml'              => $wpml,
				'currency_override' => 'CZK',
				'exchange_rate'     => 5.6354,
			]
		);

		$this->assertEquals( 'CZK', $adapted_product->getPrice()->getCurrency() );
		$this->assertEqualsWithDelta( 313.38, $adapted_product->getPrice()->getValue(), 0.01 );
		$this->assertNull( $adapted_product->getSalePrice() );
	}

	public function test_currency_override_uses_exchange_rate_without_wpml_instance() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'DE',
				'currency_override' => 'EUR',
				'exchange_rate'     => 0.5,
			]
		);

		$this->assertEquals( 'EUR', $adapted_product->getPrice()->getCurrency() );
		$this->assertEquals( 5.0, $adapted_product->getPrice()->getValue() );
	}

	public function test_currency_override_prefers_wpml_price_over_exchange_rate() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
			]
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( 8.0 );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'FR',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
				'exchange_rate'     => 0.5,
			]
		);

		$this->assertEquals( 8.0, $adapted_product->getPrice()->getValue() );
	}

	public function test_currency_override_uses_exchange_rate_for_sale_price() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 8,
				'regular_price' => 10,
				'sale_price'    => 8,
			]
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( null );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'DE',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
				'exchange_rate'     => 0.5,
			]
		);

		$this->assertEquals( 5.0, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 'EUR', $adapted_product->getSalePrice()->getCurrency() );
		$this->assertEquals( 4.0, $adapted_product->getSalePrice()->getValue() );
	}

	public function test_currency_override_exchange_rate_skips_expired_sale() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
				'sale_price'    => 8,
			]
		);
		// Not saved, so WooCommerce does not clear the expired sale on its own.
		$product->set_date_on_sale_to( strtotime( '-1 day' ) );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'DE',
				'currency_override' => 'EUR',
				'exchange_rate'     => 0.5,
			]
		);

		$this->assertEquals( 5.0, $adapted_product->getPrice()->getValue() );
		$this->assertNull( $adapted_product->getSalePrice() );
	}

	public function test_currency_override_exchange_rate_leaves_price_unset_without_regular_price() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => '',
				'regular_price' => '',
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'DE',
				'currency_override' => 'EUR',
				'exchange_rate'     => 0.5,
			]
		);

		$this->assertNull( $adapted_product->getPrice() );
	}

	public function test_currency_override_exchange_rate_promotes_active_price_to_sale() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
			]
		);

		// Dynamic-pricing plugin lowers the active price with no sale price set.
		$filter = function () {
			return 8;
		};
		add_filter( 'woocommerce_product_get_price', $filter );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'DE',
				'currency_override' => 'EUR',
				'exchange_rate'     => 0.5,
			]
		);

		remove_filter( 'woocommerce_product_get_price', $filter );

		$this->assertEquals( 5.0, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 'EUR', $adapted_product->getSalePrice()->getCurrency() );
		$this->assertEquals( 4.0, $adapted_product->getSalePrice()->getValue() );
	}

	public function test_currency_override_exchange_rate_converts_sale_when_only_wpml_sale_missing() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 8,
				'regular_price' => 10,
				'sale_price'    => 8,
			]
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( 9.0 );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'DE',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
				'exchange_rate'     => 0.5,
			]
		);

		// Same rule as the sync step: WPML regular price, rate-converted sale price.
		$this->assertEquals( 9.0, $adapted_product->getPrice()->getValue() );
		$this->assertEquals( 4.0, $adapted_product->getSalePrice()->getValue() );
	}

	/**
	 * @dataProvider unusable_exchange_rates
	 *
	 * @param mixed $exchange_rate
	 */
	public function test_currency_override_ignores_unusable_exchange_rate( $exchange_rate ) {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
			]
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'DE',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
				'exchange_rate'     => $exchange_rate,
			]
		);

		// No usable rate and no WPML conversion: price stays unset so the entry is skipped.
		$this->assertNull( $adapted_product->getPrice() );
	}

	public function unusable_exchange_rates(): array {
		return [
			'zero'     => [ 0 ],
			'negative' => [ -2.0 ],
			'infinite' => [ INF ],
			'nan'      => [ NAN ],
			'string'   => [ 'abc' ],
		];
	}

	public function test_exchange_rate_ignored_without_currency_override() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
				'exchange_rate' => 0.5,
			]
		);

		$this->assertEquals( get_woocommerce_currency(), $adapted_product->getPrice()->getCurrency() );
		$this->assertEquals( 10, $adapted_product->getPrice()->getValue() );
	}

	public function test_no_currency_override_uses_store_currency() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
			]
		);

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'    => $product,
				'targetCountry' => 'US',
			]
		);

		$this->assertEquals( get_woocommerce_currency(), $adapted_product->getPrice()->getCurrency() );
		$this->assertEquals( 10, $adapted_product->getPrice()->getValue() );
	}

	public function test_currency_override_skips_sale_when_sale_price_empty() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
			]
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( 8.0 );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'FR',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
			]
		);

		$this->assertNull( $adapted_product->getSalePrice() );
		$this->assertNull( $adapted_product->getSalePriceEffectiveDate() );
	}

	public function test_currency_override_does_not_promote_active_price_to_sale() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 10,
				'regular_price' => 10,
			]
		);

		// Simulate a dynamic-pricing plugin filtering the active price below the regular,
		// with no sale price set on the product.
		add_filter(
			'woocommerce_product_get_price',
			function () {
				return 8;
			}
		);

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( 8.0 );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'FR',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
			]
		);

		$this->assertNull( $adapted_product->getSalePrice() );
	}

	public function test_currency_override_uses_per_currency_sale_dates_when_wpml_returns_them() {
		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 8,
				'regular_price' => 10,
				'sale_price'    => 8,
			]
		);

		$per_currency_dates = '2026-01-01T00:00:00+00:00/2027-01-01T00:00:00+00:00';

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( 8.0 );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( 6.4 );
		$wpml->method( 'get_product_sale_dates_in_currency' )->willReturn( $per_currency_dates );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'FR',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
			]
		);

		$this->assertEquals( $per_currency_dates, $adapted_product->getSalePriceEffectiveDate() );
	}

	public function test_currency_override_falls_back_to_base_sale_dates_when_no_per_currency_dates() {
		$start = new WC_DateTime( '2026-01-01' );
		$end   = new WC_DateTime( '2027-01-01' );

		$product = WC_Helper_Product::create_simple_product(
			false,
			[
				'price'         => 8,
				'regular_price' => 10,
				'sale_price'    => 8,
			]
		);
		$product->set_date_on_sale_from( $start );
		$product->set_date_on_sale_to( $end );
		$product->save();

		$wpml = $this->createMock( WPML::class );
		$wpml->method( 'get_product_price_in_currency' )->willReturn( 8.0 );
		$wpml->method( 'get_product_sale_price_in_currency' )->willReturn( 6.4 );
		$wpml->method( 'get_product_sale_dates_in_currency' )->willReturn( null );

		$adapted_product = new WCProductAdapter(
			[
				'wc_product'        => $product,
				'targetCountry'     => 'FR',
				'wpml'              => $wpml,
				'currency_override' => 'EUR',
			]
		);

		$this->assertEquals(
			sprintf( '%s/%s', (string) $start, (string) $end ),
			$adapted_product->getSalePriceEffectiveDate()
		);
	}

	public function setUp(): void {
		parent::setUp();

		update_option( 'woocommerce_dimension_unit', 'cm' );
		update_option( 'woocommerce_weight_unit', 'g' );
		update_option( 'woocommerce_currency', 'USD' );
	}

	public function tearDown(): void {
		parent::tearDown();

		// remove any added filter
		remove_all_filters( 'woocommerce_product_get_price' );
		remove_all_filters( 'woocommerce_gla_dimension_unit' );
		remove_all_filters( 'woocommerce_gla_weight_unit' );
		remove_all_filters( 'woocommerce_gla_product_attribute_value_price' );
		remove_all_filters( 'woocommerce_gla_product_attribute_value_sale_price' );
		remove_all_filters( 'wc_tax_enabled' );
		remove_all_filters( 'woocommerce_prices_include_tax' );
		remove_all_filters( 'woocommerce_gla_product_description_apply_shortcodes' );
		remove_all_filters( 'woocommerce_gla_use_short_description' );
		remove_all_filters( 'woocommerce_gla_product_attribute_value_description' );
		remove_all_filters( 'woocommerce_gla_product_attribute_values' );

		// remove added shortcodes
		remove_shortcode( 'wc_gla_sample_test_shortcode' );

		$this->unregister_context_block();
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
			self::CONTEXT_BLOCK,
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
		if ( WP_Block_Type_Registry::get_instance()->is_registered( self::CONTEXT_BLOCK ) ) {
			unregister_block_type( self::CONTEXT_BLOCK );
		}
	}

	/**
	 * Gets the description the adapter builds for a product.
	 *
	 * @param WC_Product      $product        Product to adapt.
	 * @param WC_Product|null $parent_product Parent product for a variation.
	 *
	 * @return string
	 */
	protected function get_adapted_description( WC_Product $product, ?WC_Product $parent_product = null ): string {
		$args = [
			'wc_product'    => $product,
			'targetCountry' => 'US',
		];

		if ( $parent_product ) {
			$args['parent_wc_product'] = $parent_product;
		}

		return ( new WCProductAdapter( $args ) )->getDescription();
	}
}
