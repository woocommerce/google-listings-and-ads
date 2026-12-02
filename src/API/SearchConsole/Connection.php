<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are context-neutral data; escape only at the eventual output boundary.
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Connection as GoogleConnection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\ExceptionTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\SiteVerification;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\ContainerAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\Interfaces\ContainerAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Client;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\BadResponseException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Psr\Http\Client\ClientExceptionInterface;
use Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Class Connection
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole
 */
class Connection implements ContainerAwareInterface, MerchantCenterAwareInterface, OptionsAwareInterface {

	use ContainerAwareTrait;
	use ExceptionTrait;
	use MerchantCenterAwareTrait;
	use OptionsAwareTrait;

	/** @var string The remote connection is active, but no property has been selected/verified yet. */
	public const STATE_INCOMPLETE = 'incomplete';

	/** @var string A previously selected property needs replacing — deleted, access revoked, or verification lost. */
	public const STATE_ACTION_NEEDED = 'action-needed';

	/** @var string A property is selected and verified. */
	public const STATE_CONNECTED = 'connected';

	/** @var string No connection has ever been established, or it was explicitly disconnected. */
	public const STATE_DISCONNECTED = 'disconnected';

	/** @var string A previously working connection is no longer authorized. */
	public const STATE_RECONNECT = 'reconnect';

	/** @var string The initial connection attempt itself failed. */
	public const STATE_CONNECTION_FAILED = 'connection-failed';

	/** @var string The remote status check failed transiently (e.g. a 5xx or network error); the persisted state is left untouched. */
	public const STATE_TRANSIENT_ERROR = 'transient-error';

	/**
	 * The OAuth scope Woo Connect Server grants for Search Console API access,
	 * requested as an additional scope on the shared Google connection.
	 *
	 * Must be the fully-qualified Google scope URL — confirmed via a live
	 * request to `google/connection/google-mc` that Woo's `additionalScopes`
	 * validation rejects a bare scope keyword (`webmasters`) with "Invalid
	 * request payload input", and rejects `.../auth/webmasters.readonly`
	 * specifically as "Unsupported additional scopes" (not on Woo's allowlist).
	 *
	 * @var string
	 */
	public const SCOPE_WEBMASTERS = 'https://www.googleapis.com/auth/webmasters';

	/**
	 * Default shape of the `search_console` option, mirroring Site Verification's
	 * flat-array shape but with the extra fields this connection needs to track.
	 *
	 * @var array
	 */
	protected const DEFAULT_CONNECTION_DATA = [
		'property'      => null,
		'property_type' => null,
		'verified'      => SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
		'state'         => null,
	];

	/** @var SitesService */
	protected $sites_service;

	/** @var VerificationService */
	protected $verification_service;

	/**
	 * Whether the stored property still exists at Google, but the connecting account isn't a
	 * verified owner of it yet. Worked out while resolving or re-checking the property during the
	 * current request, and only reported on that request's response.
	 *
	 * @var bool
	 */
	protected $property_needs_verification = false;

	/**
	 * Connection constructor.
	 *
	 * @param SitesService        $sites_service
	 * @param VerificationService $verification_service
	 */
	public function __construct( SitesService $sites_service, VerificationService $verification_service ) {
		$this->sites_service        = $sites_service;
		$this->verification_service = $verification_service;
	}

	/**
	 * Get the stored Search Console connection data.
	 *
	 * @return array
	 */
	public function get_connection_data(): array {
		return $this->options->get( OptionsInterface::SEARCH_CONSOLE, self::DEFAULT_CONNECTION_DATA );
	}

	/**
	 * Whether the stored connection data shows a connected, verified property.
	 *
	 * Reads only the stored data, so unlike {@see self::get_connection_status()} it never calls
	 * Google or resolves a property.
	 *
	 * @return bool
	 */
	public function is_connected_from_stored_data(): bool {
		$connection_data = $this->get_connection_data();

		return self::STATE_CONNECTED === ( $connection_data['state'] ?? null )
			&& ! empty( $connection_data['property'] )
			&& SiteVerification::VERIFICATION_STATUS_VERIFIED === ( $connection_data['verified'] ?? null );
	}

	/**
	 * Get the stored property for a report, only when it is connected, selected and verified.
	 *
	 * Reads only the stored data, so a report request never triggers property resolution or revalidation.
	 *
	 * @return string
	 * @throws Exception When Search Console isn't connected to a verified property.
	 */
	public function get_connected_property(): string {
		if ( ! $this->is_connected_from_stored_data() ) {
			throw new Exception( __( 'Search Console is not connected to a verified property.', 'google-listings-and-ads' ), 400 );
		}

		return (string) $this->get_connection_data()['property'];
	}

