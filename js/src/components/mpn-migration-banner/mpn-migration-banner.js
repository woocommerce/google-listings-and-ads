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
				__( 'MPN copy started.', 'google-listings-and-ads' )
			);
		} catch ( e ) {
			recordGlaEvent( 'gla_mpn_migration_banner_migration_failed', {
				context: MPN_MIGRATION_BANNER_CONTEXT,
				error: e.message,
			} );
			createNotice(
				'error',
				__(
					"We couldn't start copying your MPNs. Try again.",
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
						'Copy MPNs to the inventory settings?',
						'google-listings-and-ads'
					) }
					buttons={ [
						<AppButton key="1" onClick={ closeModal } isSecondary>
							{ __( 'Cancel', 'google-listings-and-ads' ) }
						</AppButton>,
						<AppButton
							key="2"
							disabled={ loading }
							onClick={ handleStartMigrationClick }
							isPrimary
						>
							{ __( 'Copy MPNs', 'google-listings-and-ads' ) }
						</AppButton>,
					] }
					onRequestClose={ closeModal }
				>
					<p>
						{ createInterpolateElement(
							__(
								"Each MPN in the Google for WooCommerce tab is copied to the product's inventory settings. Products that already have an MPN there keep it, and nothing is removed from the Google for WooCommerce tab. MPNs that come from Yoast WooCommerce SEO are copied once and won't follow later changes in Yoast. The copy runs in the background and can't be undone. Track progress on the <link>Scheduled Actions page</link>.",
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
							"WooCommerce now has its own MPN field in each product's inventory settings, and Google for WooCommerce sends that value first. MPNs you entered in the Google for WooCommerce tab keep syncing where that field is empty. <link>Copy them to the inventory settings</link>.",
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
							'Copying your MPNs to the inventory settings. Track progress on the <link>Scheduled Actions page</link>.',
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
