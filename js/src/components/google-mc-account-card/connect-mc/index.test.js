/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import ConnectMC from './index';
import useGoogleMCAccount from '~/hooks/useGoogleMCAccount';
import useExistingGoogleMCAccounts from '~/hooks/useExistingGoogleMCAccounts';

jest.mock( '~/hooks/useGoogleMCAccount' );
jest.mock( '~/hooks/useExistingGoogleMCAccounts' );
jest.mock( '@woocommerce/settings', () => ( {
	...jest.requireActual( '@woocommerce/settings' ),
	getSetting: () => 'https://example.com',
} ) );

describe( 'ConnectMC', () => {
	it( 'keeps the connected account visible without create or switch actions if the account list fails to load', () => {
		useGoogleMCAccount.mockReturnValue( {
			googleMCAccount: { id: 123 },
			hasGoogleMCConnection: true,
			hasFinishedResolution: true,
			isReady: true,
		} );
		useExistingGoogleMCAccounts.mockReturnValue( {
			data: null,
			hasFinishedResolution: true,
		} );

		const { rerender } = render( <ConnectMC resultCreateAccount={ {} } /> );

		expect( screen.getByRole( 'combobox' ) ).toHaveDisplayValue(
			/\(123\)/
		);
		expect( screen.getByText( 'Connected' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'button' ) ).not.toBeInTheDocument();

		useExistingGoogleMCAccounts.mockReturnValue( {
			data: [ { id: 123, name: 'Store', domain: 'https://example.com' } ],
			hasFinishedResolution: true,
		} );
		rerender( <ConnectMC resultCreateAccount={ {} } /> );

		expect(
			screen.getByRole( 'button', {
				name: 'Or, connect to a different Google Merchant Center account',
			} )
		).toBeInTheDocument();
	} );
} );
