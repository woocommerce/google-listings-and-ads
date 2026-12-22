<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Shipping;

use JsonSerializable;

defined( 'ABSPATH' ) || exit;

/**
 * Class ShippingRate
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Shipping
 *
 * @since 2.1.0
 */
class ShippingRate implements JsonSerializable {

	/**
	 * @var float
	 */
	protected $rate;

	/**
	 * @var float|null
	 */
	protected $min_order_amount;

	/**
	 * @var array
	 */
	protected $applicable_classes = [];

	/**
	 * Codes of the countries the rate is limited to. The rate applies to every country of its shipping zone when empty.
	 *
	 * @var string[]
	 *
	 * @since x.x.x
	 */
	protected $applicable_countries = [];

	/**
	 * ShippingRate constructor.
	 *
	 * @param float $rate The shipping cost in store currency.
	 */
	public function __construct( float $rate ) {
		// Google only accepts rates with two decimal places.
		// We avoid using wc_format_decimal or number_format_i18n because these functions format numbers according to locale settings, which may include thousands separators and different decimal separators.
		// At this stage, we want to ensure the number is formatted strictly as a float, with no thousands separators and a dot as the decimal separator.
		$this->rate = (float) number_format( $rate, 2 );
	}

	/**
	 * @return float
	 */
	public function get_rate(): float {
		return $this->rate;
	}

	/**
	 * @param float $rate
	 *
	 * @return ShippingRate
	 */
	public function set_rate( float $rate ): ShippingRate {
		$this->rate = $rate;

		return $this;
	}

	/**
	 * Returns whether the shipping rate is free.
	 *
	 * @return bool
	 */
	public function is_free(): bool {
		return 0.0 === $this->get_rate();
	}

	/**
	 * @return float|null
	 */
	public function get_min_order_amount(): ?float {
		return $this->min_order_amount;
	}

	/**
	 * @param float|null $min_order_amount
	 */
	public function set_min_order_amount( ?float $min_order_amount ): void {
		$this->min_order_amount = $min_order_amount;
	}

	/**
	 * Returns whether the shipping rate has a minimum order amount constraint.
	 *
	 * @return bool
	 */
	public function has_min_order_amount(): bool {
		return ! is_null( $this->get_min_order_amount() );
	}

	/**
	 * @return string[]
	 */
	public function get_applicable_classes(): array {
		return $this->applicable_classes;
	}

	/**
	 * @param string[] $applicable_classes
	 *
	 * @return ShippingRate
	 */
	public function set_applicable_classes( array $applicable_classes ): ShippingRate {
		$this->applicable_classes = $applicable_classes;

		return $this;
	}

	/**
	 * Returns the codes of the countries the rate is limited to, or an empty array when it applies to every country
	 * of its shipping zone.
	 *
	 * @return string[]
	 *
	 * @since x.x.x
	 */
	public function get_applicable_countries(): array {
		return $this->applicable_countries;
	}

	/**
	 * Limits the rate to some of the countries of its shipping zone.
	 *
	 * This can't add countries that the shipping zone doesn't cover.
	 *
	 * @param string[] $applicable_countries ISO 3166-1 alpha-2 country codes. An empty array removes the limit.
	 *
	 * @return ShippingRate
	 *
	 * @since x.x.x
	 */
	public function set_applicable_countries( array $applicable_countries ): ShippingRate {
		$this->applicable_countries = array_map( 'strtoupper', array_map( 'strval', array_values( $applicable_countries ) ) );

		return $this;
	}

	/**
	 * Returns whether the rate applies to the given country, as far as its country limit is concerned.
	 *
	 * @param string $country_code
	 *
	 * @return bool
	 *
	 * @since x.x.x
	 */
	public function applies_to_country( string $country_code ): bool {
		return empty( $this->applicable_countries ) || in_array( strtoupper( $country_code ), $this->applicable_countries, true );
	}

	/**
	 * Specify data which should be serialized to JSON
	 */
	public function jsonSerialize(): array {
		return [
			'rate' => $this->get_rate(),
		];
	}
}
