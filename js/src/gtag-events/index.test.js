/**
 * Internal dependencies
 */
import './index';

/**
 * Loads the gtag-events entry point against catalog Add to Cart button markup and
 * checks the quantity each button click sends with the add_to_cart event.
 */
describe( 'Catalog add to cart click tracking', () => {
	const PRODUCT_IDS = {
		'classic loop': 1234,
		'Product Button block': 5678,
	};

	// The classic loop button carries the quantity it adds in `data-quantity`.
	// The Product Button block has no such attribute; it adds the `quantityToAdd`
	// from its Interactivity API context on the wrapper.
	const renderButtons = ( {
		loopQuantity,
		blockQuantity,
		blockContext,
	} = {} ) => {
		const quantityAttribute =
			loopQuantity === undefined
				? ''
				: `data-quantity="${ loopQuantity }"`;
		const blockQuantityAttribute =
			blockQuantity === undefined
				? ''
				: `data-quantity="${ blockQuantity }"`;
		const contextAttribute =
			blockContext === undefined
				? ''
				: `data-wp-context='${ blockContext }'`;

		document.body.innerHTML = `
			<a class="button add_to_cart_button product_type_simple"
				data-product_id="${ PRODUCT_IDS[ 'classic loop' ] }" ${ quantityAttribute }>Add to cart</a>
			<div data-block-name="woocommerce/product-button"
				data-wp-interactive="woocommerce/product-button" ${ contextAttribute }>
				<button class="wp-block-button__link wc-block-components-product-button__button add_to_cart_button product_type_simple"
					data-product_id="${ PRODUCT_IDS[ 'Product Button block' ] }" ${ blockQuantityAttribute }>Add to cart</button>
			</div>
		`;

		// The entry point attaches its click listeners once the DOM is ready.
		window.dispatchEvent( new window.Event( 'DOMContentLoaded' ) );
	};

	const clickButton = ( productId ) => {
		document
			.querySelector( `[data-product_id="${ productId }"]` )
			.dispatchEvent(
				new window.MouseEvent( 'click', { bubbles: true } )
			);
	};

	beforeEach( () => {
		window.gtag = jest.fn();
		window.glaGtagData = {
			products: {},
			ads_conversion_configured: true,
		};
	} );

	// Each row is a quantity the click handler must report: the one the button
	// adds, or 1 when the markup doesn't hold a positive number.
	test.each( [
		[ 3, 'classic loop', 'data-quantity "3"', { loopQuantity: '3' } ],
		[
			3,
			'Product Button block',
			'quantityToAdd 3 in its context',
			{ blockContext: '{"quantityToAdd":3,"tempQuantity":0}' },
		],
		[
			4,
			'Product Button block',
			'both data-quantity "4" and quantityToAdd 2',
			{ blockQuantity: '4', blockContext: '{"quantityToAdd":2}' },
		],
		[ 2, 'classic loop', 'data-quantity "2.5"', { loopQuantity: '2.5' } ],
		[
			2,
			'Product Button block',
			'quantityToAdd 2.5 in its context',
			{ blockContext: '{"quantityToAdd":2.5}' },
		],
		[ 1, 'classic loop', 'data-quantity "0"', { loopQuantity: '0' } ],
		[ 1, 'classic loop', 'data-quantity "-2"', { loopQuantity: '-2' } ],
		[ 1, 'Product Button block', 'no context', {} ],
		[
			1,
			'Product Button block',
			'an unreadable context',
			{ blockContext: '{' },
		],
		[
			1,
			'Product Button block',
			'a context without quantityToAdd',
			{ blockContext: '{"tempQuantity":0}' },
		],
		[
			1,
			'Product Button block',
			'quantityToAdd 0 in its context',
			{ blockContext: '{"quantityToAdd":0}' },
		],
	] )(
		'Sends a quantity of %d for a %s button with %s',
		( quantity, button, _condition, markup ) => {
			const productId = PRODUCT_IDS[ button ];
			renderButtons( markup );

			clickButton( productId );

			expect( window.gtag ).toHaveBeenCalledTimes( 1 );
			expect( window.gtag.mock.calls[ 0 ][ 2 ].items[ 0 ] ).toMatchObject(
				{ id: `gla_${ productId }`, quantity }
			);
		}
	);
} );
