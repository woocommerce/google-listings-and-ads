/**
 * External dependencies
 */
import { act, render, renderHook, screen } from '@testing-library/react';
import { getHistory } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import useNotificationsSystemMap from './useNotificationsSystemMap';
import useGoogleAccount from '~/hooks/useGoogleAccount';
import useGoogleMCAccount from '~/hooks/useGoogleMCAccount';
import useSettings from '~/hooks/useSettings';
import { handleApiError } from '~/utils/handleError';
import { getAccountsSettingsUrl, getProductFeedUrl } from '~/utils/urls';
import { glaData } from '~/constants';
import { useAppDispatch } from '~/data';

jest.mock( '~/hooks/useGoogleAccount', () =>
	jest.fn().mockName( 'useGoogleAccount' )
);

jest.mock( '~/hooks/useGoogleMCAccount', () =>
	jest.fn().mockName( 'useGoogleMCAccount' )
);

jest.mock( '~/hooks/useSettings', () => jest.fn().mockName( 'useSettings' ) );

jest.mock( '~/data', () => ( {
	...jest.requireActual( '~/data' ),
	useAppDispatch: jest.fn(),
} ) );

jest.mock( '~/utils/handleError', () => ( {
	handleApiError: jest.fn(),
} ) );

const saveSettings = jest.fn();
const updateEnhancedConversionsStatus = jest.fn();
const push = jest.fn();
const dismissNotification = jest.fn();
const persistDismissal = jest.fn();

jest.mock( '@woocommerce/navigation', () => ( {
	...jest.requireActual( '@woocommerce/navigation' ),
	getHistory: jest.fn(),
} ) );

const createMockEvent = () => ( {
	preventDefault: jest.fn(),
	currentTarget: {
		getAttribute: jest.fn().mockReturnValue( '/settings-href' ),
	},
} );

