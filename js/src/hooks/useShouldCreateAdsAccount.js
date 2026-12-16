/**
 * Internal dependencies
 */
import { GOOGLE_ADS_ACCOUNT_STATUS } from '~/constants';
import useGoogleAdsAccount from './useGoogleAdsAccount';
import useExistingGoogleAdsAccounts from './useExistingGoogleAdsAccounts';

/**
 * Determines whether a Google Ads account should be created.
 *
 * @return {boolean|null} True if an Ads account should be created, false if not, or null if it can't be determined,
 *                        either because the data is still loading or because a lookup failed.
 */
const useShouldCreateAdsAccount = () => {
	const {
		hasFinishedResolution: hasResolvedAccount,
		googleAdsAccount,
		hasGoogleAdsConnection: hasConnection,
	} = useGoogleAdsAccount();

	const {
		hasFinishedResolution: hasResolvedExistingAccounts,
		existingAccounts: accounts,
	} = useExistingGoogleAdsAccounts();

	// Return null if the account hasn't been resolved or the existing accounts haven't been resolved
	if ( ! hasResolvedAccount || ! hasResolvedExistingAccounts ) {
		return null;
	}

	if ( hasConnection ) {
		return false;
	}

	// A failed connection check also finishes resolution. Only a confirmed
	// disconnection and an empty list can trigger automatic creation.
	if (
		googleAdsAccount?.status !== GOOGLE_ADS_ACCOUNT_STATUS.DISCONNECTED ||
		! accounts
	) {
		return null;
	}

	return accounts.length === 0;
};

export default useShouldCreateAdsAccount;
