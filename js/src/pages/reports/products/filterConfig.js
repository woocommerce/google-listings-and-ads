/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { applyFilters } from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import {
	REPORT_SOURCE_PARAM,
	REPORT_SOURCE_PAID,
	REPORT_SOURCE_FREE,
	REPORT_SOURCE_DEFAULT,
} from '~/constants';
import {
	getProductLabels,
	getVariationLabels,
	isSingleProductId,
} from './asyncRequests';

// XXX: Should we register those filters somewhere?
// XXX: Or maybe YAGNI?
const PRODUCTS_REPORT_FILTERS_FILTER = 'gla_products_report_filters';
const PRODUCTS_REPORT_ADVANCED_FILTERS_FILTER =
	'gla_products_report_advanced_filters';

const productsFilterConfig = {
	label: __( 'Show', 'google-listings-and-ads' ),
	staticParams: [
		REPORT_SOURCE_PARAM,
		'chartType',
		'orderby',
		'order',
		'paged',
		'per_page',
		'selectedMetric',
		'reportKey',
	],
	param: 'filter',
	showFilters: () => true,
	filters: [
		{
			label: __( 'All Products', 'google-listings-and-ads' ),
			value: 'all',
		},
		{
			label: __( 'Single Product', 'google-listings-and-ads' ),
			value: 'select_product',
			chartMode: 'item-comparison',
			subFilters: [
				{
					component: 'Search',
					// Values casing was unified to kebab case.
					// https://github.com/woocommerce/woocommerce-admin/issues/6237
					value: 'single-product',
					chartMode: 'item-comparison',
					path: [ 'select_product' ],
					settings: {
						type: 'products',
						param: 'products',
						getLabels: getProductLabels,
						labels: {
							placeholder: __(
								'Type to search for a product',
								'google-listings-and-ads'
							),
							button: __(
								'Single Product',
								'google-listings-and-ads'
							),
						},
					},
				},
			],
		},
		{
			label: __( 'Comparison', 'google-listings-and-ads' ),
			value: 'compare-products',
			chartMode: 'item-comparison',
			settings: {
				type: 'products',
				param: 'products',
				getLabels: getProductLabels,
				labels: {
					helpText: __(
						'Check at least two products below to compare',
						'google-listings-and-ads'
					),
					placeholder: __(
						'Search for products to compare',
						'google-listings-and-ads'
					),
					title: __( 'Compare Products', 'google-listings-and-ads' ),
					update: __( 'Compare', 'google-listings-and-ads' ),
				},
			},
		},
	],
};

const variationsConfig = {
	// XXX: Why can we get `is-variable` as we do get labels: `getProductLabels`?
	// WooCommerce's variations autocompleter builds its REST path from the raw `products` URL value,
	// so only show these filters for a single numeric product ID.
	showFilters: ( query ) =>
		query.filter === 'single-product' &&
		isSingleProductId( query.products ) &&
		query[ 'is-variable' ],
	staticParams: [
		'filter',
		'products',
		'chartType',
		'orderby',
		'order',
		'paged',
		'per_page',
		'selectedMetric',
		'reportKey',
	],
	param: 'filter-variations',
	filters: [
		{
			label: __( 'All Variations', 'google-listings-and-ads' ),
			chartMode: 'item-comparison',
			value: 'all',
		},
		{
			label: __( 'Single Variation', 'google-listings-and-ads' ),
			value: 'select_variation',
			subFilters: [
				{
					component: 'Search',
					// Values casing was unified to kebab case.
					// https://github.com/woocommerce/woocommerce-admin/issues/6237
					value: 'single-variation',
					path: [ 'select_variation' ],
					settings: {
						type: 'variations',
						param: 'variations',
						getLabels: getVariationLabels,
						labels: {
							placeholder: __(
								'Type to search for a variation',
								'google-listings-and-ads'
							),
							button: __(
								'Single Variation',
								'google-listings-and-ads'
							),
						},
					},
				},
			],
		},
		{
			label: __( 'Comparison', 'google-listings-and-ads' ),
			chartMode: 'item-comparison',
			value: 'compare-variations',
			settings: {
				type: 'variations',
				param: 'variations',
				getLabels: getVariationLabels,
				labels: {
					helpText: __(
						'Check at least two variations below to compare',
						'google-listings-and-ads'
					),
					placeholder: __(
						'Search for variations to compare',
						'google-listings-and-ads'
					),
					title: __(
						'Compare Variations',
						'google-listings-and-ads'
					),
					update: __( 'Compare', 'google-listings-and-ads' ),
				},
			},
		},
	],
};

const reportSourceConfig = {
	label: __( 'Show data from', 'google-listings-and-ads' ),
	param: REPORT_SOURCE_PARAM,
	staticParams: [
		'filter',
		'products',
		'orderby',
		'order',
		'chartType',
		'selectedMetric',
		'reportKey',
	],
	defaultValue: REPORT_SOURCE_DEFAULT,
	filters: [
		{
			value: REPORT_SOURCE_PAID,
			label: __( 'Ad campaigns', 'google-listings-and-ads' ),
		},
		{
			value: REPORT_SOURCE_FREE,
			label: __( 'Product feed', 'google-listings-and-ads' ),
		},
	],
	showFilters: ( { hasPaidSource } ) => hasPaidSource,
};

/**
 * Build the query passed to `ReportFilters` for the Products report.
 *
 * `ReportFilters` renders the "Compare Variations" card whenever `filter-variations` is `compare-…`,
 * without checking `showFilters`, and that card's search uses WooCommerce's variations autocompleter,
 * which puts the raw `products` URL value into a REST path. So variation filters are only kept for a
 * single numeric product ID that is known to be variable.
 *
 * @param {Object} query The report query from the URL.
 * @param {Object} extra Extra query values.
 * @param {boolean} extra.isVariable Whether the selected single product is variable.
 * @param {boolean} extra.hasPaidSource Whether the paid data source is available.
 * @return {Object} The query for `ReportFilters`.
 */
export function getFiltersQuery( query, { isVariable, hasPaidSource } ) {
	const filtersQuery = {
		...query,
		'is-variable': isVariable,
		hasPaidSource,
	};

	if ( ! isVariable || ! isSingleProductId( query.products ) ) {
		delete filtersQuery[ variationsConfig.param ];
	}

	return filtersQuery;
}

export const productsFilter = applyFilters( PRODUCTS_REPORT_FILTERS_FILTER, [
	productsFilterConfig,
	variationsConfig,
	reportSourceConfig,
] );

export const advancedFilters = applyFilters(
	PRODUCTS_REPORT_ADVANCED_FILTERS_FILTER,
	{}
);
