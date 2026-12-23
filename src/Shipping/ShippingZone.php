<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Shipping;

use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use WC_Shipping_Zone;

defined( 'ABSPATH' ) || exit;

/**
 * Class ShippingZone
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Shipping
 *
 * @since 1.9.0
 */
class ShippingZone implements Service {

	/**
	 * @var WC
	 */
	protected $wc;

	/**
	 * @var ZoneLocationsParser
	 */
	protected $locations_parser;

	/**
	 * @var ZoneMethodsParser
	 */
	protected $methods_parser;

	/**
	 * @var LocationRatesProcessor
	 */
	protected $rates_processor;

	/**
	 * @var array[][]|null Array of shipping rates for each location.
	 */
	protected $location_rates = null;

	/**
	 * Countries referenced by any WooCommerce shipping zone, whether or not that zone has supported shipping methods.
	 *
	 * Null means the shipping zones have not been parsed for coverage, in which case the "Rest of the World" zone is
	 * never used.
	 *
	 * @var bool[]|null Array keys are country codes.
	 *
	 * @since 3.12.0
	 */
	protected $covered_countries = null;

	/**
	 * Whether a WooCommerce shipping zone without any country, continent or state location exists. Such a zone can
	 * match any country, so the "Rest of the World" zone is never used.
	 *
	 * @var bool
	 *
	 * @since 3.12.0
	 */
	protected $has_catch_all_zone = false;

	/**
	 * @var ShippingRate[]|null Shipping rates of the "Rest of the World" zone, or null if not parsed yet.
	 *
	 * @since 3.12.0
	 */
	protected $rest_of_world_rates = null;

	/**
	 * What each WooCommerce shipping zone names, with its postcode entries and its shipping rates, in the order
	 * WooCommerce matches the zones to an address.
	 *
	 * Null means the shipping zones have not been parsed for it, in which case no zones are listed for a country.
	 *
	 * @var array[]|null
	 *
	 * @since x.x.x
	 */
	protected $zone_summaries = null;

	/**
	 * ShippingZone constructor.
	 *
	 * @param WC                     $wc
	 * @param ZoneLocationsParser    $location_parser
	 * @param ZoneMethodsParser      $methods_parser
	 * @param LocationRatesProcessor $rates_processor
	 */
	public function __construct(
		WC $wc,
		ZoneLocationsParser $location_parser,
		ZoneMethodsParser $methods_parser,
		LocationRatesProcessor $rates_processor
	) {
		$this->wc               = $wc;
		$this->locations_parser = $location_parser;
		$this->methods_parser   = $methods_parser;
		$this->rates_processor  = $rates_processor;
	}

	/**
	 * Gets the shipping countries from the WooCommerce shipping zones.
	 *
	 * Note: This method only returns the countries that have at least one shipping method.
	 *
	 * @return string[]
	 */
	public function get_shipping_countries(): array {
		$this->parse_shipping_zones();

		$countries = array_keys( $this->location_rates );

		return array_values( $countries );
	}

	/**
	 * Get the number of shipping rates enable in WooCommerce.
	 *
	 * The "Rest of the World" zone counts as one, when it has shipping rates and covers at least one country that
	 * WooCommerce ships to.
	 *
	 * @return int
	 */
	public function get_shipping_rates_count(): int {
		$this->parse_shipping_zones();

		$count = count( $this->location_rates ?? [] );
		if ( $this->is_rest_of_world_reachable() ) {
			++$count;
		}

		return $count;
	}

	/**
	 * Checks whether the "Rest of the World" zone adds shipping rates for at least one country that WooCommerce
	 * ships to and no other zone covers.
	 *
	 * @return bool
	 *
	 * @since 3.12.0
	 */
	public function has_rest_of_world_rates(): bool {
		$this->parse_shipping_zones();

		return $this->is_rest_of_world_reachable();
	}

	/**
	 * Returns the available shipping rates for a country and its subdivisions.
	 *
	 * @param string $country_code
	 *
	 * @return LocationRate[]
	 */
	public function get_shipping_rates_for_country( string $country_code ): array {
		$this->parse_shipping_zones();

		$country_location_rates = $this->get_country_location_rates( $country_code );
		if ( empty( $country_location_rates ) ) {
			return [];
		}

		// Process the rates for each country subdivision separately.
		$location_rates = array_map( [ $this->rates_processor, 'process' ], $country_location_rates );

		// Convert the string array keys to integers.
		$country_rates = array_values( $location_rates );

		// Flatten and merge the country shipping rates.
		$country_rates = array_merge( [], ...$country_rates );

		return array_values( $country_rates );
	}

