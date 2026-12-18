/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { useDispatch } from '@wordpress/data';
import { Notice } from '@wordpress/components';
import { store as preferencesStore } from '@wordpress/preferences';

/**
 * Internal dependencies
 */
import { PREFERENCES_STORE_NAMESPACE } from '~/constants';
import useTargetAudience from '~/hooks/useTargetAudience';
import usePreference from '~/hooks/usePreference';
import useCountryKeyNameMap from '~/hooks/useCountryKeyNameMap';
import { PENDING_NOTICE_DISMISSED_KEY } from './constants';
import {
	getCountryNames,
	getCountryCodesKey,
	hasOnlyUnsupportedCountries,
} from './utils';

/**
 * Warns the merchant that their target countries still include countries
 * Google Merchant Center does not support, and asks them to choose supported ones.
 * When none of their countries is supported, it also says that syncing is paused.
 *
 * The dismissal is stored with the countries it covered,
 * so the notice shows again if the list of unsupported countries changes.
 */
const UnsupportedCountriesPendingNotice = () => {
	const { data } = useTargetAudience();
	const { set } = useDispatch( preferencesStore );
	const keyNameMap = useCountryKeyNameMap();
	const dismissedKey = usePreference( PENDING_NOTICE_DISMISSED_KEY );
	const countries = data?.unsupported_countries ?? [];
	const countriesKey = getCountryCodesKey( countries );

	if ( ! countries.length || dismissedKey === countriesKey ) {
		return null;
	}

	const message = hasOnlyUnsupportedCountries( data )
		? sprintf(
				/* translators: %s: list of country names, e.g. "Slovenia and Lithuania". */
				__(
					"Google Merchant Center doesn't support %s yet, so product syncing is paused. Edit your primary market on the Markets tab to choose a supported country.",
					'google-listings-and-ads'
				),
				getCountryNames( countries, keyNameMap )
			)
		: sprintf(
				/* translators: %s: list of country names, e.g. "Slovenia and Lithuania". */
				__(
					"Google Merchant Center doesn't support %s yet, so your products aren't listed there. Edit your primary market on the Markets tab to choose a supported country.",
					'google-listings-and-ads'
				),
				getCountryNames( countries, keyNameMap )
			);

	const handleDismiss = () => {
		set(
			PREFERENCES_STORE_NAMESPACE,
			PENDING_NOTICE_DISMISSED_KEY,
			countriesKey
		);
	};

	return (
		<Notice
			className="gla-unsupported-countries-notice"
			status="warning"
			isDismissible={ true }
			onRemove={ handleDismiss }
		>
			{ message }
		</Notice>
	);
};

export default UnsupportedCountriesPendingNotice;
