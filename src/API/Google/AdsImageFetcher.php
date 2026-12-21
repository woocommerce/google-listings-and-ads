<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are context-neutral data; escape only at the eventual output boundary.
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\Google;

use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidSourceImage;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;

defined( 'ABSPATH' ) || exit;

/**
 * Class AdsImageFetcher
 *
 * Downloads images for Ads image assets. Hosts other than the site's own must resolve
 * only to public IPv4 and IPv6 addresses, the download connects to those addresses,
 * and redirects aren't followed.
 *
 * @since 3.13.0
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\Google
 */
class AdsImageFetcher {

	/**
	 * Maximum image size in bytes.
	 *
	 * @var int
	 */
	protected const MAX_IMAGE_SIZE_BYTES = 5 * 1024 * 1024;

	/**
	 * Timeout in seconds for downloading an image.
	 *
	 * @var int
	 */
	protected const IMAGE_FETCH_TIMEOUT = 5;

	/**
	 * Image types accepted by Google Ads image assets.
	 *
	 * @var int[]
	 */
	protected const SUPPORTED_IMAGE_TYPES = [ IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF ];

	/**
	 * Address ranges an image host other than the site's own must not resolve to: loopback, private, link-local
	 * (including cloud metadata), CGNAT, multicast, reserved, documentation and
	 * benchmarking ranges, plus IPv6 ranges that embed or translate IPv4 addresses.
	 *
	 * @var string[]
	 */
	protected const BLOCKED_ADDRESS_RANGES = [
		// IPv4.
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.88.99.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
		// IPv6.
		'::/96',
		'::ffff:0:0/96',
		'64:ff9b::/96',
		'64:ff9b:1::/48',
		'100::/64',
		'2001::/23',
		'2001:db8::/32',
		'3fff::/20',
		'2002::/16',
		'fc00::/7',
		'fe80::/10',
		'fec0::/10',
		'ff00::/8',
	];

	/**
	 * WP Proxy
	 *
	 * @var WP
	 */
	protected WP $wp;

	/**
	 * Addresses the current fetch's host resolved to and passed the address check, or
	 * empty when the host skipped the check or is an IP literal.
	 *
	 * @var string[]
	 */
	protected array $checked_addresses = [];

	/**
	 * AdsImageFetcher constructor.
	 *
	 * @param WP $wp The WordPress proxy.
	 */
	public function __construct( WP $wp ) {
		$this->wp = $wp;
	}

