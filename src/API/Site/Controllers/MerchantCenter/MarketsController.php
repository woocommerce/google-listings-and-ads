<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\MerchantCenter;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\BaseController;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\CountryCodeTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\API\TransportMethods;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidValue;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelperAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\Interfaces\ISO3166AwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\RESTServer;
use WP_REST_Request as Request;
use WP_REST_Response as Response;

defined( 'ABSPATH' ) || exit;

/**
 * Class MarketsController
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\MerchantCenter
 */
class MarketsController extends BaseController implements GoogleHelperAwareInterface, ISO3166AwareInterface {

	use CountryCodeTrait;

	/**
	 * @var MarketService
	 */
	protected MarketService $market_service;

	/**
	 * MarketsController constructor.
	 *
	 * @param RESTServer    $server
	 * @param MarketService $market_service
	 */
	public function __construct( RESTServer $server, MarketService $market_service ) {
		parent::__construct( $server );
		$this->market_service = $market_service;
	}

	/**
	 * Register rest routes with WordPress.
	 */
	public function register_routes(): void {
		$this->register_route(
			'mc/markets',
			[
				[
					'methods'             => TransportMethods::READABLE,
					'callback'            => $this->get_read_markets_callback(),
					'permission_callback' => $this->get_permission_callback(),
				],
				[
					'methods'             => TransportMethods::CREATABLE,
					'callback'            => $this->get_create_market_callback(),
					'permission_callback' => $this->get_permission_callback(),
					'args'                => $this->get_create_market_args(),
				],
				'schema' => $this->get_api_response_schema_callback(),
			]
		);

		// Registered before the id route below, whose pattern also matches this literal path.
		$this->register_route(
			'mc/markets/languages-currencies',
			[
				[
					'methods'             => TransportMethods::READABLE,
					'callback'            => $this->get_languages_currencies_callback(),
					'permission_callback' => $this->get_permission_callback(),
				],
				'schema' => $this->get_languages_currencies_schema_callback(),
			]
		);

		$this->register_route(
			'mc/markets/(?P<id>[a-z0-9-]+)',
			[
				[
					'methods'             => TransportMethods::READABLE,
					'callback'            => $this->get_read_market_callback(),
					'permission_callback' => $this->get_permission_callback(),
				],
				[
					'methods'             => TransportMethods::EDITABLE,
					'callback'            => $this->get_update_market_callback(),
					'permission_callback' => $this->get_permission_callback(),
					'args'                => $this->get_schema_properties(),
				],
				[
					'methods'             => TransportMethods::DELETABLE,
					'callback'            => $this->get_delete_market_callback(),
					'permission_callback' => $this->get_permission_callback(),
				],
				'schema' => $this->get_api_response_schema_callback(),
			]
		);
	}

	/**
	 * Get the callback for reading all markets.
	 *
	 * @return callable
	 */
	protected function get_read_markets_callback(): callable {
		return function ( Request $request ) {
			$markets = [];
			foreach ( $this->market_service->get_markets() as $id => $market ) {
				$market['id'] = $id;
				$response     = $this->prepare_item_for_response( $market, $request );
				$markets[]    = $this->prepare_response_for_collection( $response );
			}
			return $markets;
		};
	}

	/**
	 * Get the callback for reading a single market.
	 *
	 * @return callable
	 */
	protected function get_read_market_callback(): callable {
		return function ( Request $request ) {
			$id     = $request->get_param( 'id' );
			$market = $this->market_service->get_market( $id );

			if ( null === $market ) {
				return new Response(
					[
						'message' => __( 'Market not found.', 'google-listings-and-ads' ),
						'id'      => $id,
					],
					404
				);
			}

			$market['id'] = $id;

			return $this->prepare_item_for_response( $market, $request );
		};
	}

	/**
	 * Get the callback for the languages-currencies endpoint.
	 *
	 * @return callable
	 */
	protected function get_languages_currencies_callback(): callable {
		return function () {
			return new Response(
				[
					'languages'  => $this->prepare_languages( $this->market_service->get_languages() ),
					'currencies' => $this->market_service->get_currencies(),
				]
			);
		};
	}

