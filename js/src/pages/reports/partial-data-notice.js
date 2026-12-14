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
				'This table shows the first 200 rows for this date range. The totals and chart above include all your Google Ads data.',
				'google-listings-and-ads'
			) }
		</Notice>
	);
};

export default PartialDataNotice;
