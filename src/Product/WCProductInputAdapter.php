<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are context-neutral data; escape only at the eventual output boundary.
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Product;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Models\ProductInput;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidValue;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Integration\WPML;
use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\AttributeMapping\AttributeMappingHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\CoreMpnUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\ImageUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\ProductDescriptionUtility;
use DateInterval;
use WC_DateTime;
use WC_Product;
use WC_Product_Variable;
use WC_Product_Variation;
use WC_Tax;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Class WCProductInputAdapter
 *
 * Builds a Merchant API ProductInput directly from a WooCommerce product.
 *
 * Answers Content API-style camelCase getters through __call(), returning Merchant API value shapes.
 *
 * @method string|null getLink()
 * @method string|null getTitle()
 * @method string|null getDescription()
 * @method string|null getImageLink()
 * @method string      getOfferId()
 * @method string|null getGtin()
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Product
 */
class WCProductInputAdapter {

	use PluginHelper;

	public const AVAILABILITY_IN_STOCK     = 'IN_STOCK';
	public const AVAILABILITY_OUT_OF_STOCK = 'OUT_OF_STOCK';
	public const AVAILABILITY_BACKORDER    = 'BACKORDER';

	public const IMAGE_SIZE_FULL = 'full';

	/**
	 * Supported per-product Google attribute ids (WooCommerce attribute keys).
	 * Translated to their MAPI keys and types in set_attribute().
	 */
	protected const SUPPORTED_ATTRIBUTES = [
		'gtin',
		'mpn',
		'brand',
		'condition',
		'gender',
		'size',
		'sizeSystem',
		'sizeType',
		'color',
		'material',
		'pattern',
		'ageGroup',
		'multipack',
		'isBundle',
		'availabilityDate',
		'adult',
	];

	/**
	 * Merchant API product attribute keys (`ProductAttributes` in the `products_v1` schema).
	 * Override filter keys outside this list are dropped.
	 */
	private const PRODUCT_ATTRIBUTE_KEYS = [
		'additionalImageLinks',
		'adsGrouping',
		'adsLabels',
		'adsRedirect',
		'adult',
		'ageGroup',
		'amenityFeature',
		'autoPricingMinPrice',
		'availability',
		'availabilityDate',
		'bodyStyle',
		'brand',
		'canonicalLink',
		'carrierShipping',
		'certifications',
		'certifiedPreOwned',
		'cloudExportAdditionalProperties',
		'co2Emissions',
		'color',
		'condition',
		'costOfGoodsSold',
		'customLabel0',
		'customLabel1',
		'customLabel2',
		'customLabel3',
		'customLabel4',
		'dateFirstRegistered',
		'description',
		'disclosureDate',
		'displayAddress',
		'displayAdsId',
		'displayAdsLink',
		'displayAdsSimilarIds',
		'displayAdsTitle',
		'displayAdsValue',
		'documentLinks',
		'electricRange',
		'emissionsStandard',
		'energyConsumption',
		'energyEfficiencyClass',
		'engine',
		'excludedDestinations',
		'expirationDate',
		'externalSellerId',
		'freeShippingThreshold',
		'fuelConsumption',
		'fuelConsumptionDischargedBattery',
		'gender',
		'googleProductCategory',
		'gtins',
		'handlingCutoffTimes',
		'identifierExists',
		'imageLink',
		'includedDestinations',
		'installment',
		'isBundle',
		'itemGroupId',
		'itemGroupTitle',
		'latitude',
		'leaseTerm',
		'lifestyleImageLinks',
		'link',
		'linkTemplate',
		'longitude',
		'loyaltyPoints',
		'loyaltyPrograms',
		'material',
		'maxEnergyEfficiencyClass',
		'maxHandlingTime',
		'maximumRetailPrice',
		'mileage',
		'minEnergyEfficiencyClass',
		'minHandlingTime',
		'minimumOrderValues',
		'mobileLink',
		'mobileLinkTemplate',
		'model',
		'mpn',
		'multipack',
		'neighborhood',
		'numberOfBathrooms',
		'numberOfBedrooms',
		'numberOfUnits',
		'pattern',
		'pause',
		'petPolicy',
		'pickupCost',
		'pickupMethod',
		'pickupSla',
		'popularityRank',
		'price',
		'productDetails',
		'productFee',
		'productHeight',
		'productHighlights',
		'productLength',
		'productTypes',
		'productWeight',
		'productWidth',
		'promotionIds',
		'propertyName',
		'propertyType',
		'questionsAndAnswers',
		'relatedProducts',
		'returnPolicyLabel',
		'returns',
		'salePrice',
		'salePriceEffectiveDate',
		'sellOnGoogleQuantity',
		'shipping',
		'shippingHandlingBusinessDays',
		'shippingHeight',
		'shippingLabel',
		'shippingLength',
		'shippingTransitBusinessDays',
		'shippingWeight',
		'shippingWidth',
		'shoppingAdsExcludedCountries',
		'shortTitle',
		'size',
		'sizeSystem',
		'sizeTypes',
		'specialtyHousingType',
		'structuredDescription',
		'structuredTitle',
		'subscriptionCost',
		'sustainabilityIncentives',
		'title',
		'transitTimeLabel',
		'trim',
		'unitArea',
		'unitPricingBaseMeasure',
		'unitPricingMeasure',
		'utilitiesIncluded',
		'variantOptions',
		'vehicleAllInPrice',
		'vehicleExpenses',
		'vehicleMandatoryInspectionIncluded',
		'vehicleMsrp',
		'vehiclePriceType',
		'videoLinks',
		'vin',
		'virtualModelLink',
		'warranty',
		'year',
	];

	/**
	 * Content API product keys accepted from the override filter, keyed to their Merchant API key.
	 */
	private const CONTENT_API_ATTRIBUTE_KEYS = [
		'gtin'     => 'gtins',
		'sizes'    => 'size',
		'sizeType' => 'sizeTypes',
	];

	/** @var WC_Product */
	protected $wc_product;

	/** @var WC_Product|null Parent product when $wc_product is a variation. */
	protected $parent_wc_product;

	/** @var string */
	protected $offer_id;

