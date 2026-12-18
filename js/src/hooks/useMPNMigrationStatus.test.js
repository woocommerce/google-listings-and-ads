/**
 * External dependencies
 */
import { renderHook, act, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { STORE_KEY } from '~/data/constants';
import useMPNMigrationStatus from './useMPNMigrationStatus';

jest.mock( '@wordpress/api-fetch', () => {
	const impl = jest.fn().mockName( 'apiFetch' );
	impl.use = jest.fn().mockName( 'apiFetch.use' );
	return impl;
} );

describe( 'useMPNMigrationStatus', () => {
	beforeEach( () => {
		// Each test reads the status from its own mocked response.
		dispatch( STORE_KEY ).invalidateResolutionForStoreSelector(
			'getMpnMigrationStatus'
		);
	} );

	it( 'reads the status, and reads it again after starting the migration', async () => {
		let status = 'ready';
		apiFetch.mockImplementation( ( { method } ) => {
			if ( method === 'POST' ) {
				status = 'started';
				const response = { json: () => Promise.resolve( {} ) };
				response.clone = () => response;
				return Promise.resolve( response );
			}
			return Promise.resolve( { status } );
		} );

		const { result } = renderHook( () => useMPNMigrationStatus() );

		// Loading until the first read has finished.
		expect( result.current[ 1 ] ).toBe( true );

		await waitFor( () => expect( result.current[ 0 ] ).toBe( 'ready' ) );
		expect( result.current[ 1 ] ).toBe( false );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { path: '/wc/gla/mpn-migration' } )
		);

		await act( () => result.current[ 2 ]() );

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: '/wc/gla/mpn-migration',
				method: 'POST',
			} )
		);
		await waitFor( () => expect( result.current[ 0 ] ).toBe( 'started' ) );
	} );

	it( 'rejects with the response body and keeps the status when the migration cannot be scheduled', async () => {
		const body = {
			status: 'error',
			message: 'The MPN copy can not be scheduled.',
		};
		apiFetch.mockImplementation( ( { method } ) => {
			if ( method === 'POST' ) {
				// apiFetch rejects with the response for a 400.
				const response = {
					status: 400,
					json: () => Promise.resolve( body ),
				};
				response.clone = () => response;
				return Promise.reject( response );
			}
			return Promise.resolve( { status: 'ready' } );
		} );

		const { result } = renderHook( () => useMPNMigrationStatus() );
		await waitFor( () => expect( result.current[ 0 ] ).toBe( 'ready' ) );
		const readCount = apiFetch.mock.calls.filter(
			( [ { method } ] ) => method !== 'POST'
		).length;

		await act( async () => {
			await expect( result.current[ 2 ]() ).rejects.toEqual( body );
		} );

		expect( result.current[ 0 ] ).toBe( 'ready' );
		expect( result.current[ 1 ] ).toBe( false );
		expect(
			apiFetch.mock.calls.filter(
				( [ { method } ] ) => method !== 'POST'
			)
		).toHaveLength( readCount );
	} );
} );
