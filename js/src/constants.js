// An inline script data only available for the admin pages of this extension.
export const glaData = window.glaData;

// An inline script data only available for the UI blocks that are added to the
// product editing page by this extension.
export const glaProductData = window.glaProductData;

// Inline script data for the Google Business Profile post-sharing controls.
export const glaBusinessProfileData = window.glaBusinessProfileData;

export const FREE_LISTINGS_PROGRAM_ID = 0;

// Products report related
export const REPORT_SOURCE_PARAM = 'report-source';
export const REPORT_SOURCE_PAID = 'paid';
export const REPORT_SOURCE_FREE = 'free';
export const REPORT_SOURCE_DEFAULT = REPORT_SOURCE_PAID;

// Programs report related
export const REPORT_PROGRAM_PARAM = 'programs';

export const MINUTE_IN_SECONDS = 60;
export const HOUR_IN_SECONDS = 60 * MINUTE_IN_SECONDS;
export const DAY_IN_SECONDS = 24 * HOUR_IN_SECONDS;
export const MONTH_IN_SECONDS = 30 * DAY_IN_SECONDS;

export const GUIDE_NAMES = {
	SUBMISSION_SUCCESS: 'submission-success',
	CAMPAIGN_CREATION_SUCCESS: 'campaign-creation-success',
};

/**
 * The one-time query arg added to a redirect URL after an Ads credit offer was applied.
 * Flows that end with a full page reload use it, since a notice created before the reload is lost.
 */
export const INCENTIVE_APPLIED_QUERY = { incentive: 'applied' };

export const LOCAL_STORAGE_KEYS = {
	CAN_ONBOARDING_SETUP_CES_PROMPT_OPEN:
		'gla-can-onboarding-setup-ces-prompt-open',
	RAISE_BUDGET_RECOMMENDATIONS_ACTIONED_CAMPAIGNS:
		'gla-raise-budget-recommendations-actioned-campaigns',
};

export const API_RESPONSE_CODES = {
	WPCOM_DISCONNECTED: 'JETPACK_DISCONNECTED',
	GOOGLE_DISCONNECTED: 'GOOGLE_DISCONNECTED',
};

// Settings page subtabs.
export const SETTINGS_SECTIONS = {
	GENERAL: 'general',
	ACCOUNTS: 'accounts',
};

export const SHIPPING_RATE_METHOD = {
	FLAT: 'flat',
	MANUAL: 'manual',
	AUTOMATIC: 'automatic',
};

export const SHIPPING_TIME_METHOD = {
	FLAT: 'flat',
	MANUAL: 'manual',
};

export const DEFAULT_SHIPPING_MIN_TIME = 1;
export const DEFAULT_SHIPPING_MAX_TIME = 5;

// Stepper key related
const campaignStepEntries = [
	[ 'CAMPAIGN', 'campaign' ],
	[ 'ASSET_GROUP', 'asset-group' ],
];

export const CAMPAIGN_STEP = Object.fromEntries( campaignStepEntries );

export const CAMPAIGN_STEP_NUMBER_MAP = campaignStepEntries.reduce(
	( acc, entry, index ) => {
		const no = ( index + 1 ).toString();
		acc[ entry[ 1 ] ] = no;
		return acc;
	},
	{}
);

// MC Issues Related
export const ISSUE_TYPE_PRODUCT = 'product';
export const ISSUE_TYPE_ACCOUNT = 'account';
// The only issue types accepted from the URL and used as a REST path segment.
export const ISSUE_TYPES = [ ISSUE_TYPE_ACCOUNT, ISSUE_TYPE_PRODUCT ];
export const REQUEST_REVIEW = 'request-review';
export const ISSUE_TABLE_PER_PAGE = 5;

// Account status related
export const GOOGLE_ADS_ACCOUNT_STATUS = {
	CONNECTED: 'connected',
	DISCONNECTED: 'disconnected',
	INCOMPLETE: 'incomplete',
};

export const GOOGLE_MC_ACCOUNT_STATUS = {
	CONNECTED: 'connected',
	DISCONNECTED: 'disconnected',
	INCOMPLETE: 'incomplete',
};

export const GOOGLE_ADS_BILLING_STATUS = {
	UNKNOWN: 'unknown',
	PENDING: 'pending',
	APPROVED: 'approved',
	CANCELLED: 'cancelled',
};

export const YOUTUBE_ACCOUNT_STATUS = {
	CONNECTED: 'connected',
	DISCONNECTED: 'disconnected',
	INCOMPLETE: 'incomplete',
};

export const GOOGLE_TAG_MANAGER_ACCOUNT_STATUS = {
	CONNECTED: 'connected',
	DISCONNECTED: 'disconnected',
	INCOMPLETE: 'incomplete',
};

/**
 * Query arg and value the connect server adds to the return URL once the shared Google
 * connection's OAuth flow succeeds.
 */
