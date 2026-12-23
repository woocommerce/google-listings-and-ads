<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping\GoogleAdapter;

use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter\PostcodeRangeConverter;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeRange;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;

/**
 * Class PostcodeRangeConverterTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping\GoogleAdapter
 */
class PostcodeRangeConverterTest extends UnitTest {

	/**
	 * Addresses used to compare the converter with WooCommerce's own postcode matching.
	 */
	protected const ADDRESSES = [
		'GB' => [ 'B1 1AA', 'B11 1AA', 'BA1 1AA', 'BT1 1AA', 'BT54 6AA', 'M1 1AA', 'M11 1AA', 'N1C 4AG', 'NW1 4RY', 'CB1 2AB', 'CB2 3AB', 'CB23 6GH', 'CB23 7AB', 'EC1A 1BB', 'IV1 1AA', 'IV2 3AB', 'IV3 5XX', 'IV27 4AA', 'IV28 1AA', 'IV63 6TU', 'AB3 1AA', 'AB31 4AA', 'KW1 4AA', 'DD1 1AA', 'W1A 0AX', 'SW1A 1AA', 'JE2 3AB', 'GY10 1AA' ],
		'CA' => [ 'M5H 2N2', 'M5H 3A1', 'M5K 1A1', 'M5A 1A1', 'M4W 1A5', 'M9Z 9Z9', 'K1A 0B1', 'V6B 1A1', 'X0A 0H0', 'A1A 1A1' ],
		'BR' => [ '00030000', '01000000', '01000499', '01000500', '01000999', '01001000', '01310100', '05998999', '05999000', '05999999', '06000000', '30000000', '30260070', '30260999', '30261000', '39999999', '99999999' ],
		'DE' => [ '01067', '02000', '02100', '02500', '02501', '10000', '10100', '10115', '10116', '10150', '10199', '10300', '10400', '10500', '10501', '10999', '20095', '75172', '99998' ],
		'FR' => [ '00075', '01000', '20000', '75000', '75001', '75010', '75020', '75021', '76000', '97400' ],
		'IN' => [ '110001', '110002', '110099', '111000', '400001', '560001' ],
		'NZ' => [ '0110', '6011', '6012', '6999', '7000', '9016' ],
	];

	/**
	 * Entries a merchant can type, per country, used to compare the converter with WooCommerce's matching.
	 */
	protected const ENTRIES = [
		'GB' => [ '*', 'B*', 'BT*', 'IV*', 'AB*', 'AB3*', 'CB2*', 'CB2 *', 'CB23*', 'CB23 *', 'CB23 6*', 'CB236*', 'CB23 6GH', 'CB236GH', 'M1*', 'M11*', 'M11 *', 'N1C*', 'EC1A *', 'W1A*', 'JE*', 'GY10*', 'IV1...IV28', 'IV1...KW9', 'BA1...BA9', 'B1 1AA...B99 9ZZ', 'AB31...AB38', '10...20', '75*', '90210', 'CB23...', '...CB23' ],
		'CA' => [ '*', 'M*', 'M5*', 'M5H*', 'M5H *', 'M5H 2*', 'M5H 2N2', 'M5H2N2', 'M5H...M5K', 'K1A...M9Z', 'M5A 1A1...M5K 9Z9', '10...20', '5*' ],
		'BR' => [ '*', '0*', '3*', '3026*', '30260*', '30260-*', '30260-0*', '302600*', '30260-070', '30260070', '30260', '01000-000...05999-999', '01000000...05999999', '01000-000...05999999', '01000-500...05999-999', '01000-000...05999-000', '01000-500...01000-900', '30000...39999', '01000-0...05999-9', '05999-999...01000-000' ],
		'DE' => [ '*', '1*', '101*', '10115', '10115*', '101150*', '1011', '10115...10999', '10115...10115', '10100...10199', '10150...10300', '10250...10400', '10000...10500', '2000...2500', '02000...02500', '10999...10115', '10115-10999', '10115...', '...10115', 'CB23*', 'A...Z', '10 115...10 999', '1.5...99999', '-5...99999' ],
		'FR' => [ '75*', '75001', '75001...75020', '75...76', '2A*', '97*' ],
		'IN' => [ '110001', '110 001', '11*', '110001...110099', '110001*' ],
		'NZ' => [ '6011', '60*', '6011...6999', '60110', '6011*' ],
	];