	/**
	 * Update the stored Search Console connection data.
	 *
	 * Merges the given fields onto the existing stored data (or the defaults, if
	 * nothing has been stored yet) so callers can update a subset of fields.
	 *
	 * @param array $data The connection data fields to update.
	 *
	 * @return bool
	 */
	public function update_connection_data( array $data ): bool {
		return $this->options->update(
			OptionsInterface::SEARCH_CONSOLE,
			array_merge( $this->get_connection_data(), $data )
		);
	}

	/**
	 * Clear the stored Search Console connection data, returning it to its default state.
	 *
	 * @return bool
	 */
	public function clear_connection_data(): bool {
		return $this->options->delete( OptionsInterface::SEARCH_CONSOLE );
	}

	/**
	 * Whether the Google authorization prompt can be skipped.
	 *
	 * The merchant already granted WooCommerce Connect Server's OAuth grant during
	 * Merchant Center setup, so if they're already connected to Merchant Center
	 * there's no need to show the prompt again to connect Search Console.
	 *
	 * @return bool
	 */
	public function should_skip_auth(): bool {
		return $this->merchant_center->is_connected();
	}

	/**
	 * Get the connection URL for performing a connection redirect.
	 *
	 * Search Console has no dedicated OAuth connection of its own — it requests
	 * the `webmasters` scope as an additional scope on the shared Google
	 * connection (see {@see self::get_connection_url()}), the same connection
	 * Merchant Center/Ads already establish.
	 *
	 * Sends the given login hint as `loginHint`, sourced from the client's own already-known
	 * connected account, so Google pre-selects it on the consent screen. This only narrows,
	 * never eliminates, the risk of a merchant granting this scope under a different
	 * account than Merchant Center/Ads — Google still allows switching accounts on
	 * that screen.
	 *
	 * @param string $return_url The return URL.
	 * @param string $login_hint Suggested Google account to use for the scope grant.
	 *
	 * @return string
	 * @throws Exception When a ClientException is caught or the response doesn't contain the oauthUrl.
	 */
	public function connect( string $return_url, string $login_hint = '' ): string {
		try {
			$body = [
				'returnUrl'        => $return_url,
				'additionalScopes' => array_values( array_unique( array_merge( [ self::SCOPE_WEBMASTERS ], $this->get_granted_additional_scopes() ) ) ),
			];

			if ( ! empty( $login_hint ) ) {
				$body['loginHint'] = $login_hint;
			}

			/** @var Client $client */
			$client = $this->container->get( Client::class );
			$result = $client->post(
				$this->get_connection_url(),
				[
					'body' => wp_json_encode( $body ),
				]
			);

			$response = json_decode( $result->getBody()->getContents(), true );
			if ( 200 === $result->getStatusCode() && ! empty( $response['oauthUrl'] ) ) {
				return $response['oauthUrl'];
			}

			do_action( 'woocommerce_gla_guzzle_invalid_response', $response, __METHOD__ );

			throw new Exception( __( 'Unable to connect Search Console account', 'google-listings-and-ads' ) );
		} catch ( ClientExceptionInterface $e ) {
			do_action( 'woocommerce_gla_guzzle_client_exception', $e, __METHOD__ );

			throw new Exception( __( 'Unable to connect Search Console account', 'google-listings-and-ads' ) );
		}
	}

	/**
	 * Get the additional scopes already granted on the shared Google connection.
	 *
	 * Authorizing grants only the scopes requested, so these must be requested again or other features lose access.
	 *
	 * @return string[]
	 */
	private function get_granted_additional_scopes(): array {
		if ( ! $this->container->has( GoogleConnection::class ) ) {
			return [];
		}

		return $this->container->get( GoogleConnection::class )->get_granted_additional_scopes();
	}

	/**
	 * Disconnect from the Search Console account.
	 *
	 * Purely local — the connection URL is shared with Merchant Center/Ads
	 * (see {@see self::get_connection_url()}), so a remote DELETE here would
	 * tear down that shared connection instead. Marks the state as explicitly
	 * disconnected rather than just clearing the property: the underlying
	 * scope grant stays intact, so without that marker the next status check
	 * would just resolve straight back to the same property.
	 *
	 * @return string
	 */
	public function disconnect(): string {
		$this->update_connection_data(
			[
				'property'      => null,
				'property_type' => null,
				'verified'      => SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
				'state'         => self::STATE_DISCONNECTED,
			]
		);

		return __( 'Successfully disconnected.', 'google-listings-and-ads' );
	}

