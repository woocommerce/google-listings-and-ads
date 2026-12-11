/**
 * Internal dependencies
 */
import { YOUTUBE_ACCOUNT_STATUS } from '~/constants';
import useYouTubeAccount from '~/hooks/useYouTubeAccount';
import ConnectedYouTubeAccountCard from './connected-youtube-account-card';
import ConnectYouTubeAccountCard from './connect-youtube-account-card';

/**
 * @typedef {Object} YouTubeChannel
 * @property {string} id Channel ID.
 * @property {string} label Channel label name.
 */

/**
 * @typedef {Object} YouTubeLinkFailure
 * @property {string} reason Reason code Google gave for refusing to link the store to the channel, e.g. 'CHANNEL_NOT_ELIGIBLE'.
 * @property {string} message Message that explains the refusal to the merchant.
 */

/**
 * @typedef {Object} YouTubeAccount
 * @property {'connected'|'disconnected'|'incomplete'} status Connection status.
 * @property {YouTubeChannel|Array} [channel] Channel of the connected Google account when status is 'connected' or 'incomplete'. An empty array when the channel could not be named.
 * @property {string} [error] Error message when the channel could not be named, even though status is 'connected' or 'incomplete'.
 * @property {YouTubeLinkFailure} [link_failure] Saved refusal of the last attempt to complete setup. Only present when status is 'incomplete'.
 */

/**
 * Renders the YouTube account card, either connected or connect state.
 * Shows a loading spinner while the account data is being fetched.
 * @param {Object} props Component props.
 * @param {() => void} props.onDisconnect Callback when the user clicks to disconnect the YouTube account.
 * @return {JSX.Element} The YouTube account card.
 */
const YouTubeAccountCard = ( { onDisconnect } ) => {
	const { youTubeAccount } = useYouTubeAccount();

	if (
		[
			YOUTUBE_ACCOUNT_STATUS.CONNECTED,
			YOUTUBE_ACCOUNT_STATUS.INCOMPLETE,
		].includes( youTubeAccount?.status )
	) {
		return (
			<ConnectedYouTubeAccountCard
				youTubeAccount={ youTubeAccount }
				onDisconnect={ onDisconnect }
			/>
		);
	}

	return <ConnectYouTubeAccountCard />;
};

export default YouTubeAccountCard;
