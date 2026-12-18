/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { useDispatch } from '@wordpress/data';
import { render, screen, fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { PREFERENCES_STORE_NAMESPACE } from '~/constants';
import usePreference from '~/hooks/usePreference';
import useTargetAudience from '~/hooks/useTargetAudience';
import useCountryKeyNameMap from '~/hooks/useCountryKeyNameMap';
import { PENDING_NOTICE_DISMISSED_KEY } from './constants';
import UnsupportedCountriesPendingNotice from './unsupported-countries-pending-notice';

jest.mock( '@wordpress/components', () => ( {
	Notice: ( { children, onRemove } ) => (
		<div>
			{ children }
			<button onClick={ onRemove }>Dismiss</button>
		</div>
	),
} ) );

jest.mock( '@wordpress/data', () => ( {
	__esModule: true,
	useDispatch: jest.fn(),
} ) );

// Only the store reference is needed. Loading the actual package registers stores
// through the `@wordpress/data` that is mocked above.
jest.mock( '@wordpress/preferences', () => ( {
	store: 'core/preferences',
} ) );

jest.mock( '~/hooks/usePreference', () =>
	jest.fn().mockName( 'usePreference' )
);

jest.mock( '~/hooks/useTargetAudience', () =>
	jest.fn().mockName( 'useTargetAudience' )
);

jest.mock( '~/hooks/useCountryKeyNameMap', () =>
	jest.fn().mockName( 'useCountryKeyNameMap' )
);

const UNSUPPORTED = [ 'MT', 'LT' ];

describe( 'UnsupportedCountriesPendingNotice', () => {
	beforeEach( () => {
		useDispatch.mockReturnValue( { set: jest.fn() } );
		usePreference.mockReturnValue( undefined );
		useCountryKeyNameMap.mockReturnValue( {
			LT: 'Lithuania',
			MT: 'Malta',
		} );
	} );

	it( 'renders nothing when every selected country is supported', () => {
		useTargetAudience.mockReturnValue( {
			data: { unsupported_countries: [] },
		} );

		const { container } = render( <UnsupportedCountriesPendingNotice /> );
		expect( container.firstChild ).toBeNull();
	} );

	it( 'names the unsupported countries', () => {
		useTargetAudience.mockReturnValue( {
			data: {
				location: 'selected',
				countries: [ 'DE', ...UNSUPPORTED ],
				unsupported_countries: UNSUPPORTED,
			},
		} );

		render( <UnsupportedCountriesPendingNotice /> );

		expect(
			screen.getByText(
				"Google Merchant Center doesn't support Malta and Lithuania yet, so your products aren't listed there. Edit your primary market on the Markets tab to choose a supported country."
			)
		).toBeInTheDocument();
	} );

	it( 'says syncing is paused when no selected country is supported', () => {
		useTargetAudience.mockReturnValue( {
			data: {
				location: 'selected',
				countries: UNSUPPORTED,
				unsupported_countries: UNSUPPORTED,
			},
		} );

		render( <UnsupportedCountriesPendingNotice /> );

		expect(
			screen.getByText(
				"Google Merchant Center doesn't support Malta and Lithuania yet, so product syncing is paused. Edit your primary market on the Markets tab to choose a supported country."
			)
		).toBeInTheDocument();
	} );

	it( 'renders nothing when dismissed for the same countries', () => {
		useTargetAudience.mockReturnValue( {
			data: { unsupported_countries: UNSUPPORTED },
		} );
		usePreference.mockReturnValue( 'LT,MT' );

		const { container } = render( <UnsupportedCountriesPendingNotice /> );
		expect( container.firstChild ).toBeNull();
	} );

	it( 'renders again when the unsupported countries changed since the dismissal', () => {
		useTargetAudience.mockReturnValue( {
			data: { unsupported_countries: UNSUPPORTED },
		} );
		usePreference.mockReturnValue( 'LT' );

		const { container } = render( <UnsupportedCountriesPendingNotice /> );
		expect( container.firstChild ).not.toBeNull();
	} );

	it( 'stores the dismissed countries when the notice is dismissed', () => {
		const setMock = jest.fn();
		useDispatch.mockReturnValue( { set: setMock } );
		useTargetAudience.mockReturnValue( {
			data: { unsupported_countries: UNSUPPORTED },
		} );

		render( <UnsupportedCountriesPendingNotice /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Dismiss' } ) );

		expect( setMock ).toHaveBeenCalledWith(
			PREFERENCES_STORE_NAMESPACE,
			PENDING_NOTICE_DISMISSED_KEY,
			'LT,MT'
		);
	} );
} );
