<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Google;

use Automattic\WooCommerce\GoogleListingsAndAds\Google\EstimatedDeliveryTime;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\EstimatedDeliveryTimeResolver;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\ReviewsOptIn;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Class ReviewsOptInTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Google
 */
class ReviewsOptInTest extends UnitTest {

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var MockObject|EstimatedDeliveryTimeResolver $delivery_time_resolver */
	protected $delivery_time_resolver;

	/** @var MockObject|WP $wp */
	protected $wp;

	/** @var ReviewsOptIn $opt_in */
	protected $opt_in;

	protected const TEST_MERCHANT_ID = 12345;

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->options                = $this->createMock( OptionsInterface::class );
		$this->delivery_time_resolver = $this->createMock( EstimatedDeliveryTimeResolver::class );
		$this->wp                     = $this->createMock( WP::class );

		$this->opt_in = new ReviewsOptIn( $this->delivery_time_resolver, $this->wp );
		$this->opt_in->set_options_object( $this->options );

		unset( $_GET['key'] );
	}

	/**
	 * Runs after each test is executed.
	 */
	public function tearDown(): void {
		unset( $_GET['key'] );
		if ( WC()->session ) {
			WC()->session->set( 'customer', null );
		}
		parent::tearDown();
	}

	/**
	 * Create a fully-qualified order ready to be prompted, and wire up the mocks so the happy
	 * path succeeds, unless a test overrides one of them afterwards.
	 *
	 * @return \WC_Order
	 */
	protected function create_eligible_order() {
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		$order = WC_Helper_Order::create_order();
		$order->set_shipping_country( 'US' );
		$order->set_billing_email( 'shopper@example.com' );
		// Friday, 2026-10-23.
		$order->set_date_created( '2026-10-23T14:00:00+00:00' );
		$order->save();

		$_GET['key'] = $order->get_order_key();

		// View the page as the customer who placed the order, the way WooCommerce shows it.
		wp_set_current_user( $order->get_customer_id() );

		$this->wp->method( 'get_query_vars' )->with( 'order-received' )->willReturn( $order->get_id() );

		$this->options->method( 'get' )
			->with( OptionsInterface::GOOGLE_CUSTOMER_REVIEWS, [] )
			->willReturn( [ 'gcr_collect_reviews_after_purchase' => true ] );

		$this->options->method( 'get_merchant_id' )->willReturn( self::TEST_MERCHANT_ID );
		$this->wp->method( 'has_consent' )->willReturn( true );

		$this->delivery_time_resolver->method( 'get_delivery_time_for_country' )
			->with( 'US' )
			->willReturn( new EstimatedDeliveryTime( 0, 2 ) );

		return $order;
	}

	public function test_injects_snippet_when_enabled_and_delivery_time_available() {
		$order = $this->create_eligible_order();

		$this->expectOutputRegex( '/surveyoptin\.render/' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 1, (int) $order->get_meta( '_gla_gcr_opt_in_prompted', true ) );
	}

	public function test_snippet_contains_expected_parameters_and_omits_opt_in_style() {
		$order = $this->create_eligible_order();

		ob_start();
		$this->opt_in->maybe_display_opt_in_snippet();
		$output = ob_get_clean();

		$this->assertStringContainsString( '"merchant_id":' . self::TEST_MERCHANT_ID, $output );
		$this->assertStringContainsString( '"order_id":"' . $order->get_id() . '"', $output );
		$this->assertStringContainsString( '"email":"shopper@example.com"', $output );
		$this->assertStringContainsString( '"delivery_country":"US"', $output );
		$this->assertStringContainsString( '"estimated_delivery_date":"', $output );
		$this->assertStringNotContainsString( 'opt_in_style', $output );
		$this->assertStringNotContainsString( '<script src=', $output ); // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- assertion string, not emitted markup.
	}

	public function test_snippet_hex_encodes_ampersands_in_customer_data() {
		$order = $this->create_eligible_order();
		$order->set_billing_email( 'a&b@example.com' );
		$order->save();

		ob_start();
		$this->opt_in->maybe_display_opt_in_snippet();
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'a&b', $output );
		$this->assertStringContainsString( 'a\u0026b@example.com', $output );
	}

	public function test_snippet_fails_open_client_side_since_consent_is_verified_server_side() {
		$this->create_eligible_order();

		ob_start();
		$this->opt_in->maybe_display_opt_in_snippet();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'if(true){gclLoad();}', $output );
	}

	public function test_no_injection_when_setting_disabled() {
		$this->create_eligible_order();

		$this->options = $this->createMock( OptionsInterface::class );
		$this->opt_in->set_options_object( $this->options );
		$this->options->method( 'get' )
			->with( OptionsInterface::GOOGLE_CUSTOMER_REVIEWS, [] )
			->willReturn( [ 'gcr_collect_reviews_after_purchase' => false ] );
		$this->options->method( 'get_merchant_id' )->willReturn( self::TEST_MERCHANT_ID );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_no_injection_when_consent_not_granted() {
		$this->create_eligible_order();
		$this->wp = $this->createMock( WP::class );
		$this->wp->method( 'has_consent' )->willReturn( false );
		$this->opt_in = new ReviewsOptIn( $this->delivery_time_resolver, $this->wp );
		$this->opt_in->set_options_object( $this->options );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_no_injection_when_not_order_received_page() {
		$this->create_eligible_order();
		add_filter( 'woocommerce_is_order_received_page', '__return_false' );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_no_injection_when_order_key_invalid() {
		$this->create_eligible_order();
		$_GET['key'] = 'not-the-right-key';

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_no_injection_when_already_prompted() {
		$order = $this->create_eligible_order();
		$order->update_meta_data( '_gla_gcr_opt_in_prompted', 1 );
		$order->save_meta_data();

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_no_injection_when_merchant_center_not_connected() {
		$this->create_eligible_order();

		$this->options = $this->createMock( OptionsInterface::class );
		$this->opt_in->set_options_object( $this->options );
		$this->options->method( 'get' )
			->with( OptionsInterface::GOOGLE_CUSTOMER_REVIEWS, [] )
			->willReturn( [ 'gcr_collect_reviews_after_purchase' => true ] );
		$this->options->method( 'get_merchant_id' )->willReturn( 0 );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_no_injection_when_destination_country_has_no_shipping_time_entry() {
		$this->create_eligible_order();

		$this->delivery_time_resolver = $this->createMock( EstimatedDeliveryTimeResolver::class );
		$this->opt_in                 = new ReviewsOptIn( $this->delivery_time_resolver, $this->wp );
		$this->opt_in->set_options_object( $this->options );
		$this->delivery_time_resolver->method( 'get_delivery_time_for_country' )->willReturn( null );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_no_injection_when_order_status_is_failed() {
		$order = $this->create_eligible_order();
		$order->set_status( 'failed' );
		$order->save();

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_failed_order_does_not_burn_prompted_flag_so_a_later_retry_still_prompts() {
		$order = $this->create_eligible_order();
		$order->set_status( 'failed' );
		$order->save();

		ob_start();
		$this->opt_in->maybe_display_opt_in_snippet();
		ob_end_clean();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 0, (int) $order->get_meta( '_gla_gcr_opt_in_prompted', true ) );

		$order->set_status( 'processing' );
		$order->save();

		$this->expectOutputRegex( '/surveyoptin\.render/' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	/**
	 * @dataProvider return_non_excluded_order_statuses
	 *
	 * @param string $status Order status that must not be excluded by default.
	 */
	public function test_injection_not_excluded_by_default_for_other_order_statuses( string $status ) {
		$order = $this->create_eligible_order();
		$order->set_status( $status );
		$order->save();

		$this->expectOutputRegex( '/surveyoptin\.render/' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function return_non_excluded_order_statuses(): array {
		return [
			'pending'   => [ 'pending' ],
			'on-hold'   => [ 'on-hold' ],
			'cancelled' => [ 'cancelled' ],
			'refunded'  => [ 'refunded' ],
		];
	}

	public function test_excluded_order_statuses_filter_can_add_additional_statuses() {
		$order = $this->create_eligible_order();
		$order->set_status( 'cancelled' );
		$order->save();

		add_filter(
			'woocommerce_gla_reviews_opt_in_excluded_order_statuses',
			function () {
				return [ 'failed', 'cancelled' ];
			}
		);

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_estimated_delivery_date_counts_business_days() {
		$this->create_eligible_order();

		ob_start();
		$this->opt_in->maybe_display_opt_in_snippet();
		$output = ob_get_clean();

		// Friday plus 2 transit business days is Tuesday, not Sunday.
		$this->assertStringContainsString( '"estimated_delivery_date":"2026-10-27"', $output );
	}

	public function test_estimated_delivery_date_can_be_filtered() {
		$order = $this->create_eligible_order();

		add_filter(
			'woocommerce_gla_reviews_opt_in_estimated_delivery_date',
			function ( $date, $filtered_order, $country ) use ( $order ) {
				$this->assertSame( '2026-10-27', $date );
				$this->assertSame( $order->get_id(), $filtered_order->get_id() );
				$this->assertSame( 'US', $country );

				return '2026-11-05';
			},
			10,
			3
		);

		ob_start();
		$this->opt_in->maybe_display_opt_in_snippet();
		$output = ob_get_clean();

		$this->assertStringContainsString( '"estimated_delivery_date":"2026-11-05"', $output );
	}

	/**
	 * @dataProvider invalid_filtered_dates
	 *
	 * @param mixed $filtered_date
	 */
	public function test_invalid_filtered_estimated_delivery_date_falls_back_to_calculated_date( $filtered_date ) {
		$this->create_eligible_order();

		add_filter(
			'woocommerce_gla_reviews_opt_in_estimated_delivery_date',
			function () use ( $filtered_date ) {
				return $filtered_date;
			}
		);

		ob_start();
		$this->opt_in->maybe_display_opt_in_snippet();
		$output = ob_get_clean();

		$this->assertStringContainsString( '"estimated_delivery_date":"2026-10-27"', $output );
	}

	/**
	 * @return array
	 */
	public function invalid_filtered_dates(): array {
		return [
			'impossible date' => [ '2026-02-30' ],
			'wrong format'    => [ '27/10/2026' ],
			'date with time'  => [ '2026-10-27 10:00' ],
			'empty string'    => [ '' ],
			'not a string'    => [ 20261027 ],
			'null'            => [ null ],
		];
	}

	public function test_no_injection_for_logged_out_viewer_of_registered_customer_order() {
		$order = $this->create_eligible_order();
		wp_set_current_user( 0 );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
	}

	public function test_no_injection_for_logged_out_viewer_of_registered_customer_order_just_placed() {
		$order = $this->create_eligible_order();
		$order->set_date_created( time() );
		$order->save();
		wp_set_current_user( 0 );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
	}

	public function test_no_injection_for_other_logged_in_user_viewing_registered_customer_order() {
		$order = $this->create_eligible_order();
		$order->set_date_created( time() );
		$order->save();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
	}

	public function test_no_injection_for_logged_out_viewer_when_known_shopper_verification_disabled() {
		$order = $this->create_eligible_order();
		$order->set_date_created( time() );
		$order->save();
		wp_set_current_user( 0 );
		add_filter( 'woocommerce_order_received_verify_known_shoppers', '__return_false' );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
	}

	public function test_no_injection_for_logged_in_user_viewing_guest_order_just_placed() {
		$order = $this->create_guest_order( time() );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
	}

	public function test_no_injection_for_guest_order_after_grace_period() {
		$order = $this->create_guest_order();

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
	}

	public function test_injects_for_guest_order_within_grace_period() {
		$this->create_guest_order( time() );

		$this->expectOutputRegex( '/surveyoptin\.render/' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_injects_for_guest_order_after_grace_period_when_session_email_matches() {
		$this->create_guest_order();
		WC()->initialize_session();
		WC()->session->set( 'customer', [ 'email' => 'shopper@example.com' ] );

		$this->expectOutputRegex( '/surveyoptin\.render/' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_injects_for_guest_order_when_email_verification_filtered_off() {
		$this->create_guest_order();
		add_filter( 'woocommerce_order_email_verification_required', '__return_false' );

		$this->expectOutputRegex( '/surveyoptin\.render/' );

		$this->opt_in->maybe_display_opt_in_snippet();
	}

	public function test_thankyou_order_key_filter_can_invalidate_the_link() {
		$order = $this->create_eligible_order();
		add_filter( 'woocommerce_thankyou_order_key', '__return_empty_string' );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
	}

	public function test_thankyou_order_key_filter_cannot_replace_a_wrong_key_in_the_link() {
		$order       = $this->create_guest_order( time() );
		$_GET['key'] = 'not-the-right-key';
		add_filter(
			'woocommerce_thankyou_order_key',
			function () use ( $order ) {
				return $order->get_order_key();
			}
		);

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
	}

	public function test_thankyou_order_key_filter_cannot_supply_a_key_missing_from_the_link() {
		$order = $this->create_guest_order( time() );
		unset( $_GET['key'] );
		add_filter(
			'woocommerce_thankyou_order_key',
			function () use ( $order ) {
				return $order->get_order_key();
			}
		);

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
	}

	public function test_no_injection_when_link_key_is_an_array() {
		$order       = $this->create_eligible_order();
		$_GET['key'] = [ $order->get_order_key() ];

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
	}

	public function test_thankyou_order_id_filter_selects_the_order() {
		$order       = $this->create_eligible_order();
		$other_order = $this->create_other_order_for_customer( $order );
		$_GET['key'] = $other_order->get_order_key();
		add_filter(
			'woocommerce_thankyou_order_id',
			function () use ( $other_order ) {
				return $other_order->get_id();
			}
		);

		ob_start();
		$this->opt_in->maybe_display_opt_in_snippet();
		$output = ob_get_clean();

		$this->assertStringContainsString( '"order_id":"' . $other_order->get_id() . '"', $output );
		$this->assert_order_not_prompted( $order );
	}

	public function test_thankyou_order_id_filter_order_must_match_the_link_key() {
		$order       = $this->create_eligible_order();
		$other_order = $this->create_other_order_for_customer( $order );
		add_filter(
			'woocommerce_thankyou_order_id',
			function () use ( $other_order ) {
				return $other_order->get_id();
			}
		);

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
		$this->assert_order_not_prompted( $other_order );
	}

	public function test_no_injection_when_order_email_verification_check_throws() {
		$order = $this->create_guest_order( time() );
		add_filter(
			'woocommerce_order_email_verification_grace_period',
			function () {
				throw new \RuntimeException( 'Grace period lookup failed.' );
			}
		);
		$exceptions_reported = did_action( 'woocommerce_gla_exception' );

		$this->expectOutputString( '' );

		$this->opt_in->maybe_display_opt_in_snippet();

		$this->assert_order_not_prompted( $order );
		$this->assertSame( $exceptions_reported + 1, did_action( 'woocommerce_gla_exception' ) );
	}

	/**
	 * Create a second order for the same customer that would otherwise be eligible for the prompt.
	 *
	 * @param \WC_Order $order The eligible order whose customer and details to copy.
	 *
	 * @return \WC_Order
	 */
	protected function create_other_order_for_customer( $order ) {
		$other_order = WC_Helper_Order::create_order( $order->get_customer_id() );
		$other_order->set_shipping_country( $order->get_shipping_country() );
		$other_order->set_billing_email( $order->get_billing_email() );
		$other_order->set_date_created( $order->get_date_created() );
		$other_order->save();

		return $other_order;
	}

	/**
	 * Turn the eligible order into a guest order viewed by a logged-out visitor.
	 *
	 * @param int|null $date_created Timestamp, or null to keep the fixture's past date.
	 *
	 * @return \WC_Order
	 */
	protected function create_guest_order( ?int $date_created = null ) {
		$order = $this->create_eligible_order();
		$order->set_customer_id( 0 );
		if ( null !== $date_created ) {
			$order->set_date_created( $date_created );
		}
		$order->save();
		wp_set_current_user( 0 );

		return $order;
	}

	/**
	 * Assert that a denied view did not use up the order's one-time prompt.
	 *
	 * @param \WC_Order $order
	 */
	protected function assert_order_not_prompted( $order ) {
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_gla_gcr_opt_in_prompted', true ) );
	}
}
