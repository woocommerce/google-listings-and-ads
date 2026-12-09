/**
 * Internal dependencies
 */
import { glaBusinessProfileData } from '~/constants';

/**
 * The longest text Google Business Profile accepts, in characters, as set on the server.
 */
export const SUMMARY_MAX_LENGTH =
	glaBusinessProfileData.businessProfileSummaryMaxLength;

/**
 * Post REST field reporting whether the post has been shared, and its link once Google provides one.
 */
export const SHARE_STATUS_FIELD = 'gla_gbp_share_status';

/**
 * Post REST field holding the outcome of the post's last send to Google, and the message to show
 * the merchant for an outcome that needs their attention.
 */
export const SYNC_OUTCOME_FIELD = 'gla_gbp_sync_outcome';

/**
 * The sync outcome of a send that's scheduled but hasn't run yet.
 */
export const SYNC_OUTCOME_QUEUED = 'queued';

/**
 * The sync outcome of a removal from Google that's scheduled but hasn't run yet.
 */
export const SYNC_OUTCOME_UNSHARE_QUEUED = 'unshare-queued';

/**
 * Key the editors send a post ID under in a Heartbeat request, and read the post's send status
 * from in the response.
 */
export const HEARTBEAT_SYNC_STATUS_KEY = 'gla_gbp_sync_status';

/**
 * Why checking a shared post on Google failed: the Google account needs reconnecting.
 */
export const CHECK_FAILURE_RECONNECT = 'reconnect';

/**
 * Why checking a shared post on Google failed: any other failure.
 */
export const CHECK_FAILURE_ERROR = 'error';

/**
 * Preference holding the IDs of the sync outcomes whose notice the user dismissed. Each outcome
 * gets a new ID, so a later attempt's notice shows again.
 */
export const DISMISSED_SYNC_NOTICES_KEY =
	'gla_business_profile_dismissed_sync_notices';

/**
 * How many dismissed outcome IDs the preference keeps, so it doesn't grow without limit. The list
 * is shared by all posts and the oldest dismissal is dropped first, so after this many later
 * dismissals, on any post, a notice dismissed earlier can show again. That's acceptable: the
 * notice is still accurate, and the user can dismiss it again.
 */
export const DISMISSED_SYNC_NOTICES_LIMIT = 50;
