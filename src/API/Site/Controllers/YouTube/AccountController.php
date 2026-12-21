<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\YouTube;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\BaseController;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\InteractiveSessionTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\API\TransportMethods;
use Automattic\WooCommerce\GoogleListingsAndAds\API\YouTube\Connection;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\ExceptionWithResponseData;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\ContainerAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\Interfaces\ContainerAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\RESTServer;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Psr\Http\Client\ClientExceptionInterface;
use Exception;
use WP_REST_Response as Response;

defined( 'ABSPATH' ) || exit;

/**
 * Class AccountController
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\YouTube
 */
class AccountController extends BaseController implements ContainerAwareInterface, OptionsAwareInterface {

	use ContainerAwareTrait;
	use InteractiveSessionTrait;
	use OptionsAwareTrait;

	/**
	 * Reason Google gives when it refuses to link a store to a channel that is not eligible for YouTube Shopping.
	 *
	 * @since 3.14.0
	 */
	protected const CHANNEL_NOT_ELIGIBLE = 'CHANNEL_NOT_ELIGIBLE';

	/** @var Connection */
	protected $connection;

	/**
	 * AccountController constructor.
	 *
	 * @param RESTServer $server
	 * @param Connection $connection
	 */
	public function __construct( RESTServer $server, Connection $connection ) {
		parent::__construct( $server );

		$this->connection = $connection;
	}

	/**
	 * Register rest routes with WordPress.
	 */
	public function register_routes(): void {
		$this->register_route(
			'youtube/connect',
			[
				[
					'methods'             => TransportMethods::CREATABLE,
					'callback'            => $this->get_connect_callback(),
					'permission_callback' => $this->get_interactive_permission_callback(),
				],
				'schema' => $this->get_api_response_schema_callback(),
			]
		);
		$this->register_route(
			'youtube/connection',
			[
				[
					'methods'             => TransportMethods::READABLE,
					'callback'            => $this->get_connected_callback(),
					'permission_callback' => $this->get_permission_callback(),
				],
				[
					'methods'             => TransportMethods::DELETABLE,
					'callback'            => $this->get_disconnect_callback(),
					'permission_callback' => $this->get_permission_callback(),
				],
			]
		);
		$this->register_route(
			'youtube/setup/complete',
			[
				[
					'methods'             => TransportMethods::CREATABLE,
					'callback'            => $this->get_setup_complete_callback(),
					'permission_callback' => $this->get_permission_callback(),
				],
			]
		);
	}

	/**
	 * Get the callback function for the connection request.
	 *
	 * @return callable
	 */
	protected function get_connect_callback(): callable {
		return function () {
			if ( ! $this->options->get_merchant_id() ) {
				return new Response(
					[
						'message' => __(
							'A Merchant Center account must be connected before connecting YouTube.',
							'google-listings-and-ads'
						),
					],
					409
				);
			}

			try {
				$url = $this->connection->connect(
					admin_url(
						'admin.php?page=wc-admin&path=/google/settings&section=accounts'
					)
				);

				// The new connection can use another channel, so a refusal saved for the previous one no longer applies.
				$this->options->delete( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE );

				return [
					'url' => $url,
				];
			} catch ( Exception $e ) {
				return $this->response_from_exception( $e );
			}
		};
	}

	/**
	 * Get the callback function for the disconnection request.
	 *
	 * @return callable
	 */
	protected function get_disconnect_callback(): callable {
		return function () {
			$this->connection->disconnect();
			$this->options->delete( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK );
			$this->options->delete( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE );

			return [
				'status'  => 'success',
				'message' => __( 'Successfully disconnected.', 'google-listings-and-ads' ),
			];
		};
	}

	/**
	 * Get the callback function to determine if YouTube is currently connected.
	 *
	 * @return callable
	 */
	protected function get_connected_callback(): callable {
		return function () {
			try {
				$status       = $this->connection->get_status();
				$connection   = isset( $status['status'] ) ? $status['status'] : 'disconnected';
				$channel      = [];
				$error        = '';
				$link_failure = null;

				if ( 'connected' === $connection ) {
					/**
					 * Check third party link.
					 *
					 * Check that the channel is eligible for YouTube Shopping and the store has been linked.
					 * This step is required for the plugin functionality to work.
					 *
					 * Connection status:
					 * - Disconnected - Google account not connected with the Google Cloud app.
					 * - Incomplete - Google account connected to Google Cloud app, store not linked to YouTube channel.
					 * - Complete - Google account connected, store linked to YouTube channel.
					 */
					if ( ! $this->options->get( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK, false ) ) {
						$connection   = 'incomplete';
						$link_failure = $this->get_link_failure();
					}

					// Get channel information, also for an incomplete setup, so the merchant can see which channel it is about.
					try {
						$channels = $this->connection->get_channels();
						$items    = isset( $channels['items'] ) && is_array( $channels['items'] ) ? array_values( $channels['items'] ) : [];

						if ( count( $items ) > 1 ) {
							// The response doesn't say which of the channels the store is linked to, so none is named.
							$error = __(
								"This Google account has more than one YouTube channel, so we can't tell which one is connected to this store.",
								'google-listings-and-ads'
							);
						} elseif ( isset( $items[0]['id'], $items[0]['snippet']['title'] ) ) {
							$channel = [
								'id'    => $items[0]['id'],
								'label' => $items[0]['snippet']['title'],
							];
						}
					} catch ( Exception $e ) {
						// Channel metadata couldn't be retrieved; surface the error message separately.
						do_action( 'woocommerce_gla_exception', $e, __METHOD__ );

						$error = $e->getMessage();
					}
				}

				$response = [
					'status'  => $connection,
					'channel' => $channel,
					'error'   => $error,
				];

				if ( $link_failure ) {
					$response['link_failure'] = $link_failure;
				}

				return $response;
			} catch ( Exception $e ) {
				return $this->response_from_exception( $e );
			}
		};
	}