	/**
	 * Confirm the OAuth setup flow actually completed, clearing a prior local
	 * disconnect (if any) so the next status check resolves normally instead
	 * of staying stuck reporting disconnected. A no-op when there was no prior
	 * disconnect to clear — a first-time connection never sets the disconnected
	 * marker in the first place, so this only ever does something after a
	 * reconnect.
	 *
	 * Deliberately not called from {@see self::connect()} — a merchant can
	 * cancel Google's consent screen, in which case the shared connection
	 * (see {@see self::get_connection_url()}) is left completely unchanged, and
	 * clearing the marker there would let the next status check silently
	 * auto-resolve back to whatever account was connected before the
	 * disconnect. The frontend calls this only once it detects the OAuth
	 * redirect actually confirmed success.
	 *
	 * @return bool
	 */
	public function complete_setup(): bool {
		if ( self::STATE_DISCONNECTED !== $this->get_connection_data()['state'] ) {
			return true;
		}

		return $this->update_connection_data( [ 'state' => null ] );
	}

	/**
	 * Get the status of the connection.
	 *
	 * @return array
	 * @throws Exception When a ClientException is caught or the response contains an error.
	 */
	public function get_status(): array {
		try {
			/** @var Client $client */
			$client   = $this->container->get( Client::class );
			$result   = $client->get( $this->get_connection_url() );
			$response = json_decode( $result->getBody()->getContents(), true );

			if ( 200 === $result->getStatusCode() ) {
				return $response;
			}

			do_action( 'woocommerce_gla_guzzle_invalid_response', $response, __METHOD__ );

			$message = $response['message'] ?? __( 'Invalid response when retrieving status', 'google-listings-and-ads' );
			throw new Exception( $message, $result->getStatusCode() );
		} catch ( ClientExceptionInterface $e ) {
			do_action( 'woocommerce_gla_guzzle_client_exception', $e, __METHOD__ );

			// A BadResponseException always carries a response and its status code; other
			// ClientExceptionInterface implementations (e.g. a connection timeout) don't.
			$status = $e instanceof BadResponseException ? $e->getResponse()->getStatusCode() : 0;

			throw new Exception( $this->client_exception_message( $e, __( 'Error retrieving status', 'google-listings-and-ads' ) ), $status );
		}
	}

	/**
	 * List the candidate properties the merchant can choose between to complete the connection.
	 *
	 * A read-only listing, deliberately separate from {@see self::get_connection_status()} — this
	 * is not connection state, it's the set of properties a merchant could select, independent of
	 * whether one has already been auto-resolved.
	 *
	 * @return array[] Domain-aligned properties, each with `covers_store_url`, `exact_match`,
	 *                  and `usable` booleans added.
	 * @throws SearchConsoleApiException On a non-2xx Sites API response.
	 */
	public function get_properties(): array {
		return $this->sites_service->get_matches();
	}

