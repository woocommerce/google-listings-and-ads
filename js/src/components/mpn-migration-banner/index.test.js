/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { getQuery, getHistory, getNewPath } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import MpnMigrationBanner from './';
import useMPNMigrationStatus from '~/hooks/useMPNMigrationStatus';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';
import { recordGlaEvent } from '~/utils/tracks';

jest.mock( '~/hooks/useMPNMigrationStatus', () =>
	jest.fn().mockName( 'useMPNMigrationStatus' )
);
jest.mock( '~/hooks/useDispatchCoreNotices', () =>
	jest.fn().mockName( 'useDispatchCoreNotices' )
);
jest.mock( '~/utils/tracks', () => ( {
	recordGlaEvent: jest.fn().mockName( 'recordGlaEvent' ),
} ) );
jest.mock( '@woocommerce/navigation', () => ( {
	...jest.requireActual( '@woocommerce/navigation' ),
	getQuery: jest.fn(),
	getHistory: jest.fn(),
	getNewPath: jest.fn( () => 'path-without-mpn-migration' ),
} ) );

const context = { context: 'mpn_migration_banner' };
const statusPageHref =
	'admin.php?page=wc-status&tab=action-scheduler&s=migrate_mpn&orderby=schedule&order=desc';

describe( 'MpnMigrationBanner', () => {
	let startMigration;
	let createNotice;
	let replace;

	const mockStatus = ( status, loading = false ) =>
		useMPNMigrationStatus.mockReturnValue( [
			status,
			loading,
			startMigration,
		] );

	const requestConfirmation = () =>
		getQuery.mockReturnValue( { 'mpn-migration': 'confirm' } );

	const clickStartMigration = async () => {
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Start migration' } )
		);
	};

	beforeEach( () => {
		jest.clearAllMocks();
		startMigration = jest.fn().mockResolvedValue();
		createNotice = jest.fn();
		// Removing the query arg from the URL, as the real history would.
		replace = jest.fn( () => getQuery.mockReturnValue( {} ) );
		useDispatchCoreNotices.mockReturnValue( { createNotice } );
		getQuery.mockReturnValue( {} );
		getHistory.mockReturnValue( { replace } );
	} );

	it.each( [ 'ready', 'completed', 'unavailable', null ] )(
		'renders nothing without a confirmation request when the status is %s',
		( status ) => {
			mockStatus( status );

			const { container } = render( <MpnMigrationBanner /> );

			expect( container ).toBeEmptyDOMElement();
			expect( replace ).not.toHaveBeenCalled();
		}
	);

	it( 'opens the confirmation modal from the query arg', () => {
		requestConfirmation();
		mockStatus( 'ready' );
		render( <MpnMigrationBanner /> );

		expect( screen.getByRole( 'dialog' ) ).toHaveTextContent(
			'Confirm MPN migration'
		);
		expect( recordGlaEvent ).toHaveBeenCalledTimes( 1 );
		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_modal_open',
			context
		);
		expect( replace ).not.toHaveBeenCalled();
	} );

	it( 'waits for the status before opening the modal', () => {
		requestConfirmation();
		mockStatus( undefined, true );
		const { rerender } = render( <MpnMigrationBanner /> );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();

		mockStatus( 'ready' );
		rerender( <MpnMigrationBanner /> );

		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
	} );

	it.each( [ 'started', 'completed', 'unavailable' ] )(
		'does not open the modal when the status is %s',
		( status ) => {
			requestConfirmation();
			mockStatus( status );
			render( <MpnMigrationBanner /> );

			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
			expect( recordGlaEvent ).not.toHaveBeenCalled();
		}
	);

	it( 'closes the modal by removing the query arg, without starting the migration', async () => {
		requestConfirmation();
		mockStatus( 'ready' );
		const { rerender } = render( <MpnMigrationBanner /> );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Never mind' } )
		);

		expect( getNewPath ).toHaveBeenCalledWith( {
			'mpn-migration': undefined,
		} );
		expect( replace ).toHaveBeenCalledWith( 'path-without-mpn-migration' );
		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_modal_closed',
			context
		);
		expect( startMigration ).not.toHaveBeenCalled();

		// The URL change re-renders the page.
		rerender( <MpnMigrationBanner /> );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'starts the migration, closes the modal, and shows a success notice', async () => {
		requestConfirmation();
		mockStatus( 'ready' );
		const { rerender } = render( <MpnMigrationBanner /> );

		await clickStartMigration();

		expect( startMigration ).toHaveBeenCalledTimes( 1 );
		await waitFor( () =>
			expect( createNotice ).toHaveBeenCalledWith(
				'info',
				'MPN migration was successfully scheduled.'
			)
		);
		expect( replace ).toHaveBeenCalledWith( 'path-without-mpn-migration' );
		expect( recordGlaEvent ).not.toHaveBeenCalledWith(
			'gla_modal_closed',
			context
		);

		// The URL change re-renders the page.
		rerender( <MpnMigrationBanner /> );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_mpn_migration_banner_migration_start',
			context
		);
		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_mpn_migration_banner_migration_scheduled',
			context
		);
	} );

	it( 'shows an error notice when the migration cannot be started', async () => {
		startMigration.mockRejectedValue( new Error( 'Nope' ) );
		requestConfirmation();
		mockStatus( 'ready' );
		render( <MpnMigrationBanner /> );

		await clickStartMigration();

		await waitFor( () =>
			expect( createNotice ).toHaveBeenCalledWith(
				'error',
				'Unable to start MPN migration.'
			)
		);
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect( replace ).not.toHaveBeenCalled();
		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_mpn_migration_banner_migration_failed',
			{ ...context, error: 'Nope' }
		);
	} );

	it( 'disables the start button while loading', () => {
		requestConfirmation();
		mockStatus( 'ready', true );
		render( <MpnMigrationBanner /> );

		expect(
			screen.getByRole( 'button', { name: 'Start migration' } )
		).toBeDisabled();
	} );

	it( 'shows the progress notice with a link to the scheduled actions page once started', async () => {
		mockStatus( 'started' );
		const { container } = render( <MpnMigrationBanner /> );

		expect( container ).toHaveTextContent(
			'Your MPN migration is now running in the background.'
		);

		const link = screen.getByRole( 'link', {
			name: 'WooCommerce Scheduled Actions page',
		} );
		expect( link ).toHaveAttribute( 'href', statusPageHref );

		await userEvent.click( link );

		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_mpn_migration_banner_status_link_click',
			context
		);
	} );
} );