	/**
	 * Downloads an image and returns its bytes.
	 *
	 * @param string $url The image URL.
	 *
	 * @return array {
	 *     @type string $body The image bytes.
	 *     @type int    $size The image size in bytes.
	 * }
	 * @throws InvalidSourceImage If the URL is rejected, the download fails, doesn't return a supported image, or the image is too large.
	 */
	public function fetch( string $url ): array {
		$this->checked_addresses = [];

		$rejection_reason = $this->get_rejection_reason( $url );
		if ( null !== $rejection_reason ) {
			do_action(
				'woocommerce_gla_debug_message',
				sprintf( 'Ads image download blocked: %s.', $rejection_reason ),
				__METHOD__
			);

			throw InvalidSourceImage::fetch_failed( $url );
		}

		// A redirect could point at a host the address check never saw. Other code can raise
		// `redirection` through `http_request_args`, which runs after these arguments, so force it
		// back to 0 for this request only.
		$disable_redirects = static function ( $args, $request_url ) use ( $url ) {
			if ( is_array( $args ) && $request_url === $url ) {
				$args['redirection'] = 0;
			}

			return $args;
		};
		add_filter( 'http_request_args', $disable_redirects, PHP_INT_MAX, 2 );

		// cURL looks the host up again when it connects, so point it at the addresses checked
		// above while this download runs. The entry only covers this host and port. It isn't
		// matched on the URL, because core normalizes the URL before cURL gets it. Other
		// transports, and requests sent through a proxy, look the host up themselves.
		$resolve_entry = $this->get_resolve_entry( $url );
		$pin_addresses = function ( $handle ) use ( $resolve_entry ) {
			$this->set_curl_resolve( $handle, [ $resolve_entry ] );
		};
		if ( null !== $resolve_entry ) {
			add_action( 'http_api_curl', $pin_addresses, PHP_INT_MAX );
		}

		try {
			$image_data = $this->wp->wp_remote_get(
				$url,
				[
					'reject_unsafe_urls'  => true,
					// One byte over the limit is enough to tell an oversized image apart without buffering the whole body.
					'limit_response_size' => self::MAX_IMAGE_SIZE_BYTES + 1,
					'timeout'             => self::IMAGE_FETCH_TIMEOUT,
					'redirection'         => 0,
				]
			);
		} finally {
			remove_filter( 'http_request_args', $disable_redirects, PHP_INT_MAX );
			remove_action( 'http_api_curl', $pin_addresses, PHP_INT_MAX );
		}

		if ( is_wp_error( $image_data ) || empty( $image_data['body'] ) ) {
			throw InvalidSourceImage::fetch_failed( $url );
		}

		// Also rejects redirects, which aren't followed.
		if ( 200 !== wp_remote_retrieve_response_code( $image_data ) || $this->followed_redirects( $image_data ) ) {
			throw InvalidSourceImage::fetch_failed( $url );
		}

		if ( ! str_starts_with( (string) wp_remote_retrieve_header( $image_data, 'content-type' ), 'image/' ) ) {
			throw InvalidSourceImage::fetch_failed( $url );
		}

		// The remote server controls Content-Length, so it can only reject early. The received bytes decide.
		if ( (int) wp_remote_retrieve_header( $image_data, 'content-length' ) > self::MAX_IMAGE_SIZE_BYTES ) {
			throw InvalidSourceImage::too_large();
		}

		$size = strlen( $image_data['body'] );

		if ( $size > self::MAX_IMAGE_SIZE_BYTES ) {
			throw InvalidSourceImage::too_large();
		}

		$image_info = getimagesizefromstring( $image_data['body'] );

		if ( false === $image_info || ! in_array( $image_info[2], self::SUPPORTED_IMAGE_TYPES, true ) ) {
			throw InvalidSourceImage::fetch_failed( $url );
		}

		return [
			'body' => $image_data['body'],
			'size' => $size,
		];
	}

	/**
	 * Whether the transport followed redirects anyway, for example because another plugin
	 * raised `redirection` through the `http_request_args` filter.
	 *
	 * @param array $response The wp_remote_get() response.
	 *
	 * @return bool
	 */
	protected function followed_redirects( array $response ): bool {
		$http_response = $response['http_response'] ?? null;
		if ( ! $http_response instanceof \WP_HTTP_Requests_Response ) {
			return false;
		}

		$response_object = $http_response->get_response_object();

		return isset( $response_object->redirects ) && $response_object->redirects > 0;
	}