	/**
	 * Resolve the merchant's current connection state.
	 *
	 * Reuses the same remote status check as {@see self::get_status()} but layers
	 * the locally persisted `state` (this connection's history) on top of it to
	 * tell apart the states that produce an identical remote error:
	 * - STATE_RECONNECT: the connection previously reached STATE_CONNECTED and
	 *   has since become unauthorized (expired).
	 * - STATE_CONNECTION_FAILED: the connection never reached STATE_CONNECTED,
	 *   so this is the initial attempt failing.
	 *
	 * Only a 401/403 from the remote status check is treated as an authorization
	 * failure worth persisting as one of the states above. Any other failure (a
	 * 5xx, or a network-level failure with no status at all) is reported as
	 * STATE_TRANSIENT_ERROR without touching the persisted state, so a momentary
	 * outage can't misdiagnose a healthy connection as needing reconnection.
	 *
	 * Because the remote status check hits the shared google-mc connection
	 * (see {@see self::get_connection_url()}), a `connected` status there only
	 * means *some* Google connection is active — it says nothing about
	 * whether Search Console's own `webmasters` scope was ever granted on it.
	 * That scope is checked explicitly against the response's `scope` array.
	 *
	 * Once a property is already stored, this re-checks it against the Sites API on
	 * every call (see {@see self::revalidate_stored_property()}) rather than trusting
	 * the locally stored data indefinitely — otherwise a property deleted, or whose
	 * owning account loses access, at Google would never be noticed.
	 *
	 * An explicit local disconnect short-circuits all of the above until
	 * {@see self::complete_setup()} confirms a new attempt actually
	 * succeeded — see that method's own comment.
	 *
	 * @return array
	 */
	public function get_connection_status(): array {
		$connection_data = $this->get_connection_data();

		if ( self::STATE_DISCONNECTED === $connection_data['state'] ) {
			return [ 'status' => self::STATE_DISCONNECTED ];
		}

		try {
			$status = $this->get_status();
		} catch ( Exception $e ) {
			if ( ! in_array( $e->getCode(), [ 401, 403 ], true ) ) {
				return [ 'status' => self::STATE_TRANSIENT_ERROR ];
			}

			$state = self::STATE_CONNECTED === $connection_data['state']
				? self::STATE_RECONNECT
				: self::STATE_CONNECTION_FAILED;

			$this->update_connection_data( [ 'state' => $state ] );

			return [ 'status' => $state ];
		}

		$has_webmasters_scope = in_array( self::SCOPE_WEBMASTERS, $status['scope'] ?? [], true );

		if ( self::STATE_CONNECTED !== ( $status['status'] ?? '' ) || ! $has_webmasters_scope ) {
			$this->disconnect();

			return array_merge( $status, [ 'status' => self::STATE_DISCONNECTED ] );
		}

		$was_unresolved = empty( $connection_data['property'] );

		if ( $was_unresolved ) {
			$this->resolve_property_and_verification();
		} else {
			$this->revalidate_stored_property();
		}

		$state    = $this->resolve_local_state();
		$response = array_merge( $status, $this->build_status_payload( $state ) );

		// A property was unset at the start of this exact call and is connected
		// by the end of it — this is the one call where auto-resolution just
		// completed, e.g. returning from an entry point that completes the
		// connection with no further merchant action needed. Absent on every
		// call afterward, once `property` is already stored.
		if ( self::STATE_CONNECTED === $state && $was_unresolved ) {
			$response['just_resolved'] = true;
		}

		return $response;
	}

	/**
	 * Persist a merchant's explicit property choice — either selecting one of the
	 * candidates most recently returned as `matches` (a genuine multi-match, where
	 * auto-selection couldn't resolve to one), or explicitly creating a new
	 * property (a "Create new" option offered alongside a multi-match selector —
	 * distinct from the silent zero-match auto-create already handled by
	 * {@see self::resolve_property_and_verification()}).
	 *
	 * Never trusts a submitted `$site_url` on its own: re-fetches the current
	 * match list and requires the submitted URL to still appear there as usable,
	 * since the merchant's own Sites API access could have changed since the
	 * `matches` list was last returned.
	 *
	 * @param string|null $site_url The chosen property's `siteUrl`, or null to create a new one.
	 *
	 * @return array
	 * @throws SearchConsoleApiException On a non-2xx Sites API response.
	 * @throws Exception When `$site_url` is no longer a usable match.
	 */
	public function select_property( ?string $site_url = null ): array {
		if ( null === $site_url ) {
			$resolved = $this->sites_service->create_site();
		} else {
			// get_matches() is a pure read; resolve_property() can create a property as a side effect.
			$matches  = $this->sites_service->get_matches();
			$resolved = $this->find_usable_match( $matches, $site_url );
		}

		$this->persist_resolved_property( $resolved );

		return $this->build_status_payload( $this->resolve_local_state() );
	}

	/**
	 * Verify the selected property through the site verification META-tag flow: request a
	 * verification tag from Google, add it to the site, and ask Google to verify the site.
	 *
	 * Unlike {@see self::select_property()}, which only reuses an existing site verification, this
	 * starts a new one, so a store whose site was never verified through Merchant Center can
	 * still finish connecting.
	 *
	 * @return array
	 * @throws Exception When no property has been selected yet, or verification fails.
	 */
	public function verify_property(): array {
		$connection_data = $this->get_connection_data();

		if ( empty( $connection_data['property'] ) ) {
			throw new Exception( __( 'No Search Console property has been selected yet.', 'google-listings-and-ads' ), 400 );
		}

		$this->verification_service->verify( $connection_data['property'] );

		$this->property_needs_verification = false;
		$this->update_connection_data( [ 'verified' => SiteVerification::VERIFICATION_STATUS_VERIFIED ] );

		return $this->build_status_payload( $this->resolve_local_state() );
	}

