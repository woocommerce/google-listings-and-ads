/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { dispatch, select } from '@wordpress/data';
import { store as preferencesStore } from '@wordpress/preferences';

/**
 * Internal dependencies
 */
import { PREFERENCES_STORE_NAMESPACE } from '~/constants';
import {
	DISMISSED_SYNC_NOTICES_KEY,
	DISMISSED_SYNC_NOTICES_LIMIT,
} from './constants';
import SyncStatus from './sync-status';

const SENDING_TEXT = 'Sending to Google Business Profile…';

const MESSAGE = 'The post couldn’t be published to Google Business Profile.';

// The notice also announces its text to screen readers, so match the visible copy only.
const NOTICE_TEXT = { selector: '.components-notice__content' };

function failure( id ) {
	return {
		id,
		outcome: 'request-failure',
		display_message: MESSAGE,
		display_status: 'error',
	};
}

function getDismissedIds() {
	return select( preferencesStore ).get(
		PREFERENCES_STORE_NAMESPACE,
		DISMISSED_SYNC_NOTICES_KEY
	);
}

describe( 'SyncStatus', () => {
	beforeEach( () => {
		dispatch( preferencesStore ).set(
			PREFERENCES_STORE_NAMESPACE,
			DISMISSED_SYNC_NOTICES_KEY,
			[]
		);
	} );

	it( 'says the post is on its way, with a spinner, while the send is queued', () => {
		const { container } = render(
			<SyncStatus syncOutcome={ { outcome: 'queued' } } />
		);

		expect( screen.getByText( SENDING_TEXT ) ).toBeInTheDocument();
		expect(
			container.querySelector( '.components-spinner' )
		).toBeInTheDocument();
	} );

	it( 'says the post is being removed, with a spinner, while the removal is queued', () => {
		const { container } = render(
			<SyncStatus syncOutcome={ { outcome: 'unshare-queued' } } />
		);

		expect(
			screen.getByText( 'Removing from Google Business Profile…' )
		).toBeInTheDocument();
		expect(
			container.querySelector( '.components-spinner' )
		).toBeInTheDocument();
	} );

	it.each( [ 'error', 'warning' ] )(
		'shows the message for an outcome needing attention as a %s notice',
		( status ) => {
			const { container } = render(
				<SyncStatus
					syncOutcome={ {
						outcome: 'sent-pending-verification',
						display_message: 'Your profile is unverified.',
						display_status: status,
					} }
				/>
			);

			expect(
				screen.getByText( 'Your profile is unverified.', {
					selector: '.components-notice__content',
				} )
			).toBeInTheDocument();
			expect(
				container.querySelector( `.components-notice.is-${ status }` )
			).toBeInTheDocument();
		}
	);

	it.each( [
		[ 'never sent', null ],
		[ 'shared with nothing to report', { outcome: 'success' } ],
	] )( 'renders nothing for a post %s', ( label, syncOutcome ) => {
		const { container } = render(
			<SyncStatus syncOutcome={ syncOutcome } />
		);

		expect( container ).toBeEmptyDOMElement();
	} );
	describe( 'dismissing the message', () => {
		it( 'hides the message and saves its outcome ID once dismissed', async () => {
			render( <SyncStatus syncOutcome={ failure( 'outcome-1' ) } /> );

			await userEvent.click(
				screen.getByRole( 'button', { name: 'Close' } )
			);

			expect(
				screen.queryByText( MESSAGE, NOTICE_TEXT )
			).not.toBeInTheDocument();
			expect( getDismissedIds() ).toEqual( [ 'outcome-1' ] );
		} );

		it( 'keeps the message hidden when the same outcome is shown again', () => {
			dispatch( preferencesStore ).set(
				PREFERENCES_STORE_NAMESPACE,
				DISMISSED_SYNC_NOTICES_KEY,
				[ 'outcome-1' ]
			);

			const { container } = render(
				<SyncStatus syncOutcome={ failure( 'outcome-1' ) } />
			);

			expect( container ).toBeEmptyDOMElement();
		} );

		it( 'shows the message again for a later outcome, even when it ends the same way', () => {
			dispatch( preferencesStore ).set(
				PREFERENCES_STORE_NAMESPACE,
				DISMISSED_SYNC_NOTICES_KEY,
				[ 'outcome-1' ]
			);

			render( <SyncStatus syncOutcome={ failure( 'outcome-2' ) } /> );

			expect(
				screen.getByText( MESSAGE, NOTICE_TEXT )
			).toBeInTheDocument();
		} );

		it( 'cannot dismiss the message of an outcome stored without an ID', () => {
			render( <SyncStatus syncOutcome={ failure( '' ) } /> );

			expect(
				screen.getByText( MESSAGE, NOTICE_TEXT )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'button', { name: 'Close' } )
			).not.toBeInTheDocument();
		} );

		it( 'keeps only the most recent dismissed outcome IDs', async () => {
			const savedIds = Array.from(
				{ length: DISMISSED_SYNC_NOTICES_LIMIT },
				( value, index ) => `old-${ index }`
			);
			dispatch( preferencesStore ).set(
				PREFERENCES_STORE_NAMESPACE,
				DISMISSED_SYNC_NOTICES_KEY,
				savedIds
			);

			render( <SyncStatus syncOutcome={ failure( 'outcome-new' ) } /> );
			await userEvent.click(
				screen.getByRole( 'button', { name: 'Close' } )
			);

			expect( getDismissedIds() ).toEqual( [
				...savedIds.slice( 1 ),
				'outcome-new',
			] );
		} );
	} );
} );
