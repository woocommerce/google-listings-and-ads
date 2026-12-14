/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import useBackgroundSettingsSync from './useBackgroundSettingsSync';
import { handleApiError } from '~/utils/handleError';
import queueSettingsSync from '~/utils/queueSettingsSync';

jest.mock( '@wordpress/data', () => ( {
	dispatch: jest.fn(),
} ) );
jest.mock( '~/utils/queueSettingsSync', () => jest.fn() );
jest.mock( '~/utils/handleError', () => ( {
	handleApiError: jest.fn(),
} ) );

describe( 'useBackgroundSettingsSync', () => {
	let removeNotice;

	beforeEach( () => {
		jest.clearAllMocks();
		queueSettingsSync.mockReset().mockResolvedValue();
		removeNotice = jest.fn();
		dispatch.mockReturnValue( { removeNotice } );
	} );

	it( 'starts a sync and resolves when it ends', async () => {
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		await result.current( 'error' );

		expect( queueSettingsSync ).toHaveBeenCalledTimes( 1 );
		expect( handleApiError ).not.toHaveBeenCalled();
	} );

	it( 'shows the given message with a Retry action when the sync fails, and still resolves', async () => {
		const error = new Error( 'sync failed' );
		queueSettingsSync.mockRejectedValue( error );
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		await result.current( 'Sync failed.' );

		expect( handleApiError ).toHaveBeenCalledWith(
			error,
			'Sync failed.',
			undefined,
			expect.objectContaining( {
				id: expect.any( String ),
				explicitDismiss: true,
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
		queueSettingsSync.mockRejectedValueOnce( new Error( 'sync failed' ) );
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		await result.current( 'Sync failed.' );

		const { id, actions } = handleApiError.mock.calls[ 0 ][ 3 ];
		actions[ 0 ].onClick();

		expect( removeNotice ).toHaveBeenCalledWith( id );
		await new Promise( process.nextTick );
		expect( queueSettingsSync ).toHaveBeenCalledTimes( 2 );
		expect( handleApiError ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'shows the notice again when the retried sync fails', async () => {
		const error = new Error( 'sync failed' );
		queueSettingsSync
			.mockRejectedValueOnce( error )
			.mockRejectedValueOnce( error );
		const { result } = renderHook( () => useBackgroundSettingsSync() );

		await result.current( 'Sync failed.' );

		const { id, actions } = handleApiError.mock.calls[ 0 ][ 3 ];
		actions[ 0 ].onClick();
		await new Promise( process.nextTick );

		expect( queueSettingsSync ).toHaveBeenCalledTimes( 2 );
		expect( handleApiError ).toHaveBeenCalledTimes( 2 );
		expect( handleApiError.mock.calls[ 1 ][ 3 ].id ).toBe( id );
	} );
} );
