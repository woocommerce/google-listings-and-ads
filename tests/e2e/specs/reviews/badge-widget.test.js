/**
 * External dependencies
 */
import { expect, test } from '@playwright/test';

/**
 * Internal dependencies
 */
import {
	clearGCRNotificationsDismissed,
	clearMerchantId,
	saveMCSettings,
	setMerchantId,
} from '../../utils/api';
import {
	denyMarketingConsent,
	dispatchMarketingConsentGranted,
	grantMarketingConsent,
} from '../../utils/consent';

test.describe.configure( { mode: 'serial' } );

const BADGE_WIDGET_SCRIPT_SRC =
	'https://www.gstatic.com/shopping/merchant/merchantwidget.js';

/**
 * @type {import('@playwright/test').Page} page
 */
let page = null;

test.describe( 'Google Customer Reviews Badge Widget', () => {
	test.beforeAll( async ( { browser } ) => {
		page = await browser.newPage();
		await setMerchantId();
	} );

	test.afterAll( async () => {
		await clearMerchantId();
		await clearGCRNotificationsDismissed();
		await page.close();
	} );

	test( 'should not inject the badge widget script when the setting is disabled', async () => {
		await page.goto( 'shop' );
		await grantMarketingConsent( page );
		await saveMCSettings( { gcr_badge_widget_enabled: false } );

		await page.reload();

		await expect( page.locator( '#merchantWidgetScript' ) ).toHaveCount(
			0
		);
	} );

	test( 'should inject the badge widget script when the setting is enabled and marketing consent is granted', async () => {
		await saveMCSettings( { gcr_badge_widget_enabled: true } );

		await page.reload();

		await expect( page.locator( '#merchantWidgetScript' ) ).toHaveAttribute(
			'src',
			BADGE_WIDGET_SCRIPT_SRC
		);
	} );

	test( 'should not fetch the badge widget script when marketing consent is denied', async () => {
		await denyMarketingConsent( page );

		await page.reload();

		await expect( page.locator( '#merchantWidgetScript' ) ).toHaveCount(
			0
		);
	} );

	test( 'should respect a stored marketing denial when the store declares no consent type', async ( {
		browser,
	} ) => {
		const context = await browser.newContext();
		const shopPage = await context.newPage();
		const badgeScript = shopPage.locator( '#merchantWidgetScript' );

		// Control the gate's grace-period timer, so an absent script means
		// the gate blocked it rather than that the timer has not fired yet.
		await shopPage.clock.install();

		await shopPage.goto( 'shop?consent_type=none' );
		await shopPage.clock.runFor( 1000 );
		await expect( badgeScript ).toHaveCount( 1 );

		await denyMarketingConsent( shopPage );
		await shopPage.reload();
		await shopPage.clock.runFor( 1000 );
		await expect( badgeScript ).toHaveCount( 0 );

		await context.close();
	} );

	for ( const type of [ 'optin', 'optout' ] ) {
		test( `should wait for a delayed ${ type } banner before loading the badge`, async ( {
			page: shopPage,
		} ) => {
			const badgeScript = shopPage.locator( '#merchantWidgetScript' );
			await shopPage.clock.install();
			await shopPage.goto(
				'shop?consent_type=none&wait_for_consent_type=1'
			);

			// A temporary default and a premature grant must both wait for the banner.
			await shopPage.clock.runFor( 1000 );
			await expect( badgeScript ).toHaveCount( 0 );
			await dispatchMarketingConsentGranted( shopPage );
			await expect( badgeScript ).toHaveCount( 0 );

			await shopPage.evaluate( ( consentType ) => {
				window.wp_consent_type = consentType;
				document.dispatchEvent(
					new CustomEvent( 'wp_consent_type_defined' )
				);
			}, type );
			await shopPage.clock.runFor( 1000 );

			if ( type === 'optin' ) {
				await expect( badgeScript ).toHaveCount( 0 );
				await grantMarketingConsent( shopPage );
			}
			await expect( badgeScript ).toHaveCount( 1 );
		} );
	}

	test( 'should not fetch the badge widget script when marketing consent is denied and the consent API script is missing from the page', async () => {
		await denyMarketingConsent( page );

		await page.route( /wp-consent-api/, ( route ) => route.abort() );
		await page.reload();
		await page.unroute( /wp-consent-api/ );

		await expect( page.locator( '#merchantWidgetScript' ) ).toHaveCount(
			0
		);

		// unroute() only stops future requests from being blocked -- the page loaded above still
		// has no consent-api script. Reload once more so later tests get window.wp_set_consent back.
		await page.reload();
	} );

	test( 'should fetch the badge widget script once marketing consent is granted mid-visit, without an additional reload', async () => {
		await grantMarketingConsent( page );

		// Freeze timers so the consent gate's own grace-period timer can't be
		// what loads the script — isolates the wp_listen_for_consent_change
		// event-driven path from the timer-driven one.
		await page.clock.install();

		// The consent-gated wrapper script is emitted on every page view and
		// only its client-side gate decides whether to load the widget; with
		// timers frozen, its internal grace-period timer never fires on its own.
		await page.reload();
		await expect( page.locator( '#merchantWidgetScript' ) ).toHaveCount(
			0
		);

		await dispatchMarketingConsentGranted( page );

		await expect( page.locator( '#merchantWidgetScript' ) ).toHaveAttribute(
			'src',
			BADGE_WIDGET_SCRIPT_SRC
		);

		// Let time flow normally again for any test that runs after this one
		// in the file — otherwise a later test relying on a real timer (e.g.
		// the consent gate's own grace-period setTimeout) would silently
		// never fire, with nothing pointing back to this install() call.
		await page.clock.resume();
	} );

	test( 'should stop injecting the badge widget script once the setting is disabled again', async () => {
		// The setting has been enabled since earlier in this file — this
		// proves turning it back off is respected, distinct from the very
		// first test above, which only covers the never-enabled default.
		await saveMCSettings( { gcr_badge_widget_enabled: false } );

		await page.reload();

		await expect( page.locator( '#merchantWidgetScript' ) ).toHaveCount(
			0
		);
	} );
} );