	/**
	 * @param string $country
	 *
	 * @dataProvider return_countries_without_rules
	 */
	public function test_has_no_rules_for_other_countries( string $country ) {
		$this->assertFalse( PostcodeRangeConverter::has_rules( $country ) );
		$this->assertNull( PostcodeRangeConverter::to_google_range( $country, PostcodeRange::from_string( '90210' ) ) );
		$this->assertNull( PostcodeRangeConverter::to_google_range( $country, PostcodeRange::from_string( '9*' ) ) );
	}

	public function test_has_rules_for_the_countries_it_converts() {
		foreach ( [ 'BR', 'CA', 'DE', 'FR', 'GB', 'IN', 'NZ' ] as $country ) {
			$this->assertTrue( PostcodeRangeConverter::has_rules( $country ), $country );
		}
	}

	/**
	 * @param string      $country
	 * @param string      $entry    The postcode entry as WooCommerce stores it.
	 * @param string|null $expected The Google form, written like a WooCommerce entry, or null when there is none.
	 *
	 * @dataProvider return_entries_and_google_forms
	 */
	public function test_converts_an_entry_to_its_google_form( string $country, string $entry, ?string $expected ) {
		$converted = PostcodeRangeConverter::to_google_range( $country, PostcodeRange::from_string( $entry ) );

		if ( null === $expected ) {
			$this->assertNull( $converted );

			return;
		}

		$this->assertInstanceOf( PostcodeRange::class, $converted );
		$this->assertSame( $expected, (string) $converted );
		if ( false === strpos( $expected, '...' ) ) {
			$this->assertNull( $converted->get_end_code() );
		}
	}

	/**
	 * @param string $country
	 * @param string $first
	 * @param string $second
	 * @param bool   $expected
	 *
	 * @dataProvider return_entry_pairs_and_overlap
	 */
	public function test_tells_whether_two_entries_can_share_an_address( string $country, string $first, string $second, bool $expected ) {
		$first_area  = PostcodeRangeConverter::get_claimed_area( $country, PostcodeRange::from_string( $first ) );
		$second_area = PostcodeRangeConverter::get_claimed_area( $country, PostcodeRange::from_string( $second ) );

		$this->assertSame( $expected, PostcodeRangeConverter::do_areas_overlap( $first_area, $second_area ) );
		$this->assertSame( $expected, PostcodeRangeConverter::do_areas_overlap( $second_area, $first_area ) );
	}

	/**
	 * @param string $country
	 * @param string $entry
	 *
	 * @dataProvider return_entries_that_match_no_address
	 */
	public function test_claims_no_area_for_an_entry_that_matches_no_address( string $country, string $entry ) {
		$area = PostcodeRangeConverter::get_claimed_area( $country, PostcodeRange::from_string( $entry ) );

		$this->assertTrue( PostcodeRangeConverter::is_empty_area( $area ) );
		$this->assertFalse( PostcodeRangeConverter::do_areas_overlap( $area, $area ) );
	}

	/**
	 * The two promises the shipping sync relies on, checked against WooCommerce's own matcher:
	 * the Google form of an entry never takes an address that the entry does not match at checkout,
	 * and the claimed area of an entry holds every address that the entry matches at checkout.
	 *
	 * @param string $country
	 *
	 * @dataProvider return_countries_with_rules
	 */
	public function test_agrees_with_the_postcode_matching_of_woocommerce( string $country ) {
		$checked = 0;

		foreach ( self::ENTRIES[ $country ] as $entry ) {
			$range       = PostcodeRange::from_string( $entry );
			$google_form = PostcodeRangeConverter::to_google_range( $country, $range );
			$area        = PostcodeRangeConverter::get_claimed_area( $country, $range );

			foreach ( self::ADDRESSES[ $country ] as $address ) {
				$matches_at_checkout = $this->matches_at_checkout( $entry, $address, $country );
				$address_area        = PostcodeRangeConverter::get_claimed_area( $country, PostcodeRange::from_string( $address ) );

				if ( null !== $google_form && $this->google_form_takes_address( $google_form, $address, $country ) ) {
					$this->assertTrue( $matches_at_checkout, "The Google form of the $country entry '$entry' takes '$address', which the entry does not match at checkout." );
				}

				if ( $matches_at_checkout ) {
					$this->assertTrue(
						PostcodeRangeConverter::do_areas_overlap( $area, $address_area ),
						"The claimed area of the $country entry '$entry' leaves out '$address', which the entry matches at checkout."
					);
				}

				++$checked;
			}
		}

		$this->assertGreaterThan( 0, $checked );
	}

