/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
	createReduxStore,
	createRegistry,
	RegistryProvider,
} from '@wordpress/data';
import { store as preferencesStore } from '@wordpress/preferences';

/**
 * Internal dependencies
 */
import BusinessProfileSharePanel from './business-profile-share-panel';
import useBusinessProfileSharePost from './hooks/useBusinessProfileSharePost';
import useBlockEditorSyncStatus from './hooks/useBlockEditorSyncStatus';
import useBlockEditorPostCheck from './hooks/useBlockEditorPostCheck';
import {
	glaBusinessProfileData,
	PREFERENCES_STORE_NAMESPACE,
} from '~/constants';
import { DISMISSED_SYNC_NOTICES_KEY } from '~/components/business-profile-share-control/constants';
import { recordGlaEvent } from '~/utils/tracks';

jest.mock(
	'@wordpress/editor',
	() => ( {
		PluginDocumentSettingPanel: ( { title, children } ) => {
			return (
				<section aria-label={ title }>
					<h2>{ title }</h2>
					{ children }
				</section>
			);
		},
	} ),
	{ virtual: true }
);

jest.mock( '~/utils/tracks', () => ( {
	recordGlaEvent: jest.fn(),
} ) );
jest.mock( './hooks/useBusinessProfileSharePost', () =>
	jest.fn().mockName( 'useBusinessProfileSharePost' )
);
jest.mock( './hooks/useBlockEditorSyncStatus', () =>
	jest.fn().mockName( 'useBlockEditorSyncStatus' )
);
jest.mock( './hooks/useBlockEditorPostCheck', () =>
	jest.fn().mockName( 'useBlockEditorPostCheck' )
);

/**
 * Mocks the post's share state.
 *
 * @param {Object} [overrides] Values to override.
 */
function mockPost( overrides = {} ) {
	useBusinessProfileSharePost.mockReturnValue( {
		isShareEnabled: false,
		summary: '',
		setShareEnabled: jest.fn(),
		setSummary: jest.fn(),
		...overrides,
	} );
}

/**
 * Mocks the post's current send status.
 *
 * @param {Object} [overrides] Values to override.
 */
function mockSyncStatus( overrides = {} ) {
	useBlockEditorSyncStatus.mockReturnValue( {
		syncOutcome: null,
		isShared: false,
		searchUrl: '',
		...overrides,
	} );
}

/**
 * Renders the panel inside a registry whose editor stores hold the post's current (possibly
 * unsaved) title and blocks.
 *
 * @param {Object} [options]
 * @param {string} [options.title] The post's current title.
 * @param {Object[]} [options.blocks] The post's current blocks.
 * @return {{ getBlocks: Function, registry: Object }} The mocked `getBlocks`, so a test can assert on
 *     when it was called, and the registry the panel was rendered with.
 */
function renderPanel( { title = '', blocks = [] } = {} ) {
	const getBlocks = jest.fn().mockReturnValue( blocks );
	const registry = createRegistry();
	const registerSelectors = ( storeName, selectors ) => {
		registry.register(
			createReduxStore( storeName, {
				reducer: () => {
					return {};
				},
				selectors,
			} )
		);
	};

	registerSelectors( 'core/editor', {
		getEditedPostAttribute: ( state, attribute ) => {
			return attribute === 'title' ? title : undefined;
		},
	} );
	registerSelectors( 'core/block-editor', {
		getBlocks: () => {
			return getBlocks();
		},
	} );
	// The send status notice saves its dismissal in the user's preferences.
	registry.register( preferencesStore );

	render(
		<RegistryProvider value={ registry }>
			<BusinessProfileSharePanel />
		</RegistryProvider>
	);

	return { getBlocks, registry };
}

