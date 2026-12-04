/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { Stepper } from '@woocommerce/components';
import { getHistory, getNewPath } from '@woocommerce/navigation';
import { useEffect, useState } from '@wordpress/element';
import { isEqual } from 'lodash';
/**
 * Internal dependencies
 */
import useLayout from '~/hooks/useLayout';
import useQuery from '~/hooks/useQuery';
import useAdsCampaigns from '~/hooks/useAdsCampaigns';
import useAppSelectDispatch from '~/hooks/useAppSelectDispatch';
import { useAppDispatch } from '~/data';
import { getDashboardUrl } from '~/utils/urls';
import convertToAssetGroupUpdateBody, {
	diffAssetOperations,
} from '~/components/paid-ads/convertToAssetGroupUpdateBody';
import TopBar from '~/components/stepper/top-bar';
import HelpIconButton from '~/components/help-icon-button';
import CampaignAssetsForm from '~/components/paid-ads/campaign-assets-form';
import AdsCampaign from '~/components/paid-ads/ads-campaign';
import ContinueButton from '~/components/paid-ads/continue-button';
import AppSpinner from '~/components/app-spinner';
import AssetGroup from '~/components/paid-ads/asset-group';
import {
	ASSET_GROUP_KEY,
	CAMPAIGN_STEP as STEP,
	CAMPAIGN_STEP_NUMBER_MAP as STEP_NUMBER_MAP,
	CAMPAIGN_TYPE_PMAX,
} from '~/constants';
import {
	recordStepperChangeEvent,
	recordStepContinueEvent,
} from '~/utils/tracks';
import useNavigateAwayPromptEffect from '~/hooks/useNavigateAwayPromptEffect';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';
import EuPoliticalDeclaration from '~/components/eu-political-declaration';
import useEuPoliticalDeclarationContext from '~/hooks/useEuPoliticalDeclarationContext';

const eventName = 'gla_paid_campaign_step';
const eventContext = 'edit-ads';
const dashboardURL = getDashboardUrl();
const helpButton = <HelpIconButton eventContext={ eventContext } />;

function getCurrentStep( step ) {
	if ( Object.values( STEP ).includes( step ) ) {
		return step;
	}
	return STEP.SETUP;
}

function isNotOurStep( location ) {
	const allowList = new Set( [
		getNewPath( { step: STEP.SETUP } ),
		getNewPath( { step: STEP.BUDGET } ),
	] );
	const destination = location.pathname + location.search;
	return ! allowList.has( destination );
}

/**
 * Renders the campaign editing page.
 *
 * @fires gla_paid_campaign_step with `{ context: 'edit-ads', triggered_by: 'step1-continue-button', action: 'go-to-step2' }`.
 * @fires gla_paid_campaign_step with `{ context: 'edit-ads', triggered_by: 'stepper-step1-button', action: 'go-to-step1' }`.
 */
