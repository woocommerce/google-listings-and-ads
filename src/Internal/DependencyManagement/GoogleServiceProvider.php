<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are context-neutral data; escape only at the eventual output boundary.
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Internal\DependencyManagement;

defined( 'ABSPATH' ) || exit;

use Automattic\Jetpack\Connection\Manager;
use Automattic\WooCommerce\GoogleListingsAndAds\Ads\AdsAssetGenerationService;
use Automattic\WooCommerce\GoogleListingsAndAds\Ads\AdsRecommendationsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Ads;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsAssetGroup;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsIncentives;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsCampaign;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsCampaignAsset;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsCampaignBudget;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsCampaignCriterion;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsCampaignLabel;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsConversionAction;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsReport;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsAssetGroupAsset;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsAsset;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsImageFetcher;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\BudgetMetrics;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\BudgetRecommendations;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\AccountManagementApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\BusinessInformationApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\BusinessProfileApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\VerificationsApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Connection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\JetpackAuthCircuitBreaker;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\MerchantAccessCircuitBreaker;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiException;
use Automattic\WooCommerce\GoogleListingsAndAds\API\TagManager\TagManagerApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountBusinessInfoService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountHomepageService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountIssuesService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountRegionsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountServicesService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountShippingSettingsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountUsersService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiDataSourcesService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiIssueResolutionService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiProductInputsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiProductsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiPromotionsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Merchant;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\MerchantMetrics;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\MerchantReport;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\MerchantPriceBenchmarks;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Middleware;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Settings;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\SiteVerification;
use Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole\SearchConsoleApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\AccountReconnect;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\WPError;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\WPErrorTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\Ads\GoogleAdsClient;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Notes\ReconnectWordPress;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\MerchantAccountState;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\Options;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\TransientsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Google\Client;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Google\Service\SiteVerification as SiteVerificationService;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Client as GuzzleClient;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\ClientInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\ConnectException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Exception\RequestException;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\HandlerStack;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Middleware as GuzzleMiddleware;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Promise\Create as PromiseCreate;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\GuzzleHttp\Psr7\Utils;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Definition\Definition;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Psr\Http\Message\RequestInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Psr\Http\Message\ResponseInterface;
use Google\Ads\GoogleAds\Util\V23\GoogleAdsFailures;
use Jetpack_Options;
use Throwable;

/**
 * Class GoogleServiceProvider
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Internal\DependencyManagement
 */
class GoogleServiceProvider extends AbstractServiceProvider {

	use PluginHelper;
	use WPErrorTrait;

	/**
	 * Default time limit in seconds for a request on the shared client.
	 *
	 * A job action has 300 seconds before Action Scheduler marks it failed, and the
	 * first status refresh page makes at least two requests. With one retry after a
	 * response timeout, a request waits at most about 2 × 30 seconds plus backoff.
	 *
	 * @since n.e.x.t
	 */
	protected const REQUEST_TIMEOUT = 30.0;

	/**
	 * Default time limit in seconds for connecting to the Connect Server.
	 *
	 * @since n.e.x.t
	 */
	protected const CONNECT_TIMEOUT = 10.0;

	/**
	 * Default number of retries for a transient failure: 429, 5xx, a connection
	 * error, or another transport failure.
	 *
	 * @since n.e.x.t
	 */
	protected const RETRY_LIMIT = 3;

	/**
	 * A response timeout is retried only while the request has had fewer retries
	 * than this, so slow responses can't use up the general retry limit.
	 *
	 * A response that was slow once is likely to be slow again, and each attempt can
	 * wait the full request timeout, so retrying it as often as a fast failure would
	 * spend most of a job action's 300 seconds waiting.
	 *
	 * @since n.e.x.t
	 */
	protected const RESPONSE_TIMEOUT_RETRY_LIMIT = 1;

