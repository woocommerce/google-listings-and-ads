/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import {
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import ShippingRateSettings from './shipping-rate-settings';
import useMCSetup from '~/hooks/useMCSetup';

// The settings come from the real data store here, so that a new read of
// them reaches the page. Only the requests are mocked.
jest.mock( '@wordpress/api-fetch', () => {
	const impl = jest.fn().mockName( '@wordpress/api-fetch' );
	impl.use = jest.fn().mockName( 'apiFetch.use' );
	return impl;
} );
jest.mock( '~/hooks/useMCSetup' );

const SETTINGS_PATH = '/wc/gla/mc/settings';
const WARNING = /No shipping rates that can be synced were found/;

const settingsRequests = () =>
	apiFetch.mock.calls.filter( ( [ { path } ] ) => path === SETTINGS_PATH );

describe( 'ShippingRateSettings, when the store has no shipping rates to sync', () => {
	beforeEach( () => {
		global.glaData.isMultiLingualStore = false;
		useMCSetup.mockReturnValue( {
			hasFinishedResolution: true,
			data: { status: 'complete' },
		} );
	} );

	afterEach( () => {
		delete global.glaData.isMultiLingualStore;
	} );

	it( 'reads the settings again when the window gets focus, until the store has a shipping rate', async () => {
		let shippingRatesCount = 0;
		apiFetch.mockImplementation( ( { path } ) =>
			Promise.resolve(
				path === SETTINGS_PATH
					? {
							shipping_rate: 'automatic',
							shipping_rates_count: shippingRatesCount,
						}
					: {}
			)
		);

		const { container } = render( <ShippingRateSettings /> );

		// A notice also sends its text to a screen reader region outside the container.
		expect(
			await within( container ).findByText( WARNING )
		).toBeInTheDocument();
		expect( settingsRequests() ).toHaveLength( 1 );

		// The merchant adds a country to a shipping zone in another tab and comes back.
		shippingRatesCount = 1;
		fireEvent.focus( window );

		await waitFor( () =>
			expect( within( container ).queryByText( WARNING ) ).toBeNull()
		);
		expect(
			screen.getByRole( 'radio', { name: /Automatically sync/ } )
		).toBeChecked();
		expect( settingsRequests() ).toHaveLength( 2 );

		// With a shipping rate to sync, a focus reads nothing.
		fireEvent.focus( window );
		await Promise.resolve();

		expect( settingsRequests() ).toHaveLength( 2 );
	} );
} );
