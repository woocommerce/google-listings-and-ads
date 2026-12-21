<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Product;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiException;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Models\ProductInput;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiDataSourcesService;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Query\AttributeMappingRulesQuery;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\AccountReconnect;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\GoogleListingsAndAdsException;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidValue;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\ValidateInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchProductIDRequestEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchInvalidProductEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchProductEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Integration\WPML;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Value\SyncStatus;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Google\Service\ShoppingContent\Product as GoogleProduct;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Symfony\Component\Validator\Validator\ValidatorInterface;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;

defined( 'ABSPATH' ) || exit;

/**
 * Class BatchProductHelper
 *
 * Contains helper methods for batch processing products.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Product
 */
class BatchProductHelper implements Service {

	use ValidateInterface;

	/**
	 * @var ProductMetaHandler
	 */
	protected $meta_handler;

	/**
	 * @var ProductHelper
	 */
	protected $product_helper;

	/**
	 * @var ValidatorInterface
	 */
	protected $validator;

	/**
	 * @var ProductFactory
	 */
	protected $product_factory;

	/**
	 * @var AttributeMappingRulesQuery
	 */
	protected $attribute_mapping_rules_query;

	/**
	 * @var MarketService
	 */
	protected $market_service;

	/**
	 * @var WPML
	 */
	protected $wpml;

	/**
	 * Language codes already reported as replaced, used to log each code once.
	 *
	 * @var array<string, bool>
	 */
	protected $reported_replaced_languages = [];

	/**
	 * @var AttributeManager
	 */
	protected $attribute_manager;

	/**
	 * @var MapiDataSourcesService
	 */
	protected $data_sources;

	/**
	 * BatchProductHelper constructor.
	 *
	 * @param ProductMetaHandler         $meta_handler
	 * @param ProductHelper              $product_helper
	 * @param ValidatorInterface         $validator
	 * @param ProductFactory             $product_factory
	 * @param AttributeMappingRulesQuery $attribute_mapping_rules_query
	 * @param MarketService              $market_service
	 * @param WPML                       $wpml
	 * @param AttributeManager           $attribute_manager
	 * @param MapiDataSourcesService     $data_sources
	 */
	public function __construct(
		ProductMetaHandler $meta_handler,
		ProductHelper $product_helper,
		ValidatorInterface $validator,
		ProductFactory $product_factory,
		AttributeMappingRulesQuery $attribute_mapping_rules_query,
		MarketService $market_service,
		WPML $wpml,
		AttributeManager $attribute_manager,
		MapiDataSourcesService $data_sources
	) {
		$this->meta_handler                  = $meta_handler;
		$this->product_helper                = $product_helper;
		$this->validator                     = $validator;
		$this->product_factory               = $product_factory;
		$this->attribute_mapping_rules_query = $attribute_mapping_rules_query;
		$this->market_service                = $market_service;
		$this->wpml                          = $wpml;
		$this->attribute_manager             = $attribute_manager;
		$this->data_sources                  = $data_sources;
	}

	/**
	 * Filters and returns only the products already synced with Google Merchant Center.
	 *
	 * @param WC_Product[] $products
	 *
	 * @return WC_Product[] The synced products.
	 */
	public function filter_synced_products( array $products ): array {
		return array_filter( $products, [ $this->product_helper, 'is_product_synced' ] );
	}

	/**
	 * Whether a proven quantity-only save can avoid scheduling an update job.
	 *
	 * This deliberately handles only the unextended, unmapped case. It does not
	 * generate payloads, resolve data sources or change sync state during a save.
	 * The normal batch-level payload comparison remains the final authority.
	 *
	 * @since x.x.x
	 * @param WC_Product $product Product whose save changed only stock quantity.
	 * @return bool
	 */
	public function can_skip_quantity_only_update( WC_Product $product ): bool {
		try {
			return $this->is_quantity_only_update_eligible( $product );
		} catch ( \Throwable $exception ) {
			// An optimization must never turn a filter/query failure into a failed save.
			return false;
		}
	}

