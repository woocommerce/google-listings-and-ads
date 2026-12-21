<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Product;

use Automattic\WooCommerce\Abilities\ExtensibleAbilities;
use Automattic\WooCommerce\Enums\ExtensibleAbilitiesResource;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Table\MerchantIssueTable;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Registerable;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AvailabilityDate;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\GTIN;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\MPN;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\WithValueOptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\CoreMpnUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Value\ChannelVisibility;
use Automattic\WooCommerce\GoogleListingsAndAds\Value\MCStatus;
use Automattic\WooCommerce\GoogleListingsAndAds\Value\SyncStatus;
use DateTimeZone;
use WC_DateTime;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class ProductAbilityFields
 *
 * Adds the Google data of a product to WooCommerce's product abilities: fields under
 * `extensions.google`, and query filters under `filters.extensions.google`.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Product
 *
 * @since x.x.x
 */
class ProductAbilityFields implements Service, Registerable {

	use PluginHelper;

	public const ABILITY_NAMESPACE = 'google';

	/**
	 * Maximum lengths that WCProductAdapter::loadValidatorMetadata allows, keyed by attribute ID.
	 */
	protected const MAX_LENGTHS = [
		'size'     => 100,
		'color'    => 100,
		'material' => 200,
		'pattern'  => 100,
	];

	/**
	 * Meta keys of the WooCommerce product fields that replace a Google attribute, keyed by attribute ID.
	 */
	protected const CORE_META_KEYS = [
		'gtin' => '_global_unique_id',
		'mpn'  => '_mpn',
	];

	/**
	 * @var AttributeManager
	 */
	protected $attribute_manager;

	/**
	 * @var ProductHelper
	 */
	protected $product_helper;

	/**
	 * @var ProductMetaHandler
	 */
	protected $meta_handler;

	/**
	 * @var MerchantIssueTable
	 */
	protected $issue_table;

	/**
	 * @var bool|null
	 */
	protected $issue_table_exists;

	/**
	 * ProductAbilityFields constructor.
	 *
	 * @param AttributeManager   $attribute_manager
	 * @param ProductHelper      $product_helper
	 * @param ProductMetaHandler $meta_handler
	 * @param MerchantIssueTable $issue_table
	 */
	public function __construct(
		AttributeManager $attribute_manager,
		ProductHelper $product_helper,
		ProductMetaHandler $meta_handler,
		MerchantIssueTable $issue_table
	) {
		$this->attribute_manager = $attribute_manager;
		$this->product_helper    = $product_helper;
		$this->meta_handler      = $meta_handler;
		$this->issue_table       = $issue_table;
	}

	/**
	 * Register a service.
	 */
	public function register(): void {
		// compatibility-code "WC < 11.5" -- The callbacks use the 11.5 signatures. The API is experimental until 11.6.
		if ( version_compare( WC_VERSION, '11.5.0-dev', '<' ) ) {
			return;
		}

		add_action(
			'woocommerce_extensible_abilities_init',
			function () {
				$this->register_with_abilities();
			}
		);
	}

	/**
	 * Register the fields, the query filters and the prime callback.
	 */
	protected function register_with_abilities(): void {
		$common = [
			'resource'  => ExtensibleAbilitiesResource::PRODUCT,
			'namespace' => self::ABILITY_NAMESPACE,
		];

		foreach ( $this->get_fields() as $field ) {
			ExtensibleAbilities::register_field( $common + $field );
		}
		foreach ( $this->get_filters() as $filter ) {
			ExtensibleAbilities::register_query_filter( $common + $filter );
		}
		ExtensibleAbilities::register_prime(
			$common + [
				'callback' => [ $this, 'get_merchant_issues' ],
			]
		);
	}

	/**
	 * Load the Merchant Center issues of a list of products in one query.
	 *
	 * @param WC_Product[] $products The products.
	 *
	 * @return array[][] Lists of issues, keyed by product ID.
	 */
	public function get_merchant_issues( array $products ): array {
		if ( ! $this->issue_table_exists() ) {
			return [];
		}

		return $this->issue_table->get_product_issues(
			array_map(
				function ( WC_Product $product ): int {
					return $product->get_id();
				},
				$products
			)
		);
	}

