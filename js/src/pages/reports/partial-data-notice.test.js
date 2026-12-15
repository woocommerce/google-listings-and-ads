/**
 * External dependencies
 */
import { render, within } from '@testing-library/react';
import '@testing-library/jest-dom';

/**
 * Internal dependencies
 */
import PartialDataNotice from './partial-data-notice';

describe( 'PartialDataNotice', () => {
	it( 'shows the row limit the table was cut off at', () => {
		const { container } = render( <PartialDataNotice perPage={ 150 } /> );

		// Scoped to the container: Notice also speaks its text into an a11y region on the body.
		const notice = within( container );
		expect(
			notice.getByText(
				/This table shows the first 150 rows for this date range\./
			)
		).toBeInTheDocument();
		expect(
			notice.getByText(
				/The totals and chart above include all your Google Ads data\./
			)
		).toBeInTheDocument();
	} );
} );