	/**
	 * Check the cheap prerequisites without constructing a Google payload.
	 *
	 * @param WC_Product $product Product being saved.
	 * @return bool
	 */
	private function is_quantity_only_update_eligible( WC_Product $product ): bool {
		if ( self::class !== get_class( $this ) || ProductHelper::class !== get_class( $this->product_helper )
			|| AttributeMappingRulesQuery::class !== get_class( $this->attribute_mapping_rules_query )
			|| SyncStatus::SYNCED !== $this->meta_handler->get_sync_status( $product )
			|| ! $this->product_helper->is_product_synced( $product )
			|| $this->meta_handler->get_errors( $product )
			|| $this->meta_handler->get_failed_sync_attempts( $product )
			|| $this->meta_handler->get_sync_failed_at( $product )
			|| $this->meta_handler->get_sync_queued_at( $product )
			|| $product->get_date_on_sale_from( 'edit' ) || $product->get_date_on_sale_to( 'edit' )
			|| false !== apply_filters( 'woocommerce_gla_force_product_resync', false, $product )
			|| $this->has_quantity_dependent_filters() ) {
			return false;
		}

		$hashes = $this->meta_handler->get_sync_hash( $product );
		if ( ! is_array( $hashes ) || empty( $hashes ) ) {
			return false;
		}
		foreach ( $hashes as $key => $hash ) {
			if ( ! is_string( $key ) || 1 !== substr_count( $key, '|' ) || ! is_string( $hash ) || '' === $hash ) {
				return false;
			}
		}
		foreach ( $this->product_helper->get_synced_google_product_ids( $product ) as $google_id ) {
			$identity = is_string( $google_id ) ? $this->parse_deletable_identity( $google_id ) : null;
			if ( null === $identity || ! isset( $hashes[ $identity[0] . '|' . $identity[1] ] ) ) {
				return false;
			}
		}

		$max_freshness = ProductRepository::get_resubmit_expiry_days() * DAY_IN_SECONDS;
		$freshness     = apply_filters( 'woocommerce_gla_sync_hash_freshness', $max_freshness );
		if ( ! is_int( $freshness ) || $freshness <= 0
			|| (int) $this->meta_handler->get_synced_at( $product ) <= time() - min( $freshness, $max_freshness ) ) {
			return false;
		}

		// Even non-stock mappings can invoke custom getters. Unknown results
		// (including a failed query) retain the normal queue path.
		return ! $this->attribute_mapping_rules_query->has_rules();
	}

	/**
	 * Extensions may derive prices, attributes or availability from stock quantity.
	 *
	 * @return bool
	 */
	private function has_quantity_dependent_filters(): bool {
		global $wp_filter;

		$prefixes = [
			'woocommerce_product_get_',
			'woocommerce_gla_product_attribute_',
			'woocommerce_gla_attribute_applicable_product_types_',
		];
		$hooks    = [
			'get_post_metadata',
			'woocommerce_gla_product_property_value_is_virtual',
			'woocommerce_gla_product_input_attribute_keys',
			'woocommerce_gla_product_description_apply_shortcodes',
			'woocommerce_gla_use_short_description',
			'woocommerce_gla_get_google_product_offer_id',
			'woocommerce_gla_tax_excluded',
			'woocommerce_gla_dimension_unit',
			'woocommerce_gla_weight_unit',
			'woocommerce_product_is_in_stock',
			'woocommerce_product_backorders_allowed',
			'woocommerce_product_is_visible',
			'woocommerce_product_is_on_sale',
			'woocommerce_is_virtual',
			'woocommerce_product_is_taxable',
			'woocommerce_product_title',
			'woocommerce_get_price_including_tax',
			'woocommerce_get_price_excluding_tax',
			'woocommerce_adjust_non_base_location_prices',
		];

		foreach ( array_keys( $wp_filter ?? [] ) as $hook ) {
			if ( ! has_filter( $hook ) ) {
				continue;
			}
			if ( in_array( $hook, $hooks, true ) ) {
				return true;
			}
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $hook, $prefix ) && ! $this->has_only_stock_independent_core_callbacks( $hook ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Recognize WooCommerce's no-op compatibility bridges and sale reconciler.
	 *
	 * Unknown callbacks (including subclasses) always retain the normal queue.
	 * Scheduled-sale products are excluded before this method is reached.
	 *
	 * @param string $hook Filter name.
	 * @return bool
	 */
	private function has_only_stock_independent_core_callbacks( string $hook ): bool {
		global $wp_filter;

		if ( ! isset( $wp_filter[ $hook ]->callbacks ) || ! is_array( $wp_filter[ $hook ]->callbacks ) ) {
			return false;
		}

		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if ( ! is_array( $function ) || ! isset( $function[0], $function[1] ) || ! is_object( $function[0] ) ) {
					return false;
				}

				$class = get_class( $function[0] );
				if ( 'WC_Deprecated_Filter_Hooks' === $class && 'maybe_handle_deprecated_hook' === $function[1]
					&& method_exists( $function[0], 'get_old_hooks' ) ) {
					foreach ( $function[0]->get_old_hooks( $hook ) as $old_hook ) {
						if ( has_filter( $old_hook ) ) {
							return false;
						}
					}
					continue;
				}

				// Compare the optional internal callback by name; never instantiate or
				// type-hint it. A renamed or replaced core callback fails closed.
				if ( 'woocommerce_product_get_price' === $hook && 'Automattic\\WooCommerce\\Internal\\ScheduledSalePriceReconciler' === $class
					&& 'reconcile_price' === $function[1] ) {
					continue;
				}

				return false;
			}
		}

		return true;
	}

	/**
	 * Report once per language code, per instance, that a supplied product language was
	 * replaced with a Merchant Center supported content language. Logging per code rather
	 * than per product keeps a large sync batch from flooding the debug log.
	 *
	 * @param string $product_language The supplied product language code, or empty string.
	 */
	protected function maybe_report_replaced_language( string $product_language ): void {
		if ( '' === $product_language || isset( $this->reported_replaced_languages[ $product_language ] ) ) {
			return;
		}

		$resolved_language = GoogleHelper::resolve_mc_content_language( $product_language );

		if ( $resolved_language === $product_language ) {
			return;
		}

		$this->reported_replaced_languages[ $product_language ] = true;

		do_action(
			'woocommerce_gla_debug_message',
			sprintf( 'Product language "%s" is not a Merchant Center content language; sending "%s" instead.', $product_language, $resolved_language ),
			__METHOD__
		);
	}

