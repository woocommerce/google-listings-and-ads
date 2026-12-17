/**
 * Internal dependencies
 */
import { getCountryNames, getCountryCodesKey } from './utils';

describe( 'getCountryNames', () => {
	it( 'joins the country names in the given order', () => {
		expect(
			getCountryNames( [ 'MT', 'LT' ], {
				LT: 'Lithuania',
				MT: 'Malta',
			} )
		).toBe( 'Malta, Lithuania' );
	} );

	it( 'falls back to the code when a name is missing', () => {
		expect( getCountryNames( [ 'LT', 'XX' ], { LT: 'Lithuania' } ) ).toBe(
			'Lithuania, XX'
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
