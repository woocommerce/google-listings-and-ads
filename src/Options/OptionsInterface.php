<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Options;

use Automattic\WooCommerce\GoogleListingsAndAds\Value\PositiveInteger;

/**
 * Interface OptionsInterface
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Options
 */
interface OptionsInterface {

	public const ADS_ACCOUNT_CURRENCY                      = 'ads_account_currency';
	public const ADS_ACCOUNT_OCID                          = 'ads_account_ocid';
	public const ADS_ACCOUNT_STATE                         = 'ads_account_state';
	public const ADS_ENHANCED_CONVERSIONS_ENABLED          = 'enhanced_conversions_enabled';
	public const ADS_BILLING_URL                           = 'ads_billing_url';
	public const ADS_HAS_UNCLAIMED_INCENTIVE               = 'ads_has_unclaimed_incentive';
	public const ADS_ID                                    = 'ads_id';
	public const ADS_INCENTIVE_APPLIED                     = 'ads_incentive_applied';
	public const ADS_INCENTIVE_APPLY_ERROR                 = 'ads_incentive_apply_error';
	public const ADS_CONVERSION_ACTION                     = 'ads_conversion_action';
	public const ADS_EU_POLITICAL_DECLARATIONS_COMPLETE    = 'ads_eu_political_declarations_complete';
	public const ADS_SETUP_COMPLETED_AT                    = 'ads_setup_completed_at';
	public const BUSINESS_PROFILE                          = 'business_profile';
	public const CAMPAIGN_CONVERT_STATUS                   = 'campaign_convert_status';
	public const CLAIMED_URL_HASH                          = 'claimed_url_hash';
	public const CONTACT_INFO_SETUP                        = 'contact_info_setup';
	public const CURRENCY_CONVERSION_AVAILABLE             = 'currency_conversion_available';
	public const DELAYED_ACTIVATE                          = 'delayed_activate';
	public const DB_VERSION                                = 'db_version';
	public const FILE_VERSION                              = 'file_version';
	public const GOOGLE_CONNECTED                          = 'google_connected';
	public const GOOGLE_CUSTOMER_REVIEWS                   = 'google_customer_reviews';
	public const INSTALL_TIMESTAMP                         = 'install_timestamp';
	public const INSTALL_VERSION                           = 'install_version';
	public const INSTALL_WC_VERSION                        = 'install_wc_version';
	public const JETPACK_CONNECTED                         = 'jetpack_connected';
	public const JETPACK_AUTH_FAILED_AT                    = 'jetpack_auth_failed_at';
	public const MAPI_DATA_SOURCES                         = 'mapi_data_sources';
	public const MAPI_FAILED_DATA_SOURCES                  = 'mapi_failed_data_sources';
	public const MAPI_RECREATED_DATA_SOURCES               = 'mapi_recreated_data_sources';
	public const MC_SETUP_COMPLETED_AT                     = 'mc_setup_completed_at';
	public const MERCHANT_ACCESS_DENIED_AT                 = 'merchant_access_denied_at';
	public const MERCHANT_ACCOUNT_STATE                    = 'merchant_account_state';
	public const MERCHANT_CENTER                           = 'merchant_center';
	public const MERCHANT_ID                               = 'merchant_id';
	public const MARKETS                                   = 'markets';
	public const REDIRECT_TO_ONBOARDING                    = 'redirect_to_onboarding';
	public const SEARCH_CONSOLE                            = 'search_console';
	public const SEARCH_CONSOLE_DATA_LAST_UPDATED          = 'search_console_data_last_updated';
	public const SHIPPING_RATES                            = 'shipping_rates';
	public const SHIPPING_SYNC_FAILURE                     = 'shipping_sync_failure';
	public const SHIPPING_TIMES                            = 'shipping_times';
	public const SITE_VERIFICATION                         = 'site_verification';
	public const SYNCABLE_PRODUCTS_COUNT                   = 'syncable_products_count';
	public const SYNCABLE_PRODUCTS_COUNT_INTERMEDIATE_DATA = 'syncable_products_count_intermediate_data';
	public const PRODUCT_STATUSES_COUNT_INTERMEDIATE_DATA  = 'product_statuses_count_intermediate_data';
	public const TAG_MANAGER                               = 'tag_manager';
	public const FEED_ISSUE_TRACKING                       = 'feed_issue_tracking';
	public const FEED_ISSUE_SUMMARY                        = 'feed_issue_summary';
	public const TARGET_AUDIENCE                           = 'target_audience';
	public const TOURS                                     = 'tours';
	public const UNSUPPORTED_COUNTRIES_REMOVED             = 'unsupported_countries_removed';
	public const UPDATE_ALL_PRODUCTS_LAST_SYNC             = 'update_all_products_last_sync';
	public const WP_TOS_ACCEPTED                           = 'wp_tos_accepted';
	public const GTIN_MIGRATION_STATUS                     = 'gtin_migration_status';
	public const MPN_MIGRATION_STATUS                      = 'mpn_migration_status';
	public const YOUTUBE_ORDER_IDS_CACHE                   = 'youtube_export_order_ids';
	public const YOUTUBE_EXPORT_FILES                      = 'youtube_export_files';
	public const YOUTUBE_THIRD_PARTY_LINK                  = 'youtube_third_party_link';
	public const YOUTUBE_THIRD_PARTY_LINK_FAILURE          = 'youtube_third_party_link_failure';
	public const YOUTUBE_REPORT_CLEANUP_FILES              = 'youtube_report_cleanup_files';
	public const ONBOARDING_COMPLETED_AT                   = 'onboarding_completed_at';
	public const NOTIFICATIONS_SITE_STATE                  = 'notifications_site_state';
	public const WC_INSTALL_TIMESTAMP                      = 'wc_install_timestamp';
	public const IS_SERVICE_BASED_MERCHANT                 = 'is_service_based_merchant';
	public const SUPPORTED_PRODUCTS_CONFIRMED              = 'supported_products_confirmed';
	public const PLUGIN_UPDATE_PENDING_JOBS                = 'plugin_update_pending_jobs';

