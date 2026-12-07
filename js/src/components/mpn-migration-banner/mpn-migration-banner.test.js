/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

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

const context = { context: 'mpn_migration_banner' };
const statusPageHref =
	'admin.php?page=wc-status&tab=action-scheduler&s=migrate_mpn&orderby=schedule&order=desc';

describe( 'MpnMigrationBanner', () => {
	let startMigration;
	let createNotice;

	const mockStatus = ( status, loading = false ) =>
		useMPNMigrationStatus.mockReturnValue( [
			status,
			loading,
			startMigration,
		] );

	const openModal = async () => {
		await userEvent.click(
			screen.getByRole( 'button', {
				name: 'Copy them to the inventory settings',
			} )
		);
	};

	const clickStartMigration = async () => {
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Copy MPNs' } )
		);
	};

	beforeEach( () => {
		jest.clearAllMocks();
		startMigration = jest.fn().mockResolvedValue();
		createNotice = jest.fn();
		useDispatchCoreNotices.mockReturnValue( { createNotice } );
	} );

	it.each( [ 'completed', 'unavailable', null ] )(
		'renders nothing when the status is %s',
		( status ) => {
			mockStatus( status );

			const { container } = render( <MpnMigrationBanner /> );

			expect( container ).toBeEmptyDOMElement();
		}
	);

	it( 'opens and closes the confirmation modal from the ready notice', async () => {
		mockStatus( 'ready' );
		render( <MpnMigrationBanner /> );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();

		await openModal();

		expect( screen.getByRole( 'dialog' ) ).toHaveTextContent(
			'Copy MPNs to the inventory settings?'
		);
		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_mpn_migration_banner_click',
			context
		);
		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_modal_open',
			context
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Cancel' } )
		);

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_modal_closed',
			context
		);
		expect( startMigration ).not.toHaveBeenCalled();
	} );

	it( 'starts the migration, closes the modal, and shows a success notice', async () => {
		mockStatus( 'ready' );
		render( <MpnMigrationBanner /> );

		await openModal();
		await clickStartMigration();

		expect( startMigration ).toHaveBeenCalledTimes( 1 );
		await waitFor( () =>
			expect( createNotice ).toHaveBeenCalledWith(
				'info',
				'MPN copy started.'
			)
		);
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
		mockStatus( 'ready' );
		render( <MpnMigrationBanner /> );

		await openModal();
		await clickStartMigration();

		await waitFor( () =>
			expect( createNotice ).toHaveBeenCalledWith(
				'error',
				"We couldn't start copying your MPNs. Try again."
			)
		);
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_mpn_migration_banner_migration_failed',
			{ ...context, error: 'Nope' }
		);
	} );

	it( 'disables the start button while loading', async () => {
		mockStatus( 'ready', true );
		render( <MpnMigrationBanner /> );

		await openModal();

		expect(
			screen.getByRole( 'button', { name: 'Copy MPNs' } )
		).toBeDisabled();
	} );

	it( 'shows the progress notice with a link to the scheduled actions page once started', async () => {
		mockStatus( 'started' );
		const { container } = render( <MpnMigrationBanner /> );

		expect( container ).toHaveTextContent(
			'Copying your MPNs to the inventory settings.'
		);
		expect(
			screen.queryByText( 'Copy them to the inventory settings' )
		).not.toBeInTheDocument();

		const link = screen.getByRole( 'link', {
			name: 'Scheduled Actions page',
		} );
		expect( link ).toHaveAttribute( 'href', statusPageHref );

		await userEvent.click( link );

		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_mpn_migration_banner_status_link_click',
			context
		);
	} );
} );
