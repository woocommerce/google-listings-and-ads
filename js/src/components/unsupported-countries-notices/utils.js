/**
 * Joins the names of the given countries into one list for a notice, in the admin language.
 * For example, "Slovenia and Lithuania" or "Malta, Slovenia, and Lithuania" in English.
 *
 * @param {Array<string>} codes Country codes returned by the `mc/target_audience` endpoint.
 * @param {Object.<string,string>} keyNameMap Mapping of country code to country name, from `useCountryKeyNameMap`.
 * @return {string} The country names as one list.
 */
export const getCountryNames = ( codes, keyNameMap ) => {
	const names = codes.map( ( code ) => keyNameMap[ code ] || code );

	if ( typeof Intl === 'undefined' || ! Intl.ListFormat ) {
		return names.join( ', ' );
	}

	// WordPress sets the admin language on the `lang` attribute, e.g. "fr-FR".
	const locale = document.documentElement.lang || undefined;

	return new Intl.ListFormat( locale, {
		style: 'long',
		type: 'conjunction',
	} ).format( names );
};

/**
 * Builds a key from the given country codes, so a dismissal can be tied to the countries it covered.
 *
 * @param {Array<string>} codes Country codes returned by the `mc/target_audience` endpoint.
 * @return {string} The sorted country codes, separated by commas.
 */
export const getCountryCodesKey = ( codes ) => [ ...codes ].sort().join( ',' );

/**
 * Whether every country selected for the target audience is one Google Merchant Center does not support.
 *
 * Syncing is then paused until the merchant chooses a supported country.
 *
 * @param {Object} [targetAudience] Target audience returned by the `mc/target_audience` endpoint.
 * @return {boolean} True when the stored selection has countries and none of them is supported.
 */
export const hasOnlyUnsupportedCountries = ( targetAudience ) => {
	const countries = targetAudience?.countries ?? [];
	const unsupported = targetAudience?.unsupported_countries ?? [];

	return (
		targetAudience?.location === 'selected' &&
		countries.length > 0 &&
		countries.every( ( code ) => unsupported.includes( code ) )
	);
};
