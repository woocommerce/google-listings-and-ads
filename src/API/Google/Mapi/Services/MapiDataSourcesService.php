<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MapiPaths;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiException;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\TransientsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\TransientsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\TransientsInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Class MapiDataSourcesService
 *
 * Resolves the plugin's data sources: the product data source per (contentLanguage,
 * feedLabel) pair and the promotion data source per (contentLanguage, targetCountry)
 * pair. Both flavours share one discover-or-create routine parameterised by a type
 * descriptor; they differ only in the data source field, the secondary identity field,
 * and the cache-key prefix. Reuses an existing matching data source when one is already
 * on the merchant, otherwise creates one. Resolved names are cached in options.
 * Resolution is lazy: the first write into a given market triggers the lookup/create.
 * A cached name is re-checked against the account at most once per VERIFY_TTL, so steady
 * state costs a couple of dataSources.get calls per data source per day, not one per request.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services
 */
class MapiDataSourcesService implements OptionsAwareInterface, TransientsAwareInterface {

	use OptionsAwareTrait;
	use TransientsAwareTrait;

	/** Display name prefix used when creating the plugin's data sources. */
	public const DATA_SOURCE_DISPLAY_NAME = 'Google for WooCommerce';

	/** Descriptor for the primary product data source. */
	private const PRODUCT_SOURCE = [
		'source_field'            => 'primaryProductDataSource',
		'match_field'             => 'feedLabel',
		// Namespaced (was '') to invalidate resolutions cached before the resolver began adopting
		// and renaming a pre-existing primary source (e.g. the legacy "Content API" one), so the
		// one-time rename runs on existing installs.
		'cache_prefix'            => 'product|',
		// Only a primaryProductDataSource has a `destinations` field in the Merchant API,
		// so only product creation requests online-only destinations.
		'set_online_destinations' => true,
		// A primary source with no contentLanguage and no feedLabel accepts products of any
		// language and feed label, so it can stand in for a pair with no source of its own.
		'allow_catch_all'         => true,
	];

	/** Descriptor for the promotion data source. */
	private const PROMOTION_SOURCE = [
		'source_field' => 'promotionDataSource',
		'match_field'  => 'targetCountry',
		'cache_prefix' => 'promotion|',
	];

	/**
	 * Language codes Google stores under a different code in a data source's contentLanguage: a
	 * source created with `he` (Hebrew) is listed as `iw`, and one created with `nb` (Norwegian
	 * Bokmal) as `no`. Without this, the plugin's own source never matches once its cached name
	 * is gone (e.g. after a Merchant Center reconnect), and another one is created.
	 */
	private const RELABELLED_LANGUAGES = [
		'he' => 'iw',
		'nb' => 'no',
	];

	/**
	 * Destinations requested on a newly created product data source. Without an explicit
	 * `destinations` list, Google inherits the account's local-inventory participation at
	 * creation time, which can produce a local-only source (see is_local_only_product_source()).
	 * Matches the marketing methods of the plugin's historical "Content API" source.
	 */
	private const ONLINE_PRODUCT_DESTINATIONS = [ 'SHOPPING_ADS', 'FREE_LISTINGS' ];

	/**
	 * Destination lists tried in order when creating a product data source. Google rejects the
	 * whole request when the account can't use one of the requested destinations (e.g. an account
	 * without free listings gets "Destinations of the data source are invalid: ORGANIC_EXPERIENCES"),
	 * so each rejection falls back to a narrower list. There is deliberately no final attempt
	 * without destinations: that is what produced local-only sources (see
	 * is_local_only_product_source()), and an account rejecting even SHOPPING_ADS would likely get
	 * one, which channel-mismatch recovery can't repair.
	 */
	private const PRODUCT_DESTINATION_FALLBACKS = [ self::ONLINE_PRODUCT_DESTINATIONS, [ 'SHOPPING_ADS' ] ];

	/** Destinations that only serve local (not online) product listings. */
	private const LOCAL_PRODUCT_DESTINATIONS = [ 'LOCAL_INVENTORY_ADS', 'FREE_LOCAL_LISTINGS' ];

	/**
	 * Every destination known to serve online products, used as positive evidence that a source
	 * is not local-only. Deliberately wider than ONLINE_PRODUCT_DESTINATIONS, which is the
	 * narrower set the plugin *requests* when creating a source: a source the merchant set up
	 * themselves may serve online products through a destination the plugin would never ask for.
	 *
	 * Detection matches against this list rather than treating "not local" as online, so a
	 * destination Google adds in future is not silently read as proof of online capability.
	 * Erring toward local-only costs one redundant data source; erring the other way re-adopts
	 * an unusable source and kills product sync outright.
	 */
	private const ONLINE_CAPABLE_DESTINATIONS = [ 'SHOPPING_ADS', 'FREE_LISTINGS', 'DISPLAY_ADS', 'YOUTUBE_SHOPPING' ];

