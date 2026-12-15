const consentMap = {
	statistics: [ 'analytics_storage' ],
	marketing: [ 'ad_storage', 'ad_user_data', 'ad_personalization' ],
};

const setCurrentConsentState = () => {
	if ( typeof window.wp_has_consent !== 'function' ) {
		return;
	}

	const consentType =
		window.wp_consent_type ?? window.wp_fallback_consent_type;
	const consentState = {};

	for ( const [ category, types ] of Object.entries( consentMap ) ) {
		const choice = window.consent_api_get_cookie(
			window.consent_api.cookie_prefix + '_' + category
		);
		if ( choice === '' ) {
			continue;
		}

		// Without a consent type, wp_has_consent returns true even for a stored
		// denial. Honor the cookie locally without changing consent for other plugins.
		const allowed = consentType
			? window.wp_has_consent( category )
			: choice === 'allow';

		types.forEach( ( type ) => {
			consentState[ type ] = allowed ? 'granted' : 'denied';
		} );
	}

	if ( Object.keys( consentState ).length > 0 ) {
		window.gtag( 'consent', 'update', consentState );
	}
};

document.addEventListener( 'wp_listen_for_consent_change', ( event ) => {
	const consentUpdate = {};

	const types = consentMap[ Object.keys( event.detail )[ 0 ] ];
	const state =
		Object.values( event.detail )[ 0 ] === 'allow' ? 'granted' : 'denied';

	if ( types !== undefined ) {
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