describe( 'BusinessProfileSharePanel', () => {
	beforeEach( () => {
		mockSyncStatus();
		useBlockEditorPostCheck.mockReturnValue( {
			isChecking: false,
			checkFailure: null,
		} );
	} );

	afterEach( () => {
		glaBusinessProfileData.businessProfileLocation = null;
	} );

	it( 'renders nothing when no location is connected', () => {
		mockPost();

		const { container } = render( <BusinessProfileSharePanel /> );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'shows the Google Business Profile panel with the toggle off by default', () => {
		glaBusinessProfileData.businessProfileLocation = {
			title: 'Trailmark Athletics',
			address: '123 Market St, San Francisco, 94103',
		};
		mockPost();

		render( <BusinessProfileSharePanel /> );

		expect(
			screen.getByRole( 'region', { name: 'Google Business Profile' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'checkbox', {
				name: 'Share on my Business Profile',
			} )
		).not.toBeChecked();
		expect(
			screen.getByText(
				'Share to Trailmark Athletics as an update when you publish.'
			)
		).toBeInTheDocument();
	} );

	it( "falls back to the location's address when it has no name", () => {
		glaBusinessProfileData.businessProfileLocation = {
			title: '',
			address: '123 Market St, San Francisco, 94103',
		};
		mockPost();

		render( <BusinessProfileSharePanel /> );

		expect(
			screen.getByText(
				'Share to 123 Market St, San Francisco, 94103 as an update when you publish.'
			)
		).toBeInTheDocument();
	} );

	it( 'enables the controls even before the post has ever been saved', () => {
		glaBusinessProfileData.businessProfileLocation = {
			title: 'Trailmark Athletics',
			address: '',
		};
		mockPost( { isShareEnabled: true } );

		render( <BusinessProfileSharePanel /> );

		expect(
			screen.getByRole( 'checkbox', {
				name: 'Share on my Business Profile',
			} )
		).toBeEnabled();
		expect(
			screen.getByRole( 'textbox', { name: /^Summary/ } )
		).toBeEnabled();
		expect(
			screen.getByRole( 'button', { name: 'Generate from post' } )
		).toBeEnabled();
	} );

	it( 'records toggle clicks as coming from the block editor panel', async () => {
		const user = userEvent.setup();
		glaBusinessProfileData.businessProfileLocation = {
			title: 'Trailmark Athletics',
			address: '',
		};
		mockPost();

		render( <BusinessProfileSharePanel /> );

		await user.click(
			screen.getByRole( 'checkbox', {
				name: 'Share on my Business Profile',
			} )
		);

		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_google_business_profile_share_toggle_click',
			expect.objectContaining( {
				context: 'business-profile-share-panel',
			} )
		);
	} );

	it( '"Generate from post" fills the text from the post right now, including unsaved edits', async () => {
		const user = userEvent.setup();
		const setSummary = jest.fn().mockName( 'setSummary' );
		glaBusinessProfileData.businessProfileLocation = {
			title: 'Trailmark Athletics',
			address: '',
		};
		mockPost( { isShareEnabled: true, setSummary } );

		renderPanel( {
			title: 'New summer collection just landed',
			blocks: [
				{
					name: 'core/paragraph',
					attributes: {
						content: 'Our summer range is now in store.',
					},
					innerBlocks: [],
				},
			],
		} );

		await user.click(
			screen.getByRole( 'button', { name: 'Generate from post' } )
		);

		expect( setSummary ).toHaveBeenCalledWith(
			'New summer collection just landed\n\nOur summer range is now in store.'
		);
	} );

	it( 'does not read the blocks until "Generate from post" is clicked, so an edit elsewhere in the post does not re-render the panel', () => {
		glaBusinessProfileData.businessProfileLocation = {
			title: 'Trailmark Athletics',
			address: '',
		};
		mockPost( { isShareEnabled: true } );

		const { getBlocks } = renderPanel();

		expect( getBlocks ).not.toHaveBeenCalled();
	} );

	it( "shows the post's current send status", () => {
		glaBusinessProfileData.businessProfileLocation = {
			title: 'Trailmark Athletics',
		};
		mockPost();
		mockSyncStatus( { syncOutcome: { outcome: 'queued' } } );

		renderPanel();

		expect( useBlockEditorSyncStatus ).toHaveBeenCalledWith();
		expect(
			screen.getByText( 'Sending to Google Business Profile…' )
		).toBeInTheDocument();
	} );

	it( "dismisses the post's send status message and saves the dismissal in the user's preferences", async () => {
		const message =
			'The post couldn’t be published to Google Business Profile.';
		glaBusinessProfileData.businessProfileLocation = {
			title: 'Trailmark Athletics',
		};
		mockPost();
		mockSyncStatus( {
			syncOutcome: {
				id: 'outcome-1',
				outcome: 'request-failure',
				display_message: message,
				display_status: 'error',
			},
		} );

		const { registry } = renderPanel();
		// The notice also announces its text to screen readers, so match the visible copy only.
		const noticeText = { selector: '.components-notice__content' };
		expect( screen.getByText( message, noticeText ) ).toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Close' } )
		);

		expect(
			screen.queryByText( message, noticeText )
		).not.toBeInTheDocument();
		expect(
			registry
				.select( preferencesStore )
				.get( PREFERENCES_STORE_NAMESPACE, DISMISSED_SYNC_NOTICES_KEY )
		).toEqual( [ 'outcome-1' ] );
	} );

	it( 'links to the post on Google once its send has settled', () => {
		glaBusinessProfileData.businessProfileLocation = {
			title: 'Trailmark Athletics',
		};
		mockPost();
		mockSyncStatus( {
			syncOutcome: { outcome: 'success' },
			isShared: true,
			searchUrl: 'https://local.google.com/place?id=1&use=posts',
		} );

		renderPanel();

		expect(
			screen.getByRole( 'link', {
				name: 'View on Google Business Profile (opens in a new tab)',
			} )
		).toBeInTheDocument();
	} );

	it( 'shows a loading state while checking the post on Google', () => {
		glaBusinessProfileData.businessProfileLocation = {
			title: 'Trailmark Athletics',
			address: '',
		};
		mockPost( { isShareEnabled: true } );
		mockSyncStatus( { isShared: true } );
		useBlockEditorPostCheck.mockReturnValue( {
			isChecking: true,
			checkFailure: null,
		} );

		render( <BusinessProfileSharePanel /> );

		expect(
			screen.getByText( 'Checking Google Business Profile…' )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'checkbox' ) ).not.toBeInTheDocument();
	} );

	it( 'warns when the post could not be checked on Google', () => {
		glaBusinessProfileData.businessProfileLocation = {
			title: 'Trailmark Athletics',
			address: '',
		};
		mockPost( { isShareEnabled: true } );
		mockSyncStatus( { isShared: true } );
		useBlockEditorPostCheck.mockReturnValue( {
			isChecking: false,
			checkFailure: 'reconnect',
		} );

		render( <BusinessProfileSharePanel /> );

		expect(
			screen.getByText(
				'We couldn’t check whether this post still exists on Google Business Profile. Reconnect your Google account to check it.',
				{ selector: '.components-notice__content' }
			)
		).toBeInTheDocument();
	} );
} );
