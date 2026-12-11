/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import useBackgroundSettingsSync from './useBackgroundSettingsSync';
import { useAppDispatch } from '~/data';
import { handleApiError } from '~/utils/handleError';

jest.mock( '@wordpress/data', () => ( {
	dispatch: jest.fn(),
} ) );
jest.mock( '~/data', () => ( {
	useAppDispatch: jest.fn(),
} ) );
jest.mock( '~/utils/handleError', () => ( {
	handleApiError: jest.fn(),
} ) );

describe( 'useBackgroundSettingsSync', () => {
	let syncSettings;
	let removeNotice;

	beforeEach( () => {
		jest.clearAllMocks();
		syncSettings = jest.fn().mockResolvedValue();
		removeNotice = jest.fn();
		useAppDispatch.mockReturnValue( { syncSettings } );
		dispatch.mockReturnValue( { removeNotice } );
	} );

	it( 'starts a sync and resolves when it ends', async () => {
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		await result.current( 'error' );

		expect( syncSettings ).toHaveBeenCalledTimes( 1 );
		expect( handleApiError ).not.toHaveBeenCalled();
	} );

	it( 'shows the given message with a Retry action when the sync fails, and still resolves', async () => {
		const error = new Error( 'sync failed' );
		syncSettings.mockRejectedValue( error );
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		await result.current( 'Sync failed.' );

		expect( handleApiError ).toHaveBeenCalledWith(
			error,
			'Sync failed.',
			undefined,
			expect.objectContaining( {
				id: expect.any( String ),
				actions: [
					expect.objectContaining( {
						label: 'Retry',
						onClick: expect.any( Function ),
					} ),
				],
			} )
		);
	} );

	it( 'runs only the sync again when Retry is clicked', async () => {
		syncSettings.mockRejectedValueOnce( new Error( 'sync failed' ) );
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		await result.current( 'Sync failed.' );

		const { id, actions } = handleApiError.mock.calls[ 0 ][ 3 ];
		actions[ 0 ].onClick();

		expect( removeNotice ).toHaveBeenCalledWith( id );
		await new Promise( process.nextTick );
		expect( syncSettings ).toHaveBeenCalledTimes( 2 );
		expect( handleApiError ).toHaveBeenCalledTimes( 1 );
	} );
} );
