<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter;

use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\CountryRatesCollection;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\CountryZone;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\LocationRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeRange;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeTableRatesCollection;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingLocation;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRegion;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostcodeZonesResolver
 *
 * Decides, for one country, whether its WooCommerce shipping zones with postcodes are sent to Google as postal code
 * regions, and builds the rates for that.
 *
 * It keeps one rule: an address shows on Google the rate of the zone that the checkout uses for it, or exactly the
 * rate that is sent for it without regions. The checkout uses the first zone, in the order of the zones, that
 * matches an address. So regions are sent only when the zones have this shape:
 * - The last zone that can match the country names it, has no postcodes and has a rate. It serves the rest of the
 *   country, and its rates are the rates that are sent for the country without regions.
 * - Every zone before it has postcodes, and names the country or no place at all.
 * - No rate depends on a shipping class.
 *
 * A zone before the last one becomes a region when it names the country and has a rate. Of its postcode entries,
 * those are sent that have a Google form (see PostcodeRangeConverter) and cannot share an address with an entry of
 * an earlier zone. Every entry, sent or not, keeps its addresses from the zones after it.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter
 *
 * @since x.x.x
 */
final class PostcodeZonesResolver {

	public const REASON_NO_COUNTRY_ZONE         = 'no shipping zone for the whole country, without postcodes and with a rate that can be synced, comes after its zones with postcodes';
	public const REASON_OTHER_ZONE              = 'a shipping zone for a state, or a second zone without postcodes, comes before the zone for the whole country';
	public const REASON_SHIPPING_CLASS          = 'a shipping rate of its zones depends on a shipping class';
	public const REASON_NEGATIVE_RATE           = 'a shipping zone with postcodes has a negative rate';
	public const REASON_NO_ZONE_FOR_REGION      = 'each shipping zone that names the country and has postcodes has no rate that can be synced, or no postcode that can match an address there';
	public const REASON_NO_REGION               = 'none of the postcodes can be sent: each has no form that Google accepts for the same area, or an earlier zone can take the same addresses';
	public const REASON_TOO_MANY_REGIONS        = 'more than 149 of its shipping zones would become regions';
	public const REASON_TOO_MANY_MINIMUMS       = 'its shipping rates use more than three different minimum order amounts';
	public const REASON_NO_RATE_WITHOUT_MINIMUM = 'one of its shipping zones has no rate for an order below its minimum order amount';

	/**
	 * A rate table at Google holds at most 150 rows, and one row is for the rest of the country.
	 */
	private const MAX_REGIONS = 149;

	/**
	 * Every minimum order amount needs a shipping service of its own, and Google allows 20 services for a country.
	 * Three amounts make four services for each currency of the country.
	 */
	private const MAX_MIN_ORDER_AMOUNTS = 3;

	/**
	 * Returns the rates to send for a country.
	 *
	 * @param CountryRatesCollection $collection The rates that are sent for the country without regions.
	 * @param CountryZone[]          $zones      The zones that can match an address in the country, in the order
	 *                                           WooCommerce matches them.
	 *
	 * @return array {
	 *     @type CountryRatesCollection $collection       The rates to send: a PostcodeTableRatesCollection when
	 *                                                    regions are sent, the given collection otherwise.
	 *     @type string|null            $reason           One of the REASON_ constants when the given collection is
	 *                                                    returned although a zone of the country has postcodes.
	 *     @type string[]               $entries_not_sent The postcode entries that are in no region although their
	 *                                                    zone is one, or would be one with them.
	 * }
	 */
	public function resolve( CountryRatesCollection $collection, array $zones ): array {
		$country  = $collection->get_country();
		$location = $this->get_country_location( $collection );

		if ( null === $location || ! PostcodeRangeConverter::has_rules( $country ) || ! $this->has_postcode_zone( $zones ) ) {
			return $this->keep( $collection );
		}

		$country_rates = array_map(
			function ( LocationRate $location_rate ) {
				return $location_rate->get_shipping_rate();
			},
			$collection->get_location_rates()
		);

		$reason = $this->get_shape_problem( $country_rates, $zones );
		if ( null !== $reason ) {
			return $this->keep( $collection, $reason );
		}

		[ $regions, $entries_not_sent ] = $this->get_regions( $country, array_slice( $zones, 0, -1 ) );
		if ( empty( $regions ) ) {
			// When no entry was refused, no zone had both a rate and a postcode of the country.
			return $this->keep( $collection, empty( $entries_not_sent ) ? self::REASON_NO_ZONE_FOR_REGION : self::REASON_NO_REGION );
		}
		if ( count( $regions ) > self::MAX_REGIONS ) {
			return $this->keep( $collection, self::REASON_TOO_MANY_REGIONS );
		}

		$min_order_amounts = $this->get_min_order_amounts( array_merge( $country_rates, ...array_column( $regions, 'rates' ) ) );
		if ( count( $min_order_amounts ) > self::MAX_MIN_ORDER_AMOUNTS ) {
			return $this->keep( $collection, self::REASON_TOO_MANY_MINIMUMS );
		}

		$rows   = array_map(
			function ( array $region ) use ( $location ) {
				$shipping_region = new ShippingRegion( ShippingRegion::generate_random_id(), $location->get_country(), $region['postcodes'] );

				return [
					'location' => new ShippingLocation( $location->get_google_id(), $location->get_country(), null, $shipping_region ),
					'rates'    => $region['rates'],
				];
			},
			$regions
		);
		$rows[] = [
			'location' => $location,
			'rates'    => $country_rates,
		];

		// One table without a minimum order amount, and one for each amount.
		$location_rates = [];
		foreach ( array_merge( [ null ], $min_order_amounts ) as $min_order_amount ) {
			foreach ( $rows as $row ) {
				$rate = $this->get_rate_for_order_value( $row['rates'], $min_order_amount );
				if ( null === $rate ) {
					return $this->keep( $collection, self::REASON_NO_RATE_WITHOUT_MINIMUM );
				}

				$location_rates[] = new LocationRate( $row['location'], $rate );
			}
		}

		return [
			'collection'       => new PostcodeTableRatesCollection( $country, $location_rates ),
			'reason'           => null,
			'entries_not_sent' => $entries_not_sent,
		];
	}

