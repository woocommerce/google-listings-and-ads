/**
 * External dependencies
 */
import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { useAppDispatch } from '~/data';
import AppButton from '~/components/app-button';

/**
 * Retry just the account list so the merchant can keep editing the current setup.
 */
export default function AdsAccountsError() {
	const { fetchExistingGoogleAdsAccounts } = useAppDispatch();
	const [ isRetrying, setRetrying ] = useState( false );

	const retry = async () => {
		setRetrying( true );
		try {
			await fetchExistingGoogleAdsAccounts();
		} finally {
			setRetrying( false );
		}
	};

	return (
		<Notice status="error" isDismissible={ false }>
			{ __(
				'We couldn’t load your Google Ads accounts.',
				'google-listings-and-ads'
			) }{ ' ' }
			<AppButton onClick={ retry } loading={ isRetrying } isLink>
				{ __( 'Try again', 'google-listings-and-ads' ) }
			</AppButton>
		</Notice>
	);
}