	/**
	 * @param BatchProductEntry $product_entry
	 * @param string[]          $applicable_labels Feed labels the product can attain, computed at sync time.
	 */
	public function mark_as_synced( BatchProductEntry $product_entry, array $applicable_labels = [] ) {
		$wc_product     = $this->product_helper->get_wc_product( $product_entry->get_wc_product_id() );
		$google_product = $product_entry->get_google_product();

		$this->validate_instanceof( $google_product, GoogleProduct::class );

		$this->product_helper->mark_as_synced( $wc_product, $google_product, $applicable_labels );
	}

	/**
	 * @param BatchProductEntry $product_entry
	 */
	public function mark_as_unsynced( BatchProductEntry $product_entry ) {
		try {
			$wc_product = $this->product_helper->get_wc_product( $product_entry->get_wc_product_id() );
		} catch ( InvalidValue $exception ) {
			return;
		}

		$this->product_helper->mark_as_unsynced( $wc_product );
	}

	/**
	 * Removes a deleted entry's Google ID from its product's tracked IDs.
	 *
	 * Only the entry's own ID is removed, so entries synced for the product's
	 * other markets or languages keep their tracking. When the last tracked ID
	 * is removed the product is marked fully un-synced. Entries carrying no
	 * Google product fall back to marking the product fully un-synced.
	 *
	 * @param BatchProductEntry $product_entry
	 */
	public function remove_google_id_for_entry( BatchProductEntry $product_entry ) {
		try {
			$wc_product = $this->product_helper->get_wc_product( $product_entry->get_wc_product_id() );
		} catch ( InvalidValue $exception ) {
			return;
		}

		$google_product = $product_entry->get_google_product();
		if ( null === $google_product || empty( $google_product->getId() ) ) {
			$this->product_helper->mark_as_unsynced( $wc_product );
			return;
		}

		$this->product_helper->remove_google_id( $wc_product, $google_product->getId() );
	}

	/**
	 * Mark a batch of WooCommerce product IDs as unsynced.
	 * Invalid products will be skipped.
	 *
	 * @since 1.12.0
	 *
	 * @param array $product_ids
	 */
	public function mark_batch_as_unsynced( array $product_ids ) {
		foreach ( $product_ids as $product_id ) {
			try {
				$product = $this->product_helper->get_wc_product( $product_id );
			} catch ( InvalidValue $exception ) {
				continue;
			}

			$this->product_helper->mark_as_unsynced( $product );
		}
	}

	/**
	 * Marks a WooCommerce product as invalid and stores the errors in a meta data key.
	 *
	 * Note: If a product variation is invalid then the parent product is also marked as invalid.
	 *
	 * @param BatchInvalidProductEntry $product_entry
	 */
	public function mark_as_invalid( BatchInvalidProductEntry $product_entry ) {
		$wc_product = $this->product_helper->get_wc_product( $product_entry->get_wc_product_id() );
		$errors     = $product_entry->get_errors();

		$this->product_helper->mark_as_invalid( $wc_product, $errors );
	}

	/**
	 * Generates an array map containing the Google product IDs as key and the WooCommerce product IDs as values.
	 *
	 * @param WC_Product[] $products
	 *
	 * @return BatchProductIDRequestEntry[]
	 */
	public function generate_delete_request_entries( array $products ): array {
		$request_entries = [];
		foreach ( $products as $product ) {
			$this->validate_instanceof( $product, WC_Product::class );

			if ( $product instanceof WC_Product_Variable ) {
				$request_entries = array_merge( $request_entries, $this->generate_delete_request_entries( $product->get_available_variations( 'objects' ) ) );
				continue;
			}

			$google_ids = $this->product_helper->get_synced_google_product_ids( $product );
			if ( empty( $google_ids ) ) {
				continue;
			}

			foreach ( $google_ids as $google_id ) {
				$request_entries[ $google_id ] = new BatchProductIDRequestEntry(
					$product->get_id(),
					$google_id
				);
			}
		}

		return $request_entries;
	}

