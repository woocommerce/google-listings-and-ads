/**
 * External dependencies
 */
import { test, expect } from '@playwright/test';

/**
 * Internal dependencies
 */
import { setConversionID, clearConversionID } from '../../utils/api';

/**
 * This is a clone from Google Analytics for WooCommerce plugin, version 2.1.1.
 * https://github.com/woocommerce/woocommerce-google-analytics-integration/blob/a7d972826d7370eefaf1c21f02139218cd9adc71/tests/e2e/specs/js-scripts/wp-consent-api.test.js
 */
test.describe( 'WP Consent API Integration', () => {
	test.beforeAll( async () => {
		await setConversionID();
	} );

	test.afterAll( async () => {
		await clearConversionID();
	} );

	for ( const type of [ 'optin', 'optout', '' ] ) {
		test( `Preserves WP Consent API decisions with ${ type || 'no consent type' } and no stored choice`, async ( {
			page,
		} ) => {
			await page.goto( `shop?consent_type=${ type || 'none' }` );

			const consent = await page.evaluate( () => ( {
				type: window.wp_consent_type,
				fallback: window.wp_fallback_consent_type,
				statistics: window.wp_has_consent( 'statistics' ),
				marketing: window.wp_has_consent( 'marketing' ),
				updates: window.dataLayer.filter(
					( entry ) =>
						entry[ 0 ] === 'consent' && entry[ 1 ] === 'update'
				),
			} ) );

			expect( consent.type ).toBeUndefined();
			expect( consent.fallback ).toBe( type );
			expect( consent.statistics ).toBe( type !== 'optin' );
			expect( consent.marketing ).toBe( type !== 'optin' );
			expect( consent.updates ).toHaveLength( 0 );
		} );
	}

	test( 'Preserves a consent type set by a banner in the browser', async ( {
		page,
	} ) => {
		await page.addInitScript( () => {
			window.wp_consent_type = 'optout';
		} );
		await page.goto( 'shop' );

		expect( await page.evaluate( () => window.wp_consent_type ) ).toBe(
			'optout'
		);
	} );

	test( 'Consent update granting `analytics_storage` is sent when WP Consent API `statistics` category is `allowed`', async ( {
		page,
	} ) => {
		await page.goto( 'shop?consent_default=denied' );
		await page.evaluate( () =>
			window.wp_set_consent( 'statistics', 'allow' )
		);

		const dataLayer = await page.evaluate( () => window.dataLayer );
		const consentState = dataLayer.filter( ( i ) => i[ 0 ] === 'consent' );

		await expect( consentState.length ).toEqual( 2 );

		await expect( consentState[ 0 ] ).toEqual( {
			0: 'consent',
			1: 'default',
			2: expect.objectContaining( { analytics_storage: 'denied' } ),
		} );

		await expect( consentState[ 1 ] ).toEqual( {
			0: 'consent',
			1: 'update',
			2: { analytics_storage: 'granted' },
		} );
	} );

	test( 'Consent update granting `ad_storage`, `ad_user_data`, `ad_personalization` is sent when WP Consent API `marketing` category is `allowed`', async ( {
		page,
	} ) => {
		await page.goto( 'shop?consent_default=denied' );
		await page.evaluate( () =>
			window.wp_set_consent( 'marketing', 'allow' )
		);

		const dataLayer = await page.evaluate( () => window.dataLayer );
		const consentState = dataLayer.filter( ( i ) => i[ 0 ] === 'consent' );

		await expect( consentState.length ).toEqual( 2 );

		await expect( consentState[ 0 ] ).toEqual( {
			0: 'consent',
			1: 'default',
			2: expect.objectContaining( {
				ad_storage: 'denied',
				ad_user_data: 'denied',
				ad_personalization: 'denied',
			} ),
		} );

		await expect( consentState[ 1 ] ).toEqual( {
			0: 'consent',
			1: 'update',
			2: {
				ad_storage: 'granted',
				ad_user_data: 'granted',
				ad_personalization: 'granted',
			},
		} );
	} );

	test( 'Consent update denying `analytics_storage` is sent when WP Consent API `statistics` category is `denied`', async ( {
		page,
	} ) => {
		await page.goto( 'shop' );
		await page.evaluate( () =>
			window.wp_set_consent( 'statistics', 'deny' )
		);

		const dataLayer = await page.evaluate( () => window.dataLayer );
		const consentState = dataLayer.filter( ( i ) => i[ 0 ] === 'consent' );

		await expect( consentState.length ).toEqual( 2 );

		await expect( consentState[ 0 ] ).toEqual( {
			0: 'consent',
			1: 'default',
			2: expect.objectContaining( { analytics_storage: 'granted' } ),
		} );

		await expect( consentState[ 1 ] ).toEqual( {
			0: 'consent',
			1: 'update',
			2: { analytics_storage: 'denied' },
		} );
	} );

	test( 'Consent update denying `ad_storage`, `ad_user_data`, `ad_personalization` is sent when WP Consent API `marketing` category is `denied`', async ( {
		page,
	} ) => {
		await page.goto( 'shop' );
		await page.evaluate( () =>
			window.wp_set_consent( 'marketing', 'deny' )
		);

		const dataLayer = await page.evaluate( () => window.dataLayer );
		const consentState = dataLayer.filter( ( i ) => i[ 0 ] === 'consent' );

		await expect( consentState.length ).toEqual( 2 );

		await expect( consentState[ 0 ] ).toEqual( {
			0: 'consent',
			1: 'default',
			2: expect.objectContaining( {
				ad_storage: 'granted',
				ad_user_data: 'granted',
				ad_personalization: 'granted',
			} ),
		} );

		await expect( consentState[ 1 ] ).toEqual( {
			0: 'consent',
			1: 'update',
			2: {
				ad_storage: 'denied',
				ad_user_data: 'denied',
				ad_personalization: 'denied',
			},
		} );
	} );

	test( 'Consent state is sent as update when page is loaded', async ( {
		page,
	} ) => {
		await page.goto( 'shop?consent_default=denied' );
		await page.evaluate( () =>
			window.wp_set_consent( 'marketing', 'allow' )
		);
		// Go to a new page to confirm that the consent state is maintained across page loads
		await page.goto( '/?consent_default=denied' );

		const dataLayer = await page.evaluate( () => window.dataLayer );
		const consentState = dataLayer.filter( ( i ) => i[ 0 ] === 'consent' );

		await expect( consentState.length ).toEqual( 2 );

		await expect( consentState[ 0 ] ).toEqual( {
			0: 'consent',
			1: 'default',
			2: expect.objectContaining( {
				ad_storage: 'denied',
				ad_user_data: 'denied',
				ad_personalization: 'denied',
				analytics_storage: 'denied',
			} ),
		} );

		await expect( consentState[ 1 ] ).toEqual( {
			0: 'consent',
			1: 'update',
			2: {
				ad_storage: 'granted',
				ad_user_data: 'granted',
				ad_personalization: 'granted',
			},
		} );
	} );

	test( 'A site consent check can veto both a new and a stored marketing allowance', async ( {
		page,
	} ) => {
		await page.addInitScript( () => {
			document.addEventListener( 'DOMContentLoaded', () => {
				const hasConsent = window.wp_has_consent;
				window.wp_has_consent = ( category ) =>
					category !== 'marketing' && hasConsent( category );
			} );
		} );
		const getUpdates = () =>
			page.evaluate( () =>
				window.dataLayer
					.filter(
						( entry ) =>
							entry[ 0 ] === 'consent' && entry[ 1 ] === 'update'
					)
					.map( ( entry ) => entry[ 2 ] )
			);
		const denied = {
			ad_storage: 'denied',
			ad_user_data: 'denied',
			ad_personalization: 'denied',
		};

		await page.goto( 'shop?consent_type=optin' );
		await page.evaluate( () =>
			window.wp_set_consent( 'marketing', 'allow' )
		);
		expect( await getUpdates() ).toEqual( [ denied ] );

		await page.reload();
		expect( await getUpdates() ).toEqual( [ denied ] );
	} );

	test( 'A stored marketing allowance is sent on page load without a consent type', async ( {
		page,
	} ) => {
		await page.goto( 'shop?consent_type=none&consent_default=denied' );
		await page.evaluate( () =>
			window.wp_set_consent( 'marketing', 'allow' )
		);
		await page.reload();

		const updates = await page.evaluate( () =>
			window.dataLayer.filter(
				( entry ) => entry[ 0 ] === 'consent' && entry[ 1 ] === 'update'
			)
		);

		expect( updates ).toEqual( [
			{
				0: 'consent',
				1: 'update',
				2: {
					ad_storage: 'granted',
					ad_user_data: 'granted',
					ad_personalization: 'granted',
				},
			},
		] );
	} );

	test( 'A stored denial is sent as denied when a banner sets an empty consent type over the server type', async ( {
		page,
	} ) => {
		await page.addInitScript( () => {
			window.wp_consent_type = '';
		} );
		await page.goto( 'shop?consent_type=optin' );
		await page.evaluate( () =>
			window.wp_set_consent( 'statistics', 'deny' )
		);
		await page.reload();

		const updates = await page.evaluate( () =>
			window.dataLayer.filter(
				( entry ) => entry[ 0 ] === 'consent' && entry[ 1 ] === 'update'
			)
		);

		expect( updates ).toEqual( [
			{
				0: 'consent',
				1: 'update',
				2: { analytics_storage: 'denied' },
			},
		] );
	} );

	for ( const type of [ 'optin', 'none' ] ) {
		test( `A stored statistics denial overrides the granted Google default with consent type: ${ type }`, async ( {
			page,
		} ) => {
			await page.goto( `shop?consent_type=${ type }` );
			await page.evaluate( () =>
				window.wp_set_consent( 'statistics', 'deny' )
			);
			await page.reload();

			expect(
				await page.evaluate( () => window.wp_consent_type )
			).toBeUndefined();

			const dataLayer = await page.evaluate( () => window.dataLayer );
			const consentState = dataLayer.filter(
				( i ) => i[ 0 ] === 'consent'
			);

			await expect( consentState.length ).toEqual( 2 );

			await expect( consentState[ 0 ] ).toEqual( {
				0: 'consent',
				1: 'default',
				2: expect.objectContaining( {
					ad_storage: 'granted',
					ad_user_data: 'granted',
					ad_personalization: 'granted',
					analytics_storage: 'granted',
				} ),
			} );

			await expect( consentState[ 1 ] ).toEqual( {
				0: 'consent',
				1: 'update',
				2: {
					analytics_storage: 'denied',
				},
			} );
		} );
	}
} );
