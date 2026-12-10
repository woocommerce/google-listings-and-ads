/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import useBackgroundSettingsSync from './useBackgroundSettingsSync';
import { useAppDispatch } from '~/data';
import { handleApiError } from '~/utils/handleError';

jest.mock( '~/data', () => ( {
	useAppDispatch: jest.fn(),
} ) );
jest.mock( '~/utils/handleError', () => ( {
	handleApiError: jest.fn(),
} ) );

describe( 'useBackgroundSettingsSync', () => {
	let syncSettings;

	beforeEach( () => {
		jest.clearAllMocks();
		syncSettings = jest.fn().mockResolvedValue();
		useAppDispatch.mockReturnValue( { syncSettings } );
	} );

	it( 'starts a sync and resolves when it ends', async () => {
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		await result.current( 'error' );

		expect( syncSettings ).toHaveBeenCalledTimes( 1 );
		expect( handleApiError ).not.toHaveBeenCalled();
	} );

	it( 'shows the given message when the sync fails, and still resolves', async () => {
		const error = new Error( 'sync failed' );
		syncSettings.mockRejectedValue( error );
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		await result.current( 'Sync failed.' );

		expect( handleApiError ).toHaveBeenCalledWith( error, 'Sync failed.' );
	} );

	it( 'starts a new sync only after the previous one ends', async () => {
		let resolveFirst;
		syncSettings.mockReturnValueOnce(
			new Promise( ( resolve ) => {
				resolveFirst = resolve;
			} )
		);
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		result.current( 'error' );
		const second = result.current( 'error' );

		// Let the queue start the first sync.
		await Promise.resolve();
		await Promise.resolve();
		expect( syncSettings ).toHaveBeenCalledTimes( 1 );

		resolveFirst();
		await second;

		expect( syncSettings ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'runs the next sync after a failed one', async () => {
		syncSettings.mockRejectedValueOnce( new Error( 'sync failed' ) );
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		result.current( 'error' );
		await result.current( 'error' );

		expect( syncSettings ).toHaveBeenCalledTimes( 2 );
		expect( handleApiError ).toHaveBeenCalledTimes( 1 );
	} );
} );
