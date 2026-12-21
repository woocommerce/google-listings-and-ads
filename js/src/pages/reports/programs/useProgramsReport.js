/**
 * External dependencies
 */
import { useSelect } from '@wordpress/data';
import { useMemo } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { STORE_KEY } from '~/data/constants';
import {
	getIdsFromQuery,
	aggregateIntervals,
	sumToPerformance,
	addBaseToPerformance,
} from '../utils';
import useUrlQuery from '~/hooks/useUrlQuery';
import useReportsAvailability from '~/hooks/useReportsAvailability';
import {
	FREE_LISTINGS_PROGRAM_ID,
	REPORT_PROGRAM_PARAM,
	glaData,
} from '~/constants';

const category = 'programs';
const emptyData = {
	free_listings: [],
	campaigns: [],
	intervals: [],
	totals: {},
	truncated: false,
	perPage: undefined,
};
/**
 * @type {import('~/data/selectors').ReportSchema}
 */
const emptyReport = {
	loaded: true,
	data: {},
	reportQuery: null,
};

/**
 * Gets `free` or `paid` report, or both.
 * Fetches according to queried params.
 * Returns uniform structure of `{free, paid}` reports, with dummy ones if applicable.
 *
 * @param  {Function} getReport Report selector.
 * @param  {Object} query Query parameters in the URL.
 * @param  {string} dateReference Which date range to use, 'primary' or 'secondary'.
 * @param  {boolean} hasMC Whether Merchant Center is set up or connected. The `free` report needs it.
 *
 * @return {{free: ProgramsReportSchema, paid: ProgramsReportSchema}} The fetched programs reports. A report that isn't fetched is an empty one.
 */
function getReports( getReport, query, dateReference, hasMC ) {
	const queriedPrograms = getIdsFromQuery( query[ REPORT_PROGRAM_PARAM ] );
	const containsFree =
		hasMC &&
		( queriedPrograms.length === 0 ||
			queriedPrograms.includes( FREE_LISTINGS_PROGRAM_ID ) );

	const containsPaid =
		queriedPrograms.length === 0 ||
		queriedPrograms.some( ( id ) => id !== FREE_LISTINGS_PROGRAM_ID );

	// TODO: ideally adsSetupComplete should be retrieved from API endpoint
	// and then put into wp-data.
	// With that in place, then we don't need to depend on glaData
	// which requires force reload using window.location.href.
	const shouldFetchPaid = containsPaid && glaData.adsSetupComplete;

	const result = {
		free:
			( containsFree &&
				getReport( category, 'free', query, dateReference ) ) ||
			emptyReport,
		paid:
			( shouldFetchPaid &&
				getReport( category, 'paid', query, dateReference ) ) ||
			emptyReport,
	};
	return result;
}

/**
 * @typedef { import("~/data/utils").ReportFieldsSchema } ReportFieldsSchema
 * @typedef { import("~/data/utils").PerformanceData } PerformanceData
 * @typedef { import("../index.js").ProgramsReportData } ProgramsReportData
 * @typedef { import("../index.js").ProgramsReportSchema } ProgramsReportSchema
 */

/**
 * Get programs report data.
 * Query parameters will be parsed from the URL by this hook.
 *
 * @return {ProgramsReportSchema} The fetched programs report data and its status.
 */
export default function useProgramsReport() {
	const query = useUrlQuery();
	const { hasMC } = useReportsAvailability();
	const { paid, free } = useSelect(
		( select ) => {
			const { getReport } = select( STORE_KEY );
			return getReports( getReport, query, 'primary', hasMC );
		},
		[ query, hasMC ]
	);
	const loaded = paid.loaded && free.loaded;
	// Assume paid being a superset.
	const reportQuery = paid.reportQuery || free.reportQuery;
	const expectedFreeFields = free.reportQuery?.fields;

	// Memoize expensive aggregation of intervals, and merging of
	const data = useMemo( () => {
		const freeData = free.data;
		const paidData = paid.data;
		// We return empty data when partials are still being loaded.
		// That saves some computations.
		// Alternatively, we could consider UI where chunks of loaded data are being shown.
		if ( ! loaded || ! paidData || ! freeData ) {
			return emptyData;
		}

		return {
			freeListings: freeData.free_listings || emptyData.free_listings,
			campaigns: paidData.campaigns || emptyData.campaigns,
			intervals:
				aggregateIntervals( paidData.intervals, freeData.intervals ) ||
				emptyData.intervals,
			// Translate totals to performance, sum free+paid, mark missing if applicable.
			totals: sumToPerformance(
				paidData.totals,
				freeData.totals,
				expectedFreeFields
			),
			// Only the paid (Ads) report can flag a partial table.
			truncated: Boolean( paidData.truncated ),
			perPage: paidData.per_page,
		};
	}, [ loaded, paid.data, free.data, expectedFreeFields ] );

	return {
		loaded,
		reportQuery,
		data,
	};
}

/**
 * Get programs report totals, from the previous period.
 *
 * @param {Object} query URL query to be forwarded to `getReport`.
 *
 * @return {{loaded: boolean, data: PerformanceData}} Loaded flag, and eventually the fetched data.
 */
function usePreviousTotals( query ) {
	const { hasMC } = useReportsAvailability();
	const { paid, free } = useSelect(
		( select ) => {
			const { getReport } = select( STORE_KEY );
			return getReports( getReport, query, 'secondary', hasMC );
		},
		[ query, hasMC ]
	);
	const loaded = paid.loaded && free.loaded;
	const expectedFreeFields = free.reportQuery?.fields;

	const data = useMemo( () => {
		const freeData = free.data;
		const paidData = paid.data;
		// We return empty data when partials are still being loaded.
		// That saves some computations.
		// Alternatively, we could consider UI where chunks of loaded data are being shown.
		if ( ! loaded || ! paidData || ! freeData ) {
			return emptyData.totals;
		}

		return sumToPerformance(
			paidData.totals,
			freeData.totals,
			expectedFreeFields
		);
	}, [ loaded, paid.data, free.data, expectedFreeFields ] );

	return {
		loaded,
		data,
	};
}

export function usePerformanceReport( totals ) {
	const query = useUrlQuery();
	const { loaded, data: previousTotals } = usePreviousTotals( query );

	const performance = useMemo( () => {
		if ( ! loaded ) {
			return totals;
		}

		return addBaseToPerformance( totals, previousTotals );
	}, [ loaded, previousTotals, totals ] );

	return {
		loaded,
		data: performance,
	};
}
