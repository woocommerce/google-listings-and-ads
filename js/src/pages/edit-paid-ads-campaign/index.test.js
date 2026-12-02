/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { getHistory } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import EditPaidAdsCampaign from './';
import CampaignAssetsForm from '~/components/paid-ads/campaign-assets-form';
import useAdsCampaigns from '~/hooks/useAdsCampaigns';
import useAppSelectDispatch from '~/hooks/useAppSelectDispatch';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';
import useEuPoliticalDeclarationContext from '~/hooks/useEuPoliticalDeclarationContext';
import useNavigateAwayPromptEffect from '~/hooks/useNavigateAwayPromptEffect';
import { useAppDispatch } from '~/data';

jest.mock( '@woocommerce/navigation', () => ( {
	...jest.requireActual( '@woocommerce/navigation' ),
	getHistory: jest.fn(),
} ) );

jest.mock( '~/hooks/useLayout', () => jest.fn() );
jest.mock( '~/hooks/useQuery', () => jest.fn( () => ( { programId: '42' } ) ) );
jest.mock( '~/hooks/useAdsCampaigns' );
jest.mock( '~/hooks/useAppSelectDispatch' );
jest.mock( '~/hooks/useDispatchCoreNotices' );
jest.mock( '~/hooks/useEuPoliticalDeclarationContext' );
jest.mock( '~/hooks/useNavigateAwayPromptEffect' );
jest.mock( '~/data', () => ( {
	useAppDispatch: jest.fn(),
} ) );
jest.mock( '~/components/paid-ads/convertToAssetGroupUpdateBody', () => ( {
	__esModule: true,
	default: jest.fn( () => ( { assets: [] } ) ),
	diffAssetOperations: jest.fn( () => [] ),
} ) );
jest.mock( '~/components/stepper/top-bar', () => () => null );
jest.mock( '~/components/help-icon-button', () => () => null );
jest.mock( '~/components/eu-political-declaration', () => () => null );

let mockSubmitValues;
let mockSignalFailedSubmission;

// Replaces the form with a button that submits the given values, so the test drives `handleSubmit` directly.
jest.mock( '~/components/paid-ads/campaign-assets-form', () =>
	jest.fn( ( props ) => (
		<button
			onClick={ () =>
				props.onSubmit( mockSubmitValues, {
					signalFailedSubmission: mockSignalFailedSubmission,
				} )
			}
		>
			Submit
		</button>
	) )
);

const SUCCESS_NOTICE = 'You’ve successfully updated your campaign!';

const campaign = {
	id: 42,
	name: 'My campaign',
	type: 'performance_max',
	amount: 20,
	advertising_source: 'page',
	eu_political_advertising_confirmation: false,
	displayCountries: [ 'US' ],
};

const assetGroupWithAssets = {
	id: 7,
	final_url: 'https://example.com',
	display_url_path: [],
	assets: {},
};

const emptyAssetGroup = {
	id: 8,
	final_url: '',
	display_url_path: [],
	assets: {},
};

function mockCampaign( data = campaign ) {
	useAdsCampaigns.mockReturnValue( { loaded: true, data: [ data ] } );
}

let invalidateResolution;

function mockAssetGroups( assetGroups ) {
	useAppSelectDispatch.mockReturnValue( {
		hasFinishedResolution: true,
		invalidateResolution,
		data: assetGroups,
	} );
}

function getLastFormProps() {
	return CampaignAssetsForm.mock.calls.at( -1 )[ 0 ];
}

function getLastPromptCondition() {
	return useNavigateAwayPromptEffect.mock.calls.at( -1 )[ 1 ];
}

