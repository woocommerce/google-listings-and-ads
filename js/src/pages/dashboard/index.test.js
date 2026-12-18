/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { getQuery } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import Dashboard from './';
import isWCTracksEnabled from '~/utils/isWCTracksEnabled';
import { GUIDE_NAMES } from '~/constants';
import useGoogleMCAccount from '~/hooks/useGoogleMCAccount';
import YouTubeShoppingTour from '~/components/tours/youtube-shopping-tour';
import useGTINMigrationStatus from '~/hooks/useGTINMigrationStatus';

jest.mock( '~/hooks/useGTINMigrationStatus', () =>
	jest
		.fn()
		.mockReturnValue( [ 'completed', false, jest.fn() ] )
		.mockName( 'useGTINMigrationStatus' )
);

jest.mock( '~/hooks/useMPNMigrationStatus', () =>
	jest
		.fn()
		.mockReturnValue( [ 'completed', false, jest.fn() ] )
		.mockName( 'useMPNMigrationStatus' )
);

jest.mock( '~/components/different-currency-notice', () =>
	jest.fn().mockName( 'DifferentCurrencyNotice' )
);

jest.mock( './summary-section', () => jest.fn().mockName( 'SummarySection' ) );

jest.mock( './all-programs-table-card', () =>
	jest.fn().mockName( 'AllProgramsTableCard' )
);

jest.mock( '@woocommerce/settings', () => {
	return {
		getSetting: () => ( {
			code: 'TWD',
		} ),
	};
} );

jest.mock( '@woocommerce/navigation', () => {
	return {
		...jest.requireActual( '@woocommerce/navigation' ),
		getQuery: jest.fn(),
	};
} );

jest.mock( '~/utils/isWCTracksEnabled', () => jest.fn() );

jest.mock( '~/hooks/useGoogleMCAccount', () =>
	jest.fn().mockName( 'useGoogleMCAccount' )
);

jest.mock( '~/components/tours/youtube-shopping-tour', () =>
	jest.fn().mockName( 'YouTubeShoppingTour' )
);

const CAMPAIGN_CREATION_SUCCESS_GUIDE_TEXT =
	"You've set up a Performance Max Campaign!";
const CES_PROMPT_TEXT = 'How easy was it to create a Google Ad campaign?';

jest.mock( '~/components/customer-effort-score-prompt', () => () => (
	<div>{ CES_PROMPT_TEXT }</div>
) );

jest.mock( '~/components/pmax-improve-assets-banner', () =>
	jest.fn().mockName( 'PMaxImproveAssetsBanner' )
);

jest.mock( '~/components/experience-rating-banner', () =>
	jest.fn().mockName( 'ExperienceRatingBanner' )
);

jest.mock( '~/components/raise-budget-recommendation-banner', () =>
	jest.fn().mockName( 'RaiseBudgetRecommendationBanner' )
);

jest.mock( '~/components/unclaimed-incentive-notice', () =>
	jest.fn().mockName( 'UnclaimedIncentiveNotice' )
);

beforeAll( () => {
	// Used in the js/src/hooks/useMenuEffect.js dependency
	window.wpNavMenuClassChange = jest.fn();
} );

beforeEach( () => {
	useGoogleMCAccount.mockReturnValue( { hasGoogleMCConnection: true } );
	YouTubeShoppingTour.mockClear();
} );