	/**
	 * Match, auto-select, or auto-create a property and resolve its verification
	 * status, persisting the outcome onto the stored connection data.
	 *
	 * Skipped entirely once `property` is already set, whether that came from
	 * this method's own auto-resolution or from a merchant's explicit
	 * multi-match selection (see {@see self::select_property()}). Until then,
	 * this re-runs on every status check — including the unresolved multi-match
	 * and API-failure cases below.
	 *
	 * A genuine, unresolved multi-match is a no-op here — the merchant must choose one, and
	 * the candidates themselves are read separately via {@see self::get_properties()}, not
	 * carried on the connection status.
	 */
	protected function resolve_property_and_verification(): void {
		try {
			$resolution = $this->sites_service->resolve_property();
		} catch ( SearchConsoleApiException $e ) {
			return;
		}

		if ( null === $resolution['resolved'] ) {
			return;
		}

		$this->persist_resolved_property( $resolution['resolved'] );
	}

	/**
	 * Re-check an already-selected property against the Sites API, refreshing the
	 * stored connection data to match its current state at Google.
	 *
	 * Unlike {@see self::resolve_property_and_verification()}, which only ever runs
	 * once — before a property is selected at all — this runs on every status check
	 * once a property is already stored. Without it, a property that's later deleted,
	 * or whose owning account loses verified access to it, would never be noticed:
	 * the connection would keep reporting itself from stale local data indefinitely.
	 *
	 * A Sites API failure fetching the match list is treated as transient and leaves
	 * the stored data untouched, so a momentary outage can't demote a healthy
	 * connection — the same property is simply re-checked again on the next call.
	 *
	 * Deliberately avoids {@see VerificationService::resolve_verification()}'s own
	 * same-account inheritance handshake for a property that's already connected: that
	 * handshake makes a real, fallible network call, and {@see VerificationService}'s
	 * own docblock notes the Sites API's permission record for a property never picks
	 * up that inheritance on its own — so an already-verified inheritance-based property
	 * would otherwise look permanently "not an owner" here, and a transient failure on
	 * that live call would wrongly demote a working connection to a momentary blip. Once a
	 * property is already connected, only the two local, no-network-call signals below
	 * ({@see VerificationService::is_owner_verified()} and {@see VerificationService::is_verified()})
	 * are used to decide whether to keep it connected. That handshake is only attempted
	 * again once the connection is already in `action-needed` — there, a transient
	 * failure just means it stays in `action-needed`, which isn't a regression.
	 */
	private function revalidate_stored_property(): void {
		$connection_data = $this->get_connection_data();
		$was_connected   = SiteVerification::VERIFICATION_STATUS_VERIFIED === $connection_data['verified'];

		try {
			$matches = $this->sites_service->get_matches();
		} catch ( SearchConsoleApiException $e ) {
			return;
		}

		foreach ( $matches as $match ) {
			if ( $connection_data['property'] !== ( $match['siteUrl'] ?? '' ) ) {
				continue;
			}

			if ( $this->verification_service->is_owner_verified( $match ) ) {
				$this->property_needs_verification = false;
				$this->update_connection_data(
					[
						'property_type' => $this->sites_service->get_property_type( $match['siteUrl'] ),
						'verified'      => SiteVerification::VERIFICATION_STATUS_VERIFIED,
					]
				);

				return;
			}

			if ( ! $was_connected ) {
				$this->persist_resolved_property( $match );

				return;
			}

			$is_site_verified                  = $this->verification_service->is_verified();
			$this->property_needs_verification = ! $is_site_verified;

			$this->update_connection_data(
				[
					'property_type' => $this->sites_service->get_property_type( $match['siteUrl'] ),
					'verified'      => $is_site_verified
						? SiteVerification::VERIFICATION_STATUS_VERIFIED
						: SiteVerification::VERIFICATION_STATUS_UNVERIFIED,
				]
			);

			return;
		}

		// The stored property no longer appears at all — deleted, or the connecting
		// account's access to it has been revoked entirely (e.g. downgraded to a
		// restricted permission level, which get_matches() excludes outright).
		$this->property_needs_verification = false;
		$this->update_connection_data( [ 'verified' => SiteVerification::VERIFICATION_STATUS_UNVERIFIED ] );
	}

