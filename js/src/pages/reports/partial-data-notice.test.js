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
	it( 'renders the partial data warning', () => {
		const { container } = render( <PartialDataNotice /> );

		// Scoped to the container: Notice also speaks its text into an a11y region on the body.
		expect(
			within( container ).getByText(
				/This table shows the first 200 rows for this date range/
			)
		).toBeInTheDocument();
	} );
} );
