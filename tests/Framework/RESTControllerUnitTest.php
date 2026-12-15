<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\BaseController;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\RESTServer;
use WP_REST_Request as Request;
use WP_REST_Response as Response;
use WP_Test_Spy_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Class RESTControllerUnitTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework
 *
 * @property RESTServer $server
 */
abstract class RESTControllerUnitTest extends UnitTest {

	/**
	 * Controller we are testing.
	 *
	 * @var BaseController
	 */
	protected $controller;

	/**
	 * @var RESTServer
	 */
	protected $server;

	/**
	 * User variable.
	 *
	 * @var \WP_User
	 */
	protected static $user;

	/**
	 * Setup once before running tests.
	 *
	 * @param object $factory Factory object.
	 */
	public static function wpSetUpBeforeClass( $factory ) {
		self::$user = $factory->user->create( [ 'role' => 'administrator' ] );
	}

	/**
	 * Setup our test server.
	 */
	public function setUp(): void {
		parent::setUp();

		global $wp_rest_server, $wp_rest_auth_cookie;
		$wp_rest_server = new WP_Test_Spy_REST_Server();
		$this->server   = new RESTServer( $wp_rest_server );
		wp_set_current_user( self::$user );

		// Start every test without a cookie-authenticated session; `do_interactive_request` sets one.
		$wp_rest_auth_cookie = null;
	}

	/**
	 * Unset the server.
	 */
	public function tearDown(): void {
		parent::tearDown();
		global $wp_rest_server, $wp_rest_auth_cookie;
		$wp_rest_server      = null;
		$wp_rest_auth_cookie = null;
		unset( $this->server );
	}

	/**
	 * Perform a request as an interactive admin session: cookie-authenticated
	 * with a valid `wp_rest` nonce in the `X-WP-Nonce` header.
	 *
	 * @param string $endpoint Endpoint to hit.
	 * @param string $type     Type of request e.g GET or POST.
	 * @param array  $params   Request body or query.
	 *
	 * @return Response
	 */
	protected function do_interactive_request( string $endpoint, string $type = 'GET', array $params = [] ): object {
		global $wp_rest_auth_cookie;
		$wp_rest_auth_cookie = true;

		return $this->do_request( $endpoint, $type, $params, [ 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ) ] );
	}

	/**
	 * Perform a request and return the status and returned data.
	 *
	 * @param string $endpoint Endpoint to hit.
	 * @param string $type     Type of request e.g GET or POST.
	 * @param array  $params   Request body or query.
	 * @param array  $headers  Request headers in format key => value.
	 *
	 * @return Response
	 */
	protected function do_request( string $endpoint, string $type = 'GET', array $params = [], array $headers = [] ): object {
		$request = new Request( $type, $endpoint );

		if ( 'GET' === $type ) {
			$request->set_query_params( $params );
		} else {
			// Set the body as JSON encoded data.
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( wp_json_encode( $params ) );
		}

		foreach ( $headers as $key => $value ) {
			$request->set_header( $key, $value );
		}

		return $this->server->dispatch_request( $request );
	}
}