	/**
	 * Adds Merchant Center support to each language, so the Markets UI validates languages
	 * the same way products are synced. The language code itself is left untouched: markets
	 * store the multilingual plugin's code (e.g. 'pt-pt') for product and URL matching.
	 *
	 * @param array $languages Languages from the multilingual integration.
	 *
	 * @return array<int, array{code: string, label: string, supported: bool, content_language: string|null}>
	 */
	protected function prepare_languages( array $languages ): array {
		return array_map(
			function ( $language ) {
				$content_language = GoogleHelper::find_mc_content_language( (string) ( $language['code'] ?? '' ) );

				return array_merge(
					$language,
					[
						'supported'        => null !== $content_language,
						'content_language' => $content_language,
					]
				);
			},
			$languages
		);
	}

	/**
	 * Get the callback for creating a market.
	 *
	 * @return callable
	 */
	protected function get_create_market_callback(): callable {
		return function ( Request $request ) {
			$config = [
				'country' => $request->get_param( 'country' ),
			];

			if ( null !== $request->get_param( 'language' ) ) {
				$config['language'] = $request->get_param( 'language' );
			}

			if ( null !== $request->get_param( 'currency' ) ) {
				$config['currency'] = $request->get_param( 'currency' );
			}

			if ( null !== $request->get_param( 'exchange_rate' ) ) {
				$config['exchange_rate'] = $request->get_param( 'exchange_rate' );
			}

			// Compared against the primary's and written through to the shipping tables by
			// add_market(); never stored on the market itself (mirrors the PUT path).
			$shipping = $request->get_param( 'shipping' );
			if ( is_array( $shipping ) ) {
				$config['shipping'] = $shipping;
			}

			try {
				$id = $this->market_service->generate_market_id( $config['country'] );
			} catch ( InvalidValue $e ) {
				return new Response(
					[ 'message' => __( 'Cannot create a market with a reserved ID.', 'google-listings-and-ads' ) ],
					400
				);
			}

			if ( null !== $this->market_service->get_market( $id ) ) {
				return new Response(
					[
						'message' => __( 'A market with this ID already exists.', 'google-listings-and-ads' ),
						'id'      => $id,
					],
					409
				);
			}

			try {
				$merged = $this->market_service->add_market_or_merge_into_primary(
					$id,
					$config,
					is_array( $shipping ) ? $shipping : null
				);
			} catch ( InvalidValue $e ) {
				return new Response( [ 'message' => $e->getMessage() ], 400 );
			}

			if ( $merged ) {
				// No market was created, so this returns the primary market the country joined.
				// The flag is set after the schema pass so it stays off every other market
				// response, where it would have no meaning.
				$response = $this->prepare_item_for_response( $this->market_service->get_primary_market(), $request );
				$data     = $response->get_data();

				$data['merged_into_primary'] = true;

				return new Response( $data, 200 );
			}

			$created       = $this->market_service->get_market( $id );
			$created['id'] = $id;

			$response = $this->prepare_item_for_response( $created, $request );
			$response->set_status( 201 );

			return $response;
		};
	}

	/**
	 * Get the callback for updating a market.
	 *
	 * Dispatches to MarketService::update_market() for all markets including
	 * primary. The AC mentions "POST .../primary" in the cross-cutting section,
	 * but this is treated as a typo for "PUT .../primary" — the preceding AC
	 * section documents PUT /mc/markets/primary returning 200.
	 *
	 * @return callable
	 */
	protected function get_update_market_callback(): callable {
		return function ( Request $request ) {
			$id     = $request->get_param( 'id' );
			$market = $this->market_service->get_market( $id );
			if ( null === $market ) {
				return new Response(
					[
						'message' => __( 'Market not found.', 'google-listings-and-ads' ),
						'id'      => $id,
					],
					404
				);
			}

			try {
				$updated = $this->market_service->update_market( $id, $this->extract_writable_params( $request ) );
			} catch ( InvalidValue $e ) {
				return new Response( [ 'message' => $e->getMessage() ], 400 );
			}

			$updated['id'] = $id;

			return $this->prepare_item_for_response( $updated, $request );
		};
	}

