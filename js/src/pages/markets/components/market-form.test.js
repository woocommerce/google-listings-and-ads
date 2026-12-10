/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import MarketForm from './market-form';
import useSettings from '~/hooks/useSettings';
import { useAppDispatch } from '~/data';
import useDispatchCoreNotices from '~/hooks/useDispatchCoreNotices';
import useCountryKeyNameMap from '~/hooks/useCountryKeyNameMap';
import useAvailableLanguagesCurrencies from '~/hooks/useAvailableLanguagesCurrencies';
import { handleApiError } from '~/utils/handleError';
import { SHIPPING_RATE_METHOD } from '~/constants';
import { PRIMARY_MARKET_ID } from '../constants';

jest.mock( '~/hooks/useSettings' );
jest.mock( '~/data', () => ( {
	useAppDispatch: jest.fn(),
} ) );
jest.mock( '~/utils/handleError', () => ( {
	handleApiError: jest.fn(),
} ) );
jest.mock( '~/hooks/useCountryKeyNameMap' );
jest.mock( '~/hooks/useAvailableLanguagesCurrencies', () =>
	jest.fn( () => ( {
		languages: [],
		currencies: [],
		hasFinishedResolution: true,
	} ) )
);

let mockSubmittedValues = {
	country: 'US',
	countries: [ 'US' ],
};

// MarketForm renders its fields via AdaptiveForm (and attaches a ref to it);
// mock it as a forwardRef spy so we can both inspect the props it's given
// (initialValues, onChange) and simulate a submit by clicking the rendered
// button, without needing a real form context. `setValue` is exposed via
// `useImperativeHandle` so `handleChange` can be exercised directly.
const mockAdaptiveForm = jest.fn();
const mockSetValue = jest.fn();
jest.mock( '~/components/adaptive-form', () => {
	const {
		forwardRef: mockForwardRef,
		useImperativeHandle: mockUseImperativeHandle,
	} = jest.requireActual( '@wordpress/element' );

	return {
		__esModule: true,
		default: mockForwardRef( ( props, ref ) => {
			mockAdaptiveForm( props, ref );
			mockUseImperativeHandle( ref, () => ( {
				setValue: mockSetValue,
			} ) );
			return (
				<button onClick={ () => props.onSubmit( mockSubmittedValues ) }>
					Submit
				</button>
			);
		} ),
	};
} );