	/**
	 * The fields of a product: its Google attributes, then its sync data.
	 *
	 * @return array[] Arguments for ExtensibleAbilities::register_field(), without the resource and the namespace.
	 */
	public function get_fields(): array {
		$fields = [];
		foreach ( AttributeManager::get_available_attribute_types() as $attribute_type ) {
			$fields[] = $this->get_attribute_field( $attribute_type );
		}

		$product_types = ProductSyncer::get_supported_product_types();

		$fields[] = [
			'field'               => 'visibility',
			'object_types'        => [ 'include' => $product_types ],
			'output_schema'       => [
				'type'        => 'string',
				'enum'        => ChannelVisibility::ALLOWED_VALUES,
				'title'       => __( 'Google visibility', 'google-listings-and-ads' ),
				'description' => __( 'Whether the product syncs to Google. A variation reports the value of its parent.', 'google-listings-and-ads' ),
			],
			'get_callback'        => function ( WC_Product $product ): string {
				return $this->product_helper->get_channel_visibility( $product ) ?: ChannelVisibility::SYNC_AND_SHOW;
			},
			'input_schema'        => [
				'description' => __( 'Whether the product syncs to Google. A variation follows its parent, so write it on the parent. A null value resets it to sync-and-show.', 'google-listings-and-ads' ),
				'anyOf'       => [
					[
						'type' => 'string',
						'enum' => ChannelVisibility::ALLOWED_VALUES,
					],
					[ 'type' => 'null' ],
				],
			],
			'validate_callback'   => function ( WC_Product $product, ?string $value ): ?WP_Error {
				return $this->validate_visibility( $product, $value );
			},
			'stage_callback'      => function ( WC_Product $product, ?string $value ): void {
				$this->stage_visibility( $product, $value );
			},
			'after_save_callback' => function ( WC_Product $product, ?string $value ): ?WP_Error {
				$this->delete_hidden_product_issues( $product, $value );
				return null;
			},
		];
		$fields[] = [
			'field'         => 'sync_status',
			'object_types'  => [ 'include' => $product_types ],
			'output_schema' => [
				'type'        => 'string',
				'enum'        => SyncStatus::ALLOWED_VALUES,
				'title'       => __( 'Google sync status', 'google-listings-and-ads' ),
				'description' => __( 'The state of the last sync. WooCommerce schedules a sync on every product save when Merchant Center is connected. The field is left out for a product that never synced.', 'google-listings-and-ads' ),
			],
			'get_callback'  => function ( WC_Product $product ): ?string {
				return $this->product_helper->get_sync_status( $product );
			},
		];
		$fields[] = [
			'field'         => 'mc_status',
			'object_types'  => [ 'include' => $product_types ],
			'output_schema' => [
				'type'        => 'string',
				'enum'        => MCStatus::ALLOWED_VALUES,
				'title'       => __( 'Merchant Center status', 'google-listings-and-ads' ),
				'description' => __( 'The status that Google reports. A variation reports the status of its parent.', 'google-listings-and-ads' ),
			],
			'get_callback'  => function ( WC_Product $product ): ?string {
				return $this->product_helper->get_mc_status( $product );
			},
		];
		$fields[] = [
			'field'         => 'synced_at',
			'object_types'  => [ 'include' => $product_types ],
			'output_schema' => [
				'type'        => 'integer',
				'title'       => __( 'Last synced at', 'google-listings-and-ads' ),
				'description' => __( 'Unix timestamp of the last successful sync.', 'google-listings-and-ads' ),
			],
			'get_callback'  => function ( WC_Product $product ): ?int {
				return $this->meta_handler->get_synced_at( $product ) ? (int) $this->meta_handler->get_synced_at( $product ) : null;
			},
		];
		$fields[] = [
			'field'         => 'sync_errors',
			'object_types'  => [ 'include' => $product_types ],
			'output_schema' => [
				'type'        => 'array',
				'items'       => [ 'type' => 'string' ],
				'title'       => __( 'Google sync errors', 'google-listings-and-ads' ),
				'description' => __( 'Why the last sync failed. The field is left out when there are none.', 'google-listings-and-ads' ),
			],
			'get_callback'  => function ( WC_Product $product ): ?array {
				return $this->get_sync_errors( $product );
			},
		];
		$fields[] = [
			'field'         => 'merchant_issues',
			'object_types'  => [ 'include' => $product_types ],
			'output_schema' => [
				'type'        => 'array',
				'title'       => __( 'Merchant Center issues', 'google-listings-and-ads' ),
				'description' => __( 'What Google reports against the product, from the last status refresh. A variable product also reports the issues of its variations, with the ID of the variation in `product_id`. The field is left out when there are none.', 'google-listings-and-ads' ),
				'items'       => [
					'type'       => 'object',
					'properties' => [
						'product_id' => [ 'type' => 'integer' ],
						'issue'      => [ 'type' => 'string' ],
						'code'       => [ 'type' => 'string' ],
						'severity'   => [ 'type' => 'string' ],
						'action'     => [ 'type' => 'string' ],
						'action_url' => [ 'type' => 'string' ],
					],
				],
			],
			'get_callback'  => function ( WC_Product $product, ?array $primed ): ?array {
				$issues = $primed ?? $this->get_merchant_issues( [ $product ] )[ $product->get_id() ] ?? [];
				return empty( $issues ) ? null : $issues;
			},
		];

		return $fields;
	}

