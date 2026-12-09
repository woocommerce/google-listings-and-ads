/**
 * External dependencies
 */
import { useCallback } from '@wordpress/element';

/**
 * Internal dependencies
 */
import useAppSelectDispatch from '~/hooks/useAppSelectDispatch';
import useApiFetchCallback from '~/hooks/useApiFetchCallback';
import { API_NAMESPACE } from '~/data/constants';

const selectorName = 'getMpnMigrationStatus';

const useMPNMigrationStatus = () => {
	const { data, hasFinishedResolution, invalidateResolution } =
		useAppSelectDispatch( selectorName );

	const [ startMigrationApiCall, { loading } ] = useApiFetchCallback( {
		path: `${ API_NAMESPACE }/mpn-migration`,
		method: 'POST',
	} );

	const isLoading = loading || ! hasFinishedResolution;

	const startMigration = useCallback( async () => {
		await startMigrationApiCall();
		invalidateResolution();
	}, [ startMigrationApiCall, invalidateResolution ] );

	return [ data, isLoading, startMigration ];
};

export default useMPNMigrationStatus;
