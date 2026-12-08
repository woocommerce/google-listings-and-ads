<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\SearchConsole;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Connection as GoogleConnection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\SiteVerification;
use Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole\Connection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole\SearchConsoleApiException;
use Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole\SitesService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole\VerificationService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Client;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\BadResponseException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\RequestException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Handler\MockHandler;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\HandlerStack;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Middleware;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Psr7\Request;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Psr7\Response;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Container;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class ConnectionTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\SearchConsole
 */
class ConnectionTest extends UnitTest {

	/** @var Container $container */
	protected $container;

	/** @var Connection $connection */
	protected $connection;

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var MockObject|MerchantCenterService $merchant_center */
	protected $merchant_center;

	/** @var MockObject|SitesService $sites_service */
	protected $sites_service;

	/** @var MockObject|VerificationService $verification_service */
	protected $verification_service;

	protected const CONNECT_SERVER_ROOT = 'https://wcs.example.com/';

	public function setUp(): void {
		parent::setUp();

		$this->container = new Container();
		$this->container->add( 'connect_server_root', self::CONNECT_SERVER_ROOT );

		$this->options              = $this->createMock( OptionsInterface::class );
		$this->merchant_center      = $this->createMock( MerchantCenterService::class );
		$this->sites_service        = $this->createMock( SitesService::class );
		$this->verification_service = $this->createMock( VerificationService::class );

		$this->connection = new Connection( $this->sites_service, $this->verification_service );
		$this->connection->set_container( $this->container );
		$this->connection->set_options_object( $this->options );
		$this->connection->set_merchant_center_object( $this->merchant_center );
	}

	public function test_get_scopes_returns_the_scopes_it_adds_to_the_shared_connection() {
		$this->assertSame( [ Connection::SCOPE_WEBMASTERS ], $this->connection->get_scopes() );
	}

	public function test_connect_returns_oauth_url_on_success() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$mock_handler = new MockHandler(
			[
				new Response( 200, [], wp_json_encode( [ 'oauthUrl' => 'https://accounts.google.com/oauth' ] ) ),
			]
		);
		$handlers     = HandlerStack::create( $mock_handler );
		$client       = new Client( [ 'handler' => $handlers ] );
		$this->container->add( Client::class, $client );

		$url = $this->connection->connect( 'https://example.com/return' );