	/**
	 * Generate MAPI ProductInput entries for the given products. Expands variable
	 * products into variations, skips products that are not sync-ready, validates
	 * each market copy locally, and builds a ProductInput per product per matching
	 * market (the primary market plus every secondary market whose language list
	 * accepts the product).
	 *
	 * @param WC_Product[] $products
	 *
	 * @return array<int, array{product: WC_Product, country: string, input: ProductInput, hash: string, applicable_labels: string[]}>
	 *
	 * @throws AccountReconnect When the Connect Server rejects the Jetpack token while resolving a data source.
	 */
	public function generate_mapi_update_entries( array $products ): array {
		$entries       = [];
		$mapping_rules = $this->attribute_mapping_rules_query->get_results();
		$wpml_active   = $this->market_service->has_multilingual_support();

		foreach ( $products as $product ) {
			$this->validate_instanceof( $product, WC_Product::class );

			try {
				if ( ! $this->product_helper->is_sync_ready( $product ) ) {
					continue;
				}

				if ( $product instanceof WC_Product_Variable ) {
					$entries = array_merge( $entries, $this->generate_mapi_update_entries( $product->get_available_variations( 'objects' ) ) );
					continue;
				}

				$product_language = $wpml_active ? $this->wpml->get_post_language( $product->get_id() ) : '';

				$this->maybe_report_replaced_language( $product_language );

				// Stage per product so a throw discards the whole product's entries (see the catch);
				// a per-(language, currency) validation failure or rejected data source skips only that one feed.
				$product_entries = [];

				// Every feed label this product can attain in this pass. Carried on each
				// entry so ProductHelper::mark_as_synced() compares what was attempted
				// against what has succeeded. Includes feeds skipped as unchanged and
				// feeds that failed validation; excludes feeds the product can never
				// reach (unconvertible price, no currency enabled for its language).
				$applicable_labels = [];

				$primary_market = $this->market_service->get_primary_market();

				if ( $this->product_matches_market( $product_language, $primary_market, $wpml_active ) ) {
					// The primary market never stores a scalar country (it is multi-country);
					// its feed label is the main target country,
					// kept bare for every language so existing entries keep their
					// Merchant Center identity.
					$main_feed_label = $this->market_service->get_main_feed_label();

					$applicable_labels[] = $main_feed_label;

					$validation_result = $this->validate_product(
						$this->create_adapted_product( $product, $main_feed_label, $mapping_rules, $main_feed_label, $product_language )
					);
					if ( $validation_result instanceof BatchInvalidProductEntry ) {
						$this->mark_as_invalid( $validation_result );

						do_action(
							'woocommerce_gla_debug_message',
							sprintf( 'Skipping product (ID: %s) because it does not pass validation: %s', $product->get_id(), wp_json_encode( $validation_result ) ),
							__METHOD__
						);

						continue;
					}

					// Add shipping for all countries across all markets.
					$primary_input = $this->generate_product_input( $product, $main_feed_label, $main_feed_label, $this->market_service->get_all_countries(), $mapping_rules, $product_language );
					$primary_hash  = $this->hash_entry_or_mark_invalid( $product, $primary_input );

					if ( null !== $primary_hash && ! $this->can_skip_unchanged_product( $product, $primary_hash, $primary_input->get_content_language(), $primary_input->get_feed_label() ) ) {
						$product_entries[] = [
							'product' => $product,
							'country' => $main_feed_label,
							'input'   => $primary_input,
							'hash'    => $primary_hash,
						];
					}

					// The bare-label entry above carries the store currency;
					// each additional participating primary currency gets its
					// own derived-label entry with converted prices.
					foreach ( $this->market_service->get_participating_currencies( $primary_market ) as $primary_currency ) {
						if ( get_woocommerce_currency() === $primary_currency ) {
							continue;
						}

						if ( ! $this->product_priced_in_currency( $product, $primary_currency ) ) {
							do_action(
								'woocommerce_gla_debug_message',
								sprintf( 'Skipping the %s primary market entry for product (ID: %s): its price cannot be converted into that currency.', $primary_currency, $product->get_id() ),
								__METHOD__
							);

							continue;
						}

						$primary_currency_label = $this->market_service->get_market_feed_label( $main_feed_label, $product_language, $primary_currency );

						$applicable_labels[] = $primary_currency_label;

						$primary_currency_validation = $this->validate_product(
							$this->create_adapted_product( $product, $main_feed_label, $mapping_rules, $primary_currency_label, $product_language, $primary_currency )
						);
						if ( $primary_currency_validation instanceof BatchInvalidProductEntry ) {
							$this->mark_as_invalid( $primary_currency_validation );

							do_action(
								'woocommerce_gla_debug_message',
								sprintf( 'Skipping product (ID: %s) because it does not pass validation for the %s primary market feed: %s', $product->get_id(), $primary_currency, wp_json_encode( $primary_currency_validation ) ),
								__METHOD__
							);

							continue;
						}

						$primary_currency_input = $this->generate_product_input( $product, $main_feed_label, $primary_currency_label, $this->market_service->get_all_countries(), $mapping_rules, $product_language, $primary_currency );
						$primary_currency_hash  = $this->hash_entry_or_mark_invalid( $product, $primary_currency_input );

						if ( null === $primary_currency_hash || $this->can_skip_unchanged_product( $product, $primary_currency_hash, $primary_currency_input->get_content_language(), $primary_currency_input->get_feed_label() ) ) {
							continue;
						}

						$product_entries[] = [
							'product' => $product,
							'country' => $main_feed_label,
							'input'   => $primary_currency_input,
							'hash'    => $primary_currency_hash,
						];
					}
				}

				// Participating markets only: a market priced in a non-store
				// currency sits out while conversion is unavailable, because
				// submitting unconverted prices against its currency-derived
				// label and shipping service is rejected by Google.
				foreach ( $this->market_service->get_participating_markets() as $market_id => $market ) {
					if ( 'primary' === $market_id ) {
						continue;
					}

					if ( ! $this->product_matches_market( $product_language, $market, $wpml_active ) ) {
						continue;
					}

					$product_entries = array_merge(
						$product_entries,
						$this->generate_secondary_market_entries( $product, (string) $market_id, $market, $product_language, $mapping_rules, $applicable_labels )
					);
				}

				if ( ! empty( $product_entries ) ) {
					$applicable_labels = array_values( array_unique( $applicable_labels ) );

					foreach ( $product_entries as &$product_entry ) {
						$product_entry['applicable_labels'] = $applicable_labels;
					}
					unset( $product_entry );

					array_push( $entries, ...$product_entries );
				} elseif ( ! empty( $applicable_labels ) ) {
					// No insert will run for this product, so nothing else would clear the pending
					// status it was given when its sync was queued.
					$this->product_helper->mark_as_unchanged( $product );
				}
			} catch ( AccountReconnect $exception ) {
				// An authentication failure is account-wide, not specific to this product. Rethrow to
				// fail the run loudly instead of silently skipping every product and re-attempting it
				// against the same rejected token.
				throw $exception;
			} catch ( GoogleListingsAndAdsException $exception ) {
				do_action(
					'woocommerce_gla_error',
					sprintf( 'Skipping product (ID: %s) due to exception: %s', $product->get_id(), $exception->getMessage() ),
					__METHOD__
				);

				continue;
			}
		}

		return $entries;
	}

