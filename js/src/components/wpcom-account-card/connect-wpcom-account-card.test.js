/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import ConnectWPComAccountCard from './connect-wpcom-account-card';
import useApiFetchCallback from '~/hooks/useApiFetchCallback';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';

jest.mock( '~/hooks/useApiFetchCallback' );
jest.mock( '~/hooks/useDispatchCoreNotices' );

describe( 'ConnectWPComAccountCard', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		useApiFetchCallback.mockReturnValue( [
			jest.fn().mockName( 'fetchJetpackConnect' ),
			{ loading: false, data: undefined },
		] );
		useDispatchCoreNotices.mockReturnValue( {
			createNotice: jest.fn().mockName( 'createNotice' ),
		} );
	} );

	it( 'requests the WordPress.com connect URL with POST', () => {
		render( <ConnectWPComAccountCard /> );

		const [ options ] = useApiFetchCallback.mock.calls[ 0 ];
		expect( options.method ).toBe( 'POST' );
		expect( options.path ).toContain( '/wc/gla/jetpack/connect' );
		expect( options.path ).toContain( 'next_page_name=' );
	} );
} );
