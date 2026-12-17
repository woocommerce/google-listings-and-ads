/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';

/**
 * Internal dependencies
 */
import useTargetAudience from '~/hooks/useTargetAudience';
import useCountryKeyNameMap from '~/hooks/useCountryKeyNameMap';
import { getCountryNames } from '~/components/unsupported-countries-notices/utils';
import { hasOnlyUnsupportedCountries } from './utils';

/**
 * Explains, inside the primary market form, that its country list leaves out the stored
 * countries Google Merchant Center does not support.
 *
 * When every stored country is unsupported, the form starts with no country, so the
 * merchant must choose a supported one before saving. The notice is then shown as an error.
 */
const UnsupportedCountriesNotice = () => {
	const { data } = useTargetAudience();
	const keyNameMap = useCountryKeyNameMap();
	const countries = data?.unsupported_countries ?? [];

	if ( ! countries.length ) {
		return null;
	}

	const countryNames = getCountryNames( countries, keyNameMap );

	if ( hasOnlyUnsupportedCountries( data ) ) {
		return (
			<Notice
				className="gla-edit-market-modal__unsupported-countries-notice"
				status="error"
				isDismissible={ false }
			>
				{ sprintf(
					/* translators: %s: list of country names, separated by commas. */
					__(
						"Google Merchant Center doesn't support %s yet. Choose at least one supported country to save this market.",
						'google-listings-and-ads'
					),
					countryNames
				) }
			</Notice>
		);
	}

	return (
		<Notice
			className="gla-edit-market-modal__unsupported-countries-notice"
			status="warning"
			isDismissible={ false }
		>
			{ sprintf(
				/* translators: %s: list of country names, separated by commas. */
				__(
					"Google Merchant Center doesn't support %s yet, so they aren't listed below. Saving this market removes them from your settings.",
					'google-listings-and-ads'
				),
				countryNames
			) }
		</Notice>
	);
};

export default UnsupportedCountriesNotice;
