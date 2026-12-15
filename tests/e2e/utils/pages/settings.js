/**
 * Internal dependencies
 */
import MockRequests from '../mock-requests';
import { LOAD_STATE } from '../constants';
import adsReportProductsData from '../__fixtures__/ads-report-products.json';
import mcProductStatistics from '../__fixtures__/mc-product-statistics.json';

export default class SettingsPage extends MockRequests {
	/**
	 * @param {import('@playwright/test').Page} page
	 */
	constructor( page ) {
		super( page );
		this.page = page;
		this.youTubeAccountCard = this.page
			.locator( '.gla-account-card' )
			.filter( {
				has: this.page.getByText( 'YouTube', { exact: true } ),
			} );
		this.googleBusinessProfileAccountCard = this.page
			.locator( '.gla-account-card' )
			.filter( {
				has: this.page.getByText( 'Google Business Profile', {
					exact: true,
				} ),
			} );
		this.googleTagManagerAccountCard = this.page
			.locator( '.gla-account-card' )
			.filter( {
				has: this.page.getByText( 'Google Tag Manager', {
					exact: true,
				} ),
			} );
		this.searchConsoleAccountCard = this.page
			.locator( '.gla-account-card' )
			.filter( {
				has: this.page.getByText( 'Google Search Console', {
					exact: true,
				} ),
			} );
	}

	/**
	 * Close the Settings page.
	 *
	 * @return {Promise<void>}
	 */
	async closePage() {
		await this.page.close();
	}

	/**
	 * Go to the Settings page.
	 *
	 * @return {Promise<void>}
	 */
	async goto() {
		await this.page.goto(
			'/wp-admin/admin.php?page=wc-admin&path=%2Fgoogle%2Fsettings',
			{ waitUntil: LOAD_STATE.DOM_CONTENT_LOADED }
		);
	}

	/**
	 * Go to the Settings > Accounts tab.
	 *
	 * @param {string} [extraQuery=''] Additional query string to append.
	 * @return {Promise<void>}
	 */
	async gotoAccounts( extraQuery = '' ) {
		const query = extraQuery ? `&${ extraQuery }` : '';

		await this.page.goto(
			`/wp-admin/admin.php?page=wc-admin&path=%2Fgoogle%2Fsettings&section=accounts${ query }`,
			{ waitUntil: LOAD_STATE.DOM_CONTENT_LOADED }
		);
	}

	/**
	 * Mock all requests related to external accounts such as Merchant Center, Google, etc.
	 *
	 * @return {Promise<void>}
	 */
	async mockRequests() {
		await this.mockJetpackConnected();
		await this.mockGoogleConnected();
		await this.mockMCConnected();
		await this.mockAdsAccountConnected();
		await this.mockContactInformation();
		await this.mockSuccessfulSettingsSyncRequest();
		await this.mockEnhancedConversionsStatus();
		await this.fulfillAdsReportProducts( adsReportProductsData );
		await this.fulfillProductStatisticsRequest( mcProductStatistics );
		await this.mockYouTubeAccountNotConnected();
		await this.mockGoogleBusinessProfileNotConnected();
		// The Accounts page waits on this connection status to resolve
		// regardless of scope, so every test needs it mocked from the start.
		await this.mockTagManagerAccountNotConnected();
	}

	/**
	 * Mock the target audience request with the given countries.
	 *
	 * @param {Array<string>} [countries=['US']] country codes to be mocked.
	 * @return {Promise<void>}
	 */
	async mockTargetAudienceCountries( ...countries ) {
		await this.fulfillTargetAudience( {
			location: 'selected',
			countries: countries.length ? countries : [ 'US' ],
			locale: 'en_US',
			language: 'English',
		} );
	}

	/**
	 * Get the Enhanced Conversions checkbox.
	 *
	 * @return {Promise<import('@playwright/test').Locator>} The Enhanced Conversions checkbox
	 */
	getEnhancedConversionsCheckbox() {
		return this.page.getByRole( 'checkbox', {
			name: 'Send Enhanced Conversions data to Google Ads',
		} );
	}

	/**
	 * Get the Complete YouTube Setup button.
	 *
	 * @return {Promise<import('@playwright/test').Locator>} The Complete YouTube Setup button
	 */
	getYouTubeCompleteSetupButton() {
		return this.youTubeAccountCard.getByRole( 'button', {
			name: 'Complete setup',
		} );
	}

	/**
	 * Get the YouTube Connect button.
	 *
	 * @return {Promise<import('@playwright/test').Locator>} The Connect button.
	 */
	getYouTubeConnectButton() {
		return this.youTubeAccountCard.getByRole( 'button', {
			name: 'Connect',
		} );
	}

