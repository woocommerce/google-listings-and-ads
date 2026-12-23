<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Class CountryZone
 *
 * A WooCommerce shipping zone as one country sees it: how the zone names the country, the zone's postcode entries,
 * and the shipping rates the sync can read from the zone.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Shipping
 *
 * @since x.x.x
 */
class CountryZone {

	/**
	 * The zone names the country itself, or its continent.
	 */
	public const SCOPE_COUNTRY = 'country';

	/**
	 * The zone names one or more states of the country, and not the country or its continent.
	 */
	public const SCOPE_STATE = 'state';

	/**
	 * The zone names no country, continent or state, so WooCommerce can match it to an address in any country.
	 */
	public const SCOPE_ANY = 'any';

	/**
	 * @var string
	 */
	protected $scope;

	/**
	 * @var PostcodeRange[]
	 */
	protected $postcode_ranges;

	/**
	 * @var ShippingRate[]
	 */
	protected $shipping_rates;

	/**
	 * CountryZone constructor.
	 *
	 * @param string          $scope           One of the SCOPE_ constants.
	 * @param PostcodeRange[] $postcode_ranges The postcode entries of the zone, as WooCommerce stores them.
	 * @param ShippingRate[]  $shipping_rates  The shipping rates of the zone.
	 */
	public function __construct( string $scope, array $postcode_ranges, array $shipping_rates ) {
		$this->scope           = $scope;
		$this->postcode_ranges = $postcode_ranges;
		$this->shipping_rates  = $shipping_rates;
	}

	/**
	 * @return string One of the SCOPE_ constants.
	 */
	public function get_scope(): string {
		return $this->scope;
	}

	/**
	 * @return PostcodeRange[]
	 */
	public function get_postcode_ranges(): array {
		return $this->postcode_ranges;
	}

	/**
	 * @return ShippingRate[]
	 */
	public function get_shipping_rates(): array {
		return $this->shipping_rates;
	}
}
