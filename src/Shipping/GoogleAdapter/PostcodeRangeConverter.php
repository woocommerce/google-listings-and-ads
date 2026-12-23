<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter;

use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\PostcodeRange;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostcodeRangeConverter
 *
 * Relates the postcode entries of WooCommerce shipping zones to the postal codes of a Google Merchant Center region,
 * for Brazil, Canada, France, Germany, Great Britain, India and New Zealand.
 *
 * What Google accepts in a region: a postal code, a pattern "prefix*", or a range of two codes or two patterns of the
 * same length. For Great Britain the code is the outward code (N1C for N1C 4AG), for Canada the forward sortation
 * area (M5H for M5H 2N2), for Brazil the five digits before the hyphen (30260 for 30260-070).
 *
 * What WooCommerce matches at checkout: an entry without "..." matches a postcode when it equals the postcode
 * without spaces and hyphens, the postcode in the country's format (a space before the last three characters for
 * Great Britain and Canada, a hyphen before the last three digits for Brazil), or the beginning of that formatted
 * postcode followed by "*". So "CB23*" matches the district CB23, and "CB2*" matches CB2 and CB20 to CB29. An entry
 * "begin...end" compares numbers when both ends are numeric. Otherwise it turns every character into two digits and
 * pads the ends with zeros to the length of the customer's postcode, so a range of letters can match postcodes that
 * are far from what it looks like.
 *
 * Two answers are given for an entry:
 * - Its Google form: postal codes that take no address the entry does not match at checkout. Many entries have none.
 * - Its claimed area: every address of the country that the entry can match at checkout, or more, never less.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Shipping\GoogleAdapter
 *
 * @since x.x.x
 */
final class PostcodeRangeConverter {

	/**
	 * The number of digits of a postal code, for the countries whose postal codes are digits only and that
	 * WooCommerce does not reformat.
	 */
	private const DIGITS_ONLY_LENGTHS = [
		'DE' => 5,
		'FR' => 5,
		'IN' => 6,
		'NZ' => 4,
	];

	/**
	 * The length of the shortest postcode, without its space, for the countries whose postcodes start with a letter.
	 */
	private const SHORTEST_LETTER_POSTCODES = [
		'CA' => 6,
		'GB' => 5,
	];

	/**
	 * The number of digits of a Brazilian postal code, and of the part before its hyphen that Google uses.
	 */
	private const BR_LENGTH        = 8;
	private const BR_GOOGLE_LENGTH = 5;

	/**
	 * Postcode areas that WooCommerce lists as countries of their own (Jersey, Guernsey, Isle of Man).
	 * They are not sent as a part of Great Britain. Neither is the letter J alone: only Jersey's area starts with it.
	 */
	private const GB_AREAS_NOT_SENT = [ 'JE', 'GY', 'IM', 'J' ];

	private const AREA_EMPTY = 'empty';
	private const AREA_ALL   = 'all';
	private const AREA_SPAN  = 'span';
	private const AREA_TEXT  = 'text';

	/**
	 * Whether the postcode entries of the given country can be converted.
	 *
	 * @param string $country The country code.
	 *
	 * @return bool
	 */
	public static function has_rules( string $country ): bool {
		return 'BR' === $country || isset( self::DIGITS_ONLY_LENGTHS[ $country ] ) || isset( self::SHORTEST_LETTER_POSTCODES[ $country ] );
	}

	/**
	 * Returns the Google form of a postcode entry of a WooCommerce shipping zone.
	 *
	 * @param string        $country The country code.
	 * @param PostcodeRange $range   The entry as WooCommerce stores it.
	 *
	 * @return PostcodeRange|null Null when no form exists that takes only addresses the entry matches at checkout.
	 */
	public static function to_google_range( string $country, PostcodeRange $range ): ?PostcodeRange {
		[ $begin, $end ] = self::get_ends( $range );
		$is_range        = null !== $end;

		if ( isset( self::DIGITS_ONLY_LENGTHS[ $country ] ) ) {
			$length = self::DIGITS_ONLY_LENGTHS[ $country ];

			return $is_range ? self::convert_digits_range( $begin, $end, $length ) : self::convert_digits_entry( $begin, $length );
		}

		if ( 'BR' === $country ) {
			return $is_range ? self::convert_br_range( $begin, $end ) : self::convert_br_entry( $begin );
		}

		if ( $is_range ) {
			// A range of letters has no exact Google form.
			return null;
		}

		if ( 'CA' === $country ) {
			return self::convert_ca_entry( $begin );
		}

		if ( 'GB' === $country ) {
			return self::convert_gb_entry( $begin );
		}

		return null;
	}

