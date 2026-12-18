<?php
/**
 * Plugin name: GLA Test Data
 * Description: Utility intended to set test data on the site through a REST API request.
 *
 * Intended to function as a plugin while tests are running.
 * It hopefully goes without saying, this should not be used in a production environment.
 */

namespace Automattic\WooCommerce\GoogleListingsAndAds\TestData;

use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\LocalPostService;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

add_action( 'rest_api_init', __NAMESPACE__ . '\register_routes' );

/**
 * Register routes for setting test data.
 */
function register_routes() {
	register_rest_route(
		'wc/v3',
		'gla-test/conversion-id',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_conversion_id',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => __NAMESPACE__ . '\clear_conversion_id',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);
	register_rest_route(
		'wc/v3',
		'gla-test/onboarded-merchant',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_onboarded_merchant',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => __NAMESPACE__ . '\clear_onboarded_merchant',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);
	register_rest_route(
		'wc/v3',
		'gla-test/ads-completed',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_ads_completed_at',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => __NAMESPACE__ . '\clear_ads_completed_at',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);
	register_rest_route(
		'wc/v3',
		'gla-test/mc-completed',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_mc_completed_at',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => __NAMESPACE__ . '\clear_mc_completed_at',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);

	register_rest_route(
		'wc/v3',
		'gla-test/gtin-disabled',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_disabled_gtin_version',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);

	register_rest_route(
		'wc/v3',
		'gla-test/mpn-fresh-install',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_fresh_install_mpn_version',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);

	register_rest_route(
		'wc/v3',
		'gla-test/gtin-hidden',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_hidden_gtin_version',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);

	register_rest_route(
		'wc/v3',
		'gla-test/service-based-merchant',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_service_based_merchant',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => __NAMESPACE__ . '\clear_service_based_merchant',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);

	register_rest_route(
		'wc/v3',
		'gla-test/merchant-id',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_merchant_id',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => __NAMESPACE__ . '\clear_merchant_id',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);

	register_rest_route(
		'wc/v3',
		'gla-test/gcr-notifications-dismissed',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_gcr_notifications_dismissed',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => __NAMESPACE__ . '\clear_gcr_notifications_dismissed',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);

	register_rest_route(
		'wc/v3',
		'gla-test/business-profile-location',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_business_profile_location',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => __NAMESPACE__ . '\clear_business_profile_location',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);

	register_rest_route(
		'wc/v3',
		'gla-test/business-profile-shared-post',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_business_profile_shared_post',
				'permission_callback' => __NAMESPACE__ . '\permissions',
				'args'                => [
					'post_id' => [
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
				],
			],
		],
	);

	register_rest_route(
		'wc/v3',
		'gla-test/tag-manager',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\set_tag_manager_container',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
			[
				'methods'             => 'DELETE',
				'callback'            => __NAMESPACE__ . '\clear_tag_manager_container',
				'permission_callback' => __NAMESPACE__ . '\permissions',
			],
		],
	);

	register_rest_route(
		'wc/v3',
		'gla-test/theme',
		[
			[
				'methods'             => 'POST',
				'callback'            => __NAMESPACE__ . '\switch_test_theme',
				'permission_callback' => __NAMESPACE__ . '\permissions',
				'args'                => [
					'stylesheet' => [
						'type'     => 'string',
						'required' => true,
					],
				],
			],
		],
	);
}

/**
 * Connect a fake Tag Manager container, so the storefront pushes the GA4-schema
 * data layer events. It only sets the public ID the storefront snippet needs.
 */
function set_tag_manager_container() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update(
		OptionsInterface::TAG_MANAGER,
		[ 'container_public_id' => 'GTM-ABC1234' ]
	);
}

/**
 * Clear a previously set fake Tag Manager container.
 */
function clear_tag_manager_container() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->delete( OptionsInterface::TAG_MANAGER );
}

/**
 * Switch to an installed theme, so tests can check classic and block theme markup.
 *
 * @param WP_REST_Request $request The request with the `stylesheet` of the theme to activate.
 *
 * @return WP_REST_Response|WP_Error
 */
function switch_test_theme( WP_REST_Request $request ) {
	$theme = wp_get_theme( $request->get_param( 'stylesheet' ) );

	if ( ! $theme->exists() ) {
		return new WP_Error( 'gla_test_theme_missing', 'Theme is not installed.', [ 'status' => 400 ] );
	}

	switch_theme( $theme->get_stylesheet() );

	return new WP_REST_Response( [ 'stylesheet' => get_stylesheet() ] );
}

/**
 * Set the onboarded merchant options.
 */
function set_onboarded_merchant() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update(
		OptionsInterface::REDIRECT_TO_ONBOARDING,
		'no'
	);
	$options->update(
		OptionsInterface::MC_SETUP_COMPLETED_AT,
		1693215209
	);
	$options->update(
		OptionsInterface::GOOGLE_CONNECTED,
		true
	);
	$options->update(
		OptionsInterface::ONBOARDING_COMPLETED_AT,
		1693215209
	);
	$options->update(
		OptionsInterface::ADS_SETUP_COMPLETED_AT,
		1693215209
	);
}

/**
 * Clear a previously set onboarded merchant.
 */
function clear_onboarded_merchant() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->delete( OptionsInterface::REDIRECT_TO_ONBOARDING );
	$options->delete( OptionsInterface::MC_SETUP_COMPLETED_AT );
	$options->delete( OptionsInterface::GOOGLE_CONNECTED );
	$options->delete( OptionsInterface::ONBOARDING_COMPLETED_AT );
}

/**
 * Set a fake connected Merchant Center account ID, for tests of front-end behaviour
 * that's gated on a Merchant Center connection but doesn't call the Google APIs itself.
 */
function set_merchant_id() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update( OptionsInterface::MERCHANT_ID, 1234 );
}

/**
 * Clear a previously set fake Merchant Center account ID.
 */
function clear_merchant_id() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->delete( OptionsInterface::MERCHANT_ID );
}

/**
 * Set the service based merchant option.
 */
function set_service_based_merchant() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->delete( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED );
	$options->update(
		OptionsInterface::IS_SERVICE_BASED_MERCHANT,
		'yes'
	);
}

/**
 * Clear a previously set service based merchant option.
 */
function clear_service_based_merchant() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->delete( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED );
	$options->update(
		OptionsInterface::IS_SERVICE_BASED_MERCHANT,
		'no'
	);
}

/**
 * Set the ADS_SETUP_COMPLETED_AT option.
 */
function set_ads_completed_at() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update(
		OptionsInterface::ADS_SETUP_COMPLETED_AT,
		1693215209
	);
}

