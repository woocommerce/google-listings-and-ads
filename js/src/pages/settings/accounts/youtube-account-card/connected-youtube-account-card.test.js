/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { getQuery, getHistory } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import ConnectedYouTubeAccountCard from './connected-youtube-account-card';
import useYouTubeSetupCompleteCallback from '~/hooks/useYouTubeSetupCompleteCallback';
import { recordGlaEvent } from '~/utils/tracks';
import { YOUTUBE_ACCOUNT_STATUS } from '~/constants';

jest.mock( '@woocommerce/navigation', () => ( {
	...jest.createMockFromModule( '@woocommerce/navigation' ),
	// `@woocommerce/data` expects an object from it when the package is loaded.
	getPersistedQuery: () => ( {} ),
} ) );
jest.mock( '~/hooks/useYouTubeSetupCompleteCallback' );
jest.mock( '~/utils/tracks', () => ( {
	recordGlaEvent: jest.fn().mockName( 'recordGlaEvent' ),
} ) );

describe( 'ConnectedYouTubeAccountCard', () => {
	let handleFinishSetup;

	beforeEach( () => {
		jest.clearAllMocks();

		getQuery.mockReturnValue( {} );
		getHistory.mockReturnValue( { replace: jest.fn() } );

		handleFinishSetup = jest
			.fn()
			.mockName( 'handleFinishSetup' )
			.mockResolvedValue();
		useYouTubeSetupCompleteCallback.mockReturnValue( [
			handleFinishSetup,
			{ loading: false, error: undefined },
		] );
	} );

	it( 'tracks the "Complete setup" button click for an incomplete account', async () => {
		const user = userEvent.setup();

		render(
			<ConnectedYouTubeAccountCard
				youTubeAccount={ {
					status: YOUTUBE_ACCOUNT_STATUS.INCOMPLETE,
					channel: { id: 'UC123', label: 'My channel' },
				} }
				onDisconnect={ jest.fn() }
			/>
		);

		await user.click(
			screen.getByRole( 'button', { name: 'Complete setup' } )
		);

		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_link_youtube_account_button_click',
			{ context: 'settings-youtube' }
		);
		expect( handleFinishSetup ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not render the "Complete setup" CTA for a connected account', () => {
		render(
			<ConnectedYouTubeAccountCard
				youTubeAccount={ {
					status: YOUTUBE_ACCOUNT_STATUS.CONNECTED,
					channel: { id: 'UC123', label: 'My channel' },
				} }
				onDisconnect={ jest.fn() }
			/>
		);

		expect(
			screen.queryByRole( 'button', { name: 'Complete setup' } )
		).not.toBeInTheDocument();
		expect( recordGlaEvent ).not.toHaveBeenCalled();
	} );

	it( 'shows the channel error instead of the channel link when the channel lookup failed', () => {
		render(
			<ConnectedYouTubeAccountCard
				youTubeAccount={ {
					status: YOUTUBE_ACCOUNT_STATUS.CONNECTED,
					channel: {},
					error: 'Error retrieving channels',
				} }
				onDisconnect={ jest.fn() }
			/>
		);

		expect(
			screen.getByText( 'Error retrieving channels', {
				selector: '.components-notice__content',
			} )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
	} );

	it( 'renders a setup error as text rather than HTML', () => {
		const message = '<img src=x onerror=alert(1)> & "quoted"';
		useYouTubeSetupCompleteCallback.mockReturnValue( [
			handleFinishSetup,
			{ loading: false, error: { message } },
		] );

		const { container } = render(
			<ConnectedYouTubeAccountCard
				youTubeAccount={ {
					status: YOUTUBE_ACCOUNT_STATUS.INCOMPLETE,
					channel: { id: 'UC123', label: 'My channel' },
				} }
				onDisconnect={ jest.fn() }
			/>
		);

		expect(
			screen.getByText( message, {
				selector: '.components-notice__content',
			} )
		).toBeInTheDocument();
		expect( container.querySelector( 'img[src="x"]' ) ).toBeNull();
	} );

	describe( 'when setup is incomplete', () => {
		const refusal =
			'Google refused this channel because it isn’t eligible for YouTube Shopping.';

		it( 'names the channel and shows the saved refusal', () => {
			render(
				<ConnectedYouTubeAccountCard
					youTubeAccount={ {
						status: YOUTUBE_ACCOUNT_STATUS.INCOMPLETE,
						channel: { id: 'UC123', label: 'My channel' },
						link_failure: {
							reason: 'CHANNEL_NOT_ELIGIBLE',
							message: refusal,
						},
					} }
					onDisconnect={ jest.fn() }
				/>
			);

			expect(
				screen.getByRole( 'link', { name: /My channel/ } )
			).toHaveAttribute(
				'href',
				'https://www.youtube.com/channel/UC123'
			);
			expect(
				screen.getByText( refusal, {
					selector: '.components-notice__content',
				} )
			).toBeInTheDocument();
		} );

		it( 'shows the error of the latest attempt in place of the saved refusal', () => {
			useYouTubeSetupCompleteCallback.mockReturnValue( [
				handleFinishSetup,
				{ loading: false, error: { message: 'Quota exceeded.' } },
			] );

			const { container } = render(
				<ConnectedYouTubeAccountCard
					youTubeAccount={ {
						status: YOUTUBE_ACCOUNT_STATUS.INCOMPLETE,
						channel: { id: 'UC123', label: 'My channel' },
						link_failure: {
							reason: 'CHANNEL_NOT_ELIGIBLE',
							message: refusal,
						},
					} }
					onDisconnect={ jest.fn() }
				/>
			);

			const notices = container.querySelectorAll(
				'.components-notice__content'
			);

			expect( notices ).toHaveLength( 1 );
			expect( notices[ 0 ] ).toHaveTextContent( 'Quota exceeded.' );
		} );

		it( 'names the channel without a notice when nothing went wrong', () => {
			const { container } = render(
				<ConnectedYouTubeAccountCard
					youTubeAccount={ {
						status: YOUTUBE_ACCOUNT_STATUS.INCOMPLETE,
						channel: { id: 'UC123', label: 'My channel' },
					} }
					onDisconnect={ jest.fn() }
				/>
			);

			expect(
				screen.getByRole( 'link', { name: /My channel/ } )
			).toBeInTheDocument();
			expect(
				container.querySelector( '.components-notice' )
			).toBeNull();
		} );

		it( 'shows the saved refusal, not the error of a failed channel lookup', () => {
			const { container } = render(
				<ConnectedYouTubeAccountCard
					youTubeAccount={ {
						status: YOUTUBE_ACCOUNT_STATUS.INCOMPLETE,
						channel: [],
						error: 'Unable to fetch channel information.',
						link_failure: {
							reason: 'CHANNEL_NOT_ELIGIBLE',
							message: refusal,
						},
					} }
					onDisconnect={ jest.fn() }
				/>
			);

			const notices = container.querySelectorAll(
				'.components-notice__content'
			);

			expect( notices ).toHaveLength( 1 );
			expect( notices[ 0 ] ).toHaveTextContent( refusal );
			expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
		} );
	} );

	it.each( [
		YOUTUBE_ACCOUNT_STATUS.CONNECTED,
		YOUTUBE_ACCOUNT_STATUS.INCOMPLETE,
	] )(
		'renders no channel link for a %s account without a channel',
		( status ) => {
			// The REST API returns an empty array when it names no channel.
			render(
				<ConnectedYouTubeAccountCard
					youTubeAccount={ { status, channel: [], error: '' } }
					onDisconnect={ jest.fn() }
				/>
			);

			expect( screen.queryByRole( 'link' ) ).not.toBeInTheDocument();
		}
	);
} );