	/** @var string */
	protected $content_language;

	/** @var string */
	protected $feed_label;

	/** @var string Country used for shipping entries and tax rules; may differ from the feed label. */
	protected $target_country;

	/** @var string Optional ISO 639-1 language override for the content language. */
	protected $language = '';

	/** @var string Optional ISO 4217 currency code overriding the store currency. */
	protected $currency_override = '';

	/** @var WPML|null WPML integration used for currency conversion when a currency override is set. */
	protected $wpml = null;

	/** @var float Fixed market exchange rate used when WPML conversion is unavailable; 0.0 when unset. */
	protected $exchange_rate = 0.0;

	/** @var bool */
	protected $tax_excluded = false;

	/** @var array */
	protected $attributes = [];

	/** @var array Merchant API custom attributes to attach to the product input. */
	protected $custom_attributes = [];

	/** @var string[] Target countries to add shipping entries for. */
	protected $shipping_countries = [];

	/** @var array Per-product Google attribute values keyed by attribute id. */
	protected $gla_attributes = [];

	/** @var array Attribute mapping rules to apply. */
	protected $mapping_rules = [];

	/** @var int[] Product (or parent) category term ids, used for rule conditions. */
	protected $product_category_ids = [];

	/**
	 * WCProductInputAdapter constructor.
	 *
	 * @param WC_Product      $product            The WooCommerce product.
	 * @param string          $target_country     Country used for shipping and tax rules; also the default feed label.
	 * @param WC_Product|null $parent_product     Parent product, required when $product is a variation.
	 * @param string[]        $shipping_countries Additional target countries to add shipping entries for.
	 * @param array           $gla_attributes     Per-product Google attribute values.
	 * @param array           $mapping_rules      Attribute mapping rules to apply.
	 * @param string          $feed_label         Optional feed label when it differs from the target country.
	 * @param string          $language           Optional ISO 639-1 language code overriding the site locale.
	 * @param string          $currency_override  Optional ISO 4217 currency code overriding the store currency.
	 * @param WPML|null       $wpml               WPML integration used for currency conversion when a currency override is set.
	 * @param float           $exchange_rate      Fixed market exchange rate used to convert prices when WPML conversion is unavailable; 0.0 when unset.
	 *
	 * @throws InvalidValue When $product is a variation and a valid parent product is not provided.
	 */
	public function __construct( WC_Product $product, string $target_country, ?WC_Product $parent_product = null, array $shipping_countries = [], array $gla_attributes = [], array $mapping_rules = [], string $feed_label = '', string $language = '', string $currency_override = '', ?WPML $wpml = null, float $exchange_rate = 0.0 ) {
		$this->wc_product         = $product;
		$this->parent_wc_product  = $parent_product;
		$this->target_country     = $target_country;
		$this->feed_label         = '' !== $feed_label ? $feed_label : $target_country;
		$this->language           = $language;
		$this->currency_override  = $currency_override;
		$this->wpml               = $wpml;
		$this->exchange_rate      = $exchange_rate;
		$this->shipping_countries = $shipping_countries;
		$this->gla_attributes     = $gla_attributes;
		$this->mapping_rules      = $mapping_rules;
		$this->tax_excluded       = $this->resolve_tax_excluded();

		if ( $this->is_variation() && ! $this->parent_wc_product instanceof WC_Product_Variable ) {
			throw InvalidValue::not_instance_of( WC_Product_Variable::class, 'parent_product' );
		}

		$base_product_id            = $this->is_variation() ? $this->parent_wc_product->get_id() : $this->wc_product->get_id();
		$this->product_category_ids = wc_get_product_term_ids( $base_product_id, 'product_cat' );

		$this->map_identity();
		$this->map_general_attributes();
		$this->map_images();
		$this->map_availability();
		$this->map_price();
		$this->map_sale_price();
		$this->map_shipping();
		$this->map_product_types();

		// Order matters: per-product values override rules, core gtin/mpn override those, the override filter wins.
		$this->map_attribute_mapping_rules();
		$this->map_gla_attributes();
		$this->map_gtin();
		$this->map_mpn();
		$this->override_attributes();

		// availability, condition, gender, ageGroup and sizeType (remapped to the plural
		// sizeTypes MAPI key by set_attribute()) are all Merchant API enums (IN_STOCK, NEW,
		// MALE, ADULT, REGULAR, etc.), but their values can arrive lowercase from a mapping
		// rule, merchant-configured attribute meta, or the override filter (e.g. the
		// pre-orders integration's `preorder`) — all of which store/accept the lowercase
		// option keys used by the admin UI. Uppercase them here regardless of source.
		$this->normalize_enum_attributes();
	}

	/**
	 * Return the assembled ProductInput.
	 *
	 * @return ProductInput
	 */
	public function get_product_input(): ProductInput {
		return new ProductInput(
			$this->offer_id,
			$this->content_language,
			$this->feed_label,
			$this->attributes,
			$this->custom_attributes
		);
	}

	/**
	 * Get the Merchant API custom attributes that will be attached to the product input.
	 *
	 * @return array
	 */
	public function get_custom_attributes(): array {
		return $this->custom_attributes;
	}

	/**
	 * Replace the Merchant API custom attributes attached to the product input.
	 *
	 * Each entry is a plain array matching the Merchant API CustomAttribute shape, e.g.
	 * `[ 'name' => 'foo', 'value' => 'bar' ]` or
	 * `[ 'name' => 'foo', 'groupValues' => [ [ 'name' => 'k', 'value' => 'v' ] ] ]`.
	 *
	 * @param array $custom_attributes
	 */
	public function set_custom_attributes( array $custom_attributes ): void {
		$this->custom_attributes = array_values( $custom_attributes );
	}

	/**
	 * Append a single Merchant API custom attribute to the product input.
	 *
	 * Intended for use from the `woocommerce_gla_product_attribute_values` filter, where the
	 * adapter is passed as the third argument, so extensions can attach custom attributes
	 * without modifying core GLA code.
	 *
	 * @param array $custom_attribute A plain array matching the Merchant API CustomAttribute shape.
	 */
	public function add_custom_attribute( array $custom_attribute ): void {
		$this->custom_attributes[] = $custom_attribute;
	}

