<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Ads;

use Automattic\WooCommerce\GoogleListingsAndAds\Ads\AssetSuggestionsService;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\DataTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\ArrayUtil;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\DimensionUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\ImageUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\SiteInfoUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AssetFieldType;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsAssetGroupAsset;
use PHPUnit\Framework\MockObject\MockObject;
use Exception;
use WC_Helper_Product;
use wpdb;


defined( 'ABSPATH' ) || exit;

/**
 * Class AssetSuggestionsServiceTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Ads
 */
class AssetSuggestionsServiceTest extends UnitTest {

	use DataTrait;

	/** @var MockObject|ImageUtility $image_utility */
	protected $image_utility;

	/** @var MockObject|AdsAssetGroupAsset $asset_group_asset */
	protected $asset_group_asset;

	/** @var AssetSuggestionsService $asset_suggestions */
	protected $asset_suggestions;

	/** @var DimensionUtility $big_image */
	protected $big_image;

	/** @var DimensionUtility $small_image */
	protected $small_image;

	/** @var DimensionUtility $normal_image */
	protected $normal_image;

	/** @var DimensionUtility $suggested_image_square */
	protected $suggested_image_square;

	/** @var DimensionUtility $suggested_image_landscape */
	protected $suggested_image_landscape;

	/** @var DimensionUtility $suggested_image_portrait */
	protected $suggested_image_portrait;

	/** @var \WP_Post $post */
	protected $post;

	/** @var \WP_Term $term */
	protected $term;

	/** @var array $suggested_post */
	protected $suggested_post;

	/** @var array $suggested_term */
	protected $suggested_term;

	/** @var MockObject|WC $wc */
	protected $wc;

	/** @var MockObject|WP $wp */
	protected $wp;

	/** @var MockObject|wpdb $wpdb */
	protected $wpdb;

	protected const DEFAULT_PER_PAGE                 = 30;
	protected const DEFAULT_PER_PAGE_POSTS           = 15;
	protected const EMPTY_SEARCH                     = '';
	protected const TEST_SEARCH                      = 'mySearch';
	protected const DEFAULT_MAXIMUM_MARKETING_IMAGES = 20;
	protected const INVALID_ID                       = 123456;
	protected const SQUARE_MARKETING_IMAGE_KEY       = 'gla_square_marketing_asset';
	protected const MARKETING_IMAGE_KEY              = 'gla_marketing_asset';
	protected const PORTRAIT_MARKETING_IMAGE_KEY     = 'gla_portrait_marketing_asset';
	protected const LOGO_IMAGE_KEY                   = 'gla_logo_asset';
	protected const HOMEPAGE_KEY_ID                  = 0;


	protected const TEST_POST_TYPES               = [
		'post',
		'page',
		'product',
		'attachment',
	];
	protected const TEST_POST_TYPES_NO_ATTACHMENT = [
		'post',
		'page',
		'product',
	];

	protected const TEST_TAXONOMIES = [
		'taxonomy_1',
		'taxonomy_2',
		'taxonomy_3',
	];

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->wp                = $this->createMock( WP::class );
		$this->wc                = $this->createMock( WC::class );
		$this->image_utility     = $this->createMock( ImageUtility::class );
		$this->wpdb              = $this->createMock( wpdb::class );
		$this->asset_group_asset = $this->createMock( AdsAssetGroupAsset::class );

		$this->asset_suggestions = new AssetSuggestionsService( $this->wp, $this->wc, $this->image_utility, $this->wpdb, $this->asset_group_asset );

		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->post = $this->factory()->post->create_and_get( [ 'post_title' => 'Abcd' ] );
		$this->term = $this->factory()->term->create_and_get( [ 'name' => 'bcde' ] );

		$this->suggested_post = $this->format_url_post_item( $this->post );
		$this->suggested_term = $this->format_url_term_item( $this->term );

		$this->big_image                 = new DimensionUtility( 2000, 2000 );
		$this->small_image               = new DimensionUtility( 50, 50 );
		$this->normal_image              = new DimensionUtility( 600, 600 );
		$this->suggested_image_square    = new DimensionUtility( 1200, 1200 );
		$this->suggested_image_landscape = new DimensionUtility( 1200, 628 );
		$this->suggested_image_portrait  = new DimensionUtility( 480, 600 );

