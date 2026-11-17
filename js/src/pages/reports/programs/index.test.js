/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import ProgramsReport from '.';
import useProgramsReport from './useProgramsReport';

jest.mock( '@woocommerce/navigation', () => ( {
	getQuery: () => ( {} ),
} ) );
jest.mock( './useProgramsReport', () => ( {
	__esModule: true,
	default: jest.fn(),
	usePerformanceReport: () => ( { loaded: false, data: {} } ),
} ) );
jest.mock( '../useMetricsWithFormatter', () => ( metrics ) => metrics );
jest.mock( '~/components/different-currency-notice', () => () => null );
jest.mock( '~/components/main-page-header', () => () => null );
jest.mock( '~/components/gtin-migration-banner', () => () => null );
jest.mock( './programs-report-filters', () => () => null );
jest.mock( '../summary-section', () => () => null );
jest.mock( '../chart-section', () => () => null );
jest.mock( './compare-programs-table-card', () => () => null );
jest.mock( '../reports-navigation', () => () => null );
jest.mock( '../partial-data-notice', () => ( { perPage } ) => (
	<div>Partial data notice: { perPage }</div>
) );

/**
 * Mock the programs report data.
 *
 * @param {Object} data Extra report data.
 */
const mockProgramsReport = ( data ) => {
	useProgramsReport.mockReturnValue( {
		loaded: true,
		reportQuery: { fields: [ 'clicks' ], orderby: 'clicks', order: 'desc' },
		data: {
			totals: {},
			intervals: [],
			freeListings: [],
			campaigns: [],
			...data,
		},
	} );
};

describe( 'ProgramsReport', () => {
	it( 'shows the partial data notice with the row limit when the table is truncated', () => {
		mockProgramsReport( { truncated: true, perPage: 200 } );

		render( <ProgramsReport /> );

		expect(
			screen.getByText( 'Partial data notice: 200' )
		).toBeInTheDocument();
	} );

	it( 'does not show the partial data notice when the table is complete', () => {
		mockProgramsReport( { truncated: false } );

		render( <ProgramsReport /> );

		expect(
			screen.queryByText( /Partial data notice/ )
		).not.toBeInTheDocument();
	} );
} );
