/**
 * External dependencies
 */
import { test, expect } from '@playwright/test';

/**
 * Internal dependencies
 */
import { LOAD_STATE } from '../../utils/constants';
import {
	clearGCRNotificationsDismissed,
	clearOnboardedMerchant,
	getNotifications,
	saveMCSettings,
	setOnboardedMerchant,
} from '../../utils/api';
import MockRequests from '../../utils/mock-requests';
import SettingsPage from '../../utils/pages/settings';

test.use( { storageState: process.env.ADMINSTATE } );

test.describe.configure( { mode: 'serial' } );

const ENHANCED_CONVERSIONS_OFF = {
	id: 'enhanced-conversions-off',
	triggered_at: 1700000000,
};

const ENHANCED_CONVERSIONS_OFF_TITLE =
	'Enable Enhanced Conversions for accurate reporting';

/**
 * The count the E2E test snippet always adds to the badge, on top of this plugin's
 * notifications. See tests/e2e/test-snippets/test-snippets.php.
 */
const OTHER_NOTIFICATIONS_COUNT = 1;

/**
 * @type {import('@playwright/test').Page} page
 */
let page = null;

/**
 * @type {import('../../utils/mock-requests.js').default} mockRequests
 */
let mockRequests = null;

/**
 * The notifications the mocked server currently considers active.
 *
 * @type {Array<Object>}
 */
let activeNotifications = [];

/**
 * The admin menu badge count rendered by the server on page load. It can include
 * notifications from other sources, so the tests check changes relative to it.
 *
 * @type {number}
 */
let initialBadgeCount = 0;

/**
 * Dispatch an action of the GLA data store in the page, the same way the
 * Google Ads account card does when connecting or disconnecting the account.
 *
 * @param {string} actionName The name of the action to dispatch.
 * @return {Promise<void>}
 */
async function dispatchGlaAction( actionName ) {
	await page.evaluate( async ( name ) => {
		await window.wp.data.dispatch( 'wc/gla' )[ name ]();
	}, actionName );
}

/**
 * Mock the GLA notifications requests with `activeNotifications`. Dismissing a
 * notification removes it from `activeNotifications`.
 *
 * @return {Promise<void>}
 */
async function mockNotificationsRequests() {
	await page.route( /\/wc\/gla\/notifications\b/, ( route ) => {
		const request = route.request();

		if ( request.method() === 'DELETE' ) {
			const [ , id ] = decodeURIComponent( request.url() ).match(
				/\/notifications\/([^/?&]+)/
			);

			activeNotifications = activeNotifications.filter(
				( notification ) => notification.id !== id
			);

			return route.fulfill( { json: { status: 'success' } } );
		}

		return route.fulfill( {
			json: { notifications: activeNotifications },
		} );
	} );
}

/**
 * Navigate to another wc-admin page without reloading, the same way the admin menu does.
 *
 * @param {string} path The wc-admin path, e.g. `/marketing`.
 * @return {Promise<void>}
 */
async function navigateWithoutReload( path ) {
	await page.evaluate( ( wcAdminPath ) => {
		window.wc.navigation.navigateTo( {
			url: `admin.php?page=wc-admin&path=${ encodeURIComponent(
				wcAdminPath
			) }`,
		} );
	}, path );
}

/**
 * Wait until the GLA notifications are refetched, then get how many times the
 * notification is registered in the marketing notifications store.
 *
 * Reading the store once after the refetch settles, instead of using a retrying
 * `toHaveCount`, makes sure a duplicate or a re-added card can't go unnoticed.
 *
 * @param {string} id The notification ID.
 * @return {Promise<number>} The number of registered notifications with that ID.
 */
async function getSyncedNotificationCount( id ) {
	await page.waitForFunction( () =>
		window.wp.data
			.select( 'wc/gla' )
			.hasFinishedResolution( 'getNotifications', [] )
	);

	return page.evaluate(
		( notificationId ) =>
			window.wp.data
				.select( 'wc/marketing-notifications-system' )
				.getNotifications()
				.filter(
					( { id: registeredId } ) => registeredId === notificationId
				).length,
		id
	);
}

