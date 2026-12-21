<?php

namespace Automattic\WooCommerce\GoogleListingsAndAds\Utility;

use Automattic\WooCommerce\GoogleListingsAndAds\Utility\DimensionUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Normalizer;

/**
 * A class of utilities for dealing with images.
 *
 * @since 2.4.0
 */
class ImageUtility implements Service {

	/**
	 * Characters an image URL path may contain unencoded, besides `/` and `%XX` escapes.
	 *
	 * Mirrors the path rule of ImageUrlConstraintValidator::IMAGE_PATTERN.
	 */
	private const URL_PATH_CHARS = '\pL\pN\-._~!$&\'()*+,;=:@';

	/**
	 * The ASCII subset of URL_PATH_CHARS.
	 */
	private const URL_PATH_ASCII_CHARS = 'A-Za-z0-9\-._~!$&\'()*+,;=:@';

	/**
	 * The WP Proxy.
	 *
	 * @var WP
	 */
	protected WP $wp;

	/**
	 * ImageUtility constructor.
	 *
	 * @param WP $wp WP Proxy.
	 */
	public function __construct( WP $wp ) {
		$this->wp = $wp;
	}

	/**
	 * Maybe add a new subsize image.
	 *
	 * @param int              $attachment_id Attachment ID.
	 * @param string           $subsize_key The subsize key that we are trying to generate.
	 * @param DimensionUtility $size The new size for the subsize key.
	 * @param bool             $crop Whether to crop the image.
	 *
	 * @return bool True if the subsize has been added to the attachment metadata otherwise false.
	 */
	public function maybe_add_subsize_image( int $attachment_id, string $subsize_key, DimensionUtility $size, bool $crop = true ): bool {
		add_image_size( $subsize_key, $size->x, $size->y, $crop );

		$metadata = $this->wp->wp_update_image_subsizes( $attachment_id );

		remove_image_size( $subsize_key );

		if ( is_wp_error( $metadata ) ) {
			return false;
		}

		return isset( $metadata['sizes'][ $subsize_key ] );
	}

	/**
	 * Try to recommend a size using the real size, the recommended and the minimum.
	 *
	 * @param DimensionUtility $size Image size.
	 * @param DimensionUtility $recommended Recommended image size.
	 * @param DimensionUtility $minimum Minimum image size.
	 *
	 * @return DimensionUtility|bool False if does not fulfil the minimum size otherwise returns the suggested size.
	 */
	public function recommend_size( DimensionUtility $size, DimensionUtility $recommended, DimensionUtility $minimum ) {
		if ( ! $size->is_minimum_size( $minimum ) ) {
			return false;
		}

		$image_ratio       = $size->x / $size->y;
		$recommended_ratio = $recommended->x / $recommended->y;

		if ( $recommended_ratio > $image_ratio ) {
			$x = $size->x > $recommended->x ? $recommended->x : $size->x;
			$y = (int) floor( $x / $recommended_ratio );
		} else {
			$y = $size->y > $recommended->y ? $recommended->y : $size->y;
			$x = (int) floor( $y * $recommended_ratio );
		}

		return new DimensionUtility( $x, $y );
	}

	/**
	 * Percent-encode the characters in an image URL's path that image URL validation rejects.
	 *
	 * Attachment file names can contain characters such as ™, €, ’, × or – that WordPress
	 * serves without complaint but the validator's path rule rejects. Encoding them yields a URL
	 * that passes validation and still serves the same file.
	 *
	 * - Only the path changes: scheme, host, port, query and fragment are left as they are.
	 * - A URL whose path already passes validation is returned byte for byte unchanged. Like the
	 *   validator, the check runs on the NFC-normalized path.
	 * - A `%` that starts a valid `%XX` escape is kept, so an encoded URL isn't encoded twice.
	 *   Any other `%` is encoded. A file name that itself contains `?`, `#` or `%XX` is read as
	 *   URL syntax, so its URL can't point at that file. WordPress strips these characters
	 *   from uploaded file names.
	 * - Anything that isn't an absolute URL string, has leading or trailing whitespace, or
	 *   whose path isn't valid UTF-8, is returned unchanged and left to validation.
	 *
	 * @since 3.12.0
	 *
	 * @param mixed $url The image URL, e.g. from wp_get_attachment_image_url(), which may be false.
	 *
	 * @return mixed The URL with its path encoded, or the value as given.
	 */
	public static function encode_image_url( $url ) {
		if (
			! is_string( $url ) ||
			trim( $url ) !== $url ||
			! preg_match( '~^([a-z][a-z0-9+.\-]*://[^/?#]*)([^?#]*)(.*)$~isD', $url, $parts )
		) {
			return $url;
		}

		[ , $base, $path, $rest ] = $parts;

		$normalized = Normalizer::normalize( $path );
		if ( false === $normalized ) {
			return $url;
		}

		$path_rule = '#^(?:[' . self::URL_PATH_CHARS . '/]|%[0-9A-Fa-f]{2})*$#uD';
		if ( preg_match( $path_rule, $normalized ) ) {
			return $url;
		}

		$encoded = self::encode_path_chars( $path, self::URL_PATH_CHARS );

		// A few letters (e.g. U+0958) decompose under NFC into a letter and a combining mark, which
		// the rule rejects. If the result still fails, keep only ASCII characters unencoded.
		if ( null !== $encoded && ! preg_match( $path_rule, (string) Normalizer::normalize( $encoded ) ) ) {
			$encoded = self::encode_path_chars( $path, self::URL_PATH_ASCII_CHARS );
		}

		return null === $encoded ? $url : $base . $encoded . $rest;
	}

	/**
	 * Percent-encode the characters of a URL path that aren't `/`, a valid `%XX` escape, or in
	 * the given character class.
	 *
	 * @param string $path    URL path, valid UTF-8.
	 * @param string $allowed Character class contents for the characters kept unencoded.
	 *
	 * @return string|null The encoded path, or null if the path couldn't be processed.
	 */
	private static function encode_path_chars( string $path, string $allowed ): ?string {
		return preg_replace_callback(
			'#%(?![0-9A-Fa-f]{2})|[^' . $allowed . '/%]#u',
			function ( array $matches ): string {
				return rawurlencode( $matches[0] );
			},
			$path
		);
	}
}