	/**
	 * Returns the claimed area of a postcode entry: every address of the country that the entry can match at
	 * checkout, or more. Read it only with do_areas_overlap() and is_empty_area().
	 *
	 * @param string        $country The country code.
	 * @param PostcodeRange $range   The entry as WooCommerce stores it.
	 *
	 * @return array
	 */
	public static function get_claimed_area( string $country, PostcodeRange $range ): array {
		[ $begin, $end ] = self::get_ends( $range );

		if ( isset( self::DIGITS_ONLY_LENGTHS[ $country ] ) || 'BR' === $country ) {
			$length = self::DIGITS_ONLY_LENGTHS[ $country ] ?? self::BR_LENGTH;

			return null !== $end ? self::get_digits_range_area( $country, $begin, $end, $length ) : self::get_digits_entry_area( $country, $begin, $length );
		}

		if ( isset( self::SHORTEST_LETTER_POSTCODES[ $country ] ) ) {
			return null !== $end ? self::get_letters_range_area( $country, $begin, $end ) : self::get_letters_entry_area( $begin );
		}

		return [ 'type' => self::AREA_ALL ];
	}

	/**
	 * Whether two claimed areas of the same country can hold the same address.
	 *
	 * @param array $first  A claimed area from get_claimed_area().
	 * @param array $second A claimed area from get_claimed_area().
	 *
	 * @return bool
	 */
	public static function do_areas_overlap( array $first, array $second ): bool {
		$first_type  = $first['type'] ?? self::AREA_ALL;
		$second_type = $second['type'] ?? self::AREA_ALL;

		if ( self::AREA_EMPTY === $first_type || self::AREA_EMPTY === $second_type ) {
			return false;
		}

		if ( self::AREA_SPAN === $first_type && self::AREA_SPAN === $second_type ) {
			return $first['from'] <= $second['to'] && $second['from'] <= $first['to'];
		}

		if ( self::AREA_TEXT === $first_type && self::AREA_TEXT === $second_type ) {
			$shared_length = min( strlen( $first['text'] ), strlen( $second['text'] ) );

			return 0 === strncmp( $first['text'], $second['text'], $shared_length );
		}

		return true;
	}

	/**
	 * Whether a claimed area holds no address of its country.
	 *
	 * @param array $area A claimed area from get_claimed_area().
	 *
	 * @return bool
	 */
	public static function is_empty_area( array $area ): bool {
		return self::AREA_EMPTY === ( $area['type'] ?? self::AREA_ALL );
	}

	/**
	 * Returns the trimmed begin of an entry and, for a range, its trimmed end.
	 * An entry with an end is a range, also when the end is an empty string: WooCommerce treats "10115..." as one.
	 *
	 * @param PostcodeRange $range
	 *
	 * @return array The begin, then the end or null.
	 */
	private static function get_ends( PostcodeRange $range ): array {
		$end = $range->get_end_code();

		return [ trim( $range->get_start_code() ), null === $end ? null : trim( $end ) ];
	}

	/**
	 * @param string $begin
	 * @param string $end
	 *
	 * @return PostcodeRange One code when both ends are the same, the range otherwise.
	 */
	private static function create_range( string $begin, string $end ): PostcodeRange {
		return $begin === $end ? new PostcodeRange( $begin ) : new PostcodeRange( $begin, $end );
	}

	/**
	 * A full code, a shorter prefix with "*", or a full code with "*", which WooCommerce matches like the code.
	 *
	 * @param string $entry
	 * @param int    $length The number of digits of a postal code.
	 *
	 * @return PostcodeRange|null
	 */
	private static function convert_digits_entry( string $entry, int $length ): ?PostcodeRange {
		if ( ! preg_match( '/^(\d+)(\*?)$/D', $entry, $matches ) ) {
			return null;
		}

		$digits       = $matches[1];
		$has_wildcard = '' !== $matches[2];

		if ( strlen( $digits ) === $length ) {
			return new PostcodeRange( $digits );
		}

		return $has_wildcard && strlen( $digits ) < $length ? new PostcodeRange( $entry ) : null;
	}

	/**
	 * A range of two full codes. A shorter end is not padded: WooCommerce compares the two numbers, so "2000...2500"
	 * means 02000 to 02500, and that reading is not sent on a guess.
	 *
	 * @param string $begin
	 * @param string $end
	 * @param int    $length The number of digits of a postal code.
	 *
	 * @return PostcodeRange|null
	 */
	private static function convert_digits_range( string $begin, string $end, int $length ): ?PostcodeRange {
		$full_code = '/^\d{' . $length . '}$/D';
		if ( ! preg_match( $full_code, $begin ) || ! preg_match( $full_code, $end ) || strcmp( $begin, $end ) > 0 ) {
			return null;
		}

		return self::create_range( $begin, $end );
	}

