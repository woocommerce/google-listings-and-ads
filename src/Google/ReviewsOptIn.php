<?php
declare( strict_types=1 );

/**
 * Google Customer Reviews post-purchase opt-in prompt.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds
 */

namespace Automattic\WooCommerce\GoogleListingsAndAds\Google;

use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Registerable;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use DateTimeImmutable;
use Throwable;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Injects Google's Customer Reviews post-purchase opt-in snippet on the order-confirmation page.
 *
 * Modeled on GlobalSiteTag's injection pattern, but hooks the template-agnostic wp_body_open
 * instead of woocommerce_before_thankyou so the same code path covers both classic and
 * block-based checkout.
 */
class ReviewsOptIn implements Service, Registerable, OptionsAwareInterface {

	use OptionsAwareTrait;
	use ConsentGatedScriptTrait;

	/** @var string Key of the post-purchase review collection flag within OptionsInterface::GOOGLE_CUSTOMER_REVIEWS. */
	protected const SETTING_KEY = 'gcr_collect_reviews_after_purchase';

	/** @var string Meta key used to mark an order as already prompted, to prevent duplicate injection. */
	protected const ORDER_PROMPTED_META_KEY = '_gla_gcr_opt_in_prompted';

	/**
	 * @var EstimatedDeliveryTimeResolver
	 */
	protected $delivery_time_resolver;

	/**
	 * @var WP
	 */
	protected $wp;

	/**
	 * ReviewsOptIn constructor.
	 *
	 * @param EstimatedDeliveryTimeResolver $delivery_time_resolver
	 * @param WP                            $wp
	 */
	public function __construct( EstimatedDeliveryTimeResolver $delivery_time_resolver, WP $wp ) {
		$this->delivery_time_resolver = $delivery_time_resolver;
		$this->wp                     = $wp;
	}

	/**
	 * Register the service.
	 */
	public function register(): void {
		add_action(
			'wp_body_open',
			function () {
				$this->maybe_display_opt_in_snippet();
			}
		);
	}

