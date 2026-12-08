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
				/parts of this page may be incomplete/
			)
		).toBeInTheDocument();
	} );
} );