		$this->assertEquals( 'https://accounts.google.com/oauth', $url );
	}

	public function test_connect_requests_the_webmasters_scope_on_the_shared_google_mc_connection() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$mock_handler = new MockHandler(
			[
				new Response( 200, [], wp_json_encode( [ 'oauthUrl' => 'https://accounts.google.com/oauth' ] ) ),
			]
		);
		$history      = [];
		$stack        = HandlerStack::create( $mock_handler );
		$stack->push( Middleware::history( $history ) );
		$client = new Client( [ 'handler' => $stack ] );
		$this->container->add( Client::class, $client );

		$this->connection->connect( 'https://example.com/return' );

		$this->assertCount( 1, $history );
		$request = $history[0]['request'];
		$this->assertEquals( self::CONNECT_SERVER_ROOT . 'google/connection/google-mc', (string) $request->getUri() );

		$body = json_decode( (string) $request->getBody(), true );
		$this->assertEquals( 'https://example.com/return', $body['returnUrl'] );
		$this->assertEquals( [ Connection::SCOPE_WEBMASTERS ], $body['additionalScopes'] );
	}

	public function test_connect_keeps_the_tag_manager_scopes() {
		$tag_manager_scopes = [
			'https://www.googleapis.com/auth/tagmanager.readonly',
			'https://www.googleapis.com/auth/tagmanager.edit.containers',
		];
		$google             = $this->createMock( GoogleConnection::class );
		$google->method( 'get_granted_feature_scopes' )->willReturn( $tag_manager_scopes );
		$this->container->add( GoogleConnection::class, $google );

		$history = [];
		$stack   = HandlerStack::create( new MockHandler( [ new Response( 200, [], wp_json_encode( [ 'oauthUrl' => 'https://accounts.google.com/oauth' ] ) ) ] ) );
		$stack->push( Middleware::history( $history ) );
		$this->container->add( Client::class, new Client( [ 'handler' => $stack ] ) );

		$this->connection->connect( 'https://example.com/return' );

		$body = json_decode( (string) $history[0]['request']->getBody(), true );
		$this->assertSame( array_merge( [ Connection::SCOPE_WEBMASTERS ], $tag_manager_scopes ), $body['additionalScopes'] );
	}

	public function test_connect_includes_login_hint_when_provided() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$mock_handler = new MockHandler(
			[
				new Response( 200, [], wp_json_encode( [ 'oauthUrl' => 'https://accounts.google.com/oauth' ] ) ),
			]
		);
		$history      = [];
		$stack        = HandlerStack::create( $mock_handler );
		$stack->push( Middleware::history( $history ) );
		$this->container->add( Client::class, new Client( [ 'handler' => $stack ] ) );

		$this->connection->connect( 'https://example.com/return', 'merchant@example.com' );

		$body = json_decode( (string) $history[0]['request']->getBody(), true );
		$this->assertEquals( 'merchant@example.com', $body['loginHint'] );
	}

	public function test_connect_omits_login_hint_when_not_provided() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$mock_handler = new MockHandler(
			[
				new Response( 200, [], wp_json_encode( [ 'oauthUrl' => 'https://accounts.google.com/oauth' ] ) ),
			]
		);
		$history      = [];
		$stack        = HandlerStack::create( $mock_handler );
		$stack->push( Middleware::history( $history ) );
		$this->container->add( Client::class, new Client( [ 'handler' => $stack ] ) );

		$this->connection->connect( 'https://example.com/return' );

		$body = json_decode( (string) $history[0]['request']->getBody(), true );
		$this->assertArrayNotHasKey( 'loginHint', $body );
	}

	public function test_connect_throws_exception_when_oauth_url_missing() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$mock_handler = new MockHandler(
			[
				new Response( 200, [], wp_json_encode( [] ) ),
			]
		);
		$handlers     = HandlerStack::create( $mock_handler );
		$client       = new Client( [ 'handler' => $handlers ] );
		$this->container->add( Client::class, $client );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Unable to connect Search Console account' );

		$this->connection->connect( 'https://example.com/return' );
	}

	public function test_connect_throws_exception_on_client_exception() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$mock_handler = new MockHandler(
			[
				new RequestException(
					'Connection timeout',
					new Request( 'POST', 'https://example.com' )
				),
			]
		);
		$handlers     = HandlerStack::create( $mock_handler );
		$client       = new Client( [ 'handler' => $handlers ] );
		$this->container->add( Client::class, $client );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Unable to connect Search Console account' );

		$this->connection->connect( 'https://example.com/return' );
	}

	public function test_disconnect_persists_an_explicit_disconnected_state_without_calling_the_remote_endpoint() {
		// The connection URL is shared with Merchant Center/Ads (`google/connection/google-mc`),
		// so disconnect() must never call it — doing so would tear down that shared connection
		// instead of just Search Console's own local state. No Client is registered in the
		// container at all, so any attempt to use one would throw.
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::SEARCH_CONSOLE,
				[
					'property'      => null,
					'property_type' => null,
					'verified'      => SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
					'state'         => Connection::STATE_DISCONNECTED,
				]
			);

		$this->assertEquals( 'Successfully disconnected.', $this->connection->disconnect() );
	}

	public function test_get_connection_status_returns_disconnected_without_resolving_property_after_a_local_disconnect() {
		$this->options->method( 'get' )->willReturn(
			self::default_connection_data( [ 'state' => Connection::STATE_DISCONNECTED ] )
		);

		// No Client is registered in the container, and resolve_property() must never be
		// called — either would only happen if this fell through to the normal remote-status/
		// property-resolution path instead of short-circuiting on the disconnect first.
		$this->sites_service->expects( $this->never() )->method( 'resolve_property' );

		$this->assertEquals(
			[ 'status' => Connection::STATE_DISCONNECTED ],
			$this->connection->get_connection_status()
		);
	}

	public function test_connect_does_not_clear_a_prior_local_disconnect() {
		// Clearing the marker here, before the merchant even reaches Google's consent screen,
		// would let a cancelled reconnect attempt silently resolve back to the previous
		// account — only complete_setup() may clear it now.
		$this->options->method( 'get' )->willReturn(
			self::default_connection_data( [ 'state' => Connection::STATE_DISCONNECTED ] )
		);
		$this->options->expects( $this->never() )->method( 'update' );

		$mock_handler = new MockHandler(
			[
				new Response( 200, [], wp_json_encode( [ 'oauthUrl' => 'https://accounts.google.com/oauth' ] ) ),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$url = $this->connection->connect( 'https://example.com/return' );

		$this->assertEquals( 'https://accounts.google.com/oauth', $url );
	}

	public function test_complete_setup_clears_a_prior_local_disconnect() {
		$this->options->method( 'get' )->willReturn(
			self::default_connection_data( [ 'state' => Connection::STATE_DISCONNECTED ] )
		);

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::SEARCH_CONSOLE,
				self::default_connection_data( [ 'state' => null ] )
			)
			->willReturn( true );

		$this->assertTrue( $this->connection->complete_setup() );
	}

	public function test_complete_setup_is_a_noop_when_not_disconnected() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );
		$this->options->expects( $this->never() )->method( 'update' );

		$this->assertTrue( $this->connection->complete_setup() );
	}

	public function test_get_status_returns_decoded_response_on_success() {
		$mock_handler = new MockHandler(
			[
				new Response( 200, [], wp_json_encode( [ 'status' => 'connected' ] ) ),
			]
		);
		$handlers     = HandlerStack::create( $mock_handler );
		$client       = new Client( [ 'handler' => $handlers ] );
		$this->container->add( Client::class, $client );

		$this->assertEquals( [ 'status' => 'connected' ], $this->connection->get_status() );
	}

	public function test_get_status_throws_exception_on_client_exception() {
		$mock_handler = new MockHandler(
			[
				new RequestException(
					'Connection timeout',
					new Request( 'GET', 'https://example.com' )
				),
			]
		);
		$handlers     = HandlerStack::create( $mock_handler );
		$client       = new Client( [ 'handler' => $handlers ] );
		$this->container->add( Client::class, $client );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Error retrieving status' );
		$this->expectExceptionCode( 0 );

		$this->connection->get_status();
	}

	public function test_get_status_preserves_http_status_code_on_bad_response_exception() {
		$mock_handler = new MockHandler(
			[
				new BadResponseException(
					'Unauthorized',
					new Request( 'GET', 'https://example.com' ),
					new Response( 401 )
				),
			]
		);
		$handlers     = HandlerStack::create( $mock_handler );
		$client       = new Client( [ 'handler' => $handlers ] );
		$this->container->add( Client::class, $client );

		$this->expectException( Exception::class );
		$this->expectExceptionCode( 401 );

		$this->connection->get_status();
	}

	public function test_should_skip_auth_returns_true_when_merchant_center_connected() {
		$this->merchant_center->expects( $this->once() )
			->method( 'is_connected' )
			->willReturn( true );

		$this->assertTrue( $this->connection->should_skip_auth() );
	}

	public function test_should_skip_auth_returns_false_when_merchant_center_not_connected() {
		$this->merchant_center->expects( $this->once() )
			->method( 'is_connected' )
			->willReturn( false );

		$this->assertFalse( $this->connection->should_skip_auth() );
	}

	public function test_get_connection_data_returns_default_when_nothing_stored() {
		$this->options->expects( $this->once() )
			->method( 'get' )
			->with( OptionsInterface::SEARCH_CONSOLE, $this->anything() )
			->willReturnArgument( 1 );

		$this->assertEquals(
			[
				'property'      => null,
				'property_type' => null,
				'verified'      => SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
				'state'         => null,
			],
			$this->connection->get_connection_data()
		);
	}

	public function test_get_connection_data_returns_stored_value() {
		$stored = [
			'property'      => 'https://example.com/',
			'property_type' => 'url_prefix',
			'verified'      => SiteVerification::VERIFICATION_STATUS_VERIFIED,
			'state'         => null,
		];

		$this->options->expects( $this->once() )
			->method( 'get' )
			->with( OptionsInterface::SEARCH_CONSOLE, $this->anything() )
			->willReturn( $stored );

		$this->assertEquals( $stored, $this->connection->get_connection_data() );
	}

	public function test_is_connected_from_stored_data_when_the_stored_property_is_connected_and_verified() {
		$this->options->method( 'get' )
			->with( OptionsInterface::SEARCH_CONSOLE, $this->anything() )
			->willReturn(
				[
					'property'      => 'https://example.com/',
					'property_type' => 'url_prefix',
					'verified'      => SiteVerification::VERIFICATION_STATUS_VERIFIED,
					'state'         => Connection::STATE_CONNECTED,
				]
			);

		$this->assertTrue( $this->connection->is_connected_from_stored_data() );
	}

	public function test_get_connected_property_returns_the_stored_connected_property() {
		$this->options->method( 'get' )
			->with( OptionsInterface::SEARCH_CONSOLE, $this->anything() )
			->willReturn(
				[
					'property' => 'sc-domain:example.com',
					'verified' => SiteVerification::VERIFICATION_STATUS_VERIFIED,
					'state'    => Connection::STATE_CONNECTED,
				]
			);

		$this->assertSame( 'sc-domain:example.com', $this->connection->get_connected_property() );
	}

	/**
	 * @dataProvider not_connected_stored_data_provider
	 *
	 * @param array $stored Stored connection data.
	 */
	public function test_get_connected_property_throws_when_not_connected( array $stored ) {
		$this->options->method( 'get' )
			->with( OptionsInterface::SEARCH_CONSOLE, $this->anything() )
			->willReturn( $stored );

		$this->expectException( Exception::class );
		$this->expectExceptionCode( 400 );
		$this->expectExceptionMessage( 'Search Console is not connected to a verified property.' );

		$this->connection->get_connected_property();
	}

	/**
	 * @dataProvider not_connected_stored_data_provider
	 *
	 * @param array $stored Stored connection data.
	 */
	public function test_is_connected_from_stored_data_is_false_when_not_connected( array $stored ) {
		$this->options->method( 'get' )
			->with( OptionsInterface::SEARCH_CONSOLE, $this->anything() )
			->willReturn( $stored );

		$this->assertFalse( $this->connection->is_connected_from_stored_data() );
	}

	/**
	 * Stored connection data that doesn't amount to a connected, verified property.
	 *
	 * @return array
	 */
	public function not_connected_stored_data_provider(): array {
		$verified = [
			'property'      => 'https://example.com/',
			'property_type' => 'url_prefix',
			'verified'      => SiteVerification::VERIFICATION_STATUS_VERIFIED,
		];

		return [
			'nothing stored'         => [ self::default_connection_data() ],
			'disconnected'           => [ array_merge( $verified, [ 'state' => Connection::STATE_DISCONNECTED ] ) ],
			'needs reconnecting'     => [ array_merge( $verified, [ 'state' => Connection::STATE_RECONNECT ] ) ],
			'action needed'          => [ array_merge( $verified, [ 'state' => Connection::STATE_ACTION_NEEDED ] ) ],
			'connected, no property' => [
				array_merge(
					$verified,
					[
						'property' => null,
						'state'    => Connection::STATE_CONNECTED,
					]
				),
			],
			'connected, unverified'  => [
				array_merge(
					$verified,
					[
						'verified' => SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
						'state'    => Connection::STATE_CONNECTED,
					]
				),
			],
		];
	}

	public function test_update_connection_data_merges_onto_existing_data() {
		$this->options->method( 'get' )
			->with( OptionsInterface::SEARCH_CONSOLE, $this->anything() )
			->willReturn(
				[
					'property'      => 'https://example.com/',
					'property_type' => 'url_prefix',
					'verified'      => SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
					'state'         => null,
				]
			);

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::SEARCH_CONSOLE,
				[
					'property'      => 'https://example.com/',
					'property_type' => 'url_prefix',
					'verified'      => SiteVerification::VERIFICATION_STATUS_VERIFIED,
					'state'         => null,
				]
			)
			->willReturn( true );

		$this->assertTrue(
			$this->connection->update_connection_data( [ 'verified' => SiteVerification::VERIFICATION_STATUS_VERIFIED ] )
		);
	}

	public function test_clear_connection_data_deletes_the_option() {
		$this->options->expects( $this->once() )
			->method( 'delete' )
			->with( OptionsInterface::SEARCH_CONSOLE )
			->willReturn( true );

		$this->assertTrue( $this->connection->clear_connection_data() );
	}

	public function test_get_connection_status_returns_disconnected_when_remote_status_is_not_connected() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$mock_handler = new MockHandler(
			[
				new Response( 200, [], wp_json_encode( [ 'status' => 'disconnected' ] ) ),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::SEARCH_CONSOLE, $this->callback( fn( $data ) => Connection::STATE_DISCONNECTED === $data['state'] ) );

		$this->assertEquals( Connection::STATE_DISCONNECTED, $this->connection->get_connection_status()['status'] );
	}

	public function test_get_connection_status_returns_disconnected_when_the_shared_connection_has_no_scope_field() {
		// The shared google-mc connection can be `connected` (Merchant Center/Ads authorized)
		// without Search Console's own `webmasters` scope ever having been granted on it —
		// e.g. no `scope` field at all on an older/unrelated connection response.
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$mock_handler = new MockHandler(
			[
				new Response( 200, [], wp_json_encode( [ 'status' => 'connected' ] ) ),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$this->assertEquals( Connection::STATE_DISCONNECTED, $this->connection->get_connection_status()['status'] );
	}

	public function test_get_connection_status_returns_disconnected_when_scope_is_present_but_missing_webmasters() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ 'adwords' ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$this->assertEquals( Connection::STATE_DISCONNECTED, $this->connection->get_connection_status()['status'] );
	}

	public function test_get_connection_status_clears_the_stored_property_when_the_webmasters_scope_is_revoked() {
		// A previously connected, verified property — access to the underlying `webmasters`
		// scope has since been revoked outside the plugin (e.g. in the Google account itself),
		// so the shared connection no longer reports it.
		$this->options->method( 'get' )->willReturn(
			self::default_connection_data(
				[
					'property' => 'https://example.com/',
					'verified' => SiteVerification::VERIFICATION_STATUS_VERIFIED,
					'state'    => Connection::STATE_CONNECTED,
				]
			)
		);

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ 'adwords' ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		// Must clear the stored property exactly like an explicit disconnect() would —
		// otherwise a later reconnect would skip resolution (property still set) and silently
		// restore the revoked property instead of resolving fresh.
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::SEARCH_CONSOLE,
				[
					'property'      => null,
					'property_type' => null,
					'verified'      => SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
					'state'         => Connection::STATE_DISCONNECTED,
				]
			);

		$this->assertEquals( Connection::STATE_DISCONNECTED, $this->connection->get_connection_status()['status'] );
	}

	public function test_get_connection_status_returns_connected_when_property_is_verified() {
		$stored = self::default_connection_data(
			[
				'property' => 'https://example.com/',
				'verified' => SiteVerification::VERIFICATION_STATUS_VERIFIED,
				'state'    => Connection::STATE_CONNECTED,
			]
		);
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$still_present = [
			'siteUrl'         => 'https://example.com/',
			'permissionLevel' => 'siteOwner',
		];
		$this->sites_service->method( 'get_matches' )->willReturn( [ $still_present ] );
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		$this->verification_service->method( 'is_owner_verified' )->with( $still_present )
			->willReturn( true );
		// The Sites API itself already confirms ownership, so no live re-verification call is
		// needed — and none should be attempted, since that call is fallible over the network.
		$this->verification_service->expects( $this->never() )->method( 'resolve_verification' );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_CONNECTED, $response['status'] );
		$this->assertEquals( 'https://example.com/', $response['site_url'] );
		$this->assertArrayNotHasKey(
			'just_resolved',
			$response,
			'A property that was already stored before this call is not a "just resolved" transition.'
		);
		$this->assertEquals( 0, did_action( 'woocommerce_gla_search_console_connected' ) );
		$this->assertEquals( Connection::STATE_CONNECTED, $stored['state'] );
	}

	public function test_get_connection_status_flags_just_resolved_when_auto_resolution_reaches_connected() {
		$stored = self::default_connection_data();
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$resolved = [
			'siteUrl'         => 'https://example.com/',
			'permissionLevel' => SitesService::PERMISSION_UNVERIFIED,
		];
		$this->sites_service->method( 'resolve_property' )->willReturn(
			[
				'resolved' => $resolved,
				'matches'  => [ $resolved ],
				'created'  => false,
			]
		);
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		// Same-account Merchant Center inheritance immediately verifies the auto-resolved
		// property, e.g. arriving with Merchant Center already connected.
		$this->verification_service->method( 'resolve_verification' )->with( $resolved )
			->willReturn( SiteVerification::VERIFICATION_STATUS_VERIFIED );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_CONNECTED, $response['status'] );
		$this->assertEquals( 'https://example.com/', $response['site_url'] );
		$this->assertTrue( $response['just_resolved'] );
		$this->assertEquals(
			1,
			did_action( 'woocommerce_gla_search_console_connected' ),
			'The connected-tracking action fires exactly once for a genuine new connection.'
		);
	}

	public function test_get_connection_status_omits_just_resolved_on_a_later_call_once_property_is_stored() {
		$stored = self::default_connection_data(
			[
				'property' => 'https://example.com/',
				'verified' => SiteVerification::VERIFICATION_STATUS_VERIFIED,
				'state'    => Connection::STATE_CONNECTED,
			]
		);
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$this->sites_service->expects( $this->never() )->method( 'resolve_property' );
		$still_present = [
			'siteUrl'         => 'https://example.com/',
			'permissionLevel' => 'siteOwner',
		];
		$this->sites_service->method( 'get_matches' )->willReturn( [ $still_present ] );
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		$this->verification_service->method( 'is_owner_verified' )->with( $still_present )
			->willReturn( true );
		$this->verification_service->expects( $this->never() )->method( 'resolve_verification' );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_CONNECTED, $response['status'] );
		$this->assertArrayNotHasKey( 'just_resolved', $response );
		$this->assertEquals(
			0,
			did_action( 'woocommerce_gla_search_console_connected' ),
			'A property already stored before this call is not a new connection.'
		);
	}

	public function test_get_connection_status_omits_matches_on_a_genuine_multi_match() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$matches = [
			[
				'siteUrl'          => 'https://example.com/',
				'permissionLevel'  => 'siteOwner',
				'covers_store_url' => true,
				'usable'           => true,
			],
			[
				'siteUrl'          => 'https://example.com/store/',
				'permissionLevel'  => 'siteOwner',
				'covers_store_url' => true,
				'usable'           => true,
			],
		];
		$this->sites_service->method( 'resolve_property' )->willReturn(
			[
				'resolved' => null,
				'matches'  => $matches,
				'created'  => false,
			]
		);
		$this->verification_service->expects( $this->never() )->method( 'resolve_verification' );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_INCOMPLETE, $response['status'] );
		$this->assertArrayNotHasKey( 'matches', $response );
	}

	public function test_get_properties_returns_fresh_matches_without_touching_stored_connection_data() {
		$matches = [
			[
				'siteUrl'          => 'https://example.com/',
				'permissionLevel'  => 'siteOwner',
				'covers_store_url' => true,
				'usable'           => true,
			],
		];
		$this->sites_service->expects( $this->once() )->method( 'get_matches' )->willReturn( $matches );
		$this->options->expects( $this->never() )->method( 'update' );

		$this->assertEquals( $matches, $this->connection->get_properties() );
	}

	public function test_get_connection_status_auto_resolves_a_single_match_and_persists_it() {
		// A minimal in-memory backing store so a later `get()` reflects an earlier `update()` —
		// a blanket static `willReturn` would silently ignore the write this test needs to verify.
		$stored = self::default_connection_data();
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$resolved = [
			'siteUrl'         => 'https://example.com/',
			'permissionLevel' => SitesService::PERMISSION_UNVERIFIED,
		];
		$this->sites_service->method( 'resolve_property' )->willReturn(
			[
				'resolved' => $resolved,
				'matches'  => [ $resolved ],
				'created'  => false,
			]
		);
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		$this->verification_service->method( 'resolve_verification' )->with( $resolved )
			->willReturn( SiteVerification::VERIFICATION_STATUS_UNVERIFIED );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_ACTION_NEEDED, $response['status'] );
		$this->assertEquals( 'https://example.com/', $stored['property'] );
		$this->assertEquals( SitesService::PROPERTY_TYPE_URL_PREFIX, $stored['property_type'] );
	}

	public function test_get_connection_status_skips_resolution_entirely_once_a_property_is_already_stored() {
		$this->options->method( 'get' )->willReturn(
			self::default_connection_data( [ 'property' => 'https://example.com/' ] )
		);

		$this->sites_service->expects( $this->never() )->method( 'resolve_property' );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$this->connection->get_connection_status();
	}

	public function test_get_connection_status_treats_a_sites_api_failure_during_resolution_as_no_resolution() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$this->sites_service->method( 'resolve_property' )
			->willThrowException( new SearchConsoleApiException( 500, [], 'test' ) );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$this->assertEquals( Connection::STATE_INCOMPLETE, $this->connection->get_connection_status()['status'] );
	}

	public function test_get_connection_status_returns_action_needed_when_property_selected_but_not_verified() {
		$this->options->method( 'get' )->willReturn(
			self::default_connection_data( [ 'property' => 'https://example.com/' ] )
		);

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$this->assertEquals( Connection::STATE_ACTION_NEEDED, $this->connection->get_connection_status()['status'] );
	}

	public function test_get_connection_status_flips_to_action_needed_when_stored_property_no_longer_exists() {
		$stored = self::default_connection_data(
			[
				'property' => 'https://example.com/',
				'verified' => SiteVerification::VERIFICATION_STATUS_VERIFIED,
			]
		);
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		// The property was deleted at Google — it no longer appears among fresh matches at all.
		$this->sites_service->method( 'get_matches' )->willReturn( [] );
		$this->verification_service->expects( $this->never() )->method( 'resolve_verification' );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_ACTION_NEEDED, $response['status'] );
		$this->assertEquals( SiteVerification::VERIFICATION_STATUS_UNVERIFIED, $stored['verified'] );
		$this->assertArrayNotHasKey( 'needs_verification', $response, 'A deleted property needs replacing, not verifying.' );
	}

	public function test_get_connection_status_flips_to_action_needed_when_account_loses_owner_access_but_property_still_listed() {
		$stored = self::default_connection_data(
			[
				'property' => 'https://example.com/',
				'verified' => SiteVerification::VERIFICATION_STATUS_VERIFIED,
			]
		);
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		// The property still exists and is still returned by the Sites API, but the connecting
		// account is no longer a verified owner of it (e.g. removed as an owner in Search Console),
		// and the underlying general site verification has also been withdrawn — the two local,
		// no-network-call signals a previously-connected property is demoted on.
		$downgraded = [
			'siteUrl'         => 'https://example.com/',
			'permissionLevel' => SitesService::PERMISSION_UNVERIFIED,
		];
		$this->sites_service->method( 'get_matches' )->willReturn( [ $downgraded ] );
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		$this->verification_service->method( 'is_owner_verified' )->with( $downgraded )
			->willReturn( false );
		$this->verification_service->method( 'is_verified' )->willReturn( false );
		// A previously-connected property is never re-verified via the live inheritance
		// handshake — only via the two local signals above — since that call is fallible
		// over the network and could otherwise wrongly demote a healthy connection.
		$this->verification_service->expects( $this->never() )->method( 'resolve_verification' );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_ACTION_NEEDED, $response['status'] );
		$this->assertTrue( $response['needs_verification'] );
	}

	public function test_get_connection_status_keeps_a_connected_property_when_sites_api_merely_omits_owner_permission() {
		// A property verified via same-account Merchant Center inheritance never gets its Sites
		// API permission record updated to reflect that (see VerificationService::resolve_verification()'s
		// own docblock) — so it must not be demoted purely because is_owner_verified() is false,
		// as long as the underlying general site verification itself is still intact.
		$stored = self::default_connection_data(
			[
				'property' => 'https://example.com/',
				'verified' => SiteVerification::VERIFICATION_STATUS_VERIFIED,
			]
		);
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$inheritance_verified = [
			'siteUrl'         => 'https://example.com/',
			'permissionLevel' => SitesService::PERMISSION_UNVERIFIED,
		];
		$this->sites_service->method( 'get_matches' )->willReturn( [ $inheritance_verified ] );
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		$this->verification_service->method( 'is_owner_verified' )->with( $inheritance_verified )
			->willReturn( false );
		$this->verification_service->method( 'is_verified' )->willReturn( true );
		$this->verification_service->expects( $this->never() )->method( 'resolve_verification' );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_CONNECTED, $response['status'] );
		$this->assertEquals( SiteVerification::VERIFICATION_STATUS_VERIFIED, $stored['verified'] );
	}

	public function test_get_connection_status_attempts_live_reverification_when_not_already_connected() {
		// The property is still in action-needed (never reached a working connection this
		// session), so there's no healthy connection a transient failure on the live
		// inheritance handshake could wrongly demote — safe to attempt it here, unlike the
		// already-connected case covered above.
		$stored = self::default_connection_data(
			[
				'property' => 'https://example.com/',
				'verified' => SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
			]
		);
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$still_present = [
			'siteUrl'         => 'https://example.com/',
			'permissionLevel' => SitesService::PERMISSION_UNVERIFIED,
		];
		$this->sites_service->method( 'get_matches' )->willReturn( [ $still_present ] );
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		$this->verification_service->method( 'is_owner_verified' )->with( $still_present )
			->willReturn( false );
		$this->verification_service->expects( $this->once() )
			->method( 'resolve_verification' )
			->with( $still_present )
			->willReturn( SiteVerification::VERIFICATION_STATUS_VERIFIED );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_CONNECTED, $response['status'] );
	}

	public function test_get_connection_status_reconnects_via_owner_permission_alone_when_not_already_connected() {
		// Pins the fast, no-network-call path on its own terms: the Sites API directly reports
		// owner permission, so this must resolve without ever attempting the live re-verification
		// handshake — regardless of whether the connection was already working beforehand.
		$stored = self::default_connection_data(
			[
				'property' => 'https://example.com/',
				'verified' => SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
			]
		);
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$now_owned = [
			'siteUrl'         => 'https://example.com/',
			'permissionLevel' => 'siteOwner',
		];
		$this->sites_service->method( 'get_matches' )->willReturn( [ $now_owned ] );
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		$this->verification_service->method( 'is_owner_verified' )->with( $now_owned )
			->willReturn( true );
		$this->verification_service->expects( $this->never() )->method( 'resolve_verification' );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_CONNECTED, $response['status'] );
		$this->assertEquals( SiteVerification::VERIFICATION_STATUS_VERIFIED, $stored['verified'] );
	}

	public function test_get_connection_status_leaves_a_connected_property_untouched_on_transient_sites_api_failure() {
		$stored = self::default_connection_data(
			[
				'property' => 'https://example.com/',
				'verified' => SiteVerification::VERIFICATION_STATUS_VERIFIED,
			]
		);
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		// A momentary Sites API outage must not be mistaken for the property genuinely being gone.
		$this->sites_service->method( 'get_matches' )
			->willThrowException( new SearchConsoleApiException( 503, [], 'test' ) );
		$this->verification_service->expects( $this->never() )->method( 'resolve_verification' );

		$mock_handler = new MockHandler(
			[
				new Response(
					200,
					[],
					wp_json_encode(
						[
							'status' => 'connected',
							'scope'  => [ Connection::SCOPE_WEBMASTERS ],
						]
					)
				),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$response = $this->connection->get_connection_status();

		$this->assertEquals( Connection::STATE_CONNECTED, $response['status'] );
		$this->assertEquals( SiteVerification::VERIFICATION_STATUS_VERIFIED, $stored['verified'] );
	}

	public function test_get_connection_status_returns_reconnect_when_previously_connected_and_now_unauthorized() {
		$this->options->method( 'get' )->willReturn(
			self::default_connection_data( [ 'state' => Connection::STATE_CONNECTED ] )
		);

		$mock_handler = new MockHandler(
			[
				new BadResponseException( 'Unauthorized', new Request( 'GET', 'https://example.com' ), new Response( 401 ) ),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$this->assertEquals( Connection::STATE_RECONNECT, $this->connection->get_connection_status()['status'] );
	}

	public function test_get_connection_status_returns_connection_failed_when_never_connected_and_status_errors() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$mock_handler = new MockHandler(
			[
				new BadResponseException( 'Forbidden', new Request( 'GET', 'https://example.com' ), new Response( 403 ) ),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$this->assertEquals( Connection::STATE_CONNECTION_FAILED, $this->connection->get_connection_status()['status'] );
	}

	public function test_get_connection_status_returns_transient_error_on_server_error_without_persisting_state() {
		$this->options->method( 'get' )->willReturn(
			self::default_connection_data( [ 'state' => Connection::STATE_CONNECTED ] )
		);

		$mock_handler = new MockHandler(
			[
				new BadResponseException( 'Service unavailable', new Request( 'GET', 'https://example.com' ), new Response( 503 ) ),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$this->options->expects( $this->never() )->method( 'update' );

		$this->assertEquals( Connection::STATE_TRANSIENT_ERROR, $this->connection->get_connection_status()['status'] );
	}

	public function test_get_connection_status_returns_transient_error_on_network_failure_without_persisting_state() {
		$this->options->method( 'get' )->willReturn(
			self::default_connection_data( [ 'state' => Connection::STATE_CONNECTED ] )
		);

		$mock_handler = new MockHandler(
			[
				new RequestException( 'Connection timeout', new Request( 'GET', 'https://example.com' ) ),
			]
		);
		$this->container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( $mock_handler ) ] ) );

		$this->options->expects( $this->never() )->method( 'update' );

		$this->assertEquals( Connection::STATE_TRANSIENT_ERROR, $this->connection->get_connection_status()['status'] );
	}

	public function test_select_property_persists_the_chosen_match_when_still_usable() {
		$stored = self::default_connection_data();
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$chosen = [
			'siteUrl'          => 'https://example.com/store/',
			'permissionLevel'  => 'siteOwner',
			'covers_store_url' => true,
			'usable'           => true,
		];
		$this->sites_service->method( 'get_matches' )->willReturn(
			[
				[
					'siteUrl'          => 'https://example.com/',
					'permissionLevel'  => 'siteOwner',
					'covers_store_url' => true,
					'usable'           => true,
				],
				$chosen,
			]
		);
		$this->sites_service->expects( $this->never() )->method( 'create_site' );
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		$this->verification_service->method( 'resolve_verification' )->with( $chosen )
			->willReturn( SiteVerification::VERIFICATION_STATUS_VERIFIED );

		$response = $this->connection->select_property( 'https://example.com/store/' );

		$this->assertEquals( Connection::STATE_CONNECTED, $response['status'] );
		$this->assertEquals( 'https://example.com/store/', $response['site_url'] );
		$this->assertEquals( 'https://example.com/store/', $stored['property'] );
		$this->assertEquals(
			1,
			did_action( 'woocommerce_gla_search_console_connected' ),
			'An explicit property selection that reaches STATE_CONNECTED is a genuine new connection.'
		);
	}

	public function test_select_property_throws_when_chosen_site_url_is_no_longer_usable() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$this->sites_service->method( 'get_matches' )->willReturn(
			[
				[
					'siteUrl'          => 'https://example.com/',
					'permissionLevel'  => 'siteOwner',
					'covers_store_url' => true,
					'usable'           => true,
				],
			]
		);

		$this->expectException( Exception::class );

		$this->connection->select_property( 'https://example.com/gone/' );
	}

	public function test_select_property_throws_when_chosen_site_url_is_present_but_not_usable() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$this->sites_service->method( 'get_matches' )->willReturn(
			[
				[
					'siteUrl'          => 'https://example.com/blog/',
					'permissionLevel'  => 'siteOwner',
					'covers_store_url' => false,
					'usable'           => false,
				],
			]
		);

		$this->expectException( Exception::class );

		$this->connection->select_property( 'https://example.com/blog/' );
	}

	/**
	 * Selecting an existing property must never create one as a side effect, even
	 * when nothing in the match list is usable.
	 */
	public function test_select_property_never_creates_a_property_when_nothing_in_the_match_list_is_usable() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$this->sites_service->method( 'get_matches' )->willReturn(
			[
				[
					'siteUrl'          => 'sc-domain:example.com',
					'permissionLevel'  => SitesService::PERMISSION_UNVERIFIED,
					'covers_store_url' => true,
					'usable'           => false,
				],
			]
		);
		$this->sites_service->expects( $this->never() )->method( 'resolve_property' );
		$this->sites_service->expects( $this->never() )->method( 'create_site' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'no longer available' );

		$this->connection->select_property( 'sc-domain:example.com' );
	}

	/**
	 * An empty match list must never connect (or create) the canonical store URL.
	 */
	public function test_select_property_never_connects_the_canonical_url_when_match_list_is_empty() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$this->sites_service->method( 'get_matches' )->willReturn( [] );
		$this->sites_service->expects( $this->never() )->method( 'resolve_property' );
		$this->sites_service->expects( $this->never() )->method( 'create_site' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'no longer available' );

		$this->connection->select_property( 'https://example.com/' );
	}

	public function test_select_property_creates_a_new_property_when_site_url_is_omitted() {
		$stored = self::default_connection_data();
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$created = [
			'siteUrl'         => 'https://example.com/',
			'permissionLevel' => SitesService::PERMISSION_UNVERIFIED,
		];
		$this->sites_service->expects( $this->once() )
			->method( 'create_site' )
			->with()
			->willReturn( $created );
		$this->sites_service->expects( $this->never() )->method( 'resolve_property' );
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		$this->verification_service->method( 'resolve_verification' )->with( $created )
			->willReturn( SiteVerification::VERIFICATION_STATUS_UNVERIFIED );

		$response = $this->connection->select_property();

		$this->assertEquals( Connection::STATE_ACTION_NEEDED, $response['status'] );
		$this->assertEquals( 'https://example.com/', $stored['property'] );
		$this->assertEquals(
			0,
			did_action( 'woocommerce_gla_search_console_connected' ),
			'An unverified auto-created property is not a connection yet.'
		);
		$this->assertTrue( $response['needs_verification'] );
	}

	public function test_select_property_omits_needs_verification_once_the_property_is_verified() {
		$stored = self::default_connection_data();
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$created = [
			'siteUrl'         => 'https://example.com/',
			'permissionLevel' => SitesService::PERMISSION_UNVERIFIED,
		];
		$this->sites_service->method( 'create_site' )->willReturn( $created );
		$this->sites_service->method( 'get_property_type' )->willReturn( SitesService::PROPERTY_TYPE_URL_PREFIX );
		$this->verification_service->method( 'resolve_verification' )->with( $created )
			->willReturn( SiteVerification::VERIFICATION_STATUS_VERIFIED );

		$response = $this->connection->select_property();

		$this->assertEquals( Connection::STATE_CONNECTED, $response['status'] );
		$this->assertArrayNotHasKey( 'needs_verification', $response );
	}

	public function test_verify_property_throws_when_no_property_has_been_selected() {
		$this->options->method( 'get' )->willReturn( self::default_connection_data() );

		$this->verification_service->expects( $this->never() )->method( 'verify' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'No Search Console property has been selected yet.' );

		$this->connection->verify_property();
	}

	public function test_verify_property_triggers_verification_and_persists_verified_status() {
		$stored = self::default_connection_data(
			[
				'property' => 'https://example.com/',
				'state'    => Connection::STATE_ACTION_NEEDED,
			]
		);
		$this->options->method( 'get' )->willReturnCallback(
			function () use ( &$stored ) {
				return $stored;
			}
		);
		$this->options->method( 'update' )->willReturnCallback(
			function ( $option, $value ) use ( &$stored ) {
				$stored = $value;
				return true;
			}
		);

		$this->verification_service->expects( $this->once() )
			->method( 'verify' )
			->with( 'https://example.com/' );

		$response = $this->connection->verify_property();

		$this->assertEquals( Connection::STATE_CONNECTED, $response['status'] );
		$this->assertEquals( 'https://example.com/', $response['site_url'] );
		$this->assertArrayNotHasKey( 'needs_verification', $response );
		$this->assertEquals( SiteVerification::VERIFICATION_STATUS_VERIFIED, $stored['verified'] );
		$this->assertEquals( Connection::STATE_CONNECTED, $stored['state'] );
	}

	public function test_verify_property_propagates_exception_from_verification_service() {
		$stored = self::default_connection_data( [ 'property' => 'https://example.com/' ] );
		$this->options->method( 'get' )->willReturn( $stored );

		$this->verification_service->method( 'verify' )
			->willThrowException( new Exception( 'Unable to retrieve site verification token' ) );
		$this->options->expects( $this->never() )->method( 'update' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Unable to retrieve site verification token' );

		$this->connection->verify_property();
	}

	/**
	 * @param array $overrides Fields to override on top of the default connection data shape.
	 *
	 * @return array
	 */
	protected static function default_connection_data( array $overrides = [] ): array {
		return array_merge(
			[
				'property'      => null,
				'property_type' => null,
				'verified'      => SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
				'state'         => null,
			],
			$overrides
		);
	}
}
