/**
 * Internal dependencies
 */
import toScopeState from './toScopeState';

// Simulate the scopes array returned from Google API.
const genScopes = ( ...names ) => {
	const scopeMap = new Map( [
		// Manage product listings and accounts for Google Shopping
		[ 'content', 'https://www.googleapis.com/auth/content' ],
		// Manage AdWords campaigns
		[ 'ad_words', 'https://www.googleapis.com/auth/adwords' ],
		// Manage new site verifications with Google
		[
			'site_verification_verify_only',
			'https://www.googleapis.com/auth/siteverification.verify_only',
		],
		// Manage Google Business Profile accounts, locations and posts
		[
			'business_manage',
			'https://www.googleapis.com/auth/business.manage',
		],
		// Read Google Tag Manager accounts and containers
		[
			'tag_manager_readonly',
			'https://www.googleapis.com/auth/tagmanager.readonly',
		],
	] );

	return names.reduce( ( acc, name ) => {
		if ( scopeMap.has( name ) ) {
			acc.push( scopeMap.get( name ) );
		}
		return acc;
	}, [] );
};

describe( 'toScopeState', () => {
	let contentScopes;
	let siteVerificationScopes;
	let gmcScopes;
	let adsScopes;
	let contentAndAdsdScopes;
	let gbpScopes;
	let gtmScopes;
	let allScopes;

	beforeEach( () => {
		contentScopes = genScopes( 'content' );
		siteVerificationScopes = genScopes( 'site_verification_verify_only' );
		gmcScopes = genScopes( 'content', 'site_verification_verify_only' );
		adsScopes = genScopes( 'ad_words' );
		contentAndAdsdScopes = genScopes( 'content', 'ad_words' );
		gbpScopes = genScopes( 'business_manage' );
		gtmScopes = genScopes( 'tag_manager_readonly' );
		allScopes = genScopes(
			'content',
			'site_verification_verify_only',
			'ad_words'
		);
	} );

	it( 'should return an object structure containing four properties', () => {
		const scopeState = toScopeState( false, [] );

		expect( scopeState ).toHaveProperty( 'gmcRequired' );
		expect( scopeState ).toHaveProperty( 'adsRequired' );
		expect( scopeState ).toHaveProperty( 'gbpRequired' );
		expect( scopeState ).toHaveProperty( 'gtmRequired' );
		expect( scopeState ).toHaveProperty( 'onboardingRequired' );
		expect( scopeState ).toHaveProperty( 'reconnectionRequired' );
	} );

	it( 'when the `scopes` parameter is not given, should get `false` for all results', () => {
		expect( toScopeState( false ) ).toMatchObject( {
			gmcRequired: false,
			adsRequired: false,
			gbpRequired: false,
			gtmRequired: false,
			onboardingRequired: false,
			reconnectionRequired: false,
		} );
		expect( toScopeState( true ) ).toMatchObject( {
			gmcRequired: false,
			adsRequired: false,
			gbpRequired: false,
			gtmRequired: false,
			onboardingRequired: false,
			reconnectionRequired: false,
		} );
	} );

	describe.each( [ [ false ], [ true ] ] )(
		'For `gmcRequired`, if the parameter `adsSetupComplete` = %p',
		( adsSetupComplete ) => {
			it( 'and the `scopes` contains GMC required scopes, should be `true`', () => {
				expect(
					toScopeState( adsSetupComplete, gmcScopes ).gmcRequired
				).toBe( true );
			} );

			it( "and the `scopes` doesn't contains GMC required scopes, should be `false`", () => {
				expect( toScopeState( adsSetupComplete, [] ).gmcRequired ).toBe(
					false
				);
				expect(
					toScopeState( adsSetupComplete, contentScopes ).gmcRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, siteVerificationScopes )
						.gmcRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, adsScopes ).gmcRequired
				).toBe( false );
			} );
		}
	);

	describe.each( [ [ false ], [ true ] ] )(
		'For `adsRequired`, if the parameter `adsSetupComplete` = %p',
		( adsSetupComplete ) => {
			it( 'and the `scopes` contains Google Ads required scopes, should be `true`', () => {
				expect(
					toScopeState( adsSetupComplete, adsScopes ).adsRequired
				).toBe( true );
			} );

			it( "and the `scopes` doesn't contains Google Ads required scopes, should be `false`", () => {
				expect( toScopeState( adsSetupComplete, [] ).adsRequired ).toBe(
					false
				);
				expect(
					toScopeState( adsSetupComplete, contentScopes ).adsRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, siteVerificationScopes )
						.adsRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, gmcScopes ).adsRequired
				).toBe( false );
			} );
		}
	);

	describe.each( [ [ false ], [ true ] ] )(
		'For `gbpRequired`, if the parameter `adsSetupComplete` = %p',
		( adsSetupComplete ) => {
			it( 'and the `scopes` contains the Google Business Profile required scope, should be `true`', () => {
				expect(
					toScopeState( adsSetupComplete, gbpScopes ).gbpRequired
				).toBe( true );
			} );

			it( "and the `scopes` doesn't contain the Google Business Profile required scope, should be `false`", () => {
				expect( toScopeState( adsSetupComplete, [] ).gbpRequired ).toBe(
					false
				);
				expect(
					toScopeState( adsSetupComplete, gmcScopes ).gbpRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, adsScopes ).gbpRequired
				).toBe( false );
			} );

			it( 'should not factor into `onboardingRequired` or `reconnectionRequired`', () => {
				const scopes = [ ...allScopes, ...gbpScopes ];

				expect(
					toScopeState( adsSetupComplete, allScopes )
						.onboardingRequired
				).toBe(
					toScopeState( adsSetupComplete, scopes ).onboardingRequired
				);
				expect(
					toScopeState( adsSetupComplete, allScopes )
						.reconnectionRequired
				).toBe(
					toScopeState( adsSetupComplete, scopes )
						.reconnectionRequired
				);
			} );
		}
	);

	describe.each( [ [ false ], [ true ] ] )(
		'For `gtmRequired`, if the parameter `adsSetupComplete` = %p',
		( adsSetupComplete ) => {
			it( 'and the `scopes` contains the Google Tag Manager required scope, should be `true`', () => {
				expect(
					toScopeState( adsSetupComplete, gtmScopes ).gtmRequired
				).toBe( true );
			} );

			it( "and the `scopes` doesn't contain the Google Tag Manager required scope, should be `false`", () => {
				expect( toScopeState( adsSetupComplete, [] ).gtmRequired ).toBe(
					false
				);
				expect(
					toScopeState( adsSetupComplete, gmcScopes ).gtmRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, adsScopes ).gtmRequired
				).toBe( false );
			} );

			it( 'should not factor into `onboardingRequired` or `reconnectionRequired`', () => {
				const scopes = [ ...allScopes, ...gtmScopes ];

				expect(
					toScopeState( adsSetupComplete, allScopes )
						.onboardingRequired
				).toBe(
					toScopeState( adsSetupComplete, scopes ).onboardingRequired
				);
				expect(
					toScopeState( adsSetupComplete, allScopes )
						.reconnectionRequired
				).toBe(
					toScopeState( adsSetupComplete, scopes )
						.reconnectionRequired
				);
			} );
		}
	);

	describe.each( [ [ false ], [ true ] ] )(
		'For `onboardingRequired`, if the parameter `adsSetupComplete` = %p',
		( adsSetupComplete ) => {
			it( 'and the `scopes` contains all required scopes, should be `true`', () => {
				expect(
					toScopeState( adsSetupComplete, allScopes )
						.onboardingRequired
				).toBe( true );
			} );

			it( "and the `scopes` doesn't contains all required scopes, should be `false`", () => {
				expect(
					toScopeState( adsSetupComplete, [] ).onboardingRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, contentScopes )
						.onboardingRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, siteVerificationScopes )
						.onboardingRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, adsScopes )
						.onboardingRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, gmcScopes )
						.onboardingRequired
				).toBe( false );
				expect(
					toScopeState( adsSetupComplete, contentAndAdsdScopes )
						.onboardingRequired
				).toBe( false );
			} );
		}
	);

	describe( 'For `reconnectionRequired`', () => {
		describe( 'if the parameter `adsSetupComplete` = false`', () => {
			it( 'and the `scopes` contains GMC required scopes, should be `true`', () => {
				expect(
					toScopeState( false, gmcScopes ).reconnectionRequired
				).toBe( true );
			} );

			it( "and the `scopes` doesn't contains GMC required scopes, should be `false`", () => {
				expect( toScopeState( false, [] ).reconnectionRequired ).toBe(
					false
				);
				expect(
					toScopeState( false, contentScopes ).reconnectionRequired
				).toBe( false );
				expect(
					toScopeState( false, siteVerificationScopes )
						.reconnectionRequired
				).toBe( false );
				expect(
					toScopeState( false, adsScopes ).reconnectionRequired
				).toBe( false );
				expect(
					toScopeState( false, contentAndAdsdScopes )
						.reconnectionRequired
				).toBe( false );
			} );
		} );

		describe( 'if the parameter `adsSetupComplete` = true`', () => {
			it( 'and the `scopes` contains all required scopes, should be `true`', () => {
				expect(
					toScopeState( true, allScopes ).reconnectionRequired
				).toBe( true );
			} );

			it( "and the `scopes` doesn't contains all required scopes, should be `false`", () => {
				expect( toScopeState( true, [] ).reconnectionRequired ).toBe(
					false
				);
				expect(
					toScopeState( true, contentScopes ).reconnectionRequired
				).toBe( false );
				expect(
					toScopeState( true, siteVerificationScopes )
						.reconnectionRequired
				).toBe( false );
				expect(
					toScopeState( true, adsScopes ).reconnectionRequired
				).toBe( false );
				expect(
					toScopeState( true, gmcScopes ).reconnectionRequired
				).toBe( false );
			} );
		} );
	} );
} );
