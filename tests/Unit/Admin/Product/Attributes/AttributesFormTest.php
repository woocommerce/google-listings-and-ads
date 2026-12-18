<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Admin\Product\Attributes;

use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Input\SelectWithTextInput;
use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Input\Text;
use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Product\Attributes\AttributesForm;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\ContainerAwareUnitTest;

/**
 * Class AttributesFormTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Admin\Product\Attributes
 */
class AttributesFormTest extends ContainerAwareUnitTest {

	/** @var AttributeManager $attribute_manager */
	protected $attribute_manager;

	public function setUp(): void {
		parent::setUp();
		$this->attribute_manager = $this->container->get( AttributeManager::class );
	}

	public function tearDown(): void {
		$this->container->get( OptionsInterface::class )->delete( OptionsInterface::INSTALL_WC_VERSION );
		parent::tearDown();
	}

	public function test_add_attribute_remove_attribute() {
		$attribute_types = $this->attribute_manager->get_attribute_types_for_product_types( [ 'simple' ] );

		$form = new AttributesForm( $attribute_types );

		$this->assertNotEmpty( $form->get_children() );
		$this->assertEquals( count( $attribute_types ), count( $form->get_children() ) );

		foreach ( $attribute_types as $attribute_type ) {
			$attribute = new $attribute_type();
			$this->assertArrayHasKey( $attribute->get_id(), $form->get_children() );
		}

		$mpn_attribute_type = $attribute_types['mpn'];
		$mpn_attribute      = new $mpn_attribute_type();
		$form->remove_attribute( $mpn_attribute_type );
		$this->assertArrayNotHasKey( $mpn_attribute->get_id(), $form->get_children() );

		$form->add_attribute( $mpn_attribute_type );
		$this->assertArrayHasKey( $mpn_attribute->get_id(), $form->get_children() );
	}

	public function test_set_attribute_input() {
		$attribute_types = $this->attribute_manager->get_attribute_types_for_product_types( [ 'simple' ] );

		$mpn_attribute_type = $attribute_types['mpn'];
		$mpn_input_type     = call_user_func( [ $mpn_attribute_type, 'get_input_type' ] );

		$gender_attribute_type = $attribute_types['gender'];
		$gender_input_type     = call_user_func( [ $gender_attribute_type, 'get_input_type' ] );

		$form = new AttributesForm( [] );

		// It won't set attribute input if the given attribute has not yet been set
		$this->assertCount( 0, $form->get_children() );
		$form->set_attribute_input( $mpn_attribute_type, $mpn_input_type );
		$this->assertCount( 0, $form->get_children() );

		// Add MPN as the existing attribute to be set with another input
		$form->add_attribute( $mpn_attribute_type );
		$this->assertCount( 1, $form->get_children() );
		$this->assertInstanceOf( $mpn_input_type, $form->get_children()['mpn'] );

		// Set MPN's input to GenderInput
		$form->set_attribute_input( $mpn_attribute_type, $gender_input_type );
		$this->assertCount( 1, $form->get_children() );
		$this->assertInstanceOf( $gender_input_type, $form->get_children()['mpn'] );
	}

	public function test_init_input_initialization() {
		$attribute_types = $this->attribute_manager->get_attribute_types_for_product_types( [ 'simple' ] );

		$gender_attribute_type = $attribute_types['gender'];
		$gender_input_type     = call_user_func( [ $gender_attribute_type, 'get_input_type' ] );

		$gender_input = new $gender_input_type();

		$this->assertNull( $gender_input->get_id() );
		$this->assertEquals( '', $gender_input->get_name() );
		$this->assertEquals( [], $gender_input->get_options() );

		$gender_input = AttributesForm::init_input( $gender_input, new $gender_attribute_type() );

		$this->assertEquals( 'gender', $gender_input->get_id() );
		$this->assertEquals( 'gender', $gender_input->get_name() );
		$this->assertEquals(
			[
				''       => 'Default',
				'male'   => 'Male',
				'female' => 'Female',
				'unisex' => 'Unisex',
			],
			$gender_input->get_options()
		);
	}


