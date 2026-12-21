/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import MarketForm from '../market-form';
import EditMarketModal from '.';
import AppSpinner from '~/components/app-spinner';
import useTargetAudience from '~/hooks/useTargetAudience';

// MarketForm pulls in useSettings → useSelect( STORE_KEY ) which requires the
// wc/gla store to be registered. Mock it to avoid that dependency.
jest.mock( '../market-form', () =>
	jest.fn( ( { children } ) => <>{ children }</> )
);

// MarketFields requires AdaptiveForm context. Mock it so it renders without
// that context since MarketForm itself is mocked above.
jest.mock( '../market-fields', () => jest.fn( () => null ) );

// The notice reads the target audience from the wc/gla store. Mock it so the
// modal tests only check when it is rendered.
jest.mock( '~/hooks/useTargetAudience', () =>
	jest.fn().mockName( 'useTargetAudience' )
);

jest.mock( './unsupported-countries-notice', () =>
	jest.fn( () => <div data-testid="unsupported-countries-notice" /> )
);

// EditMarketButtons uses useAdaptiveFormContext. Mock the hook so the buttons
// render without a real AdaptiveForm provider.
jest.mock( '~/components/adaptive-form', () => ( {
	useAdaptiveFormContext: jest.fn(),
} ) );

const market = { id: 'primary', label: 'Primary Market' };