/**
 * Get the count element of the Marketing menu notifications badge.
 *
 * The badge sits in a menu link, either the top-level Marketing item or the
 * Overview submenu item. When the server renders it on the top-level item,
 * WordPress copies the item's title, badge included, into the hidden
 * `.wp-submenu-head` element. Matching only links skips that copy.
 *
 * @return {import('@playwright/test').Locator} The badge count element.
 */
function getBadgeCount() {
	return page.locator(
		'#toplevel_page_woocommerce-marketing a .update-plugins .update-count'
	);
}

/**
 * Get the "Enable Enhanced Conversions" notification cards in the inbox.
 *
 * @return {import('@playwright/test').Locator} The notification cards.
 */
function getEnhancedConversionsOffNotifications() {
	return page
		.locator( '.gla-notification' )
		.filter( { hasText: ENHANCED_CONVERSIONS_OFF_TITLE } );
}

test.describe( 'Notifications inbox', () => {
	test.beforeAll( async ( { browser } ) => {
		page = await browser.newPage();
		mockRequests = new MockRequests( page );

		await mockNotificationsRequests();

		await mockRequests.fulfillAdsConnection( {
			id: 12345,
			currency: 'USD',
			symbol: '$',
			status: 'connected',
		} );

		activeNotifications = [ ENHANCED_CONVERSIONS_OFF ];

		await page.goto(
			'/wp-admin/admin.php?page=wc-admin&path=%2Fmarketing',
			{ waitUntil: LOAD_STATE.DOM_CONTENT_LOADED }
		);
	} );

	test.afterAll( async () => {
		await page.close();
	} );

	test( 'Shows the active notification on load', async () => {
		await expect( getEnhancedConversionsOffNotifications() ).toHaveCount(
			1
		);

		initialBadgeCount = parseInt( await getBadgeCount().textContent(), 10 );
		expect( initialBadgeCount ).toBeGreaterThan( 0 );
	} );

	test( 'Removes the notification without a reload when the Ads account is disconnected', async () => {
		activeNotifications = [];

		await dispatchGlaAction( 'disconnectGoogleAdsAccount' );

		await expect( getEnhancedConversionsOffNotifications() ).toHaveCount(
			0
		);
		await expect( getBadgeCount() ).toHaveText(
			String( initialBadgeCount - 1 )
		);
	} );

	test( 'Shows the notification again without a reload when the Ads account is reconnected', async () => {
		activeNotifications = [ ENHANCED_CONVERSIONS_OFF ];

		await dispatchGlaAction( 'fetchGoogleAdsAccount' );

		await expect( getEnhancedConversionsOffNotifications() ).toHaveCount(
			1
		);
		await expect( getBadgeCount() ).toHaveText(
			String( initialBadgeCount )
		);
	} );

	test( 'Does not duplicate the notification when it is refetched again', async () => {
		const refetch = page.waitForResponse( /\/wc\/gla\/notifications\b/ );

		await dispatchGlaAction( 'fetchGoogleAdsAccount' );
		await refetch;

		expect(
			await getSyncedNotificationCount( ENHANCED_CONVERSIONS_OFF.id )
		).toBe( 1 );
		await expect( getEnhancedConversionsOffNotifications() ).toHaveCount(
			1
		);
		expect( await getBadgeCount().textContent() ).toBe(
			String( initialBadgeCount )
		);
	} );

	test( 'Keeps a dismissed notification hidden after the Ads account is reconnected', async () => {
		await getEnhancedConversionsOffNotifications()
			.getByRole( 'button', { name: 'Dismiss notification' } )
			.click();

		await expect( getEnhancedConversionsOffNotifications() ).toHaveCount(
			0
		);
		await expect( getBadgeCount() ).toHaveText(
			String( initialBadgeCount - 1 )
		);

		const refetch = page.waitForResponse(
			( response ) =>
				/\/wc\/gla\/notifications\b/.test( response.url() ) &&
				response.request().method() === 'GET'
		);

		await dispatchGlaAction( 'fetchGoogleAdsAccount' );
		await refetch;

		expect(
			await getSyncedNotificationCount( ENHANCED_CONVERSIONS_OFF.id )
		).toBe( 0 );
		await expect( getEnhancedConversionsOffNotifications() ).toHaveCount(
			0
		);
		expect( await getBadgeCount().textContent() ).toBe(
			String( initialBadgeCount - 1 )
		);
	} );
} );