	/**
	 * Returns the available shipping rates for a country.
	 *
	 * If there are separate rates for the country's subdivisions (e.g. state,province, postcode etc.), they will be
	 * grouped by their parent country.
	 *
	 * @param string $country_code
	 *
	 * @return LocationRate[]
	 */
	public function get_shipping_rates_grouped_by_country( string $country_code ): array {
		$this->parse_shipping_zones();

		$country_location_rates = $this->get_country_location_rates( $country_code );
		if ( empty( $country_location_rates ) ) {
			return [];
		}

		// Convert the string array keys to integers.
		$country_rates = array_values( $country_location_rates );

		// Flatten and merge the country shipping rates.
		$country_rates = array_merge( [], ...$country_rates );

		return $this->rates_processor->process( $country_rates );
	}

	/**
	 * Returns the WooCommerce shipping zones that can match an address in a country, in the order WooCommerce
	 * matches them: the zones that name the country, its continent or one of its states, and the zones that name
	 * no country, continent or state at all.
	 *
	 * The rates of each zone are processed the way the rates of a location are.
	 *
	 * @param string $country_code
	 *
	 * @return CountryZone[]|null Null when the zones that WooCommerce matches cannot be worked out: the zones have
	 *                            not been parsed for it, or a callback is hooked on the `woocommerce_get_zone_criteria`
	 *                            or `woocommerce_format_postcode` filter, which can change the zone or the postcode
	 *                            that WooCommerce matches.
	 *
	 * @since x.x.x
	 */
	public function get_country_zones( string $country_code ): ?array {
		if ( has_filter( 'woocommerce_get_zone_criteria' ) || has_filter( 'woocommerce_format_postcode' ) ) {
			return null;
		}

		$this->parse_shipping_zones();
		if ( null === $this->zone_summaries ) {
			return null;
		}

		// The rates processor only reads the rates, so the location is a stand-in.
		$location = new ShippingLocation( 0, $country_code );

		$country_zones = [];
		foreach ( $this->zone_summaries as $summary ) {
			if ( isset( $summary['countries'][ $country_code ] ) ) {
				$scope = CountryZone::SCOPE_COUNTRY;
			} elseif ( isset( $summary['state_countries'][ $country_code ] ) ) {
				$scope = CountryZone::SCOPE_STATE;
			} elseif ( ! $summary['names_area'] ) {
				$scope = CountryZone::SCOPE_ANY;
			} else {
				continue;
			}

			$location_rates = [];
			foreach ( $summary['rates'] as $shipping_rate ) {
				$location_rates[] = new LocationRate( $location, $shipping_rate );
			}

			$shipping_rates = [];
			foreach ( $this->rates_processor->process( $location_rates ) as $location_rate ) {
				$shipping_rates[] = $location_rate->get_shipping_rate();
			}

			$country_zones[] = new CountryZone( $scope, $summary['postcodes'], $shipping_rates );
		}

		return $country_zones;
	}

	/**
	 * Parses the WooCommerce shipping zones.
	 */
	protected function parse_shipping_zones(): void {
		// Don't parse if already parsed.
		if ( null !== $this->location_rates ) {
			return;
		}
		$this->location_rates = [];

		$covered_countries  = [];
		$has_catch_all_zone = false;
		$zone_summaries     = [];

		foreach ( $this->wc->get_shipping_zones() as $zone ) {
			$zone           = $this->wc->get_shipping_zone( $zone['zone_id'] );
			$zone_locations = $this->locations_parser->parse( $zone );
			$shipping_rates = $this->methods_parser->parse( $zone );
			$this->map_rates_to_locations( $shipping_rates, $zone_locations );

			$zone_countries = $this->get_zone_countries( $zone );
			if ( null === $zone_countries ) {
				$has_catch_all_zone = true;
			} else {
				$covered_countries += array_fill_keys( $zone_countries, true );
			}

			$zone_summaries[] = $this->get_zone_summary( $zone, $shipping_rates );
		}

		$this->covered_countries  = $covered_countries;
		$this->has_catch_all_zone = $has_catch_all_zone;
		$this->zone_summaries     = $zone_summaries;
	}

