/**
 * Joins the names of the given countries into one list for a notice.
 *
 * @param {Array<string>} codes Country codes returned by the `mc/target_audience` endpoint.
 * @param {Object.<string,string>} keyNameMap Mapping of country code to country name, from `useCountryKeyNameMap`.
 * @return {string} The country names, separated by commas.
 */
export const getCountryNames = ( codes, keyNameMap ) =>
	codes.map( ( code ) => keyNameMap[ code ] || code ).join( ', ' );

/**
 * Builds a key from the given country codes, so a dismissal can be tied to the countries it covered.
 *
 * @param {Array<string>} codes Country codes returned by the `mc/target_audience` endpoint.
 * @return {string} The sorted country codes, separated by commas.
 */
export const getCountryCodesKey = ( codes ) => [ ...codes ].sort().join( ',' );
