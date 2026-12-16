/**
 * External dependencies
 */
import { act, renderHook, waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import useAutoCreateAdsMCAccounts from './useAutoCreateAdsMCAccounts';
import useGoogleAdsAccount from './useGoogleAdsAccount';
import useExistingGoogleAdsAccounts from './useExistingGoogleAdsAccounts';
import useGoogleMCAccount from './useGoogleMCAccount';
import useExistingGoogleMCAccounts from './useExistingGoogleMCAccounts';
import useCreateMCAccount from './useCreateMCAccount';
import useUpsertAdsAccount from './useUpsertAdsAccount';

jest.mock( './useCreateMCAccount' );
jest.mock( './useUpsertAdsAccount' );
jest.mock( './useGoogleAdsAccount' );
jest.mock( './useExistingGoogleAdsAccounts' );
jest.mock( './useGoogleMCAccount' );
jest.mock( './useExistingGoogleMCAccounts' );

describe( 'useAutoCreateAdsMCAccounts hook', () => {
	let createMCAccount;
	let upsertAdsAccount;

	beforeEach( () => {
		createMCAccount = jest.fn( () => Promise.resolve() );
		upsertAdsAccount = jest.fn( () => Promise.resolve() );

		useGoogleAdsAccount.mockReturnValue( {
			hasFinishedResolution: true,
			googleAdsAccount: { status: 'disconnected' },
			hasGoogleAdsConnection: false,
		} );

		useExistingGoogleAdsAccounts.mockReturnValue( {
			hasFinishedResolution: true,
			existingAccounts: [],
		} );

		useGoogleMCAccount.mockReturnValue( {
			hasFinishedResolution: true,
			hasGoogleMCConnection: false,
		} );

		useExistingGoogleMCAccounts.mockReturnValue( {
			hasFinishedResolution: true,
			data: [],
		} );
	} );

	describe( 'Automatic account creation', () => {
		beforeEach( () => {
			useCreateMCAccount.mockReturnValue( [
				createMCAccount,
				{ response: undefined },
			] );
			useUpsertAdsAccount.mockReturnValue( [
				upsertAdsAccount,
				{ loading: true },
			] );
		} );

		it( 'waits for a successful Ads lookup before creating accounts', async () => {
			useExistingGoogleAdsAccounts.mockReturnValue( {
				hasFinishedResolution: true,
				existingAccounts: null,
			} );

			const { result, rerender } = renderHook( () =>
				useAutoCreateAdsMCAccounts( createMCAccount )
			);

			expect( result.current.hasDetermined ).toBe( false );
			expect( createMCAccount ).not.toHaveBeenCalled();
			expect( upsertAdsAccount ).not.toHaveBeenCalled();

			useExistingGoogleAdsAccounts.mockReturnValue( {
				hasFinishedResolution: true,
				existingAccounts: [],
			} );
			rerender();
			await waitFor( () =>
				expect( result.current.creatingWhich ).toBeNull()
			);

			expect( result.current.hasDetermined ).toBe( true );
			expect( createMCAccount ).toHaveBeenCalledTimes( 1 );
			expect( upsertAdsAccount ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'waits for the connection check even if retrying the account list found no accounts', async () => {
			useGoogleAdsAccount.mockReturnValue( {
				googleAdsAccount: null,
				hasFinishedResolution: true,
				hasGoogleAdsConnection: false,
			} );

			const { result, rerender } = renderHook( () =>
				useAutoCreateAdsMCAccounts( createMCAccount )
			);
			expect( result.current.hasDetermined ).toBe( false );
			expect( upsertAdsAccount ).not.toHaveBeenCalled();
			expect( createMCAccount ).not.toHaveBeenCalled();

			useGoogleAdsAccount.mockReturnValue( {
				googleAdsAccount: { status: 'connected', id: 123 },
				hasFinishedResolution: true,
				hasGoogleAdsConnection: true,
			} );
			rerender();
			await waitFor( () =>
				expect( result.current.creatingWhich ).toBeNull()
			);

			expect( createMCAccount ).toHaveBeenCalledTimes( 1 );
			expect( upsertAdsAccount ).not.toHaveBeenCalled();
		} );

		it( 'creates only the Merchant Center account when a retried Ads lookup finds accounts', async () => {
			useExistingGoogleAdsAccounts.mockReturnValue( {
				hasFinishedResolution: true,
				existingAccounts: null,
			} );

			const { result, rerender } = renderHook( () =>
				useAutoCreateAdsMCAccounts( createMCAccount )
			);

			useExistingGoogleAdsAccounts.mockReturnValue( {
				hasFinishedResolution: true,
				existingAccounts: [ { id: 123, name: 'Account one' } ],
			} );
			rerender();
			await waitFor( () =>
				expect( result.current.creatingWhich ).toBeNull()
			);

			expect( result.current.hasDetermined ).toBe( true );
			expect( createMCAccount ).toHaveBeenCalledTimes( 1 );
			expect( upsertAdsAccount ).not.toHaveBeenCalled();
		} );

		it( 'does not wait for the Ads lookup when an Ads account is already connected', () => {
			useGoogleAdsAccount.mockReturnValue( {
				hasFinishedResolution: true,
				hasGoogleAdsConnection: true,
			} );
			useExistingGoogleAdsAccounts.mockReturnValue( {
				hasFinishedResolution: true,
				existingAccounts: null,
			} );
			useGoogleMCAccount.mockReturnValue( {
				hasFinishedResolution: true,
				hasGoogleMCConnection: true,
			} );

			const { result } = renderHook( () =>
				useAutoCreateAdsMCAccounts( createMCAccount )
			);

			expect( result.current.hasDetermined ).toBe( true );
			expect( createMCAccount ).not.toHaveBeenCalled();
			expect( upsertAdsAccount ).not.toHaveBeenCalled();
		} );

		it( 'should create both accounts', async () => {
			const { result } = renderHook( () =>
				useAutoCreateAdsMCAccounts( createMCAccount )
			);

			await act( async () => {
				expect( result.current.creatingWhich ).toBe( 'both' );
			} );

			expect( createMCAccount ).toHaveBeenCalledTimes( 1 );
			expect( upsertAdsAccount ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'should create only the Merchant Center account', async () => {
			useExistingGoogleAdsAccounts.mockReturnValue( {
				hasFinishedResolution: true,
				existingAccounts: [
					{
						id: '1234',
						name: 'Test Account',
					},
				],
			} );

			const { result } = renderHook( () =>
				useAutoCreateAdsMCAccounts( createMCAccount )
			);
			await act( async () => {
				expect( result.current.creatingWhich ).toBe( 'mc' );
			} );

			expect( createMCAccount ).toHaveBeenCalledTimes( 1 );
			expect( upsertAdsAccount ).toHaveBeenCalledTimes( 0 );
		} );

		it( 'should create only the Google Ads account', async () => {
			useExistingGoogleMCAccounts.mockReturnValue( {
				hasFinishedResolution: true,
				data: [
					{
						id: '12345',
						name: 'Test Account',
					},
				],
			} );

			const { result } = renderHook( () =>
				useAutoCreateAdsMCAccounts( createMCAccount )
			);
			await act( async () => {
				expect( result.current.creatingWhich ).toBe( 'ads' );
			} );

			expect( createMCAccount ).toHaveBeenCalledTimes( 0 );
			expect( upsertAdsAccount ).toHaveBeenCalledTimes( 1 );
		} );
	} );

	describe( 'Existing accounts', () => {
		beforeEach( () => {
			useExistingGoogleAdsAccounts.mockReturnValue( {
				hasFinishedResolution: true,
				existingAccounts: [
					{
						id: '1234',
						name: 'Test Account',
					},
				],
			} );

			useExistingGoogleMCAccounts.mockReturnValue( {
				hasFinishedResolution: true,
				data: [
					{
						id: '12345',
						name: 'Test Account',
					},
				],
			} );
		} );

		it( 'should not create accounts if they already exist', () => {
			const { result } = renderHook( () =>
				useAutoCreateAdsMCAccounts( createMCAccount )
			);

			expect( result.current.creatingWhich ).toBe( null );
			expect( createMCAccount ).not.toHaveBeenCalled();
			expect( upsertAdsAccount ).not.toHaveBeenCalled();
		} );
	} );
} );