test.describe( 'Notifications inbox after a hard load of another page', () => {
	/**
	 * The number of this plugin's real notifications, counted in the badge the
	 * server rendered on page load.
	 *
	 * @type {number}
	 */
	let serverNotificationsCount = 0;

	test.beforeAll( async ( { browser } ) => {
		page = await browser.newPage();

		const settingsPage = new SettingsPage( page );
		await settingsPage.mockRequests();
		await mockNotificationsRequests();

		activeNotifications = [ ENHANCED_CONVERSIONS_OFF ];
		serverNotificationsCount = ( await getNotifications() ).length;

		await settingsPage.goto();
	} );

	test.afterAll( async () => {
		await page.close();
	} );

	test( 'Matches the badge to the inbox on the first visit to Marketing overview', async () => {
		await expect( getBadgeCount() ).toHaveText(
			String( OTHER_NOTIFICATIONS_COUNT + serverNotificationsCount )
		);

		activeNotifications = [];
		await dispatchGlaAction( 'disconnectGoogleAdsAccount' );
		await navigateWithoutReload( '/marketing' );

		expect(
			await getSyncedNotificationCount( ENHANCED_CONVERSIONS_OFF.id )
		).toBe( 0 );
		await expect( getBadgeCount() ).toHaveText(
			String( OTHER_NOTIFICATIONS_COUNT )
		);
	} );

	test( 'Keeps the badge in step after the Ads account is reconnected', async () => {
		await navigateWithoutReload( '/google/settings' );

		activeNotifications = [ ENHANCED_CONVERSIONS_OFF ];
		await dispatchGlaAction( 'fetchGoogleAdsAccount' );
		await navigateWithoutReload( '/marketing' );

		expect(
			await getSyncedNotificationCount( ENHANCED_CONVERSIONS_OFF.id )
		).toBe( 1 );
		await expect( getEnhancedConversionsOffNotifications() ).toHaveCount(
			1
		);
		await expect( getBadgeCount() ).toHaveText(
			String( OTHER_NOTIFICATIONS_COUNT + 1 )
		);
	} );
} );

