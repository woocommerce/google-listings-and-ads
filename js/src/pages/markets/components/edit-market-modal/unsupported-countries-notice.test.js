/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import useTargetAudience from '~/hooks/useTargetAudience';
import useCountryKeyNameMap from '~/hooks/useCountryKeyNameMap';
import { useAdaptiveFormContext } from '~/components/adaptive-form';
import UnsupportedCountriesNotice from './unsupported-countries-notice';

jest.mock( '@wordpress/components', () => ( {
	Notice: ( { children, status } ) => (
		<div data-status={ status }>{ children }</div>
	),
} ) );

jest.mock( '~/hooks/useTargetAudience', () =>
	jest.fn().mockName( 'useTargetAudience' )
);

jest.mock( '~/hooks/useCountryKeyNameMap', () =>
	jest.fn().mockName( 'useCountryKeyNameMap' )
);

jest.mock( '~/components/adaptive-form', () => ( {
	useAdaptiveFormContext: jest.fn().mockName( 'useAdaptiveFormContext' ),
} ) );

describe( 'UnsupportedCountriesNotice', () => {
	beforeEach( () => {
		useCountryKeyNameMap.mockReturnValue( {
			DE: 'Germany',
			LT: 'Lithuania',
			MT: 'Malta',
		} );
		useAdaptiveFormContext.mockReturnValue( { values: { countries: [] } } );
	} );

	it( 'renders nothing when no stored country is unsupported', () => {
		useTargetAudience.mockReturnValue( {
			data: {
				location: 'selected',
				countries: [ 'DE' ],
				unsupported_countries: [],
			},
		} );

		const { container } = render( <UnsupportedCountriesNotice /> );
		expect( container.firstChild ).toBeNull();
	} );

	it( 'shows an error when every stored country is unsupported', () => {
		useTargetAudience.mockReturnValue( {
			data: {
				location: 'selected',
				countries: [ 'LT' ],
				unsupported_countries: [ 'LT' ],
			},
		} );

		render( <UnsupportedCountriesNotice /> );

		const notice = screen.getByText(
			"Google Merchant Center doesn't support Lithuania yet. Choose at least one supported country to save this market."
		);
		expect( notice ).toHaveAttribute( 'data-status', 'error' );
	} );

	it( 'shows a warning when supported countries remain', () => {
		useTargetAudience.mockReturnValue( {
			data: {
				location: 'selected',
				countries: [ 'DE', 'LT' ],
				unsupported_countries: [ 'LT' ],
			},
		} );

		render( <UnsupportedCountriesNotice /> );

		const notice = screen.getByText(
			"Google Merchant Center doesn't support Lithuania yet, so it isn't listed below. Saving this market removes it from your settings."
		);
		expect( notice ).toHaveAttribute( 'data-status', 'warning' );
	} );

	it( 'uses the plural form for several unsupported countries', () => {
		useTargetAudience.mockReturnValue( {
			data: {
				location: 'selected',
				countries: [ 'DE', 'MT', 'LT' ],
				unsupported_countries: [ 'MT', 'LT' ],
			},
		} );

		render( <UnsupportedCountriesNotice /> );

		expect(
			screen.getByText(
				"Google Merchant Center doesn't support Malta and Lithuania yet, so they aren't listed below. Saving this market removes them from your settings."
			)
		).toBeInTheDocument();
	} );

	it( 'turns the error into a warning once a country is chosen in the form', () => {
		useTargetAudience.mockReturnValue( {
			data: {
				location: 'selected',
				countries: [ 'LT' ],
				unsupported_countries: [ 'LT' ],
			},
		} );
		useAdaptiveFormContext.mockReturnValue( {
			values: { countries: [ 'DE' ] },
		} );

		render( <UnsupportedCountriesNotice /> );

		const notice = screen.getByText(
			"Google Merchant Center doesn't support Lithuania yet, so it isn't listed below. Saving this market removes it from your settings."
		);
		expect( notice ).toHaveAttribute( 'data-status', 'warning' );
	} );
} );
