/**
 * External dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import useTargetAudience from '~/hooks/useTargetAudience';
import useCountryKeyNameMap from '~/hooks/useCountryKeyNameMap';
import { useAdaptiveFormContext } from '~/components/adaptive-form';
import AppNotice from '~/components/app-notice';
import {
	getCountryNames,
	hasOnlyUnsupportedCountries,
} from '~/components/unsupported-countries-notices/utils';

/**
 * Explains, inside the primary market form, that its country list leaves out the stored
 * countries Google Merchant Center does not support.
 *
 * When every stored country is unsupported, the form starts with no country, so the
 * merchant must choose a supported one before saving. The notice is an error until the
 * form has a country, then a warning that saving removes the unsupported ones.
 *
 * Must be rendered inside `MarketForm`, as it reads the form's selected countries.
 */
const UnsupportedCountriesNotice = () => {
	const { data } = useTargetAudience();
	const keyNameMap = useCountryKeyNameMap();
	const { values } = useAdaptiveFormContext();
	const countries = data?.unsupported_countries ?? [];

	if ( ! countries.length ) {
		return null;
	}

	const countryNames = getCountryNames( countries, keyNameMap );
	const hasSelectedCountry = ( values?.countries ?? [] ).length > 0;

	if ( hasOnlyUnsupportedCountries( data ) && ! hasSelectedCountry ) {
		return (
			<AppNotice
				className="gla-edit-market-modal__unsupported-countries-notice"
				status="error"
				isDismissible={ false }
			>
				{ sprintf(
					/* translators: %s: list of country names, e.g. "Slovenia and Lithuania". */
					__(
						"Google Merchant Center doesn't support %s yet. Choose at least one supported country to save this market.",
						'google-listings-and-ads'
					),
					countryNames
				) }
			</AppNotice>
		);
	}

	return (
		<AppNotice
			className="gla-edit-market-modal__unsupported-countries-notice"
			status="warning"
			isDismissible={ false }
		>
			{ sprintf(
				/* translators: %s: list of country names, e.g. "Slovenia and Lithuania". */
				_n(
					"Google Merchant Center doesn't support %s yet, so it isn't listed below. Saving this market removes it from your settings.",
					"Google Merchant Center doesn't support %s yet, so they aren't listed below. Saving this market removes them from your settings.",
					countries.length,
					'google-listings-and-ads'
				),
				countryNames
			) }
		</AppNotice>
	);
};

export default UnsupportedCountriesNotice;
