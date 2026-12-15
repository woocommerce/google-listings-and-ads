/**
 * Internal dependencies
 */
import useGoogleAdsAccount from './useGoogleAdsAccount';
import useExistingGoogleAdsAccounts from './useExistingGoogleAdsAccounts';

/**
 * Determines whether a Google Ads account should be created.
 *
 * @return {boolean|null} True if an Ads account should be created, false if not, or null if it can't be determined,
 *                        either because the data is still loading or because the existing accounts failed to load.
 *                        In the latter case, it stays null until a retry loads them.
 */
const useShouldCreateAdsAccount = () => {
	const {
		hasFinishedResolution: hasResolvedAccount,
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

	// Keep the decision pending after a failed lookup. The auto-creation
	// hooks only act on the first decision, and a retry may return no accounts.
	return accounts ? accounts.length === 0 : null;
};

export default useShouldCreateAdsAccount;