	/**
	 * Returns what a WooCommerce shipping zone names, with its postcode entries and its shipping rates.
	 *
	 * Like get_zone_countries(), this reads the stored (unfiltered) zone locations and compares codes
	 * case-insensitively, as WooCommerce does when it matches a zone to an address.
	 *
	 * @param WC_Shipping_Zone $zone
	 * @param array            $shipping_rates The shipping rates parsed from the zone's methods.
	 *
	 * @return array {
	 *     @type bool[]          $countries       The countries the zone names by country or continent, as keys.
	 *     @type bool[]          $state_countries The countries of the states the zone names, as keys.
	 *     @type bool            $names_area      Whether the zone names a country, a continent or a state.
	 *     @type PostcodeRange[] $postcodes       The postcode entries of the zone.
	 *     @type ShippingRate[]  $rates           The shipping rates of the zone.
	 * }
	 *
	 * @since x.x.x
	 */
	protected function get_zone_summary( WC_Shipping_Zone $zone, array $shipping_rates ): array {
		$summary = [
			'countries'       => [],
			'state_countries' => [],
			'names_area'      => false,
			'postcodes'       => [],
			// A callback on the shipping method filter can return anything as a rate.
			'rates'           => array_values(
				array_filter(
					$shipping_rates,
					function ( $shipping_rate ) {
						return $shipping_rate instanceof ShippingRate;
					}
				)
			),
		];

		foreach ( (array) $zone->get_zone_locations( 'edit' ) as $location ) {
			$type = $location->type ?? '';
			$code = (string) ( $location->code ?? '' );

			switch ( $type ) {
				case 'country':
					$summary['names_area']                       = true;
					$summary['countries'][ strtoupper( $code ) ] = true;
					break;
				case 'continent':
					$summary['names_area'] = true;
					$continents            = $this->wc->get_continents();
					$summary['countries'] += array_fill_keys( $continents[ strtoupper( $code ) ]['countries'] ?? [], true );
					break;
				case 'state':
					$summary['names_area'] = true;
					$summary['state_countries'][ strtoupper( explode( ':', $code )[0] ) ] = true;
					break;
				case 'postcode':
					$summary['postcodes'][] = PostcodeRange::from_string( $code );
					break;
				default:
					break;
			}
		}

		return $summary;
	}

	/**
	 * Returns the countries a WooCommerce shipping zone can match, regardless of its shipping methods.
	 *
	 * This mirrors how WooCommerce matches a zone to a destination: by country, by continent (using WooCommerce's
	 * own continent list), or by state, comparing codes case-insensitively and using the stored (unfiltered) zone
	 * locations. A country is included even when the zone only covers some of its states or postcodes, so that the
	 * "Rest of the World" zone is never used where a real zone may match.
	 *
	 * @param WC_Shipping_Zone $zone
	 *
	 * @return string[]|null The country codes, or null if the zone has no country, continent or state locations and
	 *                       can therefore match any country.
	 *
	 * @since 3.12.0
	 */
	protected function get_zone_countries( WC_Shipping_Zone $zone ): ?array {
		$countries         = [];
		$has_area_location = false;

		foreach ( (array) $zone->get_zone_locations( 'edit' ) as $location ) {
			$type = $location->type ?? '';
			$code = strtoupper( (string) ( $location->code ?? '' ) );

			switch ( $type ) {
				case 'country':
					$has_area_location = true;
					$countries[]       = $code;
					break;
				case 'continent':
					$has_area_location = true;
					$continents        = $this->wc->get_continents();
					$countries         = array_merge( $countries, $continents[ $code ]['countries'] ?? [] );
					break;
				case 'state':
					$has_area_location = true;
					$countries[]       = explode( ':', $code )[0];
					break;
				default:
					break;
			}
		}

		return $has_area_location ? array_values( array_unique( $countries ) ) : null;
	}

	/**
	 * Returns the shipping rates for a country, grouped by location.
	 *
	 * Countries that no WooCommerce shipping zone covers fall back to the "Rest of the World" zone, as they do at
	 * checkout, as long as WooCommerce ships to them.
	 *
	 * @param string $country_code
	 *
	 * @return LocationRate[][] Array of location rates keyed by a location key.
	 *
	 * @since 3.12.0
	 */
	protected function get_country_location_rates( string $country_code ): array {
		if ( ! empty( $this->location_rates[ $country_code ] ) ) {
			return $this->location_rates[ $country_code ];
		}

		if ( ! $this->can_use_rest_of_world( $country_code ) ) {
			return [];
		}

		$rest_of_world_rates = $this->get_rest_of_world_rates();
		if ( empty( $rest_of_world_rates ) ) {
			return [];
		}

		$location = $this->locations_parser->create_location_for_country( $country_code );
		if ( null === $location ) {
			return [];
		}

		$location_rates = [];
		foreach ( $rest_of_world_rates as $shipping_rate ) {
			$location_rates[] = new LocationRate( $location, $shipping_rate );
		}

		return [ (string) $location => $location_rates ];
	}