	/**
	 * Get the callback function for completing YouTube setup.
	 *
	 * @return callable
	 */
	protected function get_setup_complete_callback(): callable {
		return function () {
			try {
				$result = $this->connection->third_party_link();

				// Google answered without refusing the channel, so a refusal saved by an earlier attempt no longer holds.
				$this->options->delete( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE );

				if ( isset( $result['status']['linkStatus'] ) && 'linked' === $result['status']['linkStatus'] ) {
					$this->options->update( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK, $result );

					return [
						'status'  => 'success',
						'message' => __( 'Successfully completed YouTube setup.', 'google-listings-and-ads' ),
					];
				}

				do_action( 'woocommerce_gla_guzzle_invalid_response', $result, __METHOD__ );

				throw new Exception( __( 'Unable to complete YouTube setup.', 'google-listings-and-ads' ), 400 );
			} catch ( ClientExceptionInterface $e ) {
				do_action( 'woocommerce_gla_guzzle_client_exception', $e, __METHOD__ );

				return $this->response_from_exception( $e );
			} catch ( Exception $e ) {
				$response = $this->response_from_exception( $e );

				if ( $this->is_channel_not_eligible( $e ) ) {
					// Saved so the connection endpoint can keep explaining the incomplete setup after a reload.
					$this->options->update(
						OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE,
						[ 'reason' => self::CHANNEL_NOT_ELIGIBLE ]
					);

					// Replace Google's wording, which doesn't tell the merchant what to do next.
					$response->set_data(
						array_merge(
							$response->get_data(),
							[ 'message' => $this->get_channel_not_eligible_message() ]
						)
					);
				}

				return $response;
			}
		};
	}

	/**
	 * Whether Google refused the link request because the channel is not eligible for YouTube Shopping.
	 *
	 * @since 3.14.0
	 *
	 * @param Exception $exception Exception thrown by the link request.
	 *
	 * @return bool
	 */
	protected function is_channel_not_eligible( Exception $exception ): bool {
		if ( ! $exception instanceof ExceptionWithResponseData ) {
			return false;
		}

		$errors = $exception->get_response_data()['error']['errors'] ?? [];

		return is_array( $errors ) && in_array( self::CHANNEL_NOT_ELIGIBLE, array_column( $errors, 'reason' ), true );
	}

	/**
	 * Get the saved reason why Google refused to link the store to the channel, with a message for the merchant.
	 *
	 * The message is built here, not saved, so it follows the language of the user who reads it.
	 *
	 * @since 3.14.0
	 *
	 * @return array|null The reason and its message, or null when no known reason is saved.
	 */
	protected function get_link_failure(): ?array {
		$failure = $this->options->get( OptionsInterface::YOUTUBE_THIRD_PARTY_LINK_FAILURE );

		if ( ! is_array( $failure ) || self::CHANNEL_NOT_ELIGIBLE !== ( $failure['reason'] ?? null ) ) {
			return null;
		}

		return [
			'reason'  => self::CHANNEL_NOT_ELIGIBLE,
			'message' => $this->get_channel_not_eligible_message(),
		];
	}

	/**
	 * Get the message that tells the merchant Google refused the channel, and what to do about it.
	 *
	 * @since 3.14.0
	 *
	 * @return string
	 */
	protected function get_channel_not_eligible_message(): string {
		return __(
			"Google refused this channel because it isn't eligible for YouTube Shopping. Disconnect YouTube and connect again, then pick a different channel or Brand Account.",
			'google-listings-and-ads'
		);
	}

	/**
	 * Get the item schema for the controller.
	 *
	 * @return array
	 */
	protected function get_schema_properties(): array {
		return [
			'url' => [
				'type'        => 'string',
				'description' => __( 'The URL for making a connection to YouTube.', 'google-listings-and-ads' ),
				'context'     => [ 'view' ],
				'readonly'    => true,
			],
		];
	}

	/**
	 * Get the item schema name for the controller.
	 *
	 * Used for building the API response schema.
	 *
	 * @return string
	 */
	protected function get_schema_title(): string {
		return 'youtube_account';
	}
}