export const GOOGLE_CONNECTION_OAUTH_PARAM = 'google-mc';
export const GOOGLE_CONNECTION_OAUTH_CONNECTED = 'connected';

/**
 * Query arg the backend tags an OAuth return URL with to identify which service's connect flow
 * a return belongs to (see `TagManager\AccountController::get_connect_callback()`). Needed
 * because the shared Google connection's own return marker (`google-mc=connected`) is produced
 * by every service riding that connection — Merchant Center included — and can't say which one
 * triggered a given return. One shared param + a value per service, rather than a one-off query
 * arg per service, so new services reuse it instead of adding another.
 */
export const GOOGLE_SERVICE_OAUTH_PARAM = 'google-service';

/**
 * Query arg naming the account card to scroll into view on Settings > Accounts, matched against
 * `FocusableAccountCard`'s `id`. Removed from the URL once handled.
 */
export const FOCUS_ACCOUNT_CARD_PARAM = 'focus-account-card';

/**
 * Query arg that opens the MPN migration confirmation dialog on the Google for WooCommerce
 * pages when set to `confirm`. Removed from the URL once handled.
 */
export const MPN_MIGRATION_PARAM = 'mpn-migration';

/**
 * The `MPN_MIGRATION_PARAM` value that opens the MPN migration confirmation dialog.
 */
export const MPN_MIGRATION_CONFIRM = 'confirm';

export const GOOGLE_SERVICE = {
	TAG_MANAGER: 'tag-manager',
	SEARCH_CONSOLE: 'search-console',
	BUSINESS_PROFILE: 'business-profile',
};

export const GOOGLE_SEARCH_CONSOLE_ACCOUNT_STATUS = {
	CONNECTED: 'connected',
	DISCONNECTED: 'disconnected',
	INCOMPLETE: 'incomplete',
	ACTION_NEEDED: 'action-needed',
	RECONNECT: 'reconnect',
	CONNECTION_FAILED: 'connection-failed',
	// A transient 5xx/network failure checking status; deliberately not persisted as a real
	// state backend-side, so it can resolve on its own on the next check.
	TRANSIENT_ERROR: 'transient-error',
};

export const GOOGLE_BUSINESS_PROFILE_ACCOUNT_STATUS = {
	CONNECTED: 'connected',
	DISCONNECTED: 'disconnected',
};

// Attribute Mapping
export const CATEGORY_CONDITION_SELECT_TYPES = {
	ALL: 'ALL',
	EXCEPT: 'EXCEPT',
	ONLY: 'ONLY',
};

export const CATEGORIES_TO_SHOW_IN_TOOLTIP = 5;

// Campaign related
export const CAMPAIGN_TYPE_PMAX = 'performance_max';

// Assets of Performance Max Campaign related
export const ASSET_KEY = {
	BUSINESS_NAME: 'business_name',
	MARKETING_IMAGE: 'marketing_image',
	SQUARE_MARKETING_IMAGE: 'square_marketing_image',
	PORTRAIT_MARKETING_IMAGE: 'portrait_marketing_image',
	LOGO: 'logo',
	HEADLINE: 'headline',
	LONG_HEADLINE: 'long_headline',
	DESCRIPTION: 'description',
	CALL_TO_ACTION_SELECTION: 'call_to_action_selection',
	YOUTUBE_VIDEO: 'youtube_video',
};

export const ASSET_GROUP_KEY = {
	FINAL_URL: 'final_url',
	DISPLAY_URL_PATH: 'display_url_path',
};

export const ASSET_FORM_KEY = {
	...ASSET_KEY,
	...ASSET_GROUP_KEY,
};

export const APP_RATINGS_BANNER_CONTEXT = 'app_ratings_banner';

export const PRICE_BENCHMARK_CHART_COLORS = {
	LOWER: '#42b1af',
	SIMILAR: '#6d89d3',
	HIGHER: '#caa76f',
	UNKNOWN: '#e0e0e0',
};

// @wordpress/preferences namespace
export const PREFERENCES_STORE_NAMESPACE =
	'woocommerce/google-listings-and-ads';

export const CAMPAIGN_BUDGET = 'CAMPAIGN_BUDGET';
export const MARGINAL_ROI_CAMPAIGN_BUDGET = 'MARGINAL_ROI_CAMPAIGN_BUDGET';
export const PMAX_IMPROVE_PERFORMANCE_MAX_AD_STRENGTH =
	'IMPROVE_PERFORMANCE_MAX_AD_STRENGTH';

export const GEN_AI_ASSET_TYPES = {
	TEXT: 'text',
	MEDIA: 'media',
};

export const EU_POLITICAL_ADVERTISING_DECLARATION_REQUIRED_ERROR_CODE =
	'eu_political_advertising_declaration_required';

// Notification hooks
export const GLA_NOTIFICATION_DISMISSED =
	'gla_notifications_system_notification_dismissed';
export const GLA_NOTIFICATIONS_COUNT_CHANGED =
	'gla_notifications_system_notifications_count_changed';