	/**
	 * Display the Google Customer Reviews opt-in snippet on the order-confirmation page, if all
	 * of the following hold: this is a verified order-confirmation page view, a Merchant Center
	 * account is connected, the "Collect reviews after purchase" setting is enabled, the shopper
	 * has granted marketing consent (or no consent-management plugin is installed), the order
	 * hasn't already been prompted, and an estimated delivery date can be resolved for the order's
	 * destination country. No fallback/default delivery date is ever invented.
	 */
	public function maybe_display_opt_in_snippet(): void {
		if ( ! is_order_received_page() ) {
			return;
		}

		$merchant_id = $this->options->get_merchant_id();
		if ( ! $merchant_id ) {
			return;
		}

		if ( ! $this->is_reviews_collection_enabled() ) {
			return;
		}

		if ( ! $this->wp->has_consent( 'marketing' ) ) {
			return;
		}

		$order = $this->get_verified_order();
		if ( ! $order ) {
			return;
		}

		if ( in_array( $order->get_status(), self::get_excluded_order_statuses(), true ) ) {
			return;
		}

		if ( 1 === (int) $order->get_meta( self::ORDER_PROMPTED_META_KEY, true ) ) {
			return;
		}

		$delivery_country = $order->get_shipping_country() ?: $order->get_billing_country();
		if ( ! $delivery_country ) {
			return;
		}

		$estimated_delivery_date = $this->get_estimated_delivery_date( $order, $delivery_country );
		if ( ! $estimated_delivery_date ) {
			return;
		}

		// Mark the order as prompted, to avoid double-injection if the confirmation page is reloaded.
		$order->update_meta_data( self::ORDER_PROMPTED_META_KEY, 1 );
		$order->save_meta_data();

		$params = [
			'merchant_id'             => $merchant_id,
			'order_id'                => (string) $order->get_id(),
			'email'                   => $order->get_billing_email(),
			'delivery_country'        => $delivery_country,
			'estimated_delivery_date' => $estimated_delivery_date,
		];

		echo $this->get_opt_in_snippet_markup( $params ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Consent is already verified server-side before this prompt is emitted, so the client-side
	 * gate fails open when the consent script is missing rather than losing an already-flagged order.
	 *
	 * @return bool
	 */
	protected function is_consent_api_active(): bool {
		return false;
	}

	/**
	 * Whether the "Collect reviews after purchase" setting is currently enabled.
	 *
	 * @return bool
	 */
	protected function is_reviews_collection_enabled(): bool {
		$settings = $this->options->get( OptionsInterface::GOOGLE_CUSTOMER_REVIEWS, [] );

		return ! empty( $settings[ self::SETTING_KEY ] );
	}

	/**
	 * Order statuses excluded from the opt-in prompt by default. Filterable so a merchant or
	 * developer can exclude additional statuses (e.g. cancelled, refunded, or unpaid offline-payment
	 * orders) if they want stricter behavior than the default.
	 *
	 * @return string[]
	 */
	protected static function get_excluded_order_statuses(): array {
		return (array) apply_filters( 'woocommerce_gla_reviews_opt_in_excluded_order_statuses', [ 'failed' ] );
	}

	/**
	 * Resolve and validate the order for the current order-confirmation page view.
	 *
	 * Based on WooCommerce's order-received page checks for the order ID, order key and customer,
	 * but stricter. See can_current_user_view_order() for the customer check.
	 *
	 * @return WC_Order|null
	 */
	protected function get_verified_order(): ?WC_Order {
		/** This filter is documented in WooCommerce's WC_Shortcode_Checkout::order_received(). */
		$order_id = absint( apply_filters( 'woocommerce_thankyou_order_id', absint( $this->wp->get_query_vars( 'order-received' ) ) ) );
		if ( ! $order_id ) {
			return null;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		// Check the key as given in the URL and after the `woocommerce_thankyou_order_key` filter.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$url_key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : '';
		if ( '' === $url_key || ! $order->key_is_valid( $url_key ) ) {
			return null;
		}

		/** This filter is documented in WooCommerce's WC_Shortcode_Checkout::order_received(). */
		$filtered_key = apply_filters( 'woocommerce_thankyou_order_key', $url_key );
		if ( ! is_string( $filtered_key ) || ! $order->key_is_valid( $filtered_key ) ) {
			return null;
		}

		if ( ! $this->can_current_user_view_order( $order ) ) {
			return null;
		}

		return $order;
	}

	/**
	 * Whether the current visitor is the order's customer. Based on WooCommerce's order-received
	 * rules, but stricter: the current user must match the order's customer (so guest orders need a
	 * logged-out visitor), the `woocommerce_order_received_verify_known_shoppers` filter is not
	 * consulted, and guest orders must pass WooCommerce's order email verification check without a
	 * supplied email address.
	 *
	 * @param WC_Order $order
	 *
	 * @return bool
	 */
	protected function can_current_user_view_order( WC_Order $order ): bool {
		if ( $order->get_customer_id() !== get_current_user_id() ) {
			return false;
		}

		if ( $order->get_customer_id() ) {
			return true;
		}

		// WooCommerce internal class, so guard against it changing.
		$users_class = 'Automattic\\WooCommerce\\Internal\\Utilities\\Users';
		if ( ! class_exists( $users_class ) || ! method_exists( $users_class, 'should_user_verify_order_email' ) ) {
			return false;
		}

		try {
			return ! $users_class::should_user_verify_order_email( $order->get_id(), null, 'order-received' );
		} catch ( Throwable $e ) {
			do_action( 'woocommerce_gla_exception', $e, __METHOD__ );
			return false;
		}
	}

	/**
	 * Resolve the estimated delivery date for an order's destination country, via the
	 * EstimatedDeliveryTimeResolver (local table or Merchant Center, depending on the merchant's
	 * declared shipping_time setting). Returns null (never a fabricated date) when the
	 * mode-appropriate source has no entry for the country.
	 *
	 * Handling and transit times count business days, as Merchant Center defines them. Merchant
	 * Center's order cutoff applies when the merchant set one.
	 *
	 * @param WC_Order $order
	 * @param string   $delivery_country
	 *
	 * @return string|null Delivery date in YYYY-MM-DD format, or null if unresolvable.
	 */
	protected function get_estimated_delivery_date( WC_Order $order, string $delivery_country ): ?string {
		$delivery_time = $this->delivery_time_resolver->get_delivery_time_for_country( $delivery_country );
		if ( null === $delivery_time ) {
			return null;
		}

		$date_created = $order->get_date_created();
		if ( ! $date_created ) {
			return null;
		}

		$delivery_date = $delivery_time->get_delivery_date( $date_created );

		/**
		 * Filters the estimated delivery date sent with the Google Customer Reviews opt-in.
		 *
		 * The opt-in falls back to the calculated date when the filter returns an invalid date.
		 *
		 * @since 3.11.0
		 *
		 * @param string   $delivery_date    Estimated delivery date in YYYY-MM-DD format.
		 * @param WC_Order $order            The order that receives the opt-in.
		 * @param string   $delivery_country Destination country code.
		 */
		$filtered_date = apply_filters( 'woocommerce_gla_reviews_opt_in_estimated_delivery_date', $delivery_date, $order, $delivery_country );

		return self::is_valid_date( $filtered_date ) ? $filtered_date : $delivery_date;
	}

	/**
	 * Whether a value is a real calendar date in YYYY-MM-DD format.
	 *
	 * @param mixed $value
	 *
	 * @return bool
	 */
	protected static function is_valid_date( $value ): bool {
		if ( ! is_string( $value ) ) {
			return false;
		}

		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );

		return $date && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * Build the Google Customer Reviews opt-in snippet markup.
	 *
	 * Per Google's documented snippet (support.google.com/merchants/answer/14629205): merchant_id,
	 * order_id, email, delivery_country, and estimated_delivery_date. There is no products/GTIN
	 * parameter. `opt_in_style` is intentionally omitted to use Google's default.
	 *
	 * The script element is created and appended dynamically, rather than emitted as a literal
	 * `<script src>` tag, so loading can be gated on client-side consent (see
	 * ConsentGatedScriptTrait) without the browser fetching it ahead of that check.
	 *
	 * @param array $params
	 *
	 * @return string
	 */
	protected function get_opt_in_snippet_markup( array $params ): string {
		$load_js = sprintf(
			'var s=document.createElement("script");' .
			's.src="https://apis.google.com/js/platform.js?onload=renderOptIn";' .
			'window.renderOptIn=function(){window.gapi.load("surveyoptin",function(){window.gapi.surveyoptin.render(%s);});};' .
			'document.head.appendChild(s);',
			wp_json_encode( $params, JSON_HEX_TAG | JSON_HEX_AMP )
		);

		return $this->get_consent_gated_script_markup( $load_js );
	}
}