	/**
	 * Minimum time between forced recreations of the same (contentLanguage, feedLabel) pair's
	 * product data source (see recreate_data_source_for()), so a pair whose fresh source keeps
	 * mismatching cannot accumulate an unbounded number of duplicate sources across repeated
	 * batches within one sync, or across concurrent batches racing each other. A day caps this at
	 * one new source per pair per day rather than one per hour: slow enough that an unconfirmed
	 * destinations-doesn't-fix-it scenario stays a minor nuisance over weeks rather than a flood.
	 */
	private const RECREATE_RATE_LIMIT = DAY_IN_SECONDS;

	/**
	 * How long a pair whose data source create was rejected by Google (a non-retryable 4xx) is
	 * failed straight from the stored rejection rather than retried against the API, so a market
	 * Google won't accept doesn't re-issue the same doomed create on every batch.
	 */
	private const FAILED_SOURCE_COOLDOWN = DAY_IN_SECONDS;

	/**
	 * How long a confirmed data source is trusted before its cached name is checked again.
	 * A deleted or local-only source is also recovered by the product insert retry, and a
	 * source's input type is fixed at creation, so this only bounds how long unchanged products
	 * (skipped by hash, so never inserted) can wait for a re-resolve after a deletion.
	 */
	private const VERIFY_TTL = 12 * HOUR_IN_SECONDS;

	/** @var MerchantApiClient */
	protected $client;

	/**
	 * Resource names this request uses without a dataSources.get: confirmed now or within
	 * VERIFY_TTL, or kept after a non-404 check error.
	 *
	 * @var array<string, true>
	 */
	private $verified_data_sources = [];

	/**
	 * MapiDataSourcesService constructor.
	 *
	 * @param MerchantApiClient $client
	 */
	public function __construct( MerchantApiClient $client ) {
		$this->client = $client;
	}

	/**
	 * Return the resource name of the primary product data source for the given
	 * (contentLanguage, feedLabel) pair. Discovers or creates one as needed and
	 * caches the result.
	 *
	 * @param string $content_language Language code.
	 * @param string $feed_label       Feed label.
	 *
	 * @return string Data source resource name.
	 * @throws MerchantApiException On a non-2xx MAPI response.
	 */
	public function ensure_data_source_for( string $content_language, string $feed_label ): string {
		return $this->ensure_data_source( self::PRODUCT_SOURCE, $content_language, $feed_label );
	}

	/**
	 * Return the resource name of the promotion data source for the given
	 * (contentLanguage, targetCountry) pair. Discovers or creates one as needed
	 * and caches the result.
	 *
	 * @param string $content_language Language code.
	 * @param string $target_country   Target country code.
	 *
	 * @return string Data source resource name.
	 * @throws MerchantApiException On a non-2xx MAPI response.
	 */
	public function ensure_promotion_data_source_for( string $content_language, string $target_country ): string {
		return $this->ensure_data_source( self::PROMOTION_SOURCE, $content_language, $target_country );
	}

	/**
	 * Return (from cache, else discover, else create) the resource name of the data
	 * source of the given type for a (contentLanguage, match) pair.
	 *
	 * @param array  $type             One of the *_SOURCE descriptors.
	 * @param string $content_language Language code.
	 * @param string $match_value      Secondary identity value (feed label or target country).
	 *
	 * @return string Data source resource name.
	 * @throws MerchantApiException On a non-2xx MAPI response.
	 */
	private function ensure_data_source( array $type, string $content_language, string $match_value ): string {
		$cache_key = $type['cache_prefix'] . $content_language . '|' . $match_value;
		$name      = $this->get_cached_source( $cache_key );

		if ( null !== $name ) {
			if ( $this->is_recently_verified( $name ) || $this->verify_cached_source( $type, $name ) ) {
				return $name;
			}

			// The cached data source is gone, or it turns out to be unusable (non-API input type,
			// or local-only): drop it and re-resolve below.
			$cache = (array) $this->options->get( OptionsInterface::MAPI_DATA_SOURCES, [] );
			unset( $cache[ $cache_key ] );
			$this->options->update( OptionsInterface::MAPI_DATA_SOURCES, $cache );
		}

		$this->throw_if_cooling_down( $cache_key );

		$name     = '';
		$existing = $this->find_existing_data_source( $type, $content_language, $match_value );

		if ( null === $existing ) {
			try {
				$name = $this->create_data_source( $type, $content_language, $match_value );
			} catch ( MerchantApiException $exception ) {
				// Google rejects a create that conflicts with a source it already holds (e.g. one
				// created by a concurrent batch), so list once more and adopt it if it's there now.
				$existing = $this->is_failed_precondition( $exception )
					? $this->find_existing_data_source( $type, $content_language, $match_value )
					: null;

				if ( null === $existing ) {
					$this->record_failed_source( $cache_key, $exception );
					throw $exception;
				}
			}
		}

		if ( null !== $existing ) {
			// A catch-all source is shared by every pair without a source of its own, so it is
			// used as-is rather than renamed after this pair.
			$name = $this->is_catch_all_source( $type, $existing )
				? $existing['name']
				: $this->adopt_data_source( $existing, $content_language, $match_value );
		}

		$this->clear_failed_source( $cache_key );

		return $this->cache_resolved_source( $type, $content_language, $match_value, $name );
	}