	/**
	 * Get the YouTube account actions button.
	 *
	 * @return {Promise<import('@playwright/test').Locator>} The actions button.
	 */
	getYouTubeAccountActionsButton() {
		return this.youTubeAccountCard.getByRole( 'button', {
			name: 'Account actions for YouTube',
		} );
	}

	/**
	 * Get the Disconnect item of the open account actions menu.
	 *
	 * @return {import('@playwright/test').Locator} The Disconnect menu item.
	 */
	getDisconnectMenuItem() {
		return this.page.getByRole( 'menuitem', {
			name: 'Disconnect',
		} );
	}

	/**
	 * Get the Google Business Profile "Connect" button, shown both to grant access and to connect a
	 * single location.
	 *
	 * @return {import('@playwright/test').Locator} The Connect button.
	 */
	getGoogleBusinessProfileConnectButton() {
		return this.googleBusinessProfileAccountCard.getByRole( 'button', {
			name: 'Connect',
		} );
	}

	/**
	 * Get the Google Business Profile location selector.
	 *
	 * @return {import('@playwright/test').Locator} The `<select>`.
	 */
	getGoogleBusinessProfileLocationSelect() {
		return this.googleBusinessProfileAccountCard.getByRole( 'combobox', {
			name: 'Select a location',
		} );
	}

	/**
	 * Get the Google Business Profile "Save" button (location selection).
	 *
	 * @return {import('@playwright/test').Locator} The Save button.
	 */
	getGoogleBusinessProfileSaveButton() {
		return this.googleBusinessProfileAccountCard.getByRole( 'button', {
			name: 'Save',
		} );
	}

	/**
	 * Get the Google Business Profile account actions button.
	 *
	 * @return {import('@playwright/test').Locator} The actions button.
	 */
	getGoogleBusinessProfileAccountActionsButton() {
		return this.googleBusinessProfileAccountCard.getByRole( 'button', {
			name: 'Account actions for Google Business Profile',
		} );
	}

	/**
	 * Register a wait for the Google Business Profile connect request.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerGoogleBusinessProfileConnectRequest() {
		return this.page.waitForRequest(
			( request ) =>
				/\/wc\/gla\/business-profile\/connect\b/.test(
					request.url()
				) && request.method() === 'GET'
		);
	}

	/**
	 * Register a wait for the request to connect a Google Business Profile location.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerGoogleBusinessProfileSelectLocationRequest() {
		return this.page.waitForRequest(
			( request ) =>
				/\/wc\/gla\/business-profile\/locations\b/.test(
					request.url()
				) && request.method() === 'POST'
		);
	}

	/**
	 * Register a wait for the Google Business Profile disconnect request.
	 *
	 * Matches the POST that @wordpress/api-fetch sends for DELETE operations,
	 * identified by the X-HTTP-Method-Override: DELETE header.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerGoogleBusinessProfileDisconnectRequest() {
		return this.page.waitForRequest(
			( request ) =>
				/\/wc\/gla\/business-profile\/connection\b/.test(
					request.url()
				) &&
				request.method() === 'POST' &&
				request.headers()[ 'x-http-method-override' ] === 'DELETE'
		);
	}

	/**
	 * Register a wait for the YouTube disconnect request.
	 *
	 * Matches the POST that @wordpress/api-fetch sends for DELETE operations,
	 * identified by the X-HTTP-Method-Override: DELETE header.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerYouTubeDisconnectRequest() {
		return this.page.waitForRequest(
			( request ) =>
				request.url().includes( '/gla/youtube/connection' ) &&
				request.method() === 'POST' &&
				request.headers()[ 'x-http-method-override' ] === 'DELETE'
		);
	}

	/**
	 * Await for the YouTube connect request.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerYouTubeConnectRequest() {
		return this.page.waitForRequest(
			( request ) =>
				/\/wc\/gla\/youtube\/connect(?:\?|$)/.test( request.url() ) &&
				request.method() === 'POST'
		);
	}

	/**
	 * Get the Google Search Console Connect button.
	 *
	 * @return {Promise<import('@playwright/test').Locator>} The Connect button.
	 */
	getSearchConsoleConnectButton() {
		return this.searchConsoleAccountCard.getByRole( 'button', {
			name: 'Connect',
		} );
	}

	/**
	 * Get the Google Search Console card's "Connected" badge.
	 *
	 * @return {import('@playwright/test').Locator} The Connected badge.
	 */
	getSearchConsoleConnectedBadge() {
		return this.searchConsoleAccountCard.getByText( 'Connected', {
			exact: true,
		} );
	}

