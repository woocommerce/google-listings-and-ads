/**
 * External dependencies
 */
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { STORE_KEY } from '~/data/constants';

/**
 * The end of the most recent settings sync, shared by every caller.
 *
 * It never rejects, so a failed sync does not stop the next one.
 *
 * @type {Promise<void>}
 */
let lastSync = Promise.resolve();

/**
 * Syncs the settings to Google Merchant Center after every sync started
 * before it has ended.
 *
 * Each sync sends the whole shipping configuration and Google Merchant Center
 * replaces what it holds. If two syncs ran at the same time, a slow earlier
 * sync could finish last and send older settings. Every settings sync should
 * go through this function instead of calling the `syncSettings` action.
 *
 * @return {Promise<Object>} Resolves with the response of this sync when it succeeds, and rejects with its error when it fails.
 */
const queueSettingsSync = () => {
	const run = lastSync.then( () => dispatch( STORE_KEY ).syncSettings() );

	lastSync = run.catch( () => {} );

	return run;
};

export default queueSettingsSync;
