/**
 * External dependencies
 */
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { STORE_KEY } from '~/data/constants';
import useCountryCodesForBudgetQuery from './useCountryCodesForBudgetQuery';

/**
 * @typedef {import('~/data/actions').CountryCode} CountryCode
 * @typedef {import('~/data/types.js').AdsBudgetRecommendation} AdsBudgetRecommendation
 */

/**
 * @typedef {Object} BudgetRecommendationPayload
 * @property {AdsBudgetRecommendation|null} data The budget recommendation data.
 * @property {boolean} hasResolved Whether the data fetching is finished.
 */

/**
 * A hook to fetch the budget recommendations for the given countries. If the
 * store country is included in the country codes, it will be moved to the
 * first position in the array as the primary country.
 *
 * @param {Array<CountryCode>} [countryCodes] An array of country codes. If empty, the fetch will not be triggered.
 * @param {string} [advertisingSource] The advertising source, `product` or `page`. Without it, the server picks the source.
 * @return {BudgetRecommendationPayload} Budget recommendation.
 */
const useBudgetRecommendation = ( countryCodes, advertisingSource ) => {
	const resolvedCountryCodes = useCountryCodesForBudgetQuery( countryCodes );

	return useSelect(
		( select ) => {
			const { getAdsBudgetRecommendations, hasFinishedResolution } =
				select( STORE_KEY );

			// The source is only added when given, so callers without one keep
			// the same resolution args as before.
			const args = advertisingSource
				? [ resolvedCountryCodes, advertisingSource ]
				: [ resolvedCountryCodes ];

			const data = getAdsBudgetRecommendations( ...args );
			const hasResolved = resolvedCountryCodes.length
				? hasFinishedResolution( 'getAdsBudgetRecommendations', args )
				: false;

			return {
				data,
				hasResolved,
			};
		},
		[ resolvedCountryCodes, advertisingSource ]
	);
};

export default useBudgetRecommendation;