	/**
	 * A converted entry must reach the addresses the table says it reaches, so that a rule which sends nothing
	 * cannot pass the comparison above.
	 */
	public function test_google_forms_take_the_addresses_they_are_meant_for() {
		$cases = [
			[ 'GB', 'IV*', 'IV27 4AA' ],
			[ 'GB', 'CB23*', 'CB23 6GH' ],
			[ 'GB', 'N1C*', 'N1C 4AG' ],
			[ 'CA', 'M5H *', 'M5H 2N2' ],
			[ 'CA', 'M5*', 'M5K 1A1' ],
			[ 'BR', '30260-*', '30260070' ],
			[ 'BR', '01000-500...05999-999', '01310100' ],
			[ 'DE', '10115...10999', '10500' ],
			[ 'DE', '101*', '10115' ],
			[ 'FR', '75001...75020', '75010' ],
			[ 'IN', '11*', '110001' ],
			[ 'NZ', '6011...6999', '6012' ],
		];

		foreach ( $cases as [ $country, $entry, $address ] ) {
			$google_form = PostcodeRangeConverter::to_google_range( $country, PostcodeRange::from_string( $entry ) );

			$this->assertNotNull( $google_form, "$country $entry" );
			$this->assertTrue( $this->google_form_takes_address( $google_form, $address, $country ), "$country $entry $address" );
			$this->assertTrue( $this->matches_at_checkout( $entry, $address, $country ), "$country $entry $address" );
		}
	}

	/**
	 * Whether WooCommerce matches the address to a shipping zone that lists the entry.
	 *
	 * @param string $entry
	 * @param string $address
	 * @param string $country
	 *
	 * @return bool
	 */
	protected function matches_at_checkout( string $entry, string $address, string $country ): bool {
		$zone_postcode = (object) [
			'zone_id'       => 1,
			'location_code' => $entry,
		];

		return ! empty( wc_postcode_location_matcher( $address, [ $zone_postcode ], 'zone_id', 'location_code', $country ) );
	}

	/**
	 * Whether a region with the given Google form takes the address, as this plugin reads Google's rules:
	 * Google keeps the outward code for Great Britain, the first three characters for Canada, the first five
	 * digits for Brazil and the whole code elsewhere; a code takes that code, "prefix*" every code that starts
	 * with the prefix, and a range every code from its begin to its end.
	 *
	 * @param PostcodeRange $google_form
	 * @param string        $address
	 * @param string        $country
	 *
	 * @return bool
	 */
	protected function google_form_takes_address( PostcodeRange $google_form, string $address, string $country ): bool {
		$code = str_replace( [ ' ', '-' ], '', $address );
		if ( 'GB' === $country ) {
			$code = substr( $code, 0, -3 );
		} elseif ( 'CA' === $country ) {
			$code = substr( $code, 0, 3 );
		} elseif ( 'BR' === $country ) {
			$code = substr( $code, 0, 5 );
		}

		$begin = $google_form->get_start_code();
		$end   = (string) $google_form->get_end_code();

		if ( '' !== $end ) {
			return strlen( $code ) === strlen( $begin ) && strcmp( $code, $begin ) >= 0 && strcmp( $code, $end ) <= 0;
		}

		if ( '*' === substr( $begin, -1 ) ) {
			return 0 === strpos( $code, substr( $begin, 0, -1 ) );
		}

		return $code === $begin;
	}

