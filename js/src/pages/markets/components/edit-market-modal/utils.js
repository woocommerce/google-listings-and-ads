/**
 * Whether every country selected for the target audience is one Google Merchant Center does not support.
 *
 * The primary market's country list then only holds the store country as a fallback,
 * which the merchant never chose.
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
