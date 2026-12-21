/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { useAppDispatch } from '~/data';

jest.mock( '@wordpress/api-fetch', () => {
	const impl = jest.fn().mockName( '@wordpress/api-fetch' );
	impl.use = jest.fn().mockName( 'apiFetch.use' );
	return impl;
} );

describe( 'syncSettings', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'returns the response of the sync, so that the caller can tell whether anything was sent', async () => {
		const response = { status: 'success', shipping_synced: false };
		apiFetch.mockResolvedValue( response );

		const { result } = renderHook( () => useAppDispatch() );

		await expect( result.current.syncSettings() ).resolves.toEqual(
			response
		);
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wc/gla/mc/settings/sync',
			method: 'POST',
		} );
	} );

	it( 'throws when the request fails', async () => {
		const error = new Error( 'The sync failed.' );
		apiFetch.mockRejectedValue( error );

		const { result } = renderHook( () => useAppDispatch() );

		await expect( result.current.syncSettings() ).rejects.toBe( error );
	} );
} );