	/**
	 * Checks whether WooCommerce would use the "Rest of the World" zone for a country: no shipping zone covers it
	 * and WooCommerce ships to it.
	 *
	 * @param string $country_code
	 *
	 * @return bool
	 *
	 * @since 3.12.0
	 */
	protected function can_use_rest_of_world( string $country_code ): bool {
		if ( ! $this->is_rest_of_world_predictable() ) {
			return false;
		}

		if ( isset( $this->covered_countries[ $country_code ] ) ) {
			return false;
		}

		return array_key_exists( $country_code, $this->wc->get_shipping_countries() );
	}

	/**
	 * Checks whether the "Rest of the World" zone is used for at least one Merchant Center supported country that
	 * WooCommerce ships to, and has shipping rates that remain after processing.
	 *
	 * @return bool
	 *
	 * @since 3.12.0
	 */
	protected function is_rest_of_world_reachable(): bool {
		if ( ! $this->is_rest_of_world_predictable() ) {
			return false;
		}

		if ( empty( $this->get_rest_of_world_rates() ) ) {
			return false;
		}

		foreach ( array_keys( $this->wc->get_shipping_countries() ) as $country_code ) {
			$country_code = (string) $country_code;
			if ( $this->can_use_rest_of_world( $country_code ) && null !== $this->locations_parser->create_location_for_country( $country_code ) ) {
				// The rates are the same for every country that uses the zone, so the first one decides.
				return ! empty( $this->get_shipping_rates_for_country( $country_code ) );
			}
		}

		return false;
	}

	/**
	 * Checks whether the countries that use the "Rest of the World" zone can be worked out from the shipping zones.
	 *
	 * They can't when the zones have not been parsed for coverage, when a catch-all zone exists, or when the
	 * `woocommerce_get_zone_criteria` filter is hooked, since that filter can change which zone WooCommerce matches
	 * to a destination. WooCommerce's own shipping destinations mapping bails out on that filter too.
	 *
	 * @return bool
	 *
	 * @since 3.12.0
	 */
	protected function is_rest_of_world_predictable(): bool {
		return null !== $this->covered_countries
			&& ! $this->has_catch_all_zone
			&& ! has_filter( 'woocommerce_get_zone_criteria' );
	}

	/**
	 * Returns the shipping rates of the WooCommerce "Rest of the World" zone (zone ID 0), which applies to
	 * locations that no other zone covers.
	 *
	 * @return ShippingRate[]
	 *
	 * @since 3.12.0
	 */
	protected function get_rest_of_world_rates(): array {
		if ( null === $this->rest_of_world_rates ) {
			$zone                      = $this->wc->get_shipping_zone( 0 );
			$this->rest_of_world_rates = $zone instanceof WC_Shipping_Zone ? $this->methods_parser->parse( $zone ) : [];
		}

		return $this->rest_of_world_rates;
	}

	/**
	 * Maps each shipping method to its related shipping locations.
	 *
	 * @param ShippingRate[]     $shipping_rates The shipping rates.
	 * @param ShippingLocation[] $locations      The shipping locations.
	 *
	 * @since 2.1.0
	 */
	protected function map_rates_to_locations( array $shipping_rates, array $locations ): void {
		if ( empty( $shipping_rates ) || empty( $locations ) ) {
			return;
		}

		foreach ( $locations as $location ) {
			$location_rates = [];
			foreach ( $shipping_rates as $shipping_rate ) {
				$location_rates[] = new LocationRate( $location, $shipping_rate );
			}

			$country_code = $location->get_country();

			// Initialize the array if it doesn't exist.
			$this->location_rates[ $country_code ] = $this->location_rates[ $country_code ] ?? [];

			$location_key = (string) $location;

			// Group the rates by their parent country and a location key. The location key is used to prevent duplicate rates for the same location.
			$this->location_rates[ $country_code ][ $location_key ] = $location_rates;
		}
	}
}
