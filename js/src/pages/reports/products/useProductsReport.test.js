/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import useProductsReport from './useProductsReport';
import useUrlQuery from '~/hooks/useUrlQuery';

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn(),
} ) );
jest.mock( '~/hooks/useUrlQuery' );

/**
 * Build a loaded products report.
 *
 * @param {Object} [data] Extra report data.
 * @return {Object} The report.
 */
const buildReport = ( data = {} ) => ( {
	loaded: true,
	reportQuery: { fields: [ 'clicks' ] },
	data: {
		products: [ { id: 'gla_1', subtotals: { clicks: 4 } } ],
		intervals: [],
		totals: { clicks: 4 },
		...data,
	},
} );

describe( 'useProductsReport', () => {
	let reports;

	beforeEach( () => {
		useUrlQuery.mockReturnValue( {} );

		const getReport = ( category, type, query, dateReference ) =>
			reports[ dateReference ];
		useSelect.mockImplementation( ( cb ) => cb( () => ( { getReport } ) ) );
	} );

	it( 'passes on the truncated flag and row limit of the primary report', () => {
		reports = {
			primary: buildReport( { truncated: true, per_page: 200 } ),
			secondary: buildReport(),
		};

		const { result } = renderHook( () => useProductsReport( 'paid' ) );

		expect( result.current.data.truncated ).toBe( true );
		expect( result.current.data.perPage ).toBe( 200 );
	} );

	it( 'is not truncated when the report has no truncated flag, like the free report', () => {
		reports = {
			primary: buildReport(),
			secondary: buildReport(),
		};

		const { result } = renderHook( () => useProductsReport( 'free' ) );

		expect( result.current.data.truncated ).toBe( false );
		expect( result.current.data.perPage ).toBeUndefined();
	} );

	it( 'is not truncated while the reports are loading', () => {
		reports = {
			primary: { loaded: false, data: null, reportQuery: null },
			secondary: buildReport(),
		};

		const { result } = renderHook( () => useProductsReport( 'paid' ) );

		expect( result.current.loaded ).toBe( false );
		expect( result.current.data.truncated ).toBe( false );
	} );
} );
