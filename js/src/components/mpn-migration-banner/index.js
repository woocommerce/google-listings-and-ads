/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';
import { createInterpolateElement, useEffect } from '@wordpress/element';
import { getQuery, getNewPath, getHistory } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import TrackableLink from '~/components/trackable-link';
import AppButton from '~/components/app-button';
import AppModal from '~/components/app-modal';
import { recordGlaEvent } from '~/utils/tracks';
import { getScheduledActionsUrl } from '~/utils/urls';
import { MPN_MIGRATION_PARAM } from '~/constants';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';
import useMPNMigrationStatus from '~/hooks/useMPNMigrationStatus';

const MPN_MIGRATION_BANNER_CONTEXT = 'mpn_migration_banner';
const MPN_MIGRATION_READY = 'ready';
const MPN_MIGRATION_STARTED = 'started';
const MPN_MIGRATION_CONFIRM = 'confirm';

const LinkMPNMigrationJobStatusPage = ( props ) => (
	<TrackableLink
		eventName="gla_mpn_migration_banner_status_link_click"
		eventProps={ {
			context: MPN_MIGRATION_BANNER_CONTEXT,
		} }
		href={ getScheduledActionsUrl( 'migrate_mpn' ) }
		type="external"
		target="_blank"
		{ ...props }
	/>
);

/**
 * Closes the confirmation dialog by removing the query arg that opens it.
 */
const closeModal = () => {
	getHistory().replace(
		getNewPath( { [ MPN_MIGRATION_PARAM ]: undefined } )
	);
};

/**
 * The MPN migration confirmation dialog.
 *
 * @param {Object} props React props.
 * @param {boolean} props.loading Whether the migration status is loading or the migration is starting.
 * @param {Function} props.onConfirm Called when the "Start migration" button is clicked.
 *
 * @fires gla_modal_open with `context: 'mpn_migration_banner'`
 * @fires gla_modal_closed with `context: 'mpn_migration_banner'`
 */
const MpnMigrationConfirmModal = ( { loading, onConfirm } ) => {
	useEffect( () => {
		recordGlaEvent( 'gla_modal_open', {
			context: MPN_MIGRATION_BANNER_CONTEXT,
		} );
	}, [] );

	const handleRequestClose = () => {
		recordGlaEvent( 'gla_modal_closed', {
			context: MPN_MIGRATION_BANNER_CONTEXT,
		} );
		closeModal();
	};

	return (
		<AppModal
			className="gla-mpn-migration-banner-modal"
			title={ __( 'Confirm MPN migration', 'google-listings-and-ads' ) }
			buttons={ [
				<AppButton key="1" onClick={ handleRequestClose } isSecondary>
					{ __( 'Never mind', 'google-listings-and-ads' ) }
				</AppButton>,
				<AppButton
					key="2"
					disabled={ loading }
					onClick={ onConfirm }
					isPrimary
				>
					{ __( 'Start migration', 'google-listings-and-ads' ) }
				</AppButton>,
			] }
			onRequestClose={ handleRequestClose }
		>
			<p>
				{ createInterpolateElement(
					__(
						"This migration will copy all MPNs set in the Google for WooCommerce Product tab into the new MPN field under the Product Inventory tab. If you have already set MPNs in some of your products' Inventory tab, they will not be overridden. The MPNs in the Google for WooCommerce tab will not be removed. The migration will run in the background and is not reversible. You can check the migration process on the <link>WooCommerce Scheduled Actions page</link>.",
						'google-listings-and-ads'
					),
					{
						link: <LinkMPNMigrationJobStatusPage />,
					}
				) }
			</p>
		</AppModal>
	);
};

/**
 * The MPN migration confirmation dialog, and a notice while the migration runs.
 *
 * The dialog opens when the page is loaded with `mpn-migration=confirm` and the
 * migration is ready to start. That is where the "Start migration" button of the
 * MPN migration notification leads. Closing the dialog removes the query arg.
 */
const MpnMigrationBanner = () => {
	const { createNotice } = useDispatchCoreNotices();
	const [ status, loading, startMigration ] = useMPNMigrationStatus();
	const isConfirmRequested =
		getQuery()?.[ MPN_MIGRATION_PARAM ] === MPN_MIGRATION_CONFIRM;

	const handleStartMigrationClick = async () => {
		recordGlaEvent( 'gla_mpn_migration_banner_migration_start', {
			context: MPN_MIGRATION_BANNER_CONTEXT,
		} );
		try {
			await startMigration();
			recordGlaEvent( 'gla_mpn_migration_banner_migration_scheduled', {
				context: MPN_MIGRATION_BANNER_CONTEXT,
			} );
			closeModal();
			createNotice(
				'info',
				__(
					'MPN migration was successfully scheduled.',
					'google-listings-and-ads'
				)
			);
		} catch ( e ) {
			recordGlaEvent( 'gla_mpn_migration_banner_migration_failed', {
				context: MPN_MIGRATION_BANNER_CONTEXT,
				error: e.message,
			} );
			createNotice(
				'error',
				__(
					'Unable to start MPN migration.',
					'google-listings-and-ads'
				)
			);
		}
	};

	return (
		<>
			{ isConfirmRequested && status === MPN_MIGRATION_READY && (
				<MpnMigrationConfirmModal
					loading={ loading }
					onConfirm={ handleStartMigrationClick }
				/>
			) }
			{ status === MPN_MIGRATION_STARTED && (
				<Notice isDismissible={ false }>
					{ createInterpolateElement(
						__(
							'Your MPN migration is now running in the background. You can check the migration process on the <link>WooCommerce Scheduled Actions page</link>.',
							'google-listings-and-ads'
						),
						{
							link: <LinkMPNMigrationJobStatusPage />,
						}
					) }
				</Notice>
			) }
		</>
	);
};

export default MpnMigrationBanner;
