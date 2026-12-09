/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { createInterpolateElement, useEffect } from '@wordpress/element';
import { getNewPath, getHistory } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import AppButton from '~/components/app-button';
import AppModal from '~/components/app-modal';
import { recordGlaEvent } from '~/utils/tracks';
import { MPN_MIGRATION_PARAM } from '~/constants';
import { MPN_MIGRATION_BANNER_CONTEXT } from './constants';
import MigrationStatusLink from './migration-status-link';

/**
 * Closes the confirmation dialog by removing the query arg that opens it.
 */
export const closeModal = () => {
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
const ConfirmMigrationModal = ( { loading, onConfirm } ) => {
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
				<AppButton
					key="never-mind"
					onClick={ handleRequestClose }
					isSecondary
				>
					{ __( 'Never mind', 'google-listings-and-ads' ) }
				</AppButton>,
				<AppButton
					key="start-migration"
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
						link: <MigrationStatusLink />,
					}
				) }
			</p>
		</AppModal>
	);
};

export default ConfirmMigrationModal;
