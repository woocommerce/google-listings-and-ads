/**
 * External dependencies
 */
import { getQueryArgs } from '@wordpress/url';

/**
 * Internal dependencies
 */
import {
	addReferrerParams,
	getAccountAwareUrl,
	getAccountsSettingsUrl,
	getReportsUrl,
	getScheduledActionsUrl,
	getSearchConsolePropertyUrl,
	getSearchConsolePerformanceReportUrl,
} from '~/utils/urls';

describe( 'getReportsUrl', () => {
	it( 'returns the reports URL', () => {
		expect( getQueryArgs( getReportsUrl() ) ).toEqual( {
			page: 'wc-admin',
			path: '/google/reports',
		} );
	} );

	it( 'adds the given query args, such as the report to open', () => {
		expect(
			getQueryArgs( getReportsUrl( { reportKey: 'search-console' } ) )
		).toEqual( {
			page: 'wc-admin',
			path: '/google/reports',
			reportKey: 'search-console',
		} );
	} );
} );

describe( 'getAccountsSettingsUrl', () => {
	it( 'returns the accounts settings URL', () => {
		expect( getQueryArgs( getAccountsSettingsUrl() ) ).toEqual( {
			page: 'wc-admin',
			path: '/google/settings',
			section: 'accounts',
		} );
	} );

	it( 'adds extra query args, without letting them override the section', () => {
		const url = getAccountsSettingsUrl( {
			'focus-account-card': 'search-console',
			section: 'general',
		} );

		expect( getQueryArgs( url ) ).toEqual( {
			page: 'wc-admin',
			path: '/google/settings',
			section: 'accounts',
			'focus-account-card': 'search-console',
		} );
	} );
} );

describe( 'getScheduledActionsUrl', () => {
	it( 'returns the Scheduled Actions URL filtered by the search, newest first', () => {
		expect( getScheduledActionsUrl( 'migrate_mpn' ) ).toBe(
			'admin.php?page=wc-status&tab=action-scheduler&s=migrate_mpn&orderby=schedule&order=desc'
		);
	} );
} );

describe( 'getAccountAwareUrl', () => {
	it( 'wraps the destination URL in an accountchooser redirect for the given email', () => {
		expect(
			getAccountAwareUrl(
				'https://example.com/report',
				'merchant@example.com'
			)
		).toBe(
			'https://accounts.google.com/accountchooser?continue=https%3A%2F%2Fexample.com%2Freport&Email=merchant%40example.com'
		);
	} );

	it( 'returns the destination URL unwrapped when email is missing', () => {
		expect(
			getAccountAwareUrl( 'https://example.com/report', undefined )
		).toBe( 'https://example.com/report' );
	} );

	it( 'returns an empty destination URL unwrapped, even when email is known', () => {
		expect( getAccountAwareUrl( '', 'merchant@example.com' ) ).toBe( '' );
		expect(
			getAccountAwareUrl( undefined, 'merchant@example.com' )
		).toBeUndefined();
	} );
} );

describe( 'getSearchConsolePropertyUrl', () => {
	it( "builds the Search Console URL for the property's siteUrl", () => {
		expect( getSearchConsolePropertyUrl( 'https://example.com/' ) ).toBe(
			'https://search.google.com/search-console?resource_id=https%3A%2F%2Fexample.com%2F'
		);
	} );

	it( 'returns null when siteUrl is not set', () => {
		expect( getSearchConsolePropertyUrl( undefined ) ).toBeNull();
	} );
} );

describe( 'getSearchConsolePerformanceReportUrl', () => {
	it( "builds the Search Console Performance report URL for the property's siteUrl", () => {
		expect(
			getSearchConsolePerformanceReportUrl( 'https://example.com/' )
		).toBe(
			'https://search.google.com/search-console/performance/search-analytics?resource_id=https%3A%2F%2Fexample.com%2F'
		);
	} );

	it( 'scopes the report by breakdown and number of days when given', () => {
		expect(
			getSearchConsolePerformanceReportUrl( 'https://example.com/', {
				breakdown: 'query',
				days: 28,
			} )
		).toBe(
			'https://search.google.com/search-console/performance/search-analytics?resource_id=https%3A%2F%2Fexample.com%2F&breakdown=query&num_of_days=28'
		);
	} );

	it( 'filters the report to pages whose URL contains the given text', () => {
		expect(
			getSearchConsolePerformanceReportUrl( 'https://example.com/', {
				breakdown: 'page',
				days: 28,
				pageContains: '/product/',
			} )
		).toBe(
			'https://search.google.com/search-console/performance/search-analytics?resource_id=https%3A%2F%2Fexample.com%2F&breakdown=page&num_of_days=28&page=*%2Fproduct%2F'
		);
	} );

	it( 'returns null when siteUrl is not set', () => {
		expect( getSearchConsolePerformanceReportUrl( undefined ) ).toBeNull();
	} );
} );

describe( 'addReferrerParams', () => {
	it( 'appends referrer_type and referrer_id query params to the given href', () => {
		expect(
			addReferrerParams( '/onboarding', 'in_product_placements', 'foo' )
		).toBe(
			'/onboarding?referrer_type=in_product_placements&referrer_id=foo'
		);
	} );

	it( 'preserves existing query params on the href', () => {
		expect(
			addReferrerParams(
				'/onboarding?foo=bar',
				'in_product_placements',
				'baz'
			)
		).toBe(
			'/onboarding?foo=bar&referrer_type=in_product_placements&referrer_id=baz'
		);
	} );
} );