	/**
	 * @param CountryRatesCollection $collection
	 * @param string|null            $reason
	 *
	 * @return array The result for a country that is sent without regions.
	 */
	private function keep( CountryRatesCollection $collection, ?string $reason = null ): array {
		return [
			'collection'       => $collection,
			'reason'           => $reason,
			'entries_not_sent' => [],
		];
	}

	/**
	 * Returns the location of the given rates when all of them are for the whole country.
	 *
	 * @param CountryRatesCollection $collection
	 *
	 * @return ShippingLocation|null Null when there is no rate, or a rate for a state or a postcode region.
	 */
	private function get_country_location( CountryRatesCollection $collection ): ?ShippingLocation {
		$location = null;
		foreach ( $collection->get_location_rates() as $location_rate ) {
			if ( ShippingLocation::COUNTRY_AREA !== $location_rate->get_location()->get_applicable_area() ) {
				return null;
			}

			$location = $location ?? $location_rate->get_location();
		}

		return $location;
	}

	/**
	 * Whether the list holds only zones, and one of them names the country and has postcodes.
	 *
	 * @param array $zones
	 *
	 * @return bool
	 */
	private function has_postcode_zone( array $zones ): bool {
		$has_postcode_zone = false;
		foreach ( $zones as $zone ) {
			if ( ! $zone instanceof CountryZone || ! $this->holds_only( $zone->get_postcode_ranges(), PostcodeRange::class ) || ! $this->holds_only( $zone->get_shipping_rates(), ShippingRate::class ) ) {
				return false;
			}

			$has_postcode_zone = $has_postcode_zone || ( CountryZone::SCOPE_COUNTRY === $zone->get_scope() && ! empty( $zone->get_postcode_ranges() ) );
		}

		return $has_postcode_zone;
	}