describe( 'EditPaidAdsCampaign', () => {
	let updateAdsCampaign;
	let createCampaignAssetGroup;
	let updateCampaignAssetGroup;
	let createNotice;
	let push;

	beforeEach( () => {
		jest.clearAllMocks();

		mockSignalFailedSubmission = jest.fn();
		invalidateResolution = jest.fn();
		push = jest.fn();

		updateAdsCampaign = jest.fn().mockResolvedValue( {} );
		createCampaignAssetGroup = jest
			.fn()
			.mockResolvedValue( { assetGroup: { id: 99 } } );
		updateCampaignAssetGroup = jest.fn().mockResolvedValue( {} );
		createNotice = jest.fn();

		mockSubmitValues = {
			dailyBudget: 30,
			campaignName: 'Renamed campaign',
			advertisingSource: 'page',
			includeCreativeAssets: false,
			hasConfirmedEuPoliticalContent: true,
		};

		mockCampaign();
		mockAssetGroups( [] );
		useAppDispatch.mockReturnValue( {
			updateAdsCampaign,
			createCampaignAssetGroup,
			updateCampaignAssetGroup,
		} );
		useDispatchCoreNotices.mockReturnValue( { createNotice } );
		useEuPoliticalDeclarationContext.mockReturnValue( {
			handleError: jest.fn(),
		} );
		getHistory.mockReturnValue( { push, replace: jest.fn() } );
	} );

	describe( 'Starting values', () => {
		it( 'Should start with the opt-in on for a campaign with assets', () => {
			mockAssetGroups( [ assetGroupWithAssets ] );
			render( <EditPaidAdsCampaign /> );

			expect( getLastFormProps().initialCampaign ).toHaveProperty(
				'includeCreativeAssets',
				true
			);
		} );

		it.each( [
			[ 'without an asset group', [] ],
			[ 'with an asset group without a Final URL', [ emptyAssetGroup ] ],
			[
				'with images but no Final URL',
				[
					{
						...emptyAssetGroup,
						assets: { marketing_image: [ { content: 'a.png' } ] },
					},
				],
			],
		] )(
			'Should start with the opt-in off for a campaign %s',
			( _, assetGroups ) => {
				mockAssetGroups( assetGroups );
				render( <EditPaidAdsCampaign /> );

				expect( getLastFormProps().initialCampaign ).toHaveProperty(
					'includeCreativeAssets',
					false
				);
			}
		);

		it( 'Should start with the name and advertising source from the campaign', () => {
			render( <EditPaidAdsCampaign /> );

			expect( getLastFormProps().initialCampaign ).toMatchObject( {
				campaignName: 'My campaign',
				advertisingSource: 'page',
			} );
		} );

		it( 'Should leave the advertising source out when the campaign has none, so the form default applies', () => {
			mockCampaign( { ...campaign, advertising_source: undefined } );
			render( <EditPaidAdsCampaign /> );

			expect( getLastFormProps().initialCampaign ).not.toHaveProperty(
				'advertisingSource'
			);
		} );
	} );

	describe( 'Saving', () => {
		it( 'Should send the name and not the advertising source', async () => {
			render( <EditPaidAdsCampaign /> );
			await userEvent.click( screen.getByRole( 'button' ) );

			await waitFor( () =>
				expect( updateAdsCampaign ).toHaveBeenCalled()
			);

			const [ id, data ] = updateAdsCampaign.mock.calls[ 0 ];
			expect( id ).toBe( 42 );
			expect( data ).toEqual( {
				amount: 30,
				name: 'Renamed campaign',
				eu_political_advertising_confirmation: true,
			} );
			expect( data ).not.toHaveProperty( 'advertising_source' );
		} );

		it( 'Should create the asset group, then update it, when the opt-in is on and none exists', async () => {
			mockSubmitValues.includeCreativeAssets = true;
			render( <EditPaidAdsCampaign /> );
			await userEvent.click( screen.getByRole( 'button' ) );

			await waitFor( () =>
				expect( updateCampaignAssetGroup ).toHaveBeenCalled()
			);

			expect( createCampaignAssetGroup ).toHaveBeenCalledWith( 42 );
			expect( updateCampaignAssetGroup ).toHaveBeenCalledWith(
				99,
				expect.any( Object )
			);
			expect(
				createCampaignAssetGroup.mock.invocationCallOrder[ 0 ]
			).toBeLessThan(
				updateCampaignAssetGroup.mock.invocationCallOrder[ 0 ]
			);
			expect( invalidateResolution ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'Should update the existing asset group when the opt-in is on', async () => {
			mockAssetGroups( [ assetGroupWithAssets ] );
			mockSubmitValues.includeCreativeAssets = true;
			render( <EditPaidAdsCampaign /> );
			await userEvent.click( screen.getByRole( 'button' ) );

			await waitFor( () =>
				expect( updateCampaignAssetGroup ).toHaveBeenCalledWith(
					7,
					expect.any( Object )
				)
			);
			expect( createCampaignAssetGroup ).not.toHaveBeenCalled();
			expect( invalidateResolution ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'Should not make an asset group request when the opt-in is off', async () => {
			render( <EditPaidAdsCampaign /> );
			await userEvent.click( screen.getByRole( 'button' ) );

			await waitFor( () => expect( createNotice ).toHaveBeenCalled() );

			expect( createCampaignAssetGroup ).not.toHaveBeenCalled();
			expect( updateCampaignAssetGroup ).not.toHaveBeenCalled();
			expect( invalidateResolution ).not.toHaveBeenCalled();
		} );

		it( 'Should show the success notice after a budget-only save', async () => {
			mockSubmitValues.campaignName = campaign.name;
			render( <EditPaidAdsCampaign /> );
			await userEvent.click( screen.getByRole( 'button' ) );

			await waitFor( () =>
				expect( createNotice ).toHaveBeenCalledWith(
					'success',
					SUCCESS_NOTICE
				)
			);
			expect( push ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'Should not show the success notice when the save fails', async () => {
			updateAdsCampaign.mockRejectedValue( new Error( 'failed' ) );
			render( <EditPaidAdsCampaign /> );
			await userEvent.click( screen.getByRole( 'button' ) );

			await waitFor( () =>
				expect( mockSignalFailedSubmission ).toHaveBeenCalled()
			);
			expect( createNotice ).not.toHaveBeenCalled();
			expect( push ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'Unsaved changes prompt', () => {
		function changeValues( values ) {
			act( () => {
				getLastFormProps().onChange( {}, values );
			} );
		}

		it( 'Should turn on the prompt when the name changes', () => {
			render( <EditPaidAdsCampaign /> );
			expect( getLastPromptCondition() ).toBe( false );

			changeValues( { dailyBudget: 20, campaignName: 'New name' } );

			expect( getLastPromptCondition() ).toBe( true );
		} );

		it( 'Should keep the prompt off when nothing changes', () => {
			render( <EditPaidAdsCampaign /> );

			changeValues( { dailyBudget: 20, campaignName: 'My campaign' } );

			expect( getLastPromptCondition() ).toBe( false );
		} );

		it( 'Should keep the prompt off when only whitespace around the name changes', () => {
			render( <EditPaidAdsCampaign /> );

			changeValues( { dailyBudget: 20, campaignName: ' My campaign ' } );

			expect( getLastPromptCondition() ).toBe( false );
		} );

		it( 'Should keep the prompt off when only the EU confirmation changes', () => {
			render( <EditPaidAdsCampaign /> );

			changeValues( {
				dailyBudget: 20,
				campaignName: 'My campaign',
				hasConfirmedEuPoliticalContent: true,
			} );

			expect( getLastPromptCondition() ).toBe( false );
		} );
	} );
} );
