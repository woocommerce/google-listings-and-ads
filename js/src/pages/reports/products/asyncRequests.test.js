/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { getVariationLabels, isSingleProductId } from './asyncRequests';

jest.mock( '@wordpress/api-fetch', () =>
	jest.fn( () => Promise.resolve( [] ) )
);

describe( 'getVariationLabels', () => {
	beforeEach( () => {
		apiFetch.mockClear();
	} );

	it( 'requests the variations of the given product ID', async () => {
		await getVariationLabels( '7,8', { products: '42' } );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toBe(
			'/wc-analytics/products/42/variations?include=7%2C8&per_page=2'
		);
	} );

	it.each( [
		'1/../../../wp/v2/users?_method=POST&username=poc',
		'1?_method=POST',
		'1,2',
		'42\n',
		'\uFF11',
		[ '1', '2' ],
		'abc',
		'',
	] )(
		'requests all variations when the products query is %p',
		async ( products ) => {
			await getVariationLabels( '7', { products } );

			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
			expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toBe(
				'/wc-analytics/variations?include=7&per_page=1'
			);
		}
	);

	it( 'requests the variations of a product ID parsed as a single-item array', async () => {
		await getVariationLabels( '7', { products: [ '42' ] } );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toBe(
			'/wc-analytics/products/42/variations?include=7&per_page=1'
		);
	} );

	it( 'requests all variations when no product is specified', async () => {
		await getVariationLabels( '7', {} );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].path ).toBe(
			'/wc-analytics/variations?include=7&per_page=1'
		);
	} );
} );

describe( 'isSingleProductId', () => {
	it.each( [ '42', [ '42' ] ] )(
		'accepts a single numeric product ID: %p',
		( products ) => {
			expect( isSingleProductId( products ) ).toBe( true );
		}
	);

	it.each( [
		'1/../../../wc/gla/jetpack/connected?x=',
		'1%2F..%2Fvariations',
		'42,43',
		'42 ',
		'-1',
		'1e3',
		'',
		undefined,
		null,
		42,
		[ '1/../../../wc/gla/jetpack/connected?x=' ],
		[ '42', '43' ],
		[],
	] )( 'rejects %p', ( products ) => {
		expect( isSingleProductId( products ) ).toBe( false );
	} );
} );
