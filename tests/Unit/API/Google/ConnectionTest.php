<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Ads;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Connection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Merchant;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\MerchantAccessCircuitBreaker;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\ScopesInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\API\TagManager\Connection as TagManagerConnection;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Client;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Handler\MockHandler;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\HandlerStack;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Middleware;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Promise\Create;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Psr7\Response;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Container;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class ConnectionTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google
 */
class ConnectionTest extends UnitTest {

	private const SCOPE_BASE         = 'https://www.googleapis.com/auth/content';
	private const SCOPE_FEATURE_A    = 'https://www.googleapis.com/auth/feature-a';
	private const SCOPE_FEATURE_B    = 'https://www.googleapis.com/auth/feature-b';
	private const SCOPE_FEATURE_C    = 'https://www.googleapis.com/auth/feature-c';
	protected const TEST_EMAIL       = 'john@doe.email';
	protected const TEST_MERCHANT_ID = 23456781;
	protected const TEST_ADS_ID      = 12345678;

	/** @var Container $container */
	protected $container;

	/** @var Connection $connection */
	protected $connection;

	/** @var array Guzzle requests the connection made. */
	protected $requests = [];

	/** @var string[] Scopes the shared connection reports as granted. */
	protected $granted_scopes = [];

	/** @var array|null Status response to report instead of a connected status with the granted scopes. */
	protected $status_body = null;

	/** @var MockObject|Ads $ads */
	protected $ads;

	/** @var MockObject|Merchant $merchant */
	protected $merchant;

	/** @var MockObject|MerchantAccessCircuitBreaker $merchant_access_breaker */
	protected $merchant_access_breaker;

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->container = new Container();
		$this->container->add( 'connect_server_root', 'https://wcs.example.com/' );

		$this->ads                     = $this->createMock( Ads::class );
		$this->merchant                = $this->createMock( Merchant::class );
		$this->merchant_access_breaker = $this->createMock( MerchantAccessCircuitBreaker::class );
		$this->options                 = $this->createMock( OptionsInterface::class );

		// The status request reports the granted scopes; any other request gets an OAuth URL.
		$stack = HandlerStack::create(
			function ( $request ) {
				$body = 'GET' === $request->getMethod()
					? ( $this->status_body ?? [
						'status' => 'connected',
						'scope'  => $this->granted_scopes,
					] )
					: [ 'oauthUrl' => 'https://accounts.example.com/auth' ];

				return Create::promiseFor( new Response( 200, [], wp_json_encode( $body ) ) );
			}
		);
		$stack->push( Middleware::history( $this->requests ) );
		$this->container->add( Client::class, new Client( [ 'handler' => $stack ] ) );
		$this->container->addShared( Ads::class, $this->ads );
		$this->container->addShared( Merchant::class, $this->merchant );
		$this->container->addShared( MerchantAccessCircuitBreaker::class, $this->merchant_access_breaker );