	/**
	 * Array of classes provided by this container.
	 *
	 * Keys should be the class name, and the value can be anything (like `true`).
	 *
	 * @var array
	 */
	protected $provides = [
		Client::class                             => true,
		GoogleAdsClient::class                    => true,
		GuzzleClient::class                       => true,
		JetpackAuthCircuitBreaker::class          => true,
		Middleware::class                         => true,
		Merchant::class                           => true,
		MerchantMetrics::class                    => true,
		Ads::class                                => true,
		AdsIncentives::class                      => true,
		AdsAssetGroup::class                      => true,
		AdsCampaign::class                        => true,
		AdsCampaignAsset::class                   => true,
		AdsCampaignBudget::class                  => true,
		AdsCampaignLabel::class                   => true,
		AdsConversionAction::class                => true,
		AdsReport::class                          => true,
		AdsRecommendationsService::class          => true,
		AdsAssetGenerationService::class          => true,
		AdsAssetGroupAsset::class                 => true,
		AdsAsset::class                           => true,
		AdsImageFetcher::class                    => true,
		BudgetMetrics::class                      => true,
		BudgetRecommendations::class              => true,
		AccountManagementApiClient::class         => true,
		BusinessInformationApiClient::class       => true,
		BusinessProfileApiClient::class           => true,
		VerificationsApiClient::class             => true,
		'connect_server_root'                     => true,
		Connection::class                         => true,
		MerchantApiClient::class                  => true,
		SearchConsoleApiClient::class             => true,
		TagManagerApiClient::class                => true,
		MapiProductsService::class                => true,
		MapiDataSourcesService::class             => true,
		MapiProductInputsService::class           => true,
		MapiPromotionsService::class              => true,
		MapiAccountIssuesService::class           => true,
		MapiIssueResolutionService::class         => true,
		MapiAccountHomepageService::class         => true,
		MapiAccountBusinessInfoService::class     => true,
		MapiAccountUsersService::class            => true,
		MapiAccountShippingSettingsService::class => true,
		MapiAccountRegionsService::class          => true,
		MapiAccountServicesService::class         => true,
		SiteVerification::class                   => true,
		Settings::class                           => true,
	];

	/**
	 * Use the register method to register items with the container via the
	 * protected $this->container property or the `getContainer` method
	 * from the ContainerAwareTrait.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->register_guzzle();
		$this->register_ads_client();
		$this->register_google_classes();
		$this->share( Middleware::class );
		$this->share( JetpackAuthCircuitBreaker::class );
		$this->add( Connection::class );
		$this->add( Settings::class );

		$this->share( Ads::class, GoogleAdsClient::class );
		$this->share( AdsIncentives::class, GoogleAdsClient::class, WC::class, TransientsInterface::class );
		$this->share( AdsAssetGroup::class, GoogleAdsClient::class, AdsAssetGroupAsset::class, AdsCampaign::class );
		$this->share( AdsCampaign::class, GoogleAdsClient::class, AdsCampaignBudget::class, AdsCampaignCriterion::class, GoogleHelper::class, AdsCampaignLabel::class, AdsCampaignAsset::class );
		$this->share( AdsCampaignAsset::class, GoogleAdsClient::class );
		$this->share( AdsCampaignBudget::class, GoogleAdsClient::class );
		$this->share( AdsAssetGroupAsset::class, GoogleAdsClient::class, AdsAsset::class );
		$this->share( AdsAsset::class, GoogleAdsClient::class, WP::class, AdsImageFetcher::class );
		$this->share( AdsImageFetcher::class, WP::class );
		$this->share( AdsCampaignCriterion::class );
		$this->share( AdsCampaignLabel::class, GoogleAdsClient::class );
		$this->share( AdsConversionAction::class, GoogleAdsClient::class );
		$this->share( AdsReport::class, GoogleAdsClient::class );
		$this->share( AdsRecommendationsService::class, GoogleAdsClient::class );
		$this->share( AdsAssetGenerationService::class, GoogleAdsClient::class, AdsAsset::class );
		$this->share( BudgetMetrics::class, GoogleAdsClient::class, MerchantMetrics::class );
		$this->share( BudgetRecommendations::class, GoogleAdsClient::class, MerchantMetrics::class );

		$this->share( Merchant::class, MapiAccountHomepageService::class, MapiAccountBusinessInfoService::class, MapiAccountUsersService::class, MapiAccountServicesService::class, MapiIssueResolutionService::class );
		$this->share( MerchantMetrics::class, MerchantApiClient::class, GoogleAdsClient::class, WP::class, TransientsInterface::class );
		$this->share( MerchantReport::class, ProductHelper::class, MerchantApiClient::class );

		$this->share( MerchantPriceBenchmarks::class, MerchantApiClient::class );

		$this->share( SiteVerification::class, MerchantAccountState::class );

		$this->getContainer()->add( 'connect_server_root', $this->get_connect_server_url_root() );
	}

	/**
	 * Register guzzle with authorization middleware added.
	 */
	protected function register_guzzle() {
		$callback = function () {
			$handler_stack = HandlerStack::create();
			$handler_stack->remove( 'http_errors' );
			// Outermost of the plugin's own middlewares: after the Connect Server has rejected the
			// Jetpack token once during this PHP request, no further HTTP request is sent through this client.
			$handler_stack->push( $this->short_circuit_after_auth_failure(), 'auth_failure_short_circuit' );
			$handler_stack->push( $this->handle_response_status(), 'http_errors' );
			$handler_stack->push( $this->add_auth_header(), 'auth_header' );
			$handler_stack->push( $this->add_plugin_version_header(), 'plugin_version_header' );
			$handler_stack->push( $this->strip_apply_incentive_duplicates(), 'strip_incentive_duplicates' );

			// Override endpoint URL if we are using http locally.
			if ( 0 === strpos( $this->get_connect_server_url_root(), 'http://' ) ) {
				$handler_stack->push( $this->override_http_url(), 'override_http_url' );
			}

			// Innermost: retry transient failures before handle_response_status() turns them into exceptions.
			$handler_stack->push( $this->retry_on_transient_error(), 'retry_on_transient_error' );

			return new GuzzleClient(
				[
					'handler'         => $handler_stack,
					'timeout'         => $this->get_request_timeout(),
					'connect_timeout' => $this->get_connect_timeout(),
				]
			);
		};

		$this->share_concrete( GuzzleClient::class, new Definition( GuzzleClient::class, $callback ) );
		$this->share_concrete( ClientInterface::class, new Definition( GuzzleClient::class, $callback ) );
	}