	/**
	 * Persist a resolved (auto-selected, auto-created, or merchant-chosen)
	 * property and its verification status onto the stored connection data.
	 *
	 * @param array $resolved A `siteEntry`-shaped resource (`siteUrl`, `permissionLevel`).
	 */
	private function persist_resolved_property( array $resolved ): void {
		$verified = $this->verification_service->resolve_verification( $resolved );

		// The property was just found or created at Google, so an unverified result means the
		// connecting account doesn't own it yet.
		$this->property_needs_verification = SiteVerification::VERIFICATION_STATUS_VERIFIED !== $verified;

		$this->update_connection_data(
			[
				'property'      => $resolved['siteUrl'],
				'property_type' => $this->sites_service->get_property_type( $resolved['siteUrl'] ),
				'verified'      => $verified,
			]
		);
	}

	/**
	 * Find a still-usable match by `siteUrl` within a freshly-fetched match list.
	 *
	 * @param array[] $matches  Match entries, each with `siteUrl` and `usable`.
	 * @param string  $site_url The `siteUrl` the merchant chose.
	 *
	 * @return array The matching, usable entry.
	 * @throws Exception When no usable match with that `siteUrl` is found.
	 */
	private function find_usable_match( array $matches, string $site_url ): array {
		foreach ( $matches as $match ) {
			if ( $site_url === $match['siteUrl'] && ! empty( $match['usable'] ) ) {
				return $match;
			}
		}

		throw new Exception( __( 'The selected Search Console property is no longer available. Please try again.', 'google-listings-and-ads' ) );
	}

	/**
	 * Resolve this connection's state from locally stored connection data alone
	 * (no remote WCS status call), persisting the outcome.
	 *
	 * Used both by {@see self::get_connection_status()} (after a remote status
	 * check already confirmed the connection itself is active) and by
	 * {@see self::select_property()}, which has no reason to re-check remote
	 * connection status just to report the effect of a property/verification
	 * change it already made locally.
	 *
	 * This is the one place shared by every completion path (auto-resolution,
	 * explicit property selection, and manual META-tag verification), so a
	 * genuine transition into `STATE_CONNECTED` is detected and reported here
	 * rather than at any one call site.
	 *
	 * @return string
	 */
	private function resolve_local_state(): string {
		$connection_data = $this->get_connection_data();
		$previous_state  = $connection_data['state'] ?? null;

		$is_verified = ! empty( $connection_data['property'] )
			&& SiteVerification::VERIFICATION_STATUS_VERIFIED === $connection_data['verified'];

		$state = $is_verified
			? self::STATE_CONNECTED
			: ( ! empty( $connection_data['property'] ) ? self::STATE_ACTION_NEEDED : self::STATE_INCOMPLETE );

		$this->update_connection_data( [ 'state' => $state ] );

		if ( self::STATE_CONNECTED === $state && self::STATE_CONNECTED !== $previous_state ) {
			/**
			 * Fires when a Search Console property is connected for the first time —
			 * every entry point and resolution path converges here, so this fires
			 * exactly once per genuine new connection (a disconnect/reconnect cycle
			 * fires it again, since disconnecting moves the state away from
			 * `STATE_CONNECTED`).
			 */
			do_action( 'woocommerce_gla_search_console_connected' );
		}

		return $state;
	}

	/**
	 * Build the `{ status }` response payload, adding `site_url` (the connected
	 * property's raw Sites API identifier — a URL-prefix URL or a `sc-domain:`
	 * value) once the connection is fully connected, so the frontend can link
	 * out to the property in Search Console itself without needing a separate call.
	 *
	 * Adds `needs_verification` when action is needed only because the connecting account isn't
	 * a verified owner of a property that still exists, so the frontend can offer to verify the
	 * site instead of asking for a different property.
	 *
	 * @param string $state One of the self::STATE_* constants.
	 *
	 * @return array
	 */
	private function build_status_payload( string $state ): array {
		$payload = [ 'status' => $state ];

		if ( self::STATE_CONNECTED === $state ) {
			$payload['site_url'] = $this->get_connection_data()['property'];
		}

		if ( self::STATE_ACTION_NEEDED === $state && $this->property_needs_verification ) {
			$payload['needs_verification'] = true;
		}

		return $payload;
	}

	/**
	 * Get the Search Console connection URL.
	 *
	 * Unlike YouTube (`google/connection/youtube`), Search Console has no
	 * dedicated connection endpoint of its own — Woo shares the Merchant
	 * Center/Ads connection endpoint here, and Search Console's `webmasters`
	 * scope is layered onto it as an additional OAuth scope instead.
	 *
	 * @return string
	 */
	protected function get_connection_url(): string {
		return "{$this->container->get( 'connect_server_root' )}google/connection/google-mc";
	}
}