	/**
	 * Answer Content API-style camelCase getters (e.g. getLink()) for callbacks on the
	 * `woocommerce_gla_product_attribute_values` filter.
	 *
	 * @param string $name      Method name.
	 * @param array  $arguments Method arguments (unused).
	 *
	 * @return mixed The current value in its Merchant API shape, or null when it was never mapped.
	 *
	 * @throws \Error When $name is not a camelCase getter.
	 */
	public function __call( string $name, array $arguments ) {
		if ( ! preg_match( '/^get([A-Z]\w*)$/', $name, $matches ) ) {
			throw new \Error( sprintf( 'Call to undefined method %s::%s()', static::class, $name ) );
		}

		return $this->resolve_content_api_property( lcfirst( $matches[1] ) );
	}

	/**
	 * Resolve the product identity (offer id and content language).
	 */
	protected function map_identity(): void {
		$this->offer_id = $this->get_offer_id( $this->wc_product->get_id() );

		$language = '' !== $this->language ? $this->language : (string) get_locale();

		$this->content_language = GoogleHelper::resolve_mc_content_language( $language );
	}

	/**
	 * Build the Merchant Center offer id for a WooCommerce product id.
	 *
	 * @param int $product_id
	 *
	 * @return string
	 */
	protected function get_offer_id( int $product_id ): string {
		/** This filter is documented in src/Product/WCProductAdapter.php */
		return apply_filters( 'woocommerce_gla_get_google_product_offer_id', "{$this->get_slug()}_{$product_id}", $product_id );
	}

	/**
	 * Map the general product attributes (title, description, link, item group).
	 */
	protected function map_general_attributes(): void {
		$this->attributes['title']       = $this->wc_product->get_title();
		$this->attributes['description'] = $this->get_description();
		$this->attributes['link']        = $this->wc_product->get_permalink();

		if ( $this->is_variation() ) {
			$this->attributes['itemGroupId'] = (string) $this->parent_wc_product->get_id();
		}
	}

	/**
	 * Build the product description. Ported from WCProductAdapter to preserve behavior.
	 *
	 * @return string
	 */
	protected function get_description(): string {
		$use_short_description = apply_filters( 'woocommerce_gla_use_short_description', false );

		$description = ! empty( $this->wc_product->get_description() ) && ! $use_short_description
			? $this->wc_product->get_description()
			: $this->wc_product->get_short_description();

		$description = ProductDescriptionUtility::render_blocks( $description, $this->wc_product->get_id() );

		if ( $this->is_variation() ) {
			$parent_description = ! empty( $this->parent_wc_product->get_description() ) && ! $use_short_description
				? $this->parent_wc_product->get_description()
				: $this->parent_wc_product->get_short_description();
			$parent_description = ProductDescriptionUtility::render_blocks( $parent_description, $this->parent_wc_product->get_id() );
			$new_line           = ! empty( $description ) && ! empty( $parent_description ) ? PHP_EOL : '';
			$description        = $parent_description . $new_line . $description;
		}

		$apply_shortcodes = apply_filters( 'woocommerce_gla_product_description_apply_shortcodes', false, $this->wc_product );
		$description      = ProductDescriptionUtility::process_shortcodes( $description, (bool) $apply_shortcodes );

		$description = mb_convert_encoding( $description, 'UTF-8', 'UTF-8' );
		$description = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x80-\x9F]/u', '', $description );

		$kses_allowed_tags = array_fill_keys( array_keys( wp_kses_allowed_html( 'post' ) ), [] );
		$description       = wp_kses( $description, $kses_allowed_tags );
		$description       = mb_substr( $description, 0, 5000, 'utf-8' );