	/**
	 * Get the Google Search Console account actions button.
	 *
	 * @return {Promise<import('@playwright/test').Locator>} The actions button.
	 */
	getSearchConsoleAccountActionsButton() {
		return this.searchConsoleAccountCard.getByRole( 'button', {
			name: 'Account actions for Google Search Console',
		} );
	}

	/**
	 * Get the Google Search Console Disconnect menu item.
	 *
	 * @return {Promise<import('@playwright/test').Locator>} The Disconnect menu item.
	 */
	getSearchConsoleDisconnectMenuItem() {
		return this.page.getByRole( 'menuitem', {
			name: 'Disconnect',
		} );
	}

	/**
	 * Get the Google Search Console property selector.
	 *
	 * @return {import('@playwright/test').Locator} The property select control.
	 */
	getSearchConsolePropertySelect() {
		return this.searchConsoleAccountCard.locator( 'select' );
	}

	/**
	 * Get the button that saves the selected Google Search Console property.
	 *
	 * @return {import('@playwright/test').Locator} The Save button.
	 */
	getSearchConsoleSavePropertyButton() {
		return this.searchConsoleAccountCard.getByRole( 'button', {
			name: 'Save',
		} );
	}

	/**
	 * Get the button that creates a new Google Search Console property.
	 *
	 * @return {import('@playwright/test').Locator} The create-new-property button.
	 */
	getSearchConsoleCreateNewPropertyButton() {
		return this.searchConsoleAccountCard.getByRole( 'button', {
			name: 'Create new property',
		} );
	}

	/**
	 * Register a wait for the Google Search Console connect request.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerSearchConsoleConnectRequest() {
		return this.page.waitForRequest(
			( request ) =>
				/\/wc\/gla\/search-console\/connect(?:\?|$)/.test(
					request.url()
				) && request.method() === 'GET'
		);
	}

	/**
	 * Register a wait for the Google Search Console disconnect request.
	 *
	 * Matches the POST that @wordpress/api-fetch sends for DELETE operations,
	 * identified by the X-HTTP-Method-Override: DELETE header.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerSearchConsoleDisconnectRequest() {
		return this.page.waitForRequest(
			( request ) =>
				request.url().includes( '/gla/search-console/connection' ) &&
				request.method() === 'POST' &&
				request.headers()[ 'x-http-method-override' ] === 'DELETE'
		);
	}

	/**
	 * Register a wait for the Google Search Console property-selection request.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerSearchConsolePropertySelectionRequest() {
		return this.page.waitForRequest(
			( request ) =>
				request.url().includes( '/gla/search-console/properties' ) &&
				request.method() === 'POST'
		);
	}

	/**
	 * Register the request when the enhanced conversions checkbox is checked or unchecked.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	async registerEnhancedConversionsStatusRequests() {
		return this.page.waitForRequest(
			( request ) =>
				request.url().includes( '/gla/ads/settings' ) &&
				request.method() === 'POST'
		);
	}

	/**
	 * Register requests sent when saving target audience settings.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerTargetAudienceSaveRequests() {
		return this.page.waitForRequest(
			( request ) =>
				request.url().includes( '/gla/mc/target_audience' ) &&
				request.method() === 'POST'
		);
	}

	/**
	 * Get the Google Tag Manager "Allow access" button.
	 *
	 * @return {import('@playwright/test').Locator} The Allow access button.
	 */
	getGoogleTagManagerAllowAccessButton() {
		return this.googleTagManagerAccountCard.getByRole( 'button', {
			name: 'Allow access',
		} );
	}

	/**
	 * Get the Google Tag Manager "Connect" button.
	 *
	 * @return {import('@playwright/test').Locator} The Connect button.
	 */
	getGoogleTagManagerConnectButton() {
		return this.googleTagManagerAccountCard.getByRole( 'button', {
			name: 'Connect',
		} );
	}

	/**
	 * Get the Google Tag Manager "Create new account" link.
	 *
	 * @return {import('@playwright/test').Locator} The link.
	 */
	getGoogleTagManagerCreateAccountLink() {
		return this.googleTagManagerAccountCard.getByRole( 'link', {
			name: 'Create new account',
		} );
	}

	/**
	 * Get the Google Tag Manager account/container selector — whichever one the card's current
	 * state is showing; only one is ever rendered at a time.
	 *
	 * @return {import('@playwright/test').Locator} The `<select>`.
	 */
	getGoogleTagManagerSelect() {
		return this.googleTagManagerAccountCard.locator( 'select' );
	}

