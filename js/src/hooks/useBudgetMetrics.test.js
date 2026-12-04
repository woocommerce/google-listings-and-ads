/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import useBudgetMetrics from './useBudgetMetrics';

jest.mock( '@wordpress/data', () => ( {
	__esModule: true,
	useSelect: jest.fn(),
} ) );

jest.mock( './useCountryCodesForBudgetQuery', () =>
	jest.fn( ( countryCodes ) => countryCodes )
);

describe( 'useBudgetMetrics', () => {
	let getAdsBudgetMetrics;
	let hasFinishedResolution;

	beforeEach( () => {
		getAdsBudgetMetrics = jest.fn( () => ( { metrics: {} } ) );
		hasFinishedResolution = jest.fn( () => true );

		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getAdsBudgetMetrics,
				hasFinishedResolution,
			} ) )
		);
	} );

	it( 'passes the advertising source to the selector and the resolution check', () => {
		const countryCodes = [ 'US' ];

		renderHook( () => useBudgetMetrics( countryCodes, 15, 'product' ) );

		expect( getAdsBudgetMetrics ).toHaveBeenCalledWith(
			countryCodes,
			15,
			'product'
		);
		expect( hasFinishedResolution ).toHaveBeenCalledWith(
			'getAdsBudgetMetrics',
			[ countryCodes, 15, 'product' ]
		);
	} );

	it( 'keeps the same arguments as before without an advertising source', () => {
		const countryCodes = [ 'US' ];

		renderHook( () => useBudgetMetrics( countryCodes, 15 ) );

		expect( getAdsBudgetMetrics ).toHaveBeenCalledWith( countryCodes, 15 );
		expect( hasFinishedResolution ).toHaveBeenCalledWith(
			'getAdsBudgetMetrics',
			[ countryCodes, 15 ]
		);
	} );
} );
