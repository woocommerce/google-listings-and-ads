<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Shipping;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Settings as GoogleSettings;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Registerable;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
use DateTime;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Class UnsupportedMethodsIssue
 *
 * Adds a Merchant Center issue that names the third-party shipping methods whose rates can't be synced, so that the
 * merchant knows that Google doesn't show them.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Shipping
 *
 * @since x.x.x
 */
class UnsupportedMethodsIssue implements Service, Registerable {

	use PluginHelper;

	/**
	 * @var MerchantCenterService
	 */
	protected $merchant_center;

	/**
	 * @var GoogleSettings
	 */
	protected $google_settings;

	/**
	 * @var MarketService
	 */
	protected $market_service;

	/**
	 * @var ShippingZone
	 */
	protected $shipping_zone;

	/**
	 * UnsupportedMethodsIssue constructor.
	 *
	 * @param MerchantCenterService $merchant_center
	 * @param GoogleSettings        $google_settings
	 * @param MarketService         $market_service
	 * @param ShippingZone          $shipping_zone
	 */
	public function __construct(
		MerchantCenterService $merchant_center,
		GoogleSettings $google_settings,
		MarketService $market_service,
		ShippingZone $shipping_zone
	) {
		$this->merchant_center = $merchant_center;
		$this->google_settings = $google_settings;
		$this->market_service  = $market_service;
		$this->shipping_zone   = $shipping_zone;
	}

	/**
	 * Register the service.
	 */
	public function register(): void {
		add_filter( 'woocommerce_gla_custom_merchant_issues', [ $this, 'maybe_add_issue' ], 10, 2 );
	}

	/**
	 * Adds the issue when the shipping rates are synced from WooCommerce and some shipping methods have none.
	 *
	 * @hooked woocommerce_gla_custom_merchant_issues
	 *
	 * @param array    $issues             The custom issues collected so far.
	 * @param DateTime $cache_created_time The issue cache creation time.
	 *
	 * @return array
	 */
	public function maybe_add_issue( $issues, $cache_created_time ) {
		if ( ! is_array( $issues ) || ! $cache_created_time instanceof DateTime ) {
			return $issues;
		}

		if (
			! $this->merchant_center->is_connected()
			|| ! $this->google_settings->should_get_shipping_rates_from_woocommerce()
			|| ! $this->market_service->has_syncable_markets()
		) {
			return $issues;
		}

		try {
			$method_names = $this->get_unsupported_method_names();
		} catch ( Throwable $error ) {
			// Third-party code calculates the rates. An error in it must not stop the refresh of the other issues.
			do_action( 'woocommerce_gla_error', sprintf( 'Could not check for unsupported shipping methods: %s', $error->getMessage() ), __METHOD__ );

			return $issues;
		}

		if ( empty( $method_names ) ) {
			return $issues;
		}

		$issues[] = [
			'product_id' => 0,
			'product'    => 'All products',
			'code'       => 'unsupported_shipping_methods',
			'issue'      => __( 'The rates of some shipping methods can\'t be synced to Google Merchant Center.', 'google-listings-and-ads' ),
			'action'     => sprintf(
				/* translators: %s: a comma-separated list of shipping methods, each with its shipping zone. */
				__( 'Google doesn\'t show the rates of these shipping methods: %s. To show them, first choose to enter your shipping rates manually in the settings, and then add all your rates in Google Merchant Center. Don\'t add them there before that, because each automatic sync replaces them.', 'google-listings-and-ads' ),
				join( ', ', $method_names )
			),
			'action_url' => $this->get_settings_url(),
			'created_at' => $cache_created_time->format( 'Y-m-d H:i:s' ),
			'type'       => MerchantStatuses::TYPE_ACCOUNT,
			'severity'   => MerchantStatuses::SEVERITY_WARNING,
			'source'     => 'filter',
		];

		return $issues;
	}

	/**
	 * Returns the names of the shipping methods without shipping rates, each with the name of its shipping zone.
	 *
	 * @return string[]
	 */
	protected function get_unsupported_method_names(): array {
		$names = [];

		// The rates can have changed since an earlier job in the same process read them.
		$this->shipping_zone->reset();

		foreach ( $this->shipping_zone->get_unsupported_methods( $this->market_service->get_shipping_sync_countries() ) as $unsupported ) {
			$method = $unsupported['method'];
			$title  = is_callable( [ $method, 'get_title' ] ) ? $method->get_title() : '';

			$names[] = sprintf(
				/* translators: 1: the name of a shipping method, 2: the name of its shipping zone. */
				__( '%1$s (%2$s)', 'google-listings-and-ads' ),
				wp_strip_all_tags( (string) $title ) ?: $method->id,
				wp_strip_all_tags( $unsupported['zone']->get_zone_name() )
			);
		}

		return array_values( array_unique( $names ) );
	}
}