	/**
	 * The default time limit in seconds for a whole request on the shared client.
	 *
	 * Without a limit, a slow response keeps a background job waiting until Action
	 * Scheduler marks it failed at 300 seconds, along with the other actions it
	 * claimed in the same batch. The retry middleware can send a single request more
	 * than once, so keep the limit well under that window.
	 *
	 * @since n.e.x.t
	 *
	 * @return float
	 */
	protected function get_request_timeout(): float {
		/**
		 * Filters the time limit in seconds for a request to the Connect Server.
		 *
		 * Requests that set their own timeout, such as Google Ads calls, are not affected.
		 *
		 * @since n.e.x.t
		 *
		 * @param float $timeout Time limit in seconds. Defaults to 30.
		 */
		$timeout = apply_filters( 'woocommerce_gla_request_timeout', self::REQUEST_TIMEOUT );

		return self::sanitize_timeout( $timeout, self::REQUEST_TIMEOUT );
	}

	/**
	 * The default time limit in seconds for connecting to the Connect Server.
	 *
	 * @since n.e.x.t
	 *
	 * @return float
	 */
	protected function get_connect_timeout(): float {
		/**
		 * Filters the time limit in seconds for connecting to the Connect Server.
		 *
		 * @since n.e.x.t
		 *
		 * @param float $timeout Time limit in seconds. Defaults to 10.
		 */
		$timeout = apply_filters( 'woocommerce_gla_connect_timeout', self::CONNECT_TIMEOUT );

		return self::sanitize_timeout( $timeout, self::CONNECT_TIMEOUT );
	}

	/**
	 * Use a filtered timeout only when it's a positive number, since any callback
	 * can return the wrong type, and zero means no limit at all in Guzzle.
	 *
	 * @since n.e.x.t
	 *
	 * @param mixed $timeout  The filtered timeout in seconds.
	 * @param float $fallback The default timeout in seconds.
	 *
	 * @return float
	 */
	private static function sanitize_timeout( $timeout, float $fallback ): float {
		if ( ! is_numeric( $timeout ) || (float) $timeout <= 0 ) {
			return $fallback;
		}

		return (float) $timeout;
	}