describe( 'MarketForm handleSubmit', () => {
	const createMarket = jest.fn();
	const updateMarket = jest.fn();
	const syncSettings = jest.fn();
	const invalidateResolution = jest.fn();
	const createNotice = jest.fn();

	beforeEach( () => {
		jest.clearAllMocks();
		createMarket.mockResolvedValue();
		updateMarket.mockResolvedValue();
		syncSettings.mockResolvedValue();

		useAppDispatch.mockReturnValue( {
			createMarket,
			updateMarket,
			syncSettings,
			invalidateResolution,
		} );
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.MANUAL,
				shipping_time: 'manual',
			},
		} );
		useDispatchCoreNotices.mockReturnValue( { createNotice } );
		useCountryKeyNameMap.mockReturnValue( { US: 'United States (US)' } );
		mockSubmittedValues = {
			country: 'US',
			countries: [ 'US' ],
		};
	} );

	test( 'invalidates getTargetAudience after a successful save, since saving shipping changes what the target audience reports', async () => {
		const user = userEvent.setup();
		const onSubmit = jest.fn();

		render( <MarketForm onSubmit={ onSubmit } /> );

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( createMarket ).toHaveBeenCalledWith(
			expect.objectContaining( { country: 'US' } )
		);
		await waitFor( () => {
			expect( syncSettings ).toHaveBeenCalledTimes( 1 );
		} );
		expect( invalidateResolution ).toHaveBeenCalledWith(
			'getTargetAudience',
			[]
		);
		// getMarkets needs no separate invalidation: createMarket()/updateMarket() already
		// refetch and dispatch RECEIVE_MARKETS directly (see actions.js), so the resolver's
		// cache is never stale to begin with.
		expect( invalidateResolution ).toHaveBeenCalledTimes( 1 );
		expect( onSubmit ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'nests a shipping object with rate, threshold, and times for flat markets', async () => {
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.FLAT,
				shipping_time: 'flat',
			},
		} );
		mockSubmittedValues = {
			country: 'US',
			countries: [ 'US' ],
			flat_shipping_rate: 5,
			offer_free_shipping: true,
			free_shipping_threshold: 25,
			flat_shipping_min_time: 1,
			flat_shipping_max_time: 3,
		};
		const user = userEvent.setup();

		render( <MarketForm onSubmit={ () => {} } /> );

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( createMarket ).toHaveBeenCalledWith(
			expect.objectContaining( {
				shipping: {
					flat_rate: 5,
					free_shipping_threshold: 25,
					flat_time: 1,
					flat_max_time: 3,
				},
			} )
		);
	} );

	test( 'sets free_shipping_threshold to null when offer_free_shipping is turned off, for flat markets', async () => {
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.FLAT,
				shipping_time: 'flat',
			},
		} );
		mockSubmittedValues = {
			country: 'US',
			countries: [ 'US' ],
			flat_shipping_rate: 5,
			offer_free_shipping: false,
			free_shipping_threshold: 25,
			flat_shipping_min_time: 1,
			flat_shipping_max_time: 3,
		};
		const user = userEvent.setup();

		render( <MarketForm onSubmit={ () => {} } /> );

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( createMarket ).toHaveBeenCalledWith(
			expect.objectContaining( {
				shipping: expect.objectContaining( {
					free_shipping_threshold: null,
				} ),
			} )
		);
	} );

	test( 'nests only shipping times, with no rate or threshold, for automatic markets', async () => {
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.AUTOMATIC,
				shipping_time: 'flat',
			},
		} );
		mockSubmittedValues = {
			country: 'US',
			countries: [ 'US' ],
			flat_shipping_min_time: 2,
			flat_shipping_max_time: 4,
		};
		const user = userEvent.setup();

		render( <MarketForm onSubmit={ () => {} } /> );

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( createMarket ).toHaveBeenCalledWith(
			expect.objectContaining( {
				shipping: { flat_time: 2, flat_max_time: 4 },
			} )
		);
	} );

	test( 'omits the shipping key entirely for manual markets', async () => {
		const user = userEvent.setup();

		render( <MarketForm onSubmit={ () => {} } /> );

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		const [ payload ] = createMarket.mock.calls[ 0 ];
		expect( payload ).not.toHaveProperty( 'shipping' );
	} );

	test( 'updates an existing non-primary market without merging countries into the payload', async () => {
		mockSubmittedValues = {
			country: 'FR',
			countries: [ 'FR' ],
		};
		const user = userEvent.setup();

		render(
			<MarketForm
				initialMarket={ { id: 'fr', country: 'FR' } }
				onSubmit={ () => {} }
			/>
		);

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( createMarket ).not.toHaveBeenCalled();
		expect( updateMarket ).toHaveBeenCalledWith(
			'fr',
			expect.objectContaining( { country: 'FR' } )
		);
		const [ , payload ] = updateMarket.mock.calls[ 0 ];
		expect( payload ).not.toHaveProperty( 'countries' );
	} );

	test( 'includes countries back into the payload when updating the primary market', async () => {
		mockSubmittedValues = {
			country: null,
			countries: [ 'US', 'CA' ],
		};
		const user = userEvent.setup();

		render(
			<MarketForm
				initialMarket={ {
					id: PRIMARY_MARKET_ID,
					countries: [ 'US', 'CA' ],
				} }
				onSubmit={ () => {} }
			/>
		);

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( updateMarket ).toHaveBeenCalledWith(
			PRIMARY_MARKET_ID,
			expect.objectContaining( { countries: [ 'US', 'CA' ] } )
		);
	} );

	test( 'shows a snackbar naming the country when it is folded into Primary', async () => {
		const user = userEvent.setup();
		const onSubmit = jest.fn();

		createMarket.mockResolvedValue( { merged_into_primary: true } );

		render( <MarketForm onSubmit={ onSubmit } /> );

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( createNotice ).toHaveBeenCalledWith(
			'success',
			'United States (US) was added to the Primary market, as its configuration matched the existing Primary market settings',
			{ type: 'snackbar', isDismissible: true }
		);
		expect( onSubmit ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'shows no snackbar when the market is created in its own right', async () => {
		const user = userEvent.setup();

		createMarket.mockResolvedValue( { id: 'us', country: 'US' } );

		render( <MarketForm onSubmit={ jest.fn() } /> );

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( createNotice ).not.toHaveBeenCalled();
	} );

	test( 'shows no snackbar when editing an existing market', async () => {
		const user = userEvent.setup();

		render(
			<MarketForm
				initialMarket={ { id: 'gb', country: 'GB' } }
				onSubmit={ jest.fn() }
			/>
		);

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( createMarket ).not.toHaveBeenCalled();
		expect( createNotice ).not.toHaveBeenCalled();
	} );

	test( 'calls onSubmit without waiting for syncSettings to finish', async () => {
		let resolveSync;
		syncSettings.mockReturnValue(
			new Promise( ( resolve ) => {
				resolveSync = resolve;
			} )
		);
		const user = userEvent.setup();
		const onSubmit = jest.fn();

		render( <MarketForm onSubmit={ onSubmit } /> );

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		await waitFor( () => {
			expect( syncSettings ).toHaveBeenCalledTimes( 1 );
		} );
		expect( onSubmit ).toHaveBeenCalledTimes( 1 );

		// Lets the shared sync queue move on for the following tests.
		resolveSync();
	} );

	test( 'still calls onSubmit and shows an error notice when syncSettings fails', async () => {
		syncSettings.mockRejectedValue( new Error( 'sync failed' ) );
		const user = userEvent.setup();
		const onSubmit = jest.fn();

		render( <MarketForm onSubmit={ onSubmit } /> );

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( onSubmit ).toHaveBeenCalledTimes( 1 );
		expect( invalidateResolution ).toHaveBeenCalledWith(
			'getTargetAudience',
			[]
		);
		await waitFor( () => {
			expect( handleApiError ).toHaveBeenCalledTimes( 1 );
		} );
	} );

	test( 'does not sync or call onSubmit when the save fails', async () => {
		createMarket.mockRejectedValue( new Error( 'save failed' ) );
		const user = userEvent.setup();
		const onSubmit = jest.fn();

		render( <MarketForm onSubmit={ onSubmit } /> );

		await user.click( screen.getByRole( 'button', { name: 'Submit' } ) );

		expect( syncSettings ).not.toHaveBeenCalled();
		expect( invalidateResolution ).not.toHaveBeenCalled();
		expect( onSubmit ).not.toHaveBeenCalled();
	} );
} );