	/**
	 * @param array  $items
	 * @param string $class_name
	 *
	 * @return bool Whether every item is an object of the class.
	 */
	private function holds_only( array $items, string $class_name ): bool {
		foreach ( $items as $item ) {
			if ( ! $item instanceof $class_name ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Says why the zones of the country do not have the shape that regions need.
	 *
	 * @param ShippingRate[] $country_rates The rates that are sent for the country without regions.
	 * @param CountryZone[]  $zones
	 *
	 * @return string|null One of the REASON_ constants, or null when the shape is right.
	 */
	private function get_shape_problem( array $country_rates, array $zones ): ?string {
		if ( $this->has_shipping_class( $country_rates ) ) {
			return self::REASON_SHIPPING_CLASS;
		}

		$country_zone = array_pop( $zones );
		if ( CountryZone::SCOPE_COUNTRY !== $country_zone->get_scope() || ! empty( $country_zone->get_postcode_ranges() ) || empty( $country_zone->get_shipping_rates() ) ) {
			return self::REASON_NO_COUNTRY_ZONE;
		}

		foreach ( $zones as $zone ) {
			if ( empty( $zone->get_postcode_ranges() ) || ! in_array( $zone->get_scope(), [ CountryZone::SCOPE_COUNTRY, CountryZone::SCOPE_ANY ], true ) ) {
				return self::REASON_OTHER_ZONE;
			}

			if ( CountryZone::SCOPE_COUNTRY !== $zone->get_scope() ) {
				continue;
			}

			if ( $this->has_shipping_class( $zone->get_shipping_rates() ) ) {
				return self::REASON_SHIPPING_CLASS;
			}

			foreach ( $zone->get_shipping_rates() as $rate ) {
				if ( $rate->get_rate() < 0 ) {
					return self::REASON_NEGATIVE_RATE;
				}
			}
		}

		return null;
	}

	/**
	 * @param ShippingRate[] $rates
	 *
	 * @return bool
	 */
	private function has_shipping_class( array $rates ): bool {
		foreach ( $rates as $rate ) {
			if ( ! empty( $rate->get_applicable_classes() ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Walks the zones with postcodes in their order and picks the postcode entries to send.
	 *
	 * @param string        $country
	 * @param CountryZone[] $zones The zones before the zone for the whole country.
	 *
	 * @return array The regions, each with its Google 'postcodes' and its 'rates', then the entries not sent.
	 */
	private function get_regions( string $country, array $zones ): array {
		$regions          = [];
		$entries_not_sent = [];
		$taken_areas      = [];

		foreach ( $zones as $zone ) {
			// A zone that names no place, or has no rate the sync can read, only keeps its addresses from later zones.
			$can_be_region = CountryZone::SCOPE_COUNTRY === $zone->get_scope() && ! empty( $zone->get_shipping_rates() );
			$zone_areas    = [];
			$postcodes     = [];
			$seen          = [];

			foreach ( $zone->get_postcode_ranges() as $range ) {
				$entry = $this->get_entry_text( $range );
				$area  = PostcodeRangeConverter::get_claimed_area( $country, $range );
				if ( isset( $seen[ $entry ] ) || PostcodeRangeConverter::is_empty_area( $area ) ) {
					continue;
				}
				$seen[ $entry ] = true;
				$zone_areas[]   = $area;

				if ( ! $can_be_region ) {
					continue;
				}

				$google_range = PostcodeRangeConverter::to_google_range( $country, $range );
				if ( null === $google_range || $this->is_area_taken( $area, $taken_areas ) ) {
					$entries_not_sent[] = $entry;
					continue;
				}

				$postcodes[ (string) $google_range ] = $google_range;
			}

			// The entries of one zone do not take addresses from each other.
			foreach ( $zone_areas as $area ) {
				$taken_areas[] = $area;
			}

			if ( ! empty( $postcodes ) ) {
				$regions[] = [
					'postcodes' => array_values( $postcodes ),
					'rates'     => $zone->get_shipping_rates(),
				];
			}
		}

		return [ $regions, $entries_not_sent ];
	}

	/**
	 * @param PostcodeRange $range
	 *
	 * @return string The entry as WooCommerce stores it. A range keeps its dots when its end is empty.
	 */
	private function get_entry_text( PostcodeRange $range ): string {
		$end = $range->get_end_code();

		return null === $end ? $range->get_start_code() : $range->get_start_code() . '...' . $end;
	}

	/**
	 * @param array   $area        A claimed area from PostcodeRangeConverter.
	 * @param array[] $taken_areas The claimed areas of the entries of earlier zones.
	 *
	 * @return bool Whether an earlier zone can match an address of the area.
	 */
	private function is_area_taken( array $area, array $taken_areas ): bool {
		foreach ( $taken_areas as $taken_area ) {
			if ( PostcodeRangeConverter::do_areas_overlap( $area, $taken_area ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param ShippingRate[] $rates
	 *
	 * @return float[] The different minimum order amounts of the rates, lowest first.
	 */
	private function get_min_order_amounts( array $rates ): array {
		$amounts = [];
		foreach ( $rates as $rate ) {
			$amount = (float) $rate->get_min_order_amount();
			if ( $amount > 0 ) {
				$amounts[ (string) $amount ] = $amount;
			}
		}
		sort( $amounts );

		return $amounts;
	}

	/**
	 * Returns the lowest of the rates that the checkout offers for an order of the given value.
	 *
	 * @param ShippingRate[] $rates       The rates of one zone.
	 * @param float|null     $order_value A minimum order amount, or null for an order below every minimum.
	 *
	 * @return ShippingRate|null A copy of the rate, with the order value as its minimum order amount. Null when no
	 *                           rate applies.
	 */
	private function get_rate_for_order_value( array $rates, ?float $order_value ): ?ShippingRate {
		$lowest = null;
		foreach ( $rates as $rate ) {
			$min_order_amount = (float) $rate->get_min_order_amount();
			if ( $min_order_amount > 0 && ( null === $order_value || $min_order_amount > $order_value ) ) {
				continue;
			}

			if ( null === $lowest || $rate->get_rate() < $lowest->get_rate() ) {
				$lowest = $rate;
			}
		}

		if ( null === $lowest ) {
			return null;
		}

		// A copy keeps the amount as it is: a new rate would format it again.
		$rate = clone $lowest;
		$rate->set_min_order_amount( $order_value );

		return $rate;
	}
}