	/**
	 * One MAPI update entry per (product language, enabled currency) for a secondary market. A pair
	 * that fails validation (e.g. no price in that currency), cannot be priced in the currency
	 * (unless the market's fixed exchange rate converts it), or whose payload is unchanged since
	 * the last sync is skipped; the rest are emitted.
	 *
	 * @param WC_Product $product
	 * @param string     $market_id
	 * @param array      $market
	 * @param string     $product_language
	 * @param array      $mapping_rules
	 * @param string[]   $applicable_labels Collects every feed label the product can attain (by reference).
	 *
	 * @return array<int, array{product: WC_Product, country: string, input: ProductInput, hash: string}>
	 */
	protected function generate_secondary_market_entries( WC_Product $product, string $market_id, array $market, string $product_language, array $mapping_rules, array &$applicable_labels ): array {
		// The derived label carries the entry's language and currency; a market with no languages
		// uses the site-language label.
		$market_language = empty( $market['language'] ) ? '' : $product_language;
		$currencies      = $this->market_service->get_market_currencies_for_language( $market, $market_language );
		$entries         = [];

		if ( empty( $currencies ) ) {
			do_action(
				'woocommerce_gla_debug_message',
				sprintf( 'Product (ID: %s) not added to market %s: no currency is enabled for language "%s".', $product->get_id(), $market_id, $market_language ),
				__METHOD__
			);
		}

		// A configured exchange rate converts any product's price (for validation and at sync
		// time), so it keeps a currency's entries flowing when WPML cannot convert for this product.
		// The market stores a single rate, so it can only describe one non-store currency: with
		// several, applying it to all of them would mislabel prices, so those entries rely on WPML.
		$market_exchange_rate = MarketService::get_exchange_rate( $market );
		if ( $market_exchange_rate > 0 && self::count_non_store_currencies( $market ) > 1 ) {
			do_action(
				'woocommerce_gla_debug_message',
				sprintf( 'Ignoring the exchange rate of secondary market %s: it lists more than one non-store currency, so the rate cannot tell which one it converts to.', $market_id ),
				__METHOD__
			);

			$market_exchange_rate = 0.0;
		}

		foreach ( $currencies as $market_currency ) {
			if ( ! $this->product_priced_in_currency( $product, $market_currency ) && $market_exchange_rate <= 0 ) {
				do_action(
					'woocommerce_gla_debug_message',
					sprintf( 'Skipping the %s entry of secondary market %s for product (ID: %s): its price cannot be converted into that currency.', $market_currency, $market_id, $product->get_id() ),
					__METHOD__
				);

				continue;
			}

			$market_feed_label = $this->market_service->get_market_feed_label( strtoupper( $market_id ), $market_language, $market_currency );

			$applicable_labels[] = $market_feed_label;

			// Store-currency entries need no conversion, so they carry no currency override and
			// price exactly as a single-currency market's entries always have.
			$currency_override = get_woocommerce_currency() === $market_currency ? '' : $market_currency;

			$validation = $this->validate_product(
				$this->create_adapted_product( $product, $market['country'], $mapping_rules, $market_feed_label, $product_language, $currency_override, $market_exchange_rate )
			);
			if ( $validation instanceof BatchInvalidProductEntry ) {
				$this->mark_as_invalid( $validation );

				do_action(
					'woocommerce_gla_debug_message',
					sprintf( 'Skipping product (ID: %s) for market %s currency %s because it does not pass validation: %s', $product->get_id(), $market_id, $market_currency, wp_json_encode( $validation ) ),
					__METHOD__
				);

				continue;
			}

			// Secondary market shipping is scoped to the market's own country.
			$input = $this->generate_product_input( $product, $market['country'], $market_feed_label, [ $market['country'] ], $mapping_rules, $product_language, $currency_override, $market_exchange_rate );
			$hash  = $this->hash_entry_or_mark_invalid( $product, $input );

			if ( null === $hash || $this->can_skip_unchanged_product( $product, $hash, $input->get_content_language(), $input->get_feed_label() ) ) {
				continue;
			}

			$entries[] = [
				'product' => $product,
				'country' => $market['country'],
				'input'   => $input,
				'hash'    => $hash,
			];
		}

		return $entries;
	}