	/**
	 * Get the callback for deleting a market.
	 *
	 * @return callable
	 */
	protected function get_delete_market_callback(): callable {
		return function ( Request $request ) {
			$id = $request->get_param( 'id' );

			if ( 'primary' === $id ) {
				return new Response(
					[
						'message' => __( 'The primary market cannot be deleted.', 'google-listings-and-ads' ),
					],
					400
				);
			}

			$market = $this->market_service->get_market( $id );
			if ( null === $market ) {
				return new Response(
					[
						'message' => __( 'Market not found.', 'google-listings-and-ads' ),
						'id'      => $id,
					],
					404
				);
			}

			try {
				$this->market_service->delete_market( $id );
			} catch ( InvalidValue $e ) {
				return new Response( [ 'message' => $e->getMessage() ], 400 );
			}

			return new Response(
				[
					'deleted' => true,
					'id'      => $id,
				]
			);
		};
	}

	/**
	 * Extracts only the writable (edit-context) params that were actually
	 * supplied on the request, so omitted fields are not modified (partial update).
	 *
	 * @param Request $request
	 *
	 * @return array
	 */
	private function extract_writable_params( Request $request ): array {
		$schema = $this->get_schema_properties();
		$params = [];

		foreach ( $schema as $key => $definition ) {
			if ( ! empty( $definition['readonly'] ) ) {
				continue;
			}

			if ( ! in_array( 'edit', $definition['context'] ?? [], true ) ) {
				continue;
			}

			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$params[ $key ] = $value;
			}
		}