describe( 'MarketForm initial values', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		useAppDispatch.mockReturnValue( {
			createMarket: jest.fn().mockResolvedValue(),
			updateMarket: jest.fn().mockResolvedValue(),
			syncSettings: jest.fn().mockResolvedValue(),
			invalidateResolution: jest.fn(),
		} );
	} );

	test( 'seeds rate, threshold, and time fields from initialMarket.shipping for flat markets', () => {
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.FLAT,
				shipping_time: 'flat',
			},
		} );

		render(
			<MarketForm
				initialMarket={ {
					id: 'fr',
					country: 'FR',
					shipping: {
						flat_rate: 8,
						free_shipping_threshold: 50,
						flat_time: 5,
						flat_max_time: 7,
					},
				} }
				onSubmit={ () => {} }
			/>
		);

		const { initialValues } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		expect( initialValues.flat_shipping_rate ).toBe( 8 );
		expect( initialValues.offer_free_shipping ).toBe( true );
		expect( initialValues.free_shipping_threshold ).toBe( 50 );
		expect( initialValues.flat_shipping_min_time ).toBe( 5 );
		expect( initialValues.flat_shipping_max_time ).toBe( 7 );
	} );

	test( 'seeds rate, threshold, and time fields from initialMarket.shipping for the primary market too', () => {
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.FLAT,
				shipping_time: 'flat',
			},
		} );

		render(
			<MarketForm
				initialMarket={ {
					id: PRIMARY_MARKET_ID,
					countries: [ 'US', 'CA' ],
					shipping: {
						flat_rate: 8,
						free_shipping_threshold: 50,
						flat_time: 5,
						flat_max_time: 7,
					},
				} }
				onSubmit={ () => {} }
			/>
		);

		const { initialValues } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		expect( initialValues.flat_shipping_rate ).toBe( 8 );
		expect( initialValues.offer_free_shipping ).toBe( true );
		expect( initialValues.free_shipping_threshold ).toBe( 50 );
		expect( initialValues.flat_shipping_min_time ).toBe( 5 );
		expect( initialValues.flat_shipping_max_time ).toBe( 7 );
	} );

	test( 'defaults offer_free_shipping to false and leaves the threshold undefined when none is set', () => {
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.FLAT,
				shipping_time: 'flat',
			},
		} );

		render(
			<MarketForm
				initialMarket={ {
					id: 'fr',
					country: 'FR',
					shipping: {
						flat_rate: 8,
						free_shipping_threshold: null,
						flat_time: 5,
						flat_max_time: 7,
					},
				} }
				onSubmit={ () => {} }
			/>
		);

		const { initialValues } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		expect( initialValues.offer_free_shipping ).toBe( false );
		expect( initialValues.free_shipping_threshold ).toBeUndefined();
	} );

	test( 'seeds only shipping-time fields, omitting rate fields, for automatic markets', () => {
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.AUTOMATIC,
				shipping_time: 'flat',
			},
		} );

		render(
			<MarketForm
				initialMarket={ {
					id: 'fr',
					country: 'FR',
					shipping: {
						flat_rate: 8,
						free_shipping_threshold: 50,
						flat_time: 5,
						flat_max_time: 7,
					},
				} }
				onSubmit={ () => {} }
			/>
		);

		const { initialValues } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		expect( initialValues.flat_shipping_min_time ).toBe( 5 );
		expect( initialValues.flat_shipping_max_time ).toBe( 7 );
		expect( initialValues ).not.toHaveProperty( 'flat_shipping_rate' );
		expect( initialValues ).not.toHaveProperty( 'offer_free_shipping' );
		expect( initialValues ).not.toHaveProperty( 'free_shipping_threshold' );
	} );

	test( 'falls back to the default min/max shipping time when the market has no stored time row', () => {
		// e.g. the store's global shipping time method is manual, so no
		// country has a time row, yet shipping_rate is flat/automatic and
		// still renders the time inputs. flat_time/flat_max_time come back
		// null from the API and must not overwrite the defaults with null.
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.FLAT,
				shipping_time: 'manual',
			},
		} );

		render(
			<MarketForm
				initialMarket={ {
					id: 'fr',
					country: 'FR',
					shipping: {
						flat_rate: 8,
						free_shipping_threshold: null,
						flat_time: null,
						flat_max_time: null,
					},
				} }
				onSubmit={ () => {} }
			/>
		);

		const { initialValues } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		expect( initialValues.flat_shipping_min_time ).toBe( 1 );
		expect( initialValues.flat_shipping_max_time ).toBe( 5 );
	} );

	test( 'falls back to defaults when initialMarket has no shipping object yet, e.g. a brand new market', () => {
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.FLAT,
				shipping_time: 'flat',
			},
		} );

		render(
			<MarketForm
				initialMarket={ { countries: [ 'US' ] } }
				onSubmit={ () => {} }
			/>
		);

		const { initialValues } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		expect( initialValues.flat_shipping_rate ).toBeNull();
		expect( initialValues.offer_free_shipping ).toBe( false );
		expect( initialValues.flat_shipping_min_time ).toBe( 1 );
		expect( initialValues.flat_shipping_max_time ).toBe( 5 );
	} );
} );