	/**
	 * Middleware that rejects every request after the Connect Server rejected the
	 * Jetpack token earlier in the same PHP request. The rejection is permanent for
	 * the site until it reconnects, so repeating the request for every product in a
	 * batch only multiplies the failures.
	 *
	 * @since 3.9.3
	 *
	 * @return callable
	 */
	protected function short_circuit_after_auth_failure(): callable {
		return function ( callable $handler ) {
			return function ( RequestInterface $request, array $options ) use ( $handler ) {
				if ( $this->get_circuit_breaker()->was_tripped_in_request() ) {
					return PromiseCreate::rejectionFor( AccountReconnect::jetpack_disconnected() );
				}

				return $handler( $request, $options );
			};
		};
	}

	/**
	 * Retry middleware for transient failures of every Google request sent through this
	 * client: HTTP 429, 5xx, connection errors, and response timeouts. Honors a Retry-After header when present,
	 * otherwise uses capped exponential backoff with jitter. Creating a Business Profile post
	 * and reading a location's verification state are never retried; see
	 * {@see self::is_business_profile_post_create()} and
	 * {@see self::is_business_profile_verification_read()}.
	 *
	 * @return callable
	 */
	protected function retry_on_transient_error(): callable {
		$limit = (int) apply_filters( 'woocommerce_gla_mapi_retry_limit', self::RETRY_LIMIT );

		return GuzzleMiddleware::retry(
			function ( int $retries, RequestInterface $request, ?ResponseInterface $response = null, ?\Throwable $reason = null ) use ( $limit ): bool {
				if ( $retries >= $limit || $this->is_business_profile_post_create( $request ) || $this->is_business_profile_verification_read( $request ) ) {
					return false;
				}

				// No response means the request did not complete.
				if ( ! $response instanceof ResponseInterface ) {
					// A response timeout may have reached the server after the request was
					// sent, so treat it like the other transport failures below. It has also
					// already waited the full timeout, so it gets fewer retries.
					if ( $reason instanceof ConnectException && self::is_response_timeout( $reason ) ) {
						return $retries < self::RESPONSE_TIMEOUT_RETRY_LIMIT && $this->is_retryable_request( $request );
					}

					// A connection error never reached the server, so any method is safe.
					if ( $reason instanceof ConnectException ) {
						return true;
					}

					// Other transport failures (e.g. a reset mid-response) may have been
					// applied, so only retry idempotent requests or the product/batch paths.
					return $reason instanceof RequestException && $this->is_retryable_request( $request );
				}

				$code = $response->getStatusCode();

				// 429 (rate limited) is not applied server-side, so any method is safe to retry.
				if ( 429 === $code ) {
					return true;
				}

				// A 5xx may have been applied, so only retry idempotent requests (or the
				// product upsert/batch paths) to avoid duplicating non-idempotent writes.
				return $code >= 500 && $this->is_retryable_request( $request );
			},
			function ( int $retries, ?ResponseInterface $response = null ): int {
				return $this->retry_delay( $retries, $response );
			}
		);
	}

	/**
	 * The delay in milliseconds before a retry: the Retry-After header when present,
	 * otherwise capped exponential backoff with jitter. Both paths are capped so a
	 * large value cannot stall the background sync job.
	 *
	 * @param int                    $retries
	 * @param ResponseInterface|null $response
	 *
	 * @return int
	 */
	protected function retry_delay( int $retries, ?ResponseInterface $response = null ): int {
		$max_delay = 30000;

		if ( $response instanceof ResponseInterface && $response->hasHeader( 'Retry-After' ) ) {
			$retry_after = (int) $response->getHeaderLine( 'Retry-After' );

			if ( $retry_after > 0 ) {
				return (int) min( $retry_after * 1000, $max_delay );
			}
		}

		$backoff = ( 2 ** max( 0, $retries - 1 ) ) * 1000;

		return (int) min( $backoff + wp_rand( 0, 1000 ), $max_delay );
	}