	/**
	 * The five digits before the hyphen with "*" or "-*", or a shorter prefix with "*".
	 * A full postal code is narrower than the five digits that Google uses, so it has no form.
	 *
	 * @param string $entry
	 *
	 * @return PostcodeRange|null
	 */
	private static function convert_br_entry( string $entry ): ?PostcodeRange {
		if ( preg_match( '/^(\d{' . self::BR_GOOGLE_LENGTH . '})-?\*$/D', $entry, $matches ) ) {
			return new PostcodeRange( $matches[1] );
		}

		return preg_match( '/^\d{1,' . ( self::BR_GOOGLE_LENGTH - 1 ) . '}\*$/D', $entry ) ? new PostcodeRange( $entry ) : null;
	}

	/**
	 * A range of two full postal codes becomes the five-digit codes that lie in it as a whole: the begin moves up
	 * one unless it ends in 000, the end moves down one unless it ends in 999.
	 *
	 * @param string $begin
	 * @param string $end
	 *
	 * @return PostcodeRange|null Null also when no five-digit code is left, as for an end below the begin.
	 */
	private static function convert_br_range( string $begin, string $end ): ?PostcodeRange {
		$full_code = '/^(\d{5})-?(\d{3})$/D';
		if ( ! preg_match( $full_code, $begin, $begin_parts ) || ! preg_match( $full_code, $end, $end_parts ) ) {
			return null;
		}

		$first = (int) $begin_parts[1] + ( '000' === $begin_parts[2] ? 0 : 1 );
		$last  = (int) $end_parts[1] - ( '999' === $end_parts[2] ? 0 : 1 );
		if ( $first > $last ) {
			return null;
		}

		return self::create_range( sprintf( '%05d', $first ), sprintf( '%05d', $last ) );
	}

	/**
	 * A forward sortation area with "*" or " *", or its first one or two characters with "*".
	 *
	 * @param string $entry
	 *
	 * @return PostcodeRange|null
	 */
	private static function convert_ca_entry( string $entry ): ?PostcodeRange {
		if ( preg_match( '/^([A-Z]\d[A-Z]) ?\*$/D', $entry, $matches ) ) {
			return new PostcodeRange( $matches[1] );
		}

		return preg_match( '/^[A-Z]\d?\*$/D', $entry ) ? new PostcodeRange( $entry ) : null;
	}

	/**
	 * The letters of a postcode area with "*", or a district that has two characters after those letters (CB23,
	 * N1C, EC1A) with "*" or " *".
	 *
	 * A district with one digit has no form: "CB2*" also matches CB20 to CB29 at checkout. A sector or a full
	 * postcode is narrower than the outward code that Google uses.
	 *
	 * @param string $entry
	 *
	 * @return PostcodeRange|null
	 */
	private static function convert_gb_entry( string $entry ): ?PostcodeRange {
		if ( ! preg_match( '/^(?<area>[A-Z]{1,2})(?<district>\d[A-Z\d] ?)?\*$/D', $entry, $matches ) ) {
			return null;
		}

		if ( in_array( $matches['area'], self::GB_AREAS_NOT_SENT, true ) ) {
			return null;
		}

		$district = trim( $matches['district'] ?? '' );

		return '' !== $district ? new PostcodeRange( $matches['area'] . $district ) : new PostcodeRange( $entry );
	}

	/**
	 * The claimed area of an entry without "..." in a country whose postal codes are digits only.
	 *
	 * The entry matches an address only when it is the full code, the full code with "*" (for Brazil also with its
	 * hyphen), or a shorter beginning of the code with "*". Everything else matches no valid postal code.
	 *
	 * @param string $country
	 * @param string $entry
	 * @param int    $length The number of digits of a postal code.
	 *
	 * @return array
	 */
	private static function get_digits_entry_area( string $country, string $entry, int $length ): array {
		$allowed = 'BR' === $country ? '[\d-]*' : '\d*';
		if ( ! preg_match( '/^(' . $allowed . ')(\*?)$/D', $entry, $matches ) ) {
			return [ 'type' => self::AREA_EMPTY ];
		}

		$digits       = str_replace( '-', '', $matches[1] );
		$has_wildcard = '' !== $matches[2];
		$missing      = $length - strlen( $digits );

		if ( 0 === $missing ) {
			return self::create_span( (int) $digits, (int) $digits );
		}

		if ( ! $has_wildcard || $missing < 0 ) {
			return [ 'type' => self::AREA_EMPTY ];
		}

		if ( '' === $digits ) {
			return [ 'type' => self::AREA_ALL ];
		}

		$from = (int) $digits * 10 ** $missing;

		return self::create_span( $from, $from + 10 ** $missing - 1 );
	}