	/**
	 * Fail a pair straight from its stored create rejection while it is within
	 * FAILED_SOURCE_COOLDOWN, without calling the API (see record_failed_source()).
	 *
	 * @param string $cache_key
	 *
	 * @throws MerchantApiException Rebuilt from the stored rejection, while cooling down.
	 */
	private function throw_if_cooling_down( string $cache_key ): void {
		$failed = (array) $this->options->get( OptionsInterface::MAPI_FAILED_DATA_SOURCES, [] );

		if ( ! isset( $failed[ $cache_key ] ) ) {
			return;
		}

		$entry = (array) $failed[ $cache_key ];

		if ( ( time() - (int) ( $entry['time'] ?? 0 ) ) >= self::FAILED_SOURCE_COOLDOWN ) {
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The body is Google's stored rejection response, passed through as data and escaped where it's displayed.
		throw new MerchantApiException( (int) ( $entry['status'] ?? 400 ), (array) ( $entry['body'] ?? [] ), __METHOD__ );
	}

	/**
	 * Store a rejected create so the pair cools down (see throw_if_cooling_down()), and log the
	 * rejection. Only a non-retryable 4xx is stored: a 429 or 5xx is transient, so the next batch
	 * retries the create as usual. While cooling down, the create isn't logged again, but each
	 * rethrown exception still fires `woocommerce_gla_mc_client_exception`.
	 *
	 * @param string               $cache_key
	 * @param MerchantApiException $exception The create rejection.
	 */
	private function record_failed_source( string $cache_key, MerchantApiException $exception ): void {
		if ( $exception->is_retryable() ) {
			return;
		}

		$failed               = (array) $this->options->get( OptionsInterface::MAPI_FAILED_DATA_SOURCES, [] );
		$failed[ $cache_key ] = [
			'time'   => time(),
			'status' => $exception->get_http_status(),
			'body'   => $exception->get_response_body(),
		];
		$this->options->update( OptionsInterface::MAPI_FAILED_DATA_SOURCES, $failed );

		do_action(
			'woocommerce_gla_error',
			sprintf(
				'Data source %s could not be created: %s. Not retrying for %d seconds.',
				$cache_key,
				$exception->getMessage(),
				self::FAILED_SOURCE_COOLDOWN
			),
			__METHOD__
		);
	}

	/**
	 * Remove a pair's stored create rejection once it resolves to a data source.
	 *
	 * @param string $cache_key
	 */
	private function clear_failed_source( string $cache_key ): void {
		$failed = (array) $this->options->get( OptionsInterface::MAPI_FAILED_DATA_SOURCES, [] );

		if ( ! isset( $failed[ $cache_key ] ) ) {
			return;
		}

		unset( $failed[ $cache_key ] );
		$this->options->update( OptionsInterface::MAPI_FAILED_DATA_SOURCES, $failed );
	}

	/**
	 * Whether a MAPI rejection is a FAILED_PRECONDITION, e.g. Google's
	 * INVALID_STATE_PRIMARY_DATA_SOURCE_UPDATE when a create conflicts with an existing source.
	 *
	 * @param MerchantApiException $exception
	 *
	 * @return bool
	 */
	private function is_failed_precondition( MerchantApiException $exception ): bool {
		return 'FAILED_PRECONDITION' === ( $exception->get_response_body()['error']['status'] ?? '' );
	}

	/**
	 * Force-create a fresh product data source for the given (contentLanguage, feedLabel) pair,
	 * bypassing discovery entirely, and cache it in place of whatever was cached before.
	 *
	 * Used to recover from a channel-mismatch 400 (see is_channel_mismatch_failure()): unlike a
	 * "data source not found" 404, simply forgetting the cache and re-resolving would deterministically
	 * re-list and re-adopt the exact same source, since is_unusable_data_source() cannot detect it
	 * as local-only from this response shape (see is_local_only_product_source()). Creating a fresh
	 * source with explicit online destinations is the only response-shape-independent way to make
	 * forward progress.
	 *
	 * Rate-limited per pair (see RECREATE_RATE_LIMIT): if a fresh source was already forced for
	 * this pair recently and may still be mismatching, creating yet another one would only
	 * accumulate orphaned duplicates without fixing anything. Within the window, null is returned
	 * and the repeat failure is logged instead, so the caller skips the retry rather than sending
	 * it against the source that just produced the mismatch.
	 *
	 * The rate-limit mark is written before the create call, not after: marking after would leave
	 * the whole network round-trip as the race window, letting two concurrent batches for the same
	 * pair both pass the check and both create a source. A failed create clears the mark before
	 * rethrowing, so one failed attempt doesn't lock the pair out for the rest of the window.
	 *
	 * @param string $content_language Language code.
	 * @param string $feed_label       Feed label.
	 *
	 * @return string|null The freshly created data source resource name, or null when rate-limited.
	 * @throws MerchantApiException On a non-2xx MAPI response.
	 */
	public function recreate_data_source_for( string $content_language, string $feed_label ): ?string {
		$cache_key = self::PRODUCT_SOURCE['cache_prefix'] . $content_language . '|' . $feed_label;

		if ( $this->recently_recreated( $cache_key ) ) {
			do_action(
				'woocommerce_gla_error',
				sprintf(
					'Channel-mismatch recovery for data source %s was already attempted within the last %d seconds; not creating another source until that window passes.',
					$cache_key,
					self::RECREATE_RATE_LIMIT
				),
				__METHOD__
			);

			return null;
		}

		$this->mark_recreated( $cache_key );

		try {
			$name = $this->create_data_source( self::PRODUCT_SOURCE, $content_language, $feed_label );
		} catch ( MerchantApiException $exception ) {
			$this->clear_recreated_mark( $cache_key );
			throw $exception;
		}

		return $this->cache_resolved_source( self::PRODUCT_SOURCE, $content_language, $feed_label, $name );
	}

	/**
	 * Whether a fresh source was already force-created for this cache key within
	 * RECREATE_RATE_LIMIT seconds (see recreate_data_source_for()).
	 *
	 * @param string $cache_key
	 *
	 * @return bool
	 */
	private function recently_recreated( string $cache_key ): bool {
		$recreated_at = (array) $this->options->get( OptionsInterface::MAPI_RECREATED_DATA_SOURCES, [] );

		if ( ! isset( $recreated_at[ $cache_key ] ) ) {
			return false;
		}

		return ( time() - (int) $recreated_at[ $cache_key ] ) < self::RECREATE_RATE_LIMIT;
	}

	/**
	 * Record that a fresh source is being force-created for this cache key, for the
	 * recently_recreated() rate limit. Written before the create call so the race window is the
	 * two option reads/writes here, not the network round-trip of the create itself.
	 *
	 * @param string $cache_key
	 */
	private function mark_recreated( string $cache_key ): void {
		$recreated_at               = (array) $this->options->get( OptionsInterface::MAPI_RECREATED_DATA_SOURCES, [] );
		$recreated_at[ $cache_key ] = time();
		$this->options->update( OptionsInterface::MAPI_RECREATED_DATA_SOURCES, $recreated_at );
	}

	/**
	 * Undo mark_recreated() when the create it was guarding fails, so a transient MAPI error
	 * doesn't lock the pair out of recovery for the rest of the rate-limit window.
	 *
	 * @param string $cache_key
	 */
	private function clear_recreated_mark( string $cache_key ): void {
		$recreated_at = (array) $this->options->get( OptionsInterface::MAPI_RECREATED_DATA_SOURCES, [] );

		if ( ! isset( $recreated_at[ $cache_key ] ) ) {
			return;
		}

		unset( $recreated_at[ $cache_key ] );
		$this->options->update( OptionsInterface::MAPI_RECREATED_DATA_SOURCES, $recreated_at );
	}

	/**
	 * Write a resolved data source name into the option cache and mark it verified for VERIFY_TTL,
	 * so a repeat resolution of the same pair does not re-issue a dataSources.get.
	 *
	 * @param array  $type             One of the *_SOURCE descriptors.
	 * @param string $content_language Language code.
	 * @param string $match_value      Secondary identity value (feed label or target country).
	 * @param string $name             The resolved data source resource name.
	 *
	 * @return string $name, unchanged, so callers can return the result of this call directly.
	 */
	private function cache_resolved_source( array $type, string $content_language, string $match_value, string $name ): string {
		$cache_key = $type['cache_prefix'] . $content_language . '|' . $match_value;
		$cache     = (array) $this->options->get( OptionsInterface::MAPI_DATA_SOURCES, [] );

		$cache[ $cache_key ] = $name;
		$this->options->update( OptionsInterface::MAPI_DATA_SOURCES, $cache );

		// Just observed on the account (discovered or created), so it exists without a further request.
		$this->mark_verified( $name );

		return $name;
	}

	/**
	 * Whether a cached data source resource name is still safe to use: it exists on the account
	 * and is not unusable for writes (see is_unusable_data_source()).
	 *
	 * Only a 404 proves absence, so any other error (auth, transient 5xx) keeps the cached name:
	 * discarding it there would force a needless list-or-create, and a genuinely missing source
	 * still surfaces on the insert that follows. Such an error skips the check for the rest of
	 * this request only; just a successful get of a usable source is recorded for VERIFY_TTL.
	 *
	 * @param array  $type One of the *_SOURCE descriptors.
	 * @param string $name Data source resource name.
	 *
	 * @return bool
	 */
	private function verify_cached_source( array $type, string $name ): bool {
		try {
			$source = $this->client->get( sprintf( '%s/%s', MapiPaths::DATASOURCES, $name ) );
		} catch ( MerchantApiException $exception ) {
			if ( 404 === $exception->get_http_status() ) {
				return false;
			}

			$this->verified_data_sources[ $name ] = true;
			return true;
		}

		if ( $this->is_unusable_data_source( $type, $source ) ) {
			return false;
		}

		$this->mark_verified( $name );
		return true;
	}

	/**
	 * Whether a data source was confirmed to exist during this request or within VERIFY_TTL.
	 *
	 * @param string $name Data source resource name.
	 *
	 * @return bool
	 */
	private function is_recently_verified( string $name ): bool {
		if ( isset( $this->verified_data_sources[ $name ] ) ) {
			return true;
		}

		$verified_at = $this->get_verified_timestamps()[ $name ] ?? 0;
		if ( $verified_at > time() - self::VERIFY_TTL ) {
			$this->verified_data_sources[ $name ] = true;
			return true;
		}

		return false;
	}

	/**
	 * Record that a data source was just confirmed to exist, for this request and for VERIFY_TTL.
	 * Expired entries are pruned on each write so the transient does not grow.
	 *
	 * @param string $name Data source resource name.
	 */
	private function mark_verified( string $name ): void {
		$this->verified_data_sources[ $name ] = true;

		$now        = time();
		$timestamps = array_filter(
			$this->get_verified_timestamps(),
			static function ( $verified_at ) use ( $now ): bool {
				return (int) $verified_at > $now - self::VERIFY_TTL;
			}
		);

		$timestamps[ $name ] = $now;
		$this->transients->set( TransientsInterface::MAPI_DATA_SOURCES_VERIFIED, $timestamps, self::VERIFY_TTL );
	}

	/**
	 * Drop a data source's verification, so the next cache hit checks it against the account.
	 *
	 * @param string $name Data source resource name.
	 */
	private function unmark_verified( string $name ): void {
		unset( $this->verified_data_sources[ $name ] );

		$timestamps = $this->get_verified_timestamps();
		if ( ! isset( $timestamps[ $name ] ) ) {
			return;
		}

		unset( $timestamps[ $name ] );
		$this->transients->set( TransientsInterface::MAPI_DATA_SOURCES_VERIFIED, $timestamps, self::VERIFY_TTL );
	}

	/**
	 * When each data source was last confirmed to exist, keyed by resource name.
	 *
	 * @return array<string, int>
	 */
	private function get_verified_timestamps(): array {
		return (array) $this->transients->get( TransientsInterface::MAPI_DATA_SOURCES_VERIFIED, [] );
	}

	/**
	 * Whether a data source can never be adopted or trusted as the plugin's data source, because
	 * MAPI item inserts into it are permanently rejected. Composes every known disqualifying
	 * property found in production so far:
	 *  - a non-API input type (400 "the data source must have an API input type"), or
	 *  - (product sources only) local-only, per is_local_only_product_source() (400 "The provided
	 *    data source channel does not match product channel").
	 *
	 * @param array $type   One of the *_SOURCE descriptors.
	 * @param array $source A data source, as returned by the MAPI.
	 *
	 * @return bool
	 */
	private function is_unusable_data_source( array $type, array $source ): bool {
		if ( $this->is_non_api_source( $source ) ) {
			return true;
		}

		$descriptor = $source[ $type['source_field'] ] ?? null;

		return is_array( $descriptor ) && $this->is_local_only_product_source( $descriptor );
	}

	/**
	 * Whether a data source (as returned by the MAPI) cannot accept API item writes: an insert
	 * into it is rejected with a 400 ("the data source must have an API input type. API data
	 * sources cannot have a fileInput field set").
	 *
	 * Checked via the `input` field first, since that's the field Google's own rejection message
	 * names directly: any value other than `API` (e.g. `UI`, `AUTOFEED`) is non-API, whether or
	 * not the source also happens to carry a `fileInput` payload. `fileInput` alone is kept as a
	 * fallback for responses that omit `input`.
	 *
	 * @param array $data_source A data source, as returned by the MAPI.
	 *
	 * @return bool
	 */
	private function is_non_api_source( array $data_source ): bool {
		if ( isset( $data_source['input'] ) ) {
			return 'API' !== $data_source['input'];
		}

		return ! empty( $data_source['fileInput'] ) && is_array( $data_source['fileInput'] );
	}

	/**
	 * Whether a primaryProductDataSource/promotionDataSource descriptor is local-only: MAPI item
	 * inserts into such a source are rejected with a 400 ("The provided data source channel does
	 * not match product channel"), so it can never be adopted or trusted as the plugin's product
	 * data source. Always false for a promotion descriptor, since PromotionDataSource has neither
	 * a legacyLocal flag nor a destinations list.
	 *
	 * A descriptor is local-only when either:
	 *  - its legacyLocal flag is set (Google's own "only targets local destinations" marker), or
	 *  - it has an explicit destinations list in which a local destination is enabled and no
	 *    destination known to serve online products (ONLINE_CAPABLE_DESTINATIONS) is enabled.
	 *    An enabled destination in neither list is no evidence either way, so it is ignored
	 *    rather than read as online.
	 *
	 * An absent or empty destinations list is not treated as local-only: Google's inference in
	 * that case is unobservable from this response, and every existing (non-local) data source in
	 * this service's own test fixtures omits it, so treating absence as local-only would make the
	 * resolver reject sources it currently adopts correctly.
	 *
	 * @param array $descriptor The primaryProductDataSource/promotionDataSource object of a data source.
	 *
	 * @return bool
	 */
	private function is_local_only_product_source( array $descriptor ): bool {
		if ( ! empty( $descriptor['legacyLocal'] ) ) {
			return true;
		}

		$destinations = $descriptor['destinations'] ?? [];
		if ( ! is_array( $destinations ) || empty( $destinations ) ) {
			return false;
		}

		$online_enabled = false;
		$local_enabled  = false;

		foreach ( $destinations as $destination ) {
			if ( 'ENABLED' !== ( $destination['state'] ?? '' ) ) {
				continue;
			}

			$name = $destination['destination'] ?? '';

			if ( in_array( $name, self::LOCAL_PRODUCT_DESTINATIONS, true ) ) {
				$local_enabled = true;
			} elseif ( in_array( $name, self::ONLINE_CAPABLE_DESTINATIONS, true ) ) {
				$online_enabled = true;
			}
		}

		return $local_enabled && ! $online_enabled;
	}

	/**
	 * Return the cached product data source for a (contentLanguage, feedLabel) pair, if one is
	 * cached. Reads the option cache only: no API call, no verification, and nothing is created.
	 *
	 * @since 3.12.0
	 *
	 * @param string $content_language Language code.
	 * @param string $feed_label       Feed label.
	 *
	 * @return string|null Data source resource name, or null when the pair has none cached.
	 */
	public function get_cached_data_source_for( string $content_language, string $feed_label ): ?string {
		return $this->get_cached_source( self::PRODUCT_SOURCE['cache_prefix'] . $content_language . '|' . $feed_label );
	}

	/**
	 * Read a data source from the option cache.
	 *
	 * @param string $cache_key Cache key, e.g. "product|en|US".
	 *
	 * @return string|null Data source resource name, or null when none is cached under the key.
	 */
	private function get_cached_source( string $cache_key ): ?string {
		$cache = (array) $this->options->get( OptionsInterface::MAPI_DATA_SOURCES, [] );

		return isset( $cache[ $cache_key ] ) && '' !== $cache[ $cache_key ] ? (string) $cache[ $cache_key ] : null;
	}

	/**
	 * Drop the cached product data source for a (contentLanguage, feedLabel) pair, so the next
	 * ensure_data_source_for() call re-resolves it. Used to recover from a product insert
	 * rejected with "data source not found".
	 *
	 * @param string $content_language Language code.
	 * @param string $feed_label       Feed label.
	 */
	public function forget_data_source_for( string $content_language, string $feed_label ): void {
		$this->forget_data_source( self::PRODUCT_SOURCE, $content_language, $feed_label );
	}

	/**
	 * Drop the cached promotion data source for a (contentLanguage, targetCountry) pair, so the
	 * next ensure_promotion_data_source_for() call re-resolves it.
	 *
	 * @param string $content_language Language code.
	 * @param string $target_country   Target country code.
	 */
	public function forget_promotion_data_source_for( string $content_language, string $target_country ): void {
		$this->forget_data_source( self::PROMOTION_SOURCE, $content_language, $target_country );
	}

	/**
	 * Drop every recorded verification, so the next cache hit of each data source is checked
	 * against the account again. For manual diagnostics that must reflect the account's current
	 * state, not a check up to VERIFY_TTL old. Cached names are kept.
	 *
	 * @since 3.11.0
	 */
	public function clear_verifications(): void {
		$this->verified_data_sources = [];
		$this->transients->delete( TransientsInterface::MAPI_DATA_SOURCES_VERIFIED );
	}

	/**
	 * Drop a cached data source from the option cache and its verification.
	 *
	 * @param array  $type             One of the *_SOURCE descriptors.
	 * @param string $content_language Language code.
	 * @param string $match_value      Secondary identity value (feed label or target country).
	 */
	private function forget_data_source( array $type, string $content_language, string $match_value ): void {
		$cache_key = $type['cache_prefix'] . $content_language . '|' . $match_value;
		$cache     = (array) $this->options->get( OptionsInterface::MAPI_DATA_SOURCES, [] );

		if ( ! isset( $cache[ $cache_key ] ) ) {
			return;
		}

		$name = (string) $cache[ $cache_key ];
		unset( $cache[ $cache_key ] );
		$this->options->update( OptionsInterface::MAPI_DATA_SOURCES, $cache );
		$this->unmark_verified( $name );
	}

	/**
	 * Whether a failure is a "data source not found" rejection: a 404 whose message names the
	 * data source. A write cannot 404 on the item it is creating, so a 404 is the data source.
	 *
	 * @param mixed $failure
	 *
	 * @return bool
	 */
	public static function is_missing_data_source_failure( $failure ): bool {
		if ( ! $failure instanceof MerchantApiException || 404 !== $failure->get_http_status() ) {
			return false;
		}

		$message = $failure->getMessage();

		return false !== stripos( $message, 'data source' ) || false !== stripos( $message, 'datasource' );
	}

	/**
	 * Whether a failure is a channel-mismatch rejection: a 400 whose message reports that the
	 * data source's channel does not match the product's. This is the failure this whole service
	 * exists to prevent (see is_local_only_product_source()), but a source whose response omits
	 * both legacyLocal and destinations cannot be detected as local-only in advance — this is the
	 * fallback signal for that narrower case, discovered only once Google's own insert validation
	 * rejects it.
	 *
	 * @param mixed $failure
	 *
	 * @return bool
	 */
	public static function is_channel_mismatch_failure( $failure ): bool {
		if ( ! $failure instanceof MerchantApiException || 400 !== $failure->get_http_status() ) {
			return false;
		}

		return false !== stripos( $failure->getMessage(), 'does not match product channel' );
	}

	/**
	 * Whether a failure is a rejection of the requested destinations: a 400 whose message starts
	 * with the destinations field path, e.g. "[primaryProductDataSource.destinations] Destinations
	 * of the data source are invalid: ORGANIC_EXPERIENCES." for an account that can't use free
	 * listings. Matching the field path keeps other 400s that merely mention destinations from
	 * triggering a retry.
	 *
	 * @param MerchantApiException $failure
	 *
	 * @return bool
	 */
	private static function is_invalid_destinations_failure( MerchantApiException $failure ): bool {
		return 400 === $failure->get_http_status()
			&& false !== stripos( $failure->getMessage(), '[primaryProductDataSource.destinations]' );
	}

	/**
	 * The displayName the plugin gives its own data sources, used when creating one and when
	 * adopting a pre-existing primary source, so a source fed by the plugin is labelled
	 * consistently in Merchant Center regardless of how it was originally created.
	 *
	 * @param string $content_language
	 * @param string $match_value
	 *
	 * @return string
	 */
	private function build_display_name( string $content_language, string $match_value ): string {
		return sprintf( '%s (%s/%s)', self::DATA_SOURCE_DISPLAY_NAME, $content_language, $match_value );
	}

	/**
	 * List existing data sources and return the one of the given type matching the
	 * (contentLanguage, match) pair, if any. A matching source that is unusable for writes (see
	 * is_unusable_data_source()) — e.g. a non-API input type, or a local-only product source — is
	 * skipped rather than adopted: a new API source is created instead, and the unusable one is
	 * left in place (cleaning it up is out of scope for this resolver).
	 *
	 * When no source matches exactly, one listed under the code Google relabels the language to
	 * (see RELABELLED_LANGUAGES) is returned. An account can hold several of those, so the one
	 * with the plugin's display name for the pair goes first: inserts went there.
	 *
	 * When there is none either and the type allows it (product sources only), the first
	 * usable catch-all source (see is_catch_all_source()) is returned instead, so a pair whose
	 * own source can't be created still syncs into the account's existing primary source.
	 *
	 * @param array  $type             One of the *_SOURCE descriptors.
	 * @param string $content_language Language code.
	 * @param string $match_value      Secondary identity value (feed label or target country).
	 *
	 * @return array|null The matched data source, or null when none matches.
	 * @throws MerchantApiException On a non-2xx MAPI response.
	 */
	private function find_existing_data_source( array $type, string $content_language, string $match_value ): ?array {
		$page_token          = '';
		$catch_all           = null;
		$relabelled          = null;
		$relabelled_language = self::RELABELLED_LANGUAGES[ $content_language ] ?? null;
		$display_name        = $this->build_display_name( $content_language, $match_value );

		do {
			$response = $this->client->get( $this->build_list_path( $page_token ) );

			foreach ( $response['dataSources'] ?? [] as $source ) {
				$descriptor = $source[ $type['source_field'] ] ?? null;
				if ( ! is_array( $descriptor ) || ! isset( $source['name'] ) ) {
					continue;
				}

				if (
					$content_language === ( $descriptor['contentLanguage'] ?? '' )
					&& $match_value === ( $descriptor[ $type['match_field'] ] ?? '' )
				) {
					if ( $this->is_unusable_data_source( $type, $source ) ) {
						continue;
					}

					return $source;
				}

				if (
					null !== $relabelled_language
					&& $relabelled_language === ( $descriptor['contentLanguage'] ?? '' )
					&& $match_value === ( $descriptor[ $type['match_field'] ] ?? '' )
					&& ! $this->is_unusable_data_source( $type, $source )
				) {
					if (
						null === $relabelled
						|| ( $display_name === ( $source['displayName'] ?? '' ) && $display_name !== ( $relabelled['displayName'] ?? '' ) )
					) {
						$relabelled = $source;
					}
					continue;
				}

				if (
					null === $catch_all
					&& $this->is_catch_all_source( $type, $source )
					&& ! $this->is_unusable_data_source( $type, $source )
				) {
					$catch_all = $source;
				}
			}

			$page_token = $response['nextPageToken'] ?? '';
		} while ( '' !== $page_token );

		return $relabelled ?? $catch_all;
	}

	/**
	 * Whether a data source is a catch-all for the given type: a primary product source with no
	 * contentLanguage and no feedLabel, which accepts products of any language and feed label.
	 * Always false for a type that doesn't allow catch-all sources (promotions).
	 *
	 * @param array $type   One of the *_SOURCE descriptors.
	 * @param array $source A data source, as returned by the MAPI.
	 *
	 * @return bool
	 */
	private function is_catch_all_source( array $type, array $source ): bool {
		if ( empty( $type['allow_catch_all'] ) ) {
			return false;
		}

		$descriptor = $source[ $type['source_field'] ] ?? null;

		return is_array( $descriptor )
			&& '' === ( $descriptor['contentLanguage'] ?? '' )
			&& '' === ( $descriptor[ $type['match_field'] ] ?? '' );
	}

	/**
	 * Adopt a pre-existing data source: when its displayName differs (e.g. a legacy "Content API"
	 * source), rename it to the plugin's name so its products stay in place and are re-attributed
	 * to the Merchant API in Merchant Center rather than duplicated into a new source. A failed
	 * rename is logged and swallowed rather than propagated, so a transient MAPI error doesn't
	 * fail the sync for an otherwise-usable data source.
	 *
	 * @param array  $source           The matched data source.
	 * @param string $content_language Language code.
	 * @param string $match_value      Secondary identity value (feed label or target country).
	 *
	 * @return string The data source resource name.
	 */
	private function adopt_data_source( array $source, string $content_language, string $match_value ): string {
		$display_name = $this->build_display_name( $content_language, $match_value );

		if ( $display_name !== ( $source['displayName'] ?? '' ) ) {
			try {
				$this->client->patch(
					sprintf( '%s/%s?updateMask=displayName', MapiPaths::DATASOURCES, $source['name'] ),
					[ 'displayName' => $display_name ]
				);
			} catch ( MerchantApiException $exception ) {
				do_action(
					'woocommerce_gla_error',
					sprintf(
						'Failed to rename data source %s to "%s": %s',
						$source['name'],
						$display_name,
						$exception->getMessage()
					),
					__METHOD__
				);
			}
		}

		return $source['name'];
	}

	/**
	 * Build the resource path for listing data sources.
	 *
	 * @param string $page_token
	 *
	 * @return string
	 */
	private function build_list_path( string $page_token ): string {
		$path = sprintf(
			'%s/accounts/%s/dataSources',
			MapiPaths::DATASOURCES,
			$this->options->get_merchant_id()
		);

		if ( '' !== $page_token ) {
			$path .= '?pageToken=' . rawurlencode( $page_token );
		}

		return $path;
	}

	/**
	 * Create a new data source of the given type for the (contentLanguage, match) pair.
	 *
	 * @param array  $type             One of the *_SOURCE descriptors.
	 * @param string $content_language Language code.
	 * @param string $match_value      Secondary identity value (feed label or target country).
	 *
	 * @return string The created data source resource name.
	 * @throws MerchantApiException On a non-2xx MAPI response.
	 */
	private function create_data_source( array $type, string $content_language, string $match_value ): string {
		if ( empty( $type['set_online_destinations'] ) ) {
			return $this->post_data_source( $type, $content_language, $match_value, null );
		}

		// Without an explicit destinations list, Google inherits the account's local-inventory
		// participation at creation time, which can produce a local-only source (see
		// is_local_only_product_source()). Requesting online destinations prevents that, but an
		// account that can't use one of them rejects the request, so narrower lists are tried next.
		$fallbacks    = self::PRODUCT_DESTINATION_FALLBACKS;
		$destinations = array_shift( $fallbacks );

		foreach ( $fallbacks as $next ) {
			try {
				return $this->post_data_source( $type, $content_language, $match_value, $destinations );
			} catch ( MerchantApiException $exception ) {
				if ( ! self::is_invalid_destinations_failure( $exception ) ) {
					throw $exception;
				}

				do_action(
					'woocommerce_gla_error',
					sprintf(
						'Data source destinations [%s] were rejected for %s|%s, retrying with [%s]: %s',
						implode( ', ', $destinations ),
						$content_language,
						$match_value,
						implode( ', ', $next ),
						$exception->getMessage()
					),
					__METHOD__
				);

				$destinations = $next;
			}
		}

		try {
			return $this->post_data_source( $type, $content_language, $match_value, $destinations );
		} catch ( MerchantApiException $exception ) {
			if ( self::is_invalid_destinations_failure( $exception ) ) {
				$tried = array_map(
					static function ( array $destination_list ): string {
						return '[' . implode( ', ', $destination_list ) . ']';
					},
					self::PRODUCT_DESTINATION_FALLBACKS
				);

				do_action(
					'woocommerce_gla_error',
					sprintf(
						'Google rejected every destination list tried for data source %s|%s (%s), so products cannot sync until the Merchant Center account can use at least one of them: %s',
						$content_language,
						$match_value,
						implode( ', ', $tried ),
						$exception->getMessage()
					),
					__METHOD__
				);
			}

			throw $exception;
		}
	}

	/**
	 * Post a single create request for a data source of the given type.
	 *
	 * @param array      $type             One of the *_SOURCE descriptors.
	 * @param string     $content_language Language code.
	 * @param string     $match_value      Secondary identity value (feed label or target country).
	 * @param array|null $destinations     Destinations to enable, or null to omit the field.
	 *
	 * @return string The created data source resource name.
	 * @throws MerchantApiException On a non-2xx MAPI response.
	 */
	private function post_data_source( array $type, string $content_language, string $match_value, ?array $destinations ): string {
		$descriptor = [
			'contentLanguage'    => $content_language,
			$type['match_field'] => $match_value,
		];

		if ( null !== $destinations ) {
			$descriptor['destinations'] = array_map(
				static function ( string $destination ): array {
					return [
						'destination' => $destination,
						'state'       => 'ENABLED',
					];
				},
				$destinations
			);
		}

		$response = $this->client->post(
			sprintf( '%s/accounts/%s/dataSources', MapiPaths::DATASOURCES, $this->options->get_merchant_id() ),
			[
				'displayName'         => $this->build_display_name( $content_language, $match_value ),
				$type['source_field'] => $descriptor,
			]
		);

		return $response['name'] ?? '';
	}
}