	/**
	 * Build the Merchant API ProductInput for a product and market.
	 *
	 * The input is built with WPML switched to the product's language, so its link and
	 * category names are the product's own and not those of a translation.
	 *
	 * @param WC_Product $product
	 * @param string     $target_country     Country used for shipping and tax rules.
	 * @param string     $feed_label         Feed label for the product input.
	 * @param string[]   $shipping_countries Countries to add shipping entries for.
	 * @param array      $mapping_rules      Attribute mapping rules to apply.
	 * @param string     $language           Optional ISO 639-1 language override.
	 * @param string     $currency_override  Optional ISO 4217 currency code overriding the store currency.
	 * @param float      $exchange_rate      Fixed market exchange rate used to convert prices when WPML conversion is unavailable; 0.0 when unset.
	 *
	 * @return ProductInput
	 */
	protected function generate_product_input( WC_Product $product, string $target_country, string $feed_label, array $shipping_countries, array $mapping_rules, string $language = '', string $currency_override = '', float $exchange_rate = 0.0 ): ProductInput {
		return $this->wpml->run_in_language(
			$language,
			function () use ( $product, $target_country, $feed_label, $shipping_countries, $mapping_rules, $language, $currency_override, $exchange_rate ) {
				$parent = $product instanceof WC_Product_Variation
					? $this->product_helper->get_wc_product( $product->get_parent_id() )
					: null;

				$attributes = $this->attribute_manager->get_all_values( $product );
				if ( null !== $parent ) {
					$attributes = array_merge( $this->attribute_manager->get_all_values( $parent ), $attributes );
				}

				$adapter = new WCProductInputAdapter( $product, $target_country, $parent, $shipping_countries, $attributes, $mapping_rules, $feed_label, $language, $currency_override, $this->wpml, $exchange_rate );

				return $adapter->get_product_input();
			}
		);
	}

	/**
	 * Create the adapted product a market copy is validated with.
	 *
	 * Like generate_product_input(), it builds the product in its own WPML language: in
	 * another language WPML answers with the translation's link and category names.
	 *
	 * @param WC_Product  $product
	 * @param string      $target_country    Country used for shipping and tax rules.
	 * @param array       $mapping_rules     Attribute mapping rules to apply.
	 * @param string      $feed_label        Feed label for the product.
	 * @param string      $language          The product's WPML language code, or an empty string.
	 * @param string|null $currency_override Optional ISO 4217 currency code overriding the store currency.
	 * @param float       $exchange_rate     Fixed market exchange rate used to convert prices when WPML conversion is unavailable; 0.0 when unset.
	 *
	 * @return WCProductAdapter
	 */
	private function create_adapted_product( WC_Product $product, string $target_country, array $mapping_rules, string $feed_label, string $language, ?string $currency_override = null, float $exchange_rate = 0.0 ): WCProductAdapter {
		return $this->wpml->run_in_language(
			$language,
			function () use ( $product, $target_country, $mapping_rules, $feed_label, $language, $currency_override, $exchange_rate ) {
				return $this->product_factory->create( $product, $target_country, $mapping_rules, $feed_label, $language, $currency_override, $exchange_rate );
			}
		);
	}

	/**
	 * Determines whether a product's language matches a market's accepted languages.
	 *
	 * When WPML is inactive the matching step is skipped and every product matches every market.
	 * When WPML is active an empty market language list also matches every product (it means
	 * "this market accepts any product"). Otherwise the product's WPML language must be in
	 * the market's language list, after converting any locale-form values ("en_US") to the
	 * short-code form ("en") that WPML uses.
	 *
	 * @param string $product_language The product's WPML language code, or empty string.
	 * @param array  $market           A market config array as returned by MarketService.
	 * @param bool   $wpml_active      Whether WPML is active for this site.
	 *
	 * @return bool
	 */
	private static function product_matches_market( string $product_language, array $market, bool $wpml_active ): bool {
		if ( ! $wpml_active ) {
			return true;
		}

		$market_languages = is_array( $market['language'] ?? null ) ? $market['language'] : [];

		if ( empty( $market_languages ) ) {
			return true;
		}

		$normalised = array_map(
			static function ( $value ) {
				$value = (string) $value;

				return false === strpos( $value, '_' ) ? $value : strtolower( substr( $value, 0, 2 ) );
			},
			$market_languages
		);

		return in_array( $product_language, $normalised, true );
	}

	/**
	 * Whether a product can be priced in the given currency.
	 *
	 * The store currency always qualifies. Any other currency qualifies only
	 * when WPML can produce a converted or manually set price for the product,
	 * so a product is never submitted with a store-currency price under a
	 * non-store-currency feed label.
	 *
	 * @param WC_Product $product
	 * @param string     $currency ISO 4217 currency code.
	 *
	 * @return bool
	 */
	private function product_priced_in_currency( WC_Product $product, string $currency ): bool {
		if ( get_woocommerce_currency() === $currency ) {
			return true;
		}

		return null !== $this->wpml->get_product_price_in_currency( $product, $currency );
	}

