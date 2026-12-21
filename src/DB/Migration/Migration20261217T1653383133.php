<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\DB\Migration;

use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateAllProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateShippingSettings;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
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
 * The removed countries are stored so the admin can tell the merchant what changed. When every
 * selected target audience country is unsupported, the target audience is left as it is: removing
 * them would leave the merchant with no country, so the admin asks the merchant to pick one instead.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\DB\Migration
 *
 * @since 3.14.0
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
	 * Migration constructor.
	 *
	 * @param wpdb             $wpdb
	 * @param OptionsInterface $options
	 * @param GoogleHelper     $google_helper
	 * @param MarketService    $market_service
	 * @param JobRepository    $job_repository
	 */
	public function __construct(
		wpdb $wpdb,
		OptionsInterface $options,
		GoogleHelper $google_helper,
		MarketService $market_service,
		JobRepository $job_repository
	) {
		parent::__construct( $wpdb );
		$this->options        = $options;
		$this->google_helper  = $google_helper;
		$this->market_service = $market_service;
		$this->job_repository = $job_repository;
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
		$removed_from_markets  = $this->remove_unsupported_secondary_markets();
		$removed_from_audience = $this->remove_unsupported_target_audience_countries();

		if ( ! empty( $removed_from_audience ) ) {
			$this->job_repository->get( UpdateShippingSettings::class )->schedule();
			$this->job_repository->get( UpdateAllProducts::class )->schedule();
		}

		$removed = array_values( array_unique( array_merge( $removed_from_markets, $removed_from_audience ) ) );
		if ( ! empty( $removed ) ) {
			$this->options->update( OptionsInterface::UNSUPPORTED_COUNTRIES_REMOVED, $removed );
		}
	}

	/**
	 * Deletes every secondary market whose country Merchant Center does not support.
	 *
	 * Deleting a market also removes its shipping rows, cleans up its products in
	 * Merchant Center and schedules the shipping and product syncs.
	 *
	 * @return string[] The countries of the deleted markets.
	 */
	protected function remove_unsupported_secondary_markets(): array {
		$markets = $this->options->get( OptionsInterface::MARKETS, [] );
		if ( ! is_array( $markets ) ) {
			return [];
		}

		unset( $markets['primary'] );

		$removed_countries = [];
		foreach ( $markets as $id => $market ) {
			$country = is_array( $market ) ? (string) ( $market['country'] ?? '' ) : '';
			if ( '' === $country || $this->google_helper->is_country_supported( $country ) ) {
				continue;
			}

			try {
				$this->market_service->delete_market( (string) $id );
				$removed_countries[] = $country;
			} catch ( Throwable $exception ) {
				// One failed delete must not abort the upgrade: apply() runs from admin_init
				// and a throw here would leave the version unrecorded, repeating on every page load.
				do_action( 'woocommerce_gla_exception', $exception, __METHOD__ );
			}
		}

		return $removed_countries;
	}

	/**
	 * Removes unsupported countries from the primary market's selected target audience.
	 *
	 * When every selected country is unsupported, nothing is removed, so the merchant is never
	 * left without a country. The admin shows a notice asking them to choose a supported one.
	 *
	 * @return string[] The countries removed from the target audience.
	 */
	protected function remove_unsupported_target_audience_countries(): array {
		$target_audience = $this->options->get( OptionsInterface::TARGET_AUDIENCE, [] );
		if ( ! is_array( $target_audience ) || empty( $target_audience['countries'] ) || ! is_array( $target_audience['countries'] ) ) {
			return [];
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

		if ( empty( $removed_countries ) || empty( $supported_countries ) ) {
			return [];
		}

		$target_audience['countries'] = $supported_countries;
		$this->options->update( OptionsInterface::TARGET_AUDIENCE, $target_audience );

		foreach ( $removed_countries as $country ) {
			$this->market_service->remove_shipping_rows_for_country( $country );
		}

		return $removed_countries;
	}
}
