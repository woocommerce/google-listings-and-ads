<?php

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers\Jetpack;

use Automattic\Jetpack\Connection\Manager;
use Automattic\Jetpack\Connection\Tokens;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Middleware;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\Jetpack\AccountController;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\RESTControllerUnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use WP_Error;
use WP_REST_Request as Request;

/**
 * Class AccountControllerTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers\Jetpack
 */
class AccountControllerTest extends RESTControllerUnitTest {

	/** @var Manager|MockObject $manager */
	protected $manager;

	/** @var Middleware|MockObject $middleware */
	protected $middleware;

	/** @var Options|MockObject $options */
	protected $options;

	/** @var Tokens|MockObject $tokens */
	protected $tokens;

	/** @var AccountController $controller */
	protected $controller;

	protected const ROUTE_CONNECT   = '/wc/gla/jetpack/connect';
	protected const ROUTE_CONNECTED = '/wc/gla/jetpack/connected';

	public function setUp(): void {
		parent::setUp();

		$this->manager    = $this->createMock( Manager::class );
		$this->middleware = $this->createMock( Middleware::class );
		$this->options    = $this->createMock( OptionsInterface::class );
		$this->tokens     = $this->createMock( Tokens::class );

		$this->controller = new AccountController( $this->server, $this->manager, $this->middleware );
		$this->controller->register();
		$this->controller->set_options_object( $this->options );
	}