	public function test_init_input_transformation() {
		$attribute_types = $this->attribute_manager->get_attribute_types_for_product_types( [ 'simple' ] );

		$mpn_attribute_type = $attribute_types['mpn'];
		$mpn_input_type     = call_user_func( [ $mpn_attribute_type, 'get_input_type' ] );

		$mpn_input = AttributesForm::init_input( new $mpn_input_type(), new $mpn_attribute_type() );

		$this->assertInstanceOf( Text::class, $mpn_input );

		// Test the input transform an instance from the non-selectable class to SelectWithTextInput
		// when it gets any option from filter
		add_filter(
			'woocommerce_gla_product_attribute_value_options_mpn',
			function ( array $value_options ) {
				$value_options['from_integration'] = 'From integration value';
				return $value_options;
			}
		);

		$transformed_mpn_input = AttributesForm::init_input( new $mpn_input_type(), new $mpn_attribute_type() );

		$this->assertInstanceOf( SelectWithTextInput::class, $transformed_mpn_input );
		$this->assertEquals( $mpn_input->get_id(), $transformed_mpn_input->get_id() );
		$this->assertEquals( $mpn_input->get_name(), $transformed_mpn_input->get_name() );
		$this->assertEquals( $mpn_input->get_label(), $transformed_mpn_input->get_label() );
		$this->assertEquals( $mpn_input->get_description(), $transformed_mpn_input->get_description() );
	}

	/**
	 * @dataProvider mpn_select_with_text_visibility_provider
	 *
	 * @param string|null $install_wc_version
	 * @param bool        $hidden_with_core_mpn
	 */
	public function test_init_input_copies_mpn_visibility_to_select_with_text_input( ?string $install_wc_version, bool $hidden_with_core_mpn ) {
		$options = $this->container->get( OptionsInterface::class );
		if ( null === $install_wc_version ) {
			$options->delete( OptionsInterface::INSTALL_WC_VERSION );
		} else {
			$options->update( OptionsInterface::INSTALL_WC_VERSION, $install_wc_version );
		}

		add_filter(
			'woocommerce_gla_product_attribute_value_options_mpn',
			function ( array $value_options ) {
				$value_options['yoast_seo'] = 'From Yoast WooCommerce SEO';
				return $value_options;
			}
		);

		$attribute_types    = $this->attribute_manager->get_attribute_types_for_product_types( [ 'simple', 'variation' ] );
		$mpn_attribute_type = $attribute_types['mpn'];
		$mpn_input_type     = call_user_func( [ $mpn_attribute_type, 'get_input_type' ] );

		$mpn_input = AttributesForm::init_input( new $mpn_input_type(), new $mpn_attribute_type() );
		$form      = new AttributesForm( $attribute_types );

		$this->assertInstanceOf( SelectWithTextInput::class, $mpn_input );
		if ( method_exists( \WC_Product::class, 'get_mpn' ) ) {
			$this->assertSame( $hidden_with_core_mpn, $mpn_input->is_hidden() );
			$this->assertSame( ! $hidden_with_core_mpn, $mpn_input->is_readonly() );
			$this->assertSame( ! $hidden_with_core_mpn, $form->has( 'mpn' ) );
		} else {
			$this->assertFalse( $mpn_input->is_hidden() );
			$this->assertFalse( $mpn_input->is_readonly() );
			$this->assertTrue( $form->has( 'mpn' ) );
		}
	}

	public function mpn_select_with_text_visibility_provider(): array {
		return [
			'installed on 11.4.0'        => [ '11.4.0', true ],
			'installed on 11.4.0-beta.1' => [ '11.4.0-beta.1', true ],
			'installed on 11.3.1'        => [ '11.3.1', false ],
			'install version missing'    => [ null, false ],
		];
	}

	public function test_remove_non_editable_values() {
		$form = new AttributesForm( [] );
		$form->add( ( new Text() )->set_id( 'editable' )->set_name( 'editable' ) );
		$form->add( ( new Text() )->set_id( 'read_only' )->set_name( 'read_only' )->set_readonly( true ) );
		$form->add( ( new Text() )->set_id( 'hidden' )->set_name( 'hidden' )->set_hidden( true ) );

		$this->assertEquals(
			[
				'editable'    => 'a',
				'not_in_form' => 'd',
			],
			$form->remove_non_editable_values(
				[
					'editable'    => 'a',
					'read_only'   => 'b',
					'hidden'      => 'c',
					'not_in_form' => 'd',
				]
			)
		);
	}