describe( 'MarketForm handleChange', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		useAppDispatch.mockReturnValue( {
			createMarket: jest.fn().mockResolvedValue(),
			updateMarket: jest.fn().mockResolvedValue(),
			syncSettings: jest.fn().mockResolvedValue(),
			invalidateResolution: jest.fn(),
		} );
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.FLAT,
				shipping_time: 'flat',
			},
		} );
	} );

	test( 'clears the free-shipping threshold and toggle when the flat rate changes to 0', () => {
		render( <MarketForm initialMarket={ {} } onSubmit={ () => {} } /> );

		const { onChange } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		onChange( { name: 'flat_shipping_rate', value: 0 } );

		expect( mockSetValue ).toHaveBeenCalledWith(
			'free_shipping_threshold',
			undefined
		);
		expect( mockSetValue ).toHaveBeenCalledWith(
			'offer_free_shipping',
			false
		);
	} );

	test( 'leaves other fields untouched when the flat rate changes to a non-zero value', () => {
		render( <MarketForm initialMarket={ {} } onSubmit={ () => {} } /> );

		const { onChange } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		onChange( { name: 'flat_shipping_rate', value: 5 } );

		expect( mockSetValue ).not.toHaveBeenCalled();
	} );

	test( 'clears the threshold when offer_free_shipping is turned off', () => {
		render( <MarketForm initialMarket={ {} } onSubmit={ () => {} } /> );

		const { onChange } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		onChange( { name: 'offer_free_shipping', value: false } );

		expect( mockSetValue ).toHaveBeenCalledWith(
			'free_shipping_threshold',
			undefined
		);
	} );

	test( 'does nothing when offer_free_shipping is turned on', () => {
		render( <MarketForm initialMarket={ {} } onSubmit={ () => {} } /> );

		const { onChange } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		onChange( { name: 'offer_free_shipping', value: true } );

		expect( mockSetValue ).not.toHaveBeenCalled();
	} );

	test( 'does nothing for changes to fields it does not react to', () => {
		render( <MarketForm initialMarket={ {} } onSubmit={ () => {} } /> );

		const { onChange } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];
		onChange( { name: 'flat_shipping_min_time', value: 3 } );

		expect( mockSetValue ).not.toHaveBeenCalled();
	} );
} );