	/**
	 * Number of distinct currencies a market lists other than the store currency.
	 *
	 * @param array $market
	 *
	 * @return int
	 */
	private static function count_non_store_currencies( array $market ): int {
		$configured = is_array( $market['currency'] ?? null ) ? $market['currency'] : [ $market['currency'] ?? '' ];
		$store      = strtoupper( get_woocommerce_currency() );

		$currencies = array_filter(
			array_unique( array_map( 'strtoupper', array_map( 'strval', $configured ) ) ),
			static function ( string $currency ) use ( $store ): bool {
				return '' !== $currency && $store !== $currency;
			}
		);

		return count( $currencies );
	}

	/**
	 * @param WCProductAdapter $product
	 *
	 * @return BatchInvalidProductEntry|true
	 */
	protected function validate_product( WCProductAdapter $product ) {
		$violations = $this->validator->validate( $product );

		if ( 0 !== count( $violations ) ) {
			$invalid_product = new BatchInvalidProductEntry( $product->get_wc_product()->get_id() );
			$invalid_product->map_validation_violations( $violations );

			return $invalid_product;
		}

		return true;
	}

	/**
	 * A stable hash of the ProductInput payload, used to skip re-syncing entries
	 * whose Merchant API payload is unchanged since the last successful sync.
	 *
	 * The entry's resolved data source resource name is mixed into the hash. The
	 * name embeds the Merchant Center account and the data source identity, so
	 * connecting a different account or recreating a deleted data source changes
	 * the hash, and an entry the destination has never received cannot be skipped
	 * as "unchanged". Resolving also guarantees the data source exists before the
	 * entry is submitted. The resolution runs even for entries that are then
	 * skipped as unchanged: the resource name is part of the hashed payload, so
	 * it must be resolved before the skip check can compare hashes.
	 *
	 * @param ProductInput $input
	 *
	 * @return string
	 * @throws MerchantApiException When resolving the entry's data source fails.
	 */
	protected function product_input_hash( ProductInput $input ): string {
		$data_source = $this->data_sources->ensure_data_source_for(
			$input->get_content_language(),
			$input->get_feed_label()
		);

		return md5( $data_source . (string) wp_json_encode( $input->to_array() ) );
	}

	/**
	 * Hash an entry, or mark the product invalid when Google rejects the entry's data source,
	 * so only that feed is skipped and the product's other entries still sync.
	 *
	 * @param WC_Product   $product
	 * @param ProductInput $input
	 *
	 * @return string|null The entry's hash, or null when its data source was rejected.
	 * @throws MerchantApiException When resolving the data source fails with a 429 or 5xx, so the whole product waits for the next sync.
	 */
	protected function hash_entry_or_mark_invalid( WC_Product $product, ProductInput $input ): ?string {
		try {
			return $this->product_input_hash( $input );
		} catch ( MerchantApiException $exception ) {
			if ( $exception->is_retryable() ) {
				throw $exception;
			}

			$this->mark_as_invalid( new BatchInvalidProductEntry( $product->get_id(), null, [ 'invalid' => sprintf( '%s: %s', $input->get_feed_label(), $exception->getMessage() ) ] ) );

			do_action(
				'woocommerce_gla_debug_message',
				sprintf( 'Skipping the %s entry for product (ID: %s) because its data source was rejected: %s', $input->get_feed_label(), $product->get_id(), $exception->getMessage() ),
				__METHOD__
			);

			return null;
		}
	}

	/**
	 * Whether an entry can be skipped because its payload is unchanged since the last
	 * successful sync of the same (content language, feed label) entry. Hashes are
	 * stored keyed per entry; a legacy single-string value never matches, which forces
	 * one full resubmission and migrates the meta to the keyed format. Products old
	 * enough to be due for expiry resubmission are never skipped, and
	 * woocommerce_gla_force_product_resync forces a full re-sync.
	 *
	 * @param WC_Product $product
	 * @param string     $hash             The current ProductInput hash.
	 * @param string     $content_language The entry's content language.
	 * @param string     $feed_label       The entry's feed label.
	 *
	 * @return bool
	 */
	protected function can_skip_unchanged_product( WC_Product $product, string $hash, string $content_language, string $feed_label ): bool {
		if ( apply_filters( 'woocommerce_gla_force_product_resync', false, $product ) ) {
			return false;
		}

		$hashes = $this->meta_handler->get_sync_hash( $product );

		if ( ! is_array( $hashes ) ) {
			return false;
		}

		// The "|" delimiter follows the same convention as the MapiDataSourcesService
		// cache key; never reuse this key format with values that can contain "|".
		if ( ( $hashes[ $content_language . '|' . $feed_label ] ?? null ) !== $hash ) {
			return false;
		}

		// Clamp to the expiry-resubmission window so a filtered freshness can never let an
		// unchanged product be skipped past the point it is due for resubmission.
		$max_freshness = ProductRepository::get_resubmit_expiry_days() * DAY_IN_SECONDS;
		$freshness     = min( (int) apply_filters( 'woocommerce_gla_sync_hash_freshness', $max_freshness ), $max_freshness );
		$synced_at     = (int) $this->meta_handler->get_synced_at( $product );

		return $synced_at > ( time() - $freshness );
	}