		return apply_filters( 'woocommerce_gla_product_attribute_value_description', $description, $this->wc_product );
	}

	/**
	 * Map the product images.
	 */
	protected function map_images(): void {
		$image_id          = $this->wc_product->get_image_id();
		$gallery_image_ids = $this->wc_product->get_gallery_image_ids() ?: [];

		if ( $this->is_variation() ) {
			$image_id              = $image_id ?? $this->parent_wc_product->get_image_id();
			$parent_gallery_images = $this->parent_wc_product->get_gallery_image_ids() ?: [];
			$gallery_image_ids     = ! empty( $gallery_image_ids ) ? $gallery_image_ids : $parent_gallery_images;
		}

		// Promote the first gallery image to the main image when none is set.
		if ( empty( $image_id ) && ! empty( $gallery_image_ids[0] ) ) {
			$image_id = $gallery_image_ids[0];
			unset( $gallery_image_ids[0] );
		}

		$image_link = ImageUtility::encode_image_url( wp_get_attachment_image_url( $image_id, self::IMAGE_SIZE_FULL, false ) );
		if ( ! empty( $image_link ) ) {
			$this->attributes['imageLink'] = $image_link;
		}

		$gallery_links = array_map(
			function ( $gallery_image_id ) {
				return ImageUtility::encode_image_url( wp_get_attachment_image_url( $gallery_image_id, self::IMAGE_SIZE_FULL, false ) );
			},
			$gallery_image_ids
		);
		$gallery_links = array_values( array_unique( array_filter( $gallery_links ), SORT_REGULAR ) );
		$gallery_links = array_slice( $gallery_links, 0, 10 );

		if ( ! empty( $gallery_links ) ) {
			$this->attributes['additionalImageLinks'] = $gallery_links;
		}
	}

	/**
	 * Map the stock availability.
	 */
	protected function map_availability(): void {
		if ( ! $this->wc_product->is_in_stock() ) {
			$availability = self::AVAILABILITY_OUT_OF_STOCK;
		} elseif ( $this->wc_product->is_on_backorder( 1 ) ) {
			$availability = self::AVAILABILITY_BACKORDER;
		} else {
			$availability = self::AVAILABILITY_IN_STOCK;
		}

		$this->attributes['availability'] = $availability;
	}

	/**
	 * Normalise availability, condition, gender, ageGroup and sizeTypes to the Merchant API's
	 * uppercase enum casing (e.g. IN_STOCK, NEW, MALE, ADULT, REGULAR). map_availability()
	 * already emits an uppercase value, but all of these can also arrive lowercase through
	 * attribute mapping or the override filter (e.g. the pre-orders integration's lowercase
	 * `preorder`, or the lowercase option keys the admin UI stores for the others), so every
	 * path needs uppercasing here rather than relying on the Merchant API normalising it.
	 * Note: sizeType (singular) is remapped to the plural sizeTypes array key by
	 * set_attribute(), which is why this operates on sizeTypes rather than sizeType.
	 */
	protected function normalize_enum_attributes(): void {
		foreach ( [ 'availability', 'condition', 'gender', 'ageGroup' ] as $attribute_id ) {
			if ( ! empty( $this->attributes[ $attribute_id ] ) && is_string( $this->attributes[ $attribute_id ] ) ) {
				$this->attributes[ $attribute_id ] = strtoupper( $this->attributes[ $attribute_id ] );
			}
		}

		if ( ! empty( $this->attributes['sizeTypes'] ) && is_array( $this->attributes['sizeTypes'] ) ) {
			$this->attributes['sizeTypes'] = array_map(
				function ( $size_type ) {
					return is_string( $size_type ) ? strtoupper( $size_type ) : $size_type;
				},
				$this->attributes['sizeTypes']
			);
		}
	}

	/**
	 * Map the regular price, applying the target country's tax
	 * inclusion/exclusion rules.
	 *
	 * With a currency override set, the price is always the converted value
	 * (WPML conversion when available, otherwise the market's fixed exchange
	 * rate); when no converted value is available the price is left unset, so
	 * a store-currency amount is never submitted under a non-store-currency
	 * feed label.
	 */
	protected function map_price(): void {
		$regular_price = $this->wc_product->get_regular_price();

		if ( '' !== $this->currency_override ) {
			$converted = null !== $this->wpml
				? $this->wpml->get_product_price_in_currency( $this->wc_product, $this->currency_override )
				: null;

			if ( null === $converted && $this->exchange_rate > 0 && '' !== $regular_price ) {
				$converted = (float) $regular_price * $this->exchange_rate;
			}

			// No price in the override currency: leave it unset so this currency's feed is skipped,
			// not emitted with the store-currency price mislabelled.
			if ( null === $converted ) {
				return;
			}

			$price = $this->apply_tax_for_target_country( (float) $converted );

			/** This filter is documented in src/Product/WCProductAdapter.php */
			$price = apply_filters( 'woocommerce_gla_product_attribute_value_price', $price, $this->wc_product, $this->tax_excluded );

			$this->attributes['price'] = $this->to_money( (float) $price, strtoupper( $this->currency_override ) );
			return;
		}

		if ( '' === $regular_price ) {
			return;
		}

		$price = $this->apply_tax_for_target_country( (float) $regular_price );

		$price = apply_filters( 'woocommerce_gla_product_attribute_value_price', $price, $this->wc_product, $this->tax_excluded );

		$this->attributes['price'] = $this->to_money( (float) $price, get_woocommerce_currency() );
	}

	/**
	 * Apply tax to a price amount per the target country's own rate.
	 *
	 * Product sync runs in a background context where WooCommerce's price
	 * helpers resolve the tax location to the store base address, never the
	 * entry's target country, so the rate is looked up for the target country
	 * directly. A country with no rate row in the tax tables yields zero tax,
	 * matching how WooCommerce treats an unconfigured location.
	 *
	 * @param float $price Price amount in the entry's currency, as entered
	 *                     (inclusive of the store base rate when the store
	 *                     enters prices inclusive of tax).
	 *
	 * @return float
	 */
	protected function apply_tax_for_target_country( float $price ): float {
		if ( ! $this->wc_product->is_taxable() ) {
			return $price;
		}

		$base_location = wc_get_base_location();

		// Use WooCommerce's complete location and filters for the base country.
		if ( $this->target_country === ( $base_location['country'] ?? '' ) ) {
			// The entered price already contains the base-country tax.
			if ( wc_prices_include_tax() && ! $this->tax_excluded ) {
				return round( $price, wc_get_price_decimals() );
			}

			$price = $this->tax_excluded
				? wc_get_price_excluding_tax( $this->wc_product, [ 'price' => $price ] )
				: wc_get_price_including_tax( $this->wc_product, [ 'price' => $price ] );

			return round( (float) $price, wc_get_price_decimals() );
		}

		// Respect WooCommerce's fixed gross price behavior for other locations.
		if (
			wc_prices_include_tax()
			&& ! $this->tax_excluded
			&& ! apply_filters( 'woocommerce_adjust_non_base_location_prices', true )
		) {
			return round( $price, wc_get_price_decimals() );
		}

		// Remove base tax using WooCommerce's location and extension filters.
		$price = (float) wc_get_price_excluding_tax( $this->wc_product, [ 'price' => $price ] );

		if ( $this->tax_excluded ) {
			return round( $price, wc_get_price_decimals() );
		}

		$rates = WC_Tax::get_rates_from_location(
			$this->wc_product->get_tax_class(),
			[ $this->target_country, '', '', '' ]
		);
		$taxes = WC_Tax::calc_tax( $price, $rates, false );

		$taxes_total = 'yes' === get_option( 'woocommerce_tax_round_at_subtotal' )
			? array_sum( $taxes )
			: array_sum( array_map( 'wc_round_tax_total', $taxes ) );

		return round( $price + $taxes_total, wc_get_price_decimals() );
	}

	/**
	 * Map the sale price and sale price effective date, applying the target
	 * country's tax inclusion/exclusion rules.
	 *
	 * With a currency override set, the sale price is always the converted
	 * value (WPML conversion when available, otherwise the market's fixed
	 * exchange rate); when no converted value is available the sale price is
	 * left unset, so a store-currency amount is never submitted under a
	 * non-store-currency feed label. A sale that has already ended is never
	 * converted or sent, and the effective dates come from the base product.
	 */
	protected function map_sale_price(): void {
		// Grab the sale price of the base product. Some plugins (Dynamic pricing as an
		// example) filter the active price, but not the sale price. If the active price
		// < the regular price treat it as a sale price.
		$regular_price = $this->wc_product->get_regular_price();
		$sale_price    = $this->wc_product->get_sale_price();
		$active_price  = $this->wc_product->get_price();
		if (
			( empty( $sale_price ) && $active_price < $regular_price ) ||
			( ! empty( $sale_price ) && $active_price < $sale_price )
		) {
			$sale_price = $active_price;
		}

		if ( '' === $sale_price ) {
			return;
		}

		// If the sale price dates no longer apply, make sure we don't include a sale price.
		$now                 = new WC_DateTime();
		$sale_price_end_date = $this->wc_product->get_date_on_sale_to();
		if ( ! empty( $sale_price_end_date ) && $sale_price_end_date < $now ) {
			return;
		}

		if ( '' !== $this->currency_override ) {
			$converted = null !== $this->wpml
				? $this->wpml->get_product_sale_price_in_currency( $this->wc_product, $this->currency_override )
				: null;

			if ( null === $converted && $this->exchange_rate > 0 ) {
				$converted = (float) $sale_price * $this->exchange_rate;
			}

			// No sale price in the override currency: leave it unset so a
			// store-currency amount is never emitted under this feed label.
			if ( null === $converted ) {
				return;
			}

			$sale_price = $converted;
		}

		$sale_price = $this->apply_tax_for_target_country( (float) $sale_price );

		/** This filter is documented in src/Product/WCProductAdapter.php */
		$sale_price = apply_filters( 'woocommerce_gla_product_attribute_value_sale_price', $sale_price, $this->wc_product, $this->tax_excluded );

		$this->attributes['salePrice'] = $this->to_money( (float) $sale_price, $this->effective_currency() );

		$effective_date = $this->get_sale_price_effective_date();
		if ( null !== $effective_date ) {
			$this->attributes['salePriceEffectiveDate'] = $effective_date;
		}
	}

	/**
	 * Return the sale effective dates for the WooCommerce product as a Merchant API
	 * Interval (`startTime`/`endTime` RFC3339 timestamps), omitting either bound when
	 * unset. Date-branch logic ported from WCProductAdapter::get_wc_product_sale_price_effective_date,
	 * except that a missing start date uses the product's creation date instead of now.
	 *
	 * @return array|null
	 */
	protected function get_sale_price_effective_date(): ?array {
		$start_date = $this->wc_product->get_date_on_sale_from();
		$end_date   = $this->wc_product->get_date_on_sale_to();

		$now = new WC_DateTime();
		// if we have a sale end date in the future, but no start date, start the sale at the product's
		// creation date so the payload and its sync hash stay the same between syncs.
		if (
			! empty( $end_date ) &&
			$end_date > $now &&
			empty( $start_date )
		) {
			$start_date = $this->get_stable_sale_start_date( $now );
		}
		// if we have a sale start date in the past, but no end date, do not include the start date.
		if (
			! empty( $start_date ) &&
			$start_date < $now &&
			empty( $end_date )
		) {
			$start_date = null;
		}
		// if we have a start date in the future, but no end date, assume a one-day sale.
		if (
			! empty( $start_date ) &&
			$start_date > $now &&
			empty( $end_date )
		) {
			$end_date = clone $start_date;
			$end_date->add( new DateInterval( 'P1D' ) );
		}

		if ( empty( $start_date ) && empty( $end_date ) ) {
			return null;
		}

		$effective_date = [];
		if ( ! empty( $start_date ) ) {
			$effective_date['startTime'] = (string) $start_date;
		}
		if ( ! empty( $end_date ) ) {
			$effective_date['endTime'] = (string) $end_date;
		}

		return $effective_date;
	}

	/**
	 * Return the creation date of the product, or of its parent for a variation without one,
	 * to start a sale that has no start date. Falls back to now when that date is missing, not a date, or in the future.
	 *
	 * @param WC_DateTime $now
	 *
	 * @return WC_DateTime
	 */
	private function get_stable_sale_start_date( WC_DateTime $now ): WC_DateTime {
		$created = $this->wc_product->get_date_created();
		if ( ! $created instanceof WC_DateTime && $this->parent_wc_product instanceof WC_Product ) {
			$created = $this->parent_wc_product->get_date_created();
		}

		if ( ! $created instanceof WC_DateTime || $created > $now ) {
			return $now;
		}

		return $created;
	}

	/**
	 * Map the product's categories to the productTypes attribute (capped at 10),
	 * ported from WCProductAdapter::map_product_categories.
	 */
	protected function map_product_types(): void {
		$product_types = [];
		foreach ( array_unique( $this->product_category_ids ) as $category_id ) {
			if ( ! is_int( $category_id ) ) {
				continue;
			}

			$path = $this->category_path( $category_id );
			if ( '' !== $path ) {
				$product_types[] = $path;
			}
		}

		if ( ! empty( $product_types ) ) {
			$this->attributes['productTypes'] = array_slice( $product_types, 0, 10 );
		}
	}

	/**
	 * Build the "Parent > Child" category path for a category term id.
	 *
	 * @param int $category_id
	 *
	 * @return string
	 */
	protected function category_path( int $category_id ): string {
		$names = [];
		do {
			$term = get_term_by( 'id', $category_id, 'product_cat', 'ARRAY_A' );
			if ( ! $term ) {
				break;
			}

			$names[]     = $term['name'];
			$category_id = (int) $term['parent'];
		} while ( ! empty( $term['parent'] ) );

		return implode( ' > ', array_reverse( $names ) );
	}

	/**
	 * Map the shipping attributes.
	 */
	protected function map_shipping(): void {
		$is_virtual = $this->is_virtual();

		$countries = array_values( array_unique( array_filter( array_merge( [ $this->target_country ], $this->shipping_countries ) ) ) );

		$shipping = [];
		foreach ( $countries as $country ) {
			$entry = [ 'country' => $country ];

			// Virtual products override any country shipping cost with zero.
			if ( $is_virtual ) {
				$entry['price'] = $this->to_money( 0.0, $this->effective_currency() );
			}

			$shipping[] = $entry;
		}

		if ( ! empty( $shipping ) ) {
			$this->attributes['shipping'] = $shipping;
		}

		// Dimensions, weight and label only apply to physical products.
		if ( $is_virtual ) {
			return;
		}

		$this->map_shipping_dimensions();
		$this->map_shipping_weight();

		$shipping_class = $this->wc_product->get_shipping_class();
		if ( ! empty( $shipping_class ) ) {
			$this->attributes['shippingLabel'] = $shipping_class;
		}
	}

	/**
	 * Map the shipping dimensions when length, width and height are all set.
	 */
	protected function map_shipping_dimensions(): void {
		$unit = apply_filters( 'woocommerce_gla_dimension_unit', get_option( 'woocommerce_dimension_unit' ) );
		if ( ! in_array( $unit, [ 'in', 'cm' ], true ) ) {
			$unit = 'cm';
		}

		$length = wc_get_dimension( (float) $this->wc_product->get_length(), $unit );
		$width  = wc_get_dimension( (float) $this->wc_product->get_width(), $unit );
		$height = wc_get_dimension( (float) $this->wc_product->get_height(), $unit );

		if ( $length > 0 && $width > 0 && $height > 0 ) {
			$this->attributes['shippingLength'] = [
				'value' => $length,
				'unit'  => $unit,
			];
			$this->attributes['shippingWidth']  = [
				'value' => $width,
				'unit'  => $unit,
			];
			$this->attributes['shippingHeight'] = [
				'value' => $height,
				'unit'  => $unit,
			];
		}
	}

	/**
	 * Map the shipping weight.
	 */
	protected function map_shipping_weight(): void {
		$weight = (float) $this->wc_product->get_weight();
		if ( $weight <= 0 ) {
			return;
		}

		$unit = apply_filters( 'woocommerce_gla_weight_unit', get_option( 'woocommerce_weight_unit' ) );
		if ( ! in_array( $unit, [ 'g', 'lbs', 'oz' ], true ) ) {
			$unit = 'g';
		}

		$weight = wc_get_weight( $weight, $unit );

		// Google Merchant Center uses lb rather than lbs.
		if ( 'lbs' === $unit ) {
			$unit = 'lb';
		}

		$this->attributes['shippingWeight'] = [
			'value' => $weight,
			'unit'  => $unit,
		];
	}

	/**
	 * Whether the product is virtual.
	 *
	 * @return bool
	 */
	protected function is_virtual(): bool {
		$is_virtual = $this->wc_product->is_virtual();

		/** This filter is documented in src/Product/WCProductAdapter.php */
		$is_virtual = apply_filters( 'woocommerce_gla_product_property_value_is_virtual', $is_virtual, $this->wc_product );

		return false !== $is_virtual;
	}

	/**
	 * Map the per-product Google attribute values (brand, gtin, color, size, etc.).
	 */
	protected function map_gla_attributes(): void {
		foreach ( $this->gla_attributes as $attribute_id => $value ) {
			if ( ! in_array( $attribute_id, self::SUPPORTED_ATTRIBUTES, true ) ) {
				continue;
			}

			/** This filter is documented in src/Product/WCProductAdapter.php */
			$value = apply_filters( "woocommerce_gla_product_attribute_value_{$attribute_id}", $value, $this->wc_product );

			if ( null === $value || '' === $value ) {
				continue;
			}

			$this->set_attribute( $attribute_id, $value );
		}
	}

	/**
	 * Apply the custom attribute mapping rules, resolving each rule's source value
	 * for products that match the rule's category conditions.
	 */
	protected function map_attribute_mapping_rules(): void {
		foreach ( $this->mapping_rules as $rule ) {
			$attribute_id = $rule['attribute'] ?? '';
			if ( ! in_array( $attribute_id, self::SUPPORTED_ATTRIBUTES, true ) ) {
				continue;
			}

			if ( ! $this->rule_match_conditions( $rule ) ) {
				continue;
			}

			/** This filter is documented in src/Product/WCProductAdapter.php */
			$value = apply_filters(
				"woocommerce_gla_product_attribute_value_{$attribute_id}",
				$this->get_source( (string) ( $rule['source'] ?? '' ) ),
				$this->wc_product
			);

			if ( null === $value || '' === $value ) {
				continue;
			}

			$this->set_attribute( $attribute_id, $value );
		}
	}

	/**
	 * Whether the product matches a mapping rule's category conditions.
	 *
	 * @param array $rule
	 *
	 * @return bool
	 */
	protected function rule_match_conditions( array $rule ): bool {
		$condition_type = $rule['category_condition_type'] ?? '';

		if ( AttributeMappingHelper::CATEGORY_CONDITION_TYPE_ALL === $condition_type ) {
			return true;
		}

		$categories   = $this->with_category_ids_in_current_language( explode( ',', (string) ( $rule['categories'] ?? '' ) ) );
		$category_ids = array_map( 'strval', $this->product_category_ids );
		$contains     = ! empty( array_intersect( $categories, $category_ids ) );

		if ( AttributeMappingHelper::CATEGORY_CONDITION_TYPE_ONLY === $condition_type ) {
			return $contains;
		}

		return ! $contains;
	}

	/**
	 * Get the category IDs of a mapping rule, with what each of them is in the current language.
	 *
	 * A rule stores the IDs of the categories it was saved with. With WPML's "Adjust IDs for
	 * multilingual functionality" setting, a term lookup answers with the translation in the
	 * current language, which is the product's language while the product is adapted. So a rule
	 * on a category also covers the products in a translation of that category. Without WPML,
	 * or with that setting off, the lookup answers with the same term.
	 *
	 * @param string[] $category_ids The category IDs stored in the rule.
	 *
	 * @return string[]
	 */
	private function with_category_ids_in_current_language( array $category_ids ): array {
		$ids = $category_ids;
		foreach ( $category_ids as $category_id ) {
			$term = is_numeric( $category_id ) ? get_term( (int) $category_id, 'product_cat' ) : null;
			if ( $term instanceof WP_Term ) {
				$ids[] = (string) $term->term_id;
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Resolve a mapping rule source to its value: a product field, taxonomy term,
	 * custom attribute, or a static value.
	 *
	 * @param string $source
	 *
	 * @return string
	 */
	protected function get_source( string $source ): string {
		$separator = strpos( $source, ':' );
		if ( false === $separator ) {
			return $source;
		}

		$type  = substr( $source, 0, $separator );
		$value = substr( $source, $separator + 1 );

		switch ( $type ) {
			case 'product':
				return $this->get_product_field( $value );
			case 'taxonomy':
				return $this->get_product_taxonomy( $value );
			case 'attribute':
				return $this->get_custom_attribute( $value );
			default:
				return $source;
		}
	}

	/**
	 * Get a core product field value for a mapping rule source.
	 *
	 * @param string $field
	 *
	 * @return string
	 */
	protected function get_product_field( string $field ): string {
		if ( 'weight_with_unit' === $field ) {
			$weight = $this->wc_product->get_weight();
			return $weight ? $weight . ' ' . get_option( 'woocommerce_weight_unit' ) : '';
		}

		$getter = 'get_' . $field;
		if ( is_callable( [ $this->wc_product, $getter ] ) ) {
			$value = $this->wc_product->$getter();
			return is_scalar( $value ) ? (string) $value : '';
		}

		return '';
	}

	/**
	 * Get the first taxonomy term value for a mapping rule source.
	 *
	 * @param string $taxonomy
	 *
	 * @return string
	 */
	protected function get_product_taxonomy( string $taxonomy ): string {
		if ( $this->is_variation() ) {
			$values = $this->wc_product->get_attribute( $taxonomy );

			if ( ! $values ) {
				$values = $this->get_taxonomy_term_names( $this->wc_product->get_id(), $taxonomy );
			}

			if ( ! $values && $this->parent_wc_product instanceof WC_Product ) {
				$values = $this->parent_wc_product->get_attribute( $taxonomy );
				if ( ! $values ) {
					$values = $this->get_taxonomy_term_names( $this->parent_wc_product->get_id(), $taxonomy );
				}
			}

			if ( is_string( $values ) ) {
				$values = explode( ', ', $values );
			}
		} else {
			$values = $this->get_taxonomy_term_names( $this->wc_product->get_id(), $taxonomy );
		}

		if ( empty( $values ) || is_wp_error( $values ) ) {
			return '';
		}

		return (string) $values[0];
	}

	/**
	 * Get the term names for a product taxonomy.
	 *
	 * @param int    $product_id
	 * @param string $taxonomy
	 *
	 * @return string[]
	 */
	protected function get_taxonomy_term_names( int $product_id, string $taxonomy ): array {
		$terms = wc_get_product_terms( $product_id, $taxonomy );

		return wp_list_pluck( $terms, 'name' );
	}

	/**
	 * Get the first custom attribute or meta value for a mapping rule source.
	 *
	 * @param string $attribute_name
	 *
	 * @return string
	 */
	protected function get_custom_attribute( string $attribute_name ): string {
		$value = $this->wc_product->get_attribute( $attribute_name );

		if ( ! $value ) {
			$value = $this->wc_product->get_meta( $attribute_name );
		}

		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$values = array_filter( array_map( 'trim', explode( WC_DELIMITER, (string) $value ) ) );

		return empty( $values ) ? '' : (string) reset( $values );
	}

	/**
	 * Apply the attribute-values override filter, which takes precedence over every
	 * other attribute mapping.
	 */
	protected function override_attributes(): void {
		/**
		 * Filters the attribute values to override on the Merchant API product input.
		 *
		 * Merchant API counterpart of the same filter in WCProductAdapter. Note: the
		 * third parameter is now a WCProductInputAdapter (Merchant API) rather than a
		 * WCProductAdapter (Content API), and overrides must use Merchant API attribute
		 * keys and value shapes.
		 *
		 * Returned keys must be Merchant API product attributes, as allowed by the
		 * `woocommerce_gla_product_input_attribute_keys` filter. The Content API keys
		 * `sizes`, `gtin` and `sizeType` are translated to `size` (first entry), `gtins`
		 * and `sizeTypes`; a Merchant API key returned alongside its Content API
		 * equivalent takes precedence. Every other key is dropped, and each translated
		 * or dropped key is reported through `woocommerce_gla_debug_message`.
		 *
		 * The adapter answers Content API-style camelCase `get*` read accessors (e.g.
		 * `getLink()`, `getTitle()`, `getOfferId()`), which return Merchant API value shapes
		 * (e.g. money as `amountMicros`/`currencyCode`). The accessors are visible to
		 * `is_callable()` but not `method_exists()`, and a misspelled getter returns null.
		 *
		 * @param array                 $overrides  Attribute values keyed by Merchant API attribute key.
		 * @param WC_Product            $wc_product The WooCommerce product.
		 * @param WCProductInputAdapter $adapter    The product input adapter.
		 */
		$overrides = apply_filters( 'woocommerce_gla_product_attribute_values', [], $this->wc_product, $this );

		if ( empty( $overrides ) || ! is_array( $overrides ) ) {
			return;
		}

		$allowed_keys = $this->get_product_attribute_keys();
		$valid        = [];
		$outcomes     = [];

		foreach ( $overrides as $key => $value ) {
			$key = (string) $key;

			if ( isset( $allowed_keys[ $key ] ) ) {
				$valid[ $key ] = $value;
				continue;
			}

			if ( ! isset( self::CONTENT_API_ATTRIBUTE_KEYS[ $key ] ) ) {
				$outcomes[ $key ] = 'dropped: not a Merchant API product attribute';
				continue;
			}

			$mapi_key = self::CONTENT_API_ATTRIBUTE_KEYS[ $key ];
			if ( array_key_exists( $mapi_key, $overrides ) ) {
				$outcomes[ $key ] = sprintf( 'dropped: superseded by %s', $mapi_key );
				continue;
			}

			$outcomes[ $key ] = 'sizes' === $key
				? $this->translate_sizes_override( $value )
				: $this->translate_scalar_override( $key, $value );
		}

		$this->attributes = array_merge( $this->attributes, $valid );

		foreach ( $outcomes as $key => $outcome ) {
			do_action(
				'woocommerce_gla_debug_message',
				sprintf( 'Attribute override "%s" for product (ID: %s) %s.', $key, $this->wc_product->get_id(), $outcome ),
				__METHOD__
			);
		}
	}

	/**
	 * Get the Merchant API product attribute keys allowed on the product input, as array keys.
	 *
	 * @return array
	 */
	protected function get_product_attribute_keys(): array {
		/**
		 * Filters the Merchant API product attribute keys the attribute-values override
		 * filter may set. Keys outside this list are dropped from the product input.
		 *
		 * @param string[] $keys Merchant API product attribute keys.
		 *
		 * @since 3.10.0
		 */
		$keys = apply_filters( 'woocommerce_gla_product_input_attribute_keys', self::PRODUCT_ATTRIBUTE_KEYS );

		if ( ! is_array( $keys ) ) {
			$keys = self::PRODUCT_ATTRIBUTE_KEYS;
		}

		return array_fill_keys( array_filter( $keys, 'is_string' ), true );
	}

	/**
	 * Translate a Content API `sizes` override to the Merchant API `size`, which takes one value.
	 *
	 * @param mixed $value A size string, or a list of sizes.
	 *
	 * @return string The outcome to report.
	 */
	protected function translate_sizes_override( $value ): string {
		$size = is_array( $value ) ? reset( $value ) : $value;

		if ( ! is_string( $size ) || '' === $size ) {
			return 'dropped: value is not a non-empty string';
		}

		$this->set_attribute( 'size', $size );

		$unsent = is_array( $value ) ? array_slice( $value, 1 ) : [];
		if ( empty( $unsent ) ) {
			return 'translated to size';
		}

		return sprintf( 'translated to size; entries not sent: %s', wp_json_encode( array_values( $unsent ) ) );
	}

	/**
	 * Translate a scalar Content API override (`gtin`, `sizeType`) to its Merchant API key.
	 *
	 * @param string $key   Content API attribute key.
	 * @param mixed  $value Override value.
	 *
	 * @return string The outcome to report.
	 */
	protected function translate_scalar_override( string $key, $value ): string {
		if ( ! is_scalar( $value ) || is_bool( $value ) ) {
			return 'dropped: value is not a string or number';
		}

		$this->set_attribute( $key, $value );

		return sprintf( 'translated to %s', self::CONTENT_API_ATTRIBUTE_KEYS[ $key ] );
	}

	/**
	 * Set a single Google attribute, mapping it to its MAPI key and type.
	 *
	 * @param string $attribute_id
	 * @param mixed  $value
	 */
	protected function set_attribute( string $attribute_id, $value ): void {
		switch ( $attribute_id ) {
			case 'gtin':
				$this->attributes['gtins'] = [ (string) $value ];
				break;
			case 'sizeType':
				$this->attributes['sizeTypes'] = [ (string) $value ];
				break;
			case 'multipack':
				$this->attributes['multipack'] = (string) (int) $value;
				break;
			case 'isBundle':
			case 'adult':
				$this->attributes[ $attribute_id ] = wc_string_to_bool( $value );
				break;
			default:
				$this->attributes[ $attribute_id ] = (string) $value;
		}
	}

	/**
	 * Map the WooCommerce core global unique id (GTIN) when available. Ported from WCProductAdapter.
	 */
	protected function map_gtin(): void {
		// Core global unique ID field was added in WC 9.2.
		if ( ! method_exists( $this->wc_product, 'get_global_unique_id' ) ) {
			return;
		}

		$gtin = preg_replace( '/[^0-9]/', '', (string) $this->wc_product->get_global_unique_id() );
		if ( ! empty( $gtin ) ) {
			$this->attributes['gtins'] = [ $gtin ];
		}
	}

	/**
	 * Map the WooCommerce core MPN when available. Mirrors WCProductAdapter::map_mpn().
	 *
	 * @since 3.14.0
	 */
	protected function map_mpn(): void {
		$mpn = CoreMpnUtility::get_core_mpn( $this->wc_product );
		if ( null !== $mpn ) {
			$this->attributes['mpn'] = $mpn;
		}
	}

	/**
	 * Whether tax should be excluded from the price for this product's market.
	 *
	 * @return bool
	 */
	protected function resolve_tax_excluded(): bool {
		$tax_excluded = in_array( $this->target_country, [ 'US', 'CA' ], true );

		return boolval( apply_filters( 'woocommerce_gla_tax_excluded', $tax_excluded ) );
	}

	/**
	 * The currency this product input is priced in: the override when set, the store currency otherwise.
	 *
	 * @return string
	 */
	protected function effective_currency(): string {
		return '' !== $this->currency_override ? strtoupper( $this->currency_override ) : get_woocommerce_currency();
	}

	/**
	 * Convert a decimal amount and currency into a MAPI money value.
	 *
	 * @param float  $value
	 * @param string $currency
	 *
	 * @return array
	 */
	protected function to_money( float $value, string $currency ): array {
		return [
			'amountMicros' => (string) (int) round( $value * 1000000 ),
			'currencyCode' => $currency,
		];
	}

	/**
	 * @return bool
	 */
	protected function is_variation(): bool {
		return $this->wc_product instanceof WC_Product_Variation;
	}

	/**
	 * Resolve a Content API product property against the adapter's current state.
	 *
	 * Properties named differently in the Merchant API return the Content API shape.
	 *
	 * @param string $property Content API property name, e.g. `link`.
	 *
	 * @return mixed
	 */
	protected function resolve_content_api_property( string $property ) {
		switch ( $property ) {
			case 'offerId':
				return $this->offer_id;
			case 'contentLanguage':
				return $this->content_language;
			case 'feedLabel':
				return $this->feed_label;
			case 'targetCountry':
				return $this->target_country;
			case 'customAttributes':
				return $this->custom_attributes;
			case 'gtin':
				return $this->attributes['gtins'][0] ?? null;
			case 'sizeType':
				return $this->attributes['sizeTypes'][0] ?? null;
			case 'sizes':
				return isset( $this->attributes['size'] ) ? [ $this->attributes['size'] ] : null;
			default:
				return $this->attributes[ $property ] ?? null;
		}
	}
}
