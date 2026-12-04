<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Admin\Product\Attributes;

use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Admin;
use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Product\Attributes\AttributesTab;
use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Product\Attributes\VariationsAttributes;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\Brand;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\MPN;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\ContainerAwareUnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Product;
use WC_Product;

/**
 * Class AttributesTabTest
 *
 * Covers which product saves may write the Google attributes submitted in `$_POST`.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Admin\Product\Attributes
 */
class AttributesTabTest extends ContainerAwareUnitTest {

	/** @var AttributeManager $attribute_manager */
	protected $attribute_manager;

	/** @var MockObject|MerchantCenterService $merchant_center */
	protected $merchant_center;

	/** @var MockObject|Admin $admin */
	protected $admin;

	public function setUp(): void {
		parent::setUp();

		$this->attribute_manager = $this->container->get( AttributeManager::class );
		$this->admin             = $this->createMock( Admin::class );
		$this->merchant_center   = $this->createMock( MerchantCenterService::class );
		$this->merchant_center->method( 'is_setup_complete' )->willReturn( true );

		( new AttributesTab( $this->admin, $this->attribute_manager, $this->merchant_center ) )->register();
		( new VariationsAttributes( $this->admin, $this->attribute_manager, $this->merchant_center ) )->register();
	}

	public function tearDown(): void {
		$_POST = [];
		parent::tearDown();
	}

	public function test_admin_product_save_writes_submitted_attributes() {
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		$product = WC_Helper_Product::create_simple_product();

		$_POST['gla_attributes'] = [ 'brand' => 'Google' ];
		do_action( 'woocommerce_admin_process_product_object', $product );

		$this->assertEquals( 'Google', $this->attribute_manager->get_value( wc_get_product( $product->get_id() ), Brand::get_id() ) );
	}

	public function test_admin_product_save_ignores_users_who_cannot_edit_the_product() {
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$product = WC_Helper_Product::create_simple_product();

		$_POST['gla_attributes'] = [ 'brand' => 'Fake' ];
		do_action( 'woocommerce_admin_process_product_object', $product );

		$this->assertNull( $this->attribute_manager->get_value( wc_get_product( $product->get_id() ), Brand::get_id() ) );
	}

	public function test_other_product_saves_do_not_read_submitted_attributes() {
		// A product saved outside the edit screen while `gla_attributes` is in the request.
		wp_set_current_user( 0 );
		$product = WC_Helper_Product::create_simple_product();

		$_POST['gla_attributes'] = [ 'brand' => 'Fake' ];
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );
		$product->save();

