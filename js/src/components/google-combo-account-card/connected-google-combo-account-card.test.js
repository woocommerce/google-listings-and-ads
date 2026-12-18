/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import ConnectedGoogleComboAccountCard from './connected-google-combo-account-card';
import useGoogleMCAccount from '~/hooks/useGoogleMCAccount';
import useExistingGoogleMCAccounts from '~/hooks/useExistingGoogleMCAccounts';
import useCreateMCAccount from '~/hooks/useCreateMCAccount';
import useGoogleAdsAccount from '~/hooks/useGoogleAdsAccount';
import useExistingGoogleAdsAccounts from '~/hooks/useExistingGoogleAdsAccounts';
import useGoogleAdsAccountStatus from '~/hooks/useGoogleAdsAccountStatus';
import useUpsertAdsAccount from '~/hooks/useUpsertAdsAccount';

// `useAutoCreateAdsMCAccounts` is deliberately not mocked, as these tests rely on when it
// determines whether to create accounts.
jest.mock( '~/hooks/useGoogleMCAccount' );
jest.mock( '~/hooks/useExistingGoogleMCAccounts' );
jest.mock( '~/hooks/useCreateMCAccount' );
jest.mock( '~/hooks/useGoogleAdsAccount' );
jest.mock( '~/hooks/useExistingGoogleAdsAccounts' );
jest.mock( '~/hooks/useGoogleAdsAccountStatus' );
jest.mock( '~/hooks/useUpsertAdsAccount' );

jest.mock( './account-details', () => () => null );
jest.mock( './connected-ads-account-detail', () => () => null );
jest.mock( './connect-ads', () => () => <div>ConnectAds</div> );
jest.mock( '~/components/contact-information', () => ( {
	StoreAddressCard: () => null,
} ) );
jest.mock( '~/components/google-account-card', () => ( {
	SwitchAccountButton: () => null,
} ) );
jest.mock( '~/components/google-ads-account-card/ads-accounts-error', () =>
	jest.fn( () => <div>AdsAccountsError</div> )
);
jest.mock( '~/components/google-mc-account-card', () => ( {
	// An uncontrolled input stands in for the state kept within the component.
	ConnectMC: () => <input aria-label="Merchant Center account" />,
} ) );

const MC_ACCOUNTS = [ { id: 1 }, { id: 2 } ];

describe( 'ConnectedGoogleComboAccountCard', () => {
	const mockAdsAccounts = ( existingAccounts ) => {
		useExistingGoogleAdsAccounts.mockReturnValue( {
			existingAccounts,
			hasFinishedResolution: true,
			hasError: ! existingAccounts,
		} );
	};

	const mockMCAccounts = ( hasFinishedResolution, data = MC_ACCOUNTS ) => {
		useExistingGoogleMCAccounts.mockReturnValue( {
			data,
			hasFinishedResolution,
		} );
	};

	const getMCInput = () =>
		screen.getByRole( 'textbox', { name: 'Merchant Center account' } );

	const querySpinner = () =>
		screen.queryByRole( 'status', { name: /Loading/ } );

	beforeEach( () => {
		useGoogleMCAccount.mockReturnValue( {
			isReady: false,
			hasGoogleMCConnection: false,
			hasFinishedResolution: true,
		} );
		useGoogleAdsAccount.mockReturnValue( {
			googleAdsAccount: { status: 'disconnected' },
			hasGoogleAdsConnection: false,
			hasFinishedResolution: true,
		} );
		useGoogleAdsAccountStatus.mockReturnValue( {} );
		useCreateMCAccount.mockReturnValue( [ jest.fn(), {} ] );
		useUpsertAdsAccount.mockReturnValue( [
			jest.fn(),
			{ action: null, loading: false },
		] );

		// The lookup of the existing Google Ads accounts has failed.
		mockAdsAccounts( null );
		mockMCAccounts( true );
	} );

	it( 'waits for the first load of the Merchant Center accounts when the Ads lookup fails', () => {
		mockMCAccounts( false, null );
		const { rerender } = render( <ConnectedGoogleComboAccountCard /> );

		expect( querySpinner() ).toBeInTheDocument();
		expect(
			screen.queryByText( 'AdsAccountsError' )
		).not.toBeInTheDocument();

		mockMCAccounts( true );
		rerender( <ConnectedGoogleComboAccountCard /> );

		expect( querySpinner() ).not.toBeInTheDocument();
		expect( screen.getByText( 'AdsAccountsError' ) ).toBeInTheDocument();
	} );

	it( 'offers a retry instead of account actions while the Ads connection is unknown', () => {
		useGoogleAdsAccount.mockReturnValue( {
			googleAdsAccount: null,
			hasConnectionError: true,
			hasFinishedResolution: true,
		} );
		mockAdsAccounts( [ { id: 123 } ] );

		render( <ConnectedGoogleComboAccountCard /> );

		expect( screen.getByText( 'AdsAccountsError' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'ConnectAds' ) ).not.toBeInTheDocument();
		expect( getMCInput() ).toBeInTheDocument();
	} );

	it( 'keeps the progress in the Merchant Center card after the Ads lookup is retried successfully', async () => {
		const user = userEvent.setup();
		const { rerender } = render( <ConnectedGoogleComboAccountCard /> );
		const input = getMCInput();
		await user.type( input, '2' );

		mockAdsAccounts( [ { id: 12345 } ] );
		rerender( <ConnectedGoogleComboAccountCard /> );

		expect( screen.getByText( 'ConnectAds' ) ).toBeInTheDocument();
		expect( getMCInput() ).toBe( input );
		expect( getMCInput() ).toHaveValue( '2' );
	} );

	it( 'stays visible while the Merchant Center accounts are reloaded after an Ads lookup failure', () => {
		const { rerender } = render( <ConnectedGoogleComboAccountCard /> );
		const input = getMCInput();

		mockMCAccounts( false );
		rerender( <ConnectedGoogleComboAccountCard /> );

		expect( querySpinner() ).not.toBeInTheDocument();
		expect( screen.getByText( 'AdsAccountsError' ) ).toBeInTheDocument();
		expect( getMCInput() ).toBe( input );
	} );
} );