	/**
	 * The claimed area of an entry "begin...end" in a country whose postal codes are digits only.
	 *
	 * Two ends of digits are compared as numbers with the postal code. Two full Brazilian codes with a hyphen
	 * come out the same. Any other range is compared character by character after padding, which is not worth
	 * following here: it claims the whole country.
	 *
	 * @param string $country
	 * @param string $begin
	 * @param string $end
	 * @param int    $length The number of digits of a postal code.
	 *
	 * @return array
	 */
	private static function get_digits_range_area( string $country, string $begin, string $end, int $length ): array {
		$full_br_code = '/^\d{5}-?\d{3}$/D';
		if ( 'BR' === $country && preg_match( $full_br_code, $begin ) && preg_match( $full_br_code, $end ) ) {
			$begin = str_replace( '-', '', $begin );
			$end   = str_replace( '-', '', $end );
		}

		if ( ! preg_match( '/^\d+$/D', $begin ) || ! preg_match( '/^\d+$/D', $end ) ) {
			return [ 'type' => self::AREA_ALL ];
		}

		$last_code = 10 ** $length - 1;

		return self::create_span( self::to_code_number( $begin, $last_code ), min( self::to_code_number( $end, $last_code ), $last_code ) );
	}

	/**
	 * @param string $digits
	 * @param int    $last_code The highest postal code of the country, as a number.
	 *
	 * @return int The number the digits stand for, or one above the highest postal code when it is higher than that.
	 */
	private static function to_code_number( string $digits, int $last_code ): int {
		$digits = ltrim( $digits, '0' );

		return strlen( $digits ) > strlen( (string) $last_code ) ? $last_code + 1 : (int) $digits;
	}

	/**
	 * @param int $from The first postal code of the area, as a number.
	 * @param int $to   The last postal code of the area, as a number.
	 *
	 * @return array An empty area when the first code is above the last one.
	 */
	private static function create_span( int $from, int $to ): array {
		if ( $from > $to ) {
			return [ 'type' => self::AREA_EMPTY ];
		}

		return [
			'type' => self::AREA_SPAN,
			'from' => $from,
			'to'   => $to,
		];
	}

	/**
	 * The claimed area of an entry without "..." in a country whose postcodes start with a letter.
	 *
	 * Such an entry matches an address only when its text before the "*", without spaces, is the beginning of the
	 * postcode without spaces. An entry that starts with a digit matches no postcode.
	 *
	 * @param string $entry
	 *
	 * @return array
	 */
	private static function get_letters_entry_area( string $entry ): array {
		if ( preg_match( '/^\d/', $entry ) ) {
			return [ 'type' => self::AREA_EMPTY ];
		}

		if ( ! preg_match( '/^[A-Z]/', $entry ) ) {
			return [ 'type' => self::AREA_ALL ];
		}

		return [
			'type' => self::AREA_TEXT,
			'text' => str_replace( ' ', '', explode( '*', $entry )[0] ),
		];
	}

	/**
	 * The claimed area of an entry "begin...end" in a country whose postcodes start with a letter.
	 *
	 * Two ends of digits are compared as text with the postcode, and no postcode that starts with a letter lies
	 * between them. Two ends that start with the same letter and are not longer than the shortest postcode match
	 * only postcodes that start with that letter. A longer end is not padded, so the range can also match shorter
	 * postcodes that start with another letter ("B1 1AA...B99 9ZZ" matches M1 1AA): it claims the whole country.
	 * So does a range whose ends start with different characters.
	 *
	 * @param string $country
	 * @param string $begin
	 * @param string $end
	 *
	 * @return array
	 */
	private static function get_letters_range_area( string $country, string $begin, string $end ): array {
		if ( preg_match( '/^\d+$/D', $begin ) && preg_match( '/^\d+$/D', $end ) ) {
			return [ 'type' => self::AREA_EMPTY ];
		}

		$longest_end = max( strlen( str_replace( [ ' ', '-' ], '', $begin ) ), strlen( str_replace( [ ' ', '-' ], '', $end ) ) );

		if ( ! preg_match( '/^[A-Z]/', $begin ) || $begin[0] !== ( $end[0] ?? '' ) || $longest_end > self::SHORTEST_LETTER_POSTCODES[ $country ] ) {
			return [ 'type' => self::AREA_ALL ];
		}

		return [
			'type' => self::AREA_TEXT,
			'text' => $begin[0],
		];
	}
}
