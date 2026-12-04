/**
 * Internal dependencies
 */
import { productsFilter, getFiltersQuery } from './filterConfig';

const variationsFilter = productsFilter.find(
	( filter ) => filter.param === 'filter-variations'
);

describe( 'Products report variations filter', () => {
	const baseQuery = {
		filter: 'single-product',
		'is-variable': true,
	};

	it( 'is shown for a single numeric variable product', () => {
		expect(
			variationsFilter.showFilters( { ...baseQuery, products: '42' } )
		).toBe( true );
	} );

	it.each( [
		'1/../../../wc/gla/jetpack/connected?x=',
		'1/../../../wp/v2/users?_method=POST&username=poc',
		'42,43',
		'',
		undefined,
	] )( 'is hidden when `products` is %p', ( products ) => {
		// WooCommerce's variations autocompleter would put this value into a REST path.
		expect(
			variationsFilter.showFilters( { ...baseQuery, products } )
		).toBeFalsy();
	} );

	it( 'is hidden for a product that is not variable', () => {
		expect(
			variationsFilter.showFilters( {
				...baseQuery,
				products: '42',
				'is-variable': false,
			} )
		).toBeFalsy();
	} );
} );

describe( 'getFiltersQuery', () => {
	const compareQuery = {
		filter: 'single-product',
		'filter-variations': 'compare-variations',
		variations: '7,8',
	};

	it( 'keeps the variation filter for a single numeric variable product', () => {
		const query = getFiltersQuery(
			{ ...compareQuery, products: '42' },
			{ isVariable: true, hasPaidSource: false }
		);

		expect( query ).toMatchObject( {
			products: '42',
			'filter-variations': 'compare-variations',
			'is-variable': true,
			hasPaidSource: false,
		} );
	} );

	it.each( [
		'1/../../../wc/gla/jetpack/connected?x=',
		'42,43',
		[ '1/../x' ],
	] )(
		'drops the variation filter when `products` is %p, so the Compare Variations card is not rendered',
		( products ) => {
			// Even if `isVariable` were true, a crafted `products` value must not keep the card.
			const query = getFiltersQuery(
				{ ...compareQuery, products },
				{ isVariable: true, hasPaidSource: false }
			);

			expect( query ).not.toHaveProperty( 'filter-variations' );
			expect( query.products ).toEqual( products );
		}
	);

	it( 'drops the variation filter when the product is not variable', () => {
		const query = getFiltersQuery(
			{ ...compareQuery, products: '42' },
			{ isVariable: false, hasPaidSource: true }
		);

		expect( query ).not.toHaveProperty( 'filter-variations' );
		expect( query.hasPaidSource ).toBe( true );
	} );
} );
