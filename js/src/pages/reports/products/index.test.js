/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import ProductsReportPage from '.';
import useProductsReport from './useProductsReport';

jest.mock( '@woocommerce/navigation', () => ( {
	getQuery: () => ( {} ),
	getHistory: jest.fn(),
	getNewPath: jest.fn(),
	getPath: jest.fn(),
} ) );
jest.mock( './useProductsReport', () => jest.fn() );
jest.mock( '~/hooks/useAdsCampaigns', () => () => ( {
	loaded: true,
	data: [ { status: 'enabled' } ],
} ) );
jest.mock( '../useMetricsWithFormatter', () => ( metrics ) => metrics );
jest.mock( '~/components/app-spinner', () => () => null );
jest.mock( '~/components/different-currency-notice', () => () => null );
jest.mock( '~/components/main-page-header', () => () => null );
jest.mock( '~/components/gtin-migration-banner', () => () => null );
jest.mock( './products-report-filters', () => () => null );
jest.mock( '../summary-section', () => () => null );
jest.mock( '../chart-section', () => () => null );
jest.mock( './compare-products-table-card', () => () => null );
jest.mock( '../reports-navigation', () => () => null );
jest.mock( '../partial-data-notice', () => ( { perPage } ) => (
	<div>Partial data notice: { perPage }</div>
) );

/**
 * Mock the products report data.
 *
 * @param {Object} data Extra report data.
 */
const mockProductsReport = ( data ) => {
	useProductsReport.mockReturnValue( {
		loaded: true,
		data: {
			totals: {},
			intervals: [],
			products: [],
			...data,
		},
	} );
};

describe( 'ProductsReportPage', () => {
	it( 'shows the partial data notice with the row limit when the table is truncated', () => {
		mockProductsReport( { truncated: true, perPage: 200 } );

		render( <ProductsReportPage /> );

		expect(
			screen.getByText( 'Partial data notice: 200' )
		).toBeInTheDocument();
	} );

	it( 'does not show the partial data notice when the table is complete', () => {
		mockProductsReport( { truncated: false } );

		render( <ProductsReportPage /> );

		expect(
			screen.queryByText( /Partial data notice/ )
		).not.toBeInTheDocument();
	} );
} );
