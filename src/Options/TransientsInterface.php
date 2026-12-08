<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Options;

/**
 * Interface TransientsInterface
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Options
 */
interface TransientsInterface {

	public const ADS_BILLING_STATUS          = 'ads_billing_status';
	public const ADS_BUDGET_METRICS          = 'ads_budget_metrics';
	public const ADS_CAMPAIGN_COUNT          = 'ads_campaign_count';
	public const ADS_HIGHEST_SPEND_CAMPAIGN  = 'ads_highest_spend_campaign';
	public const ADS_INCENTIVE_APPLIED_CHECK = 'ads_incentive_applied_check';
	public const ADS_LOCATION_IDS            = 'ads_location_ids';
	public const ADS_METRICS                 = 'ads_metrics';
	public const ADS_BUDGET_RECOMMENDATIONS  = 'ads_budget_recommendations';
	public const ADS_RECOMMENDATIONS         = 'ads_recommendations';
	public const ADS_SERVING_CAMPAIGN_COUNT  = 'ads_serving_campaign_count';
	public const FREE_LISTING_METRICS        = 'free_listing_metrics';
	public const MAPI_DATA_SOURCES_VERIFIED  = 'mapi_data_sources_verified';
	public const MC_ACCOUNT_REVIEW           = 'mc_account_review';
	public const MC_IS_SUBACCOUNT            = 'mc_is_subaccount';
	public const MC_STATUSES                 = 'mc_statuses';
	public const SMALL_IMAGE_PRODUCT_COUNT   = 'small_image_product_count';
	public const TOP_PRODUCT_PAGES           = 'top_product_pages';
	public const TOP_STORE_PAGES             = 'top_store_pages';
	public const URL_MATCHES                 = 'url_matches';

	public const VALID_OPTIONS = [
		self::ADS_BILLING_STATUS          => true,
		self::ADS_BUDGET_METRICS          => true,
		self::ADS_CAMPAIGN_COUNT          => true,
		self::ADS_HIGHEST_SPEND_CAMPAIGN  => true,
		self::ADS_INCENTIVE_APPLIED_CHECK => true,
		self::ADS_LOCATION_IDS            => true,
		self::ADS_METRICS                 => true,
		self::ADS_RECOMMENDATIONS         => true,
		self::ADS_BUDGET_RECOMMENDATIONS  => true,
		self::ADS_SERVING_CAMPAIGN_COUNT  => true,
		self::FREE_LISTING_METRICS        => true,
		self::MAPI_DATA_SOURCES_VERIFIED  => true,
		self::MC_ACCOUNT_REVIEW           => true,
		self::MC_IS_SUBACCOUNT            => true,
		self::MC_STATUSES                 => true,
		self::SMALL_IMAGE_PRODUCT_COUNT   => true,
		self::TOP_PRODUCT_PAGES           => true,
		self::TOP_STORE_PAGES             => true,
		self::URL_MATCHES                 => true,
	];

	/**
	 * Get a transient.
	 *
	 * @param string $name          The transient name.
	 * @param mixed  $default_value A default value for the transient.
	 *
	 * @return mixed
	 */
	public function get( string $name, $default_value = null );

	/**
	 * Add or update a transient.
	 *
	 * @param string $name  The transient name.
	 * @param mixed  $value The transient value.
	 * @param int    $expiration Time until expiration in seconds.
	 *
	 * @return bool
	 */
	public function set( string $name, $value, int $expiration = 0 ): bool;

	/**
	 * Delete a transient.
	 *
	 * @param string $name The transient name.
	 *
	 * @return bool
	 */
	public function delete( string $name ): bool;

	/**
	 * Returns all available transient keys.
	 *
	 * @return array
	 *
	 * @since 1.3.0
	 */
	public static function get_all_transient_keys(): array;
}
