/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { useCallback } from '@wordpress/element';
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { NOTICES_STORE_KEY } from '~/data/constants';
import { handleApiError } from '~/utils/handleError';
import queueSettingsSync from '~/utils/queueSettingsSync';

/**
 * The id of the error notice for a failed background sync. A new failure
 * replaces the notice instead of adding another one.
 */
const SYNC_ERROR_NOTICE_ID = 'gla-background-settings-sync-error';

/**
 * Returns a function that syncs the settings to Google Merchant Center without
 * making the caller wait for it.
 *
 * A sync calls Google once for every shipping region and once more for the
 * shipping settings, so it can take several seconds. Callers start it and move
 * on. The sync waits in the shared queue for any sync started before it.
 *
 * A failed sync shows an error notice with the given message and a Retry
 * button. The notice stays until the merchant clicks Retry or dismisses it,
 * because the page may offer no other way to sync again. Retry runs only the
 * sync again, so the change that needed the sync is not repeated.
 *
 * @return {(errorMessage: string) => Promise<void>} Starts a sync. The promise resolves when that sync ends, whether it succeeded or failed.
 */
const useBackgroundSettingsSync = () => {
	return useCallback( ( errorMessage ) => {
		const startSync = () =>
			queueSettingsSync().catch( ( error ) => {
				const handleClick = () => {
					dispatch( NOTICES_STORE_KEY ).removeNotice(
						SYNC_ERROR_NOTICE_ID
					);
					startSync();
				};

				handleApiError( error, errorMessage, undefined, {
					id: SYNC_ERROR_NOTICE_ID,
					explicitDismiss: true,
					actions: [
						{
							label: __( 'Retry', 'google-listings-and-ads' ),
							onClick: handleClick,
						},
					],
				} );
			} );

		return startSync();
	}, [] );
};

export default useBackgroundSettingsSync;