const EditPaidAdsCampaign = () => {
	useLayout( 'full-content' );
	const [ didChange, setDidChange ] = useState( false );
	const [ isSubmit, setIsSubmit ] = useState( false );
	const { handleError: handleEuPoliticalDeclarationError } =
		useEuPoliticalDeclarationContext();
	const {
		updateAdsCampaign,
		createCampaignAssetGroup,
		updateCampaignAssetGroup,
	} = useAppDispatch();
	const { createNotice } = useDispatchCoreNotices();

	const query = useQuery();
	const id = Number( query.programId );

	const { loaded, data: campaigns } = useAdsCampaigns();
	const {
		hasFinishedResolution: hasResolvedAssetEntityGroups,
		invalidateResolution: invalidateResolvedAssetEntityGroups,
		data: assetEntityGroups,
	} = useAppSelectDispatch( 'getCampaignAssetGroups', id );
	const campaign = campaigns?.find( ( el ) => el.id === id );
	const assetEntityGroup = assetEntityGroups?.at( 0 );

	useEffect( () => {
		if ( campaign && campaign.type !== CAMPAIGN_TYPE_PMAX ) {
			getHistory().replace( dashboardURL );
		}
	}, [ campaign ] );

	const step = getCurrentStep( query.step );

	useNavigateAwayPromptEffect(
		__(
			'You have unsaved campaign data. Are you sure you want to leave?',
			'google-listings-and-ads'
		),
		didChange && ! isSubmit,
		isNotOurStep
	);

	const setStep = ( nextStep ) => {
		const url = getNewPath( { ...query, step: nextStep } );
		getHistory().push( url );
	};

	if ( ! loaded || ! hasResolvedAssetEntityGroups ) {
		return (
			<>
				<TopBar
					title={ __( 'Loading…', 'google-listings-and-ads' ) }
					helpButton={ helpButton }
					backHref={ dashboardURL }
				/>
				<AppSpinner />
			</>
		);
	}

	if ( ! campaign ) {
		return (
			<>
				<TopBar
					title={ __( 'Edit Campaign', 'google-listings-and-ads' ) }
					helpButton={ helpButton }
					backHref={ dashboardURL }
				/>
				<div>
					{ __(
						'Error in loading your ads campaign. Please try again later.',
						'google-listings-and-ads'
					) }
				</div>
			</>
		);
	}

	const handleStepperClick = ( nextStep ) => {
		recordStepperChangeEvent(
			eventName,
			STEP_NUMBER_MAP[ nextStep ],
			eventContext
		);
		setStep( nextStep );
	};

	const handleContinueClick = ( nextStep ) => {
		recordStepContinueEvent(
			eventName,
			STEP_NUMBER_MAP[ step ],
			STEP_NUMBER_MAP[ nextStep ],
			eventContext
		);
		setStep( nextStep );
	};

	// Nothing stores the opt-in, so a campaign counts as having text, images and videos when its
	// asset group has a Final URL. A product campaign can have an asset group without one.
	const hasCreativeAssets = Boolean(
		assetEntityGroup?.[ ASSET_GROUP_KEY.FINAL_URL ]
	);

	const handleOnChange = ( value, allValues ) => {
		const isAmountChanged = allValues.dailyBudget !== campaign.amount;
		// Compared trimmed, as the endpoint trims the name before saving it.
		const isNameChanged =
			allValues.campaignName?.trim() !== campaign.name?.trim();

		const isDisplayUrlPathChanged =
			!! assetEntityGroup &&
			! isEqual(
				assetEntityGroup.display_url_path,
				allValues.display_url_path
			);

		const hasAssetOperations =
			!! assetEntityGroup &&
			diffAssetOperations( assetEntityGroup, allValues ).length > 0;

		const hasChange =
			isAmountChanged ||
			isNameChanged ||
			isDisplayUrlPathChanged ||
			hasAssetOperations;

		setDidChange( hasChange );
	};

	const handleSubmit = async ( values, enhancer ) => {
		const {
			dailyBudget: amount,
			campaignName: name,
			includeCreativeAssets,
			hasConfirmedEuPoliticalContent:
				eu_political_advertising_confirmation,
		} = values;
		setIsSubmit( true );
		try {
			// The advertising source can't change, so it's never sent.
			await updateAdsCampaign( campaign.id, {
				amount,
				name,
				eu_political_advertising_confirmation,
			} );

			// The opt-in is only off for a campaign without assets, because a
			// campaign can't drop its assets.
			if ( includeCreativeAssets ) {
				let existingAssetEntityGroup = assetEntityGroup;

				if ( ! existingAssetEntityGroup ) {
					const actionPayload = await createCampaignAssetGroup( id );
					existingAssetEntityGroup = actionPayload.assetGroup;
				}

				const assetGroupId = existingAssetEntityGroup.id;
				const body = convertToAssetGroupUpdateBody(
					existingAssetEntityGroup,
					values
				);

				await updateCampaignAssetGroup( assetGroupId, body );
				invalidateResolvedAssetEntityGroups();
			}

			createNotice(
				'success',
				__(
					'You’ve successfully updated your campaign!',
					'google-listings-and-ads'
				)
			);
		} catch ( e ) {
			handleEuPoliticalDeclarationError( e );
			setIsSubmit( false );
			enhancer.signalFailedSubmission();
			return;
		}

		getHistory().push( getDashboardUrl() );
	};

	return (
		<>
			<TopBar
				title={ sprintf(
					// translators: %s: campaign's name.
					__( 'Edit %s', 'google-listings-and-ads' ),
					campaign.name
				) }
				helpButton={ helpButton }
				backHref={ dashboardURL }
			/>
			<CampaignAssetsForm
				initialCampaign={ {
					level: 'current',
					id: campaign.id,
					currentAmount: campaign.amount,
					hasConfirmedEuPoliticalContent:
						campaign.eu_political_advertising_confirmation,
					campaignName: campaign.name,
					// Left out when the campaign has no source, so the form default applies.
					...( campaign.advertising_source && {
						advertisingSource: campaign.advertising_source,
					} ),
					includeCreativeAssets: hasCreativeAssets,
				} }
				countryCodes={ campaign.displayCountries }
				assetEntityGroup={ assetEntityGroup }
				onSubmit={ handleSubmit }
				onChange={ handleOnChange }
			>
				<Stepper
					currentStep={ step }
					steps={ [
						{
							key: STEP.SETUP,
							label: __(
								'Campaign setup',
								'google-listings-and-ads'
							),
							content: (
								<AdsCampaign
									context={ eventContext }
									headerTitle={ __(
										'Edit your campaign',
										'google-listings-and-ads'
									) }
									continueButton={ ( formContext ) => (
										<ContinueButton
											formProps={ formContext }
											onClick={ () =>
												handleContinueClick(
													STEP.BUDGET
												)
											}
										/>
									) }
								/>
							),
							onClick: handleStepperClick,
						},
						{
							key: STEP.BUDGET,
							label: __(
								'Set your budget',
								'google-listings-and-ads'
							),
							content: <AssetGroup campaign={ campaign } />,
						},
					] }
				/>
			</CampaignAssetsForm>

			<EuPoliticalDeclaration />
		</>
	);
};

export default EditPaidAdsCampaign;
