/**
 * External dependencies
 */
import '@testing-library/jest-dom';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import AdaptiveForm from '~/components/adaptive-form';
import { SHIPPING_RATE_METHOD } from '~/constants';
import useSettings from '~/hooks/useSettings';
import useMCSetup from '~/hooks/useMCSetup';
import { recordGlaEvent } from '~/utils/tracks';
import ShippingRateMethodSection from './shipping-rate-method-section';

jest.mock( '~/hooks/useSettings' );
jest.mock( '~/hooks/useMCSetup' );
jest.mock( '~/utils/tracks', () => ( {
	...jest.requireActual( '~/utils/tracks' ),
	recordGlaEvent: jest.fn(),
} ) );

const AUTOMATIC_LABEL =
	'Automatically sync my store’s shipping settings to Google.';
const MANUAL_LABEL =
	'My shipping settings are complex. I will enter my shipping rates and times manually in Google Merchant Center.';
const WARNING = /No shipping rates that can be synced were found/;

/**
 * Renders the section in a real form, the way the Settings page does.
 *
 * @param {Object} options
 * @param {string} options.shippingRate The saved shipping rate method.
 * @param {number} [options.shippingRatesCount] The number of shipping rates the sync can read from the store.
 * @return {{ queryWarning: () => HTMLElement | null }} A query for the warning inside the section.
 */
function renderSection( { shippingRate, shippingRatesCount } ) {
	useSettings.mockReturnValue( {
		settings: {
			shipping_rate: shippingRate,
			shipping_rates_count: shippingRatesCount,
		},
	} );

	const { container } = render(
		<AdaptiveForm initialValues={ { shipping_rate: shippingRate } }>
			<ShippingRateMethodSection />
		</AdaptiveForm>
	);

	// A notice also sends its text to a screen reader region outside the
	// section, which stays in the document between tests.
	return {
		queryWarning: () => within( container ).queryByText( WARNING ),
	};
}

describe( 'ShippingRateMethodSection', () => {
	beforeEach( () => {
		jest.clearAllMocks();
		global.glaData.isMultiLingualStore = false;

		useMCSetup.mockReturnValue( {
			hasFinishedResolution: true,
			data: { status: 'complete' },
		} );
	} );

	afterEach( () => {
		delete global.glaData.isMultiLingualStore;
	} );

	it( 'warns that nothing is synced when the automatic option is selected and the store has no shipping rates to sync', () => {
		const { queryWarning } = renderSection( {
			shippingRate: SHIPPING_RATE_METHOD.AUTOMATIC,
			shippingRatesCount: 0,
		} );

		expect( queryWarning() ).toBeInTheDocument();
	} );

	it( 'links the warning to the WooCommerce shipping settings and tracks the click', async () => {
		const user = userEvent.setup();
		renderSection( {
			shippingRate: SHIPPING_RATE_METHOD.AUTOMATIC,
			shippingRatesCount: 0,
		} );

		const link = screen.getByRole( 'link', { name: /shipping zone/ } );

		expect( link ).toHaveAttribute(
			'href',
			'admin.php?page=wc-settings&tab=shipping'
		);

		await user.click( link );

		expect( recordGlaEvent ).toHaveBeenCalledWith(
			'gla_documentation_link_click',
			{
				context: 'setup-mc-shipping',
				link_id: 'shipping-zones',
				href: 'admin.php?page=wc-settings&tab=shipping',
			}
		);
	} );

	it( 'shows no warning when the store has shipping rates to sync', () => {
		const { queryWarning } = renderSection( {
			shippingRate: SHIPPING_RATE_METHOD.AUTOMATIC,
			shippingRatesCount: 1,
		} );

		expect(
			screen.getByRole( 'radio', { name: AUTOMATIC_LABEL } )
		).toBeChecked();
		expect( queryWarning() ).not.toBeInTheDocument();
	} );

	it( 'shows no warning while the number of shipping rates is not known', () => {
		const { queryWarning } = renderSection( {
			shippingRate: SHIPPING_RATE_METHOD.AUTOMATIC,
			shippingRatesCount: undefined,
		} );

		expect(
			screen.getByRole( 'radio', { name: AUTOMATIC_LABEL } )
		).toBeChecked();
		expect( queryWarning() ).not.toBeInTheDocument();
	} );

	it( 'shows the warning only while the automatic option is selected', async () => {
		const user = userEvent.setup();
		const { queryWarning } = renderSection( {
			shippingRate: SHIPPING_RATE_METHOD.MANUAL,
			shippingRatesCount: 0,
		} );

		expect( queryWarning() ).not.toBeInTheDocument();

		await user.click(
			screen.getByRole( 'radio', { name: AUTOMATIC_LABEL } )
		);

		expect( queryWarning() ).toBeInTheDocument();

		await user.click( screen.getByRole( 'radio', { name: MANUAL_LABEL } ) );

		expect( queryWarning() ).not.toBeInTheDocument();
	} );
} );
