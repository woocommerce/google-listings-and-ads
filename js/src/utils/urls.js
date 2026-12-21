/**
 * External dependencies
 */
import { getNewPath } from '@woocommerce/navigation';
import { addQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import { API_RESPONSE_CODES, SETTINGS_SECTIONS } from '~/constants';

// The paths 'setup-mc' and 'setup-ads' came from its original page name.
// It's currently retained to ensure paths that might be
// externally referenced won't be invalidated.
export const pagePaths = {
	getStarted: '/google/start',
	onboarding: '/google/setup-mc',
	adsOnboarding: '/google/setup-ads',
	dashboard: '/google/dashboard',
	reports: '/google/reports',
	productFeed: '/google/product-feed',
	settings: '/google/settings',
};

export const subpaths = {
	editCampaign: '/campaigns/edit',
	createCampaign: '/campaigns/create',
	editStoreAddress: '/edit-store-address',
	reconnectWPComAccount: '/reconnect-wpcom-account',
	reconnectGoogleAccount: '/reconnect-google-account',
};

const getStartedPath = pagePaths.getStarted;
const onboardingPath = pagePaths.onboarding;
const dashboardPath = pagePaths.dashboard;
const settingsPath = pagePaths.settings;
const reportsPath = pagePaths.reports;
const GOOGLE_ADS_OVERVIEW_URL = 'https://ads.google.com/aw/overview';
const YOUTUBE_CHANNEL_BASE_URL = 'https://www.youtube.com/channel/';
const GOOGLE_BUSINESS_PROFILE_CREATE_URL = 'https://business.google.com/create';
const GOOGLE_TAG_MANAGER_CREATE_ACCOUNT_URL =
	'https://tagmanager.google.com/#/admin/accounts/create';
const GOOGLE_TAG_MANAGER_ACCOUNT_BASE_URL =
	'https://tagmanager.google.com/#/accounts/';
const GOOGLE_TAG_MANAGER_CONTAINER_BASE_URL =
	'https://tagmanager.google.com/#/container/';
const GOOGLE_TAG_MANAGER_HELP_URL = 'https://support.google.com/tagmanager';

/**
 * Gets the path to the campaign editing page with given query parameters.
 *
 * @param {string} programId The ID of the campaign to be edited.
 * @param {string} [initialStep] The initial step when entering the campaign editing page.
 * @return {string} The path to the campaign editing page with specified query parameters.
 */
export const getEditCampaignUrl = ( programId, initialStep ) => {
	return getNewPath(
		{ subpath: subpaths.editCampaign, programId, step: initialStep },
		dashboardPath
	);
};

export const getCreateCampaignUrl = () => {
	return getNewPath(
		{ subpath: subpaths.createCampaign },
		dashboardPath,
		null
	);
};

export const getGetStartedUrl = () => {
	return getNewPath( null, getStartedPath, null );
};

export const getOnboardingUrl = () => {
	return getNewPath( null, onboardingPath, null );
};

export const getSetupAdsUrl = () => {
	return getNewPath( null, pagePaths.adsOnboarding, null );
};

export const getDashboardUrl = ( query = null ) => {
	return getNewPath( query, dashboardPath, null );
};

/**
 * Return the Google Ads overview URL.
 *
 * @return {string} Google Ads overview URL.
 */
export const getGoogleAdsOverviewUrl = () => {
	return GOOGLE_ADS_OVERVIEW_URL;
};

/**
 * Build the public YouTube channel URL for a connected channel.
 *
 * @param {{ id?: string|null }} [channel] Connected YouTube channel data.
 * @return {string} YouTube channel URL.
 */
export const getYouTubeChannelUrl = ( channel ) => {
	if ( ! channel?.id ) {
		return YOUTUBE_CHANNEL_BASE_URL;
	}

	return `${ YOUTUBE_CHANNEL_BASE_URL }${ channel.id }`;
};

/**
 * The URL merchants use to create a new Google Business Profile or location, since creation is
 * only possible through Google's own UI.
 *
 * @return {string} Google Business Profile's own creation URL.
 */
export const getGoogleBusinessProfileCreateUrl = () => {
	return GOOGLE_BUSINESS_PROFILE_CREATE_URL;
};

/**
 * The URL merchants use to create a new Google Tag Manager account, since the GTM API has no
 * account-creation endpoint.
 *
 * @return {string} Google Tag Manager's own account-creation URL.
 */
export const getGoogleTagManagerCreateAccountUrl = () => {
	return GOOGLE_TAG_MANAGER_CREATE_ACCOUNT_URL;
};

/**
 * Build the URL to open a Google Tag Manager account, given its ID.
 *
 * @param {string} accountId The account's ID.
 * @return {string} The account's Google Tag Manager URL.
 */
export const getGoogleTagManagerAccountUrl = ( accountId ) => {
	return `${ GOOGLE_TAG_MANAGER_ACCOUNT_BASE_URL }${ accountId }`;
};

/**
 * Build the URL to open a Google Tag Manager container, given its account and container IDs.
 *
 * @param {string} accountId The ID of the account the container belongs to.
 * @param {string} containerId The container's ID (not its `GTM-XXXXXXX` public ID).
 * @return {string} The container's Google Tag Manager URL.
 */
export const getGoogleTagManagerContainerUrl = ( accountId, containerId ) => {
	return `${ GOOGLE_TAG_MANAGER_CONTAINER_BASE_URL }accounts/${ accountId }/containers/${ containerId }`;
};

/**
 * Wraps a destination URL in Google's own account-selection redirect, so the link resolves
 * under a specific Google account rather than whichever one is currently active in the browser.
 *
 * @param {string} [destinationUrl] The URL to continue to once an account is resolved.
 * @param {string} [email] The Google account email to resolve to. Returns `destinationUrl`
 *   unwrapped when omitted.
 * @return {string|undefined} The wrapped, account-aware URL, or `destinationUrl` unwrapped when
 *   either it or `email` is falsy.
 */
export const getAccountAwareUrl = ( destinationUrl, email ) => {
	if ( ! destinationUrl || ! email ) {
		return destinationUrl;
	}

	return addQueryArgs( 'https://accounts.google.com/accountchooser', {
		continue: destinationUrl,
		Email: email,
	} );
};

/**
 * The URL to Google Tag Manager's own Help Center, linked from the connection-failed notice's
 * "Get help" action.
 *
 * @return {string} Google Tag Manager's Help Center URL.
 */
export const getGoogleTagManagerHelpUrl = () => {
	return GOOGLE_TAG_MANAGER_HELP_URL;
};

/**
 * Return product feed URL with query parameters.
 *
 * @param {Object} [query=null] object of params to be updated.
 * @return {string} Product feed URL with specified query parameters.
 */
export const getProductFeedUrl = ( query = null ) => {
	return getNewPath( query, pagePaths.productFeed, null );
};

/**
 * Return the Settings URL with optional query parameters.
 *
 * @param {Object|null} [query=null] Query parameters to include.
 * @return {string} Settings URL.
 */
export const getSettingsUrl = ( query = null ) => {
	return getNewPath( query, settingsPath, null );
};

/**
 * Returns the URL of the accounts settings page.
 *
 * @param {Object} [query] Extra query args to add to the URL.
 * @return {string} The URL of the accounts settings page.
 */
export const getAccountsSettingsUrl = ( query = {} ) => {
	return getNewPath(
		{ ...query, section: SETTINGS_SECTIONS.ACCOUNTS },
		settingsPath,
		null
	);
};

export const getWCTrackingSettingsUrl = () => {
	return addQueryArgs( 'admin.php', {
		page: 'wc-settings',
		tab: 'advanced',
		section: 'woocommerce_com',
	} );
};

/**
 * Returns the URL of the WooCommerce Scheduled Actions page, newest first.
 *
 * @param {string} search The text to filter the scheduled actions by.
 * @return {string} The URL of the Scheduled Actions page.
 */
export const getScheduledActionsUrl = ( search ) => {
	return addQueryArgs( 'admin.php', {
		page: 'wc-status',
		tab: 'action-scheduler',
		s: search,
		orderby: 'schedule',
		order: 'desc',
	} );
};

export const getShippingUrl = () => {
	return getNewPath( null, pagePaths.shipping, null );
};

export const getReportsUrl = ( query = null ) => {
	return getNewPath( query, reportsPath, null );
};

export const getEditStoreAddressUrl = () => {
	return getNewPath(
		{ subpath: subpaths.editStoreAddress },
		settingsPath,
		null
	);
};

/**
 * Returns the URL of the account re-connecting page.
 *
 * @param {string} code The `code` property of API response.
 * @return {string|undefined} The URL of the account re-connecting page. It returns undefined if the `code` doesn't match any available URLs.
 */
export const getReconnectAccountUrl = ( code ) => {
	let subpath;

	switch ( code ) {
		case API_RESPONSE_CODES.WPCOM_DISCONNECTED:
			subpath = subpaths.reconnectWPComAccount;
			break;
		case API_RESPONSE_CODES.GOOGLE_DISCONNECTED:
			subpath = subpaths.reconnectGoogleAccount;
			break;

		default:
			return;
	}

	return getNewPath( { subpath }, settingsPath, null );
};

/**
 * Returns the URL of the WooCommerce coupons index page.
 *
 * @return {string} The URL of the coupons index page.
 */
export const getWCCouponsUrl = () => {
	return addQueryArgs( 'edit.php', {
		post_type: 'shop_coupon',
	} );
};

/**
 * Appends referrer attribution query params (`referrer_type` and `referrer_id`) to a URL.
 *
 * @param {string} href Original destination URL.
 * @param {string} referrerType Type of referring item.
 * @param {string} referrerId Identifier of the specific referring item.
 *
 * @return {string} `href` with `referrer_type` and `referrer_id` query params appended.
 */
export const addReferrerParams = ( href, referrerType, referrerId ) => {
	return addQueryArgs( href, {
		referrer_type: referrerType,
		referrer_id: referrerId,
	} );
};

/**
 * Builds the outbound link to a property in Google Search Console itself (not this plugin's
 * own Reports page).
 *
 * @param {string} [siteUrl] The property's raw Sites API identifier. `undefined` when not yet known.
 * @return {string|null} The Google Search Console URL for that property, or `null` when `siteUrl` isn't set.
 */
export const getSearchConsolePropertyUrl = ( siteUrl ) => {
	if ( ! siteUrl ) {
		return null;
	}

	return `https://search.google.com/search-console?resource_id=${ encodeURIComponent(
		siteUrl
	) }`;
};

/**
 * Builds the outbound link to the Performance > Search results report for a property in Google
 * Search Console itself — the deeper link out of this plugin's own Organic search report.
 *
 * @param {string} [siteUrl] The property's raw Sites API identifier. `undefined` when not yet known.
 * @param {Object} [options] Optional report scoping.
 * @param {string} [options.breakdown] Dimension to break the report down by, e.g. `'query'`.
 * @param {number} [options.days] Number of days the report covers.
 * @param {string} [options.pageContains] Only include pages whose URL contains this text.
 * @return {string|null} The Google Search Console Performance report URL for that property, or `null` when `siteUrl` isn't set.
 */
export const getSearchConsolePerformanceReportUrl = (
	siteUrl,
	{ breakdown, days, pageContains } = {}
) => {
	if ( ! siteUrl ) {
		return null;
	}

	let url = `https://search.google.com/search-console/performance/search-analytics?resource_id=${ encodeURIComponent(
		siteUrl
	) }`;

	if ( breakdown ) {
		url += `&breakdown=${ encodeURIComponent( breakdown ) }`;
	}

	if ( days ) {
		url += `&num_of_days=${ days }`;
	}

	if ( pageContains ) {
		url += `&page=*${ encodeURIComponent( pageContains ) }`;
	}

	return url;
};

/**
 * Navigates the current page to the given URL.
 *
 * It's a thin wrapper to make the navigation mockable in tests, as `window.location`
 * can't be redefined in jsdom.
 *
 * @param {string} url The URL to navigate to.
 */
export const redirectTo = ( url ) => {
	window.location.href = url;
};
