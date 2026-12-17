/*
 * A plain comment, not a JSDoc block: Jest reads either, and JSDoc lint rules reject these tags.
 *
 * @jest-environment ./js/src/tests/timezone-environment.js
 * @jest-environment-options {"timezone": "America/Santiago"}
 */

/**
 * Internal dependencies
 */
import { generateDateRange, getChartDates } from './utils';

// America/Santiago is behind UTC, and daylight saving time starts there at midnight:
// on 6 September 2026, local time jumps from 23:59:59 on the 5th to 01:00 on the 6th.
describe( 'Report dates in America/Santiago', () => {
	it( 'runs in America/Santiago', () => {
		expect( Intl.DateTimeFormat().resolvedOptions().timeZone ).toBe(
			'America/Santiago'
		);
	} );

	it( 'does not move dates to the previous day', () => {
		expect( generateDateRange( '2026-10-30', '2026-11-02' ) ).toEqual( [
			'2026-10-30',
			'2026-10-31',
			'2026-11-01',
			'2026-11-02',
		] );
	} );

	it( 'keeps every day across the start of daylight saving time', () => {
		expect( generateDateRange( '2026-09-05', '2026-09-08' ) ).toEqual( [
			'2026-09-05',
			'2026-09-06',
			'2026-09-07',
			'2026-09-08',
		] );
	} );

	it( 'keeps every chart date across the start of daylight saving time', () => {
		const query = {
			period: 'custom',
			compare: 'previous_year',
			after: '2026-09-05',
			before: '2026-09-08',
		};
		const intervals = [ { interval: '2026-09-06' } ];

		expect( getChartDates( intervals, query ) ).toEqual( [
			'2026-09-05',
			'2026-09-06',
			'2026-09-07',
			'2026-09-08',
		] );
	} );
} );
