/**
 * External dependencies
 */
import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { useAppDispatch } from '~/data';
import AppButton from '~/components/app-button';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';
import useEventPropertiesFilter from '~/hooks/useEventPropertiesFilter';
import { FILTER_ONBOARDING } from '~/utils/tracks';

/**
 * Clicking "Try again" after the Google Ads connection or account list failed to load.
 *
 * @event gla_ads_accounts_try_again_button_click
 * @property {string} [context] Indicates the place where the button is located.
 * @property {string} [step] Indicates the step in the onboarding process.
 */

/**
 * Renders the notice shown when the existing Google Ads accounts couldn't be loaded.
 * Retry only the failed lookups so the merchant can keep editing the current setup.
 *
 * @param {Object} props Component props.
 * @param {boolean} [props.retryConnection=false] Retry the Ads connection check.
 * @param {boolean} [props.retryAccounts=true] Retry the Ads account list.
 *
 * @fires gla_ads_accounts_try_again_button_click
 *
 * @return {JSX.Element} The notice.
 */
export default function AdsAccountsError( {
	retryConnection = false,
	retryAccounts = true,
} ) {
	const { fetchGoogleAdsAccount, fetchExistingGoogleAdsAccounts } =
		useAppDispatch();
	const { createNotice } = useDispatchCoreNotices();
	const getEventProps = useEventPropertiesFilter( FILTER_ONBOARDING );
	const [ isRetrying, setRetrying ] = useState( false );

	const errorMessage = __(
		'We couldn’t load your Google Ads accounts.',
		'google-listings-and-ads'
	);

	const handleRetryClick = async ( event ) => {
		// This notice is removed once the accounts are loaded, so get the section that outlives it.
		const button = event.currentTarget;
		const section = button.closest( 'section' );

		setRetrying( true );
		const results = await Promise.all( [
			retryConnection ? fetchGoogleAdsAccount() : true,
			retryAccounts ? fetchExistingGoogleAdsAccounts() : true,
		] );
		setRetrying( false );

		if ( results.every( Boolean ) ) {
			createNotice(
				'success',
				__(
					'Your Google Ads accounts have been loaded.',
					'google-listings-and-ads'
				)
			);

			// Keep keyboard and screen reader users in place instead of dropping the focus to the body,
			// unless they have moved on to something else in the meantime.
			const { activeElement, body } = button.ownerDocument;
			if ( section && [ button, body ].includes( activeElement ) ) {
				section.tabIndex = -1;
				section.focus( { preventScroll: true } );
			}
		}
	};

	return (
		<Notice
			status="error"
			isDismissible={ false }
			// By default, the announcement includes the button, so it would repeat the error
			// as soon as the button changes to its loading state.
			spokenMessage={
				isRetrying
					? __(
							'Loading your Google Ads accounts…',
							'google-listings-and-ads'
						)
					: errorMessage
			}
			politeness={ isRetrying ? 'polite' : 'assertive' }
		>
			{ errorMessage }{ ' ' }
			<AppButton
				eventName="gla_ads_accounts_try_again_button_click"
				eventProps={ getEventProps() }
				onClick={ handleRetryClick }
				loading={ isRetrying }
				accessibleWhenDisabled
				isLink
			>
				{ __( 'Try again', 'google-listings-and-ads' ) }
			</AppButton>
		</Notice>
	);
}
