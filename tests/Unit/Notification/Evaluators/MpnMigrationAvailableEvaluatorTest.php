<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Notification\Evaluators;

use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\MigrateMPN;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\CachedNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\MpnMigrationAvailableEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationSnoozeDurations;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\SiteScopedNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\ServiceBasedMerchantState;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Product;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Class MpnMigrationAvailableEvaluatorTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Notification\Evaluators
 */
class MpnMigrationAvailableEvaluatorTest extends UnitTest {

	/** @var MockObject|MerchantCenterService $merchant_center */
	protected $merchant_center;

	/** @var MockObject|ServiceBasedMerchantState $service_based_merchant_state */
	protected $service_based_merchant_state;

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var MpnMigrationAvailableEvaluator $evaluator */
	protected $evaluator;

	/** @var array Option values returned by the options mock. */
	protected $option_values = [];

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->merchant_center = $this->createMock( MerchantCenterService::class );
		$this->merchant_center->method( 'is_connected' )->willReturn( true );

		$this->option_values = [];
		$this->options       = $this->createMock( OptionsInterface::class );
		$this->options->method( 'get' )->willReturnCallback(
			function ( $key, $default_value = null ) {
				return $this->option_values[ $key ] ?? $default_value;
			}
		);

		$this->service_based_merchant_state = $this->createMock( ServiceBasedMerchantState::class );