	/**
	 * Whether a connection exception is a timeout after the request was sent.
	 *
	 * Guzzle reports every cURL timeout as a ConnectException, whether the limit ran
	 * out while connecting or while waiting for the response. cURL uses error 28 for
	 * both, so the bytes already sent tell them apart.
	 *
	 * @since n.e.x.t
	 *
	 * @param ConnectException $exception
	 *
	 * @return bool
	 */
	private static function is_response_timeout( ConnectException $exception ): bool {
		$context = $exception->getHandlerContext();

		// 28 is CURLE_OPERATION_TIMEDOUT. The literal avoids depending on the cURL extension's constants.
		return 28 === (int) ( $context['errno'] ?? 0 ) && (int) ( $context['request_size'] ?? 0 ) > 0;
	}

	/**
	 * Whether a request is safe to retry when it may have been applied (a 5xx, a
	 * response timeout, or another transport failure): idempotent methods, or the
	 * product upsert/batch endpoints where a POST is an upsert rather than a create.
	 *
	 * @param RequestInterface $request
	 *
	 * @return bool
	 */
	protected function is_retryable_request( RequestInterface $request ): bool {
		if ( in_array( strtoupper( $request->getMethod() ), [ 'GET', 'HEAD', 'PUT', 'DELETE', 'PATCH' ], true ) ) {
			return true;
		}

		$path = $request->getUri()->getPath();

		return false !== strpos( $path, 'productInputs' ) || '/batch' === substr( $path, -6 );
	}

	/**
	 * Whether a request creates a Google Business Profile post. It's sent while the editor waits
	 * on a publish, and the merchant retries a failed one by saving the post again, so it's only
	 * ever sent once.
	 *
	 * @param RequestInterface $request
	 *
	 * @return bool
	 */
	protected function is_business_profile_post_create( RequestInterface $request ): bool {
		return 'POST' === strtoupper( $request->getMethod() ) && '/localPosts' === substr( $request->getUri()->getPath(), -11 );
	}

	/**
	 * Whether a request reads a Google Business Profile location's verification state. It's sent
	 * while the editor waits on a publish, and a failed read only means the post is stored as a
	 * plain success, so it's only ever sent once.
	 *
	 * @param RequestInterface $request
	 *
	 * @return bool
	 */
	protected function is_business_profile_verification_read( RequestInterface $request ): bool {
		return 'GET' === strtoupper( $request->getMethod() ) && '/VoiceOfMerchantState' === substr( $request->getUri()->getPath(), -21 );
	}

	/**
	 * Register ads client.
	 */
	protected function register_ads_client() {
		$callback = function () {
			return new GoogleAdsClient( $this->get_connect_server_endpoint() );
		};

		$this->share_concrete(
			GoogleAdsClient::class,
			new Definition( GoogleAdsClient::class, $callback )
		)->addMethodCall( 'setHttpClient', [ ClientInterface::class ] );
	}

