/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';
import { createInterpolateElement } from '@wordpress/element';
import { getQuery } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import { recordGlaEvent } from '~/utils/tracks';
import { MPN_MIGRATION_PARAM } from '~/constants';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';
import useMPNMigrationStatus from '~/hooks/useMPNMigrationStatus';
import {
	MPN_MIGRATION_BANNER_CONTEXT,
	MPN_MIGRATION_READY,
	MPN_MIGRATION_STARTED,
	MPN_MIGRATION_CONFIRM,
} from './constants';
import ConfirmMigrationModal, { closeModal } from './confirm-migration-modal';
import MigrationStatusLink from './migration-status-link';

/**
 * The "Start migration" button in the MPN migration confirmation dialog is clicked.
 *
 * @event gla_mpn_migration_banner_migration_start
 * @property {string} context Indicates where the migration was started from. Possible value: `mpn_migration_banner`.
 */

/**
 * The MPN migration was scheduled successfully.
 *
 * @event gla_mpn_migration_banner_migration_scheduled
 * @property {string} context Indicates where the migration was started from. Possible value: `mpn_migration_banner`.
 */

/**
 * The MPN migration could not be scheduled.
 *
 * @event gla_mpn_migration_banner_migration_failed
 * @property {string} context Indicates where the migration was started from. Possible value: `mpn_migration_banner`.
 * @property {string} error The error message returned when scheduling the migration.
 */

/**
 * The MPN migration confirmation dialog, and a notice while the migration runs.
 *
 * The dialog opens when the page is loaded with `mpn-migration=confirm` and the
 * migration is ready to start. That is where the "Start migration" button of the
 * MPN migration notification leads. Closing the dialog removes the query arg.
 *
 * @fires gla_mpn_migration_banner_migration_start with `{ context: 'mpn_migration_banner' }` when the "Start migration" button is clicked.
 * @fires gla_mpn_migration_banner_migration_scheduled with `{ context: 'mpn_migration_banner' }` when the migration is scheduled.
 * @fires gla_mpn_migration_banner_migration_failed with `{ context: 'mpn_migration_banner', error }` when the migration cannot be scheduled.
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
				<ConfirmMigrationModal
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
							link: <MigrationStatusLink />,
						}
					) }
				</Notice>
			) }
		</>
	);
};

export default MpnMigrationBanner;
