<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait;

use Automattic\WooCommerce\GoogleListingsAndAds\Exception\AccountReconnect;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Client;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\BadResponseException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\RequestException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Psr\Http\Message\RequestInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Psr\Http\Message\ResponseInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Psr\Http\Message\StreamInterface;

/**
 * Trait GuzzleClient
 *
 * @property MockObject|Client $client
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait
 */
trait GuzzleClientTrait {

	protected $client;

	/** @var array|null Captured request body from create account mock. */
	protected $captured_request_body;

	/** @var array[] Captured request bodies from create account exception mock, in the order they were sent. */
	protected $captured_request_bodies = [];

	/**
	 * Generate a mocked GuzzleClient.
	 */
	protected function guzzle_client_setup() {
		$this->client = $this->createMock( Client::class );
		$this->container->addShared( Client::class, $this->client );
		$this->container->addShared( 'connect_server_root', 'https://connect-server.test/' );
	}

	/**
	 * Generates a mocked request (default get).
	 *
	 * @param mixed  $response Response data.
	 * @param string $type     Request type get|post.
	 * @param int    $code     Status code.
	 */
	protected function generate_request_mock( $response, string $type = 'get', int $code = 200 ) {
		$body = $this->createMock( StreamInterface::class );
		$body->method( 'getContents' )->willReturn( wp_json_encode( $response ) );

		$result = $this->createMock( ResponseInterface::class );
		$result->method( 'getBody' )->willReturn( $body );
		$result->method( 'getStatusCode' )->willReturn( $code );

		$this->client->method( $type )->willReturn( $result );
	}

	/**
	 * Generates mocked requests for account creation and captures the request body.
	 * 1. Accept TOS
	 * 2. Created account (captures request body to $this->captured_request_body)
	 *
	 * @param mixed $response
	 */
	protected function generate_create_account_mock( $response ) {
		$this->captured_request_body = null;

		$body = $this->createMock( StreamInterface::class );
		$body->method( 'getContents' )
			->will(
				$this->onConsecutiveCalls(
					wp_json_encode( [ 'status' => 'accepted' ] ),
					wp_json_encode( $response )
				)
			);

		$result = $this->createMock( ResponseInterface::class );
		$result->method( 'getBody' )->willReturn( $body );
		$result->method( 'getStatusCode' )->willReturn( 200 );

		$this->client->method( 'post' )
			->willReturnCallback(
				function ( $url, $options ) use ( $result ) {
					if ( preg_match( '/create-(merchant|customer)/', $url ) ) {
						$this->captured_request_body = json_decode( $options['body'], true );
					}
					return $result;
				}
			);
	}

	/**
	 * Generates three mocked request for when we create an account.
	 * 1. Accept TOS
	 * 2. Exception with error message
	 * 3. Created account (only repeated when InvalidTerm is caught)
	 *
	 * Each create account request body is added to $this->captured_request_bodies.
	 *
	 * @param string $error
	 * @param mixed  $response
	 */
	protected function generate_create_account_exception_mock( string $error, $response = false ) {
		$this->captured_request_bodies = [];

		$body = $this->createMock( StreamInterface::class );
		$body->method( 'getContents' )
			->will(
				$this->onConsecutiveCalls(
					wp_json_encode( [ 'status' => 'accepted' ] ),
					wp_json_encode( $response )
				)
			);

		$result = $this->createMock( ResponseInterface::class );
		$result->method( 'getBody' )->willReturn( $body );
		$result->method( 'getStatusCode' )->willReturn( 200 );

		$exception = $this->generate_exception_mock( $error, 400 );

		$this->client->method( 'post' )
			->willReturnCallback(
				function ( $url, $options ) use ( $result, $exception ) {
					if ( ! preg_match( '/create-(merchant|customer)/', $url ) ) {
						return $result;
					}

					$this->captured_request_bodies[] = json_decode( $options['body'], true );

					// Only the first create account request fails.
					if ( 1 === count( $this->captured_request_bodies ) ) {
						throw $exception;
					}

					return $result;
				}
			);
	}

	/**
	 * Generates a mocked exception when a get_request is sent.
	 *
	 * @param string $message Error message.
	 * @param string $type    Request type get|post.
	 * @param int    $code    Status code.
	 */
	protected function generate_request_mock_exception( string $message, string $type = 'get', int $code = 400 ) {
		$request  = $this->createMock( RequestInterface::class );
		$response = $this->createMock( ResponseInterface::class );
		$response->method( 'getStatusCode' )->willReturn( $code );

		$exception = new RequestException( $message, $request, $response );
		$this->client->method( $type )->willThrowException( $exception );
	}

	/**
	 * Generates an account reconnect exception when a get_request is sent.
	 *
	 * @param string $reconnect_type Type of reconnect 'google' or 'jetpack'.
	 * @param string $type           Request type get|post.
	 */
	protected function generate_account_reconnect_exception( string $reconnect_type, string $type = 'get' ) {
		switch ( $reconnect_type ) {
			case 'google':
				$exception = AccountReconnect::google_disconnected();
				break;
			case 'jetpack':
			default:
				$exception = AccountReconnect::jetpack_disconnected();
				break;
		}
		$this->client->method( $type )->willThrowException( $exception );
	}

	/**
	 * Generates a mocked BadResponseException to be used in a response.
	 *
	 * @param string $message
	 * @param int    $code
	 */
	protected function generate_exception_mock( string $message, int $code ): BadResponseException {
		$body = $this->createMock( StreamInterface::class );
		$body->method( 'getContents' )->willReturn( wp_json_encode( [ 'message' => $message ] ) );

		$request  = $this->createMock( RequestInterface::class );
		$response = $this->createMock( ResponseInterface::class );
		$response->method( 'getBody' )->willReturn( $body );
		$response->method( 'getStatusCode' )->willReturn( $code );

		return new BadResponseException( 'Error', $request, $response );
	}

	protected function generate_tos_accepted_mock() {
		$this->generate_request_mock(
			[ 'status' => 'accepted' ],
			'post'
		);
	}

	protected function generate_tos_failed_mock() {
		$this->generate_request_mock(
			[ 'status' => 'failed' ],
			'post',
			400
		);
	}
}
