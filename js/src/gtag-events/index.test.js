/**
 * Loads the gtag-events entry point against catalog Add to Cart button markup and
 * checks the quantity each button click sends with the add_to_cart events.
 */
describe( 'Catalog add to cart click tracking', () => {
	// The classic loop button carries the quantity it adds in `data-quantity`.
	// The Product Button block has no such attribute; it adds the `quantityToAdd`
	// from its Interactivity API context on the wrapper.
	const renderButtons = ( { loopQuantity, blockContext } = {} ) => {
		const quantityAttribute =
			loopQuantity === undefined
				? ''
				: `data-quantity="${ loopQuantity }"`;
		const contextAttribute =
			blockContext === undefined
				? ''
				: `data-wp-context='${ blockContext }'`;

		document.body.innerHTML = `
			<a class="button add_to_cart_button product_type_simple"
				data-product_id="1234" ${ quantityAttribute }>Add to cart</a>
			<div data-block-name="woocommerce/product-button"
				data-wp-interactive="woocommerce/product-button" ${ contextAttribute }>
				<button class="wp-block-button__link add_to_cart_button product_type_simple"
					data-product_id="5678">Add to cart</button>
			</div>
		`;
	};

	// Runs the entry point's DOMContentLoaded handler directly rather than
	// dispatching the event, so handlers from earlier tests' module loads
	// don't attach duplicate click listeners.
	const clickButton = ( productId ) => {
		const addEventListener = jest.spyOn( window, 'addEventListener' );
		jest.isolateModules( () => {
			require( './index' );
		} );
		const [ , onDomContentLoaded ] = addEventListener.mock.calls.find(
			( [ type ] ) => type === 'DOMContentLoaded'
		);
		addEventListener.mockRestore();
		onDomContentLoaded();

		document
			.querySelector( `[data-product_id="${ productId }"]` )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
	};

	const expectEventsToSendQuantity = ( productId, quantity ) => {
		expect( window.gtag ).toHaveBeenCalledTimes( 1 );
		expect( window.gtag.mock.calls[ 0 ][ 2 ].items[ 0 ] ).toMatchObject( {
			id: `gla_${ productId }`,
			quantity,
		} );

		const [ dataLayerEvent ] = window.dataLayer;
		expect( dataLayerEvent.ecommerce.items[ 0 ] ).toMatchObject( {
			item_id: `gla_${ productId }`,
			quantity,
		} );
		expect( dataLayerEvent.ecommerce.value ).toBeCloseTo( 10 * quantity );
	};

	beforeEach( () => {
		window.gtag = jest.fn();
		window.dataLayer = [];
		window.glaGtagData = {
			currency_minor_unit: 2,
			currency_code: 'USD',
			products: {
				1234: { name: 'Loop product', price: 10 },
				5678: { name: 'Block product', price: 10 },
			},
			tag_manager_connected: true,
			ads_conversion_configured: true,
			developer_id: 'dOGY3NW',
		};
	} );

	afterEach( () => {
		document.body.innerHTML = '';
	} );

	test.each( [
		[ 'classic loop', 1234, { loopQuantity: '3' } ],
		[
			'Product Button block',
			5678,
			{ blockContext: '{"quantityToAdd":3,"tempQuantity":0}' },
		],
	] )(
		'Sends the quantity the %s button adds with both add_to_cart events',
		( _button, productId, markup ) => {
			renderButtons( markup );

			clickButton( productId );

			expectEventsToSendQuantity( productId, 3 );
		}
	);

	test.each( [
		[ 'classic loop', 'a quantity of 0', 1234, { loopQuantity: '0' } ],
		[ 'classic loop', 'a negative quantity', 1234, { loopQuantity: '-2' } ],
		[
			'classic loop',
			'a non-numeric quantity',
			1234,
			{ loopQuantity: 'x' },
		],
		[ 'Product Button block', 'no context', 5678, {} ],
		[
			'Product Button block',
			'an unreadable context',
			5678,
			{ blockContext: '{' },
		],
		[
			'Product Button block',
			'a context without quantityToAdd',
			5678,
			{ blockContext: '{"tempQuantity":0}' },
		],
		[
			'Product Button block',
			'a quantityToAdd of 0',
			5678,
			{ blockContext: '{"quantityToAdd":0}' },
		],
	] )(
		'Sends a quantity of 1 for a %s button with %s',
		( _button, _case, productId, markup ) => {
			renderButtons( markup );

			clickButton( productId );

			expectEventsToSendQuantity( productId, 1 );
		}
	);
} );
