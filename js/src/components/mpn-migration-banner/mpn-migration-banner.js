/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';
import { createInterpolateElement, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import TrackableLink from '~/components/trackable-link';
import AppButton from '~/components/app-button';
import AppModal from '~/components/app-modal';
import { recordGlaEvent } from '~/utils/tracks';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';
import useMPNMigrationStatus from '~/hooks/useMPNMigrationStatus';

const MPN_MIGRATION_BANNER_CONTEXT = 'mpn_migration_banner';
const MPN_MIGRATION_READY = 'ready';
const MPN_MIGRATION_STARTED = 'started';

const LinkMPNMigrationJobStatusPage = ( props ) => (
	<TrackableLink
		eventName="gla_mpn_migration_banner_status_link_click"
		eventProps={ {
			context: MPN_MIGRATION_BANNER_CONTEXT,
		} }
		href={
			'admin.php?page=wc-status&tab=action-scheduler&s=migrate_mpn&orderby=schedule&order=desc'
		}
		type="external"
		target="_blank"
		{ ...props }
	/>
);

const MpnMigrationBanner = () => {
	const { createNotice } = useDispatchCoreNotices();
	const [ showModal, setShowModal ] = useState( false );
	const [ status, loading, startMigration ] = useMPNMigrationStatus();

	if ( status !== MPN_MIGRATION_READY && status !== MPN_MIGRATION_STARTED ) {
		return null;
	}

	const closeModal = () => {
		recordGlaEvent( 'gla_modal_closed', {
			context: MPN_MIGRATION_BANNER_CONTEXT,
		} );
		setShowModal( false );
	};

	const openModal = () => {
		recordGlaEvent( 'gla_modal_open', {
			context: MPN_MIGRATION_BANNER_CONTEXT,
		} );
		setShowModal( true );
	};

	const handleStartMigrationClick = async () => {
		recordGlaEvent( 'gla_mpn_migration_banner_migration_start', {
			context: MPN_MIGRATION_BANNER_CONTEXT,
		} );
		try {
			await startMigration();
			recordGlaEvent( 'gla_mpn_migration_banner_migration_scheduled', {
				context: MPN_MIGRATION_BANNER_CONTEXT,
			} );
			setShowModal( false );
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
			{ showModal && (
				<AppModal
					className="gla-mpn-migration-banner-modal"
					title={ __(
						'Before you start the migration…',
						'google-listings-and-ads'
					) }
					buttons={ [
						<AppButton key="1" onClick={ closeModal } isSecondary>
							{ __( 'Never mind', 'google-listings-and-ads' ) }
						</AppButton>,
						<AppButton
							key="2"
							disabled={ loading }
							onClick={ handleStartMigrationClick }
							isPrimary
						>
							{ __(
								'Start migration',
								'google-listings-and-ads'
							) }
						</AppButton>,
					] }
					onRequestClose={ closeModal }
				>
					<p>
						{ createInterpolateElement(
							__(
								"This migration copies the MPNs set in the Google for WooCommerce product tab into the MPN field in the product's Inventory tab. Products that already have an MPN in the Inventory tab keep it. The MPNs in the Google for WooCommerce tab are not removed. The migration runs in the background and cannot be undone. You can check its progress on the <link>WooCommerce Scheduled Actions page</link>.",
								'google-listings-and-ads'
							),
							{
								link: <LinkMPNMigrationJobStatusPage />,
							}
						) }
					</p>
				</AppModal>
			) }
			{ status === MPN_MIGRATION_READY && (
				<Notice isDismissible={ false }>
					{ createInterpolateElement(
						__(
							"Google for WooCommerce now uses the MPN field in the product's Inventory section, managed by WooCommerce. It still supports the previous field and any mapping rules you have set up for MPN. To copy your existing MPNs to the new field, <link>start the migration</link>.",
							'google-listings-and-ads'
						),
						{
							link: (
								<AppButton
									eventName="gla_mpn_migration_banner_click"
									eventProps={ {
										context: MPN_MIGRATION_BANNER_CONTEXT,
									} }
									onClick={ openModal }
									isLink
								/>
							),
						}
					) }
				</Notice>
			) }
			{ status === MPN_MIGRATION_STARTED && (
				<Notice isDismissible={ false }>
					{ createInterpolateElement(
						__(
							'Your MPN migration is running in the background. You can check its progress on the <link>WooCommerce Scheduled Actions page</link>.',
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
