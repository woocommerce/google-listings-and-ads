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
import { REMOVED_NOTICE_DISMISSED_KEY } from './constants';
import UnsupportedCountriesRemovedNotice from './unsupported-countries-removed-notice';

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

const REMOVED = [ 'LT', 'MT' ];

describe( 'UnsupportedCountriesRemovedNotice', () => {
	beforeEach( () => {
		useDispatch.mockReturnValue( { set: jest.fn() } );
		usePreference.mockReturnValue( undefined );
		useCountryKeyNameMap.mockReturnValue( {
			LT: 'Lithuania',
			MT: 'Malta',
		} );
	} );

	it( 'renders nothing while the target audience is loading', () => {
		useTargetAudience.mockReturnValue( { data: undefined } );

		const { container } = render( <UnsupportedCountriesRemovedNotice /> );
		expect( container.firstChild ).toBeNull();
	} );

	it( 'renders nothing when no country was removed', () => {
		useTargetAudience.mockReturnValue( {
			data: { removed_unsupported_countries: [] },
		} );

		const { container } = render( <UnsupportedCountriesRemovedNotice /> );
		expect( container.firstChild ).toBeNull();
	} );

	it( 'renders nothing when the notice has been dismissed', () => {
		useTargetAudience.mockReturnValue( {
			data: { removed_unsupported_countries: REMOVED },
		} );
		usePreference.mockReturnValue( true );

		const { container } = render( <UnsupportedCountriesRemovedNotice /> );
		expect( container.firstChild ).toBeNull();
	} );

	it( 'names the removed countries', () => {
		useTargetAudience.mockReturnValue( {
			data: { removed_unsupported_countries: REMOVED },
		} );

		render( <UnsupportedCountriesRemovedNotice /> );

		expect(
			screen.getByText(
				"Google Merchant Center doesn't support Lithuania and Malta yet. We removed these countries from your target countries and markets, so your products are no longer listed there."
			)
		).toBeInTheDocument();
	} );

	it( 'uses the singular form for one removed country', () => {
		useTargetAudience.mockReturnValue( {
			data: { removed_unsupported_countries: [ 'LT' ] },
		} );

		render( <UnsupportedCountriesRemovedNotice /> );

		expect(
			screen.getByText(
				"Google Merchant Center doesn't support Lithuania yet. We removed it from your target countries and markets, so your products are no longer listed there."
			)
		).toBeInTheDocument();
	} );

	it( 'stores the dismissal when the notice is dismissed', () => {
		const setMock = jest.fn();
		useDispatch.mockReturnValue( { set: setMock } );
		useTargetAudience.mockReturnValue( {
			data: { removed_unsupported_countries: REMOVED },
		} );

		render( <UnsupportedCountriesRemovedNotice /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Dismiss' } ) );

		expect( setMock ).toHaveBeenCalledWith(
			PREFERENCES_STORE_NAMESPACE,
			REMOVED_NOTICE_DISMISSED_KEY,
			true
		);
	} );
} );
