<?php

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers\YouTube;

use Automattic\WooCommerce\GoogleListingsAndAds\API\YouTube\Connection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\YouTube\AccountController;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\ExceptionWithResponseData;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\RESTControllerUnitTest;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;


/**
 * Class AccountControllerTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers\YouTube
 */
class AccountControllerTest extends RESTControllerUnitTest {

	/** @var MockObject|Connection $connection */
	protected $connection;

	/** @var AccountController $controller */
	protected $controller;

	/** @var OptionsInterface */
	protected $options;

	protected const ROUTE_CONNECT        = '/wc/gla/youtube/connect';
	protected const ROUTE_CONNECTION     = '/wc/gla/youtube/connection';
	protected const ROUTE_SETUP_COMPLETE = '/wc/gla/youtube/setup/complete';

	protected const CHANNEL_ITEM = [
		'id'      => 'UC1234',
		'snippet' => [
			'title' => 'Channel 1',
		],
	];

	protected const SAVED_REFUSAL = [
		'reason' => 'CHANNEL_NOT_ELIGIBLE',
	];

	protected const REFUSAL_MESSAGE = "Google refused this channel because it isn't eligible for YouTube Shopping. Disconnect YouTube and connect again, then pick a different channel or Brand Account.";

	protected const SEVERAL_CHANNELS_MESSAGE = "This Google account has more than one YouTube channel, so we can't tell which one is connected to this store.";

	public function setUp(): void {
		parent::setUp();

		$this->options    = $this->createMock( OptionsInterface::class );
		$this->connection = $this->createMock( Connection::class );
		$this->controller = new AccountController( $this->server, $this->connection );
		$this->controller->set_options_object( $this->options );
		$this->controller->register();
	}

	/**
	 * Mocks the stored YouTube options.
	 *
	 * @param mixed $link    Value of the store link option.
	 * @param mixed $refusal Value of the saved link refusal option.
	 */
	protected function mock_youtube_options( $link, $refusal = null ): void {
		$this->options->method( 'get' )->willReturnMap(
			[
				[ OptionsInterface::YOUTUBE_THIRD_PARTY_LINK, false, $link ],
				[ OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE, null, $refusal ],
			]
		);
	}