	public function test_connect() {
		$auth_url          = 'https://domain.test?auth=1';
		$expected_auth_url = $auth_url . '&from=google-listings-and-ads';

		$this->manager->expects( $this->once() )
			->method( 'is_connected' )
			->willReturn( false );

		$this->manager->expects( $this->once() )
			->method( 'register' )
			->willReturn( true );

		$this->manager->expects( $this->once() )
			->method( 'get_authorization_url' )
			->willReturn( $auth_url );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals(
			[
				'url' => $expected_auth_url,
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connect_with_error() {
		$this->manager->expects( $this->once() )
			->method( 'is_connected' )
			->willReturn( false );

		$this->manager->expects( $this->once() )
			->method( 'register' )
			->willReturn( new WP_Error( 'error', 'Error message' ) );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals(
			[
				'status'  => 'error',
				'message' => 'Error message',
			],
			$response->get_data()
		);
		$this->assertEquals( 400, $response->get_status() );
	}

	public function test_connect_with_referrer_params_appends_them_to_redirect_url() {
		$auth_url = 'https://domain.test?auth=1';

		$this->manager->expects( $this->once() )
			->method( 'is_connected' )
			->willReturn( false );

		$this->manager->expects( $this->once() )
			->method( 'register' )
			->willReturn( true );

		$this->manager->expects( $this->once() )
			->method( 'get_authorization_url' )
			->with(
				null,
				$this->callback(
					function ( $redirect ) {
						$this->assertStringContainsString( 'referrer_type=notification', $redirect );
						$this->assertStringContainsString( 'referrer_id=123', $redirect );
						return true;
					}
				)
			)
			->willReturn( $auth_url );

		$response = $this->do_interactive_request(
			self::ROUTE_CONNECT,
			'POST',
			[
				'referrer_type' => 'notification',
				'referrer_id'   => '123',
			]
		);

		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connect_sanitizes_referrer_params() {
		$auth_url = 'https://domain.test?auth=1';

		$this->manager->expects( $this->once() )
			->method( 'is_connected' )
			->willReturn( false );

		$this->manager->expects( $this->once() )
			->method( 'register' )
			->willReturn( true );

		$this->manager->expects( $this->once() )
			->method( 'get_authorization_url' )
			->with(
				null,
				$this->callback(
					function ( $redirect ) {
						$this->assertStringContainsString( 'referrer_type=notification', $redirect );
						$this->assertStringContainsString( 'referrer_id=123', $redirect );
						$this->assertStringNotContainsString( '%3Cb%3E', $redirect );
						return true;
					}
				)
			)
			->willReturn( $auth_url );

		$response = $this->do_interactive_request(
			self::ROUTE_CONNECT,
			'POST',
			[
				'referrer_type' => '<b>notification</b>',
				'referrer_id'   => ' 123 ',
			]
		);

		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connect_without_referrer_params_does_not_append_them() {
		$auth_url = 'https://domain.test?auth=1';

		$this->manager->expects( $this->once() )
			->method( 'is_connected' )
			->willReturn( false );

		$this->manager->expects( $this->once() )
			->method( 'register' )
			->willReturn( true );

		$this->manager->expects( $this->once() )
			->method( 'get_authorization_url' )
			->with(
				null,
				$this->callback(
					function ( $redirect ) {
						$this->assertStringNotContainsString( 'referrer_type', $redirect );
						$this->assertStringNotContainsString( 'referrer_id', $redirect );
						return true;
					}
				)
			)
			->willReturn( $auth_url );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_reconnect_when_blog_token_is_broken() {
		$auth_url          = 'https://domain.test?auth=1';
		$expected_auth_url = $auth_url . '&from=google-listings-and-ads';

		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->tokens->method( 'validate_blog_token' )->willReturn( false );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );

		$this->manager->expects( $this->never() )->method( 'register' );
		$this->manager->expects( $this->once() )
			->method( 'reconnect' )
			->willReturn( true );

		$this->manager->expects( $this->once() )
			->method( 'get_authorization_url' )
			->willReturn( $auth_url );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals(
			[
				'url' => $expected_auth_url,
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * @return array
	 */
	public function broken_blog_token_provider(): array {
		return [
			'rejected'  => [ 'blog_token_check_failed' ],
			'malformed' => [ 'malformed_token' ],
		];
	}

	/**
	 * @dataProvider broken_blog_token_provider
	 * @param string $code Jetpack error code.
	 */
	public function test_reconnect_when_blog_token_check_returns_wp_error( string $code ) {
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->tokens->method( 'validate_blog_token' )->willReturn( new WP_Error( $code, 'Error message' ) );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );

		$this->manager->expects( $this->never() )->method( 'register' );
		$this->manager->expects( $this->once() )
			->method( 'reconnect' )
			->willReturn( true );

		$this->manager->expects( $this->once() )
			->method( 'get_authorization_url' )
			->willReturn( 'https://domain.test?auth=1' );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connect_preserves_the_connection_when_token_validation_times_out() {
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );
		$this->tokens->expects( $this->once() )->method( 'validate_blog_token' )
			->willReturn( new WP_Error( 'http_request_failed', 'Request timed out.' ) );

		$this->manager->expects( $this->never() )->method( 'register' );
		$this->manager->expects( $this->never() )->method( 'reconnect' );
		$this->manager->expects( $this->never() )->method( 'get_authorization_url' );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'error', $response->get_data()['status'] );
		$this->assertStringContainsString( 'Please try again', $response->get_data()['message'] );
	}

	public function test_connect_does_not_reconnect_a_healthy_connection() {
		$auth_url          = 'https://domain.test?auth=1';
		$expected_auth_url = $auth_url . '&from=google-listings-and-ads';

		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->tokens->method( 'validate_blog_token' )->willReturn( true );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );

		$this->manager->expects( $this->never() )->method( 'register' );
		$this->manager->expects( $this->never() )->method( 'reconnect' );
		$this->manager->expects( $this->once() )
			->method( 'get_authorization_url' )
			->willReturn( $auth_url );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals( [ 'url' => $expected_auth_url ], $response->get_data() );
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connect_refuses_non_interactive_requests() {
		$this->manager->expects( $this->never() )->method( 'register' );
		$this->manager->expects( $this->never() )->method( 'reconnect' );
		$this->manager->expects( $this->never() )->method( 'get_authorization_url' );

		// No auth cookie and no nonce, as with a REST API key or application password.
		$response = $this->do_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals( 'gla_rest_missing_session', $response->get_data()['code'] );
		// The test user is logged in, as an API key or application password user would be.
		$this->assertEquals( 403, $response->get_status() );
	}

	public function test_connect_accepts_the_nonce_as_a_query_arg() {
		global $wp_rest_auth_cookie;
		$wp_rest_auth_cookie = true;

		$this->manager->expects( $this->once() )->method( 'is_connected' )->willReturn( false );
		$this->manager->expects( $this->once() )->method( 'register' )->willReturn( true );
		$this->manager->method( 'get_authorization_url' )->willReturn( 'https://domain.test?auth=1' );

		// Core's cookie check reads `_wpnonce` from the query string, so send it there, as a browser would.
		$request = new Request( 'POST', self::ROUTE_CONNECT );
		$request->set_query_params( [ '_wpnonce' => wp_create_nonce( 'wp_rest' ) ] );
		$response = $this->server->dispatch_request( $request );

		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connect_refuses_a_nonce_without_an_auth_cookie() {
		$this->manager->expects( $this->never() )->method( 'register' );

		$response = $this->do_request( self::ROUTE_CONNECT, 'POST', [], [ 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ) ] );

		$this->assertEquals( 'gla_rest_missing_session', $response->get_data()['code'] );
	}

	public function test_connect_refuses_an_invalid_nonce() {
		global $wp_rest_auth_cookie;
		$wp_rest_auth_cookie = true;

		$this->manager->expects( $this->never() )->method( 'register' );

		$response = $this->do_request( self::ROUTE_CONNECT, 'POST', [], [ 'X-WP-Nonce' => 'invalid' ] );

		$this->assertEquals( 'gla_rest_missing_session', $response->get_data()['code'] );
	}

	public function test_connect_refuses_users_who_cannot_manage_woocommerce() {
		wp_set_current_user( $this->factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->manager->expects( $this->never() )->method( 'register' );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals( 'rest_forbidden', $response->get_data()['code'] );
	}

	public function test_connect_does_not_accept_get() {
		global $wp_rest_auth_cookie;
		$wp_rest_auth_cookie = true;

		$this->manager->expects( $this->never() )->method( 'register' );
		$this->manager->expects( $this->never() )->method( 'reconnect' );

		$response = $this->do_request( self::ROUTE_CONNECT, 'GET', [], [ 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ) ] );

		$this->assertEquals( 404, $response->get_status() );
		$this->assertEquals( 'rest_no_route', $response->get_data()['code'] );
	}

	public function test_disconnect() {
		$this->manager->expects( $this->once() )
			->method( 'remove_connection' );
		$this->options->expects( $this->exactly( 2 ) )
			->method( 'delete' )
			->withConsecutive(
				[ OptionsInterface::WP_TOS_ACCEPTED ],
				[ OptionsInterface::JETPACK_CONNECTED ]
			);

		$response = $this->do_request( self::ROUTE_CONNECT, 'DELETE' );

		$this->assertEquals(
			[
				'status'  => 'success',
				'message' => 'Successfully disconnected.',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connected() {
		$name      = 'John Doe';
		$email     = 'john@doe.email';
		$user_data = [
			'display_name' => $name,
			'email'        => $email,
		];

		$this->manager->method( 'has_connected_owner' )->willReturn( true );
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->tokens->method( 'validate_blog_token' )->willReturn( true );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );
		$this->manager->method( 'is_connection_owner' )->willReturn( true );

		// Confirm the WP TOS is marked as accepted for the current user.
		$this->middleware->expects( $this->once() )
			->method( 'mark_tos_accepted' )
			->with( 'wp-com', wp_get_current_user()->user_email );

		$this->manager->expects( $this->once() )
			->method( 'get_connected_user_data' )
			->willReturn( $user_data );

		$response = $this->do_interactive_request( self::ROUTE_CONNECTED, 'GET' );

		$this->assertEquals(
			[
				'active'      => 'yes',
				'owner'       => 'yes',
				'displayName' => $name,
				'email'       => $email,
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Tests an invalid token stored locally.
	 */
	public function test_connected_invalid_token() {
		$this->manager->method( 'has_connected_owner' )->willReturn( true );
		$this->manager->method( 'is_connected' )->willReturn( false );
		$this->manager->method( 'is_connection_owner' )->willReturn( true );

		$response = $this->do_request( self::ROUTE_CONNECTED, 'GET' );

		$this->assertEquals(
			[
				'active'      => 'no',
				'owner'       => 'yes',
				'displayName' => '',
				'email'       => '',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Tests a valid token stored locally, but invalid once checked externally.
	 * The Jetpack connection package handles the external check through `validate_blog_token`.
	 */
	public function test_connected_token_does_not_validate() {
		$this->manager->method( 'has_connected_owner' )->willReturn( true );
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->manager->method( 'is_connection_owner' )->willReturn( true );
		$this->tokens->method( 'validate_blog_token' )->willReturn( false );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );

		$response = $this->do_request( self::ROUTE_CONNECTED, 'GET' );

		$this->assertEquals(
			[
				'active'      => 'no',
				'owner'       => 'yes',
				'displayName' => '',
				'email'       => '',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * @dataProvider broken_blog_token_provider
	 * @param string $code Jetpack error code.
	 */
	public function test_connected_token_check_returns_wp_error( string $code ) {
		$this->manager->method( 'has_connected_owner' )->willReturn( true );
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->manager->method( 'is_connection_owner' )->willReturn( true );
		$this->tokens->method( 'validate_blog_token' )->willReturn( new WP_Error( $code, 'Error message' ) );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );
		$this->options->method( 'get' )->with( OptionsInterface::JETPACK_CONNECTED )->willReturn( true );
		$this->options->expects( $this->once() )->method( 'update' )->with( OptionsInterface::JETPACK_CONNECTED, false );

		$response = $this->do_request( self::ROUTE_CONNECTED, 'GET' );

		$this->assertEquals(
			[
				'active'      => 'no',
				'owner'       => 'yes',
				'displayName' => '',
				'email'       => '',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connected_keeps_the_saved_state_when_token_validation_times_out() {
		$this->manager->method( 'has_connected_owner' )->willReturn( true );
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->manager->method( 'is_connection_owner' )->willReturn( true );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );
		$this->tokens->expects( $this->once() )->method( 'validate_blog_token' )
			->willReturn( new WP_Error( 'http_request_failed', 'Request timed out.' ) );
		$this->options->method( 'get' )->willReturn( true );
		$this->options->expects( $this->never() )->method( 'update' );

		$response = $this->do_request( self::ROUTE_CONNECTED, 'GET' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no', $response->get_data()['active'] );
	}

	public function test_disconnected() {
		$this->manager->method( 'has_connected_owner' )->willReturn( false );
		$this->manager->method( 'is_connection_owner' )->willReturn( false );

		$response = $this->do_request( self::ROUTE_CONNECTED, 'GET' );

		$this->assertEquals(
			[
				'active'      => 'no',
				'owner'       => 'no',
				'displayName' => '',
				'email'       => '',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connected_does_not_log_tos_for_non_interactive_requests() {
		$this->manager->method( 'has_connected_owner' )->willReturn( true );
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->tokens->method( 'validate_blog_token' )->willReturn( true );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );
		$this->manager->method( 'is_connection_owner' )->willReturn( true );

		$this->middleware->expects( $this->never() )->method( 'mark_tos_accepted' );

		$response = $this->do_request( self::ROUTE_CONNECTED, 'GET' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 'yes', $response->get_data()['active'] );
	}

	public function test_connected_does_not_write_unchanged_connection_state() {
		$this->manager->method( 'has_connected_owner' )->willReturn( true );
		$this->manager->method( 'is_connected' )->willReturn( true );
		$this->tokens->method( 'validate_blog_token' )->willReturn( true );
		$this->manager->method( 'get_tokens' )->willReturn( $this->tokens );
		$this->manager->method( 'is_connection_owner' )->willReturn( true );

		$this->options->method( 'get' )->willReturnMap(
			[
				[ OptionsInterface::WP_TOS_ACCEPTED, null, true ],
				[ OptionsInterface::JETPACK_CONNECTED, null, true ],
			]
		);
		$this->options->expects( $this->never() )->method( 'update' );

		$response = $this->do_interactive_request( self::ROUTE_CONNECTED, 'GET' );

		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connected_writes_changed_connection_state() {
		$this->manager->method( 'has_connected_owner' )->willReturn( false );
		$this->manager->method( 'is_connection_owner' )->willReturn( false );

		$this->options->method( 'get' )->willReturnMap(
			[
				[ OptionsInterface::JETPACK_CONNECTED, null, true ],
			]
		);
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::JETPACK_CONNECTED, false );

		$this->do_request( self::ROUTE_CONNECTED, 'GET' );
	}
}
