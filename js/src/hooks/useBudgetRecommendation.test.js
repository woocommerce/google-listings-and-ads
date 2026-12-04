/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import useBudgetRecommendation from './useBudgetRecommendation';

jest.mock( '@wordpress/data', () => ( {
	__esModule: true,
	useSelect: jest.fn(),
} ) );

jest.mock( './useCountryCodesForBudgetQuery', () =>
	jest.fn( ( countryCodes ) => countryCodes )
);

describe( 'useBudgetRecommendation', () => {
	let getAdsBudgetRecommendations;
	let hasFinishedResolution;

	beforeEach( () => {
		getAdsBudgetRecommendations = jest.fn( () => ( { recommended: {} } ) );
		hasFinishedResolution = jest.fn( () => true );

		useSelect.mockImplementation( ( callback ) =>
			callback( () => ( {
				getAdsBudgetRecommendations,
				hasFinishedResolution,
			} ) )
		);
	} );

	it( 'passes the advertising source to the selector and the resolution check', () => {
		const countryCodes = [ 'US' ];

		renderHook( () => useBudgetRecommendation( countryCodes, 'page' ) );

		expect( getAdsBudgetRecommendations ).toHaveBeenCalledWith(
			countryCodes,
			'page'
		);
		expect( hasFinishedResolution ).toHaveBeenCalledWith(
			'getAdsBudgetRecommendations',
			[ countryCodes, 'page' ]
		);
	} );

	it( 'keeps the same arguments as before without an advertising source', () => {
		const countryCodes = [ 'US' ];

		renderHook( () => useBudgetRecommendation( countryCodes ) );

		expect( getAdsBudgetRecommendations ).toHaveBeenCalledWith(
			countryCodes
		);
		expect( hasFinishedResolution ).toHaveBeenCalledWith(
			'getAdsBudgetRecommendations',
			[ countryCodes ]
		);
	} );
} );
