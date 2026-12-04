/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { Flex, Notice, Spinner } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { store as preferencesStore } from '@wordpress/preferences';

/**
 * Internal dependencies
 */
import { PREFERENCES_STORE_NAMESPACE } from '~/constants';
import usePreference from '~/hooks/usePreference';
import {
	DISMISSED_SYNC_NOTICES_KEY,
	DISMISSED_SYNC_NOTICES_LIMIT,
	SYNC_OUTCOME_QUEUED,
	SYNC_OUTCOME_UNSHARE_QUEUED,
} from './constants';

/**
 * @typedef {import('./types').SyncOutcome} SyncOutcome
 */

/**
 * Renders the message for an outcome that needs the merchant's attention. The message can be
 * dismissed: the dismissal is saved in the user's preferences against the outcome's ID, so it
 * lasts until a later attempt stores a new outcome.
 *
 * @param {Object} props Component props.
 * @param {SyncOutcome} props.syncOutcome The post's latest sync outcome, with a message to show.
 * @return {JSX.Element|null} The message, or `null` once dismissed.
 */
function SyncNotice( { syncOutcome } ) {
	const { set } = useDispatch( preferencesStore );
	const storedDismissedIds = usePreference( DISMISSED_SYNC_NOTICES_KEY );
	const dismissedIds = Array.isArray( storedDismissedIds )
		? storedDismissedIds
		: [];

	// An outcome stored without an ID can't be told apart from a later one, so it can't be
	// dismissed.
	const outcomeId = syncOutcome.id;

	if ( outcomeId && dismissedIds.includes( outcomeId ) ) {
		return null;
	}

	const handleDismiss = () => {
		set(
			PREFERENCES_STORE_NAMESPACE,
			DISMISSED_SYNC_NOTICES_KEY,
			[ ...dismissedIds, outcomeId ].slice(
				-DISMISSED_SYNC_NOTICES_LIMIT
			)
		);
	};

	return (
		<Notice
			status={ syncOutcome.display_status }
			isDismissible={ Boolean( outcomeId ) }
			onRemove={ handleDismiss }
		>
			{ syncOutcome.display_message }
		</Notice>
	);
}

/**
 * Renders how the post's last send to, or removal from, Google Business Profile went: that it's
 * in progress, with a spinner, while it's queued, or the message for an outcome that needs the
 * merchant's attention, which they can dismiss. Renders nothing otherwise.
 *
 * @param {Object} props Component props.
 * @param {SyncOutcome|null} props.syncOutcome The post's latest sync outcome.
 * @return {JSX.Element|null} The status, or `null` when there's nothing to show.
 */
export default function SyncStatus( { syncOutcome } ) {
	const pendingText = {
		[ SYNC_OUTCOME_QUEUED ]: __(
			'Sending to Google Business Profile…',
			'google-listings-and-ads'
		),
		[ SYNC_OUTCOME_UNSHARE_QUEUED ]: __(
			'Removing from Google Business Profile…',
			'google-listings-and-ads'
		),
	}[ syncOutcome?.outcome ];

	if ( pendingText ) {
		return (
			<Flex justify="flex-start" gap={ 2 }>
				<Spinner />
				<span>{ pendingText }</span>
			</Flex>
		);
	}

	if ( ! syncOutcome?.display_message ) {
		return null;
	}

	return <SyncNotice syncOutcome={ syncOutcome } />;
}
