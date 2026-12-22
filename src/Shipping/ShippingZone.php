<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Shipping;

use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Error;
use Exception;
use RuntimeException;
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
	 * Forgets the shipping zones and rates that were read before, so that the next call reads them again.
	 *
	 * @since x.x.x
	 */
	public function reset(): void {
		$this->location_rates      = null;
		$this->covered_countries   = null;
		$this->has_catch_all_zone  = false;
		$this->rest_of_world_rates = null;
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
	 * Returns the third-party shipping methods that customers in the given countries can use, and that have no shipping
	 * rate to sync for those countries.
	 *
	 * @param string[] $country_codes
	 *
	 * @return array[] {
	 *     Array of shipping methods.
	 *
	 *     @type object           $method The shipping method.
	 *     @type WC_Shipping_Zone $zone   The shipping zone of the method.
	 * }
	 *
	 * @since x.x.x
	 */
	public function get_unsupported_methods( array $country_codes ): array {
		$this->parse_shipping_zones();

		$zones               = [];
		$remaining_countries = $country_codes;
		foreach ( $this->wc->get_shipping_zones() as $zone ) {
			$zone           = $this->wc->get_shipping_zone( $zone['zone_id'] );
			$zone_countries = array_map(
				function ( ShippingLocation $location ) {
					return $location->get_country();
				},
				$this->locations_parser->parse( $zone )
			);
			$zones[]        = [ $zone, array_intersect( $remaining_countries, $zone_countries ) ];

			// The checkout uses the first zone that matches, so it never uses a later zone for these countries.
			$remaining_countries = array_diff( $remaining_countries, $this->get_entirely_covered_countries( $zone ) );
		}
		$zones[] = [ $this->wc->get_shipping_zone( 0 ), array_filter( $country_codes, [ $this, 'can_use_rest_of_world' ] ) ];

		$unsupported_methods = [];
		foreach ( $zones as [ $zone, $zone_countries ] ) {
			if ( empty( $zone_countries ) || ! $zone instanceof WC_Shipping_Zone ) {
				continue;
			}

			foreach ( $this->methods_parser->get_unsupported_methods( $zone, $zone_countries ) as $method ) {
				$unsupported_methods[] = [
					'method' => $method,
					'zone'   => $zone,
				];
			}
		}

		return $unsupported_methods;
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

		foreach ( $this->wc->get_shipping_zones() as $zone ) {
			$zone           = $this->wc->get_shipping_zone( $zone['zone_id'] );
			$zone_locations = $this->locations_parser->parse( $zone );
			$shipping_rates = $this->parse_zone_rates( $zone );
			$this->map_rates_to_locations( $shipping_rates, $zone_locations );

			$zone_countries = $this->get_zone_countries( $zone );
			if ( null === $zone_countries ) {
				$has_catch_all_zone = true;
			} else {
				$covered_countries += array_fill_keys( $zone_countries, true );
			}
		}

		$this->covered_countries  = $covered_countries;
		$this->has_catch_all_zone = $has_catch_all_zone;
	}

	/**
	 * Returns the shipping rates of a zone, and discards the zones parsed so far when that fails.
	 *
	 * Third-party code can calculate the rates. If it throws an error, the next call has to start again. It would
	 * otherwise continue with incomplete rates, and a retry of the sync would remove the other rates from Google.
	 *
	 * @param WC_Shipping_Zone $zone
	 *
	 * @return ShippingRate[]
	 *
	 * @throws Exception When third-party code throws an exception.
	 * @throws RuntimeException When third-party code causes a PHP error, such as a type error. The sync only reports
	 *                          exceptions to the merchant.
	 *
	 * @since x.x.x
	 */
	private function parse_zone_rates( WC_Shipping_Zone $zone ): array {
		try {
			return $this->methods_parser->parse( $zone );
		} catch ( Exception $exception ) {
			$this->reset();

			throw $exception;
		} catch ( Error $error ) {
			$this->reset();

			throw new RuntimeException( $error->getMessage(), 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Escaped where the message is shown.
		}
	}

	/**
	 * Returns the countries that a WooCommerce shipping zone covers entirely, and not only some states or postcodes.
	 *
	 * @param WC_Shipping_Zone $zone
	 *
	 * @return string[]
	 *
	 * @since x.x.x
	 */
	private function get_entirely_covered_countries( WC_Shipping_Zone $zone ): array {
		$countries = [];

		foreach ( (array) $zone->get_zone_locations( 'edit' ) as $location ) {
			$code = strtoupper( (string) ( $location->code ?? '' ) );

			switch ( $location->type ?? '' ) {
				case 'postcode':
					return [];
				case 'country':
					$countries[] = $code;
					break;
				case 'continent':
					$countries = array_merge( $countries, $this->wc->get_continents()[ $code ]['countries'] ?? [] );
					break;
				default:
					break;
			}
		}

		return $countries;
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

		$rest_of_world_rates = $this->filter_rates_by_country( $this->get_rest_of_world_rates(), $country_code );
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
			// Rates can be limited to some countries, so a country without rates doesn't decide for the others.
			if ( $this->can_use_rest_of_world( $country_code ) && ! empty( $this->get_shipping_rates_for_country( $country_code ) ) ) {
				return true;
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
			$this->rest_of_world_rates = $zone instanceof WC_Shipping_Zone ? $this->parse_zone_rates( $zone ) : [];
		}

		return $this->rest_of_world_rates;
	}

	/**
	 * Returns the shipping rates that apply to the given country.
	 *
	 * @param ShippingRate[] $shipping_rates
	 * @param string         $country_code
	 *
	 * @return ShippingRate[]
	 *
	 * @since x.x.x
	 */
	private function filter_rates_by_country( array $shipping_rates, string $country_code ): array {
		return array_filter(
			$shipping_rates,
			function ( ShippingRate $shipping_rate ) use ( $country_code ) {
				return $shipping_rate->applies_to_country( $country_code );
			}
		);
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
			$country_code = $location->get_country();

			$location_rates = [];
			foreach ( $this->filter_rates_by_country( $shipping_rates, $country_code ) as $shipping_rate ) {
				$location_rates[] = new LocationRate( $location, $shipping_rate );
			}

			// None of the rates apply to this country, so it has no shipping rates in this zone.
			if ( empty( $location_rates ) ) {
				continue;
			}

			// Initialize the array if it doesn't exist.
			$this->location_rates[ $country_code ] = $this->location_rates[ $country_code ] ?? [];

			$location_key = (string) $location;

			// Group the rates by their parent country and a location key. The location key is used to prevent duplicate rates for the same location.
			$this->location_rates[ $country_code ][ $location_key ] = $location_rates;
		}
	}
}
