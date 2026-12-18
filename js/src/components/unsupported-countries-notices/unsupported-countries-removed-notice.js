/**
 * External dependencies
 */
import { _n, sprintf } from '@wordpress/i18n';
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
import { REMOVED_NOTICE_DISMISSED_KEY } from './constants';
import { getCountryNames } from './utils';

/**
 * Tells the merchant which countries were removed from their target countries and markets
 * because Google Merchant Center does not support them.
 *
 * Once dismissed, the notice is not shown again.
 */
const UnsupportedCountriesRemovedNotice = () => {
	const { data } = useTargetAudience();
	const { set } = useDispatch( preferencesStore );
	const keyNameMap = useCountryKeyNameMap();
	const isDismissed = usePreference( REMOVED_NOTICE_DISMISSED_KEY );
	const countries = data?.removed_unsupported_countries ?? [];

	if ( ! countries.length || isDismissed ) {
		return null;
	}

	const handleDismiss = () => {
		set( PREFERENCES_STORE_NAMESPACE, REMOVED_NOTICE_DISMISSED_KEY, true );
	};

	return (
		<Notice
			className="gla-unsupported-countries-notice"
			status="info"
			isDismissible={ true }
			onRemove={ handleDismiss }
		>
			{ sprintf(
				/* translators: %s: list of country names, e.g. "Slovenia and Lithuania". */
				_n(
					"Google Merchant Center doesn't support %s yet. We removed it from your target countries and markets, so your products are no longer listed there.",
					"Google Merchant Center doesn't support %s yet. We removed these countries from your target countries and markets, so your products are no longer listed there.",
					countries.length,
					'google-listings-and-ads'
				),
				getCountryNames( countries, keyNameMap )
			) }
		</Notice>
	);
};

export default UnsupportedCountriesRemovedNotice;