	/**
	 * Generate MAPI delete entries for the given products.
	 *
	 * @param WC_Product[] $products
	 *
	 * @return array<int, array{wc_product_id: int, google_id: string, input: ProductInput}>
	 */
	public function generate_mapi_delete_entries( array $products ): array {
		$entries = [];

		foreach ( $products as $product ) {
			$this->validate_instanceof( $product, WC_Product::class );

			if ( $product instanceof WC_Product_Variable ) {
				$entries = array_merge( $entries, $this->generate_mapi_delete_entries( $product->get_available_variations( 'objects' ) ) );
				continue;
			}

			$google_ids = $this->product_helper->get_synced_google_product_ids( $product );
			if ( empty( $google_ids ) ) {
				continue;
			}

			foreach ( $google_ids as $google_id ) {
				$identity = $this->parse_deletable_identity( (string) $google_id );
				if ( null === $identity ) {
					continue;
				}

				[ $language, $feed, $offer_id ] = $identity;

				$entries[] = [
					'wc_product_id' => $product->get_id(),
					'google_id'     => (string) $google_id,
					'input'         => new ProductInput( $offer_id, $language, $feed ),
				];
			}
		}

		return $entries;
	}

	/**
	 * Parse a MAPI Google product id (e.g. `en~US~gla_29`) into its identity array
	 * [language, feed, offerId].
	 *
	 * Tilde-only by design: a legacy Content API id (`online:en:US:gla_29`) returns null so the
	 * status-read path skips it (the Merchant API rejects legacy ids as invalid resource names).
	 * Deletion paths that must also accept legacy ids use parse_deletable_identity() instead.
	 *
	 * @param string $google_id
	 *
	 * @return array{0: string, 1: string, 2: string}|null
	 */
	public function parse_mapi_identity( string $google_id ): ?array {
		$parts = explode( '~', $google_id, 3 );
		if ( count( $parts ) !== 3 ) {
			return null;
		}

		return [ $parts[0], $parts[1], $parts[2] ];
	}

	/**
	 * Resolve a stored google product id into a MAPI identity [language, feed, offerId] for
	 * deletion, accepting both the native MAPI id (`en~US~gla_29`) and the legacy Content API id
	 * (`online:en:US:gla_29`) that pre-migration syncs stored. This lets products synced before the
	 * MAPI cutover still be removed from Merchant Center. Returns null if neither format matches.
	 *
	 * @param string $google_id
	 *
	 * @return array{0: string, 1: string, 2: string}|null
	 */
	public function parse_deletable_identity( string $google_id ): ?array {
		$identity = $this->parse_mapi_identity( $google_id );
		if ( null !== $identity ) {
			return $identity;
		}

		// Legacy Content API id: online:language:country:offerId. The target country is the feed
		// for these single-feed products; only the `online` channel was ever stored, so anything
		// else is not a legacy id we can delete.
		$parts = explode( ':', $google_id, 4 );
		if ( count( $parts ) === 4 && 'online' === $parts[0] ) {
			return [ $parts[1], $parts[2], $parts[3] ];
		}

		return null;
	}

	/**
	 * Generate MAPI delete entries for products whose stored google_ids include
	 * feed labels that no longer belong to any configured market.
	 *
	 * @param WC_Product[] $products
	 *
	 * @return array<int, array{wc_product_id: int, google_id: string, input: ProductInput}>
	 */
	public function generate_stale_products_delete_entries( array $products ): array {
		return $this->build_stale_entries( $products, $this->market_service->get_all_feed_labels() );
	}

	/**
	 * Generate MAPI delete entries for products whose tracking keys no longer
	 * belong to any configured market or language.
	 *
	 * The diff runs against every valid derived feed label rather than only the
	 * main feed label, so entries belonging to secondary markets and to
	 * per-language feeds survive while keys from dropped target countries are
	 * still flagged as stale.
	 *
	 * @since 1.1.0
	 *
	 * @param WC_Product[] $products
	 *
	 * @return array<int, array{wc_product_id: int, google_id: string, input: ProductInput}>
	 */
	public function generate_stale_countries_delete_entries( array $products ): array {
		return $this->build_stale_entries( $products, $this->market_service->get_all_feed_labels() );
	}

	/**
	 * Build MAPI delete entries from products by keeping only the google_ids whose
	 * feed label is NOT in $keep_feed_labels. Malformed ids are skipped.
	 *
	 * @param WC_Product[] $products
	 * @param string[]     $keep_feed_labels
	 *
	 * @return array<int, array{wc_product_id: int, google_id: string, input: ProductInput}>
	 */
	protected function build_stale_entries( array $products, array $keep_feed_labels ): array {
		$entries = [];

		foreach ( $products as $product ) {
			$google_ids = $this->meta_handler->get_google_ids( $product ) ?: [];
			$stale_ids  = array_diff_key( $google_ids, array_flip( $keep_feed_labels ) );

			foreach ( $stale_ids as $google_id ) {
				$identity = $this->parse_deletable_identity( (string) $google_id );
				if ( null === $identity ) {
					continue;
				}

				[ $language, $feed, $offer_id ] = $identity;

				$entries[] = [
					'wc_product_id' => $product->get_id(),
					'google_id'     => (string) $google_id,
					'input'         => new ProductInput( $offer_id, $language, $feed ),
				];
			}
		}

		return $entries;
	}
}
