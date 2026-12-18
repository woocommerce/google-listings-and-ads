/**
 * Internal dependencies
 */
import {
	getCountryNames,
	getCountryCodesKey,
	hasOnlyUnsupportedCountries,
} from './utils';

describe( 'getCountryNames', () => {
	const keyNameMap = {
		LT: 'Lithuania',
		MT: 'Malta',
		SI: 'Slovenia',
	};

	it( 'returns a single name as it is', () => {
		expect( getCountryNames( [ 'LT' ], keyNameMap ) ).toBe( 'Lithuania' );
	} );

	it( 'joins two names with "and", in the given order', () => {
		expect( getCountryNames( [ 'SI', 'LT' ], keyNameMap ) ).toBe(
			'Slovenia and Lithuania'
		);
	} );

	it( 'joins more names with commas and "and"', () => {
		expect( getCountryNames( [ 'MT', 'SI', 'LT' ], keyNameMap ) ).toBe(
			'Malta, Slovenia, and Lithuania'
		);
	} );

	it( 'falls back to the code when a name is missing', () => {
		expect( getCountryNames( [ 'LT', 'XX' ], keyNameMap ) ).toBe(
			'Lithuania and XX'
		);
	} );
} );

describe( 'getCountryCodesKey', () => {
	it( 'sorts the codes without changing the given list', () => {
		const codes = [ 'MT', 'LT' ];

		expect( getCountryCodesKey( codes ) ).toBe( 'LT,MT' );
		expect( codes ).toEqual( [ 'MT', 'LT' ] );
	} );
} );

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