	public function test_connect() {
		$auth_url   = 'https://domain.test?auth=1';
		$return_url = admin_url(
			'admin.php?page=wc-admin&path=/google/settings&section=accounts'
		);

		$this->options->expects( $this->once() )
			->method( 'get_merchant_id' )
			->willReturn( 1234 );

		$this->connection->expects( $this->once() )
			->method( 'connect' )
			->with( $return_url )
			->willReturn( $auth_url );

		// A new connection can use another channel, so the saved refusal no longer applies.
		$this->options->expects( $this->once() )
			->method( 'delete' )
			->with( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals(
			[
				'url' => $auth_url,
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connect_without_merchant_center_connection() {
		$this->options->expects( $this->once() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->connection->expects( $this->never() )
			->method( 'connect' );

		$this->options->expects( $this->never() )
			->method( 'delete' );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals(
			[
				'message' => 'A Merchant Center account must be connected before connecting YouTube.',
			],
			$response->get_data()
		);
		$this->assertEquals( 409, $response->get_status() );
	}

	public function test_connect_with_error() {
		$this->options->expects( $this->once() )
			->method( 'get_merchant_id' )
			->willReturn( 1234 );

		$this->connection->expects( $this->once() )
			->method( 'connect' )
			->willThrowException( new Exception( 'error', 400 ) );

		$this->options->expects( $this->never() )
			->method( 'delete' );

		$response = $this->do_interactive_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals( [ 'message' => 'error' ], $response->get_data() );
		$this->assertEquals( 400, $response->get_status() );
	}

	public function test_disconnect() {
		$this->connection->expects( $this->once() )
			->method( 'disconnect' );

		$this->options->expects( $this->exactly( 2 ) )
			->method( 'delete' )
			->withConsecutive(
				[ OptionsInterface::YOUTUBE_THIRD_PARTY_LINK ],
				[ OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE ]
			);

		$response = $this->do_request( self::ROUTE_CONNECTION, 'DELETE' );

		$this->assertEquals(
			[
				'status'  => 'success',
				'message' => 'Successfully disconnected.',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connection() {
		// Mock status response.
		$status = [
			'status' => 'connected',
		];

		// Mock channels response.
		$channels = [
			'items' => [
				[
					'id'      => 1234,
					'snippet' => [
						'title' => 'Channel 1',
					],
				],
			],
		];

		$this->connection->expects( $this->once() )
			->method( 'get_status' )
			->willReturn( $status );

		$this->connection->expects( $this->once() )
			->method( 'get_channels' )
			->willReturn( $channels );

		$this->options->expects( $this->once() )
			->method( 'get' )
			->with( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK, false )
			->willReturn(
				[
					'status' => [
						'linkStatus' => 'linked',
					],
				]
			);

		$response = $this->do_request( self::ROUTE_CONNECTION, 'GET' );

		$this->assertEquals(
			[
				'status'  => 'connected',
				'channel' => [
					'id'    => 1234,
					'label' => 'Channel 1',
				],
				'error'   => '',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connection_channel_lookup_fails() {
		// Status is confirmed connected, but the channel metadata lookup throws
		// (e.g. a 403 quota error from the Connect Server proxy).
		$this->connection->expects( $this->once() )
			->method( 'get_status' )
			->willReturn(
				[
					'status' => 'connected',
				]
			);

		$this->connection->expects( $this->once() )
			->method( 'get_channels' )
			->willThrowException( new Exception( 'Error retrieving channels', 403 ) );

		$this->options->expects( $this->once() )
			->method( 'get' )
			->with( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK, false )
			->willReturn(
				[
					'status' => [
						'linkStatus' => 'linked',
					],
				]
			);

		$response = $this->do_request( self::ROUTE_CONNECTION, 'GET' );

		$this->assertEquals(
			[
				'status'  => 'connected',
				'channel' => [],
				'error'   => 'Error retrieving channels',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_connection_channel_lookup_fails_and_store_not_linked() {
		// A failed channel lookup changes neither the status nor the saved refusal.
		$this->connection->expects( $this->once() )
			->method( 'get_status' )
			->willReturn(
				[
					'status' => 'connected',
				]
			);

		$this->connection->expects( $this->once() )
			->method( 'get_channels' )
			->willThrowException( new Exception( 'Error retrieving channels', 403 ) );

		$this->mock_youtube_options( false, self::SAVED_REFUSAL );

		$response = $this->do_request( self::ROUTE_CONNECTION, 'GET' );

		$this->assertEquals(
			[
				'status'       => 'incomplete',
				'channel'      => [],
				'error'        => 'Error retrieving channels',
				'link_failure' => [
					'reason'  => 'CHANNEL_NOT_ELIGIBLE',
					'message' => self::REFUSAL_MESSAGE,
				],
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_incomplete() {
		$this->connection->expects( $this->once() )
			->method( 'get_status' )
			->willReturn(
				[
					'status' => 'connected',
				]
			);

		// The channel is looked up although the store is not linked, so the card can name it.
		$this->connection->expects( $this->once() )
			->method( 'get_channels' )
			->willReturn( [ 'items' => [ self::CHANNEL_ITEM ] ] );

		$this->mock_youtube_options( false );

		$response = $this->do_request( self::ROUTE_CONNECTION, 'GET' );

		$this->assertEquals(
			[
				'status'  => 'incomplete',
				'channel' => [
					'id'    => 'UC1234',
					'label' => 'Channel 1',
				],
				'error'   => '',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_incomplete_returns_saved_refusal() {
		$this->connection->method( 'get_status' )
			->willReturn(
				[
					'status' => 'connected',
				]
			);

		$this->connection->method( 'get_channels' )
			->willReturn( [ 'items' => [ self::CHANNEL_ITEM ] ] );

		$this->mock_youtube_options( false, self::SAVED_REFUSAL );

		$response = $this->do_request( self::ROUTE_CONNECTION, 'GET' );

		$this->assertEquals(
			[
				'status'       => 'incomplete',
				'channel'      => [
					'id'    => 'UC1234',
					'label' => 'Channel 1',
				],
				'error'        => '',
				'link_failure' => [
					'reason'  => 'CHANNEL_NOT_ELIGIBLE',
					'message' => self::REFUSAL_MESSAGE,
				],
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * @dataProvider provide_unusable_saved_refusals
	 *
	 * @param mixed $saved Value of the saved link refusal option.
	 */
	public function test_incomplete_ignores_unusable_saved_refusal( $saved ) {
		$this->connection->method( 'get_status' )
			->willReturn(
				[
					'status' => 'connected',
				]
			);

		$this->mock_youtube_options( false, $saved );

		$response = $this->do_request( self::ROUTE_CONNECTION, 'GET' );

		$this->assertEquals( 'incomplete', $response->get_data()['status'] );
		$this->assertArrayNotHasKey( 'link_failure', $response->get_data() );
	}

	public function provide_unusable_saved_refusals(): array {
		return [
			'unknown reason' => [ [ 'reason' => 'SOMETHING_ELSE' ] ],
			'not an array'   => [ 'CHANNEL_NOT_ELIGIBLE' ],
		];
	}

	/**
	 * @dataProvider provide_several_channels
	 *
	 * @param mixed  $link            Value of the store link option.
	 * @param string $expected_status Expected connection status.
	 * @param array  $items           Channels returned by the lookup.
	 */
	public function test_connection_does_not_guess_between_several_channels( $link, string $expected_status, array $items ) {
		$this->connection->method( 'get_status' )
			->willReturn(
				[
					'status' => 'connected',
				]
			);

		$this->connection->method( 'get_channels' )
			->willReturn( [ 'items' => $items ] );

		$this->mock_youtube_options( $link );

		$response = $this->do_request( self::ROUTE_CONNECTION, 'GET' );

		$this->assertEquals(
			[
				'status'  => $expected_status,
				'channel' => [],
				'error'   => self::SEVERAL_CHANNELS_MESSAGE,
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function provide_several_channels(): array {
		$linked  = [
			'status' => [
				'linkStatus' => 'linked',
			],
		];
		$another = [
			'id'      => 'UC5678',
			'snippet' => [
				'title' => 'Channel 2',
			],
		];

		return [
			'linked store'                => [ $linked, 'connected', [ self::CHANNEL_ITEM, $another ] ],
			'store not linked'            => [ false, 'incomplete', [ self::CHANNEL_ITEM, $another ] ],
			'one of the two has no title' => [ $linked, 'connected', [ self::CHANNEL_ITEM, [ 'id' => 'UC5678' ] ] ],
		];
	}

	/**
	 * @dataProvider provide_channel_lists_without_a_usable_channel
	 *
	 * @param array $channels Response of the channel lookup.
	 */
	public function test_connection_names_no_channel_without_a_usable_one( array $channels ) {
		$this->connection->method( 'get_status' )
			->willReturn(
				[
					'status' => 'connected',
				]
			);

		$this->connection->method( 'get_channels' )
			->willReturn( $channels );

		$this->mock_youtube_options(
			[
				'status' => [
					'linkStatus' => 'linked',
				],
			]
		);

		$response = $this->do_request( self::ROUTE_CONNECTION, 'GET' );

		$this->assertEquals(
			[
				'status'  => 'connected',
				'channel' => [],
				'error'   => '',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function provide_channel_lists_without_a_usable_channel(): array {
		return [
			'no items'           => [ [ 'items' => [] ] ],
			'no items key'       => [ [] ],
			'item without title' => [ [ 'items' => [ [ 'id' => 'UC1234' ] ] ] ],
			'item without ID'    => [ [ 'items' => [ [ 'snippet' => [ 'title' => 'Channel 1' ] ] ] ] ],
		];
	}

	public function test_disconnected() {
		$response = $this->do_request( self::ROUTE_CONNECTION, 'GET' );

		$this->assertEquals(
			[
				'status'  => 'disconnected',
				'channel' => [],
				'error'   => '',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_disconnected_does_not_return_saved_refusal() {
		$this->mock_youtube_options( false, self::SAVED_REFUSAL );

		$response = $this->do_request( self::ROUTE_CONNECTION, 'GET' );

		$this->assertEquals(
			[
				'status'  => 'disconnected',
				'channel' => [],
				'error'   => '',
			],
			$response->get_data()
		);
	}

	public function test_setup_complete_success() {
		$link = [
			'status' => [
				'linkStatus' => 'linked',
			],
		];

		$this->connection->expects( $this->once() )
			->method( 'third_party_link' )
			->willReturn( $link );

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK, $link );

		// Google accepted the channel, so a refusal saved by an earlier attempt is removed.
		$this->options->expects( $this->once() )
			->method( 'delete' )
			->with( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE );

		$response = $this->do_request( self::ROUTE_SETUP_COMPLETE, 'POST' );

		$this->assertEquals(
			[
				'status'  => 'success',
				'message' => 'Successfully completed YouTube setup.',
			],
			$response->get_data()
		);
		$this->assertEquals( 200, $response->get_status() );
	}

	public function test_setup_complete_with_client_error() {
		$this->connection->expects( $this->once() )
			->method( 'third_party_link' )
			->willThrowException( new Exception( 'Unable to complete YouTube setup.' ) );

		$response = $this->do_request( self::ROUTE_SETUP_COMPLETE, 'POST' );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'message', $data );
		$this->assertEquals( 400, $response->get_status() );
	}

	public function test_setup_complete_with_merchant_center_not_configured() {
		$this->connection->expects( $this->once() )
			->method( 'third_party_link' )
			->willThrowException( new Exception( 'Merchant Center account is not configured.' ) );

		$this->options->expects( $this->never() )->method( 'update' );
		$this->options->expects( $this->never() )->method( 'delete' );

		$response = $this->do_request( self::ROUTE_SETUP_COMPLETE, 'POST' );

		$this->assertEquals(
			[ 'message' => 'Merchant Center account is not configured.' ],
			$response->get_data()
		);
		$this->assertEquals( 400, $response->get_status() );
	}

	public function test_setup_complete_not_linked() {
		$this->connection->expects( $this->once() )
			->method( 'third_party_link' )
			->willReturn(
				[
					'status' => [
						'linkStatus' => 'pending',
					],
				]
			);

		$this->options->expects( $this->never() )->method( 'update' );

		// Google answered without refusing the channel, so the saved refusal no longer holds.
		$this->options->expects( $this->once() )
			->method( 'delete' )
			->with( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE );

		$response = $this->do_request( self::ROUTE_SETUP_COMPLETE, 'POST' );

		$this->assertEquals(
			[ 'message' => 'Unable to complete YouTube setup.' ],
			$response->get_data()
		);
		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * @dataProvider provide_channel_not_eligible_bodies
	 *
	 * @param array $body Error body the Connect Server returned for the link request.
	 */
	public function test_setup_complete_channel_not_eligible( array $body ) {
		$this->connection->expects( $this->once() )
			->method( 'third_party_link' )
			->willThrowException(
				new ExceptionWithResponseData( 'The channel is not eligible for the linking program.', 403, null, $body )
			);

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE, self::SAVED_REFUSAL );
		$this->options->expects( $this->never() )->method( 'delete' );

		$response = $this->do_request( self::ROUTE_SETUP_COMPLETE, 'POST' );

		$this->assertEquals(
			[
				'message' => self::REFUSAL_MESSAGE,
				'error'   => $body['error'],
			],
			$response->get_data()
		);
		$this->assertEquals( 403, $response->get_status() );
	}

	public function provide_channel_not_eligible_bodies(): array {
		$error = [
			'code'    => 403,
			'message' => 'The channel is not eligible for the linking program.',
			'errors'  => [
				[
					'message' => 'The channel is not eligible for the linking program.',
					'domain'  => 'youtube.thirdPartyLink',
					'reason'  => 'CHANNEL_NOT_ELIGIBLE',
				],
			],
		];

		return [
			'error object only'        => [ [ 'error' => $error ] ],
			'with a top-level message' => [
				[
					'message' => 'The channel is not eligible for the linking program.',
					'error'   => $error,
				],
			],
		];
	}

	public function test_setup_complete_other_refusal_keeps_saved_refusal() {
		$body = [
			'error' => [
				'code'    => 403,
				'message' => 'Forbidden',
				'errors'  => [
					[
						'message' => 'Forbidden',
						'domain'  => 'youtube.thirdPartyLink',
						'reason'  => 'forbidden',
					],
				],
			],
		];

		$this->connection->expects( $this->once() )
			->method( 'third_party_link' )
			->willThrowException( new ExceptionWithResponseData( 'Forbidden', 403, null, $body ) );

		$this->options->expects( $this->never() )->method( 'update' );
		$this->options->expects( $this->never() )->method( 'delete' );

		$response = $this->do_request( self::ROUTE_SETUP_COMPLETE, 'POST' );

		$this->assertEquals(
			[
				'message' => 'Forbidden',
				'error'   => $body['error'],
			],
			$response->get_data()
		);
		$this->assertEquals( 403, $response->get_status() );
	}

	/**
	 * @dataProvider provide_error_details_without_a_readable_reason
	 *
	 * @param array $body Error body the Connect Server returned for the link request.
	 */
	public function test_setup_complete_reads_no_refusal_from_unexpected_error_details( array $body ) {
		$this->connection->expects( $this->once() )
			->method( 'third_party_link' )
			->willThrowException( new ExceptionWithResponseData( 'Forbidden', 403, null, $body ) );

		$this->options->expects( $this->never() )->method( 'update' );
		$this->options->expects( $this->never() )->method( 'delete' );

		$response = $this->do_request( self::ROUTE_SETUP_COMPLETE, 'POST' );

		$this->assertEquals( array_merge( [ 'message' => 'Forbidden' ], $body ), $response->get_data() );
		$this->assertEquals( 403, $response->get_status() );
	}

	public function provide_error_details_without_a_readable_reason(): array {
		return [
			'no error details'       => [ [] ],
			'error is text'          => [ [ 'error' => 'CHANNEL_NOT_ELIGIBLE' ] ],
			'errors is text'         => [ [ 'error' => [ 'errors' => 'CHANNEL_NOT_ELIGIBLE' ] ] ],
			'entries are text'       => [ [ 'error' => [ 'errors' => [ 'CHANNEL_NOT_ELIGIBLE' ] ] ] ],
			'entry without a reason' => [ [ 'error' => [ 'errors' => [ [ 'message' => 'CHANNEL_NOT_ELIGIBLE' ] ] ] ] ],
		];
	}

	public function test_connect_refuses_non_interactive_requests() {
		$this->connection->expects( $this->never() )->method( 'connect' );

		// No auth cookie and no nonce, as with a REST API key or application password.
		$response = $this->do_request( self::ROUTE_CONNECT, 'POST' );

		$this->assertEquals( 'gla_rest_missing_session', $response->get_data()['code'] );
		// The test user is logged in, as an API key or application password user would be.
		$this->assertEquals( 403, $response->get_status() );
	}

	public function test_connect_does_not_accept_get() {
		global $wp_rest_auth_cookie;
		$wp_rest_auth_cookie = true;

		$this->connection->expects( $this->never() )->method( 'connect' );

		$response = $this->do_request( self::ROUTE_CONNECT, 'GET', [], [ 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ) ] );

		$this->assertEquals( 404, $response->get_status() );
		$this->assertEquals( 'rest_no_route', $response->get_data()['code'] );
	}
}