	/**
	 * Returns why the URL may not be fetched, or null if it may. Reasons name the host but never the full URL.
	 *
	 * @param string $url The image URL.
	 *
	 * @return string|null
	 */
	protected function get_rejection_reason( string $url ): ?string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return 'not an absolute URL';
		}

		$host = strtolower( $parts['host'] );

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return sprintf( 'URL for host %s contains credentials', $host );
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return sprintf( 'scheme %s is not allowed for host %s', $scheme, $host );
		}

		$port         = isset( $parts['port'] ) ? (int) $parts['port'] : null;
		$site_origins = $this->get_site_origins();

		// The site's own hosts skip the address check as core does, so local sites keep working.
		if ( in_array( $host, array_column( $site_origins, 'host' ), true ) ) {
			return $this->site_port_matches( $port, $host, $site_origins ) ? null : sprintf( 'port %s is not the port the site uses on host %s', null === $port ? '(default)' : (string) $port, $host );
		}

		if ( $this->resolves_to_public_addresses( $host ) ) {
			return null;
		}

		// Core's filter for letting requests reach a non-public host, which `reject_unsafe_urls` also honors.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		if ( true === (bool) apply_filters( 'http_request_host_is_external', false, $host, $url ) ) {
			return null;
		}

		return sprintf( 'host %s does not resolve only to public addresses', $host );
	}

	/**
	 * Returns the host and port of the site's home, site and uploads URLs.
	 *
	 * @return array[] List of [ 'host' => string, 'port' => int|null ].
	 */
	protected function get_site_origins(): array {
		$upload_dir = wp_get_upload_dir();
		$urls       = [ home_url(), site_url(), $upload_dir['baseurl'] ?? '' ];

		$origins = [];
		foreach ( $urls as $site_url ) {
			$parts = wp_parse_url( (string) $site_url );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				continue;
			}

			$port = isset( $parts['port'] ) ? (int) $parts['port'] : null;

			$origins[] = [
				'host' => strtolower( $parts['host'] ),
				// An explicit default port is the same origin as no port.
				'port' => in_array( $port, [ 80, 443 ], true ) ? null : $port,
			];
		}

		return $origins;
	}

	/**
	 * Whether a URL port matches a port the site uses on the same host. A site URL without a port matches the default ports.
	 *
	 * @param int|null $port         The URL's port, or null if it has none.
	 * @param string   $host         Lower-case host.
	 * @param array[]  $site_origins The site's origins, from get_site_origins().
	 *
	 * @return bool
	 */
	protected function site_port_matches( ?int $port, string $host, array $site_origins ): bool {
		foreach ( $site_origins as $origin ) {
			if ( $origin['host'] !== $host ) {
				continue;
			}

			if ( null === $origin['port'] ? in_array( $port, [ null, 80, 443 ], true ) : $port === $origin['port'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether every address the host resolves to is public. When they are, a host name's
	 * addresses are kept so the download connects to them.
	 *
	 * Fails closed: a host that doesn't resolve is rejected.
	 *
	 * @param string $host Lower-case host, possibly an IP literal.
	 *
	 * @return bool
	 */
	protected function resolves_to_public_addresses( string $host ): bool {
		$host          = trim( $host, '[]' );
		$is_ip_literal = (bool) filter_var( $host, FILTER_VALIDATE_IP );

		$addresses = $is_ip_literal ? [ $host ] : $this->resolve_host( $host );

		if ( empty( $addresses ) ) {
			return false;
		}

		foreach ( $addresses as $address ) {
			if ( $this->is_blocked_address( (string) $address ) ) {
				return false;
			}
		}

		if ( ! $is_ip_literal ) {
			$this->checked_addresses = array_map( 'strval', $addresses );
		}

		return true;
	}

	/**
	 * Returns the cURL `CURLOPT_RESOLVE` entry (`host:port:address,...`) that connects the
	 * URL's host and port to the addresses that passed the address check, or null when the
	 * host has none, such as the site's own hosts, IP literals and hosts allowed through
	 * `http_request_host_is_external`.
	 *
	 * @param string $url The image URL, already accepted by get_rejection_reason().
	 *
	 * @return string|null
	 */
	protected function get_resolve_entry( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( empty( $this->checked_addresses ) || ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}

		// The host keeps the URL's spelling, which is what cURL receives.
		$port      = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === strtolower( $parts['scheme'] ?? '' ) ? 443 : 80 );
		$addresses = array_map(
			static fn( string $address ) => str_contains( $address, ':' ) ? "[{$address}]" : $address,
			$this->checked_addresses
		);

		return sprintf( '%s:%d:%s', $parts['host'], $port, implode( ',', $addresses ) );
	}

	/**
	 * Sets `CURLOPT_RESOLVE` on a cURL handle.
	 *
	 * @param resource|\CurlHandle $handle  The cURL handle.
	 * @param string[]             $entries `host:port:address,...` entries.
	 */
	protected function set_curl_resolve( $handle, array $entries ): void {
		if ( defined( 'CURLOPT_RESOLVE' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Runs inside core's own cURL request through `http_api_curl`.
			curl_setopt( $handle, CURLOPT_RESOLVE, $entries );
		}
	}

	/**
	 * Resolves a host name to its IPv4 and IPv6 addresses.
	 *
	 * @param string $host The host name.
	 *
	 * Returns no addresses when a lookup fails, so a host whose addresses can't all be
	 * checked is rejected rather than half-checked. Where `dns_get_record()` is disabled,
	 * only the IPv4 addresses are checked, as core does.
	 *
	 * @return string[]
	 */
	protected function resolve_host( string $host ): array {
		if ( ! $this->dns_records_available() ) {
			$addresses = $this->get_ipv4_addresses( $host );

			return false === $addresses ? [] : $addresses;
		}

		$records = $this->get_dns_records( $host, DNS_AAAA );
		if ( ! is_array( $records ) ) {
			return [];
		}

		$addresses = $this->get_ipv4_addresses( $host );
		if ( false === $addresses ) {
			// The system lookup failed. Continue only when DNS confirms the host has no IPv4 address at all.
			if ( [] !== $this->get_dns_records( $host, DNS_A ) ) {
				return [];
			}

			$addresses = [];
		}

		foreach ( $records as $record ) {
			if ( ! empty( $record['ipv6'] ) ) {
				$addresses[] = $record['ipv6'];
			}
		}

		return $addresses;
	}

	/**
	 * Whether `dns_get_record()` is available. Some hosts disable it.
	 *
	 * @return bool
	 */
	protected function dns_records_available(): bool {
		return function_exists( 'dns_get_record' );
	}

	/**
	 * Looks up DNS records of one type.
	 *
	 * @param string $host The host name.
	 * @param int    $type `DNS_A` or `DNS_AAAA`.
	 *
	 * @return array|false The records, or false if the lookup failed.
	 */
	protected function get_dns_records( string $host, int $type ) {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A failed lookup returns false and also emits a warning.
		return @dns_get_record( $host, $type );
	}

	/**
	 * Looks up a host's IPv4 addresses through the system resolver.
	 *
	 * @param string $host The host name.
	 *
	 * @return string[]|false The addresses, or false if the lookup failed.
	 */
	protected function get_ipv4_addresses( string $host ) {
		return gethostbynamel( $host );
	}

	/**
	 * Whether an IP address falls in a blocked range. Anything that isn't a valid IP is blocked.
	 *
	 * @param string $address IPv4 or IPv6 address.
	 *
	 * @return bool
	 */
	protected function is_blocked_address( string $address ): bool {
		$packed_address = inet_pton( $address );
		if ( false === $packed_address ) {
			return true;
		}

		foreach ( self::BLOCKED_ADDRESS_RANGES as $range ) {
			if ( $this->address_in_range( $packed_address, $range ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a packed IP address falls in a CIDR range of the same family.
	 *
	 * @param string $packed_address Address in packed form, from inet_pton().
	 * @param string $range          CIDR range, such as `10.0.0.0/8`.
	 *
	 * @return bool
	 */
	protected function address_in_range( string $packed_address, string $range ): bool {
		[ $subnet, $prefix_length ] = explode( '/', $range );

		$packed_subnet = inet_pton( $subnet );
		if ( false === $packed_subnet || strlen( $packed_subnet ) !== strlen( $packed_address ) ) {
			return false;
		}

		$prefix_length = (int) $prefix_length;
		$whole_bytes   = intdiv( $prefix_length, 8 );
		$remaining     = $prefix_length % 8;

		if ( substr( $packed_address, 0, $whole_bytes ) !== substr( $packed_subnet, 0, $whole_bytes ) ) {
			return false;
		}

		if ( 0 === $remaining ) {
			return true;
		}

		$mask = ( 0xff << ( 8 - $remaining ) ) & 0xff;

		return ( ord( $packed_address[ $whole_bytes ] ) & $mask ) === ( ord( $packed_subnet[ $whole_bytes ] ) & $mask );
	}
}