	/**
	 * Register the various Google classes we use.
	 */
	protected function register_google_classes() {
		$this->add( Client::class )->addMethodCall( 'setHttpClient', [ ClientInterface::class ] );
		$this->add(
			SiteVerificationService::class,
			Client::class,
			$this->get_connect_server_url_root( 'google/google-sv' )
		);

		$this->share(
			MerchantApiClient::class,
			ClientInterface::class,
			$this->get_connect_server_url_root( 'google/google-merchant' )
		);
		$this->share(
			SearchConsoleApiClient::class,
			ClientInterface::class,
			$this->get_connect_server_url_root( 'google/webmasters/v3' )
		);
		$this->share( MapiProductsService::class, MerchantApiClient::class );
		$this->share( MapiDataSourcesService::class, MerchantApiClient::class );
		$this->share( MapiProductInputsService::class, MerchantApiClient::class, MapiDataSourcesService::class );
		$this->share( MapiPromotionsService::class, MerchantApiClient::class );
		$this->share( MapiAccountIssuesService::class, MerchantApiClient::class );
		$this->share( MapiIssueResolutionService::class, MerchantApiClient::class );
		$this->share( MapiAccountHomepageService::class, MerchantApiClient::class );
		$this->share( MapiAccountBusinessInfoService::class, MerchantApiClient::class );
		$this->share( MapiAccountUsersService::class, MerchantApiClient::class );
		$this->share( MapiAccountShippingSettingsService::class, MerchantApiClient::class );
		$this->share( MapiAccountRegionsService::class, MerchantApiClient::class );
		$this->share( MapiAccountServicesService::class, MerchantApiClient::class );

		// Business Profile is split across four real hosts: this one is the legacy My Business
		// v4 API (local posts). The other three each need their own base URL, so each gets its
		// own class -- a type-hinted constructor can't otherwise tell apart multiple instances
		// of the same generic client.
		$this->share(
			BusinessProfileApiClient::class,
			ClientInterface::class,
			$this->get_connect_server_url_root( 'google/google-gbp/v4' )
		);
		$this->share(
			AccountManagementApiClient::class,
			ClientInterface::class,
			$this->get_connect_server_url_root( 'google/google-gbp-account-management/v1' )
		);
		$this->share(
			BusinessInformationApiClient::class,
			ClientInterface::class,
			$this->get_connect_server_url_root( 'google/google-gbp-business-information/v1' )
		);
		$this->share(
			VerificationsApiClient::class,
			ClientInterface::class,
			$this->get_connect_server_url_root( 'google/google-gbp-verifications/v1' )
		);
		$this->share(
			TagManagerApiClient::class,
			ClientInterface::class,
			$this->get_connect_server_url_root( 'google/google-gtm/v2' )
		);
	}

	/**
	 * Middleware that turns the response status into connection state and exceptions:
	 * a successful (2xx) response marks Jetpack as connected and ends a sync pause, a 401 marks
	 * the Jetpack or Google account as disconnected, and any other error status is thrown
	 * as a RequestException. The response status is the only evidence the plugin has about
	 * the Jetpack token, which is why both connection state transitions live here.
	 *
	 * Registered under Guzzle's `http_errors` name, replacing the built-in middleware.
	 *
	 * @return callable
	 */
	protected function handle_response_status(): callable {
		return function ( callable $handler ) {
			return function ( RequestInterface $request, array $options ) use ( $handler ) {
				return $handler( $request, $options )->then(
					function ( ResponseInterface $response ) use ( $request ) {
						$code = $response->getStatusCode();

						$path = $request->getUri()->getPath();

						// Partial Failures come back with a status code of 200, so it's necessary to call GoogleAdsFailures:init every time.
						if ( strpos( $path, 'google-ads' ) !== false ) {
							GoogleAdsFailures::init();
						}

						if ( $code < 400 ) {
							// Only a 2xx proves the token is valid. A 3xx is not treated as proof, but
							// the proxy does not redirect and the client follows any redirect before
							// this runs, so the final status seen here is 2xx or an error.
							if ( $code < 300 ) {
								$this->set_jetpack_connected( true );
								$this->get_circuit_breaker()->reset();
							}

							return $response;
						}

						if ( 401 === $code ) {
							$this->handle_unauthorized_error( $request, $response );
						}

						throw RequestException::create( $request, $response );
					}
				);
			};
		};
	}