		return $params;
	}

	/**
	 * Get the required args schema for the POST create endpoint.
	 *
	 * @return array
	 */
	protected function get_create_market_args(): array {
		$schema = $this->get_schema_properties();

		return [
			'country'  => array_merge( $schema['country'], [ 'required' => true ] ),
			// Compared against the primary market's and written through to the shipping tables;
			// not persisted on the market itself (rates/times live in their own tables).
			'shipping' => $schema['shipping'],
		];
	}

	/**
	 * Get the schema callback for the languages-currencies endpoint.
	 *
	 * @return callable
	 */
	protected function get_languages_currencies_schema_callback(): callable {
		return function () {
			return [
				'$schema'    => 'http://json-schema.org/draft-04/schema#',
				'title'      => 'languages-currencies',
				'type'       => 'object',
				'properties' => [
					'languages'  => [
						'type'  => 'array',
						'items' => [
							'type'       => 'object',
							'properties' => [
								'code'             => [ 'type' => 'string' ],
								'label'            => [ 'type' => 'string' ],
								'supported'        => [
									'description' => __( 'Whether Google Merchant Center supports the language.', 'google-listings-and-ads' ),
									'type'        => 'boolean',
								],
								'content_language' => [
									'description' => __( 'Merchant Center content language the code resolves to, or null when unsupported.', 'google-listings-and-ads' ),
									'type'        => [ 'string', 'null' ],
								],
							],
						],
					],
					'currencies' => [
						'type'  => 'array',
						'items' => [
							'type'       => 'object',
							'properties' => [
								'code'      => [ 'type' => 'string' ],
								'symbol'    => [ 'type' => 'string' ],
								'languages' => [
									'description' => __( 'Active language codes the currency is enabled for.', 'google-listings-and-ads' ),
									'type'        => 'array',
									'items'       => [ 'type' => 'string' ],
								],
							],
						],
					],
				],
			];
		};
	}

	/**
	 * Get the item schema properties for the controller.
	 *
	 * The AC uses "country" (singular) for the primary target country field.
	 * The PR test plan and FE expect "countries" (plural) for the array of
	 * country codes — this is the semantically correct name for an array.
	 *
	 * @return array
	 */
	protected function get_schema_properties(): array {
		return [
			'id'            => [
				'type'              => 'string',
				'description'       => __( 'Unique market identifier.', 'google-listings-and-ads' ),
				'context'           => [ 'view' ],
				'readonly'          => true,
				'validate_callback' => 'rest_validate_request_arg',
			],
			'label'         => [
				'type'              => 'string',
				'description'       => __( 'Human-readable market label.', 'google-listings-and-ads' ),
				'context'           => [ 'view' ],
				'readonly'          => true,
				'validate_callback' => 'rest_validate_request_arg',
			],
			'countries'     => [
				'type'              => 'array',
				'description'       => __( 'Array of country codes in ISO 3166-1 alpha-2 format.', 'google-listings-and-ads' ),
				'context'           => [ 'view', 'edit' ],
				'items'             => [ 'type' => 'string' ],
				'sanitize_callback' => $this->get_country_code_sanitize_callback(),
				// Rejects countries Google Merchant Center does not support, so a stored unsupported
				// country cannot be saved back to the primary market.
				'validate_callback' => $this->get_supported_country_code_validate_callback(),
			],
			'country'       => [
				'type'              => 'string',
				'description'       => __( 'Primary country code in ISO 3166-1 alpha-2 format. Null for the primary market.', 'google-listings-and-ads' ),
				'context'           => [ 'view', 'edit' ],
				// The market id is derived from this and the shipping tables store it in a
				// two-character column, so anything else is persisted before the row insert
				// rejects it, and a value that sanitises to an empty id is unaddressable.
				'pattern'           => '^[A-Z]{2}$',
				'validate_callback' => $this->get_supported_country_code_validate_callback(),
			],
			'language'      => [
				'type'              => 'array',
				'description'       => __( 'Language codes in ISO 639-1 format.', 'google-listings-and-ads' ),
				'context'           => [ 'view', 'edit' ],
				'items'             => [ 'type' => 'string' ],
				'validate_callback' => 'rest_validate_request_arg',
			],
			'currency'      => [
				'type'              => 'array',
				'description'       => __( 'Currency codes in ISO 4217 format.', 'google-listings-and-ads' ),
				'context'           => [ 'view', 'edit' ],
				'items'             => [ 'type' => 'string' ],
				'validate_callback' => 'rest_validate_request_arg',
			],
			'exchange_rate' => [
				'type'              => 'number',
				'description'       => __( 'Fixed exchange rate applied to store prices for this market: units of market currency per unit of store currency. Lets a secondary market use a currency the site cannot otherwise produce. Ignored for the primary market.', 'google-listings-and-ads' ),
				'context'           => [ 'view', 'edit' ],
				'validate_callback' => 'rest_validate_request_arg',
			],
			'shipping_rate' => [
				'type'              => 'string',
				'description'       => __( 'Shipping rate configuration type.', 'google-listings-and-ads' ),
				'context'           => [ 'view', 'edit' ],
				'enum'              => [ 'automatic', 'flat', 'manual' ],
				'validate_callback' => 'rest_validate_request_arg',
			],
			'shipping_time' => [
				'type'              => 'string',
				'description'       => __( 'Shipping time configuration type.', 'google-listings-and-ads' ),
				'context'           => [ 'view', 'edit' ],
				'enum'              => [ 'flat', 'manual' ],
				'validate_callback' => 'rest_validate_request_arg',
			],
			'shipping'      => [
				'type'              => 'object',
				'description'       => __( 'Shipping configuration for this market: the global method types, and the flat values stored for the market\'s country. The flat values are reported whatever the types say, since rows are kept across mode switches.', 'google-listings-and-ads' ),
				'context'           => [ 'view', 'edit' ],
				'properties'        => [
					'rate_type'               => [
						'type'    => [ 'string', 'null' ],
						'context' => [ 'view' ],
					],
					'time_type'               => [
						'type'    => [ 'string', 'null' ],
						'context' => [ 'view' ],
					],
					'flat_rate'               => [
						'type'    => [ 'number', 'null' ],
						'context' => [ 'view', 'edit' ],
						'minimum' => 0,
					],
					'free_shipping_threshold' => [
						'type'    => [ 'number', 'null' ],
						'context' => [ 'view', 'edit' ],
						'minimum' => 0,
					],
					'flat_time'               => [
						'type'    => [ 'integer', 'null' ],
						'context' => [ 'view', 'edit' ],
						'minimum' => 0,
					],
					'flat_max_time'           => [
						'type'    => [ 'integer', 'null' ],
						'context' => [ 'view', 'edit' ],
						'minimum' => 0,
					],
					'currency'                => [
						'type'    => [ 'string', 'null' ],
						'context' => [ 'view' ],
					],
				],
				'validate_callback' => 'rest_validate_request_arg',
			],
		];
	}

	/**
	 * Get the item schema name for the controller.
	 *
	 * @return string
	 */
	protected function get_schema_title(): string {
		return 'market';
	}
}