		$this->evaluator = $this->create_evaluator();
	}

	public function test_get_id() {
		$this->assertEquals( 'mpn-migration-available', $this->evaluator->get_id() );
	}

	public function test_state_is_stored_per_site() {
		$this->assertInstanceOf( SiteScopedNotificationEvaluatorInterface::class, $this->evaluator );
	}

	public function test_get_snooze_duration() {
		$this->assertEquals( NotificationSnoozeDurations::MPN_MIGRATION_AVAILABLE, $this->evaluator->get_snooze_duration() );
	}

	public function test_is_cached() {
		$this->assertInstanceOf( CachedNotificationEvaluatorInterface::class, $this->evaluator );
	}

	public function test_should_not_show_before_the_first_refresh() {
		$this->skip_without_core_mpn();
		$this->create_product_with_g4w_mpn( 'G4W-1' );

		$this->assertTrue( $this->evaluator->needs_refresh() );
		$this->assertFalse( $this->evaluator->should_show() );
	}

	public function test_does_not_need_refresh_when_the_migration_is_not_offerable() {
		$this->skip_without_core_mpn();
		$this->option_values[ OptionsInterface::MPN_MIGRATION_STATUS ] = MigrateMPN::MPN_MIGRATION_STARTED;

		$this->assertFalse( $this->evaluator->needs_refresh() );
	}

	public function test_hides_as_soon_as_the_migration_starts() {
		$this->skip_without_core_mpn();
		$this->create_product_with_g4w_mpn( 'G4W-1' );
		$this->assertTrue( $this->shows( $this->evaluator ) );

		$this->option_values[ OptionsInterface::MPN_MIGRATION_STATUS ] = MigrateMPN::MPN_MIGRATION_STARTED;

		$this->assertFalse( $this->evaluator->should_show() );
	}

	public function test_should_show_when_ready_and_a_product_has_an_mpn() {
		$this->skip_without_core_mpn();
		$this->create_product_with_g4w_mpn( 'G4W-1' );

		$this->assertTrue( $this->shows( $this->evaluator ) );
	}

	public function test_should_not_show_without_core_mpn() {
		if ( method_exists( WC_Product::class, 'get_mpn' ) ) {
			$this->markTestSkipped( 'Covers WooCommerce versions before 11.4.' );
		}
		$this->create_product_with_g4w_mpn( 'G4W-1' );

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	public function test_should_not_show_on_a_store_first_installed_on_woocommerce_11_4() {
		$this->skip_without_core_mpn();
		$this->option_values[ OptionsInterface::INSTALL_WC_VERSION ] = '11.4.0';
		$this->create_product_with_g4w_mpn( 'G4W-1' );

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	/**
	 * @dataProvider not_ready_status_provider
	 *
	 * @param string $status
	 */
	public function test_should_not_show_once_the_migration_started( string $status ) {
		$this->skip_without_core_mpn();
		$this->option_values[ OptionsInterface::MPN_MIGRATION_STATUS ] = $status;
		$this->create_product_with_g4w_mpn( 'G4W-1' );

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	public function not_ready_status_provider(): array {
		return [
			'started'   => [ MigrateMPN::MPN_MIGRATION_STARTED ],
			'completed' => [ MigrateMPN::MPN_MIGRATION_COMPLETED ],
		];
	}

	public function test_should_not_show_when_merchant_center_is_not_connected() {
		$this->skip_without_core_mpn();
		$this->merchant_center = $this->createMock( MerchantCenterService::class );
		$this->merchant_center->method( 'is_connected' )->willReturn( false );
		$this->evaluator->set_merchant_center_object( $this->merchant_center );
		$this->create_product_with_g4w_mpn( 'G4W-1' );

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	public function test_should_not_show_for_a_service_based_merchant() {
		$this->skip_without_core_mpn();
		$this->service_based_merchant_state = $this->createMock( ServiceBasedMerchantState::class );
		$this->service_based_merchant_state->method( 'is_service_based_merchant' )->willReturn( true );
		$this->evaluator = $this->create_evaluator();
		$this->create_product_with_g4w_mpn( 'G4W-1' );

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	public function test_should_show_for_a_draft_product() {
		$this->skip_without_core_mpn();
		$product = WC_Helper_Product::create_simple_product( true, [ 'status' => 'draft' ] );
		$product->update_meta_data( '_wc_gla_mpn', 'G4W-1' );
		$product->save();

		$this->assertTrue( $this->shows( $this->evaluator ) );
	}

	public function test_should_not_show_when_the_only_mpn_is_whitespace() {
		$this->skip_without_core_mpn();
		// The migration trims the value and skips it, so it has nothing to copy.
		$this->create_product_with_g4w_mpn( '   ' );

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	public function test_should_not_show_when_only_a_trashed_product_has_an_mpn() {
		$this->skip_without_core_mpn();
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_wc_gla_mpn', 'G4W-1' );
		$product->save();
		wp_trash_post( $product->get_id() );

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	public function test_should_not_show_without_an_mpn_to_migrate() {
		$this->skip_without_core_mpn();
		$this->create_product_with_g4w_mpn( '' );
		WC_Helper_Product::create_simple_product();

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	public function test_should_show_when_only_a_variation_has_an_mpn() {
		$this->skip_without_core_mpn();
		$variable  = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );
		$variation->update_meta_data( '_wc_gla_mpn', 'VAR-1' );
		$variation->save();

		$this->assertTrue( $this->shows( $this->evaluator ) );
	}

	public function test_should_not_show_when_only_a_variable_product_has_an_mpn() {
		$this->skip_without_core_mpn();
		// The MPN attribute doesn't apply to variable products by default, so the migration copies nothing.
		$variable = WC_Helper_Product::create_variation_product();
		$variable->update_meta_data( '_wc_gla_mpn', 'PARENT-1' );
		$variable->save();

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	public function test_should_show_for_a_variable_product_mpn_when_the_attribute_applies_to_it() {
		$this->skip_without_core_mpn();
		add_filter(
			'woocommerce_gla_attribute_applicable_product_types_mpn',
			function ( array $types ) {
				return array_merge( $types, [ 'variable' ] );
			}
		);
		$this->evaluator = $this->create_evaluator();

		$variable = WC_Helper_Product::create_variation_product();
		$variable->update_meta_data( '_wc_gla_mpn', 'PARENT-1' );
		$variable->save();

		$this->assertTrue( $this->shows( $this->evaluator ) );
	}

	public function test_should_not_show_for_a_variation_mpn_when_the_attribute_does_not_apply_to_variations() {
		$this->skip_without_core_mpn();
		add_filter(
			'woocommerce_gla_attribute_applicable_product_types_mpn',
			function () {
				return [ 'simple' ];
			}
		);
		$this->evaluator = $this->create_evaluator();

		$variable  = WC_Helper_Product::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );
		$variation->update_meta_data( '_wc_gla_mpn', 'VAR-1' );
		$variation->save();

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	public function test_should_not_show_when_the_product_already_has_a_core_mpn() {
		$this->skip_without_core_mpn();
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_wc_gla_mpn', 'G4W-1' );
		$product->set_mpn( 'CORE-1' );
		$product->save();

		$this->assertFalse( $this->shows( $this->evaluator ) );
	}

	public function test_should_show_when_the_core_mpn_is_only_whitespace() {
		$this->skip_without_core_mpn();
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_wc_gla_mpn', 'G4W-1' );
		$product->save();
		update_post_meta( $product->get_id(), '_mpn', '   ' );

		$this->assertTrue( $this->shows( $this->evaluator ) );
	}

	/**
	 * @dataProvider yoast_source_value_provider
	 *
	 * @param string $value
	 */
	public function test_should_not_show_for_a_yoast_source_without_yoast( string $value ) {
		$this->skip_without_core_mpn();
		$this->create_product_with_g4w_mpn( $value );

		$this->assertFalse( $this->shows( $this->create_evaluator_with_yoast( false ) ) );
	}

	public function yoast_source_value_provider(): array {
		return [
			'from yoast'     => [ 'yoast_seo' ],
			'mapping source' => [ 'yoast_seo:mpn' ],
		];
	}

	/**
	 * @dataProvider literal_value_provider
	 *
	 * @param string $value
	 */
	public function test_should_show_for_a_literal_value_close_to_the_yoast_key( string $value ) {
		$this->skip_without_core_mpn();
		$this->create_product_with_g4w_mpn( $value );

		$this->assertTrue( $this->shows( $this->create_evaluator_with_yoast( false ) ) );
	}

	public function literal_value_provider(): array {
		return [
			'starts with the key' => [ 'yoast_seo-123' ],
			// The migration's check is case-sensitive, so these are copied as they are.
			'uppercase key'       => [ 'YOAST_SEO' ],
			'uppercase source'    => [ 'YOAST_SEO:ABC' ],
		];
	}

	public function test_should_show_for_a_variation_taking_its_parents_yoast_identifiers() {
		$this->skip_without_core_mpn();
		$variable = WC_Helper_Product::create_variation_product();
		// The parent has a core MPN, but its variations don't, and they take the parent's Yoast MPN.
		$variable->set_mpn( 'PARENT-CORE' );
		$variable->save();
		update_post_meta( $variable->get_id(), 'wpseo_global_identifier_values', [ 'mpn' => 'Y-1' ] );

		$this->assertTrue( $this->shows( $this->create_evaluator_with_yoast( true ) ) );
	}

	/**
	 * @dataProvider yoast_meta_key_provider
	 *
	 * @param string $meta_key
	 * @param bool   $on_variation
	 */
	public function test_should_show_for_yoast_identifiers_with_yoast_active( string $meta_key, bool $on_variation ) {
		$this->skip_without_core_mpn();
		$variable = WC_Helper_Product::create_variation_product();
		$post_id  = $on_variation ? $variable->get_children()[0] : $variable->get_id();
		update_post_meta( $post_id, $meta_key, [ 'mpn' => 'Y-1' ] );

		$this->assertTrue( $this->shows( $this->create_evaluator_with_yoast( true ) ) );
		$this->assertFalse( $this->shows( $this->create_evaluator_with_yoast( false ) ) );
	}

	public function yoast_meta_key_provider(): array {
		return [
			'product'   => [ 'wpseo_global_identifier_values', false ],
			'variation' => [ 'wpseo_variation_global_identifiers_values', true ],
		];
	}

	public function test_should_not_show_with_yoast_active_and_no_identifiers() {
		$this->skip_without_core_mpn();
		WC_Helper_Product::create_simple_product();

		$this->assertFalse( $this->shows( $this->create_evaluator_with_yoast( true ) ) );
	}

	/**
	 * Refreshes the stored result, as the background job does, then reads it.
	 *
	 * @param MpnMigrationAvailableEvaluator $evaluator
	 *
	 * @return bool
	 */
	private function shows( MpnMigrationAvailableEvaluator $evaluator ): bool {
		$evaluator->refresh();

		return $evaluator->should_show();
	}

	/**
	 * Creates the evaluator. A new AttributeManager picks up the current applicable product type filters.
	 *
	 * @return MpnMigrationAvailableEvaluator
	 */
	private function create_evaluator(): MpnMigrationAvailableEvaluator {
		global $wpdb;
		$evaluator = new MpnMigrationAvailableEvaluator( $wpdb, $this->service_based_merchant_state, new AttributeManager() );
		$evaluator->set_merchant_center_object( $this->merchant_center );
		$evaluator->set_options_object( $this->options );

		return $evaluator;
	}

	/**
	 * @param bool $yoast_active
	 *
	 * @return MpnMigrationAvailableEvaluator
	 */
	private function create_evaluator_with_yoast( bool $yoast_active ): MpnMigrationAvailableEvaluator {
		global $wpdb;
		$evaluator = $this->getMockBuilder( MpnMigrationAvailableEvaluator::class )
			->setConstructorArgs( [ $wpdb, $this->service_based_merchant_state, new AttributeManager() ] )
			->onlyMethods( [ 'is_yoast_active' ] )
			->getMock();
		$evaluator->method( 'is_yoast_active' )->willReturn( $yoast_active );
		$evaluator->set_merchant_center_object( $this->merchant_center );
		$evaluator->set_options_object( $this->options );

		return $evaluator;
	}

	private function create_product_with_g4w_mpn( string $mpn ): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( '_wc_gla_mpn', $mpn );
		$product->save();
	}

	private function skip_without_core_mpn(): void {
		if ( ! method_exists( WC_Product::class, 'get_mpn' ) ) {
			$this->markTestSkipped( 'WooCommerce has no core MPN field before 11.4.' );
		}
	}
}
