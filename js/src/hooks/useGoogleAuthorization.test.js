/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import useApiFetchCallback from '~/hooks/useApiFetchCallback';
import useGoogleAuthorization from './useGoogleAuthorization';

jest.mock( '~/hooks/useApiFetchCallback' );

describe( 'useGoogleAuthorization', () => {
	beforeEach( () => {
		useApiFetchCallback.mockReturnValue( [ jest.fn(), {} ] );
	} );

	afterEach( () => {
		jest.clearAllMocks();
	} );

	it( 'requests the Google OAuth URL with POST', () => {
		renderHook( () => useGoogleAuthorization( 'setup-mc' ) );

		const [ options ] = useApiFetchCallback.mock.calls[ 0 ];
		expect( options.method ).toBe( 'POST' );
		expect( options.path ).toContain( '/wc/gla/google/connect' );
		expect( options.path ).toContain( 'next_page_name=setup-mc' );
	} );

	it( 'passes the login hint as a query arg', () => {
		renderHook( () =>
			useGoogleAuthorization( 'reconnect', 'merchant@example.com' )
		);

		const [ options ] = useApiFetchCallback.mock.calls[ 0 ];
		expect( options.method ).toBe( 'POST' );
		expect( options.path ).toContain( 'next_page_name=reconnect' );
		expect( options.path ).toContain( 'login_hint=merchant%40example.com' );
	} );
} );
