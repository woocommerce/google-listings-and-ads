/**
 * Internal dependencies
 */
import {
	getNotifications,
	hasAppliedCYOIncentive,
	getAdsBudgetRecommendations,
	getAdsBudgetMetrics,
} from '../selectors';

describe( 'getAdsBudgetRecommendations', () => {
	const state = {
		ads: {
			budgetRecommendations: {
				us: { recommendedDailyBudget: 10 },
				'us::product': { recommendedDailyBudget: 20 },
				'us::page': { recommendedDailyBudget: 30 },
			},
		},
	};

	it( 'reads the data stored without an advertising source', () => {
		expect( getAdsBudgetRecommendations( state, [ 'US' ] ) ).toEqual( {
			recommendedDailyBudget: 10,
		} );
	} );

	it( 'reads each advertising source apart', () => {
		expect(
			getAdsBudgetRecommendations( state, [ 'US' ], 'product' )
		).toEqual( { recommendedDailyBudget: 20 } );
		expect(
			getAdsBudgetRecommendations( state, [ 'US' ], 'page' )
		).toEqual( { recommendedDailyBudget: 30 } );
	} );

	it( 'returns null when the source has not been fetched', () => {
		expect( getAdsBudgetRecommendations( state, [ 'CA' ], 'page' ) ).toBe(
			null
		);
	} );
} );

describe( 'getAdsBudgetMetrics', () => {
	const state = {
		ads: {
			budgetMetrics: {
				'us::15': { budget: 15, source: 'default' },
				'us::15::page': { budget: 15, source: 'page' },
			},
		},
	};

	it( 'reads the data stored without an advertising source', () => {
		expect( getAdsBudgetMetrics( state, [ 'US' ], 15 ) ).toEqual( {
			budget: 15,
			source: 'default',
		} );
	} );

	it( 'reads the data stored for an advertising source', () => {
		expect( getAdsBudgetMetrics( state, [ 'US' ], 15, 'page' ) ).toEqual( {
			budget: 15,
			source: 'page',
		} );
		expect( getAdsBudgetMetrics( state, [ 'US' ], 15, 'product' ) ).toBe(
			null
		);
	} );
} );

describe( 'getNotifications', () => {
	it( 'returns state.notifications when present', () => {
		const notifications = [
			{ id: 'notif-1', triggered_at: 1000 },
			{ id: 'notif-2', triggered_at: 2000 },
		];

		expect( getNotifications( { notifications } ) ).toEqual(
			notifications
		);
	} );

	it( 'returns empty array when state.notifications is undefined', () => {
		expect( getNotifications( {} ) ).toEqual( [] );
	} );

	it( 'returns empty array when state.notifications is null', () => {
		expect( getNotifications( { notifications: null } ) ).toEqual( [] );
	} );
} );

describe( 'hasAppliedCYOIncentive', () => {
	it( 'returns the flag from the incentives response', () => {
		expect(
			hasAppliedCYOIncentive( {
				ads: { cyo_incentives: { has_applied_incentive: true } },
			} )
		).toBe( true );
	} );

	it( 'returns false when the incentives are not fetched yet', () => {
		expect(
			hasAppliedCYOIncentive( { ads: { cyo_incentives: {} } } )
		).toBe( false );
	} );
} );