	/**
	 * Handle a 401 unauthorized error.
	 * Marks either the Jetpack or the Google account as disconnected. A Jetpack
	 * authentication failure also pauses syncing (see JetpackAuthCircuitBreaker);
	 * a Google one already stops it through the GOOGLE_CONNECTED option.
	 * A Merchant API reply saying the Google account has no access to the Merchant Center
	 * account is not a sign-in failure: the Google account stays connected, and syncing is
	 * paused instead (see MerchantAccessCircuitBreaker).
	 *
	 * @since 1.12.5
	 *
	 * @param RequestInterface  $request
	 * @param ResponseInterface $response
	 *
	 * @throws AccountReconnect When an account must be reconnected.
	 */
	protected function handle_unauthorized_error( RequestInterface $request, ResponseInterface $response ) {
		$auth_header = $response->getHeader( 'www-authenticate' )[0] ?? '';
		if ( 0 === strpos( $auth_header, 'X_JP_Auth' ) ) {
			// Log original exception before throwing reconnect exception.
			do_action( 'woocommerce_gla_exception', RequestException::create( $request, $response ), __METHOD__ );

			$this->set_jetpack_connected( false );
			$this->get_circuit_breaker()->trip();
			throw AccountReconnect::jetpack_disconnected();
		}

		// Exclude listing customers as it will handle it's own unauthorized errors.
		$path = $request->getUri()->getPath();
		if ( false === strpos( $path, 'customers:listAccessibleCustomers' ) ) {
			// Log original exception before throwing reconnect exception.
			do_action( 'woocommerce_gla_exception', RequestException::create( $request, $response ), __METHOD__ );

			// The Google account is still signed in but has no access to the Merchant Center account.
			// Keep it connected, so the account check can report no access instead of a disconnect,
			// and pause syncing so jobs stop sending requests that are rejected the same way.
			if ( $this->is_merchant_account_access_denied( $response ) ) {
				$this->getContainer()->get( MerchantAccessCircuitBreaker::class )->trip();
				throw AccountReconnect::google_account_no_access();
			}

			$this->set_google_disconnected();
			throw AccountReconnect::google_disconnected();
		}
	}

	/**
	 * Whether a 401 response is the Merchant API saying the Google account has no access to the
	 * Merchant Center account. Any body that can't be read or decoded counts as a different error.
	 *
	 * @param ResponseInterface $response
	 *
	 * @return bool
	 */
	protected function is_merchant_account_access_denied( ResponseInterface $response ): bool {
		try {
			$decoded = json_decode( (string) $response->getBody(), true );
		} catch ( Throwable $e ) {
			return false;
		}

		return is_array( $decoded ) && MerchantApiException::response_denies_account_access( $decoded );
	}

	/**
	 * @return callable
	 */
	protected function add_auth_header(): callable {
		return function ( callable $handler ) {
			return function ( RequestInterface $request, array $options ) use ( $handler ) {
				try {
					$request = $request->withHeader( 'Authorization', $this->generate_auth_header() );
				} catch ( WPError $error ) {
					do_action( 'woocommerce_gla_guzzle_client_exception', $error, __METHOD__ . ' in add_auth_header()' );

					$this->set_jetpack_connected( false );
					throw AccountReconnect::jetpack_disconnected();
				}

				return $handler( $request, $options );
			};
		};
	}

	/**
	 * Add client name and version headers to request
	 *
	 * @since 2.4.11
	 *
	 * @return callable
	 */
	protected function add_plugin_version_header(): callable {
		return function ( callable $handler ) {
			return function ( RequestInterface $request, array $options ) use ( $handler ) {
				$request = $request->withHeader( 'x-client-name', $this->get_client_name() )
					->withHeader( 'x-client-version', $this->get_version() );
				return $handler( $request, $options );
			};
		};
	}

	/**
	 * Strip path-bound fields from the ApplyIncentive request body.
	 *
	 * The ApplyIncentive REST config places customer_id and selected_incentive_id
	 * in both the URL path and the JSON body (body: *). WCS cannot handle proto3
	 * optional fields that appear in both locations, so we remove them from the
	 * body before the request is sent.
	 *
	 * @since 3.3.0
	 *
	 * @return callable
	 */
	protected function strip_apply_incentive_duplicates(): callable {
		return function ( callable $handler ) {
			return function ( RequestInterface $request, array $options ) use ( $handler ) {
				$path = $request->getUri()->getPath();

				if ( false !== strpos( $path, ':applyIncentive' ) ) {
					$body = json_decode( (string) $request->getBody(), true );

					if ( is_array( $body ) ) {
						unset( $body['selectedIncentiveId'], $body['customerId'] );
						$request = $request->withBody(
							Utils::streamFor( wp_json_encode( $body ) )
						);
					}
				}

				return $handler( $request, $options );
			};
		};
	}

	/**
	 * @return callable
	 */
	protected function override_http_url(): callable {
		return function ( callable $handler ) {
			return function ( RequestInterface $request, array $options ) use ( $handler ) {
				$request = $request->withUri( $request->getUri()->withScheme( 'http' ) );
				return $handler( $request, $options );
			};
		};
	}

