/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { useCallback, useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import AdaptiveForm from '~/components/adaptive-form';
import AppSpinner from '~/components/app-spinner';
import Section from '~/components/section';
import ShippingRateMethodSection from '~/components/shipping-rate-section/shipping-rate-method-section';
import { SHIPPING_RATE_METHOD, SHIPPING_TIME_METHOD } from '~/constants';
import { useAppDispatch } from '~/data';
import useSettings from '~/hooks/useSettings';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';
import { handleApiError } from '~/utils/handleError';
import queueSettingsSync from '~/utils/queueSettingsSync';

/**
 * Renders the shipping rate method selector on the Settings page with auto-save.
 *
 * Changing the shipping rate method immediately triggers a save and sync to
 * Google Merchant Center — no submit button is required.
 *
 * @return {JSX.Element|null} The shipping rate settings component.
 */
const ShippingRateSettings = () => {
	const { settings, saveSettings } = useSettings();
	const { createNotice } = useDispatchCoreNotices();
	const [ isSaving, setIsSaving ] = useState( false );
	const { invalidateResolution } = useAppDispatch();
	const hasNoShippingRates = settings?.shipping_rates_count === 0;

	// The number of shipping rates is read when the page loads, and the warning
	// about it links to the shipping zones in another tab. While the number is
	// zero, read it again each time the merchant comes back to this window.
	useEffect( () => {
		if ( ! hasNoShippingRates ) {
			return;
		}

		const refreshSettings = () => invalidateResolution( 'getSettings', [] );

		window.addEventListener( 'focus', refreshSettings );

		return () => window.removeEventListener( 'focus', refreshSettings );
	}, [ hasNoShippingRates, invalidateResolution ] );

	const handleChange = useCallback(
		async ( change ) => {
			if ( change.name !== 'shipping_rate' ) {
				return;
			}

			const newShippingRate = change.value;
			const coupledShippingTime =
				newShippingRate === SHIPPING_RATE_METHOD.MANUAL
					? SHIPPING_TIME_METHOD.MANUAL
					: SHIPPING_TIME_METHOD.FLAT;

			setIsSaving( true );

			try {
				await saveSettings( {
					...settings,
					shipping_rate: newShippingRate,
					shipping_time: coupledShippingTime,
				} );
			} catch ( error ) {
				handleApiError(
					error,
					__(
						'There was an error saving the shipping rate method.',
						'google-listings-and-ads'
					)
				);
				setIsSaving( false );
				return;
			}

			let syncResult;

			try {
				// The queue keeps this sync from racing a market sync that
				// is still running in the background.
				syncResult = await queueSettingsSync();
			} catch ( error ) {
				handleApiError(
					error,
					__(
						'There was an error synchronizing the shipping rate method to Google Merchant Center.',
						'google-listings-and-ads'
					)
				);
				setIsSaving( false );
				return;
			}

			// The server says when it had no shipping rate to send. With the
			// manual method it never sends any, so that is not worth a message.
			const hasNothingToSync =
				newShippingRate !== SHIPPING_RATE_METHOD.MANUAL &&
				syncResult?.shipping_synced === false;

			if ( hasNothingToSync ) {
				createNotice(
					'info',
					__(
						'Your shipping rate method has been saved. No shipping rates that can be synced were found, so nothing was synced to your Google Merchant Center.',
						'google-listings-and-ads'
					)
				);
			} else {
				createNotice(
					'success',
					__(
						'Your shipping rate method has been saved and synced to your Google Merchant Center.',
						'google-listings-and-ads'
					)
				);
			}
			setIsSaving( false );
		},
		[ settings, saveSettings, createNotice ]
	);

	if ( settings === undefined ) {
		return (
			<Section>
				<AppSpinner />
			</Section>
		);
	}

	if ( ! settings?.hasOwnProperty( 'shipping_rate' ) ) {
		return null;
	}

	return (
		<AdaptiveForm
			initialValues={ { shipping_rate: settings.shipping_rate } }
			onChange={ handleChange }
		>
			<ShippingRateMethodSection disabled={ isSaving } />
		</AdaptiveForm>
	);
};

export default ShippingRateSettings;
