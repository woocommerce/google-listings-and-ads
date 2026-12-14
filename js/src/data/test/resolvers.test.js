/**
 * Internal dependencies
 */
import {
	getMCIssues,
	getGoogleAdsAccount,
	getGoogleTagManagerAccount,
	getExistingGoogleTagManagerAccounts,
	getGoogleTagManagerContainers,
	getNotifications,
} from '~/data/resolvers';
import TYPES from '~/data/action-types';

describe( 'getNotifications.shouldInvalidate', () => {
	it.each( [
		TYPES.DISMISS_NOTIFICATION,
		TYPES.RECEIVE_ACCOUNTS_GOOGLE_ADS,
		TYPES.DISCONNECT_ACCOUNTS_GOOGLE_ADS,
		TYPES.RECEIVE_ADS_ENHANCED_CONVERSIONS,
	] )( 'returns true for %s', ( type ) => {
		expect( getNotifications.shouldInvalidate( { type } ) ).toBe( true );
	} );

	it( 'returns false for unrelated actions', () => {
		expect(
			getNotifications.shouldInvalidate( {
				type: TYPES.RECEIVE_ACCOUNTS_GOOGLE_MC,
			} )
		).toBe( false );
	} );
} );

describe( 'getGoogleAdsAccount.shouldInvalidate', () => {
	it( 'invalidates on a Google Ads disconnect with invalidateRelatedState', () => {
		expect(
			getGoogleAdsAccount.shouldInvalidate( {
				type: TYPES.DISCONNECT_ACCOUNTS_GOOGLE_ADS,
				invalidateRelatedState: true,
			} )
		).toBe( true );
	} );

	// Invalidating would reset its resolution and swap the Accounts page for a spinner; the
	// disconnect action fetches the Google Ads connection instead.
	it( 'does not invalidate on a Google Tag Manager disconnect', () => {
		expect(
			getGoogleAdsAccount.shouldInvalidate( {
				type: TYPES.DISCONNECT_ACCOUNTS_GOOGLE_TAG_MANAGER,
				invalidateRelatedState: true,
			} )
		).toBeFalsy();
	} );
} );

describe( 'getGoogleTagManagerAccount', () => {
	it( 'has no shouldInvalidate hook, so a disconnect never triggers a refetch that could clobber the local reset', () => {
		expect( getGoogleTagManagerAccount.shouldInvalidate ).toBeUndefined();
	} );
} );

describe( 'getExistingGoogleTagManagerAccounts.shouldInvalidate', () => {
	it( 'invalidates on a Google Tag Manager disconnect with invalidateRelatedState', () => {
		expect(
			getExistingGoogleTagManagerAccounts.shouldInvalidate( {
				type: TYPES.DISCONNECT_ACCOUNTS_GOOGLE_TAG_MANAGER,
				invalidateRelatedState: true,
			} )
		).toBe( true );
	} );

	it( 'does not invalidate a Google Tag Manager disconnect without invalidateRelatedState', () => {
		expect(
			getExistingGoogleTagManagerAccounts.shouldInvalidate( {
				type: TYPES.DISCONNECT_ACCOUNTS_GOOGLE_TAG_MANAGER,
			} )
		).toBeFalsy();
	} );

	it( 'does not invalidate on an unrelated action', () => {
		expect(
			getExistingGoogleTagManagerAccounts.shouldInvalidate( {
				type: TYPES.DISCONNECT_ACCOUNTS_YOUTUBE,
				invalidateRelatedState: true,
			} )
		).toBeFalsy();
	} );
} );

describe( 'getGoogleTagManagerContainers.shouldInvalidate', () => {
	it( 'delegates the disconnect check to getExistingGoogleTagManagerAccounts.shouldInvalidate, rather than duplicating it', () => {
		expect(
			getGoogleTagManagerContainers.shouldInvalidate( {
				type: TYPES.DISCONNECT_ACCOUNTS_GOOGLE_TAG_MANAGER,
				invalidateRelatedState: true,
			} )
		).toBe( true );

		expect(
			getGoogleTagManagerContainers.shouldInvalidate( {
				type: TYPES.DISCONNECT_ACCOUNTS_GOOGLE_TAG_MANAGER,
			} )
		).toBeFalsy();
	} );

	it( 'invalidates when a fresh account payload is received, since the container list belongs to whichever account is currently selected', () => {
		expect(
			getGoogleTagManagerContainers.shouldInvalidate( {
				type: TYPES.RECEIVE_ACCOUNTS_GOOGLE_TAG_MANAGER,
			} )
		).toBe( true );
	} );

	it( 'does not invalidate on an unrelated action', () => {
		expect(
			getGoogleTagManagerContainers.shouldInvalidate( {
				type: TYPES.DISCONNECT_ACCOUNTS_YOUTUBE,
				invalidateRelatedState: true,
			} )
		).toBeFalsy();
	} );
} );

describe( 'getMCIssues', () => {
	it.each( [ 'account', 'product' ] )(
		'requests the issues of the "%s" type',
		( issueType ) => {
			const generator = getMCIssues( {
				issue_type: issueType,
				page: 1,
				per_page: 5,
			} );

			const { value } = generator.next();

			expect( value.request.path ).toBe(
				`/wc/gla/mc/issues/${ issueType }?page=1&per_page=5`
			);
		}
	);

	it.each( [ undefined, '' ] )(
		'requests the account issues when the issue type is %p',
		( issueType ) => {
			const generator = getMCIssues( { issue_type: issueType } );

			const { value } = generator.next();

			expect( value.request.path ).toBe( '/wc/gla/mc/issues/account' );
		}
	);

	it.each( [
		'../../jetpack/connect',
		'../../../../wp/v2/users?_method=POST&username=poc',
		'ACCOUNT',
		[ 'account' ],
	] )(
		'does not send any request when the issue type is %p',
		( issueType ) => {
			const generator = getMCIssues( {
				issue_type: issueType,
				page: 1,
			} );

			expect( generator.next() ).toEqual( {
				done: true,
				value: undefined,
			} );
		}
	);
} );