	public const VALID_OPTIONS = [
		self::ADS_ACCOUNT_CURRENCY                      => true,
		self::ADS_ACCOUNT_OCID                          => true,
		self::ADS_ACCOUNT_STATE                         => true,
		self::ADS_ENHANCED_CONVERSIONS_ENABLED          => true,
		self::ADS_BILLING_URL                           => true,
		self::ADS_HAS_UNCLAIMED_INCENTIVE               => true,
		self::ADS_ID                                    => true,
		self::ADS_INCENTIVE_APPLIED                     => true,
		self::ADS_INCENTIVE_APPLY_ERROR                 => true,
		self::ADS_CONVERSION_ACTION                     => true,
		self::ADS_EU_POLITICAL_DECLARATIONS_COMPLETE    => true,
		self::ADS_SETUP_COMPLETED_AT                    => true,
		self::BUSINESS_PROFILE                          => true,
		self::CAMPAIGN_CONVERT_STATUS                   => true,
		self::CLAIMED_URL_HASH                          => true,
		self::CONTACT_INFO_SETUP                        => true,
		self::CURRENCY_CONVERSION_AVAILABLE             => true,
		self::DB_VERSION                                => true,
		self::FILE_VERSION                              => true,
		self::GOOGLE_CONNECTED                          => true,
		self::GOOGLE_CUSTOMER_REVIEWS                   => true,
		self::INSTALL_TIMESTAMP                         => true,
		self::INSTALL_VERSION                           => true,
		self::INSTALL_WC_VERSION                        => true,
		self::JETPACK_CONNECTED                         => true,
		self::JETPACK_AUTH_FAILED_AT                    => true,
		self::MAPI_DATA_SOURCES                         => true,
		self::MAPI_FAILED_DATA_SOURCES                  => true,
		self::MAPI_RECREATED_DATA_SOURCES               => true,
		self::MC_SETUP_COMPLETED_AT                     => true,
		self::MERCHANT_ACCESS_DENIED_AT                 => true,
		self::MERCHANT_ACCOUNT_STATE                    => true,
		self::MERCHANT_CENTER                           => true,
		self::MERCHANT_ID                               => true,
		self::MARKETS                                   => true,
		self::DELAYED_ACTIVATE                          => true,
		self::SHIPPING_RATES                            => true,
		self::SHIPPING_SYNC_FAILURE                     => true,
		self::SHIPPING_TIMES                            => true,
		self::REDIRECT_TO_ONBOARDING                    => true,
		self::SEARCH_CONSOLE                            => true,
		self::SEARCH_CONSOLE_DATA_LAST_UPDATED          => true,
		self::SITE_VERIFICATION                         => true,
		self::SYNCABLE_PRODUCTS_COUNT                   => true,
		self::SYNCABLE_PRODUCTS_COUNT_INTERMEDIATE_DATA => true,
		self::PRODUCT_STATUSES_COUNT_INTERMEDIATE_DATA  => true,
		self::TAG_MANAGER                               => true,
		self::FEED_ISSUE_TRACKING                       => true,
		self::FEED_ISSUE_SUMMARY                        => true,
		self::TARGET_AUDIENCE                           => true,
		self::TOURS                                     => true,
		self::UNSUPPORTED_COUNTRIES_REMOVED             => true,
		self::UPDATE_ALL_PRODUCTS_LAST_SYNC             => true,
		self::WP_TOS_ACCEPTED                           => true,
		self::GTIN_MIGRATION_STATUS                     => true,
		self::MPN_MIGRATION_STATUS                      => true,
		self::YOUTUBE_ORDER_IDS_CACHE                   => true,
		self::YOUTUBE_EXPORT_FILES                      => true,
		self::YOUTUBE_THIRD_PARTY_LINK                  => true,
		self::YOUTUBE_THIRD_PARTY_LINK_FAILURE          => true,
		self::YOUTUBE_REPORT_CLEANUP_FILES              => true,
		self::ONBOARDING_COMPLETED_AT                   => true,
		self::NOTIFICATIONS_SITE_STATE                  => true,
		self::WC_INSTALL_TIMESTAMP                      => true,
		self::IS_SERVICE_BASED_MERCHANT                 => true,
		self::SUPPORTED_PRODUCTS_CONFIRMED              => true,
		self::PLUGIN_UPDATE_PENDING_JOBS                => true,
	];

