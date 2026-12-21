/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import useExistingGoogleAdsAccounts from './useExistingGoogleAdsAccounts';

jest.mock( '@wordpress/data', () => ( {
	__esModule: true,
	useSelect: jest.fn(),
} ) );

describe( 'useExistingGoogleAdsAccounts', () => {
	it.each( [
		// [ description, existingAccounts, hasFinishedResolution, hasError ]
		[ 'still loading', null, false, false ],
		[ 'failed to load', null, true, true ],
		[ 'loaded without accounts', [], true, false ],
		[ 'loaded with accounts', [ { id: 123 } ], true, false ],
		[ 'loaded and being refetched', [ { id: 123 } ], false, false ],
	] )(
		'when the list is %s, reports the matching `hasError`',
		( _, existingAccounts, hasFinishedResolution, hasError ) => {
			useSelect.mockImplementation( ( callback ) =>
				callback( () => ( {
					getExistingGoogleAdsAccounts: () => existingAccounts,
					hasFinishedResolution: () => hasFinishedResolution,
					isResolving: () => ! hasFinishedResolution,
				} ) )
			);

			const { result } = renderHook( () =>
				useExistingGoogleAdsAccounts()
			);

			expect( result.current ).toEqual( {
				existingAccounts,
				hasFinishedResolution,
				isResolving: ! hasFinishedResolution,
				hasError,
			} );
		}
	);
} );
