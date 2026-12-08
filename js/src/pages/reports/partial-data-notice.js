/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';

/**
 * Warning {@link Notice} that the Google Ads report data is partial, so merchants
 * don't read incomplete numbers as the full picture. Callers render it only when
 * the report data is truncated.
 *
 * @return {JSX.Element} The notice.
 */
const PartialDataNotice = () => {
	return (
		<Notice status="warning" isDismissible={ false }>
			{ __(
				'Some Google Ads data for this date range couldn’t be loaded because the report is too large, so parts of this page may be incomplete.',
				'google-listings-and-ads'
			) }
		</Notice>
	);
};

export default PartialDataNotice;
