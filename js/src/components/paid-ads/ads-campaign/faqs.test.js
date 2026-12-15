/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import Faqs from './faqs';
import useGoogleMCAccount from '~/hooks/useGoogleMCAccount';
import { recordGlaEvent } from '~/utils/tracks';

jest.mock( '~/hooks/useGoogleMCAccount', () =>
	jest.fn().mockName( 'useGoogleMCAccount' )
);

jest.mock( '~/utils/tracks', () => ( {
	recordGlaEvent: jest.fn().mockName( 'recordGlaEvent' ),
} ) );

const COST_QUESTION = 'How much does Google Ads cost?';

describe( 'Faqs', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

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
		expect( recordGlaEvent ).toHaveBeenCalledWith( 'gla_setup_ads_faq', {
			id: 'how-much-does-google-ads-cost',
			action: 'expand',
			context: 'setup-ads',
		} );
	} );

	it( 'Should show the services FAQs without the Google Ads cost question when there is no Merchant Center connection', () => {
		useGoogleMCAccount.mockReturnValue( { hasGoogleMCConnection: false } );

		render( <Faqs /> );

		expect(
			screen.getByRole( 'button', {
				name: 'Where will my services appear?',
			} )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: COST_QUESTION } )
		).not.toBeInTheDocument();
	} );
} );