	public const OPTION_TYPES = [
		self::ADS_ID      => PositiveInteger::class,
		self::MERCHANT_ID => PositiveInteger::class,
	];

	/**
	 * Get an option.
	 *
	 * @param string $name          The option name.
	 * @param mixed  $default_value A default value for the option.
	 *
	 * @return mixed
	 */
	public function get( string $name, $default_value = null );

	/**
	 * Add an option.
	 *
	 * @param string $name  The option name.
	 * @param mixed  $value The option value.
	 *
	 * @return bool
	 */
	public function add( string $name, $value ): bool;

	/**
	 * Update an option.
	 *
	 * @param string $name  The option name.
	 * @param mixed  $value The option value.
	 *
	 * @return bool
	 */
	public function update( string $name, $value ): bool;

	/**
	 * Delete an option.
	 *
	 * @param string $name The option name.
	 *
	 * @return bool
	 */
	public function delete( string $name ): bool;

	/**
	 * Helper function to retrieve the Merchant Account ID.
	 *
	 * @return int
	 */
	public function get_merchant_id(): int;

	/**
	 * Returns all available option keys.
	 *
	 * @return array
	 */
	public static function get_all_option_keys(): array;

	/**
	 * Helper function to retrieve the Ads Account ID.
	 *
	 * @return int
	 */
	public function get_ads_id(): int;
}