	/**
	 * @return array
	 */
	public function return_countries_without_rules(): array {
		return [
			'United States' => [ 'US' ],
			'Australia'     => [ 'AU' ],
			'Japan'         => [ 'JP' ],
			'Italy'         => [ 'IT' ],
			'empty'         => [ '' ],
		];
	}

	/**
	 * @return array
	 */
	public function return_countries_with_rules(): array {
		return [
			'Brazil'        => [ 'BR' ],
			'Canada'        => [ 'CA' ],
			'Germany'       => [ 'DE' ],
			'France'        => [ 'FR' ],
			'Great Britain' => [ 'GB' ],
			'India'         => [ 'IN' ],
			'New Zealand'   => [ 'NZ' ],
		];
	}

	/**
	 * @return array
	 */
	public function return_entries_and_google_forms(): array {
		$rows = [
			// Great Britain: wildcards on the area letters, and districts with two characters after them.
			[ 'GB', 'IV*', 'IV*' ],
			[ 'GB', 'B*', 'B*' ],
			[ 'GB', 'CB23*', 'CB23' ],
			[ 'GB', 'CB23 *', 'CB23' ],
			[ 'GB', 'N1C*', 'N1C' ],
			[ 'GB', 'EC1A *', 'EC1A' ],
			[ 'GB', 'M11*', 'M11' ],
			[ 'GB', ' IV* ', 'IV*' ],
			[ 'GB', 'iv*', null ],
			[ 'GB', 'CB2*', null ],
			[ 'GB', 'CB2 *', null ],
			[ 'GB', 'CB23 6GH', null ],
			[ 'GB', 'CB236GH', null ],
			[ 'GB', 'CB23 6*', null ],
			[ 'GB', 'CB236*', null ],
			[ 'GB', 'IV1...IV28', null ],
			[ 'GB', '10...20', null ],
			[ 'GB', '*', null ],
			[ 'GB', '90210', null ],
			[ 'GB', 'ABC*', null ],
			[ 'GB', 'JE*', null ],
			[ 'GB', 'GY10*', null ],
			[ 'GB', 'IM*', null ],
			[ 'GB', 'J*', null ],
			[ 'GB', 'G*', 'G*' ],
			[ 'GB', 'I*', 'I*' ],
			// Canada: the forward sortation area, and wildcards on its first one or two characters.
			[ 'CA', 'M5H*', 'M5H' ],
			[ 'CA', 'M5H *', 'M5H' ],
			[ 'CA', 'M5*', 'M5*' ],
			[ 'CA', 'M*', 'M*' ],
			[ 'CA', 'M5H 2N2', null ],
			[ 'CA', 'M5H 2*', null ],
			[ 'CA', 'M5H...M5K', null ],
			[ 'CA', '*', null ],
			// Brazil: the five digits before the hyphen.
			[ 'BR', '30260*', '30260' ],
			[ 'BR', '30260-*', '30260' ],
			[ 'BR', '3026*', '3026*' ],
			[ 'BR', '3*', '3*' ],
			[ 'BR', '30260-070', null ],
			[ 'BR', '30260070', null ],
			[ 'BR', '30260-0*', null ],
			[ 'BR', '30260', null ],
			[ 'BR', '30000...39999', null ],
			[ 'BR', '01000-000...05999-999', '01000...05999' ],
			[ 'BR', '01000000...05999999', '01000...05999' ],
			[ 'BR', '01000000...01000999', '01000' ],
			[ 'BR', '01000-500...05999-999', '01001...05999' ],
			[ 'BR', '01000-000...05999-000', '01000...05998' ],
			[ 'BR', '01000-500...01000-900', null ],
			[ 'BR', '01000-500...01001-500', null ],
			[ 'BR', '05999-999...01000-000', null ],
			[ 'BR', '99999-500...99999-999', null ],
			// Germany and France (5 digits), India (6), New Zealand (4).
			[ 'DE', '10115', '10115' ],
			[ 'DE', '101*', '101*' ],
			[ 'DE', '10115*', '10115' ],
			[ 'DE', '10115...10999', '10115...10999' ],
			[ 'DE', '10115...10115', '10115' ],
			[ 'DE', '2000...2500', null ],
			[ 'DE', '10999...10115', null ],
			[ 'DE', '10115-10999', null ],
			[ 'DE', '10115...', null ],
			[ 'DE', '101150*', null ],
			[ 'DE', '1011', null ],
			[ 'DE', '*', null ],
			[ 'DE', 'CB23*', null ],
			[ 'FR', ' 75001 ... 75020 ', '75001...75020' ],
			[ 'FR', '75*', '75*' ],
			[ 'IN', '110001', '110001' ],
			[ 'IN', '110 001', null ],
			[ 'IN', '11000*', '11000*' ],
			[ 'NZ', '6011...6999', '6011...6999' ],
			[ 'NZ', '60110', null ],
			[ 'NZ', '601*', '601*' ],
		];

		return $this->name_rows( $rows );
	}

