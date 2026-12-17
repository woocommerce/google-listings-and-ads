<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\DB\Migration;

use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateAllProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateShippingSettings;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Throwable;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Class Migration20261217T1653383133
 *
 * Removes countries that Merchant Center does not support from the stored target audience
 * and secondary markets. Versions 3.12.0 and 3.13.0 listed some countries as supported before
 * Merchant Center fully supported them. Merchants who selected one of them keep it in their
 * settings, and saving the settings then fails because the country no longer validates.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\DB\Migration
 *
 * @since x.x.x
 */
class Migration20261217T1653383133 extends AbstractMigration {

	/**
	 * @var OptionsInterface
	 */
	protected OptionsInterface $options;

	/**
	 * @var GoogleHelper
	 */
	protected GoogleHelper $google_helper;

	/**
	 * @var MarketService
	 */
	protected MarketService $market_service;

	/**
	 * @var JobRepository
	 */
	protected JobRepository $job_repository;

	/**
	 * @var WC
	 */
	protected WC $wc;

	/**
	 * Migration constructor.
	 *
	 * @param wpdb             $wpdb
	 * @param OptionsInterface $options
	 * @param GoogleHelper     $google_helper
	 * @param MarketService    $market_service
	 * @param JobRepository    $job_repository
	 * @param WC               $wc
	 */
	public function __construct(
		wpdb $wpdb,
		OptionsInterface $options,
		GoogleHelper $google_helper,
		MarketService $market_service,
		JobRepository $job_repository,
		WC $wc
	) {
		parent::__construct( $wpdb );
		$this->options        = $options;
		$this->google_helper  = $google_helper;
		$this->market_service = $market_service;
		$this->job_repository = $job_repository;
		$this->wc             = $wc;
	}

	/**
	 * Returns the version to apply this migration for.
	 *
	 * @return string A version number.
	 */
	public function get_applicable_version(): string {
		return '3.13.1';
	}

	/**
	 * Apply the migration.
	 *
	 * @return void
	 */
	public function apply(): void {
		$this->remove_unsupported_secondary_markets();

		if ( $this->remove_unsupported_target_audience_countries() ) {
			$this->job_repository->get( UpdateShippingSettings::class )->schedule();
			$this->job_repository->get( UpdateAllProducts::class )->schedule();
		}
	}

	/**
	 * Deletes every secondary market whose country Merchant Center does not support.
	 *
	 * Deleting a market also removes its shipping rows, cleans up its products in
	 * Merchant Center and schedules the shipping and product syncs.
	 */
	protected function remove_unsupported_secondary_markets(): void {
		$markets = $this->options->get( OptionsInterface::MARKETS, [] );
		if ( ! is_array( $markets ) ) {
			return;
		}

		unset( $markets['primary'] );

		foreach ( $markets as $id => $market ) {
			$country = is_array( $market ) ? (string) ( $market['country'] ?? '' ) : '';
			if ( '' === $country || $this->google_helper->is_country_supported( $country ) ) {
				continue;
			}

			try {
				$this->market_service->delete_market( (string) $id );
			} catch ( Throwable $exception ) {
				// One failed delete must not abort the upgrade: apply() runs from admin_init
				// and a throw here would leave the version unrecorded, repeating on every page load.
				do_action( 'woocommerce_gla_exception', $exception, __METHOD__ );
			}
		}
	}

	/**
	 * Removes unsupported countries from the primary market's selected target audience.
	 *
	 * When no selected country is left, the store base country takes their place if Merchant
	 * Center supports it. Otherwise the list is left empty, which makes the target audience
	 * fall back to the store base country, as it does for a store with no audience saved.
	 *
	 * @return bool True if any country was removed.
	 */
	protected function remove_unsupported_target_audience_countries(): bool {
		$target_audience = $this->options->get( OptionsInterface::TARGET_AUDIENCE, [] );
		if ( ! is_array( $target_audience ) || empty( $target_audience['countries'] ) || ! is_array( $target_audience['countries'] ) ) {
			return false;
		}

		$supported_countries = [];
		$removed_countries   = [];
		foreach ( $target_audience['countries'] as $country ) {
			if ( $this->google_helper->is_country_supported( (string) $country ) ) {
				$supported_countries[] = $country;
			} else {
				$removed_countries[] = (string) $country;
			}
		}

		if ( empty( $removed_countries ) ) {
			return false;
		}

		if ( empty( $supported_countries ) ) {
			$base_country = $this->wc->get_base_country();
			if ( $this->google_helper->is_country_supported( $base_country ) ) {
				$supported_countries[] = $base_country;
			}
		}

		$target_audience['countries'] = $supported_countries;
		$this->options->update( OptionsInterface::TARGET_AUDIENCE, $target_audience );

		foreach ( $removed_countries as $country ) {
			$this->market_service->remove_shipping_rows_for_country( $country );
		}

		return true;
	}
}
