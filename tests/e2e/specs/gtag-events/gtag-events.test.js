/**
 * External dependencies
 */
import { test, expect } from '@playwright/test';

/**
 * Internal dependencies
 */
import {
	createMinimumQuantityProduct,
	createSimpleProduct,
	deleteProduct,
	setConversionID,
	clearConversionID,
	setTagManagerContainer,
	clearTagManagerContainer,
	switchTheme,
} from '../../utils/api';
import {
	blockProductAddToCart,
	checkout,
	relatedProductAddToCart,
	singleProductAddToCart,
} from '../../utils/customer';
import {
	createBlockShopPage,
	createRelatedProductsPage,
} from '../../utils/block-page';
import {
	getDataLayerEcommerce,
	getDataLayerEventParams,
	getEventData,
	persistDataLayerEvents,
	trackGtagEvent,
} from '../../utils/track-event';
const config = require( '../../config/default' );

const productPrice = config.products.simple.regular_price;
const DEVELOPER_ID_PARAM = 'developer_id.dOGY3NW';

let simpleProductID;

test.describe( 'GTag events', () => {
	test.beforeAll( async () => {
		await setConversionID();
		simpleProductID = await createSimpleProduct();
	} );

	test.afterAll( async () => {
		await clearConversionID();
	} );

	test( 'Global GTag snippet appears on a frontend page', async ( {
		page,
	} ) => {
		await page.goto( 'shop' );

		await expect(
			page.$$eval( 'head', ( elements ) =>
				elements.some( ( el ) =>
					el.innerHTML.includes( 'Global site tag (gtag.js)' )
				)
			)
		).resolves.toBeTruthy();
	} );

	test( 'Page view event is sent on a frontend page', async ( { page } ) => {
		const event = trackGtagEvent( page, 'page_view' );

		await page.goto( 'shop' );
		await expect( event ).resolves.toBeTruthy();

		const params = await getDataLayerEventParams( page, 'page_view' );
		expect( params ).toHaveProperty( [ DEVELOPER_ID_PARAM ], true );
	} );

	test( 'View item event is sent on a single product page', async ( {
		page,
	} ) => {
		const event = trackGtagEvent( page, 'view_item' );

		await page.goto( `?p=${ simpleProductID }` );

		await event.then( ( request ) => {
			const data = getEventData( request );
			expect( data.id ).toEqual( 'gla_' + simpleProductID );
			expect( data.ecomm_pagetype ).toEqual( 'product' );
			expect( data.google_business_vertical ).toEqual( 'retail' );
		} );

		const params = await getDataLayerEventParams( page, 'view_item' );
		expect( params ).toHaveProperty( [ DEVELOPER_ID_PARAM ], true );
	} );

	test( 'Add to cart event is sent from a block shop page', async ( {
		page,
	} ) => {
		const pageSlug = await createBlockShopPage();

		const event = trackGtagEvent( page, 'add_to_cart' );

		// Go to block shop page
		await page.goto( pageSlug );
		await blockProductAddToCart( page );

		await event.then( ( request ) => {
			const data = getEventData( request );
			expect( data.id ).toEqual( 'gla_' + simpleProductID );
			expect( data.ecomm_pagetype ).toEqual( 'cart' );
			expect( data.event_category ).toEqual( 'ecommerce' );
			expect( data.google_business_vertical ).toEqual( 'retail' );
		} );

		const params = await getDataLayerEventParams( page, 'add_to_cart' );
		expect( params ).toHaveProperty( [ DEVELOPER_ID_PARAM ], true );
	} );

	test( 'Add to cart event is sent on a single product page', async ( {
		page,
	} ) => {
		// The add to cart form submit reloads the page and resets the dataLayer.
		await persistDataLayerEvents( page );

		const event = trackGtagEvent( page, 'add_to_cart' );

		await singleProductAddToCart( page, simpleProductID );

		await event.then( ( request ) => {
			const data = getEventData( request );
			expect( data.id ).toEqual( 'gla_' + simpleProductID );
			expect( data.ecomm_pagetype ).toEqual( 'cart' );
			expect( data.event_category ).toEqual( 'ecommerce' );
			expect( data.google_business_vertical ).toEqual( 'retail' );
		} );

		const params = await getDataLayerEventParams( page, 'add_to_cart' );
		expect( params ).toHaveProperty( [ DEVELOPER_ID_PARAM ], true );
	} );

	test( 'Add to cart event is sent from related product on single product page', async ( {
		page,
	} ) => {
		await createSimpleProduct(); // Create an additional product for related to show up.
		await page.goto( `?p=${ simpleProductID }` );

		// Check if it has the related products section.
		const hasRelatedProducts = await page
			.getByRole( 'heading', {
				name: 'Related products',
			} )
			.isVisible();

		test.skip(
			! hasRelatedProducts,
			'This WC setup does not have "Related products" section on the single product page.'
		);

		const event = trackGtagEvent( page, 'add_to_cart' );

		const relatedProductID = await relatedProductAddToCart( page );

		await event.then( ( request ) => {
			const data = getEventData( request );
			expect( data.id ).toEqual( 'gla_' + relatedProductID );
			expect( data.ecomm_pagetype ).toEqual( 'cart' );
			expect( data.event_category ).toEqual( 'ecommerce' );
			expect( data.google_business_vertical ).toEqual( 'retail' );
		} );

		const params = await getDataLayerEventParams( page, 'add_to_cart' );
		expect( params ).toHaveProperty( [ DEVELOPER_ID_PARAM ], true );
	} );

	test( 'Add to cart event is sent from related products block', async ( {
		page,
	} ) => {
		await createSimpleProduct(); // Create an additional product for related to show up.

		const pageSlug = await createRelatedProductsPage( simpleProductID );

		const event = trackGtagEvent( page, 'add_to_cart' );

		// Go to block page
		await page.goto( pageSlug );

		const relatedProductID = await relatedProductAddToCart( page );

		await event.then( ( request ) => {
			const data = getEventData( request );
			expect( data.id ).toEqual( 'gla_' + relatedProductID );
			expect( data.ecomm_pagetype ).toEqual( 'cart' );
			expect( data.event_category ).toEqual( 'ecommerce' );
			expect( data.google_business_vertical ).toEqual( 'retail' );
		} );

		const params = await getDataLayerEventParams( page, 'add_to_cart' );
		expect( params ).toHaveProperty( [ DEVELOPER_ID_PARAM ], true );
	} );

	test( 'Add to cart event is sent from the shop page', async ( {
		page,
	} ) => {
		const event = trackGtagEvent( page, 'add_to_cart' );

		// Go to shop page (newest first)
		await page.goto( 'shop?orderby=date' );
		const addToCart = `[data-product_id="${ simpleProductID }"]`;
		const addToCartButton = await page.locator( addToCart ).first();
		await addToCartButton.click();
		await expect( addToCartButton.getByText( '1 in cart' ) ).toBeVisible();

		await event.then( ( request ) => {
			const data = getEventData( request );
			expect( data.id ).toEqual( 'gla_' + simpleProductID );
			expect( data.ecomm_pagetype ).toEqual( 'cart' );
			expect( data.event_category ).toEqual( 'ecommerce' );
			expect( data.google_business_vertical ).toEqual( 'retail' );
		} );

		const params = await getDataLayerEventParams( page, 'add_to_cart' );
		expect( params ).toHaveProperty( [ DEVELOPER_ID_PARAM ], true );
	} );

	test( 'Cart page view event is sent from the cart page', async ( {
		page,
	} ) => {
		await singleProductAddToCart( page, simpleProductID );

		const event = trackGtagEvent( page, 'page_view', 'cart' );
		await page.goto( 'cart' );

		await event.then( ( request ) => {
			const data = getEventData( request );
			expect( data.ecomm_pagetype ).toEqual( 'cart' );
			expect( data.google_business_vertical ).toEqual( 'retail' );
		} );

		const params = await getDataLayerEventParams( page, 'page_view' );
		expect( params ).toHaveProperty( [ DEVELOPER_ID_PARAM ], true );
	} );

	test( 'Purchase event is sent on order complete page', async ( {
		page,
	} ) => {
		await singleProductAddToCart( page, simpleProductID );

		const event = trackGtagEvent( page, 'purchase', 'checkout' );
		await checkout( page );

		await event.then( ( request ) => {
			const data = getEventData( request );
			expect( data.value ).toEqual( productPrice );
			expect( data.ecomm_pagetype ).toEqual( 'purchase' );
			expect( data.currency_code ).toEqual( 'USD' );
			expect( data.country ).toEqual( 'US' );
		} );

		const params = await getDataLayerEventParams( page, 'purchase' );
		expect( params ).toHaveProperty( [ DEVELOPER_ID_PARAM ], true );
	} );

	test.describe( 'Catalog add to cart quantity', () => {
		const MINIMUM_QUANTITY = 3;
		const DEFAULT_THEME = 'twentytwentytwo';
		const themes = {
			classic: 'storefront',
			// Its shop page renders the Product Button block.
			block: DEFAULT_THEME,
		};

		let minimumQuantityProductID;

		test.beforeAll( async () => {
			await setTagManagerContainer();
			minimumQuantityProductID =
				await createMinimumQuantityProduct( MINIMUM_QUANTITY );
		} );

		test.afterAll( async () => {
			// Run every cleanup even when one fails, or when beforeAll failed before
			// creating the product, so no state leaks into later specs.
			const results = await Promise.allSettled( [
				clearTagManagerContainer(),
				switchTheme( DEFAULT_THEME ),
				minimumQuantityProductID &&
					deleteProduct( minimumQuantityProductID ),
			] );
			const failure = results.find(
				( { status } ) => status === 'rejected'
			);
			if ( failure ) {
				throw failure.reason;
			}
		} );

		for ( const [ themeType, theme ] of Object.entries( themes ) ) {
			test( `Add to cart events from the ${ themeType } theme shop page send the quantity the button adds`, async ( {
				page,
			} ) => {
				await switchTheme( theme );

				// The Store API raises a new cart line below the minimum up to it, so from an
				// empty cart the cart would grow by the minimum whatever the button adds. With
				// the product already in the cart, it grows by exactly what the button adds.
				await page.goto(
					`?add-to-cart=${ minimumQuantityProductID }&quantity=${ MINIMUM_QUANTITY }`
				);

				const getCartQuantity = () =>
					page.evaluate( async ( id ) => {
						const response = await fetch(
							'/wp-json/wc/store/v1/cart'
						);
						const cart = await response.json();
						return (
							cart.items.find( ( item ) => item.id === id )
								?.quantity ?? 0
						);
					}, minimumQuantityProductID );

				// Newest first, so the product is on the first page.
				await page.goto( 'shop?orderby=date' );
				const quantityBefore = await getCartQuantity();

				await page
					.locator(
						`.add_to_cart_button[data-product_id="${ minimumQuantityProductID }"]`
					)
					.first()
					.click();

				// The fixture makes the button add the minimum on every WooCommerce version.
				await expect
					.poll( getCartQuantity )
					.toBe( quantityBefore + MINIMUM_QUANTITY );

				const params = await getDataLayerEventParams(
					page,
					'add_to_cart'
				);
				expect( params.items[ 0 ] ).toMatchObject( {
					id: `gla_${ minimumQuantityProductID }`,
					quantity: MINIMUM_QUANTITY,
				} );

				const ecommerce = await getDataLayerEcommerce(
					page,
					'add_to_cart'
				);
				expect( ecommerce.items[ 0 ] ).toMatchObject( {
					item_id: `gla_${ minimumQuantityProductID }`,
					quantity: MINIMUM_QUANTITY,
				} );
			} );
		}
	} );
} );
