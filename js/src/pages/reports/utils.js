/**
 * External dependencies
 */
import { format } from '@wordpress/date';
import { getCurrentDates } from '@woocommerce/date';

/**
 * Internal dependencies
 */
import {
	paidFields,
	fieldsToPerformance,
	MISSING_FREE_LISTINGS_DATA,
} from '~/data/utils';

/**
 * Get an array of unique IDs from a comma-separated query parameter.
 * We cannot use '@woocommerce/navigation.getIdsFromQuery' as it does not support `0` as an Id
 * https://github.com/woocommerce/woocommerce-admin/issues/6980
 *
 * @param {string} [queryString=''] string value extracted from URL.
 * @return {Array} List of IDs converted to numbers.
 */
export function getIdsFromQuery( queryString = '' ) {
	return [
		...new Set(
			// Return only unique ids.
			queryString
				.split( ',' )
				.map( ( id ) => parseInt( id, 10 ) )
				.filter( ( id ) => ! isNaN( id ) )
		),
	];
}

/**
 * @typedef {import("./index").IntervalsData} IntervalsData
 * @typedef {import('./index').PerformanceData} PerformanceData
 * @typedef {import("./index").TotalsData} TotalsData
 * @typedef {import("./chart-section").ChartComparison} ChartComparison
 */

/**
 * Sums given properties of two objects.
 *
 * @param {Array<string>} metrics Array of property keys.
 * @param {Object} [totals1={}]
 * @param {Object} [totals2={}]
 *
 * @return {Object} New object with given properties.
 */
function sumProperties( metrics, totals1 = {}, totals2 = {} ) {
	return metrics.reduce( ( sum, metric ) => {
		sum[ metric ] = ( totals1[ metric ] || 0 ) + ( totals2[ metric ] || 0 );
		return sum;
	}, {} );
}

/**
 * Aggregate and sort intervals.
 * Sums paid+free subtotals if they overlap.
 *
 * @param {Array<IntervalsData>} [intervals1]
 * @param {Array<IntervalsData>} [intervals2]
 * @return {Array<IntervalsData>|null} Aggregated intervals. `null` if both intervals are not provided.
 */
export function aggregateIntervals( intervals1, intervals2 ) {
	// Return early if there is nothing to merge.
	if ( ! intervals2 ) {
		return intervals1 || null;
	} else if ( ! intervals1 ) {
		return intervals2;
	}
	// Convert to Map object
	// Consider doing it on serverside
	const intervals1Map = new Map(
		intervals1.map( ( item ) => [ item.interval, item.subtotals ] )
	);
	const intervals2Map = new Map(
		intervals2.map( ( item ) => [ item.interval, item.subtotals ] )
	);
	const allIntervals = [
		...new Set( [ ...intervals1Map.keys(), ...intervals2Map.keys() ] ),
	].sort();
	// We assume subtotals has the consistent schema across all intervals, and the `paidFields` is the superset.
	const result = allIntervals.map( ( interval ) => ( {
		interval,
		subtotals: sumProperties(
			paidFields,
			intervals1Map.get( interval ),
			intervals2Map.get( interval )
		),
	} ) );
	return result;
}

/**
 * Maps given totals to performance object,
 * sums paid+free if applicable,
 * flag `missingFreeListingsData` if expected.
 *
 * @param {TotalsData} [paidTotals]
 * @param {TotalsData} [freeTotals]
 * @param {Array<string>} [expectedFreeFields]
 *
 * @return {PerformanceData} New performance object with sum of totals.
 */
export function sumToPerformance(
	paidTotals,
	freeTotals = {},
	expectedFreeFields
) {
	const metrics = paidTotals ? Object.keys( paidTotals ) : expectedFreeFields;
	paidTotals = paidTotals || {};

	return metrics.reduce( ( acc, key ) => {
		let missingFreeListingsData = MISSING_FREE_LISTINGS_DATA.NONE;
		let value = paidTotals[ key ];

		if ( expectedFreeFields ) {
			if ( ! expectedFreeFields.includes( key ) ) {
				// We do not expect free to come.
				missingFreeListingsData = MISSING_FREE_LISTINGS_DATA.FOR_METRIC;
			} else if ( freeTotals[ key ] === undefined ) {
				// We expected free data to come, but there is none.
				missingFreeListingsData =
					MISSING_FREE_LISTINGS_DATA.FOR_REQUEST;
			} else {
				// There is product feed data, sum with paid one.
				// `freeTotals` doesn't have fallback because it will only be number or undefined type,
				// and the undefined has been checked above.
				value = ( paidTotals[ key ] || 0 ) + freeTotals[ key ];
			}
		}

		return {
			...acc,
			[ key ]: fieldsToPerformance(
				value,
				undefined,
				missingFreeListingsData
			),
		};
	}, {} );
}