		$this->connection = new Connection();
		$this->connection->set_container( $this->container );
		$this->connection->set_options_object( $this->options );
	}

	public function test_get_access_status_when_not_connected() {
		$this->status_body = [ 'status' => 'disconnected' ];

		$this->merchant->expects( $this->never() )->method( 'check_access' );
		$this->ads->expects( $this->never() )->method( 'check_access' );

		$this->assertEquals(
			[ 'status' => 'disconnected' ],
			$this->connection->get_access_status()
		);
	}

	public function test_get_access_status_without_connected_accounts() {
		$this->status_body = $this->connected_response();

		$this->assertEquals(
			$this->connected_response(),
			$this->connection->get_access_status()
		);
	}

	public function test_get_access_status_keeps_unknown_access() {
		$this->status_body = $this->connected_response();
		$this->options->method( 'get_merchant_id' )->willReturn( self::TEST_MERCHANT_ID );
		$this->options->method( 'get_ads_id' )->willReturn( self::TEST_ADS_ID );
		$this->merchant->method( 'check_access' )->with( self::TEST_EMAIL )->willReturn( null );
		$this->ads->method( 'check_access' )->with( self::TEST_EMAIL )->willReturn( false );

		$status = $this->connection->get_access_status();

		$this->assertSame( self::TEST_MERCHANT_ID, $status['merchant_account'] );
		$this->assertNull( $status['merchant_access'] );
		$this->assertSame( self::TEST_ADS_ID, $status['ads_account'] );
		$this->assertFalse( $status['ads_access'] );
	}

	public function test_get_reconnect_status_maps_access_to_yes_or_no() {
		$this->status_body = $this->connected_response();
		$this->options->method( 'get_merchant_id' )->willReturn( self::TEST_MERCHANT_ID );
		$this->options->method( 'get_ads_id' )->willReturn( self::TEST_ADS_ID );
		$this->merchant->method( 'check_access' )->willReturn( true );
		$this->ads->method( 'check_access' )->willReturn( null );

		$status = $this->connection->get_reconnect_status();

		$this->assertSame( 'yes', $status['merchant_access'] );
		$this->assertSame( 'no', $status['ads_access'] );
	}

	public function test_confirmed_merchant_access_ends_the_sync_pause() {
		$this->status_body = $this->connected_response();
		$this->options->method( 'get_merchant_id' )->willReturn( self::TEST_MERCHANT_ID );
		$this->merchant->method( 'check_access' )->willReturn( true );

		$this->merchant_access_breaker->expects( $this->once() )->method( 'reset' );

		$this->connection->get_access_status();
	}

	/**
	 * @testWith [ false ]
	 *           [ null ]
	 *
	 * @param bool|null $merchant_access
	 */
	public function test_unconfirmed_merchant_access_keeps_the_sync_pause( ?bool $merchant_access ) {
		$this->status_body = $this->connected_response();
		$this->options->method( 'get_merchant_id' )->willReturn( self::TEST_MERCHANT_ID );
		$this->merchant->method( 'check_access' )->willReturn( $merchant_access );

		$this->merchant_access_breaker->expects( $this->never() )->method( 'reset' );

		$this->connection->get_access_status();
	}

	public function test_get_reconnect_status_without_ads_account() {
		$this->status_body = $this->connected_response();
		$this->options->method( 'get_merchant_id' )->willReturn( self::TEST_MERCHANT_ID );
		$this->merchant->method( 'check_access' )->willReturn( false );

		$status = $this->connection->get_reconnect_status();

		$this->assertSame( 'no', $status['merchant_access'] );
		$this->assertArrayNotHasKey( 'ads_access', $status );
	}

	/**
	 * A connection status response for a connected Google account.
	 *
	 * @return array
	 */
	private function connected_response(): array {
		return [
			'status' => 'connected',
			'email'  => self::TEST_EMAIL,
		];
	}

	/**
	 * Register a Tag Manager connection holding the given data.
	 *
	 * @param array $data
	 *
	 * @return MockObject|TagManagerConnection
	 */
	protected function register_tag_manager_connection( array $data ) {
		$tag_manager = $this->createMock( TagManagerConnection::class );
		$tag_manager->method( 'get_connection_data' )->willReturn( $data );
		$this->container->add( TagManagerConnection::class, $tag_manager );

		return $tag_manager;
	}

	/**
	 * Register a feature that adds the given scopes to the shared Google connection.
	 *
	 * @param string[] $scopes
	 */
	protected function register_feature_scopes( array $scopes ): void {
		$feature = $this->createMock( ScopesInterface::class );
		$feature->method( 'get_scopes' )->willReturn( $scopes );
		$this->container->add( 'feature-' . spl_object_hash( $feature ), $feature )->addTag( ScopesInterface::class );
	}

	/**
	 * @return array The decoded body of the connection request the connection sent.
	 */
	protected function get_sent_body(): array {
		return json_decode( (string) end( $this->requests )['request']->getBody(), true );
	}

	public function test_disconnect_disconnects_tag_manager() {
		$tag_manager = $this->register_tag_manager_connection( [ 'account_id' => '123' ] );
		$tag_manager->expects( $this->once() )->method( 'disconnect' );

		$this->connection->disconnect();
	}

	public function test_disconnect_works_when_tag_manager_is_not_registered() {
		$this->assertNotEmpty( $this->connection->disconnect() );
	}

	public function test_connect_keeps_the_tag_manager_scope_while_a_container_is_connected() {
		$tag_manager = $this->register_tag_manager_connection(
			[
				'account_id'   => '123',
				'container_id' => '456',
			]
		);
		$tag_manager->expects( $this->never() )->method( 'connect' );

		$this->connection->connect( 'https://example.com/return' );

		$this->assertSame( [ TagManagerConnection::SCOPE_TAG_MANAGER ], $this->get_sent_body()['additionalScopes'] );
	}

	public function test_connect_goes_through_the_tag_manager_connection_while_an_account_has_no_container() {
		$tag_manager = $this->register_tag_manager_connection( [ 'account_id' => '123' ] );
		$tag_manager->expects( $this->once() )
			->method( 'connect' )
			->with( 'https://example.com/return', 'merchant@example.com' )
			->willReturn( 'https://accounts.example.com/tag-manager' );

		$url = $this->connection->connect( 'https://example.com/return', 'merchant@example.com' );

		$this->assertSame( 'https://accounts.example.com/tag-manager', $url );
		$this->assertEmpty( $this->requests );
	}

	public function test_connect_requests_no_extra_scope_without_a_tag_manager_account() {
		$this->register_tag_manager_connection( [ 'account_id' => null ] );

		$this->connection->connect( 'https://example.com/return' );

		$this->assertArrayNotHasKey( 'additionalScopes', $this->get_sent_body() );
	}

	public function test_connect_requests_no_extra_scope_when_tag_manager_is_not_registered() {
		$this->connection->connect( 'https://example.com/return' );

		$this->assertArrayNotHasKey( 'additionalScopes', $this->get_sent_body() );
	}

	public function test_connect_does_not_read_the_status_when_no_feature_adds_scopes() {
		$this->connection->connect( 'https://example.com/return' );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'POST', $this->requests[0]['request']->getMethod() );
	}

	public function test_connect_keeps_the_scopes_features_were_granted() {
		$this->register_feature_scopes( [ self::SCOPE_FEATURE_A ] );
		$this->register_feature_scopes( [ self::SCOPE_FEATURE_B, self::SCOPE_FEATURE_C ] );
		$this->granted_scopes = [ self::SCOPE_BASE, self::SCOPE_FEATURE_A, self::SCOPE_FEATURE_C ];

		$this->connection->connect( 'https://example.com/return' );

		$this->assertSame( [ self::SCOPE_FEATURE_A, self::SCOPE_FEATURE_C ], $this->get_sent_body()['additionalScopes'] );
	}

	public function test_connect_requests_no_extra_scope_when_no_feature_scope_is_granted() {
		$this->register_feature_scopes( [ self::SCOPE_FEATURE_A ] );
		$this->granted_scopes = [ self::SCOPE_BASE ];

		$this->connection->connect( 'https://example.com/return' );

		$this->assertArrayNotHasKey( 'additionalScopes', $this->get_sent_body() );
	}

	public function test_connect_requests_no_extra_scope_after_google_was_disconnected() {
		$this->register_feature_scopes( [ self::SCOPE_FEATURE_A ] );
		$this->status_body = [ 'status' => 'disconnected' ];

		$this->connection->connect( 'https://example.com/return' );

		$this->assertArrayNotHasKey( 'additionalScopes', $this->get_sent_body() );
	}

	public function test_connect_does_not_repeat_a_kept_tag_manager_scope() {
		$this->register_feature_scopes( [ TagManagerConnection::SCOPE_TAG_MANAGER, TagManagerConnection::SCOPE_TAG_MANAGER_EDIT ] );
		$this->granted_scopes = [ TagManagerConnection::SCOPE_TAG_MANAGER, TagManagerConnection::SCOPE_TAG_MANAGER_EDIT ];
		$this->register_tag_manager_connection(
			[
				'account_id'   => '123',
				'container_id' => '456',
			]
		);

		$this->connection->connect( 'https://example.com/return' );

		$this->assertSame(
			[ TagManagerConnection::SCOPE_TAG_MANAGER, TagManagerConnection::SCOPE_TAG_MANAGER_EDIT ],
			$this->get_sent_body()['additionalScopes']
		);
	}

	public function test_get_granted_feature_scopes_returns_only_feature_scopes() {
		$this->register_feature_scopes( [ self::SCOPE_FEATURE_A, self::SCOPE_FEATURE_B ] );
		$this->granted_scopes = [ self::SCOPE_BASE, self::SCOPE_FEATURE_B ];

		$this->assertSame( [ self::SCOPE_FEATURE_B ], $this->connection->get_granted_feature_scopes() );
	}

	public function test_get_granted_feature_scopes_returns_none_without_features() {
		$this->granted_scopes = [ self::SCOPE_FEATURE_A ];

		$this->assertSame( [], $this->connection->get_granted_feature_scopes() );
		$this->assertEmpty( $this->requests );
	}

	public function test_get_granted_feature_scopes_returns_none_when_the_status_request_fails() {
		$container = new Container();
		$container->add( 'connect_server_root', 'https://wcs.example.com/' );
		$container->add( Client::class, new Client( [ 'handler' => HandlerStack::create( new MockHandler( [ new Response( 500, [], '{}' ) ] ) ) ] ) );
		$this->container = $container;
		$this->connection->set_container( $container );
		$this->register_feature_scopes( [ self::SCOPE_FEATURE_A ] );

		$this->assertSame( [], $this->connection->get_granted_feature_scopes() );
	}
}
