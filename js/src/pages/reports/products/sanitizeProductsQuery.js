/**
 * Products report filter values that only make sense with a selected product.
 */
const PRODUCT_FILTERS = [ 'single-product', 'compare-products' ];

/**
 * Whether the `products` URL query value is one or more numeric product IDs, such as `'42'` or `'1,2,3'`.
 *
 * @param {*} products The `products` query value.
 * @return {boolean} True when every ID is numeric.
 */
export function isValidProductIds( products ) {
	const value = Array.isArray( products ) ? products.join( ',' ) : products;

	return typeof value === 'string' && /^\d+(,\d+)*$/.test( value );
}

/**
 * Get a copy of the Products report query without an invalid `products` value.
 *
 * The `products` value comes from the URL, and code outside this plugin, such as WooCommerce's
 * variations autocompleter, reads it from the URL and uses it in REST paths. So an invalid value is
 * removed at the source, together with the filters that depend on it.
 *
 * @param {Object} query The query from the URL, as returned by `getQuery()`.
 * @return {Object|null} The cleaned query, or `null` when there is nothing to remove.
 */
export function sanitizeProductsQuery( query ) {
	if ( query.products === undefined || isValidProductIds( query.products ) ) {
		return null;
	}

	const sanitized = { ...query };
	delete sanitized.products;
	delete sanitized[ 'filter-variations' ];
	delete sanitized.variations;

	if ( PRODUCT_FILTERS.includes( sanitized.filter ) ) {
		delete sanitized.filter;
	}

	return sanitized;
}
