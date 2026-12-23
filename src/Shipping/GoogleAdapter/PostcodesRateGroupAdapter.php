<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter;

use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\LocationRate;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostcodesRateGroupAdapter
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Shipping
 *
 * @since   2.1.0
 */
class PostcodesRateGroupAdapter extends AbstractRateGroupAdapter {

	/**
	 * The row header Google reads as every location of the country that no other row of the table names.
	 * It must be the last header of a table.
	 *
	 * @since x.x.x
	 */
	protected const ALL_OTHER_LOCATIONS = 'all other locations';

	/**
	 * Map the location rates onto a table keyed by postcode region ids.
	 *
	 * A rate whose location has no postcode region is the rate for the rest of the country. It becomes the last row
	 * of the table, wherever it is in the given rates, and only the first such rate is used.
	 *
	 * @param LocationRate[] $location_rates
	 * @param string         $currency
	 *
	 * @return void
	 *
	 * @since x.x.x A rate without a postcode region is mapped as the last row.
	 */
	protected function map_location_rates( array $location_rates, string $currency ): void {
		$postal_codes        = [];
		$rows                = [];
		$other_locations_row = null;
		foreach ( $location_rates as $location_rate ) {
			$row    = [ 'cells' => [ $this->create_value( (float) $location_rate->get_shipping_rate()->get_rate(), $currency ) ] ];
			$region = $location_rate->get_location()->get_shipping_region();
			if ( empty( $region ) ) {
				$other_locations_row = $other_locations_row ?? $row;
				continue;
			}

			$postcode_name                  = $region->get_id();
			$postal_codes[ $postcode_name ] = $postcode_name;

			$rows[ $postcode_name ] = $row;
		}

		$postal_codes = array_values( $postal_codes );
		$rows         = array_values( $rows );

		if ( null !== $other_locations_row ) {
			$postal_codes[] = self::ALL_OTHER_LOCATIONS;
			$rows[]         = $other_locations_row;
		}

		$this->rate_group['mainTable'] = [
			'rowHeaders' => [ 'postalCodeGroupNames' => $postal_codes ],
			'rows'       => $rows,
		];
	}
}