	/**
	 * Get the Google Tag Manager "Create new container" button, which opens the create modal
	 * and is styled as a link.
	 *
	 * @return {import('@playwright/test').Locator} The button.
	 */
	getGoogleTagManagerCreateContainerButton() {
		return this.googleTagManagerAccountCard.getByRole( 'button', {
			name: 'Create new container',
		} );
	}

	/**
	 * Get the Google Tag Manager "Save" button (container selection).
	 *
	 * @return {import('@playwright/test').Locator} The Save button.
	 */
	getGoogleTagManagerSaveButton() {
		return this.googleTagManagerAccountCard.getByRole( 'button', {
			name: 'Save',
		} );
	}

	/**
	 * Get the Google Tag Manager "Try again" button, shown after a failed connection attempt.
	 *
	 * @return {import('@playwright/test').Locator} The Try again button.
	 */
	getGoogleTagManagerTryAgainButton() {
		return this.googleTagManagerAccountCard.getByRole( 'button', {
			name: 'Try again',
		} );
	}

	/**
	 * Get the Google Tag Manager account actions button.
	 *
	 * @return {import('@playwright/test').Locator} The actions button.
	 */
	getGoogleTagManagerAccountActionsButton() {
		return this.googleTagManagerAccountCard.getByRole( 'button', {
			name: 'Account actions for Google Tag Manager',
		} );
	}

	/**
	 * Get the Google Tag Manager "Open Google Tag Manager" menu item.
	 *
	 * @return {import('@playwright/test').Locator} The menu item.
	 */
	getGoogleTagManagerOpenMenuItem() {
		return this.page.getByRole( 'menuitem', {
			name: 'Open Google Tag Manager',
		} );
	}

	/**
	 * Get the Google Tag Manager Disconnect menu item.
	 *
	 * @return {import('@playwright/test').Locator} The Disconnect menu item.
	 */
	getGoogleTagManagerDisconnectMenuItem() {
		return this.page.getByRole( 'menuitem', {
			name: 'Disconnect',
		} );
	}

	/**
	 * Register a wait for the Google Tag Manager "Connect" (select account) request.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerGoogleTagManagerSelectAccountRequest() {
		return this.page.waitForRequest(
			( request ) =>
				/\/wc\/gla\/tag-manager\/accounts\b/.test( request.url() ) &&
				request.method() === 'POST'
		);
	}

	/**
	 * Register a wait for the Google Tag Manager "Save" (select container) request.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerGoogleTagManagerSelectContainerRequest() {
		return this.page.waitForRequest(
			( request ) =>
				/\/wc\/gla\/tag-manager\/containers\b/.test( request.url() ) &&
				request.method() === 'POST'
		);
	}

	/**
	 * Register a wait for the Google Tag Manager disconnect request.
	 *
	 * Matches the POST that @wordpress/api-fetch sends for DELETE operations,
	 * identified by the X-HTTP-Method-Override: DELETE header.
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerGoogleTagManagerDisconnectRequest() {
		return this.page.waitForRequest(
			( request ) =>
				request.url().includes( '/gla/tag-manager/connection' ) &&
				request.method() === 'POST' &&
				request.headers()[ 'x-http-method-override' ] === 'DELETE'
		);
	}

	/**
	 * Get the "Collect reviews after purchase" checkbox.
	 *
	 * @return {import('@playwright/test').Locator} The checkbox.
	 */
	getCollectReviewsCheckbox() {
		return this.page.getByRole( 'checkbox', {
			name: 'Collect reviews after purchase',
		} );
	}

	/**
	 * Get the "Google store widget" checkbox.
	 *
	 * @return {import('@playwright/test').Locator} The checkbox.
	 */
	getBadgeWidgetCheckbox() {
		return this.page.getByRole( 'checkbox', {
			name: 'Google store widget',
		} );
	}

	/**
	 * Get a Badge Widget position radio option, by its visible label.
	 *
	 * @param {string} label E.g. 'Right bottom' or 'Left bottom'.
	 * @return {import('@playwright/test').Locator} The radio option.
	 */
	getBadgeWidgetPositionRadio( label ) {
		return this.page.getByRole( 'radio', { name: label } );
	}

	/**
	 * Register the request sent when saving Merchant Center settings
	 * (including the Google Customer Reviews fields).
	 *
	 * @return {Promise<import('@playwright/test').Request>} The request.
	 */
	registerGCRSettingsSaveRequest() {
		return this.page.waitForRequest(
			( request ) =>
				request.url().includes( '/gla/mc/settings' ) &&
				request.method() === 'POST'
		);
	}
}
