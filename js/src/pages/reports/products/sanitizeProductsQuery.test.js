/**
 * Internal dependencies
 */
import {
	isValidProductIds,
	sanitizeProductsQuery,
} from './sanitizeProductsQuery';

describe( 'isValidProductIds', () => {
	it.each( [ '42', '1,2,3', [ '42' ], [ '1', '2' ] ] )(
		'accepts %p',
		( products ) => {
			expect( isValidProductIds( products ) ).toBe( true );
		}
	);

	it.each( [
		'1/../../../wc/gla/jetpack/connected?x=',
		'1%2F..%2Fvariations',
		'1,',
		',1',
		'1,,2',
		'1, 2',
		'-1',
		'',
		[ '1/../x' ],
		[],
		undefined,
		null,
		42,
	] )( 'rejects %p', ( products ) => {
		expect( isValidProductIds( products ) ).toBe( false );
	} );
} );

describe( 'sanitizeProductsQuery', () => {
	const baseQuery = {
		page: 'wc-admin',
		path: '/google/reports',
		reportKey: 'products',
		period: 'month',
	};

	it( 'returns null when there is no products value', () => {
		expect( sanitizeProductsQuery( baseQuery ) ).toBeNull();
	} );

	it.each( [ '42', '1,2,3' ] )(
		'returns null for valid products %p',
		( products ) => {
			expect(
				sanitizeProductsQuery( {
					...baseQuery,
					filter: 'single-product',
					products,
				} )
			).toBeNull();
		}
	);

	it( 'removes an invalid products value and the filters that depend on it', () => {
		const sanitized = sanitizeProductsQuery( {
			...baseQuery,
			filter: 'single-product',
			products: '1/../../../wc/gla/jetpack/connected?x=',
			'filter-variations': 'compare-variations',
			variations: '7,8',
		} );

		expect( sanitized ).toEqual( baseQuery );
	} );

	it( 'keeps a filter that does not depend on products', () => {
		const sanitized = sanitizeProductsQuery( {
			...baseQuery,
			filter: 'all',
			products: '1/../x',
		} );

		expect( sanitized ).toEqual( { ...baseQuery, filter: 'all' } );
	} );

	it( 'does not change the query it was given', () => {
		const query = {
			...baseQuery,
			filter: 'compare-products',
			products: '1/../x',
		};

		sanitizeProductsQuery( query );

		expect( query.products ).toBe( '1/../x' );
	} );
} );