describe( 'EditMarketModal', () => {
	beforeEach( () => {
		const { useAdaptiveFormContext } = jest.requireMock(
			'~/components/adaptive-form'
		);
		useAdaptiveFormContext.mockReturnValue( {
			adapter: { isSaving: false, showValidation: jest.fn() },
			isValidForm: true,
			handleSubmit: jest.fn(),
		} );
		MarketForm.mockClear();
		useTargetAudience.mockReturnValue( {
			data: {
				location: 'selected',
				countries: [ 'US' ],
				unsupported_countries: [],
			},
			hasFinishedResolution: true,
		} );
	} );

	test( 'renders the title for the primary market', () => {
		render(
			<EditMarketModal market={ market } onRequestClose={ () => {} } />
		);

		expect(
			screen.getByRole( 'dialog', { name: 'Edit primary market' } )
		).toBeInTheDocument();
	} );

	test( 'renders the market-specific title for a secondary market', () => {
		render(
			<EditMarketModal
				market={ {
					id: 'be',
					label: 'Belgium',
					country: 'BE',
					countries: [ 'BE' ],
				} }
				onRequestClose={ () => {} }
			/>
		);

		expect(
			screen.getByRole( 'dialog', { name: 'Edit Belgium' } )
		).toBeInTheDocument();
	} );

	test( 'renders the unsupported countries notice for the primary market', () => {
		render(
			<EditMarketModal market={ market } onRequestClose={ () => {} } />
		);

		expect(
			screen.getByTestId( 'unsupported-countries-notice' )
		).toBeInTheDocument();
	} );

	test( 'does not render the unsupported countries notice for a secondary market', () => {
		render(
			<EditMarketModal
				market={ {
					id: 'be',
					label: 'Belgium',
					country: 'BE',
					countries: [ 'BE' ],
				} }
				onRequestClose={ () => {} }
			/>
		);

		expect(
			screen.queryByTestId( 'unsupported-countries-notice' )
		).not.toBeInTheDocument();
	} );

	test( 'passes the primary market countries to the form as they are', () => {
		render(
			<EditMarketModal
				market={ { ...market, countries: [ 'US' ] } }
				onRequestClose={ () => {} }
			/>
		);

		expect( MarketForm ).toHaveBeenCalledWith(
			expect.objectContaining( {
				initialMarket: { ...market, countries: [ 'US' ] },
			} ),
			expect.anything()
		);
	} );

	test( 'starts the primary market with no country when every stored country is unsupported', () => {
		useTargetAudience.mockReturnValue( {
			data: {
				location: 'selected',
				countries: [ 'LT' ],
				unsupported_countries: [ 'LT' ],
			},
			hasFinishedResolution: true,
		} );

		render(
			<EditMarketModal
				market={ { ...market, countries: [ 'FR' ] } }
				onRequestClose={ () => {} }
			/>
		);

		expect( MarketForm ).toHaveBeenCalledWith(
			expect.objectContaining( {
				initialMarket: { ...market, countries: [] },
			} ),
			expect.anything()
		);
	} );

	test( 'waits for the target audience before rendering the primary market form', () => {
		useTargetAudience.mockReturnValue( {
			data: undefined,
			hasFinishedResolution: false,
		} );

		render(
			<EditMarketModal market={ market } onRequestClose={ () => {} } />
		);

		expect( MarketForm ).not.toHaveBeenCalled();
		expect(
			screen.queryByTestId( 'unsupported-countries-notice' )
		).not.toBeInTheDocument();
	} );

	test( 'renders AppSpinner inside the modal while data is loading', () => {
		const MarketFormMock = jest.requireMock( '../market-form' );
		MarketFormMock.mockImplementationOnce( () => <AppSpinner /> );

		render(
			<EditMarketModal market={ market } onRequestClose={ () => {} } />
		);

		expect(
			screen.getByRole( 'dialog', { name: 'Edit primary market' } )
		).toBeInTheDocument();
		expect( screen.getByRole( 'status' ) ).toBeInTheDocument();
	} );

	test( 'forwards the primary market countries from `market` unchanged (no target-audience override)', () => {
		render(
			<EditMarketModal
				market={ {
					id: 'primary',
					label: 'Primary Market',
					countries: [ 'US', 'CA' ],
				} }
				onRequestClose={ () => {} }
			/>
		);

		expect( MarketForm ).toHaveBeenCalledWith(
			expect.objectContaining( {
				initialMarket: expect.objectContaining( {
					id: 'primary',
					countries: [ 'US', 'CA' ],
				} ),
			} ),
			expect.anything()
		);
	} );

	test( 'preserves the secondary market countries', () => {
		render(
			<EditMarketModal
				market={ {
					id: 'fr',
					label: 'France',
					country: 'FR',
					countries: [ 'FR' ],
				} }
				onRequestClose={ () => {} }
			/>
		);

		expect( MarketForm ).toHaveBeenCalledWith(
			expect.objectContaining( {
				initialMarket: expect.objectContaining( {
					id: 'fr',
					country: 'FR',
					countries: [ 'FR' ],
				} ),
			} ),
			expect.anything()
		);
	} );

	test( 'invokes onCancel when the footer Cancel button is clicked', async () => {
		const user = userEvent.setup();
		const onCancel = jest.fn();
		render(
			<EditMarketModal market={ market } onRequestClose={ onCancel } />
		);

		// `getByRole('button', { name: 'Cancel' })` matches both the
		// `<Modal>`'s X button (aria-label) and the footer button. Use the
		// `is-tertiary` variant class to target only our footer button.
		const footerCancelButton = document.querySelector(
			'.app-modal__footer .is-tertiary'
		);
		await user.click( footerCancelButton );

		expect( onCancel ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'disables Save while no value differs from what was loaded', () => {
		render(
			<EditMarketModal market={ market } onRequestClose={ () => {} } />
		);

		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toBeDisabled();
	} );

	test( 'enables Save and submits once a value has changed', async () => {
		const { useAdaptiveFormContext } = jest.requireMock(
			'~/components/adaptive-form'
		);
		const handleSubmit = jest.fn();
		useAdaptiveFormContext.mockReturnValue( {
			adapter: { isSaving: false, showValidation: jest.fn() },
			isDirty: true,
			isValidForm: true,
			handleSubmit,
		} );

		const user = userEvent.setup();
		render(
			<EditMarketModal market={ market } onRequestClose={ () => {} } />
		);

		const saveButton = screen.getByRole( 'button', { name: 'Save' } );
		expect( saveButton ).toBeEnabled();

		await user.click( saveButton );

		expect( handleSubmit ).toHaveBeenCalledTimes( 1 );
	} );
} );
