/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import Faqs from './faqs';
import useGoogleMCAccount from '~/hooks/useGoogleMCAccount';

jest.mock( '~/hooks/useGoogleMCAccount', () =>
	jest.fn().mockName( 'useGoogleMCAccount' )
);

jest.mock( '~/utils/tracks', () => ( {
	recordGlaEvent: jest.fn(),
} ) );

const COST_QUESTION = 'How much does Google Ads cost?';

describe( 'Faqs', () => {
	it( 'Should explain the minimum custom daily budget in the Google Ads cost answer', async () => {
		useGoogleMCAccount.mockReturnValue( { hasGoogleMCConnection: true } );

		render( <Faqs /> );

		await userEvent.click(
			screen.getByRole( 'button', { name: COST_QUESTION } )
		);

		expect(
			screen.getByText(
				/If you set a custom daily budget, it needs to be at least 30% of the recommended budget for your target country\./
			)
		).toBeInTheDocument();
		expect(
			screen.queryByText( /no minimum spend/i )
		).not.toBeInTheDocument();
	} );

	it( 'Should not show the Google Ads cost question without a Merchant Center connection', () => {
		useGoogleMCAccount.mockReturnValue( { hasGoogleMCConnection: false } );

		render( <Faqs /> );

		expect(
			screen.queryByRole( 'button', { name: COST_QUESTION } )
		).not.toBeInTheDocument();
	} );
} );
