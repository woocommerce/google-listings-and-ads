/**
 * Internal dependencies
 */
import TrackableLink from '~/components/trackable-link';
import { getScheduledActionsUrl } from '~/utils/urls';
import { MPN_MIGRATION_BANNER_CONTEXT } from './constants';

/**
 * A link to the Scheduled Actions page, filtered to the MPN migration jobs.
 *
 * @param {Object} props Props passed to `TrackableLink`.
 */
const MigrationStatusLink = ( props ) => (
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

export default MigrationStatusLink;
