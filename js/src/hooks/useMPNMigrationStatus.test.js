/**
 * External dependencies
 */
import { renderHook, act, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import useMPNMigrationStatus from './useMPNMigrationStatus';

jest.mock( '@wordpress/api-fetch', () => {
	const impl = jest.fn().mockName( 'apiFetch' );
	impl.use = jest.fn().mockName( 'apiFetch.use' );
	return impl;
} );

describe( 'useMPNMigrationStatus', () => {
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
} );
