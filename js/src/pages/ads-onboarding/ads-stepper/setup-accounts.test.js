/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import SetupAccounts from './setup-accounts';
import useGoogleAccount from '~/hooks/useGoogleAccount';
import useGoogleAdsAccount from '~/hooks/useGoogleAdsAccount';
import useGoogleAdsAccountStatus from '~/hooks/useGoogleAdsAccountStatus';

jest.mock( '~/hooks/useGoogleAccount' );
jest.mock( '~/hooks/useGoogleAdsAccount' );
jest.mock( '~/hooks/useGoogleAdsAccountStatus' );

describe( 'Standalone Ads setup', () => {
	it( 'allows retrying a failed Ads connection check', () => {
		useGoogleAdsAccountStatus.mockReturnValue( {
			hasAccess: true,
			step: '',
			hasFinishedResolution: true,
		} );
		useGoogleAdsAccount.mockReturnValue( {
			googleAdsAccount: null,
			hasFinishedResolution: true,
			hasConnectionError: true,
		} );
		useGoogleAccount.mockReturnValue( {
			hasFinishedResolution: true,
			scope: { adsRequired: true },
			google: { active: 'yes' },
		} );

		render( <SetupAccounts /> );

		expect(
			screen.getByRole( 'button', { name: 'Try again' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Continue' } )
		).toBeDisabled();
	} );
} );
