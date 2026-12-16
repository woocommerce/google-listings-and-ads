const consentMap = {
	statistics: [ 'analytics_storage' ],
	marketing: [ 'ad_storage', 'ad_user_data', 'ad_personalization' ],
};

// With no consent type, wp_has_consent returns true even for a denial.
// A stored or newly reported allowance must also pass the site's consent check.
const getGoogleConsent = ( category, choice ) => {
	if ( choice !== 'allow' ) {
		return 'denied';
	}

	// An explicit change event can arrive before the API script loads.
	return typeof window.wp_has_consent !== 'function' ||
		window.wp_has_consent( category )
		? 'granted'
		: 'denied';
};

const setCurrentConsentState = () => {
	if ( typeof window.wp_has_consent !== 'function' ) {
		return;
	}

	const consentState = {};

	for ( const [ category, types ] of Object.entries( consentMap ) ) {
		const choice = window.consent_api_get_cookie(
			window.consent_api.cookie_prefix + '_' + category
		);
		if ( choice === '' ) {
			continue;
		}

		const consent = getGoogleConsent( category, choice );

		types.forEach( ( type ) => {
			consentState[ type ] = consent;
		} );
	}

	if ( Object.keys( consentState ).length > 0 ) {
		window.gtag( 'consent', 'update', consentState );
	}
};

document.addEventListener( 'wp_listen_for_consent_change', ( event ) => {
	const consentUpdate = {};

	const category = Object.keys( event.detail )[ 0 ];
	const types = consentMap[ category ];

	if ( types !== undefined ) {
		const state = getGoogleConsent( category, event.detail[ category ] );
		types.forEach( ( type ) => {
			consentUpdate[ type ] = state;
		} );

		if ( Object.keys( consentUpdate ).length > 0 ) {
			window.gtag( 'consent', 'update', consentUpdate );
		}
	}
} );

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', setCurrentConsentState );
} else {
	setCurrentConsentState();
}