		$saved = wc_get_product( $product->get_id() );
		// The product save did happen; only the attributes were ignored.
		$this->assertEquals( 5, $saved->get_stock_quantity() );
		$this->assertNull( $this->attribute_manager->get_value( $saved, Brand::get_id() ) );
	}

	public function test_other_product_saves_by_an_admin_do_not_read_submitted_attributes() {
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		$product = WC_Helper_Product::create_simple_product();

		$_POST['gla_attributes'] = [ 'brand' => 'Fake' ];
		$product->set_name( 'Renamed' );
		$product->save();

		$this->assertNull( $this->attribute_manager->get_value( wc_get_product( $product->get_id() ), Brand::get_id() ) );
	}

	public function test_new_product_creation_does_not_read_submitted_attributes() {
		// Set `$_POST` before the product is created, so a hook firing during creation
		// (woocommerce_new_product) would read it. Only the edit-screen save may write attributes.
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		$_POST['gla_attributes'] = [ 'brand' => 'Fake' ];

		$product = WC_Helper_Product::create_simple_product();

		$this->assertNull( $this->attribute_manager->get_value( wc_get_product( $product->get_id() ), Brand::get_id() ) );
	}

	public function test_admin_product_save_without_submitted_attributes_writes_nothing() {
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		$product = WC_Helper_Product::create_simple_product();

		do_action( 'woocommerce_admin_process_product_object', $product );

		$this->assertEmpty( $this->attribute_manager->get_all_values( wc_get_product( $product->get_id() ) ) );
	}

	public function test_variation_save_writes_submitted_attributes() {
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'administrator' ] ) );
		$variable     = WC_Helper_Product::create_variation_product();
		$variation_id = $variable->get_children()[0];

		$_POST['gla_variation_attributes'] = [ 0 => [ 'mpn' => 'QA-MPN' ] ];
		do_action( 'woocommerce_save_product_variation', $variation_id, 0 );

		$this->assertEquals( 'QA-MPN', $this->attribute_manager->get_value( wc_get_product( $variation_id ), MPN::get_id() ) );
	}

	public function test_admin_product_save_ignores_a_product_owned_by_someone_else() {
		$owner   = $this->factory()->user->create( [ 'role' => 'administrator' ] );
		$product = $this->create_product_owned_by( $owner );
		wp_set_current_user( $this->create_own_products_editor() );

		$_POST['gla_attributes'] = [ 'brand' => 'Fake' ];
		do_action( 'woocommerce_admin_process_product_object', $product );

		$this->assertNull( $this->attribute_manager->get_value( wc_get_product( $product->get_id() ), Brand::get_id() ) );
	}

	public function test_admin_product_save_writes_attributes_for_the_users_own_product() {
		$editor  = $this->create_own_products_editor();
		$product = $this->create_product_owned_by( $editor );
		wp_set_current_user( $editor );

		$_POST['gla_attributes'] = [ 'brand' => 'Google' ];
		do_action( 'woocommerce_admin_process_product_object', $product );

		$this->assertEquals( 'Google', $this->attribute_manager->get_value( wc_get_product( $product->get_id() ), Brand::get_id() ) );
	}

	public function test_variation_save_ignores_a_parent_product_owned_by_someone_else() {
		$owner        = $this->factory()->user->create( [ 'role' => 'administrator' ] );
		$variation_id = $this->create_variation_with_parent_owned_by( $owner );
		wp_set_current_user( $this->create_own_products_editor() );

		$_POST['gla_variation_attributes'] = [ 0 => [ 'mpn' => 'Fake' ] ];
		do_action( 'woocommerce_save_product_variation', $variation_id, 0 );

		$this->assertNull( $this->attribute_manager->get_value( wc_get_product( $variation_id ), MPN::get_id() ) );
	}

	public function test_variation_save_checks_the_capability_on_the_parent_product() {
		// The user can edit the parent product but has no capability on the variation post itself,
		// which is how WooCommerce's own variation save checks permissions.
		$editor       = $this->create_own_products_editor();
		$variation_id = $this->create_variation_with_parent_owned_by( $editor );
		wp_set_current_user( $editor );

		$_POST['gla_variation_attributes'] = [ 0 => [ 'mpn' => 'QA-MPN' ] ];
		do_action( 'woocommerce_save_product_variation', $variation_id, 0 );

		$this->assertEquals( 'QA-MPN', $this->attribute_manager->get_value( wc_get_product( $variation_id ), MPN::get_id() ) );
	}

	public function test_variation_save_ignores_users_who_cannot_edit_the_variation() {
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$variable     = WC_Helper_Product::create_variation_product();
		$variation_id = $variable->get_children()[0];

		$_POST['gla_variation_attributes'] = [ 0 => [ 'mpn' => 'Fake' ] ];
		do_action( 'woocommerce_save_product_variation', $variation_id, 0 );

		$this->assertNull( $this->attribute_manager->get_value( wc_get_product( $variation_id ), MPN::get_id() ) );
	}

	/**
	 * A user who can edit their own published products but not other people's.
	 *
	 * @return int User ID.
	 */
	private function create_own_products_editor(): int {
		$user_id = $this->factory()->user->create( [ 'role' => 'subscriber' ] );
		$user    = get_user_by( 'id', $user_id );
		$user->add_cap( 'edit_products' );
		$user->add_cap( 'edit_published_products' );

		return $user_id;
	}

	/**
	 * @param int $owner_id
	 *
	 * @return WC_Product
	 */
	private function create_product_owned_by( int $owner_id ) {
		$product = WC_Helper_Product::create_simple_product();
		wp_update_post(
			[
				'ID'          => $product->get_id(),
				'post_author' => $owner_id,
			]
		);

		return wc_get_product( $product->get_id() );
	}

	/**
	 * @param int $owner_id Owner of the parent variable product.
	 *
	 * @return int The first variation's ID.
	 */
	private function create_variation_with_parent_owned_by( int $owner_id ): int {
		$variable = WC_Helper_Product::create_variation_product();
		wp_update_post(
			[
				'ID'          => $variable->get_id(),
				'post_author' => $owner_id,
			]
		);

		return $variable->get_children()[0];
	}
}
