/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Notice } from '@wordpress/components';

/**
 * Internal dependencies
 */
import AdsAccountsError from './ads-accounts-error';
import { useAppDispatch } from '~/data';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';
import { recordGlaEvent } from '~/utils/tracks';

jest.mock( '~/data', () => ( {
	...jest.requireActual( '~/data' ),
	useAppDispatch: jest.fn(),
} ) );

jest.mock( '~/utils/tracks', () => ( {
	...jest.requireActual( '~/utils/tracks' ),
	recordGlaEvent: jest.fn().mockName( 'recordGlaEvent' ),
} ) );

// Spy on the props of `Notice`, which decide what is announced to screen readers.
jest.mock( '@wordpress/components', () => {
	const actual = jest.requireActual( '@wordpress/components' );

	return {
		...actual,
		Notice: jest.fn( actual.Notice ),
	};
} );

const ERROR_MESSAGE = 'We couldn’t load your Google Ads accounts.';

describe( 'AdsAccountsError', () => {
	let fetchExistingGoogleAdsAccounts;
	let finishFetching;
	let createNotice;

	const getRetryButton = () =>
		screen.getByRole( 'button', { name: 'Try again' } );

	const getAnnouncement = () => {
		const { spokenMessage, politeness } = Notice.mock.lastCall[ 0 ];
		return [ spokenMessage, politeness ];
	};

	beforeEach( () => {
		jest.clearAllMocks();

		fetchExistingGoogleAdsAccounts = jest.fn(
			() =>
				new Promise( ( resolve ) => {
					finishFetching = ( result ) =>
						act( async () => resolve( result ) );
				} )
		);
		createNotice = jest.fn().mockName( 'createNotice' );

		useAppDispatch.mockReturnValue( { fetchExistingGoogleAdsAccounts } );
		useDispatchCoreNotices.mockReturnValue( { createNotice } );
	} );

	it( 'disables the button and keeps its focus while retrying', async () => {
		const user = userEvent.setup();
		render( <AdsAccountsError /> );

		await user.click( getRetryButton() );

		// Browsers drop the focus from a button with the `disabled` attribute, but jsdom doesn't,
		// so also check that the attribute isn't used.
		expect( getRetryButton() ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( getRetryButton() ).not.toHaveAttribute( 'disabled' );
		expect( getRetryButton() ).toHaveFocus();

		await user.click( getRetryButton() );

		expect( fetchExistingGoogleAdsAccounts ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'allows retrying again after another failure', async () => {
		const user = userEvent.setup();
		render( <AdsAccountsError /> );

		await user.click( getRetryButton() );
		await finishFetching( undefined );

		expect( getRetryButton() ).not.toHaveAttribute(
			'aria-disabled',
			'true'
		);
		expect( getRetryButton() ).toHaveFocus();
		expect( createNotice ).not.toHaveBeenCalled();

		await user.click( getRetryButton() );

		expect( fetchExistingGoogleAdsAccounts ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'retries both failed lookups and only reports success once both recover', async () => {
		const user = userEvent.setup();
		const fetchGoogleAdsAccount = jest
			.fn()
			.mockResolvedValueOnce( undefined )
			.mockResolvedValueOnce( { account: { status: 'connected' } } );
		useAppDispatch.mockReturnValue( {
			fetchExistingGoogleAdsAccounts,
			fetchGoogleAdsAccount,
		} );
		const { rerender } = render( <AdsAccountsError retryConnection /> );

		await user.click( getRetryButton() );
		await finishFetching( { accounts: [] } );
		expect( fetchGoogleAdsAccount ).toHaveBeenCalledTimes( 1 );
		expect( createNotice ).not.toHaveBeenCalled();

		rerender(
			<AdsAccountsError retryAccounts={ false } retryConnection />
		);
		await user.click( getRetryButton() );
		expect( fetchGoogleAdsAccount ).toHaveBeenCalledTimes( 2 );
		expect( fetchExistingGoogleAdsAccounts ).toHaveBeenCalledTimes( 1 );
		expect( createNotice ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'announces the error only when a request has failed', async () => {
		const user = userEvent.setup();
		render( <AdsAccountsError /> );
		expect( getAnnouncement() ).toEqual( [ ERROR_MESSAGE, 'assertive' ] );

		await user.click( getRetryButton() );
		expect( getAnnouncement() ).toEqual( [
			'Loading your Google Ads accounts…',
			'polite',
		] );

		await finishFetching( undefined );
		expect( getAnnouncement() ).toEqual( [ ERROR_MESSAGE, 'assertive' ] );
	} );

	it( 'confirms a successful retry and moves the focus to the section', async () => {
		const user = userEvent.setup();
		render(
			<section aria-label="Accounts">
				<AdsAccountsError />
			</section>
		);

		await user.click( getRetryButton() );
		await finishFetching( { accounts: [] } );

		expect( createNotice ).toHaveBeenCalledWith(
			'success',
			'Your Google Ads accounts have been loaded.'
		);
		expect(
			screen.getByRole( 'region', { name: 'Accounts' } )
		).toHaveFocus();
	} );

	it( 'does not take the focus from another element after a successful retry', async () => {
		const user = userEvent.setup();
		render(
			<section>
				<AdsAccountsError />
				<input type="text" />
			</section>
		);

		await user.click( getRetryButton() );
		await user.click( screen.getByRole( 'textbox' ) );
		await finishFetching( { accounts: [] } );

		expect( screen.getByRole( 'textbox' ) ).toHaveFocus();
	} );

	it( 'records the click event', async () => {
		const user = userEvent.setup();
		render( <AdsAccountsError /> );

		await user.click( getRetryButton() );

		expect( recordGlaEvent ).toHaveBeenCalledTimes( 1 );
		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_ads_accounts_try_again_button_click',
			undefined
		);
	} );
} );