describe( 'MarketForm validation', () => {
	const languages = [
		{
			code: 'pt-pt',
			label: 'Portuguese (Portugal)',
			supported: true,
			content_language: 'pt',
		},
		{
			code: 'bg',
			label: 'Bulgarian',
			supported: false,
			content_language: null,
		},
	];
	const values = {
		country: 'PT',
		shipping_rate: SHIPPING_RATE_METHOD.MANUAL,
		currency: [ 'EUR' ],
	};

	beforeEach( () => {
		jest.clearAllMocks();
		global.glaData.isMultiLingualStore = true;
		useAppDispatch.mockReturnValue( {} );
		useSettings.mockReturnValue( {
			settings: {
				shipping_rate: SHIPPING_RATE_METHOD.MANUAL,
				shipping_time: 'manual',
			},
		} );
		useAvailableLanguagesCurrencies.mockReturnValue( {
			languages,
			currencies: [],
			hasFinishedResolution: true,
		} );
	} );

	afterEach( () => {
		delete global.glaData.isMultiLingualStore;
	} );

	test( 'validates languages against the Merchant Center support reported by the back end', () => {
		render( <MarketForm initialMarket={ {} } onSubmit={ () => {} } /> );

		const { validate } = mockAdaptiveForm.mock.calls[ 0 ][ 0 ];

		expect(
			validate( { ...values, language: [ 'pt-pt' ] } ).language
		).toBeUndefined();
		expect( validate( { ...values, language: [ 'bg' ] } ).language ).toBe(
			'The following languages are not supported by Google Merchant Center: Bulgarian'
		);
	} );

	test( 'waits for the languages to resolve before rendering the form in a multilingual store', () => {
		useAvailableLanguagesCurrencies.mockReturnValue( {
			languages: null,
			currencies: null,
			hasFinishedResolution: false,
		} );

		render( <MarketForm initialMarket={ {} } onSubmit={ () => {} } /> );

		expect( mockAdaptiveForm ).not.toHaveBeenCalled();
	} );
} );