		// Disable logo image by default. There is a specific test for the logo asset.
		add_filter( 'theme_mod_custom_logo', '__return_false' );
	}

	protected function format_url_post_item( $post ) {
		return [
			'id'    => $post->ID,
			'type'  => 'post',
			'title' => $post->post_title,
			'url'   => get_permalink( $post->ID ),
		];
	}

	protected function format_url_term_item( $term ) {
		return [
			'id'    => $term->term_id,
			'type'  => 'term',
			'title' => $term->name,
			'url'   => get_term_link( $term->term_id, $term->taxonomy ),
		];
	}

	protected function format_homepage_asset_response() {
		return array_merge(
			[
				AssetFieldType::HEADLINE      => [ 'Homepage' ],
				AssetFieldType::LONG_HEADLINE => [ SiteInfoUtility::get_site_name() . ': Homepage' ],
				AssetFieldType::DESCRIPTION   => ArrayUtil::remove_empty_values( [ 'Homepage', SiteInfoUtility::get_site_description() ] ),
				'display_url_path'            => [],
				'final_url'                   => get_bloginfo( 'url' ),
			],
			$this->get_suggestions_common_fields( [] )
		);
	}

	protected function format_post_asset_response( $post, array $marketing_images = [] ): array {
		return array_merge(
			[
				AssetFieldType::HEADLINE      => [ $post->post_title ],
				AssetFieldType::LONG_HEADLINE => [ SiteInfoUtility::get_site_name() . ': ' . $post->post_title ],
				AssetFieldType::DESCRIPTION   => ArrayUtil::remove_empty_values( [ $post->post_excerpt, SiteInfoUtility::get_site_description() ] ),
				'display_url_path'            => [ $post->post_name ],
				'final_url'                   => get_permalink( $post->ID ),
			],
			$this->get_suggestions_common_fields( $marketing_images )
		);
	}

	protected function format_term_asset_response( $term, array $marketing_images = [] ): array {
		return array_merge(
			[
				AssetFieldType::HEADLINE      => [ $term->name ],
				AssetFieldType::LONG_HEADLINE => [ SiteInfoUtility::get_site_name() . ': ' . $term->name ],
				AssetFieldType::DESCRIPTION   => ArrayUtil::remove_empty_values( [ wp_strip_all_tags( $term->description ), SiteInfoUtility::get_site_description() ] ),
				'display_url_path'            => [ $term->slug ],
				'final_url'                   => get_term_link( $term->term_id ),
			],
			$this->get_suggestions_common_fields( $marketing_images )
		);
	}

	protected function get_suggestions_common_fields( $marketing_images ) {
		return [
			AssetFieldType::LOGO                     => ArrayUtil::remove_empty_values( [ wp_get_attachment_image_url( get_theme_mod( 'custom_logo' ) ) ] ),
			AssetFieldType::BUSINESS_NAME            => SiteInfoUtility::get_site_name(),
			AssetFieldType::SQUARE_MARKETING_IMAGE   => $marketing_images[ self::SQUARE_MARKETING_IMAGE_KEY ] ?? [],
			AssetFieldType::MARKETING_IMAGE          => $marketing_images[ self::MARKETING_IMAGE_KEY ] ?? [],
			AssetFieldType::PORTRAIT_MARKETING_IMAGE => $marketing_images[ self::PORTRAIT_MARKETING_IMAGE_KEY ] ?? [],
			AssetFieldType::CALL_TO_ACTION_SELECTION => null,
		];
	}

	protected function update_size_image( int $attachmend_id, DimensionUtility $size, array $size_types = [] ): void {
		$metadata           = wp_get_attachment_metadata( $attachmend_id );
		$metadata['width']  = $size->x;
		$metadata['height'] = $size->y;

		foreach ( $size_types as $size_type ) {
			$metadata['sizes'][ $size_type ] = [
				'file'   => $metadata['file'],
				'width'  => $this->normal_image->x,
				'height' => $this->normal_image->y,
			];
		}

		wp_update_attachment_metadata( $attachmend_id, $metadata );
	}

	protected function get_test_image() {
		return $this->factory()->attachment->create_upload_object( $this->get_data_file_path( 'test-image-1.png' ) );
	}

	public function test_get_post_suggestions() {
		$this->wp->expects( $this->once() )
		->method( 'get_post_types' )
		->willReturn( self::TEST_POST_TYPES );

		// Should be called without the attachment type
		$this->wp->expects( $this->once() )
		->method( 'get_posts' )
		->with(
			[
				'post_type'        => self::TEST_POST_TYPES_NO_ATTACHMENT,
				'posts_per_page'   => self::DEFAULT_PER_PAGE_POSTS,
				'post_status'      => 'publish',
				'has_password'     => false,
				'search_title'     => self::TEST_SEARCH,
				'offset'           => 0,
				'suppress_filters' => false,

			]
		)
		->willReturn( [ $this->post ] );

		$this->wp->expects( $this->once() )
		->method( 'get_taxonomies' );

		$this->wp->expects( $this->once() )
		->method( 'get_terms' )
		->willReturn( [] );

		$this->assertEquals( [ $this->suggested_post ], $this->asset_suggestions->get_final_url_suggestions( self::TEST_SEARCH ) );
	}

	public function test_get_term_suggestions() {
		$this->wp->expects( $this->once() )
		->method( 'get_post_types' )
		->willReturn( self::TEST_POST_TYPES );

		$this->wp->expects( $this->once() )
		->method( 'get_posts' )
		->willReturn( [ $this->post ] );

		$this->wp->expects( $this->once() )
		->method( 'get_taxonomies' )
		->willReturn( self::TEST_TAXONOMIES );

		$this->wp->expects( $this->once() )
		->method( 'get_terms' )
		->with(
			[
				'taxonomy'   => self::TEST_TAXONOMIES,
				'hide_empty' => false,
				'number'     => self::DEFAULT_PER_PAGE - 1,
				'name__like' => self::TEST_SEARCH,
			]
		)
		->willReturn( [ $this->term ] );

		$this->assertEquals( [ $this->suggested_post, $this->suggested_term ], $this->asset_suggestions->get_final_url_suggestions( self::TEST_SEARCH ) );
	}

	public function test_get_urls_suggestions_with_no_posts_results() {
		$this->wp->expects( $this->once() )
		->method( 'get_post_types' )
		->willReturn( self::TEST_POST_TYPES );

		$this->wp->expects( $this->once() )
		->method( 'get_posts' )
		->willReturn( [] );

		$this->wp->expects( $this->once() )
		->method( 'get_taxonomies' )
		->willReturn( self::TEST_TAXONOMIES );

		// Should try to retrieve all results from the terms
		$this->wp->expects( $this->once() )
		->method( 'get_terms' )
		->with(
			[
				'taxonomy'   => self::TEST_TAXONOMIES,
				'hide_empty' => false,
				'number'     => self::DEFAULT_PER_PAGE,
				'name__like' => self::TEST_SEARCH,
			]
		)
		->willReturn( [ $this->term ] );

		$this->assertEquals( [ $this->suggested_term ], $this->asset_suggestions->get_final_url_suggestions( self::TEST_SEARCH ) );
	}

	public function test_get_urls_suggestions_order_by_title() {
		$post = $this->factory()->post->create_and_get( [ 'post_title' => 'ZAbcd' ] );
		$term = $this->factory()->term->create_and_get( [ 'name' => 'Abcde' ] );

		$this->wp->expects( $this->once() )
		->method( 'get_posts' )
		->willReturn(
			[
				$post,
			]
		);

		// Should try to retrieve all results from the terms
		$this->wp->expects( $this->once() )
		->method( 'get_terms' )
		->willReturn(
			[
				$term,
			]
		);

		// Term item should go first
		$this->assertEquals( [ $this->format_url_term_item( $term ), $this->format_url_post_item( $post ) ], $this->asset_suggestions->get_final_url_suggestions( self::TEST_SEARCH ) );
	}

	public function test_get_default_urls() {
		$shop = $this->factory()->post->create_and_get( [ 'post_title' => 'Shop' ] );

		$this->wp->expects( $this->once() )
		->method( 'get_shop_page' )
		->willReturn(
			$shop
		);

		$this->assertEquals(
			[
				[
					'id'    => self::HOMEPAGE_KEY_ID,
					'type'  => 'homepage',
					'title' => 'Homepage',
					'url'   => get_bloginfo( 'url' ),
				],
				$this->format_url_post_item( $shop ),
			],
			$this->asset_suggestions->get_final_url_suggestions()
		);
	}


	public function test_get_extra_urls_results() {
		$per_page       = 5;
		$per_page_posts = 3;
		$post           = $this->factory()->post->create_and_get();
		$posts_ids      = $this->factory()->post->create_many( $per_page_posts );

		$this->wp->expects( $this->exactly( 2 ) )
		->method( 'get_posts' )
		->willReturnOnConsecutiveCalls(
			get_posts(
				[
					'include' => $posts_ids,
				]
			),
			[ $post ]
		);

		// Should try to retrieve all results from the terms
		$this->wp->expects( $this->once() )
		->method( 'get_terms' )
		->willReturn(
			[]
		);

		$expected = [ $this->format_url_post_item( $post ) ];

		foreach ( $posts_ids as $post_id ) {
			$expected[] = $this->format_url_post_item( get_post( $post_id ) );
		}

		$this->assertEquals( $expected, $this->asset_suggestions->get_final_url_suggestions( self::TEST_SEARCH, $per_page ) );
	}

	public function test_get_non_static_homepage() {
		$this->wp->expects( $this->once() )
		->method( 'get_static_homepage' )
		->willReturn(
			null
		);

		$this->wp->expects( $this->exactly( 2 ) )
		->method( 'get_posts' )
		->withConsecutive(
			[
				[],
			],
			[
				[
					'post_type'       => 'attachment',
					'post_mime_type'  => [ 'image/jpeg', 'image/png', 'image/jpg' ],
					'fields'          => 'ids',
					'numberposts'     => self::DEFAULT_MAXIMUM_MARKETING_IMAGES,
					'post_parent__in' => [ $this->post->ID ],
				],
			]
		)
		->willReturnOnConsecutiveCalls(
			[ $this->post ],
			[],
		);

		$this->assertEquals( $this->format_homepage_asset_response(), $this->asset_suggestions->get_assets_suggestions( self::HOMEPAGE_KEY_ID, 'homepage' ) );
	}

	public function test_get_static_homepage() {
		update_option( 'show_on_front', 'page' );

		$this->wp->expects( $this->once() )
		->method( 'get_static_homepage' )
		->willReturn(
			$this->post
		);

		$this->assertEquals( $this->format_post_asset_response( $this->post ), $this->asset_suggestions->get_assets_suggestions( self::HOMEPAGE_KEY_ID, 'homepage' ) );
	}

	public function test_get_post_assets() {
		$image_id = $this->get_test_image();

		$this->update_size_image( $image_id, $this->big_image );

		$this->image_utility->expects( $this->exactly( 3 ) )
		->method( 'recommend_size' )
		->willReturnOnConsecutiveCalls( $this->suggested_image_square, $this->suggested_image_landscape, $this->suggested_image_portrait );

		// Both images should be resized
		$this->image_utility->expects( $this->exactly( 3 ) )
		->method( 'maybe_add_subsize_image' )
		->willReturn( true );

		$this->wp->expects( $this->once() )
			->method( 'get_posts' )
			->with(
				[
					'post_type'      => 'attachment',
					'post_mime_type' => [ 'image/jpeg', 'image/png', 'image/jpg' ],
					'numberposts'    => self::DEFAULT_MAXIMUM_MARKETING_IMAGES,
					'fields'         => 'ids',
					'post_parent'    => $this->post->ID,
				]
			)->willReturn( [ $image_id ] );

		$images[ self::SQUARE_MARKETING_IMAGE_KEY ]   = [ wp_get_attachment_image_url( $image_id ) ];
		$images[ self::MARKETING_IMAGE_KEY ]          = [ wp_get_attachment_image_url( $image_id ) ];
		$images[ self::PORTRAIT_MARKETING_IMAGE_KEY ] = [ wp_get_attachment_image_url( $image_id ) ];

		$this->assertEquals( $this->format_post_asset_response( $this->post, $images ), $this->asset_suggestions->get_assets_suggestions( $this->post->ID, 'post' ) );
	}

	public function test_get_post_assets_for_products() {
		$post     = $this->factory()->post->create_and_get( [ 'post_type' => 'product' ] );
		$image_id = $this->get_test_image();

		// Update size and create both subsize.
		$this->update_size_image( $image_id, $this->normal_image, [ self::SQUARE_MARKETING_IMAGE_KEY, self::MARKETING_IMAGE_KEY, self::PORTRAIT_MARKETING_IMAGE_KEY ] );

		$this->image_utility->expects( $this->exactly( 3 ) )
		->method( 'recommend_size' )
		->willReturnOnConsecutiveCalls( $this->suggested_image_square, $this->suggested_image_landscape, $this->suggested_image_portrait );

		// Should not create any subsize because already exists
		$this->image_utility->expects( $this->exactly( 0 ) )->
		method( 'maybe_add_subsize_image' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_gallery_image_ids( [ $image_id ] );

		$this->wc->expects( $this->once() )
			->method( 'maybe_get_product' )
			->willReturn( $product );

		$images[ self::SQUARE_MARKETING_IMAGE_KEY ]   = [ wp_get_attachment_image_url( $image_id, self::SQUARE_MARKETING_IMAGE_KEY ) ];
		$images[ self::MARKETING_IMAGE_KEY ]          = [ wp_get_attachment_image_url( $image_id, self::MARKETING_IMAGE_KEY ) ];
		$images[ self::PORTRAIT_MARKETING_IMAGE_KEY ] = [ wp_get_attachment_image_url( $image_id, self::PORTRAIT_MARKETING_IMAGE_KEY ) ];

		$this->assertEquals( $this->format_post_asset_response( $post, $images ), $this->asset_suggestions->get_assets_suggestions( $post->ID, 'post' ) );
	}

	public function test_get_shop_assets() {
		$image_post_id    = $this->get_test_image();
		$image_product_id = $this->get_test_image();

		$this->update_size_image( $image_post_id, $this->normal_image, [ self::SQUARE_MARKETING_IMAGE_KEY, self::MARKETING_IMAGE_KEY, self::PORTRAIT_MARKETING_IMAGE_KEY ] );
		$this->update_size_image( $image_product_id, $this->normal_image, [ self::SQUARE_MARKETING_IMAGE_KEY, self::MARKETING_IMAGE_KEY, self::PORTRAIT_MARKETING_IMAGE_KEY ] );

		update_option( 'woocommerce_shop_page_id', $this->post->ID );

		$this->image_utility->expects( $this->exactly( 6 ) )
		->method( 'recommend_size' )
		->willReturn( $this->suggested_image_square );

		// Should not create any subsize because already exists
		$this->image_utility->expects( $this->exactly( 0 ) )->
		method( 'maybe_add_subsize_image' );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_gallery_image_ids( [ $image_product_id ] );

		$this->wp->expects( $this->exactly( 3 ) )
			->method( 'get_posts' )
			->willReturnOnConsecutiveCalls( [ $image_post_id ], [ $product->get_id() ], [ $image_product_id ] );

		$images[ self::SQUARE_MARKETING_IMAGE_KEY ]   = [ wp_get_attachment_image_url( $image_post_id, self::SQUARE_MARKETING_IMAGE_KEY ), wp_get_attachment_image_url( $image_product_id, self::SQUARE_MARKETING_IMAGE_KEY ) ];
		$images[ self::MARKETING_IMAGE_KEY ]          = [ wp_get_attachment_image_url( $image_post_id, self::MARKETING_IMAGE_KEY ), wp_get_attachment_image_url( $image_product_id, self::MARKETING_IMAGE_KEY ) ];
		$images[ self::PORTRAIT_MARKETING_IMAGE_KEY ] = [ wp_get_attachment_image_url( $image_post_id, self::PORTRAIT_MARKETING_IMAGE_KEY ), wp_get_attachment_image_url( $image_product_id, self::PORTRAIT_MARKETING_IMAGE_KEY ) ];

		$this->assertEquals( $this->format_post_asset_response( $this->post, $images ), $this->asset_suggestions->get_assets_suggestions( $this->post->ID, 'post' ) );
	}

	public function test_get_post_assets_html_inserted_image() {
		$image_id = $this->get_test_image();

		$post_html_image = $this->factory()->post->create_and_get( [ 'post_content' => '<img src="' . wp_get_attachment_image_url( $image_id ) . '" />' ] );

		$this->image_utility->expects( $this->exactly( 3 ) )
		->method( 'recommend_size' )
		->willReturnOnConsecutiveCalls( $this->suggested_image_square, $this->suggested_image_landscape, $this->suggested_image_portrait );

		$this->image_utility->expects( $this->exactly( 3 ) )
		->method( 'maybe_add_subsize_image' )
		->willReturn( true );

		$this->wp->expects( $this->once() )
			->method( 'get_posts' )
			->with(
				[
					'post_type'      => 'attachment',
					'post_mime_type' => [ 'image/jpeg', 'image/png', 'image/jpg' ],
					'numberposts'    => self::DEFAULT_MAXIMUM_MARKETING_IMAGES,
					'fields'         => 'ids',
					'post_parent'    => $post_html_image->ID,
				]
			)->willReturn( [] );

		$images[ self::SQUARE_MARKETING_IMAGE_KEY ]   = [ wp_get_attachment_image_url( $image_id ) ];
		$images[ self::MARKETING_IMAGE_KEY ]          = [ wp_get_attachment_image_url( $image_id ) ];
		$images[ self::PORTRAIT_MARKETING_IMAGE_KEY ] = [ wp_get_attachment_image_url( $image_id ) ];

		$this->assertEquals( $this->format_post_asset_response( $post_html_image, $images ), $this->asset_suggestions->get_assets_suggestions( $post_html_image->ID, 'post' ) );
	}

	public function test_get_invalid_post_id() {
		$this->assert_rejected_as_invalid_id( self::INVALID_ID, 'post' );
	}

	public function test_get_trash_post() {
		$post = $this->factory()->post->create_and_get( [ 'post_status' => 'trash' ] );
		$this->expectException( Exception::class );
		$this->asset_suggestions->get_assets_suggestions( $post->ID, 'post' );
	}

	public function test_get_term_with_product() {
		$post         = $this->factory()->post->create_and_get( [ 'post_type' => 'product' ] );
		$image_post_1 = $this->get_test_image();
		$image_post_2 = $this->get_test_image();

		$this->update_size_image( $image_post_1, $this->small_image );
		$this->update_size_image( $image_post_2, $this->normal_image );

		$this->image_utility->expects( $this->exactly( 6 ) )
		->method( 'recommend_size' )
		->willReturn( $this->suggested_image_square );

		// One image is too small and the other one is ok.
		$this->image_utility->expects( $this->exactly( 6 ) )
		->method( 'maybe_add_subsize_image' )
		->willReturnOnConsecutiveCalls( false, false, false, true, true, true );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_image_id( $image_post_2 );
		$post->ID = $product->get_id();

		$posts_ids_assigned_to_term = [ $this->post, $post ];

		$args_posts_assigned_to_term = [
			'post_type'   => 'any',
			'numberposts' => self::DEFAULT_MAXIMUM_MARKETING_IMAGES,
			'tax_query'   => [
				[
					'taxonomy'         => $this->term->taxonomy,
					'terms'            => $this->term->term_id,
					'field'            => 'term_id',
					'include_children' => false,
				],
			],
		];

		$args_post_image_attachments = [
			'post_type'       => 'attachment',
			'post_mime_type'  => [ 'image/jpeg', 'image/png', 'image/jpg' ],
			'fields'          => 'ids',
			'numberposts'     => self::DEFAULT_MAXIMUM_MARKETING_IMAGES,
			'post_parent__in' => [ $this->post->ID, $product->get_id() ],
		];

		$this->wp->expects( $this->exactly( 2 ) )
			->method( 'get_posts' )
			->withConsecutive(
				[ $args_posts_assigned_to_term ],
				[ $args_post_image_attachments ],
			)
			->willReturnOnConsecutiveCalls( $posts_ids_assigned_to_term, [ $image_post_1, $image_post_2 ] );

		$images[ self::SQUARE_MARKETING_IMAGE_KEY ]   = [ wp_get_attachment_image_url( $image_post_2 ) ];
		$images[ self::MARKETING_IMAGE_KEY ]          = [ wp_get_attachment_image_url( $image_post_2 ) ];
		$images[ self::PORTRAIT_MARKETING_IMAGE_KEY ] = [ wp_get_attachment_image_url( $image_post_2 ) ];

		$this->assertEquals( $this->format_term_asset_response( $this->term, $images ), $this->asset_suggestions->get_assets_suggestions( $this->term->term_id, 'term' ) );
	}

	public function test_get_term_without_product() {
		$post                       = $this->factory()->post->create_and_get();
		$posts_ids_assigned_to_term = [ $this->post, $post ];

		$this->wc->expects( $this->never() )
			->method( 'maybe_get_product' );

		$this->wp->expects( $this->exactly( 2 ) )
			->method( 'get_posts' )
			->willReturnOnConsecutiveCalls( $posts_ids_assigned_to_term, [] );

		$this->assertEquals( $this->format_term_asset_response( $this->term ), $this->asset_suggestions->get_assets_suggestions( $this->term->term_id, 'term' ) );
	}

	public function test_get_term_without_assigned_posts() {
		$posts_ids_assigned_to_term = [];

		$this->wc->expects( $this->never() )
			->method( 'maybe_get_product' );

		$this->wp->expects( $this->exactly( 1 ) )
			->method( 'get_posts' )
			->willReturn( $posts_ids_assigned_to_term );

		$this->assertEquals( $this->format_term_asset_response( $this->term, [] ), $this->asset_suggestions->get_assets_suggestions( $this->term->term_id, 'term' ) );
	}

	public function test_get_invalid_term_id() {
		$this->assert_rejected_as_invalid_id( self::INVALID_ID, 'term' );
	}

	public function test_assets_with_logo() {
		$image_id = $this->get_test_image();

		add_filter(
			'theme_mod_custom_logo',
			function () use ( $image_id ) {
				return $image_id; }
		);

		$this->update_size_image( $image_id, $this->big_image );

		$this->image_utility->expects( $this->exactly( 1 ) )
		->method( 'recommend_size' )
		->willReturn( $this->suggested_image_square );

		$this->image_utility->expects( $this->exactly( 1 ) )
		->method( 'maybe_add_subsize_image' )
		->willReturn( true );

		$images[ self::LOGO_IMAGE_KEY ] = [ wp_get_attachment_image_url( $image_id ) ];

		$this->assertEquals( $this->format_post_asset_response( $this->post, $images ), $this->asset_suggestions->get_assets_suggestions( $this->post->ID, 'post' ) );
	}


	public function tests_assets_with_similar_size() {
		$image_id = $this->get_test_image();

		$this->update_size_image( $image_id, $this->suggested_image_square );

		$this->image_utility->expects( $this->exactly( 3 ) )
		->method( 'recommend_size' )
		->willReturn( $this->suggested_image_square );

		// It should not create a subsize because the original image already has the suggested size.
		$this->image_utility->expects( $this->exactly( 0 ) )
		->method( 'maybe_add_subsize_image' );

		$this->wp->expects( $this->exactly( 1 ) )
		->method( 'get_posts' )
		->willReturn( [ $image_id ] );

		$images[ self::SQUARE_MARKETING_IMAGE_KEY ]   = [ wp_get_attachment_image_url( $image_id ) ];
		$images[ self::MARKETING_IMAGE_KEY ]          = [ wp_get_attachment_image_url( $image_id ) ];
		$images[ self::PORTRAIT_MARKETING_IMAGE_KEY ] = [ wp_get_attachment_image_url( $image_id ) ];

		$this->assertEquals( $this->format_post_asset_response( $this->post, $images ), $this->asset_suggestions->get_assets_suggestions( $this->post->ID, 'post' ) );
	}

	public function tests_assets_image_too_small_size() {
		$image_id = $this->get_test_image();

		$this->update_size_image( $image_id, $this->suggested_image_square );

		$this->image_utility->expects( $this->exactly( 3 ) )
		->method( 'recommend_size' )
		->willReturn( false );

		// It should not create a subsize because the original image already has the suggested size.
		$this->image_utility->expects( $this->exactly( 0 ) )
		->method( 'maybe_add_subsize_image' );

		$this->wp->expects( $this->exactly( 1 ) )
		->method( 'get_posts' )
		->willReturn( [ $image_id ] );

		$images[ self::SQUARE_MARKETING_IMAGE_KEY ]   = [];
		$images[ self::MARKETING_IMAGE_KEY ]          = [];
		$images[ self::PORTRAIT_MARKETING_IMAGE_KEY ] = [];

		$this->assertEquals( $this->format_post_asset_response( $this->post, $images ), $this->asset_suggestions->get_assets_suggestions( $this->post->ID, 'post' ) );
	}

	public function test_get_asset_suggestions_with_empty_asset_group() {
		$this->asset_group_asset->expects( $this->exactly( 1 ) )
			->method( 'get_assets_by_final_url' )
			->with( get_permalink( $this->post->ID ) )
			->willReturn( [] );

			$this->assertEquals( $this->format_post_asset_response( $this->post ), $this->asset_suggestions->get_assets_suggestions( $this->post->ID, 'post' ) );
	}

	public function test_get_asset_suggestions_with_assets_from_asset_group() {
		$this->asset_group_asset->expects( $this->exactly( 1 ) )
			->method( 'get_assets_by_final_url' )
			->with( get_permalink( $this->post->ID ), true )
			->willReturn(
				[
					AssetFieldType::HEADLINE    => [ 'headline1', 'headline2' ],
					AssetFieldType::DESCRIPTION => [ 'description1', 'description2' ],
					AssetFieldType::CALL_TO_ACTION_SELECTION => 'learn_more',
				],
			);

			$expected = [
				AssetFieldType::HEADLINE                 => [ 'headline1', 'headline2' ],
				AssetFieldType::DESCRIPTION              => [ 'description1', 'description2' ],
				AssetFieldType::CALL_TO_ACTION_SELECTION => 'learn_more',
				'final_url'                              => get_permalink( $this->post->ID ),
			];

			$this->assertEquals( array_merge( $this->get_suggestions_common_fields( [] ), $expected ), $this->asset_suggestions->get_assets_suggestions( $this->post->ID, 'post' ) );
	}

	public function test_get_asset_suggestions_with_assets_from_asset_group_empty_call_to_action() {
		$this->asset_group_asset->expects( $this->exactly( 1 ) )
			->method( 'get_assets_by_final_url' )
			->with( get_permalink( $this->post->ID ), true )
			->willReturn(
				[
					AssetFieldType::HEADLINE    => [ 'headline1', 'headline2' ],
					AssetFieldType::DESCRIPTION => [ 'description1', 'description2' ],
				],
			);

			$expected = [
				AssetFieldType::HEADLINE                 => [ 'headline1', 'headline2' ],
				AssetFieldType::DESCRIPTION              => [ 'description1', 'description2' ],
				AssetFieldType::CALL_TO_ACTION_SELECTION => null,
				'final_url'                              => get_permalink( $this->post->ID ),
			];

			$this->assertEquals( array_merge( $this->get_suggestions_common_fields( [] ), $expected ), $this->asset_suggestions->get_assets_suggestions( $this->post->ID, 'post' ) );
	}

	/**
	 * @dataProvider final_url_type_provider
	 *
	 * @param string $type Type of the final URL the assets are suggested for.
	 */
	public function test_site_title_and_tagline_are_suggested_as_plain_text( string $type ) {
		$site_title = 'Tom\'s "Salt & Pepper"';
		$tagline    = "Tom's <best> deals";

		update_option( 'blogname', $site_title );
		update_option( 'blogdescription', $tagline );

		$ids    = [
			'post'     => $this->post->ID,
			'term'     => $this->term->term_id,
			'homepage' => self::HOMEPAGE_KEY_ID,
		];
		$titles = [
			'post'     => $this->post->post_title,
			'term'     => $this->term->name,
			'homepage' => 'Homepage',
		];

		$assets = $this->asset_suggestions->get_assets_suggestions( $ids[ $type ], $type );

		$this->assertSame( $site_title, $assets[ AssetFieldType::BUSINESS_NAME ] );
		$this->assertSame( [ $site_title . ': ' . $titles[ $type ] ], $assets[ AssetFieldType::LONG_HEADLINE ] );
		$this->assertContains( $tagline, $assets[ AssetFieldType::DESCRIPTION ] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function final_url_type_provider(): array {
		return [
			'post'     => [ 'post' ],
			'term'     => [ 'term' ],
			'homepage' => [ 'homepage' ],
		];
	}

	public function test_non_string_tagline_is_left_out_of_suggested_descriptions() {
		add_filter( 'pre_option_blogdescription', fn() => [ 'x' ] );

		$assets = $this->asset_suggestions->get_assets_suggestions( self::HOMEPAGE_KEY_ID, 'homepage' );

		$this->assertSame( [ 'Homepage' ], $assets[ AssetFieldType::DESCRIPTION ] );
	}

	public function test_get_homepage_ignores_static_page_when_front_page_shows_latest_posts() {
		$page = $this->factory()->post->create_and_get(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		update_option( 'show_on_front', 'posts' );

		$this->wp->expects( $this->once() )
			->method( 'get_static_homepage' )
			->willReturn( $page );

		$this->wp->expects( $this->once() )
			->method( 'get_posts' )
			->with( [] )
			->willReturn( [] );

		$this->assertEquals( $this->format_homepage_asset_response(), $this->asset_suggestions->get_assets_suggestions( self::HOMEPAGE_KEY_ID, 'homepage' ) );
	}

	public function test_get_shop_assets_without_products_skips_product_images() {
		update_option( 'woocommerce_shop_page_id', $this->post->ID );

		// Images attached to the shop page, then the shop products. No query for product images when there are no products.
		$this->wp->expects( $this->exactly( 2 ) )
			->method( 'get_posts' )
			->willReturnOnConsecutiveCalls( [], [] );

		$this->assertEquals( $this->format_post_asset_response( $this->post ), $this->asset_suggestions->get_assets_suggestions( $this->post->ID, 'post' ) );
	}

	/**
	 * @dataProvider not_offered_post_args
	 *
	 * @param array $post_args Arguments for the post factory.
	 */
	public function test_get_assets_suggestions_rejects_post_not_offered_as_final_url( array $post_args ) {
		register_post_type(
			'gla_test_hidden',
			[
				'public'              => false,
				'exclude_from_search' => false,
			]
		);
		register_post_type(
			'gla_test_no_search',
			[
				'public'              => true,
				'exclude_from_search' => true,
			]
		);

		$post = $this->factory()->post->create_and_get( $post_args );

		$this->assert_rejected_as_invalid_id( $post->ID, 'post' );
	}

	public function not_offered_post_args(): array {
		return [
			'draft'                => [ [ 'post_status' => 'draft' ] ],
			'pending'              => [ [ 'post_status' => 'pending' ] ],
			'private'              => [ [ 'post_status' => 'private' ] ],
			'future'               => [
				[
					'post_status' => 'future',
					'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
				],
			],
			'password'             => [ [ 'post_password' => 'secret' ] ],
			'attachment'           => [
				[
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
				],
			],
			'non-public post type' => [ [ 'post_type' => 'gla_test_hidden' ] ],
			'excluded from search' => [ [ 'post_type' => 'gla_test_no_search' ] ],
			'product variation'    => [ [ 'post_type' => 'product_variation' ] ],
		];
	}

	public function test_get_assets_suggestions_rejects_post_the_user_cannot_read() {
		$post_id = $this->post->ID;
		add_filter(
			'map_meta_cap',
			function ( $caps, $cap, $user_id, $args ) use ( $post_id ) {
				return 'read_post' === $cap && (int) ( $args[0] ?? 0 ) === $post_id ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$this->assert_rejected_as_invalid_id( $post_id, 'post' );
	}

	public function test_get_assets_suggestions_rejects_term_in_non_public_taxonomy() {
		register_taxonomy(
			'gla_test_hidden_tax',
			'post',
			[
				'public'  => false,
				'show_ui' => true,
			]
		);
		$term = $this->factory()->term->create_and_get( [ 'taxonomy' => 'gla_test_hidden_tax' ] );

		$this->assert_rejected_as_invalid_id( $term->term_id, 'term' );
	}

	public function test_get_assets_suggestions_rejects_term_in_taxonomy_hidden_from_menu() {
		register_taxonomy(
			'gla_test_no_menu_tax',
			'post',
			[
				'public'       => true,
				'show_in_menu' => false,
			]
		);
		$term = $this->factory()->term->create_and_get( [ 'taxonomy' => 'gla_test_no_menu_tax' ] );

		$this->assert_rejected_as_invalid_id( $term->term_id, 'term' );
	}

	public function test_get_post_suggestions_skips_posts_not_offered_as_final_url() {
		$readable  = $this->factory()->post->create_and_get( [ 'post_title' => 'Abcd readable' ] );
		$protected = $this->factory()->post->create_and_get(
			[
				'post_title'    => 'Abcd protected',
				'post_password' => 'secret',
			]
		);
		$post_id   = $this->post->ID;
		add_filter(
			'map_meta_cap',
			function ( $caps, $cap, $user_id, $args ) use ( $post_id ) {
				return 'read_post' === $cap && (int) ( $args[0] ?? 0 ) === $post_id ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$this->wp->method( 'get_post_types' )->willReturn( self::TEST_POST_TYPES );
		$this->wp->method( 'get_posts' )->willReturn( [ $this->post, $protected, $readable ] );
		$this->wp->method( 'get_terms' )->willReturn( [] );

		$this->assertEquals( [ $this->format_url_post_item( $readable ) ], $this->asset_suggestions->get_final_url_suggestions( self::TEST_SEARCH ) );
	}

	public function test_get_default_urls_skips_unpublished_shop_page() {
		$shop = $this->factory()->post->create_and_get(
			[
				'post_type'   => 'page',
				'post_title'  => 'Shop',
				'post_status' => 'draft',
			]
		);

		$this->wp->expects( $this->once() )
			->method( 'get_shop_page' )
			->willReturn( $shop );

		$this->assertEquals(
			[
				[
					'id'    => self::HOMEPAGE_KEY_ID,
					'type'  => 'homepage',
					'title' => 'Homepage',
					'url'   => get_bloginfo( 'url' ),
				],
			],
			$this->asset_suggestions->get_final_url_suggestions()
		);
	}

	public function test_get_post_suggestions_fetches_more_posts_in_place_of_skipped_ones() {
		$hidden    = $this->factory()->post->create_and_get( [ 'post_title' => 'Abcd hidden' ] );
		$readable  = $this->factory()->post->create_and_get( [ 'post_title' => 'Abcd one' ] );
		$readable2 = $this->factory()->post->create_and_get( [ 'post_title' => 'Abcd two' ] );
		$hidden_id = $hidden->ID;
		add_filter(
			'map_meta_cap',
			function ( $caps, $cap, $user_id, $args ) use ( $hidden_id ) {
				return 'read_post' === $cap && (int) ( $args[0] ?? 0 ) === $hidden_id ? [ 'do_not_allow' ] : $caps;
			},
			10,
			4
		);

		$this->wp->method( 'get_post_types' )->willReturn( self::TEST_POST_TYPES );
		$this->wp->method( 'get_terms' )->willReturn( [] );

		$queries = [];
		$this->wp->method( 'get_posts' )->willReturnCallback(
			function ( $args ) use ( &$queries, $hidden, $readable, $readable2 ) {
				$queries[] = [ $args['offset'], $args['posts_per_page'] ];
				$results   = [ $hidden, $readable, $readable2 ];

				return array_slice( $results, $args['offset'], $args['posts_per_page'] );
			}
		);

		$this->assertEquals(
			[ $this->format_url_post_item( $readable ), $this->format_url_post_item( $readable2 ) ],
			$this->asset_suggestions->get_final_url_suggestions( self::TEST_SEARCH, 4 )
		);

		// Two posts requested; the skipped one is replaced from offset 2, then the extra results query starts after the three posts read.
		$this->assertEquals( [ [ 0, 2 ], [ 2, 1 ], [ 3, 2 ] ], $queries );
	}

	public function test_get_assets_suggestions_for_product_category_term() {
		$term = $this->factory()->term->create_and_get( [ 'taxonomy' => 'product_cat' ] );

		$this->wp->expects( $this->once() )
			->method( 'get_posts' )
			->willReturn( [] );

		$this->assertEquals( $this->format_term_asset_response( $term ), $this->asset_suggestions->get_assets_suggestions( $term->term_id, 'term' ) );
	}

	public function test_get_homepage_uses_latest_posts_when_static_page_is_not_offered() {
		$page = $this->factory()->post->create_and_get(
			[
				'post_type'   => 'page',
				'post_status' => 'draft',
			]
		);
		update_option( 'show_on_front', 'page' );

		$this->wp->expects( $this->once() )
			->method( 'get_static_homepage' )
			->willReturn( $page );

		$this->wp->expects( $this->once() )
			->method( 'get_posts' )
			->with( [] )
			->willReturn( [] );

		$this->assertEquals( $this->format_homepage_asset_response(), $this->asset_suggestions->get_assets_suggestions( self::HOMEPAGE_KEY_ID, 'homepage' ) );
	}

	public function test_get_term_assets_only_reads_images_from_posts_offered_as_final_url() {
		$protected = $this->factory()->post->create_and_get( [ 'post_password' => 'secret' ] );

		$this->wp->expects( $this->exactly( 2 ) )
			->method( 'get_posts' )
			->withConsecutive(
				[ $this->anything() ],
				[ $this->callback( fn( $args ) => [ $this->post->ID ] === $args['post_parent__in'] ) ]
			)
			->willReturnOnConsecutiveCalls( [ $protected, $this->post ], [] );

		$this->asset_suggestions->get_assets_suggestions( $this->term->term_id, 'term' );
	}

	public function test_get_shop_assets_only_reads_images_from_products_offered_as_final_url() {
		update_option( 'woocommerce_shop_page_id', $this->post->ID );

		$product   = WC_Helper_Product::create_simple_product();
		$protected = WC_Helper_Product::create_simple_product();
		wp_update_post(
			[
				'ID'            => $protected->get_id(),
				'post_password' => 'secret',
			]
		);

		$this->wp->expects( $this->exactly( 3 ) )
			->method( 'get_posts' )
			->withConsecutive(
				[ $this->anything() ],
				[ $this->anything() ],
				[ $this->callback( fn( $args ) => [ $product->get_id() ] === $args['post_parent__in'] ) ]
			)
			->willReturnOnConsecutiveCalls( [], [ $protected->get_id(), $product->get_id() ], [] );

		$this->asset_suggestions->get_assets_suggestions( $this->post->ID, 'post' );
	}

	public function test_get_latest_posts_homepage_only_reads_images_from_posts_offered_as_final_url() {
		$protected = $this->factory()->post->create_and_get( [ 'post_password' => 'secret' ] );
		update_option( 'show_on_front', 'posts' );

		$this->wp->expects( $this->exactly( 2 ) )
			->method( 'get_posts' )
			->withConsecutive(
				[ [] ],
				[ $this->callback( fn( $args ) => [ $this->post->ID ] === $args['post_parent__in'] ) ]
			)
			->willReturnOnConsecutiveCalls( [ $protected, $this->post ], [] );

		$this->asset_suggestions->get_assets_suggestions( self::HOMEPAGE_KEY_ID, 'homepage' );
	}

	public function test_get_assets_suggestions_rejects_zero_post_id_inside_a_loop() {
		$this->go_to( get_permalink( $this->post->ID ) );
		the_post();

		$this->assert_rejected_as_invalid_id( 0, 'post' );
	}

	public function test_get_assets_suggestions_rejects_zero_term_id() {
		$this->assert_rejected_as_invalid_id( 0, 'term' );
	}

	/**
	 * Asserts the lookup fails with the same error as an unknown ID, before any other campaign's assets are read.
	 *
	 * @param int    $id   Post or term ID.
	 * @param string $type post|term.
	 */
	protected function assert_rejected_as_invalid_id( int $id, string $type ): void {
		$this->asset_group_asset->expects( $this->never() )->method( 'get_assets_by_final_url' );
		$this->wp->expects( $this->never() )->method( 'get_posts' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( sprintf( 'Invalid Term ID or Post ID or site url %d', $id ) );

		$this->asset_suggestions->get_assets_suggestions( $id, $type );
	}
}