	/**
	 * @return array
	 */
	public function return_entry_pairs_and_overlap(): array {
		$rows = [
			[ 'GB', 'IV*', 'IV27*', true ],
			[ 'GB', 'AB3*', 'AB*', true ],
			[ 'GB', 'CB23 6GH', 'CB23*', true ],
			[ 'GB', 'CB2 *', 'CB23*', true ],
			[ 'GB', 'IV1...IV28', 'IV*', true ],
			[ 'GB', 'IV1...IV28', 'BT*', false ],
			[ 'GB', 'IV1...KW9', 'BT*', true ],
			[ 'GB', 'B1 1AA...B99 9ZZ', 'M11*', true ],
			[ 'GB', '*', 'BT*', true ],
			[ 'GB', 'IV*', 'KW*', false ],
			[ 'GB', 'B*', 'BT*', true ],
			[ 'GB', 'BT*', 'BT*', true ],
			[ 'CA', 'M5H 2N2', 'M5*', true ],
			[ 'CA', 'M5H*', 'M4W*', false ],
			[ 'CA', 'M5H...M5K', 'M4W*', true ],
			[ 'CA', 'M5H...M5K', 'K1A*', false ],
			[ 'DE', '101*', '10115', true ],
			[ 'DE', '10100...10199', '10150...10300', true ],
			[ 'DE', '10150...10300', '10250...10400', true ],
			[ 'DE', '10100...10199', '10250...10400', false ],
			[ 'DE', '10000...10500', '10501', false ],
			[ 'DE', '2000...2500', '02100', true ],
			[ 'DE', 'A...Z', '10115', true ],
			[ 'DE', '*', '10115', true ],
			[ 'DE', '10 115...10 999', '10500', true ],
			[ 'BR', '30260-070', '30260*', true ],
			[ 'BR', '30260-070', '30261*', false ],
			[ 'BR', '01000-500...05999-999', '01000*', true ],
			[ 'BR', '0*', '01000-000...05999-999', true ],
			[ 'BR', '01000-000...05999-999', '06000*', false ],
			[ 'IN', '11*', '110001', true ],
			[ 'NZ', '6011...6999', '7000', false ],
		];

		return $this->name_rows( $rows );
	}

	/**
	 * @return array
	 */
	public function return_entries_that_match_no_address(): array {
		$rows = [
			[ 'GB', '75*' ],
			[ 'GB', '90210' ],
			[ 'GB', '10...20' ],
			[ 'CA', '5*' ],
			[ 'DE', 'CB23*' ],
			[ 'DE', '10999...10115' ],
			[ 'DE', '1011' ],
			[ 'DE', '101150*' ],
			[ 'DE', '10115-10999' ],
			[ 'IN', '110 001' ],
			[ 'NZ', '60110' ],
			[ 'BR', '30260' ],
			[ 'BR', '05999-999...01000-000' ],
		];

		return $this->name_rows( $rows );
	}

	/**
	 * Names each data set by its country and entries.
	 *
	 * @param array[] $rows
	 *
	 * @return array
	 */
	protected function name_rows( array $rows ): array {
		$named = [];
		foreach ( $rows as $row ) {
			$name = $row[0] . ' ' . $row[1];
			if ( isset( $row[2] ) && is_string( $row[2] ) && isset( $row[3] ) ) {
				$name .= ' and ' . $row[2];
			}
			$named[ $name ] = $row;
		}

		return $named;
	}
}