	public function test_get_attribute_product_types() {
		$attribute_types       = $this->attribute_manager->get_attribute_types_for_product_types( [ 'simple' ] );
		$bundle_attribute_type = $attribute_types['isBundle'];

		$this->assertEquals(
			[
				'visible' => [ 'simple', 'variation' ],
				'hidden'  => [],
			],
			AttributesForm::get_attribute_product_types( $bundle_attribute_type )
		);

		add_filter(
			'woocommerce_gla_attribute_applicable_product_types_isBundle',
			function ( array $applicable_types ) {
				$applicable_types[] = 'bundle';
				return $applicable_types;
			}
		);

		add_filter(
			'woocommerce_gla_attribute_hidden_product_types_isBundle',
			function ( array $applicable_types ) {
				$applicable_types[] = 'simple';
				return $applicable_types;
			}
		);

		$this->assertEquals(
			[
				'visible' => [
					'1' => 'variation',
					'2' => 'bundle',
				],
				'hidden'  => [ 'simple' ],
			],
			AttributesForm::get_attribute_product_types( $bundle_attribute_type )
		);
	}

	public function test_get_attribute_product_types_with_non_array_filter_values() {
		$attribute_types       = $this->attribute_manager->get_attribute_types_for_product_types( [ 'simple' ] );
		$bundle_attribute_type = $attribute_types['isBundle'];

		add_filter( 'woocommerce_gla_attribute_applicable_product_types_isBundle', '__return_null' );
		add_filter( 'woocommerce_gla_attribute_hidden_product_types_isBundle', '__return_null' );

		$this->assertEquals(
			[
				'visible' => [],
				'hidden'  => [],
			],
			AttributesForm::get_attribute_product_types( $bundle_attribute_type )
		);
	}

	/**
	 * @dataProvider mpn_view_data_provider
	 *
	 * @param string|null $mpn_value
	 * @param bool        $shown_with_core_mpn
	 */
	public function test_get_view_data_hides_empty_read_only_mpn( ?string $mpn_value, bool $shown_with_core_mpn ) {
		$attribute_types = $this->attribute_manager->get_attribute_types_for_product_types( [ 'simple' ] );
		$data            = null === $mpn_value ? [] : [ 'mpn' => $mpn_value ];

		$view_data = ( new AttributesForm( $attribute_types, $data ) )->get_view_data();

		if ( method_exists( \WC_Product::class, 'get_mpn' ) ) {
			$this->assertSame( $shown_with_core_mpn, isset( $view_data['children']['mpn'] ) );
		} else {
			$this->assertArrayHasKey( 'mpn', $view_data['children'] );
		}
	}

	public function mpn_view_data_provider(): array {
		return [
			'no MPN'         => [ null, false ],
			'empty MPN'      => [ '', false ],
			'whitespace MPN' => [ '  ', false ],
			'MPN with value' => [ 'MPN-123', true ],
		];
	}

	public function test_get_view_data_keeps_empty_editable_mpn() {
		$form = new AttributesForm( [] );
		$form->add( ( new Text() )->set_id( 'mpn' )->set_name( 'mpn' ) );

		$this->assertArrayHasKey( 'mpn', $form->get_view_data()['children'] );
	}

	public function test_get_view_data() {
		add_filter(
			'woocommerce_gla_attribute_hidden_product_types_isBundle',
			function ( array $applicable_types ) {
				$applicable_types[] = 'simple';
				return $applicable_types;
			}
		);

		$attribute_types = $this->attribute_manager->get_attribute_types_for_product_types( [ 'simple' ] );

		// An MPN value keeps the read-only MPN field in the view when WooCommerce has a core MPN field.
		$form = new AttributesForm( $attribute_types, [ 'mpn' => 'MPN-123' ] );
		$form->set_name( 'attributes' );

		$view_data = $form->get_view_data();

		$this->assertEquals( 'gla_attributes', $view_data['name'] );
		$this->assertTrue( $view_data['is_root'] );
		$this->assertNotEmpty( $view_data['children'] );
		$this->assertEquals( count( $attribute_types ), count( $view_data['children'] ) );

		foreach ( $view_data['children'] as $id => $child_view_data ) {
			$attribute_type          = $attribute_types[ $id ];
			$attribute_product_types = AttributesForm::get_attribute_product_types( $attribute_type );
			$gla_wrapper_class       = $child_view_data['gla_wrapper_class'];

			foreach ( $attribute_product_types['visible'] as $visible_type ) {
				$this->assertMatchesRegularExpression( "/(^| )show_if_{$visible_type}( |$)/", $gla_wrapper_class );
			}

			foreach ( $attribute_product_types['hidden'] as $hidden_type ) {
				$this->assertMatchesRegularExpression( "/(^| )hide_if_{$hidden_type}( |$)/", $gla_wrapper_class );
			}
		}
	}
}