describe( 'Dashboard', () => {
	describe( 'Page header', () => {
		beforeEach( () => {
			getQuery.mockReturnValue( {} );
		} );

		afterEach( () => {
			getQuery.mockReset();
			useGTINMigrationStatus.mockReturnValue( [
				'completed',
				false,
				jest.fn(),
			] );
		} );

		test( 'Should render the plugin name as the page heading with the section links', () => {
			render( <Dashboard /> );

			expect(
				screen.getByRole( 'heading', {
					level: 1,
					name: 'Google for WooCommerce',
				} )
			).toBeInTheDocument();
			expect(
				screen.getByRole( 'navigation', {
					name: 'Google for WooCommerce sections',
				} )
			).toContainElement(
				screen.getByRole( 'link', { name: 'Dashboard' } )
			);
		} );

		test( 'Should render Add campaign in the page header and the date range below it', () => {
			render( <Dashboard /> );

			const header = screen
				.getByRole( 'heading', {
					level: 1,
					name: 'Google for WooCommerce',
				} )
				.closest( '.gla-main-page-header' );

			expect(
				within( header ).getByRole( 'button', { name: 'Add campaign' } )
			).toBeInTheDocument();
			expect( screen.getByText( 'Date range' ) ).toBeInTheDocument();
			expect(
				within( header ).queryByText( 'Date range' )
			).not.toBeInTheDocument();
		} );

		test( 'Should render the GTIN migration banner when the migration is ready', () => {
			useGTINMigrationStatus.mockReturnValue( [
				'ready',
				false,
				jest.fn(),
			] );

			render( <Dashboard /> );

			// The notice text is also announced in a live region, so match the notice.
			expect(
				screen.getByText(
					/will now be used by Google for WooCommerce/,
					{
						selector: '.components-notice__content',
					}
				)
			).toBeInTheDocument();
		} );
	} );

	describe( 'YouTube Shopping tour', () => {
		beforeEach( () => {
			getQuery.mockReturnValue( {} );
		} );

		afterEach( () => {
			getQuery.mockReset();
		} );

		test( 'Should render when Merchant Center is connected', () => {
			render( <Dashboard /> );

			expect( YouTubeShoppingTour ).toHaveBeenCalled();
		} );

		test( 'Should not render when Merchant Center is disconnected', () => {
			useGoogleMCAccount.mockReturnValue( {
				hasGoogleMCConnection: false,
			} );

			render( <Dashboard /> );

			expect( YouTubeShoppingTour ).not.toHaveBeenCalled();
		} );
	} );

	describe( `When the query string "guide" equals to ${ GUIDE_NAMES.CAMPAIGN_CREATION_SUCCESS }`, () => {
		beforeAll( () => {
			getQuery.mockImplementation( () => {
				return {
					guide: GUIDE_NAMES.CAMPAIGN_CREATION_SUCCESS,
				};
			} );
		} );

		afterAll( () => {
			getQuery.mockReset();
		} );

		test( 'Should render CampaignCreationSuccessGuide', () => {
			const { queryByText } = render( <Dashboard /> );
			expect(
				queryByText( CAMPAIGN_CREATION_SUCCESS_GUIDE_TEXT )
			).toBeInTheDocument();
		} );

		describe( 'And wcTracksEnabled is false', () => {
			beforeAll( () => {
				isWCTracksEnabled.mockImplementation( () => {
					return false;
				} );
			} );

			afterAll( () => {
				isWCTracksEnabled.mockReset();
			} );

			test( 'Should not render CustomerEffortScorePrompt when user does not click "Got it"', () => {
				const { queryByText } = render( <Dashboard /> );
				expect(
					queryByText( CES_PROMPT_TEXT )
				).not.toBeInTheDocument();
			} );

			test( 'Should not render CustomerEffortScorePrompt when user clicks "Got it"', async () => {
				const user = userEvent.setup();
				const { queryByText } = render( <Dashboard /> );
				await user.click( screen.getByText( 'Got it' ) );

				expect(
					queryByText( CES_PROMPT_TEXT )
				).not.toBeInTheDocument();
			} );
		} );

		describe( 'And wcTracksEnabled is true', () => {
			beforeAll( () => {
				isWCTracksEnabled.mockImplementation( () => {
					return true;
				} );
			} );

			afterAll( () => {
				isWCTracksEnabled.mockReset();
			} );

			test( 'Should not render CustomerEffortScorePrompt when user does not click "Got it"', () => {
				const { queryByText } = render( <Dashboard /> );
				expect(
					queryByText( CES_PROMPT_TEXT )
				).not.toBeInTheDocument();
			} );

			test( 'Should render CustomerEffortScorePrompt when user clicks "Got it"', async () => {
				const user = userEvent.setup();
				const { queryByText } = render( <Dashboard /> );
				await user.click( screen.getByText( 'Got it' ) );

				expect( queryByText( CES_PROMPT_TEXT ) ).toBeInTheDocument();
			} );
		} );
	} );

	describe( `When the query string "guide" does not equals to ${ GUIDE_NAMES.CAMPAIGN_CREATION_SUCCESS }`, () => {
		beforeAll( () => {
			getQuery.mockImplementation( () => {
				return {};
			} );
		} );

		afterAll( () => {
			getQuery.mockReset();
		} );

		test( 'Should not render CampaignCreationSuccessGuide', () => {
			const { queryByText } = render( <Dashboard /> );
			expect(
				queryByText( CAMPAIGN_CREATION_SUCCESS_GUIDE_TEXT )
			).not.toBeInTheDocument();
		} );
	} );
} );
