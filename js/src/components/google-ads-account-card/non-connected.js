/**
 * External dependencies
 */
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import SpinnerCard from '~/components/spinner-card';
import CreateAccount from './create-account';
import useGoogleAdsAccount from '~/hooks/useGoogleAdsAccount';
import useGoogleAdsAccountStatus from '~/hooks/useGoogleAdsAccountStatus';
import useExistingGoogleAdsAccounts from '~/hooks/useExistingGoogleAdsAccounts';
import ConnectAds from './connect-ads';
import AdsAccountsError from './ads-accounts-error';

const NonConnected = () => {
	const { existingAccounts, hasError } = useExistingGoogleAdsAccounts();
	const [ ignoreExisting, setIgnoreExisting ] = useState( false );
	const { googleAdsAccount } = useGoogleAdsAccount();
	const { hasAccess, step } = useGoogleAdsAccountStatus();

	const handleShowExisting = () => {
		setIgnoreExisting( false );
	};

	if ( hasError ) {
		return <AdsAccountsError />;
	}

	if ( ! existingAccounts ) {
		return <SpinnerCard />;
	}

	if (
		existingAccounts.length === 0 ||
		ignoreExisting ||
		( googleAdsAccount.id && hasAccess !== true ) ||
		( hasAccess === true && step === 'conversion_action' )
	) {
		return (
			<CreateAccount
				allowShowExisting={ ignoreExisting }
				onShowExisting={ handleShowExisting }
			/>
		);
	}

	const handleCreateNew = () => {
		setIgnoreExisting( true );
	};

	return (
		<ConnectAds
			accounts={ existingAccounts }
			onCreateNew={ handleCreateNew }
		/>
	);
};

export default NonConnected;