/**
 * @param {PerformanceData} performance Current values.
 * @param {PerformanceData} base Values from the previous date.
 * @return {PerformanceData} New object with filled deltas and prevValues.
 */
export function addBaseToPerformance( performance, base ) {
	return Object.keys( performance ).reduce(
		( acc, key ) => ( {
			...acc,
			[ key ]: fieldsToPerformance(
				performance[ key ].value,
				base[ key ]?.value,
				performance[ key ].missingFreeListingsData
			),
		} ),
		{}
	);
}

/**
 * Builds the data points of a chart that plots a period next to its comparison period.
 *
 * The two periods are matched by position, so the comparison period's intervals must already
 * line up with `intervals`. A comparison point that is missing is plotted as 0.
 *
 * @param {Array<IntervalsData>} intervals Intervals data of the selected period.
 * @param {ChartComparison} comparison Intervals data, totals and labels of the comparison period.
 * @param {string} key Key of the metric to plot.
 * @param {number} [valueScale] Factor to multiply each plotted value by. Defaults to 1.
 * @return {Array<Object>} One data point per interval, holding the `primary` and `secondary` values.
 */
export function getComparisonChartData(
	intervals,
	comparison,
	key,
	valueScale = 1
) {
	return intervals.map( ( primary, index ) => {
		const secondary = comparison.intervals[ index ];
		const date = `${ primary.interval }T00:00:00`;

		return {
			date,
			primary: {
				label: comparison.labels.primary,
				value: ( primary.subtotals[ key ] ?? 0 ) * valueScale,
				labelDate: date,
			},
			secondary: {
				label: comparison.labels.secondary,
				value: ( secondary?.subtotals[ key ] ?? 0 ) * valueScale,
				labelDate: secondary
					? `${ secondary.interval }T00:00:00`
					: undefined,
			},
		};
	} );
}

/**
 * Utility to generate all dates between start and end (inclusive)
 *
 * @param {string} start - Start date in YYYY-MM-DD format.
 * @param {string} end - End date in YYYY-MM-DD format.
 * @return {string[]} Array of date strings in YYYY-MM-DD format.
 */
export function generateDateRange( start, end ) {
	const dates = [];
	// Parse as local dates at noon. `new Date( 'YYYY-MM-DD' )` is UTC midnight, which formats
	// as the previous day in timezones behind UTC. Local midnight doesn't work either: where
	// daylight saving time starts at midnight (e.g. America/Santiago), that midnight doesn't
	// exist, so the date moves to 01:00 and the last day of the range is dropped. No timezone
	// changes its clocks at noon.
	const toLocalDate = ( value ) => {
		const [ year, month, day ] = value.split( '-' ).map( Number );
		return new Date( year, month - 1, day, 12 );
	};
	const current = toLocalDate( start );
	const endDate = toLocalDate( end );

	while ( current <= endDate ) {
		dates.push( format( 'Y-m-d', current ) );
		current.setDate( current.getDate() + 1 );
	}
	return dates;
}

/**
 * Get every date the chart should show: the whole selected date range, so days without
 * data at either end of the range still appear (the reports API returns no row for them).
 * The range is widened if any interval falls outside it.
 *
 * @param {Array<IntervalsData>} intervals Report's intervals data, sorted by date.
 * @param {Object} query Query parameters in the URL, holding the selected date range.
 * @return {string[]} Dates in YYYY-MM-DD format.
 */
export function getChartDates( intervals, query ) {
	const { primary } = getCurrentDates( query );
	const after = format( 'Y-m-d', primary.after );
	const before = format( 'Y-m-d', primary.before );
	const firstInterval = intervals[ 0 ].interval;
	const lastInterval = intervals[ intervals.length - 1 ].interval;

	return generateDateRange(
		firstInterval < after ? firstInterval : after,
		lastInterval > before ? lastInterval : before
	);
}
