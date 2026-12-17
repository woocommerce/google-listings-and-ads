/**
 * Internal dependencies
 */
import { hasOnlyUnsupportedCountries } from './utils';

describe( 'hasOnlyUnsupportedCountries', () => {
	it( 'is true when every selected country is unsupported', () => {
		expect(
			hasOnlyUnsupportedCountries( {
				location: 'selected',
				countries: [ 'LT', 'MT' ],
				unsupported_countries: [ 'LT', 'MT' ],
			} )
		).toBe( true );
	} );

	it( 'is false when a selected country is supported', () => {
		expect(
			hasOnlyUnsupportedCountries( {
				location: 'selected',
				countries: [ 'DE', 'LT' ],
				unsupported_countries: [ 'LT' ],
			} )
		).toBe( false );
	} );

	it( 'is false when every country is targeted', () => {
		expect(
			hasOnlyUnsupportedCountries( {
				location: 'all',
				countries: [ 'LT' ],
				unsupported_countries: [],
			} )
		).toBe( false );
	} );

	it( 'is false when no country is selected or the data is not loaded', () => {
		expect(
			hasOnlyUnsupportedCountries( {
				location: 'selected',
				countries: [],
				unsupported_countries: [],
			} )
		).toBe( false );
		expect( hasOnlyUnsupportedCountries( undefined ) ).toBe( false );
	} );
} );