test.describe( 'Notifications inbox after a Google Customer Reviews setting changes', () => {
	/**
	 * The two notifications that depend on a Google Customer Reviews setting, with
	 * the Settings checkbox that turns each setting on or off.
	 */
	const GCR_NOTIFICATIONS = [
		{
			id: 'google-customer-reviews-collect-reviews',
			title: 'Collect Google Reviews after purchase',
			cta: 'Enable reviews collection',
			getCheckbox: ( settingsPage ) =>
				settingsPage.getCollectReviewsCheckbox(),
		},
		{
			id: 'google-customer-reviews-badge-widget',
			title: 'Add your store rating widget',
			cta: 'Add widget',
			getCheckbox: ( settingsPage ) =>
				settingsPage.getBadgeWidgetCheckbox(),
		},
	];

	const GCR_SETTINGS_OFF = {
		gcr_collect_reviews_after_purchase: false,
		gcr_badge_widget_enabled: false,
	};

	/**
	 * @type {import('../../utils/pages/settings.js').default} settingsPage
	 */
	let settingsPage = null;

	/**
	 * Get the notification cards with the given title in the inbox.
	 *
	 * @param {string} title The notification title.
	 * @return {import('@playwright/test').Locator} The notification cards.
	 */
	function getNotificationCards( title ) {
		return page.locator( '.gla-notification' ).filter( { hasText: title } );
	}

	/**
	 * Click a Google Customer Reviews checkbox on the Settings page and wait
	 * until the setting is saved.
	 *
	 * @param {import('@playwright/test').Locator} checkbox The checkbox to click.
	 * @return {Promise<void>}
	 */
	async function toggleSetting( checkbox ) {
		const saved = page.waitForResponse(
			( response ) =>
				response.url().includes( '/gla/mc/settings' ) &&
				response.request().method() === 'POST'
		);

		await checkbox.click();
		await saved;
	}

	/**
	 * Expect the admin menu badge to match the "Action required" count of the
	 * inbox, plus the count the E2E test snippet adds.
	 *
	 * The badge is compared with the inbox on the page, not with a new request to
	 * the server. The server works out some notifications in the background, so
	 * one of them can appear at any moment, and the page only loads the
	 * notifications again after a change it knows about.
	 *
	 * @return {Promise<void>}
	 */
	async function expectBadgeToMatchInbox() {
		const inboxCount = Number(
			await page
				.locator( '.gla-woo-marketing-notifications-slot-panel__badge' )
				.textContent()
		);

		await expect( getBadgeCount() ).toHaveText(
			String( OTHER_NOTIFICATIONS_COUNT + inboxCount )
		);
	}

	// The notifications and the settings requests are not mocked here: the cards
	// come from the real notification system and follow the saved settings.
	test.beforeAll( async ( { browser } ) => {
		page = await browser.newPage();
		settingsPage = new SettingsPage( page );

		await setOnboardedMerchant();
		await clearGCRNotificationsDismissed();
		await saveMCSettings( GCR_SETTINGS_OFF );
		await settingsPage.mockRequests();

		await page.goto(
			'/wp-admin/admin.php?page=wc-admin&path=%2Fmarketing',
			{ waitUntil: LOAD_STATE.DOM_CONTENT_LOADED }
		);

		// Open Settings once before the tests. Its first load reads the Google Ads
		// account and the Enhanced Conversions status, and each of them makes the
		// inbox refetch the notifications on the next visit. Without this, the first
		// settings change would refresh the inbox for that reason alone.
		await navigateWithoutReload( '/google/settings' );
		await expect(
			settingsPage.getEnhancedConversionsCheckbox()
		).toBeVisible();
		await expect( settingsPage.getCollectReviewsCheckbox() ).toBeVisible();
		await navigateWithoutReload( '/marketing' );
		await getSyncedNotificationCount( GCR_NOTIFICATIONS[ 0 ].id );
	} );

	test.afterAll( async () => {
		await saveMCSettings( GCR_SETTINGS_OFF );
		await clearGCRNotificationsDismissed();
		await clearOnboardedMerchant();
		await page.close();
	} );

	test( 'Shows both Google Customer Reviews notifications on load', async () => {
		for ( const { title } of GCR_NOTIFICATIONS ) {
			await expect( getNotificationCards( title ) ).toHaveCount( 1 );
		}

		await expectBadgeToMatchInbox();
	} );

	for ( const { id, title, getCheckbox } of GCR_NOTIFICATIONS ) {
		test( `Removes "${ title }" without a reload after its setting is turned on in Settings`, async () => {
			await navigateWithoutReload( '/google/settings' );
			await toggleSetting( getCheckbox( settingsPage ) );
			await navigateWithoutReload( '/marketing' );

			await expect( getNotificationCards( title ) ).toHaveCount( 0 );
			expect( await getSyncedNotificationCount( id ) ).toBe( 0 );
			await expectBadgeToMatchInbox();
		} );

		test( `Shows "${ title }" again without a reload after its setting is turned off in Settings`, async () => {
			await navigateWithoutReload( '/google/settings' );
			await toggleSetting( getCheckbox( settingsPage ) );
			await navigateWithoutReload( '/marketing' );

			await expect( getNotificationCards( title ) ).toHaveCount( 1 );
			expect( await getSyncedNotificationCount( id ) ).toBe( 1 );
			await expectBadgeToMatchInbox();
		} );
	}

	for ( const { id, title, cta, getCheckbox } of GCR_NOTIFICATIONS ) {
		test( `Removes "${ title }" and lowers the badge once when its button turns the setting on`, async () => {
			await getNotificationCards( title )
				.getByRole( 'link', { name: cta } )
				.click();

			// The button saves the setting, then opens Settings without a reload.
			await expect( getCheckbox( settingsPage ) ).toBeChecked();

			await navigateWithoutReload( '/marketing' );

			await expect( getNotificationCards( title ) ).toHaveCount( 0 );
			expect( await getSyncedNotificationCount( id ) ).toBe( 0 );
			await expectBadgeToMatchInbox();
		} );
	}
} );
