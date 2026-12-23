<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostcodeTableRatesCollection
 *
 * The rates of a country whose postcode regions and country-wide rate belong in the same rate table.
 *
 * A CountryRatesCollection puts the country-wide rate and the postcode regions into two shipping services, and
 * Google shows the lowest cost when two services apply to a shopper. This collection makes one service per minimum
 * order amount instead, with the postcode area, so that each service's rate table holds the regions and, as the rate
 * without a region, the rate for the rest of the country.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Shipping
 *
 * @since x.x.x
 */
class PostcodeTableRatesCollection extends CountryRatesCollection {

	/**
	 * Group the shipping rates by their minimum order amount only.
	 */
	protected function group_rates_by_service(): void {
		if ( isset( $this->services_groups ) ) {
			return;
		}
		$this->services_groups = [];

		foreach ( $this->location_rates as $location_rate ) {
			$min_order_amount = $location_rate->get_shipping_rate()->get_min_order_amount();
			$service_key      = $this->country . ShippingLocation::POSTCODE_AREA . ( $min_order_amount ?? '' );

			if ( ! isset( $this->services_groups[ $service_key ] ) ) {
				$this->services_groups[ $service_key ] = new ServiceRatesCollection(
					$this->country,
					ShippingLocation::POSTCODE_AREA,
					$min_order_amount,
					[]
				);
			}

			$this->services_groups[ $service_key ]->add_location_rate( $location_rate );
		}
	}
}