	/**
	 * Generate the authorization header for the GuzzleClient and GoogleAdsClient.
	 *
	 * @return string Empty if no access token is available.
	 *
	 * @throws WPError If the authorization token isn't found.
	 */
	protected function generate_auth_header(): string {
		/** @var Manager $manager */
		$manager = $this->getContainer()->get( Manager::class );
		$token   = $manager->get_tokens()->get_access_token( false, false, false );
		$this->check_for_wp_error( $token );

		[ $key, $secret ] = explode( '.', $token->secret );

		$key       = sprintf(
			'%s:%d:%d',
			$key,
			defined( 'JETPACK__API_VERSION' ) ? JETPACK__API_VERSION : 1,
			$token->external_user_id
		);
		$timestamp = time() + (int) Jetpack_Options::get_option( 'time_diff' );
		$nonce     = wp_generate_password( 10, false );

		$request   = join( "\n", [ $key, $timestamp, $nonce, '' ] );
		$signature = base64_encode( hash_hmac( 'sha1', $request, $secret, true ) );
		$auth      = [
			'token'     => $key,
			'timestamp' => $timestamp,
			'nonce'     => $nonce,
			'signature' => $signature,
		];

		$pieces = [ 'X_JP_Auth' ];
		foreach ( $auth as $key => $value ) {
			$pieces[] = sprintf( '%s="%s"', $key, $value );
		}

		return join( ' ', $pieces );
	}

	/**
	 * Get the root Url for the connect server.
	 *
	 * @param string $path (Optional) A path relative to the root to include.
	 *
	 * @return string
	 */
	protected function get_connect_server_url_root( string $path = '' ): string {
		$url  = trailingslashit( $this->get_connect_server_url() );
		$path = trim( $path, '/' );

		return "{$url}{$path}";
	}

	/**
	 * Get the connect server endpoint in the format `domain:port/path`
	 *
	 * @return string
	 */
	protected function get_connect_server_endpoint(): string {
		$parts = wp_parse_url( $this->get_connect_server_url_root( 'google/google-ads' ) );
		$port  = empty( $parts['port'] ) ? 443 : $parts['port'];
		return sprintf( '%s:%d%s', $parts['host'], $port, $parts['path'] );
	}

	/**
	 * @return JetpackAuthCircuitBreaker
	 */
	protected function get_circuit_breaker(): JetpackAuthCircuitBreaker {
		return $this->getContainer()->get( JetpackAuthCircuitBreaker::class );
	}

	/**
	 * Set the Google account connection as disconnected.
	 */
	protected function set_google_disconnected() {
		/** @var Options $options */
		$options = $this->getContainer()->get( OptionsInterface::class );
		$options->update( OptionsInterface::GOOGLE_CONNECTED, false );
	}

	/**
	 * Set the Jetpack account connection.
	 *
	 * @since 1.12.5
	 *
	 * @param bool $connected Is connected or disconnected?
	 */
	protected function set_jetpack_connected( bool $connected ) {
		/** @var Options $options */
		$options = $this->getContainer()->get( OptionsInterface::class );

		$previous_connected = boolval( $options->get( OptionsInterface::JETPACK_CONNECTED ) );

		// Comparing here avoids a wp_options write on every accepted response: WordPress stores
		// the value as '1' and compares it strictly against the boolean, so update_option()
		// would issue an UPDATE each time even though nothing changes.
		if ( $previous_connected === $connected ) {
			return;
		}

		$options->update( OptionsInterface::JETPACK_CONNECTED, $connected );
		$this->jetpack_connected_change( $connected );
	}

	/**
	 * Handle the reconnect notification when the Jetpack connection status changes.
	 *
	 * @since 1.12.5
	 *
	 * @param boolean $connected
	 */
	protected function jetpack_connected_change( bool $connected ) {
		/** @var ReconnectWordPress $note */
		$note = $this->getContainer()->get( ReconnectWordPress::class );

		if ( $connected ) {
			$note->delete();
		} else {
			$note->get_entry()->save();
		}
	}
}
