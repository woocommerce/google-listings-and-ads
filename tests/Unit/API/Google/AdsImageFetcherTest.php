<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsImageFetcher;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidSourceImage;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use ArrayObject;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class AdsImageFetcherTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google
 */
class AdsImageFetcherTest extends UnitTest {

	/** @var MockObject|WP $wp */
	protected $wp;

	protected const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

	protected const PUBLIC_ADDRESSES = [ '93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c' ];

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->wp = $this->createMock( WP::class );

		// Pin the site URL so the fixtures don't depend on the test domain.
		$this->set_home_and_site_url( 'http://example.org' );
	}

	/**
	 * @dataProvider rejected_url_provider
	 *
	 * @param string $url The image URL.
	 */
	public function test_rejects_url_without_making_a_request( string $url ) {
		$this->assert_rejected_without_request( $this->get_fetcher( self::PUBLIC_ADDRESSES ), $url );
	}

	public function rejected_url_provider(): array {
		return [
			'credentials in URL'          => [ 'https://user:pass@cdn.example.com/image.gif' ],
			'user name in URL'            => [ 'https://user@cdn.example.com/image.gif' ],
			'other scheme'                => [ 'ftp://cdn.example.com/image.gif' ],
			'other scheme on site host'   => [ 'ftp://example.org/wp-content/uploads/image.gif' ],
			'other port on the site host' => [ 'http://example.org:6379/image.gif' ],
			'relative URL'                => [ '/wp-content/uploads/image.gif' ],
			'not a URL'                   => [ 'image.gif' ],
		];
	}

	/**
	 * @dataProvider blocked_address_provider
	 *
	 * @param string $address An address the host resolves to, next to a public one.
	 */
	public function test_rejects_host_that_resolves_to_a_blocked_address( string $address ) {
		$this->assert_rejected_without_request(
			$this->get_fetcher( [ self::PUBLIC_ADDRESSES[0], $address ] ),
			'https://cdn.example.com/image.gif'
		);
	}

	public function blocked_address_provider(): array {
		return [
			'IPv4 private 10/8'       => [ '10.0.0.5' ],
			'IPv4 private 172.16/12'  => [ '172.20.1.1' ],
			'IPv4 private 192.168'    => [ '192.168.1.1' ],
			'IPv4 loopback'           => [ '127.0.0.1' ],
			'IPv4 metadata'           => [ '169.254.169.254' ],
			'IPv4 CGNAT'              => [ '100.64.0.1' ],
			'IPv4 this network'       => [ '0.0.0.0' ],
			'IPv4 IETF assignments'   => [ '192.0.0.8' ],
			'IPv4 TEST-NET-1'         => [ '192.0.2.10' ],
			'IPv4 benchmarking'       => [ '198.19.0.1' ],
			'IPv4 multicast'          => [ '224.0.0.1' ],
			'IPv4 reserved'           => [ '240.0.0.1' ],
			'IPv4 broadcast'          => [ '255.255.255.255' ],
			'IPv6 loopback'           => [ '::1' ],
			'IPv6 unspecified'        => [ '::' ],
			'IPv6 IPv4-mapped'        => [ '::ffff:127.0.0.1' ],
			'IPv6 NAT64'              => [ '64:ff9b::a9fe:a9fe' ],
			'IPv6 6to4'               => [ '2002:a9fe:a9fe::1' ],
			'IPv6 Teredo'             => [ '2001:0:4136:e378::1' ],
			'IPv6 documentation'      => [ '2001:db8::1' ],
			'IPv6 documentation 3fff' => [ '3fff:0:1::1' ],
			'IPv6 unique local'       => [ 'fd00::1' ],
			'IPv6 link-local'         => [ 'fe80::1' ],
			'IPv6 site-local'         => [ 'fec0::1' ],
			'IPv6 multicast'          => [ 'ff02::1' ],
			'not an address'          => [ 'not-an-ip' ],
		];
	}

	public function test_rejects_host_that_does_not_resolve() {
		$this->assert_rejected_without_request( $this->get_fetcher( [] ), 'https://cdn.example.com/image.gif' );
	}

	/**
	 * @dataProvider allowed_url_provider
	 *
	 * @param string $url The image URL.
	 */
	public function test_fetches_allowed_url( string $url ) {
		$body = $this->get_image_body();

		$this->wp->expects( $this->once() )
			->method( 'wp_remote_get' )
			->with(
				$url,
				[
					'reject_unsafe_urls'  => true,
					'limit_response_size' => self::MAX_IMAGE_BYTES + 1,
					'timeout'             => 5,
					'redirection'         => 0,
				]
			)
			->willReturn( $this->get_image_response( $body ) );

		$this->assertEquals(
			[
				'body' => $body,
				'size' => strlen( $body ),
			],
			$this->get_fetcher( self::PUBLIC_ADDRESSES )->fetch( $url )
		);
	}

	public function allowed_url_provider(): array {
		return [
			// The test site is http://example.org, so this also covers sites served over plain http.
			'Media Library upload'    => [ 'http://example.org/wp-content/uploads/2026/12/image.gif' ],
			'site host over https'    => [ 'https://example.org/wp-content/uploads/image.gif' ],
			'site host in upper case' => [ 'http://EXAMPLE.org/wp-content/uploads/image.gif' ],
			'CDN or offload host'     => [ 'https://cdn.example.com/image.gif' ],
			'public host, mixed case' => [ 'https://CDN.Example.com/image.gif' ],
			'public host over http'   => [ 'http://cdn.example.com/image.gif' ],
			// Core's reject_unsafe_urls decides which ports other hosts may use.
			'public host on a port'   => [ 'https://cdn.example.com:8080/image.gif' ],
			'Google image host'       => [ 'https://tpc.googlesyndication.com/simgad/123' ],
			'Jetpack image CDN'       => [ 'https://i0.wp.com/example.org/wp-content/uploads/image.gif?resize=1200%2C628&ssl=1' ],
		];
	}

	/**
	 * @dataProvider blocked_ip_literal_provider
	 *
	 * @param string $host An IP literal host, as wp_parse_url() returns it.
	 */
	public function test_rejects_blocked_ip_literal( string $host ) {
		$fetcher = $this->get_fetcher( self::PUBLIC_ADDRESSES );
		$fetcher->expects( $this->never() )->method( 'resolve_host' );

		$this->assert_rejected_without_request( $fetcher, "https://{$host}/image.gif" );
	}

	public function blocked_ip_literal_provider(): array {
		return [
			'IPv4 metadata'   => [ '169.254.169.254' ],
			'IPv4 private'    => [ '10.0.0.1' ],
			'IPv6 loopback'   => [ '[::1]' ],
			'IPv6 mapped'     => [ '[::ffff:127.0.0.1]' ],
			'IPv6 link-local' => [ '[fe80::1]' ],
		];
	}

	public function test_fetches_public_ip_literal() {
		$fetcher = $this->get_fetcher( [ '10.0.0.1' ] );
		$fetcher->expects( $this->never() )->method( 'resolve_host' );

		$this->wp->expects( $this->once() )
			->method( 'wp_remote_get' )
			->willReturn( $this->get_image_response( $this->get_image_body() ) );

		$fetcher->fetch( 'https://93.184.215.14/image.gif' );
	}

	public function test_site_url_with_explicit_default_port_matches_url_without_port() {
		$this->set_home_and_site_url( 'https://example.org:443' );

		$this->wp->expects( $this->once() )
			->method( 'wp_remote_get' )
			->willReturn( $this->get_image_response( $this->get_image_body() ) );

		$this->get_fetcher( self::PUBLIC_ADDRESSES )->fetch( 'https://example.org/wp-content/uploads/image.gif' );
	}

	public function test_forces_redirects_off_while_fetching() {
		$url = 'https://cdn.example.com/image.gif';
		add_filter(
			'http_request_args',
			function ( $args ) {
				$args['redirection'] = 5;
				return $args;
			}
		);

		$redirection = null;
		$this->wp->expects( $this->once() )
			->method( 'wp_remote_get' )
			->willReturnCallback(
				function ( $request_url, $args ) use ( &$redirection ) {
					$redirection = apply_filters( 'http_request_args', $args, $request_url )['redirection'];
					return $this->get_image_response( $this->get_image_body() );
				}
			);

		$this->get_fetcher( self::PUBLIC_ADDRESSES )->fetch( $url );

		$this->assertSame( 0, $redirection );
		$this->assertSame( 5, apply_filters( 'http_request_args', [ 'redirection' => 3 ], $url )['redirection'] );
	}

	public function test_rejects_response_that_followed_redirects() {
		$requests_response              = new \WpOrg\Requests\Response();
		$requests_response->status_code = 200;
		$requests_response->redirects   = 1;

		$response                  = $this->get_image_response( $this->get_image_body() );
		$response['http_response'] = new \WP_HTTP_Requests_Response( $requests_response );

		$this->wp->method( 'wp_remote_get' )->willReturn( $response );

		$this->assert_fetch_throws( InvalidSourceImage::REASON_FETCH_FAILED );
	}

	public function test_logs_the_reason_without_the_full_url() {
		$messages = [];
		add_action(
			'woocommerce_gla_debug_message',
			function ( $message ) use ( &$messages ) {
				$messages[] = $message;
			}
		);

		$this->assert_rejected_without_request(
			$this->get_fetcher( [ '10.0.0.1' ] ),
			'https://internal.example.net/secret-path?token=abc'
		);

		$this->assertCount( 1, $messages );
		$this->assertStringContainsString( 'host internal.example.net does not resolve only to public addresses', $messages[0] );
		$this->assertStringNotContainsString( 'secret-path', $messages[0] );
		$this->assertStringNotContainsString( 'token', $messages[0] );
	}

	public function test_site_host_skips_the_address_check() {
		$fetcher = $this->get_fetcher( [ '127.0.0.1' ] );
		$fetcher->expects( $this->never() )->method( 'resolve_host' );

		$this->wp->expects( $this->once() )
			->method( 'wp_remote_get' )
			->willReturn( $this->get_image_response( $this->get_image_body() ) );

		$fetcher->fetch( 'http://example.org/wp-content/uploads/image.gif' );
	}

	public function test_site_host_with_a_port_requires_that_port() {
		$this->set_home_and_site_url( 'http://localhost:8883' );

		$this->wp->expects( $this->once() )
			->method( 'wp_remote_get' )
			->willReturn( $this->get_image_response( $this->get_image_body() ) );

		$fetcher = $this->get_fetcher( self::PUBLIC_ADDRESSES );
		$fetcher->fetch( 'http://localhost:8883/wp-content/uploads/image.gif' );

		$this->assert_rejected( $fetcher, 'http://localhost/wp-content/uploads/image.gif' );
		$this->assert_rejected( $fetcher, 'http://localhost:6379/wp-content/uploads/image.gif' );
	}

	public function test_uploads_host_is_allowed() {
		add_filter(
			'upload_dir',
			function ( $upload_dir ) {
				$upload_dir['baseurl'] = 'https://uploads.example.net/wp-content/uploads';
				return $upload_dir;
			}
		);

		$this->wp->expects( $this->once() )
			->method( 'wp_remote_get' )
			->willReturn( $this->get_image_response( $this->get_image_body() ) );

		$this->get_fetcher( self::PUBLIC_ADDRESSES )->fetch( 'https://uploads.example.net/wp-content/uploads/image.gif' );
	}

	public function test_core_external_host_filter_can_allow_a_non_public_host() {
		$url       = 'https://media.internal.example.net/image.gif';
		$arguments = [];

		add_filter(
			'http_request_host_is_external',
			function ( $is_external, $host, $filtered_url ) use ( &$arguments ) {
				$arguments = [ $host, $filtered_url ];
				return 'media.internal.example.net' === $host;
			},
			10,
			3
		);

		$this->wp->expects( $this->once() )
			->method( 'wp_remote_get' )
			->willReturn( $this->get_image_response( $this->get_image_body() ) );

		$fetcher = $this->get_fetcher( [ '10.0.0.5' ] );
		$fetcher->fetch( $url );

		$this->assertSame( [ 'media.internal.example.net', $url ], $arguments );
	}

	public function test_core_external_host_filter_is_not_applied_to_public_hosts() {
		$calls = 0;
		add_filter(
			'http_request_host_is_external',
			function ( $is_external ) use ( &$calls ) {
				++$calls;
				return $is_external;
			}
		);

		$this->wp->method( 'wp_remote_get' )->willReturn( $this->get_image_response( $this->get_image_body() ) );

		$this->get_fetcher( self::PUBLIC_ADDRESSES )->fetch( 'https://cdn.example.com/image.gif' );

		$this->assertSame( 0, $calls );
	}

	/**
	 * @dataProvider redirect_status_provider
	 *
	 * @param int $status The redirect status code.
	 */
	public function test_rejects_redirect_response( int $status ) {
		$this->wp->method( 'wp_remote_get' )
			->willReturn(
				[
					'body'     => $this->get_image_body(),
					'headers'  => new ArrayObject(
						[
							'content-type' => 'image/gif',
							'location'     => 'http://169.254.169.254/',
						]
					),
					'response' => [ 'code' => $status ],
				]
			);

		$this->assert_fetch_throws( InvalidSourceImage::REASON_FETCH_FAILED );
	}

	public function redirect_status_provider(): array {
		return [
			'301' => [ 301 ],
			'302' => [ 302 ],
			'307' => [ 307 ],
		];
	}

	public function test_rejects_request_error() {
		$this->wp->method( 'wp_remote_get' )->willReturn( new WP_Error( 'http_request_failed', 'A valid URL was not provided.' ) );

		$this->assert_fetch_throws( InvalidSourceImage::REASON_FETCH_FAILED );
	}

	public function test_rejects_non_200_response() {
		$this->wp->method( 'wp_remote_get' )
			->willReturn(
				[
					'body'     => '<html>Not Found</html>',
					'headers'  => new ArrayObject( [ 'content-type' => 'image/jpeg' ] ),
					'response' => [ 'code' => 404 ],
				]
			);

		$this->assert_fetch_throws( InvalidSourceImage::REASON_FETCH_FAILED );
	}

	public function test_rejects_non_image_content_type() {
		$this->wp->method( 'wp_remote_get' )
			->willReturn(
				[
					'body'     => $this->get_image_body(),
					'headers'  => new ArrayObject( [ 'content-type' => 'text/html; charset=UTF-8' ] ),
					'response' => [ 'code' => 200 ],
				]
			);

		$this->assert_fetch_throws( InvalidSourceImage::REASON_FETCH_FAILED );
	}

	public function test_rejects_oversized_content_length() {
		$this->wp->method( 'wp_remote_get' )
			->willReturn( $this->get_image_response( $this->get_image_body(), [ 'content-length' => self::MAX_IMAGE_BYTES + 1 ] ) );

		$this->assert_fetch_throws( InvalidSourceImage::REASON_TOO_LARGE );
	}

	public function test_rejects_oversized_body() {
		$this->wp->method( 'wp_remote_get' )
			->willReturn( $this->get_image_response( $this->get_image_body( self::MAX_IMAGE_BYTES + 1 ), [ 'content-length' => 1024 ] ) );

		$this->assert_fetch_throws( InvalidSourceImage::REASON_TOO_LARGE );
	}

	public function test_rejects_body_that_is_not_an_image() {
		$this->wp->method( 'wp_remote_get' )
			->willReturn( $this->get_image_response( '<html>Not an image</html>' ) );

		$this->assert_fetch_throws( InvalidSourceImage::REASON_FETCH_FAILED );
	}

	public function test_rejects_unsupported_image_type() {
		// A BMP header, which Google Ads doesn't accept as an image asset.
		$this->wp->method( 'wp_remote_get' )
			->willReturn( $this->get_image_response( base64_decode( 'Qk06AAAAAAAAADYAAAAoAAAAAQAAAAEAAAABABgAAAAAAAQAAAAAAAAAAAAAAAAAAAAAAAAA////AA==' ) ) );

		$this->assert_fetch_throws( InvalidSourceImage::REASON_FETCH_FAILED );
	}

	/**
	 * @dataProvider pinned_url_provider
	 *
	 * @param string $url            The image URL.
	 * @param string $expected_entry The expected CURLOPT_RESOLVE entry.
	 */
	public function test_connects_to_the_checked_addresses( string $url, string $expected_entry ) {
		$handle  = new \stdClass();
		$fetcher = $this->get_fetcher( self::PUBLIC_ADDRESSES, [ 'set_curl_resolve' ] );
		$fetcher->expects( $this->once() )
			->method( 'set_curl_resolve' )
			->with( $this->identicalTo( $handle ), [ $expected_entry ] );

		$this->wp->expects( $this->once() )
			->method( 'wp_remote_get' )
			->willReturnCallback(
				function ( $request_url, $args ) use ( $handle ) {
					// Core normalizes the URL before cURL gets it, for example the scheme's case.
					do_action( 'http_api_curl', $handle, $args, strtolower( $request_url ) );
					return $this->get_image_response( $this->get_image_body() );
				}
			);

		$fetcher->fetch( $url );

		// Requests sent after the download aren't affected.
		do_action( 'http_api_curl', $handle, [], $url );
	}

	public function pinned_url_provider(): array {
		$addresses = '93.184.215.14,[2606:2800:21f:cb07:6820:80da:af6b:8b2c]';

		return [
			'https default port' => [ 'https://cdn.example.com/image.gif', "cdn.example.com:443:{$addresses}" ],
			'http default port'  => [ 'http://cdn.example.com/image.gif', "cdn.example.com:80:{$addresses}" ],
			'explicit port'      => [ 'https://cdn.example.com:8080/image.gif', "cdn.example.com:8080:{$addresses}" ],
			'upper-case scheme'  => [ 'HTTPS://cdn.example.com/image.gif', "cdn.example.com:443:{$addresses}" ],
			'mixed-case host'    => [ 'https://CDN.Example.com/image.gif', "CDN.Example.com:443:{$addresses}" ],
		];
	}

	/**
	 * @dataProvider unpinned_url_provider
	 *
	 * @param string   $url       The image URL.
	 * @param string[] $addresses The addresses the host resolves to.
	 */
	public function test_does_not_pin_hosts_that_skip_the_address_check( string $url, array $addresses ) {
		add_filter(
			'http_request_host_is_external',
			function ( $is_external, $host ) {
				return $is_external || 'internal.example.com' === $host;
			},
			10,
			2
		);

		$fetcher = $this->get_fetcher( $addresses, [ 'set_curl_resolve' ] );
		$fetcher->expects( $this->never() )->method( 'set_curl_resolve' );

		$this->wp->expects( $this->once() )
			->method( 'wp_remote_get' )
			->willReturnCallback(
				function ( $request_url, $args ) {
					do_action( 'http_api_curl', new \stdClass(), $args, $request_url );
					return $this->get_image_response( $this->get_image_body() );
				}
			);

		$fetcher->fetch( $url );
	}

	public function unpinned_url_provider(): array {
		return [
			'site host'                 => [ 'http://example.org/wp-content/uploads/image.gif', self::PUBLIC_ADDRESSES ],
			'public IP literal'         => [ 'https://93.184.215.14/image.gif', [] ],
			'host allowed by core hook' => [ 'https://internal.example.com/image.gif', [ '10.0.0.5' ] ],
		];
	}

	public function test_does_not_pin_addresses_from_an_earlier_fetch() {
		$fetcher = $this->get_fetcher( self::PUBLIC_ADDRESSES, [ 'set_curl_resolve' ] );
		$fetcher->expects( $this->once() )->method( 'set_curl_resolve' );

		$this->wp->expects( $this->exactly( 2 ) )
			->method( 'wp_remote_get' )
			->willReturnCallback(
				function ( $request_url, $args ) {
					do_action( 'http_api_curl', new \stdClass(), $args, $request_url );
					return $this->get_image_response( $this->get_image_body() );
				}
			);

		$fetcher->fetch( 'https://cdn.example.com/image.gif' );
		$fetcher->fetch( 'http://example.org/wp-content/uploads/image.gif' );
	}

	/**
	 * @dataProvider dns_lookup_provider
	 *
	 * @param bool        $records_available Whether dns_get_record() exists.
	 * @param array|false $aaaa_records      The AAAA lookup result.
	 * @param array|false $ipv4_addresses    The system IPv4 lookup result.
	 * @param array|false $a_records         The A lookup result, used when the system lookup fails.
	 * @param string[]    $expected          The expected addresses.
	 */
	public function test_resolve_host( bool $records_available, $aaaa_records, $ipv4_addresses, $a_records, array $expected ) {
		$fetcher = $this->getMockBuilder( AdsImageFetcher::class )
			->setConstructorArgs( [ $this->wp ] )
			->onlyMethods( [ 'dns_records_available', 'get_dns_records', 'get_ipv4_addresses' ] )
			->getMock();
		$fetcher->method( 'dns_records_available' )->willReturn( $records_available );
		$fetcher->method( 'get_ipv4_addresses' )->with( 'cdn.example.com' )->willReturn( $ipv4_addresses );
		$fetcher->method( 'get_dns_records' )
			->willReturnCallback(
				function ( $host, $type ) use ( $aaaa_records, $a_records ) {
					$this->assertSame( 'cdn.example.com', $host );
					return DNS_AAAA === $type ? $aaaa_records : $a_records;
				}
			);

		$resolve_host = new \ReflectionMethod( AdsImageFetcher::class, 'resolve_host' );
		$resolve_host->setAccessible( true );

		$this->assertSame( $expected, $resolve_host->invoke( $fetcher, 'cdn.example.com' ) );
	}

	public function dns_lookup_provider(): array {
		$ipv4 = '93.184.215.14';
		$ipv6 = '2606:2800:21f:cb07:6820:80da:af6b:8b2c';

		return [
			'IPv4 and IPv6'                         => [ true, [ [ 'ipv6' => $ipv6 ] ], [ $ipv4 ], [], [ $ipv4, $ipv6 ] ],
			'IPv4 only'                             => [ true, [], [ $ipv4 ], [], [ $ipv4 ] ],
			'AAAA record without an address'        => [ true, [ [ 'type' => 'AAAA' ] ], [ $ipv4 ], [], [ $ipv4 ] ],
			'AAAA lookup fails'                     => [ true, false, [ $ipv4 ], [], [] ],
			'IPv6 only, DNS confirms no A records'  => [ true, [ [ 'ipv6' => $ipv6 ] ], false, [], [ $ipv6 ] ],
			'IPv4 lookup fails but A records exist' => [ true, [ [ 'ipv6' => $ipv6 ] ], false, [ [ 'ip' => $ipv4 ] ], [] ],
			'IPv4 lookup and A query both fail'     => [ true, [ [ 'ipv6' => $ipv6 ] ], false, false, [] ],
			'no records at all'                     => [ true, [], false, [], [] ],
			'dns_get_record disabled'               => [ false, false, [ $ipv4 ], false, [ $ipv4 ] ],
			'dns_get_record disabled, lookup fails' => [ false, false, false, false, [] ],
		];
	}

	/**
	 * Returns a fetcher whose DNS lookups return the given addresses.
	 *
	 * @param string[] $addresses     The resolved addresses.
	 * @param string[] $extra_methods Other methods to mock.
	 *
	 * @return MockObject|AdsImageFetcher
	 */
	protected function get_fetcher( array $addresses, array $extra_methods = [] ) {
		$fetcher = $this->getMockBuilder( AdsImageFetcher::class )
			->setConstructorArgs( [ $this->wp ] )
			->onlyMethods( array_merge( [ 'resolve_host' ], $extra_methods ) )
			->getMock();
		$fetcher->method( 'resolve_host' )->willReturn( $addresses );

		return $fetcher;
	}

	/**
	 * Points the home and site URLs at the given URL for this test.
	 *
	 * @param string $url The URL.
	 */
	protected function set_home_and_site_url( string $url ) {
		add_filter( 'home_url', fn() => $url );
		add_filter( 'site_url', fn() => $url );
		add_filter(
			'upload_dir',
			function ( $upload_dir ) use ( $url ) {
				$upload_dir['baseurl'] = $url . '/wp-content/uploads';
				return $upload_dir;
			}
		);
	}

	/**
	 * Asserts the URL is rejected and no request is made.
	 *
	 * @param AdsImageFetcher $fetcher The fetcher.
	 * @param string          $url     The image URL.
	 */
	protected function assert_rejected_without_request( AdsImageFetcher $fetcher, string $url ) {
		$this->wp->expects( $this->never() )->method( 'wp_remote_get' );

		$this->assert_rejected( $fetcher, $url );
	}

	/**
	 * Asserts the URL is rejected with the fetch_failed reason and message.
	 *
	 * @param AdsImageFetcher $fetcher The fetcher.
	 * @param string          $url     The image URL.
	 */
	protected function assert_rejected( AdsImageFetcher $fetcher, string $url ) {
		try {
			$fetcher->fetch( $url );
			$this->fail( 'Expected InvalidSourceImage to be thrown.' );
		} catch ( InvalidSourceImage $e ) {
			$this->assertEquals( InvalidSourceImage::REASON_FETCH_FAILED, $e->get_reason() );
			$this->assertEquals( sprintf( 'There was a problem loading the url: %s', $url ), $e->getMessage() );
		}
	}

	/**
	 * Asserts fetching a public URL throws InvalidSourceImage with the given reason.
	 *
	 * @param string $reason The expected InvalidSourceImage reason.
	 */
	protected function assert_fetch_throws( string $reason ) {
		try {
			$this->get_fetcher( self::PUBLIC_ADDRESSES )->fetch( 'https://cdn.example.com/image.gif' );
			$this->fail( 'Expected InvalidSourceImage to be thrown.' );
		} catch ( InvalidSourceImage $e ) {
			$this->assertEquals( $reason, $e->get_reason() );
		}
	}

	/**
	 * Returns a GIF image body padded to the given size.
	 *
	 * @param int $size The body size in bytes. Defaults to the bare GIF.
	 *
	 * @return string The image body.
	 */
	protected function get_image_body( int $size = 0 ): string {
		$gif = base64_decode( 'R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==' );

		return str_pad( $gif, $size, "\0" );
	}

	/**
	 * Returns a successful wp_remote_get response for an image.
	 *
	 * @param string $body    The response body.
	 * @param array  $headers Extra response headers.
	 *
	 * @return array The response.
	 */
	protected function get_image_response( string $body, array $headers = [] ): array {
		return [
			'body'     => $body,
			'headers'  => new ArrayObject( $headers + [ 'content-type' => 'image/gif' ] ),
			'response' => [ 'code' => 200 ],
		];
	}
}