	/**
	 * The query filters of the products-query ability.
	 *
	 * @return array[] Arguments for ExtensibleAbilities::register_query_filter(), without the resource and the namespace.
	 */
	public function get_filters(): array {
		$attribute_names = array_map( [ $this, 'get_field_name' ], array_values( AttributeManager::get_available_attribute_ids() ) );

		return [
			[
				'filter'   => 'sync_status',
				'schema'   => [
					'type'        => 'string',
					'enum'        => SyncStatus::ALLOWED_VALUES,
					'description' => __( 'Limit results to products with this Google sync status. Add `type` to find variations. `not-synced` also finds the products that never synced.', 'google-listings-and-ads' ),
				],
				'callback' => function ( string $value ): array {
					return $this->get_meta_clause( ProductMetaHandler::KEY_SYNC_STATUS, $value, SyncStatus::NOT_SYNCED );
				},
			],
			[
				'filter'   => 'mc_status',
				'schema'   => [
					'type'        => 'string',
					'enum'        => MCStatus::ALLOWED_VALUES,
					'description' => __( 'Limit results to products with this Merchant Center status. `not_synced` also finds the products without a status.', 'google-listings-and-ads' ),
				],
				'callback' => function ( string $value ): array {
					return $this->get_meta_clause( ProductMetaHandler::KEY_MC_STATUS, $value, MCStatus::NOT_SYNCED );
				},
			],
			[
				'filter'   => 'visibility',
				'schema'   => [
					'type'        => 'string',
					'enum'        => ChannelVisibility::ALLOWED_VALUES,
					'description' => __( 'Limit results to products with this Google visibility. `sync-and-show` also finds the products without a value.', 'google-listings-and-ads' ),
				],
				'callback' => function ( string $value ): array {
					return $this->get_meta_clause( ProductMetaHandler::KEY_VISIBILITY, $value, ChannelVisibility::SYNC_AND_SHOW );
				},
			],
			[
				'filter'   => 'has_issues',
				'schema'   => [
					'type'        => 'boolean',
					'description' => __( 'Limit results to products that Merchant Center reports issues for (true) or not (false). A variable product counts when one of its variations has an issue.', 'google-listings-and-ads' ),
				],
				'callback' => function ( bool $value ): array {
					$ids = $this->issue_table_exists() ? $this->issue_table->get_product_ids_with_issues() : [];
					return [ $value ? 'include_ids' : 'exclude_ids' => $ids ];
				},
			],
			[
				'filter'   => 'missing_attributes',
				'schema'   => [
					'type'        => 'array',
					'items'       => [
						'type' => 'string',
						'enum' => $attribute_names,
					],
					'description' => __( 'Limit results to products with no value for all of these Google attributes. Add `type` to skip the product types an attribute does not apply to. Attribute mapping rules can still supply a value at sync time.', 'google-listings-and-ads' ),
				],
				'callback' => function ( array $value ): array {
					return [ 'meta_query' => array_map( [ $this, 'get_missing_clause' ], $value ) ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				},
			],
		];
	}

	/**
	 * The field of a Google attribute. The GTIN and the MPN are read-only, as in wp-admin, because WooCommerce has its
	 * own fields for them and a sync sends those first. The types match exactly, because the attribute manager refuses
	 * the variation types of other extensions.
	 *
	 * @param string $attribute_type Attribute class name.
	 *
	 * @return array
	 */
	protected function get_attribute_field( string $attribute_type ): array {
		$attribute_id = call_user_func( [ $attribute_type, 'get_id' ] );

		$field = [
			'field'         => $this->get_field_name( $attribute_id ),
			'object_types'  => [
				'include' => $this->attribute_manager->get_product_types_for_attribute( $attribute_id ),
				'exact'   => true,
			],
			'output_schema' => $this->get_attribute_output_schema( $attribute_type, $attribute_id ),
			'get_callback'  => function ( WC_Product $product ) use ( $attribute_id ) {
				return $this->get_attribute_value( $product, $attribute_id );
			},
		];

		if ( ! isset( self::CORE_META_KEYS[ $attribute_id ] ) ) {
			$field['input_schema']   = $this->get_attribute_input_schema( $attribute_type, $attribute_id );
			$field['stage_callback'] = function ( WC_Product $product, $value ) use ( $attribute_type, $attribute_id ): void {
				$this->stage_attribute( $product, $attribute_type, $attribute_id, $value );
			};
		}

		return $field;
	}

	/**
	 * The type of a Google attribute in a schema.
	 *
	 * @param string $attribute_type Attribute class name.
	 *
	 * @return string
	 */
	protected function get_attribute_schema_type( string $attribute_type ): string {
		$types = [
			'int'     => 'integer',
			'integer' => 'integer',
			'bool'    => 'boolean',
			'boolean' => 'boolean',
		];

		return $types[ call_user_func( [ $attribute_type, 'get_value_type' ] ) ] ?? 'string';
	}

	/**
	 * The schema of a Google attribute in a read. It leaves out the rules of a write, because a stored
	 * value that breaks one must stay visible for an agent to fix it.
	 *
	 * @param string $attribute_type Attribute class name.
	 * @param string $attribute_id   Attribute ID.
	 *
	 * @return array
	 */
	protected function get_attribute_output_schema( string $attribute_type, string $attribute_id ): array {
		$schema = [
			'type'  => $this->get_attribute_schema_type( $attribute_type ),
			'title' => method_exists( $attribute_type, 'get_name' ) ? call_user_func( [ $attribute_type, 'get_name' ] ) : $attribute_id,
		];

		if ( AvailabilityDate::get_id() === $attribute_id ) {
			$schema['format'] = 'date-time';
		}
		if ( GTIN::get_id() === $attribute_id ) {
			$schema['description'] = __( 'The GTIN that a sync sends to Google. Read-only: write it in `global_unique_id`.', 'google-listings-and-ads' );
		}
		if ( MPN::get_id() === $attribute_id ) {
			$schema['description'] = __( 'The MPN that a sync sends to Google. Read-only: the merchant edits it in the inventory settings of the product.', 'google-listings-and-ads' );
		}

		return $schema;
	}

	/**
	 * The schema of a Google attribute in a write. A null value deletes the attribute.
	 *
	 * @param string $attribute_type Attribute class name.
	 * @param string $attribute_id   Attribute ID.
	 *
	 * @return array
	 */
	protected function get_attribute_input_schema( string $attribute_type, string $attribute_id ): array {
		$type   = $this->get_attribute_schema_type( $attribute_type );
		$schema = [ 'type' => $type ];

		if ( is_subclass_of( $attribute_type, WithValueOptionsInterface::class ) ) {
			$schema['enum'] = array_map( 'strval', array_keys( call_user_func( [ $attribute_type, 'get_value_options' ] ) ) );
		}
		if ( isset( self::MAX_LENGTHS[ $attribute_id ] ) ) {
			$schema['maxLength'] = self::MAX_LENGTHS[ $attribute_id ];
		}
		if ( 'integer' === $type ) {
			$schema['minimum'] = 0;
		}
		$nullable = [];
		if ( AvailabilityDate::get_id() === $attribute_id ) {
			$schema['format']        = 'date-time';
			$nullable['description'] = __( 'The date a product on backorder becomes available. Without an offset, the time is UTC.', 'google-listings-and-ads' );
		}

		return $nullable + [ 'anyOf' => [ $schema, [ 'type' => 'null' ] ] ];
	}

	/**
	 * Write a Google attribute to the product in memory.
	 *
	 * @param WC_Product $product        The product.
	 * @param string     $attribute_type Attribute class name.
	 * @param string     $attribute_id   Attribute ID.
	 * @param mixed      $value          The value, or null to delete it.
	 */
	protected function stage_attribute( WC_Product $product, string $attribute_type, string $attribute_id, $value ): void {
		if ( null === $value ) {
			$this->attribute_manager->stage_delete( $product, $attribute_id );
			return;
		}

		if ( AvailabilityDate::get_id() === $attribute_id ) {
			$date = new WC_DateTime( $value, new DateTimeZone( 'UTC' ) );
			$date->setTimezone( new DateTimeZone( 'UTC' ) );
			$value = (string) $date;
		}

		$this->attribute_manager->stage_update( $product, new $attribute_type( $value ) );
	}

	/**
	 * The value of a Google attribute. As in a sync, the GTIN and the MPN of WooCommerce go before the older attributes.
	 *
	 * @see WCProductAdapter::map_gtin
	 * @see WCProductAdapter::map_mpn
	 *
	 * @param WC_Product $product      The product.
	 * @param string     $attribute_id Attribute ID.
	 *
	 * @return string|int|bool|null
	 */
	protected function get_attribute_value( WC_Product $product, string $attribute_id ) {
		$core_value = null;
		if ( GTIN::get_id() === $attribute_id ) {
			$core_value = preg_replace( '/[^0-9]/', '', (string) $product->get_global_unique_id() );
		} elseif ( MPN::get_id() === $attribute_id ) {
			$core_value = CoreMpnUtility::get_core_mpn( $product );
		}

		return $core_value ?: $this->attribute_manager->get_value( $product, $attribute_id );
	}

	/**
	 * The errors of the last sync. A variable product also holds the errors of its variations, as nested lists.
	 *
	 * @param WC_Product $product The product.
	 *
	 * @return string[]|null Null when there are none.
	 */
	protected function get_sync_errors( WC_Product $product ): ?array {
		$stored = $this->meta_handler->get_errors( $product ) ?: [];
		$errors = [];
		array_walk_recursive(
			$stored,
			function ( $error ) use ( &$errors ) {
				$errors[] = (string) $error;
			}
		);

		return empty( $errors ) ? null : array_values( array_unique( $errors ) );
	}

	/**
	 * Refuse a visibility on a variation. A variation has none of its own, so it only accepts the value it already
	 * reports, which lets a client send a read result back.
	 *
	 * @param WC_Product  $product The product.
	 * @param string|null $value   The visibility, or null to delete it.
	 *
	 * @return WP_Error|null
	 */
	protected function validate_visibility( WC_Product $product, ?string $value ): ?WP_Error {
		if ( ! $product instanceof WC_Product_Variation || ( $this->product_helper->get_channel_visibility( $product ) ?: ChannelVisibility::SYNC_AND_SHOW ) === $value ) {
			return null;
		}

		return new WP_Error(
			'visibility_on_parent',
			__( 'A variation follows the Google visibility of its parent. Write it on the parent product.', 'google-listings-and-ads' ),
			[ 'status' => 400 ]
		);
	}

	/**
	 * Write the visibility to the product in memory. A variation keeps the value of its parent.
	 *
	 * @param WC_Product  $product The product.
	 * @param string|null $value   The visibility, or null to delete it.
	 */
	protected function stage_visibility( WC_Product $product, ?string $value ): void {
		if ( $product instanceof WC_Product_Variation ) {
			return;
		}

		if ( null === $value ) {
			$this->meta_handler->stage_delete( $product, ProductMetaHandler::KEY_VISIBILITY );
			return;
		}

		$this->meta_handler->stage_update( $product, ProductMetaHandler::KEY_VISIBILITY, ChannelVisibility::cast( $value )->get() );
	}

	/**
	 * Delete the issues of a product that the call hid from Google, because Google no longer reports on it.
	 *
	 * @param WC_Product  $product The saved product.
	 * @param string|null $value   The visibility that the call sent.
	 */
	protected function delete_hidden_product_issues( WC_Product $product, ?string $value ): void {
		if ( ChannelVisibility::DONT_SYNC_AND_SHOW !== $value || ! $this->issue_table_exists() ) {
			return;
		}

		$ids = [ $product->get_id() ];
		if ( $product instanceof WC_Product_Variable ) {
			$ids = array_merge( $ids, $product->get_children() );
		}

		$this->issue_table->delete_specific_product_issues( $ids );
		$this->issue_table->delete_specific_product_issues( $ids, 'pre-sync' );
	}

	/**
	 * Whether the issues table exists. The plugin creates it on `admin_init`, so a new site can
	 * call an ability before it does. The answer is kept for the request, because the response of a write asks once per product.
	 *
	 * @return bool
	 */
	protected function issue_table_exists(): bool {
		$this->issue_table_exists = $this->issue_table_exists ?? $this->issue_table->exists();

		return $this->issue_table_exists;
	}

	/**
	 * A meta query for a value. The value that a product without the meta reports also matches a missing meta.
	 *
	 * @param string $key         Meta key, without the prefix.
	 * @param string $value       The value to match.
	 * @param string $unset_value The value that a product without the meta reports.
	 *
	 * @return array
	 */
	protected function get_meta_clause( string $key, string $value, string $unset_value ): array {
		$meta_key = $this->prefix_meta_key( $key );
		$clause   = [
			'key'   => $meta_key,
			'value' => $value,
		];
		if ( $value !== $unset_value ) {
			return [ 'meta_query' => [ $clause ] ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		}

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		return [
			'meta_query' => [
				'relation' => 'OR',
				$clause,
				[
					'key'     => $meta_key,
					'compare' => 'NOT EXISTS',
				],
			],
		];
	}

	/**
	 * A meta query for products with no value for an attribute. A GTIN and an MPN also need an empty WooCommerce field.
	 *
	 * @param string $field_name The field name of the attribute.
	 *
	 * @return array
	 */
	protected function get_missing_clause( string $field_name ): array {
		$missing = static function ( string $meta_key ): array {
			return [
				'relation' => 'OR',
				[
					'key'     => $meta_key,
					'compare' => 'NOT EXISTS',
				],
				[
					'key'   => $meta_key,
					'value' => '',
				],
			];
		};

		foreach ( AttributeManager::get_available_attribute_ids() as $attribute_id ) {
			if ( $this->get_field_name( $attribute_id ) !== $field_name ) {
				continue;
			}
			$clause = $missing( $this->prefix_meta_key( $attribute_id ) );
			if ( isset( self::CORE_META_KEYS[ $attribute_id ] ) ) {
				return [ $clause, $missing( self::CORE_META_KEYS[ $attribute_id ] ) ];
			}
			return $clause;
		}

		return [];
	}

	/**
	 * The field name of an attribute. A field name is a lowercase slug, and some attribute IDs are in camel case.
	 *
	 * @param string $attribute_id Attribute ID.
	 *
	 * @return string
	 */
	protected function get_field_name( string $attribute_id ): string {
		return strtolower( preg_replace( '/(?<!^)[A-Z]/', '_$0', $attribute_id ) );
	}
}