describe( 'useNotificationsSystemMap', () => {
	beforeEach( () => {
		jest.clearAllMocks();

		useGoogleAccount.mockReturnValue( {
			google: { active: 'yes', email: 'john@doe.email' },
			hasFinishedResolution: true,
		} );
		useGoogleMCAccount.mockReturnValue( {
			hasGoogleMCConnection: true,
			hasFinishedResolution: true,
		} );
		useSettings.mockReturnValue( {
			settings: {
				gcr_collect_reviews_after_purchase: false,
				gcr_badge_widget_enabled: false,
			},
			saveSettings,
		} );
		useAppDispatch.mockReturnValue( {
			updateEnhancedConversionsStatus,
			dismissNotification: persistDismissal,
		} );
		getHistory.mockReturnValue( { push } );
	} );

	describe( 'business-profile-available', () => {
		it( 'returns the Business Profile availability copy', () => {
			const { result } = renderHook( () => useNotificationsSystemMap() );
			const config = result.current[ 'business-profile-available' ];

			expect( config.title ).toBe(
				'Share your WordPress posts on Google'
			);
			expect( config.description ).toBe(
				'Connect your Google Business Profile to publish WordPress posts to your selected business location on Google.'
			);
		} );

		it( 'links the CTA to the Business Profile card on the accounts settings page', () => {
			const { result } = renderHook( () => useNotificationsSystemMap() );
			const { actions } = result.current[ 'business-profile-available' ];

			expect( actions ).toHaveLength( 1 );
			expect( actions[ 0 ] ).toMatchObject( {
				id: 'connect-business-profile',
				href: getAccountsSettingsUrl( {
					'focus-account-card': 'business-profile',
				} ),
				children: 'Connect now',
			} );
		} );
	} );

	it( 'defines the google-customer-reviews-collect-reviews notification content and CTA', () => {
		const { result } = renderHook( () => useNotificationsSystemMap() );
		const config =
			result.current[ 'google-customer-reviews-collect-reviews' ];

		expect( config.title ).toBe( 'Collect Google Reviews after purchase' );
		expect( config.description ).toBe(
			'Google Reviews provide free social proof, increased organic visibility, and a boost to advertising performance.'
		);
		expect( config.actions ).toHaveLength( 1 );
		expect( config.actions[ 0 ] ).toEqual(
			expect.objectContaining( {
				children: 'Enable reviews collection',
				onClick: expect.any( Function ),
			} )
		);
	} );

	it( 'defines the google-customer-reviews-badge-widget notification content and CTA', () => {
		const { result } = renderHook( () => useNotificationsSystemMap() );
		const config = result.current[ 'google-customer-reviews-badge-widget' ];

		expect( config.title ).toBe( 'Add your store rating widget' );
		expect( config.description ).toBe(
			'Show Google-verified ratings and reviews on your site and boost shopper trust and conversions.'
		);
		expect( config.actions ).toHaveLength( 1 );
		expect( config.actions[ 0 ] ).toEqual(
			expect.objectContaining( {
				children: 'Add widget',
				onClick: expect.any( Function ),
			} )
		);
	} );

	it( 'defines the google-account-disconnected notification with a CTA to the Google account reconnect page', () => {
		const { result } = renderHook( () => useNotificationsSystemMap() );
		const config = result.current[ 'google-account-disconnected' ];

		expect( config.title ).toBe( 'Reconnect your Google account' );
		expect( config.description ).toMatch(
			'Your Google account was disconnected from this store. Product sync and campaign management have stopped.'
		);
		expect( config.actions ).toHaveLength( 1 );
		expect( config.actions[ 0 ] ).toEqual(
			expect.objectContaining( {
				children: 'Reconnect account',
				href: expect.stringContaining(
					'subpath=%2Freconnect-google-account'
				),
			} )
		);
	} );

	it( 'defines the google-account-no-access notification with the connected email and a CTA to the Google account reconnect page', () => {
		const { result } = renderHook( () => useNotificationsSystemMap() );
		const config = result.current[ 'google-account-no-access' ];

		expect( config.isReady ).toBe( true );
		expect( config.title ).toBe(
			"Your Google account doesn't have access"
		);
		render( config.description );
		expect( screen.getByText( 'john@doe.email' ).tagName ).toBe( 'STRONG' );
		expect(
			screen.getByText(
				/Google Merchant Center and\/or Google Ads account/
			)
		).toBeTruthy();
		expect( config.actions ).toHaveLength( 1 );
		expect( config.actions[ 0 ] ).toEqual(
			expect.objectContaining( {
				children: 'Reconnect account',
				href: expect.stringContaining(
					'subpath=%2Freconnect-google-account'
				),
			} )
		);
	} );

	describe( 'for a store that set up Google Ads only', () => {
		beforeEach( () => {
			glaData.mcSetupComplete = false;
		} );

		afterEach( () => {
			glaData.mcSetupComplete = true;
		} );

		it( 'leaves product sync out of the google-account-disconnected notification', () => {
			const { result } = renderHook( () => useNotificationsSystemMap() );
			const { description } =
				result.current[ 'google-account-disconnected' ];

			expect( description ).toBe(
				'Your Google account was disconnected from this store. Campaign management has stopped. Reconnect your Google account to restart it.'
			);
		} );

		it( 'names only the Google Ads account in the google-account-no-access notification', () => {
			const { result } = renderHook( () => useNotificationsSystemMap() );

			render( result.current[ 'google-account-no-access' ].description );

			expect(
				screen.getByText( /access to the store's Google Ads account/ )
			).toBeTruthy();
			expect( screen.queryByText( /Product sync/ ) ).toBeNull();
		} );
	} );

	it( 'is not ready to show the google-account-no-access notification until the Google account resolves', () => {
		useGoogleAccount.mockReturnValue( {
			google: undefined,
			hasFinishedResolution: false,
		} );

		const { result } = renderHook( () => useNotificationsSystemMap() );

		expect( result.current[ 'google-account-no-access' ].isReady ).toBe(
			false
		);
	} );

	it( "saves gcr_collect_reviews_after_purchase, blocks default navigation, dismisses the notification, and navigates to the anchor's href once the save succeeds", async () => {
		saveSettings.mockResolvedValue( {} );

		const { result } = renderHook( () => useNotificationsSystemMap() );
		const action =
			result.current[ 'google-customer-reviews-collect-reviews' ]
				.actions[ 0 ];
		const event = createMockEvent();

		await act( async () => {
			await action.onClick( event, dismissNotification );
		} );

		expect( event.preventDefault ).toHaveBeenCalled();
		expect( saveSettings ).toHaveBeenCalledWith(
			expect.objectContaining( {
				gcr_collect_reviews_after_purchase: true,
			} )
		);
		expect( dismissNotification ).toHaveBeenCalledWith(
			'google-customer-reviews-collect-reviews'
		);
		expect( push ).toHaveBeenCalledWith( '/settings-href' );
	} );

	it( "saves gcr_badge_widget_enabled, blocks default navigation, dismisses the notification, and navigates to the anchor's href once the save succeeds", async () => {
		saveSettings.mockResolvedValue( {} );

		const { result } = renderHook( () => useNotificationsSystemMap() );
		const action =
			result.current[ 'google-customer-reviews-badge-widget' ]
				.actions[ 0 ];
		const event = createMockEvent();

		await act( async () => {
			await action.onClick( event, dismissNotification );
		} );

		expect( event.preventDefault ).toHaveBeenCalled();
		expect( saveSettings ).toHaveBeenCalledWith(
			expect.objectContaining( {
				gcr_badge_widget_enabled: true,
			} )
		);
		expect( dismissNotification ).toHaveBeenCalledWith(
			'google-customer-reviews-badge-widget'
		);
		expect( push ).toHaveBeenCalledWith( '/settings-href' );
	} );

	it( 'reports an error and does not dismiss or navigate when saving the setting fails', async () => {
		const error = { message: 'Something went wrong' };
		saveSettings.mockRejectedValue( error );

		const { result } = renderHook( () => useNotificationsSystemMap() );
		const action =
			result.current[ 'google-customer-reviews-collect-reviews' ]
				.actions[ 0 ];

		await act( async () => {
			await action.onClick( createMockEvent(), dismissNotification );
		} );

		expect( handleApiError ).toHaveBeenCalledWith(
			error,
			expect.any( String )
		);
		expect( dismissNotification ).not.toHaveBeenCalled();
		expect( push ).not.toHaveBeenCalled();
	} );

	it( "disables the collect-reviews action's own button while its setting is saving", async () => {
		let resolveSave;
		saveSettings.mockReturnValue(
			new Promise( ( resolve ) => {
				resolveSave = resolve;
			} )
		);

		const { result } = renderHook( () => useNotificationsSystemMap() );
		const action =
			result.current[ 'google-customer-reviews-collect-reviews' ]
				.actions[ 0 ];

		act( () => {
			action.onClick( createMockEvent(), dismissNotification );
		} );

		expect(
			result.current[ 'google-customer-reviews-collect-reviews' ]
				.actions[ 0 ].disabled
		).toBe( true );
		expect(
			result.current[ 'google-customer-reviews-badge-widget' ]
				.actions[ 0 ].disabled
		).toBe( false );

		await act( async () => {
			resolveSave( {} );
		} );

		expect(
			result.current[ 'google-customer-reviews-collect-reviews' ]
				.actions[ 0 ].disabled
		).toBe( false );
	} );

	it( 'defines the mpn-migration-available notification with a CTA that opens the migration dialog on Product Feed', () => {
		const { result } = renderHook( () => useNotificationsSystemMap() );
		const config = result.current[ 'mpn-migration-available' ];

		expect( config.title ).toBe(
			'Migrate your MPNs to the new WooCommerce MPN field'
		);
		expect( config.description ).toBe(
			'Since version 11.4, WooCommerce includes an MPN field under Product data > Inventory. Migrate the MPNs from the Google for WooCommerce tab to this field to manage all your product identifiers in one place.'
		);
		expect( config.actions ).toHaveLength( 1 );
		expect( config.actions[ 0 ] ).toMatchObject( {
			id: 'start-mpn-migration',
			href: getProductFeedUrl( { 'mpn-migration': 'confirm' } ),
			children: 'Start migration',
		} );
	} );

	describe( 'tag-manager-available', () => {
		it( 'returns the Tag Manager availability copy', () => {
			const { result } = renderHook( () => useNotificationsSystemMap() );
			const config = result.current[ 'tag-manager-available' ];

			expect( config.title ).toBe(
				'Manage all your Google tags in one place'
			);
			expect( config.description ).toBe(
				'Connect Google Tag Manager to add and update tracking and marketing tags across your store without editing code.'
			);
		} );

		it( 'links the CTA to the Tag Manager card on the accounts settings page', () => {
			const { result } = renderHook( () => useNotificationsSystemMap() );
			const { actions } = result.current[ 'tag-manager-available' ];

			expect( actions ).toHaveLength( 1 );
			expect( actions[ 0 ] ).toMatchObject( {
				id: 'connect-tag-manager',
				href: getAccountsSettingsUrl( {
					'focus-account-card': 'tag-manager',
				} ),
				children: 'Connect now',
			} );
		} );
	} );

	it( 'defines the Search Console notification content and Accounts CTA', () => {
		const { result } = renderHook( () => useNotificationsSystemMap() );
		expect( Object.keys( result.current ) ).toContain(
			'search-console-not-connected'
		);

		const config = result.current[ 'search-console-not-connected' ];

		expect( config.title ).toBe(
			'Discover how shoppers find you on Google'
		);
		expect( config.description ).toBe(
			'Connect your Search Console profile to see how shoppers find your store in organic Google Search, including clicks, impressions, and top queries.'
		);
		expect( config.actions ).toEqual( [
			{
				id: 'connect-search-console',
				href: getAccountsSettingsUrl( {
					'focus-account-card': 'search-console',
				} ),
				children: 'Connect now',
			},
		] );
	} );

	describe( 'enhanced-conversions-off', () => {
		const getAction = ( result ) =>
			result.current[ 'enhanced-conversions-off' ].actions[ 0 ];

		it( 'keeps the notification content and CTA label', () => {
			const { result } = renderHook( () => useNotificationsSystemMap() );
			const config = result.current[ 'enhanced-conversions-off' ];

			expect( config.title ).toBe(
				'Enable Enhanced Conversions for accurate reporting'
			);
			expect( config.actions ).toHaveLength( 1 );
			expect( getAction( result ) ).toEqual(
				expect.objectContaining( {
					id: 'enable-feature',
					children: 'Enable Feature',
					onClick: expect.any( Function ),
				} )
			);
		} );

		it( "enables Enhanced Conversions, dismisses the notification, and navigates to the anchor's href once the save succeeds", async () => {
			updateEnhancedConversionsStatus.mockResolvedValue( {} );

			const { result } = renderHook( () => useNotificationsSystemMap() );
			const event = createMockEvent();

			await act( async () => {
				await getAction( result ).onClick( event, dismissNotification );
			} );

			expect( event.preventDefault ).toHaveBeenCalled();
			expect( updateEnhancedConversionsStatus ).toHaveBeenCalledWith(
				true
			);
			expect( saveSettings ).not.toHaveBeenCalled();
			expect( dismissNotification ).toHaveBeenCalledWith(
				'enhanced-conversions-off'
			);
			expect( push ).toHaveBeenCalledWith( '/settings-href' );
		} );

		it( 'does not dismiss or navigate when enabling fails, leaving error reporting to the action', async () => {
			updateEnhancedConversionsStatus.mockRejectedValue(
				new Error( 'Something went wrong' )
			);

			const { result } = renderHook( () => useNotificationsSystemMap() );

			await act( async () => {
				await getAction( result ).onClick(
					createMockEvent(),
					dismissNotification
				);
			} );

			// `updateEnhancedConversionsStatus` surfaces its own notice, so the
			// hook must not report the error a second time.
			expect( handleApiError ).not.toHaveBeenCalled();
			expect( dismissNotification ).not.toHaveBeenCalled();
			expect( push ).not.toHaveBeenCalled();
			expect( getAction( result ).disabled ).toBe( false );
		} );

		it( 'disables its own button while saving', async () => {
			let resolveSave;
			updateEnhancedConversionsStatus.mockReturnValue(
				new Promise( ( resolve ) => {
					resolveSave = resolve;
				} )
			);

			const { result } = renderHook( () => useNotificationsSystemMap() );

			act( () => {
				getAction( result ).onClick(
					createMockEvent(),
					dismissNotification
				);
			} );

			expect( getAction( result ).disabled ).toBe( true );
			expect(
				result.current[ 'google-customer-reviews-collect-reviews' ]
					.actions[ 0 ].disabled
			).toBe( false );

			await act( async () => {
				resolveSave( {} );
			} );

			expect( getAction( result ).disabled ).toBe( false );
		} );
	} );

	describe.each( [
		[
			'cyo-survey-spend',
			'How did your Google Ads sign-up offer work for you?',
			'You may have claimed an introductory offer when launching your campaigns. Take a quick 4-minute survey to help WooCommerce and Google improve future merchant incentives.',
			'Share your thoughts',
			'https://forms.gle/RyGfPnPHEshzDvL88',
		],
		[
			'cyo-survey-no-spend',
			'Tell us about your Google Ads sign-up offer',
			'Even if you haven’t started running ads yet, your feedback matters. Take a quick 2-minute survey to help us improve the setup and offer experience for store owners.',
			'Give quick feedback',
			'https://forms.gle/i4qugA7rgm4o4j5K9',
		],
	] )( 'the %s notification', ( id, title, description, label, href ) => {
		const getAction = () => {
			const { result } = renderHook( () => useNotificationsSystemMap() );
			return result.current[ id ].actions[ 0 ];
		};

		it( 'defines the survey copy and a CTA that opens the form in a new tab', () => {
			const { result } = renderHook( () => useNotificationsSystemMap() );
			const config = result.current[ id ];

			expect( config.title ).toBe( title );
			expect( config.description ).toBe( description );
			expect( config.actions ).toHaveLength( 1 );
			expect( config.actions[ 0 ] ).toEqual(
				expect.objectContaining( {
					href,
					target: '_blank',
					rel: 'noopener noreferrer',
					children: label,
					onClick: expect.any( Function ),
				} )
			);
		} );

		it( 'persists the dismissal, then removes the card, without blocking the link from opening', async () => {
			persistDismissal.mockResolvedValue( {} );
			const action = getAction();
			const event = createMockEvent();

			await act( async () => {
				await action.onClick( event, dismissNotification );
			} );

			expect( persistDismissal ).toHaveBeenCalledTimes( 1 );
			expect( persistDismissal ).toHaveBeenCalledWith( id );
			expect( dismissNotification ).toHaveBeenCalledTimes( 1 );
			expect( dismissNotification ).toHaveBeenCalledWith( id );
			expect(
				persistDismissal.mock.invocationCallOrder[ 0 ]
			).toBeLessThan( dismissNotification.mock.invocationCallOrder[ 0 ] );
			expect( event.preventDefault ).not.toHaveBeenCalled();
		} );

		it( 'keeps the card and lets no error escape when persisting the dismissal fails', async () => {
			persistDismissal.mockRejectedValue( new Error( 'Request failed' ) );
			const action = getAction();
			const event = createMockEvent();

			await act( async () => {
				await expect(
					action.onClick( event, dismissNotification )
				).resolves.toBeUndefined();
			} );

			expect( persistDismissal ).toHaveBeenCalledWith( id );
			expect( dismissNotification ).not.toHaveBeenCalled();
			expect( event.preventDefault ).not.toHaveBeenCalled();
		} );
	} );
} );