/**
 * Clear a previously set ADS_SETUP_COMPLETED_AT option.
 */
function clear_ads_completed_at() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->delete( OptionsInterface::ADS_SETUP_COMPLETED_AT );
}

/**
 * Set the MC_SETUP_COMPLETED_AT option.
 */
function set_mc_completed_at() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update(
		OptionsInterface::MC_SETUP_COMPLETED_AT,
		1693215209
	);
}

/**
 * Clear a previously set MC_SETUP_COMPLETED_AT option.
 */
function clear_mc_completed_at() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->delete( OptionsInterface::MC_SETUP_COMPLETED_AT );
}

/**
 * Set the Ads Conversion Action to test values.
 */
function set_conversion_id() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update(
		OptionsInterface::ADS_CONVERSION_ACTION,
		[
			'conversion_id'    => 'AW-123456',
			'conversion_label' => 'aB_cdEFgh',
		]
	);
}

/**
 * Clear a previously set Conversion Action.
 */
function clear_conversion_id() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->delete( OptionsInterface::ADS_CONVERSION_ACTION );
}

/**
 * Connect a fake Google Business Profile location, so the editors show their sharing controls.
 * Also point the Connect Server URL at an address nothing listens on, using the GLA Test Snippets
 * plugin, so no post shared from the editors can reach Google while the location is set.
 */
function set_business_profile_location() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update(
		OptionsInterface::BUSINESS_PROFILE,
		[
			'account_id'       => '9000001',
			'location_id'      => '1111',
			'location_title'   => "Jane's Bakery",
			'location_address' => '1 Main Street, Springfield',
			'place_id'         => 'place-1111',
			'maps_uri'         => 'https://maps.google.com/?cid=1111',
		]
	);
	update_option( 'gla_e2e_block_connect_server', 'yes' );
}

/**
 * Disconnect the fake Google Business Profile location and restore the Connect Server URL.
 */
function clear_business_profile_location() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->delete( OptionsInterface::BUSINESS_PROFILE );
	delete_option( 'gla_e2e_block_connect_server' );
}

/**
 * Mark a post as already shared to Google Business Profile, without sending anything to Google.
 *
 * @param \WP_REST_Request $request
 */
function set_business_profile_shared_post( $request ) {
	$post_id = (int) $request->get_param( 'post_id' );

	update_post_meta(
		$post_id,
		LocalPostService::RESULT_META_KEY,
		[
			'wp_post_id'     => $post_id,
			'account_id'     => '9000001',
			'location_id'    => '1111',
			'google_post_id' => 'google-post-1',
			'search_url'     => 'https://www.google.com/search?q=janes-bakery',
		]
	);
}

/**
 * Check permissions for API requests.
 */
function permissions() {
	return current_user_can( 'manage_woocommerce' );
}

/**
 * Set the Google Customer Reviews notification settings so the Collect
 * Reviews and Badge Widget notifications are already actioned, keeping
 * tests that assert on the aggregated notification count isolated from
 * the Google Customer Reviews notification evaluators.
 */
function set_gcr_notifications_dismissed() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update(
		OptionsInterface::GOOGLE_CUSTOMER_REVIEWS,
		[
			'gcr_collect_reviews_after_purchase' => true,
			'gcr_badge_widget_enabled'           => true,
		]
	);
}

/**
 * Clear a previously set GCR notifications dismissed state.
 */
function clear_gcr_notifications_dismissed() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->delete( OptionsInterface::GOOGLE_CUSTOMER_REVIEWS );
}

/**
 * Set gla_install_version as 2.9.0 for hiding the GTIN
 * Notice GTIN should be hidden when gla_install_version > 2.8.7
 */
function set_hidden_gtin_version() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update( OptionsInterface::INSTALL_VERSION, '2.9.0' );
}

/**
 * Set gla_install_wc_version to the running WooCommerce version, as a fresh install does.
 * The MPN field is then hidden when WooCommerce core has its own MPN field (11.4+),
 * and shown as an editable field otherwise.
 *
 * @return WP_REST_Response Whether WooCommerce core has its own MPN field.
 */
function set_fresh_install_mpn_version() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update( OptionsInterface::INSTALL_WC_VERSION, WC_VERSION );

	return new WP_REST_Response(
		[ 'core_mpn' => method_exists( \WC_Product::class, 'get_mpn' ) ]
	);
}

/**
 * Set gla_install_version for set the GTIN as readonly
 * Notice GTIN should be visible but disabled when gla_install_version <= 2.8.7
 */
function set_disabled_gtin_version() {
	/** @var OptionsInterface $options */
	$options = woogle_get_container()->get( OptionsInterface::class );
	$options->update( OptionsInterface::INSTALL_VERSION, '2.8.7' );
}
