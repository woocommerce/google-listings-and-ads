/**
 * Internal dependencies
 */
import { getAdsBudgetRecommendations, getAdsBudgetMetrics } from '../resolvers';
import TYPES from '../action-types';

// The adapters are covered elsewhere; pass the data through to keep the focus on the request and key.
jest.mock( '../adapters', () => ( {
	...jest.requireActual( '../adapters' ),
	adaptAdsBudgetRecommendation: jest.fn( ( data ) => data ),
	adaptAdsBudgetMetrics: jest.fn( ( data ) => data ),
} ) );

// Event recording needs the browser data layer, which isn't set up here.
jest.mock( '../controls', () => ( {
	...jest.requireActual( '../controls' ),
	recordGlaDataEvent: jest.fn( () => ( { type: 'RECORD_GLA_DATA_EVENT' } ) ),
} ) );

/**
 * Runs a resolver until it requests data, then resolves that request with the given response.
 *
 * @param {Generator} generator The resolver generator.
 * @param {Object} response The response to resume the generator with.
 * @return {{ path: string, action: Object }} The requested path and the returned action.
 */
function runResolver( generator, response ) {
	const fetchControl = generator.next().value;
	const { path } = fetchControl.options;

	let step = generator.next( response );
	while ( ! step.done ) {
		step = generator.next();
	}

	return { path, action: step.value };
}

function getQuery( path ) {
	return new URL( path, 'https://example.com' ).searchParams;
}

describe( 'getAdsBudgetRecommendations resolver', () => {
	const response = {
		data: {
			currency: 'USD',
			recommendations: [],
		},
	};

	it( 'sends the advertising source and stores the result under its own key', () => {
		const { path, action } = runResolver(
			getAdsBudgetRecommendations( [ 'US' ], 'page' ),
			response
		);

		expect( getQuery( path ).get( 'advertising_source' ) ).toBe( 'page' );
		expect( action ).toEqual(
			expect.objectContaining( {
				type: TYPES.RECEIVE_ADS_BUDGET_RECOMMENDATIONS,
				countryCodesKey: 'us::page',
			} )
		);
	} );

	it( 'leaves the advertising source out when not given', () => {
		const { path, action } = runResolver(
			getAdsBudgetRecommendations( [ 'US' ] ),
			response
		);

		expect( getQuery( path ).has( 'advertising_source' ) ).toBe( false );
		expect( action.countryCodesKey ).toBe( 'us' );
	} );
} );

describe( 'getAdsBudgetMetrics resolver', () => {
	const response = {
		data: {
			currency: 'USD',
			budget: 15,
			country: 'US',
			weekly_cost: 105,
			weekly_conversions: 2.2,
			weekly_conversions_value: 89.98,
		},
	};

	it( 'sends the advertising source and stores the result under its own key', () => {
		const { path, action } = runResolver(
			getAdsBudgetMetrics( [ 'US' ], 15, 'product' ),
			response
		);

		expect( getQuery( path ).get( 'advertising_source' ) ).toBe(
			'product'
		);
		expect( getQuery( path ).get( 'budget' ) ).toBe( '15' );
		expect( action ).toEqual(
			expect.objectContaining( {
				type: TYPES.RECEIVE_ADS_BUDGET_METRICS,
				key: 'us::15::product',
			} )
		);
	} );

	it( 'leaves the advertising source out when not given', () => {
		const { path, action } = runResolver(
			getAdsBudgetMetrics( [ 'US' ], 15 ),
			response
		);

		expect( getQuery( path ).has( 'advertising_source' ) ).toBe( false );
		expect( action.key ).toBe( 'us::15' );
	} );
} );
