/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { glaData } from '~/constants';
import useGoogleMCAccount from '~/hooks/useGoogleMCAccount';
import ChannelVisibility from './google-ads-promo';

jest.mock( '~/constants', () => ( {
	glaData: { initialWpData: { mcId: 123 }, channelVisibility: {} },
} ) );
jest.mock( '~/hooks/useGoogleMCAccount', () => jest.fn() );
jest.mock( '~/hooks/usePreference', () => () => false );
jest.mock( '~/utils/tracks', () => ( { recordGlaEvent: jest.fn() } ) );
jest.mock( './channel-visibility-settings', () => () => 'Settings' );
jest.mock( './promo-cta', () => () => 'Connect' );
jest.mock( './get-started-cta', () => () => null );
jest.mock( '~/components/app-spinner', () => () => 'Loading' );

describe( 'Channel visibility connection checks', () => {
	const account = {
		googleMCAccount: { id: 123 },
		hasGoogleMCConnection: true,
		hasFinishedResolution: true,
	};

	beforeEach( () => {
		window.sessionStorage.clear();
		glaData.channelVisibility.connection_key = 'first';
		useGoogleMCAccount.mockReset().mockReturnValue( account );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
		window.sessionStorage.clear();
	} );

	it( 'skips the resolver on a second product without extending the TTL', () => {
		const now = jest.spyOn( Date, 'now' ).mockReturnValue( 1000 );
		render( <ChannelVisibility /> ).unmount();
		now.mockReturnValue( 60000 );
		const second = render( <ChannelVisibility /> );
		expect( screen.getByText( 'Settings' ) ).toBeInTheDocument();
		expect( useGoogleMCAccount ).toHaveBeenCalledTimes( 1 );
		second.unmount();

		now.mockReturnValue( 61000 );
		render( <ChannelVisibility /> );
		expect( useGoogleMCAccount ).toHaveBeenCalledTimes( 2 );
	} );

	it.each( [ null, 'changed' ] )(
		'checks again when the scope becomes %s',
		( key ) => {
			render( <ChannelVisibility /> ).unmount();
			glaData.channelVisibility.connection_key = key;
			useGoogleMCAccount.mockReturnValue( {
				...account,
				hasGoogleMCConnection: false,
			} );
			render( <ChannelVisibility /> );
			expect( screen.getByText( 'Connect' ) ).toBeInTheDocument();
		}
	);

	it.each( [
		{ hasFinishedResolution: false },
		{ hasGoogleMCConnection: false },
		{ googleMCAccount: { id: 456 } },
	] )( 'does not cache an unconfirmed connection: %j', ( result ) => {
		useGoogleMCAccount.mockReturnValue( { ...account, ...result } );
		render( <ChannelVisibility /> ).unmount();
		render( <ChannelVisibility /> );
		expect( useGoogleMCAccount ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'still works when storage is disabled', () => {
		jest.spyOn( window, 'sessionStorage', 'get' ).mockImplementation(
			() => {
				throw new Error( 'Storage unavailable' );
			}
		);
		render( <ChannelVisibility /> );
		expect( screen.getByText( 'Settings' ) ).toBeInTheDocument();
	} );
} );
