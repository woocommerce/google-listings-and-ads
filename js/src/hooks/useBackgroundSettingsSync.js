/**
 * External dependencies
 */
import { useCallback } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { useAppDispatch } from '~/data';
import { handleApiError } from '~/utils/handleError';

/**
 * The most recent sync, shared by every caller.
 *
 * Each sync sends the whole shipping configuration and Google Merchant Center
 * replaces what it holds, so a new sync waits for the previous one. Otherwise a
 * slow earlier sync could finish last and send older settings.
 *
 * @type {Promise<void>}
 */
let lastSync = Promise.resolve();

/**
 * Returns a function that syncs the settings to Google Merchant Center without
 * making the caller wait for it.
 *
 * A sync calls Google once for every shipping region and once more for the
 * shipping settings, so it can take several seconds. Callers start it and move
 * on. A failed sync shows an error notice with the given message.
 *
 * @return {(errorMessage: string) => Promise<void>} Starts a sync. The promise resolves when that sync ends, whether it succeeded or failed.
 */
const useBackgroundSettingsSync = () => {
	const { syncSettings } = useAppDispatch();

	return useCallback(
		( errorMessage ) => {
			lastSync = lastSync
				.then( () => syncSettings() )
				.catch( ( error ) => handleApiError( error, errorMessage ) );

			return lastSync;
		},
		[ syncSettings ]
	);
};

export default useBackgroundSettingsSync;
