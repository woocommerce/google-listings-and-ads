/**
 * External dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';

/**
 * Warning {@link Notice} that the Google Ads table shows only part of the rows, so merchants
 * don't read the table as the full picture. Callers render it only when the report data is
 * truncated.
 *
 * @param {Object} props React props.
 * @param {number} props.perPage The row limit the table was cut off at, as the API returns it.
 * @return {JSX.Element} The notice.
 */
const PartialDataNotice = ( { perPage } ) => {
	return (
		<Notice status="warning" isDismissible={ false }>
			{ sprintf(
				// translators: %d: number of table rows shown.
				_n(
					'This table shows the first %d row for this date range.',
					'This table shows the first %d rows for this date range.',
					perPage,
					'google-listings-and-ads'
				),
				perPage
			) }{ ' ' }
			{ __(
				'The totals and chart above include all your Google Ads data.',
				'google-listings-and-ads'
			) }
		</Notice>
	);
};

export default PartialDataNotice;
