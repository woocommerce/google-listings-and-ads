<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are context-neutral data; escape only at the eventual output boundary.
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountIssuesService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Models\ItemLevelIssue;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Models\Product;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\ProductMetaQueryHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Query\MerchantIssueQuery;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Table\MerchantIssueTable;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidValue;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\ContainerAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\Interfaces\ContainerAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\Transients;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\TransientsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\BatchProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductMetaHandler;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Value\ChannelVisibility;
use Automattic\WooCommerce\GoogleListingsAndAds\Value\MCStatus;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\DeleteAllProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateAllProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateMerchantProductStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use DateTime;
use Exception;
use Throwable;
use WC_Product;

/**
 * Class MerchantStatuses.
 * Note: this class uses vanilla WP methods get_post, get_post_meta, update_post_meta
 *
 * ContainerAware used to retrieve
 * - JobRepository
 * - MarketService
 * - Merchant
 * - MerchantCenterService
 * - MerchantIssueQuery
 * - MerchantIssueTable
 * - ProductHelper
 * - ProductRepository
 * - TransientsInterface
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter
 */
class MerchantStatuses implements Service, ContainerAwareInterface, OptionsAwareInterface {

	use OptionsAwareTrait;
	use ContainerAwareTrait;
	use PluginHelper;


	/**
	 * The lifetime of the status-related data.
	 */
	public const STATUS_LIFETIME = 30 * MINUTE_IN_SECONDS;

	/**
	 * The types of issues.
	 */
	public const TYPE_ACCOUNT = 'account';
	public const TYPE_PRODUCT = 'product';

	/**
	 * Issue severity levels.
	 */
	public const SEVERITY_WARNING = 'warning';
	public const SEVERITY_ERROR   = 'error';

	/**
	 * Stored issue severities that are reported as warnings; any other severity is an error.
	 *
	 * @since 3.11.0
	 */
	public const WARNING_SEVERITIES = [
		'warning',
		'suggestion',
		'DEMOTED',
		'NOT_IMPACTED',
	];

	/**
	 * Explicit stored severities used by the account count and the legacy only-errors filter.
	 * Product issues use the complement of WARNING_SEVERITIES instead, which also includes
	 * raw Merchant API values such as DISAPPROVED.
	 *
	 * @since 3.11.0
	 */
	public const BLOCKING_SEVERITIES = [ self::SEVERITY_ERROR, 'critical' ];

	/**
	 * Keys of the feed issue summary saved when a status check completes.
	 *
	 * @since 3.11.0
	 */
	public const FEED_ISSUE_SUMMARY_FIELDS = [
		'blocking_account_issue_count',
		'disapproved_product_count',
		'error_issue_product_count',
		'presync_error_product_count',
		'synced_product_count',
	];

	/**
	 * Keys of the issue codes and counts saved beside FEED_ISSUE_SUMMARY_FIELDS when a status check completes.
	 *
	 * @since 3.12.0
	 */
	public const FEED_ISSUE_DETAIL_FIELDS = [
		'feed_issue_summary_checked_at',
		'approved_product_count',
		'critical_account_issue_count',
		'account_issue_codes',
		'critical_covers_all_targets',
		'plugin_issue_codes',
		'top_product_issue_codes',
		'top_presync_issue_codes',
	];

	/**
	 * GLA's own account issue codes, added through the `woocommerce_gla_custom_merchant_issues` filter,
	 * that the feed issue summary reports when present. Codes other extensions add stay out.
	 *
	 * @since 3.12.0
	 */
	public const PLUGIN_ACCOUNT_ISSUE_CODES = [
		'missing_contact_information',
		'shipping_settings_sync_failed',
		'incompatible_google_product_feed',
	];

	/**
	 * Reporting contexts (programs) whose issues and statuses the Product Feed and the feed issue
	 * summary show. The Merchant API also returns them for programs such as Demand Gen, Display ads and
	 * YouTube, which don't affect Shopping ads or free listings. An issue or status that names no
	 * reporting context is counted, since it can't be ruled out.
	 *
	 * @since 3.12.0
	 */
	private const FEED_ISSUE_REPORTING_CONTEXTS = [ 'SHOPPING_ADS', 'FREE_LISTINGS' ];

	/**
	 * Account issue severities from lowest to highest, for picking the highest one.
	 *
	 * @since 3.12.0
	 */
	private const ACCOUNT_ISSUE_SEVERITY_RANK = [
		'suggestion'         => 1,
		self::SEVERITY_ERROR => 2,
		'critical'           => 3,
	];

	/**
	 * Product issue severities from lowest to highest, for picking the highest one when the same
	 * issue is reported more than once. Any other non-empty severity is shown as an error and ranks
	 * with DISAPPROVED.
	 *
	 * @since x.x.x
	 */
	private const PRODUCT_ISSUE_SEVERITY_RANK = [
		'NOT_IMPACTED' => 1,
		'DEMOTED'      => 2,
		'DISAPPROVED'  => 3,
	];

	/**
	 * CLDR region code for the World, which the Merchant API uses for an issue that applies to every country.
	 *
	 * @since 3.12.0
	 */
	private const WORLD_REGION_CODE = '001';

	/**
	 * @var DateTime $cache_created_time For cache age operations.
	 */
	protected $cache_created_time;

	/**
	 * @var array Reference array of countries associated to each product+issue combo.
	 */
	protected $product_issue_countries = [];

	/**
	 * @var string[] Severities of the product issue rows written by earlier pages of the current
	 *               refresh, keyed like $product_issue_countries.
	 */
	protected $earlier_page_issue_severities = [];

	/**
	 * @var array Transient with timestamp and product statuses as reported by Merchant Center.
	 */
	protected $mc_statuses;

	/**
	 * @var array Statuses for each product id and parent id.
	 */
	protected $product_statuses = [
		'products' => [],
		'parents'  => [],
	];

	/**
	 * @var array Default product stats.
	 */
	public const DEFAULT_PRODUCT_STATS = [
		MCStatus::APPROVED           => 0,
		MCStatus::PARTIALLY_APPROVED => 0,
		MCStatus::EXPIRING           => 0,
		MCStatus::PENDING            => 0,
		MCStatus::DISAPPROVED        => 0,
		MCStatus::NOT_SYNCED         => 0,
		'parents'                    => [],
	];

	/**
	 * @var array Initial intermediate data for product status counts.
	 */
	protected $initial_intermediate_data = self::DEFAULT_PRODUCT_STATS;

	/**
	 * @var WC_Product[] Lookup of WooCommerce Product Objects.
	 */
	protected $product_data_lookup = [];

	/**
	 * @var int[] WooCommerce IDs of the products on the current page with a disapproved offer.
	 */
	protected $page_disapproved_product_ids = [];

	/**
	 * @var int[] WooCommerce IDs of the products on the current page with an approved or partially approved offer.
	 */
	protected $page_approved_product_ids = [];

	/**
	 * @var array[] Codes of the current page's blocking Shopping ads and free listings issues, as
	 *              `[ top-level product ID => [ code => true ] ]`.
	 */
	protected $page_issue_codes = [];

	/**
	 * @var array[]|null Merchant Center account issues for Shopping ads and free listings from the
	 *                   last account issue refresh in this request, or null when none ran.
	 */
	protected $feed_account_issues = null;

	/**
	 * MerchantStatuses constructor.
	 */
	public function __construct() {
		$this->cache_created_time = new DateTime();
	}

	/**
	 * Get the Product Statistics (updating caches if necessary). This is the
	 * number of product IDs with each status (approved and partially approved are combined as active).
	 *
	 * @param bool $force_refresh Force refresh of all product status data.
	 *
	 * @return array The product status statistics.
	 * @throws Exception If no Merchant Center account is connected, or account status is not retrievable.
	 */
	public function get_product_statistics( bool $force_refresh = false ): array {
		$job               = $this->maybe_refresh_status_data( $force_refresh );
		$failure_rate_msg  = $job->get_failure_rate_message();
		$this->mc_statuses = $this->container->get( TransientsInterface::class )->get( Transients::MC_STATUSES );

		// If the failure rate is too high, return an error message so the UI can stop polling.
		if ( $failure_rate_msg && null === $this->mc_statuses ) {
			return [
				'timestamp'  => $this->cache_created_time->getTimestamp(),
				'statistics' => null,
				'loading'    => false,
				'error'      => __( 'The scheduled job has been paused due to a high failure rate.', 'google-listings-and-ads' ),
			];
		}

		if ( $job->is_scheduled() || null === $this->mc_statuses ) {
			return [
				'timestamp'  => $this->cache_created_time->getTimestamp(),
				'statistics' => null,
				'loading'    => true,
				'error'      => null,
			];
		}

		if ( ! empty( $this->mc_statuses['error'] ) ) {
			return $this->mc_statuses;
		}

		$counting_stats = $this->mc_statuses['statistics'];
		$counting_stats = array_merge(
			[ 'active' => $counting_stats[ MCStatus::PARTIALLY_APPROVED ] + $counting_stats[ MCStatus::APPROVED ] ],
			$counting_stats
		);
		unset( $counting_stats[ MCStatus::PARTIALLY_APPROVED ], $counting_stats[ MCStatus::APPROVED ] );

		return array_merge(
			$this->mc_statuses,
			[ 'statistics' => $counting_stats ]
		);
	}

	/**
	 * Retrieve the Merchant Center issues and total count. Refresh if the cache issues have gone stale.
	 * Issue details are reduced, and for products, grouped by type.
	 * Issues can be filtered by type, severity and searched by name or ID (if product type) and paginated.
	 * Count takes into account the type filter, but not the pagination.
	 *
	 * In case there are issues with severity Error we hide the other issues with lower severity.
	 *
	 * @param string|null $type To filter by issue type if desired.
	 * @param int         $per_page The number of issues to return (0 for no limit).
	 * @param int         $page The page to start on (1-indexed).
	 * @param bool        $force_refresh Force refresh of all product status data.
	 *
	 * @return array With two indices, results (may be paged), count (considers type) and loading (indicating whether the data is loading).
	 * @throws Exception If the account state can't be retrieved from Google.
	 */
	public function get_issues( ?string $type = null, int $per_page = 0, int $page = 1, bool $force_refresh = false ): array {
		$job = $this->maybe_refresh_status_data( $force_refresh );

		// Get only error issues
		$severity_error_issues = $this->fetch_issues( $type, $per_page, $page, true );

		// In case there are error issues we show only those, otherwise we show all the issues.
		$issues            = $severity_error_issues['total'] > 0 ? $severity_error_issues : $this->fetch_issues( $type, $per_page, $page );
		$issues['loading'] = $job->is_scheduled();

		return $issues;
	}

	/**
	 * Clears the status cache data.
	 *
	 * @since 1.1.0
	 */
	public function clear_cache(): void {
		$job_repository          = $this->container->get( JobRepository::class );
		$update_all_products_job = $job_repository->get( UpdateAllProducts::class );
		$delete_all_products_job = $job_repository->get( DeleteAllProducts::class );

		// Clear the cache if we are not in the middle of updating/deleting all products. Otherwise, we might update the product stats for each individual batch.
		// See: ClearProductStatsCache::register
		if ( $update_all_products_job->can_schedule( null ) && $delete_all_products_job->can_schedule( null ) ) {
			$this->container->get( TransientsInterface::class )->delete( TransientsInterface::MC_STATUSES );
		}
	}

	/**
	 * Delete the intermediate product status count data.
	 *
	 * @since 2.6.4
	 */
	protected function delete_product_statuses_count_intermediate_data(): void {
		$this->options->delete( OptionsInterface::PRODUCT_STATUSES_COUNT_INTERMEDIATE_DATA );
	}

	/**
	 * Delete the stale issues from the database.
	 *
	 * @since 2.6.4
	 */
	protected function delete_stale_issues(): void {
		$this->container->get( MerchantIssueTable::class )->delete_stale( $this->cache_created_time );
	}

	/**
	 * Delete the stale mc statuses from the database.
	 *
	 * @since 2.6.4
	 */
	protected function delete_stale_mc_statuses(): void {
		$product_meta_query_helper = $this->container->get( ProductMetaQueryHelper::class );
		$product_meta_query_helper->delete_all_values( ProductMetaHandler::KEY_MC_STATUS );
	}

	/**
	 * Clear the product statuses cache and delete stale issues.
	 *
	 * @since 2.6.4
	 */
	public function clear_product_statuses_cache_and_issues(): void {
		$this->delete_stale_issues();
		$this->delete_stale_mc_statuses();
		$this->delete_product_statuses_count_intermediate_data();
		$this->options->delete( OptionsInterface::FEED_ISSUE_TRACKING );
	}

	/**
	 * Check if the Merchant Center account is connected and throw an exception if it's not.
	 *
	 * @since 2.6.4
	 *
	 * @throws Exception If the Merchant Center account is not connected.
	 */
	protected function check_mc_is_connected() {
		$mc_service = $this->container->get( MerchantCenterService::class );

		if ( ! $mc_service->is_connected() ) {

			// Return a 401 to redirect to reconnect flow if the Google account is not connected.
			if ( ! $mc_service->is_google_connected() ) {
				throw new Exception( __( 'Google account is not connected.', 'google-listings-and-ads' ), 401 );
			}

			throw new Exception( __( 'Merchant Center account is not set up.', 'google-listings-and-ads' ) );
		}
	}

	/**
	 * Maybe start the job to refresh the status and issues data.
	 *
	 * @param bool $force_refresh Force refresh of all status-related data.
	 *
	 * @return UpdateMerchantProductStatuses The job to update the statuses.
	 *
	 * @throws Exception If no Merchant Center account is connected, or account status is not retrievable.
	 * @throws NotFoundExceptionInterface  If the class is not found in the container.
	 * @throws ContainerExceptionInterface If the container throws an exception.
	 */
	public function maybe_refresh_status_data( bool $force_refresh = false ): UpdateMerchantProductStatuses {
		$this->check_mc_is_connected();

		// Only refresh if the current data has expired.
		$this->mc_statuses = $this->container->get( TransientsInterface::class )->get( Transients::MC_STATUSES );
		$job               = $this->container->get( JobRepository::class )->get( UpdateMerchantProductStatuses::class );

		// If force_refresh is true or if not transient, return empty array and scheduled the job to update the statuses.
		if ( ! $job->is_scheduled() && ( $force_refresh || ( ! $force_refresh && null === $this->mc_statuses ) ) ) {
			// Delete the transient before scheduling the job because some errors, like the failure rate message, can occur before the job is executed.
			$this->clear_cache();
			// Schedule job to update the statuses. If the failure rate is too high, the job will not be scheduled.
			$job->schedule();
		}

		return $job;
	}

	/**
	 * Delete the cached statistics and issues.
	 */
	public function delete(): void {
		$this->container->get( TransientsInterface::class )->delete( Transients::MC_STATUSES );
		$this->container->get( MerchantIssueTable::class )->truncate();
		$this->options->delete( OptionsInterface::FEED_ISSUE_SUMMARY );
		$this->options->delete( OptionsInterface::FEED_ISSUE_TRACKING );
	}

	/**
	 * Fetch the cached issues from the database.
	 *
	 * @param string|null $type To filter by issue type if desired.
	 * @param int         $per_page The number of issues to return (0 for no limit).
	 * @param int         $page The page to start on (1-indexed).
	 * @param bool        $only_errors Filters only the issues with error and critical severity.
	 *
	 * @return array The requested issues and the total count of issues.
	 * @throws InvalidValue If the type filter is invalid.
	 */
	protected function fetch_issues( ?string $type = null, int $per_page = 0, int $page = 1, bool $only_errors = false ): array {
		/** @var MerchantIssueQuery $issue_query */
		$issue_query = $this->container->get( MerchantIssueQuery::class );

		// Ensure account issues are shown first.
		$issue_query->set_order( 'type' );
		$issue_query->set_order( 'product' );
		$issue_query->set_order( 'issue' );

		// Filter by type if valid.
		if ( in_array( $type, $this->get_valid_issue_types(), true ) ) {
			$issue_query->where( 'type', $type );
		} elseif ( null !== $type ) {
			throw InvalidValue::not_in_allowed_list( 'type filter', $this->get_valid_issue_types() );
		}

		// Result pagination.
		if ( $per_page > 0 ) {
			$issue_query->set_limit( $per_page );
			$issue_query->set_offset( $per_page * ( $page - 1 ) );
		}

		if ( $only_errors ) {
			$issue_query->where( 'severity', self::BLOCKING_SEVERITIES, 'IN' );
		}

		$issues = [];
		foreach ( $issue_query->get_results() as $row ) {
			$issue = [
				'type'       => $row['type'],
				'product_id' => intval( $row['product_id'] ),
				'product'    => $row['product'],
				'issue'      => $row['issue'],
				'code'       => $row['code'],
				'action'     => $row['action'],
				'action_url' => $row['action_url'],
				'severity'   => $this->get_issue_severity( $row ),
			];
			if ( $issue['product_id'] ) {
				$issue['applicable_countries'] = json_decode( $row['applicable_countries'], true );
			} else {
				unset( $issue['product_id'] );
			}
			$issues[] = $issue;
		}

		return [
			'issues' => $issues,
			'total'  => $issue_query->get_count(),
		];
	}

	/**
	 * Get MC product issues from a list of Product View statuses.
	 *
	 * @param array $statuses The list of Product View statuses.
	 * @param array $products_by_google_id Merchant API products keyed by their Merchant API product id (the resource name's last segment, e.g. en~US~gla_123); issues are read from these, so no request is made here.
	 * @throws NotFoundExceptionInterface  If the class is not found in the container.
	 * @throws ContainerExceptionInterface If the container throws an exception.
	 *
	 * @return array The list of product issues.
	 */
	protected function get_product_issues( array $statuses, array $products_by_google_id = [] ): array {
		/** @var ProductHelper $product_helper */
		$product_helper = $this->container->get( ProductHelper::class );
		/** @var BatchProductHelper $batch_product_helper */
		$batch_product_helper = $this->container->get( BatchProductHelper::class );
		$visibility_meta_key  = $this->prefix_meta_key( ProductMetaHandler::KEY_VISIBILITY );

		// Map each synced Merchant API product ID back to its WooCommerce product.
		$google_id_to_wc_id = [];
		foreach ( $statuses as $status ) {
			$wc_product_id = $status['product_id'];
			$wc_product    = $this->product_data_lookup[ $wc_product_id ] ?? null;

			if ( ! $wc_product ) {
				do_action(
					'woocommerce_gla_debug_message',
					sprintf( 'Merchant Center product %s not found in this WooCommerce store.', $status['mc_id'] ?? $wc_product_id ),
					__METHOD__
				);
				continue;
			}
			// Unsynced issues shouldn't be shown.
			if ( ChannelVisibility::DONT_SYNC_AND_SHOW === $wc_product->get_meta( $visibility_meta_key ) ) {
				continue;
			}

			foreach ( $product_helper->get_synced_google_product_ids( $wc_product ) ?? [] as $google_id ) {
				// Skip legacy (pre-migration) colon-format ids; the Merchant API rejects them as invalid names.
				if ( null === $batch_product_helper->parse_mapi_identity( (string) $google_id ) ) {
					continue;
				}
				$google_id_to_wc_id[ $google_id ] = $wc_product_id;
			}
		}

		if ( empty( $google_id_to_wc_id ) ) {
			return [];
		}

		$created_at = $this->cache_created_time->format( 'Y-m-d H:i:s' );
		// Issues come only from the provided page. A product synced to several feeds
		// (markets, and languages with WPML) has one Merchant Center entry per feed,
		// and those entries can land on different list pages; the countries seen by
		// the pages processed before this one are folded back in by
		// merge_issue_countries_from_earlier_pages().
		$products       = array_intersect_key( $products_by_google_id, $google_id_to_wc_id );
		$product_issues = [];

		foreach ( $products as $google_id => $product ) {
			$product_status = $product->get_product_status();

			// Confirm there are issues for this product.
			if ( ! $product_status || empty( $product_status->get_item_level_issues() ) ) {
				continue;
			}

			$wc_product_id = $google_id_to_wc_id[ $google_id ];
			$wc_product    = $this->product_data_lookup[ $wc_product_id ];
			$top_level_id  = $wc_product->get_parent_id() ?: $wc_product_id;

			$product_issue_template = [
				'product'              => html_entity_decode( $wc_product->get_name(), ENT_QUOTES ),
				'product_id'           => $wc_product_id,
				'created_at'           => $created_at,
				'applicable_countries' => [],
				'source'               => 'mc',
			];
			foreach ( $product_status->get_item_level_issues() as $item_level_issue ) {
				if ( 'merchant_action' !== $item_level_issue->get_resolution() ) {
					continue;
				}

				if ( $this->is_feed_product_issue( $item_level_issue ) ) {
					$this->page_issue_codes[ $top_level_id ][ $this->get_feed_issue_base_code( (string) $item_level_issue->get_code() ) ] = true;
				}

				if ( ! $this->is_feed_reporting_context( $item_level_issue->get_reporting_context() ) ) {
					continue;
				}

				$hash_key = $wc_product_id . '__' . md5( $item_level_issue->get_description() );

				$this->product_issue_countries[ $hash_key ] = array_merge(
					$this->product_issue_countries[ $hash_key ] ?? [],
					$item_level_issue->get_applicable_countries()
				);

				$product_issues[ $hash_key ] = $product_issue_template + [
					'code'       => $item_level_issue->get_code(),
					'issue'      => $item_level_issue->get_description(),
					'action'     => $item_level_issue->get_detail(),
					'action_url' => $item_level_issue->get_documentation(),
					'severity'   => $this->get_higher_product_issue_severity(
						$product_issues[ $hash_key ]['severity'] ?? null,
						$item_level_issue->get_severity()
					),
				];
			}
		}

		return $product_issues;
	}

	/**
	 * Whether a product issue blocks Shopping ads or free listings, so the feed issue summary counts it.
	 *
	 * @since 3.12.0
	 *
	 * @param ItemLevelIssue $issue
	 *
	 * @return bool
	 */
	protected function is_feed_product_issue( ItemLevelIssue $issue ): bool {
		return ! in_array( $issue->get_severity(), self::WARNING_SEVERITIES, true )
			&& $this->is_feed_reporting_context( $issue->get_reporting_context() );
	}

	/**
	 * Whether a reporting context is Shopping ads or free listings. A missing reporting context counts,
	 * since it can't be ruled out.
	 *
	 * @since x.x.x
	 *
	 * @param string|null $context Merchant API reporting context, e.g. SHOPPING_ADS.
	 *
	 * @return bool
	 */
	protected function is_feed_reporting_context( ?string $context ): bool {
		return null === $context || in_array( $context, self::FEED_ISSUE_REPORTING_CONTEXTS, true );
	}

	/**
	 * Get the higher of two product issue severities, keeping the first on a tie.
	 *
	 * @since x.x.x
	 *
	 * @param string|null $a Severity, or null or '' for none.
	 * @param string|null $b Severity, or null or '' for none.
	 *
	 * @return string|null
	 */
	protected function get_higher_product_issue_severity( ?string $a, ?string $b ): ?string {
		return $this->get_product_issue_severity_rank( $b ) > $this->get_product_issue_severity_rank( $a ) ? $b : $a;
	}

	/**
	 * Rank a product issue severity for get_higher_product_issue_severity(). A missing severity, or the
	 * empty string a stored row returns for it, ranks lowest.
	 *
	 * @since x.x.x
	 *
	 * @param string|null $severity
	 *
	 * @return int
	 */
	protected function get_product_issue_severity_rank( ?string $severity ): int {
		if ( null === $severity || '' === $severity ) {
			return 0;
		}

		return self::PRODUCT_ISSUE_SEVERITY_RANK[ $severity ] ?? self::PRODUCT_ISSUE_SEVERITY_RANK['DISAPPROVED'];
	}

	/**
	 * Drop an `[n]` index suffix from an issue code, as MerchantIssueTable::get_top_issue_codes() does.
	 *
	 * @since 3.12.0
	 *
	 * @param string $code
	 *
	 * @return string
	 */
	protected function get_feed_issue_base_code( string $code ): string {
		$index = strpos( $code, '[' );

		return false === $index ? $code : substr( $code, 0, $index );
	}

	/**
	 * Refresh the account , pre-sync product validation and custom merchant issues.
	 *
	 * @since 2.6.4
	 *
	 * @throws Exception  If the account state can't be retrieved from Google.
	 */
	public function refresh_account_and_presync_issues(): void {
		// Update account-level issues.
		$this->refresh_account_issues();

		// Update pre-sync product validation issues.
		$this->refresh_presync_product_issues();

		// Include any custom merchant issues.
		$this->refresh_custom_merchant_issues();
	}

	/**
	 * Retrieve the account-level issues that affect Shopping ads or free listings and store them in the database.
	 *
	 * @throws Exception If the account state can't be retrieved from Google.
	 */
	protected function refresh_account_issues(): void {
		$this->feed_account_issues = null;

		$account_issues      = [];
		$feed_account_issues = [];
		$created_at          = $this->cache_created_time->format( 'Y-m-d H:i:s' );

		/** @var MapiAccountIssuesService $account_issues_service */
		$account_issues_service = $this->container->get( MapiAccountIssuesService::class );
		foreach ( $account_issues_service->get_account_issues() as $issue ) {
			$title = $issue['title'] ?? '';
			$key   = md5( $title );

			$feed_impact = $this->get_feed_account_issue_impact( $issue );
			if ( null === $feed_impact ) {
				continue;
			}

			$region_codes = $this->account_issue_region_codes( $issue );

			$feed_account_issues[ $key ] = [
				'code'               => $this->account_issue_code( $issue['name'] ?? '' ),
				'issue'              => $title,
				'severity'           => $this->get_higher_account_issue_severity( $feed_account_issues[ $key ]['severity'] ?? '', $feed_impact['severity'] ),
				'critical_countries' => array_merge( $feed_account_issues[ $key ]['critical_countries'] ?? [], $feed_impact['critical_countries'] ),
			];

			$account_issue = $this->maybe_override_issue_values(
				[
					'product_id'           => 0,
					'product'              => __( 'All products', 'google-listings-and-ads' ),
					'code'                 => $this->account_issue_code( $issue['name'] ?? '' ),
					'issue'                => $title,
					'action'               => $issue['detail'] ?? '',
					'action_url'           => $issue['documentationUri'] ?? '',
					'created_at'           => $created_at,
					'type'                 => self::TYPE_ACCOUNT,
					'severity'             => $feed_impact['severity'],
					'source'               => 'mc',
					'applicable_countries' => $region_codes,
				]
			);

			if ( isset( $account_issues[ $key ] ) ) {
				$account_issues[ $key ]['applicable_countries'] = array_merge(
					$account_issues[ $key ]['applicable_countries'],
					$region_codes
				);
				$account_issues[ $key ]['severity']             = $this->get_higher_account_issue_severity(
					$account_issues[ $key ]['severity'],
					$account_issue['severity']
				);
			} else {
				$account_issues[ $key ] = $account_issue;
			}
		}

		// Sort and encode countries
		$account_issues = array_map(
			function ( $issue ) {
				sort( $issue['applicable_countries'] );
				$issue['applicable_countries'] = wp_json_encode(
					array_unique(
						$issue['applicable_countries']
					)
				);
				return $issue;
			},
			$account_issues
		);

		/** @var MerchantIssueQuery $issue_query */
		$issue_query = $this->container->get( MerchantIssueQuery::class );
		$issue_query->update_or_insert( $account_issues );

		$this->feed_account_issues = array_values(
			array_map(
				function ( array $issue ): array {
					return $this->finalize_feed_account_issue( $issue );
				},
				$feed_account_issues
			)
		);
	}

	/**
	 * Get the severity an account issue has for Shopping ads and free listings, and the countries where it is critical.
	 *
	 * Only the impacted destinations in FEED_ISSUE_REPORTING_CONTEXTS count. A country is critical only
	 * when its own impact is critical, so an issue that is critical in one country and an error in
	 * another is critical in the first only. A critical impact with no country, or a critical issue
	 * that lists no destinations, is critical in the World region (every country). When no impact
	 * gives a severity, the issue's overall severity applies to every country its impacts list.
	 *
	 * @since 3.12.0
	 *
	 * @param array $issue AccountIssue resource, decoded as an array.
	 *
	 * @return array|null `severity` and `critical_countries`, or null when the issue impacts only other programs.
	 */
	protected function get_feed_account_issue_impact( array $issue ): ?array {
		$destinations = $issue['impactedDestinations'] ?? [];
		if ( ! is_array( $destinations ) || empty( $destinations ) ) {
			$severity = $this->account_issue_severity( (string) ( $issue['severity'] ?? '' ) );

			return [
				'severity'           => $severity,
				'critical_countries' => 'critical' === $severity ? [ self::WORLD_REGION_CODE ] : [],
			];
		}

		$is_feed_issue      = false;
		$severity           = '';
		$countries          = [];
		$critical_countries = [];
		foreach ( $destinations as $destination ) {
			if ( ! $this->is_feed_reporting_context( $destination['reportingContext'] ?? null ) ) {
				continue;
			}

			$is_feed_issue = true;
			foreach ( $destination['impacts'] ?? [] as $impact ) {
				$impact_severity = empty( $impact['severity'] ) ? '' : $this->account_issue_severity( (string) $impact['severity'] );
				$region          = empty( $impact['regionCode'] ) ? '' : $impact['regionCode'];

				$severity = $this->get_higher_account_issue_severity( $severity, $impact_severity );
				if ( '' !== $region ) {
					$countries[] = $region;
				}
				if ( 'critical' === $impact_severity ) {
					$critical_countries[] = '' !== $region ? $region : self::WORLD_REGION_CODE;
				}
			}
		}

		if ( ! $is_feed_issue ) {
			return null;
		}

		if ( '' === $severity ) {
			$severity = $this->account_issue_severity( (string) ( $issue['severity'] ?? '' ) );
			if ( 'critical' === $severity ) {
				$critical_countries = $countries ?: [ self::WORLD_REGION_CODE ];
			}
		}

		return [
			'severity'           => $severity,
			'critical_countries' => $critical_countries,
		];
	}

	/**
	 * Get the higher of two account issue severities.
	 *
	 * @since 3.12.0
	 *
	 * @param string $a Severity, or '' for none.
	 * @param string $b Severity, or '' for none.
	 *
	 * @return string
	 */
	protected function get_higher_account_issue_severity( string $a, string $b ): string {
		return ( self::ACCOUNT_ISSUE_SEVERITY_RANK[ $b ] ?? 0 ) > ( self::ACCOUNT_ISSUE_SEVERITY_RANK[ $a ] ?? 0 ) ? $b : $a;
	}

	/**
	 * Apply the issue overrides to a Shopping ads and free listings account issue and keep only what the feed issue summary reads.
	 *
	 * @since 3.12.0
	 *
	 * @param array $issue `code`, `issue`, `severity` and `critical_countries`.
	 *
	 * @return array `code`, `severity` and the sorted, unique `critical_countries`, which is empty unless the severity is still critical.
	 */
	protected function finalize_feed_account_issue( array $issue ): array {
		$overridden = $this->maybe_override_issue_values(
			$issue + [
				'action'     => '',
				'action_url' => '',
			]
		);
		$countries  = 'critical' === $overridden['severity'] ? array_values( array_unique( $issue['critical_countries'] ) ) : [];
		sort( $countries );

		return [
			'code'               => $issue['code'],
			'severity'           => $overridden['severity'],
			'critical_countries' => $countries,
		];
	}

	/**
	 * Extract the region codes where a Merchant API account issue impacts Shopping ads or free listings.
	 *
	 * @param array $issue AccountIssue resource, decoded as an array.
	 *
	 * @return string[]
	 */
	protected function account_issue_region_codes( array $issue ): array {
		$codes = [];
		foreach ( $issue['impactedDestinations'] ?? [] as $destination ) {
			if ( ! $this->is_feed_reporting_context( $destination['reportingContext'] ?? null ) ) {
				continue;
			}

			foreach ( $destination['impacts'] ?? [] as $impact ) {
				if ( ! empty( $impact['regionCode'] ) ) {
					$codes[] = $impact['regionCode'];
				}
			}
		}

		return $codes;
	}

	/**
	 * Derive the issue code from a Merchant API account issue resource name
	 * (accounts/{account}/issues/{issue}).
	 *
	 * @param string $name
	 *
	 * @return string
	 */
	protected function account_issue_code( string $name ): string {
		if ( '' === $name ) {
			return '';
		}

		$parts = explode( '/', $name );

		// The Merchant API uses kebab-case issue ids, while the Content API codes
		// (and the maybe_override_issue_values matches) are snake_case. Normalize so
		// the override matching and the stored code keep the pre-migration convention.
		return str_replace( '-', '_', (string) end( $parts ) );
	}

	/**
	 * Map a Merchant API account issue severity.
	 *
	 * CRITICAL, ERROR and SUGGESTION keep the pre-migration lower-case values.
	 * SEVERITY_UNSPECIFIED (and any unrecognized value) folds into 'error' so the
	 * issue stays in the error bucket for both get_issue_severity() and the
	 * only-errors filter.
	 *
	 * @param string $severity
	 *
	 * @return string
	 */
	protected function account_issue_severity( string $severity ): string {
		$severity = strtolower( $severity );

		return in_array( $severity, [ 'critical', self::SEVERITY_ERROR, 'suggestion' ], true ) ? $severity : self::SEVERITY_ERROR;
	}

	/**
	 * Custom issues can be added to the merchant issues table.
	 *
	 * @since 1.2.0
	 */
	protected function refresh_custom_merchant_issues() {
		$custom_issues = apply_filters( 'woocommerce_gla_custom_merchant_issues', [], $this->cache_created_time );

		if ( empty( $custom_issues ) ) {
			return;
		}

		/** @var MerchantIssueQuery $issue_query */
		$issue_query = $this->container->get( MerchantIssueQuery::class );
		$issue_query->update_or_insert( $custom_issues );
	}

	/**
	 * Refresh product issues in the merchant issues table.
	 *
	 * @param array $product_issues Array of product issues.
	 * @throws InvalidQuery If an invalid column name is provided.
	 * @throws NotFoundExceptionInterface  If the class is not found in the container.
	 * @throws ContainerExceptionInterface If the container throws an exception.
	 */
	protected function refresh_product_issues( array $product_issues ): void {
		$stale_row_ids = $this->merge_issue_countries_from_earlier_pages( $product_issues );

		// Alphabetize all product/issue country lists.
		array_walk(
			$this->product_issue_countries,
			function ( &$countries ) {
				sort( $countries );
			}
		);

		// Product issue cleanup: sort by unique key for a deterministic write order
		// and encode applicable countries. The countries are de-duplicated: the source
		// repeats them once per reporting context, and merging earlier pages in would
		// compound that repetition.
		ksort( $product_issues );
		$product_issues = array_map(
			function ( $unique_key, $issue ) {
				$issue['severity']             = $this->get_higher_product_issue_severity(
					$issue['severity'],
					$this->earlier_page_issue_severities[ $unique_key ] ?? null
				);
				$issue['applicable_countries'] = wp_json_encode(
					array_values( array_unique( $this->product_issue_countries[ $unique_key ] ) )
				);
				return $issue;
			},
			array_keys( $product_issues ),
			$product_issues
		);

		/** @var MerchantIssueQuery $issue_query */
		$issue_query = $this->container->get( MerchantIssueQuery::class );
		$issue_query->update_or_insert( array_values( $product_issues ) );

		// Deleted only after the merged rows are written: a page interrupted in
		// between leaves duplicate rows, which the next page or cycle absorbs,
		// instead of losing the countries collected by earlier pages.
		if ( ! empty( $stale_row_ids ) ) {
			$this->container->get( MerchantIssueTable::class )->delete_by_ids( $stale_row_ids );
		}
	}

	/**
	 * Fold in the product issue rows written by the pages processed before this one.
	 *
	 * One status refresh spans several list pages, each processed in its own
	 * scheduled action, and a product synced to several feeds (markets, and
	 * languages with WPML) can have its Merchant Center entries spread over
	 * several of those pages. Each page only sees the item-level issues of its
	 * own entries, so the rows written so far carry the applicable countries of
	 * earlier pages. Merging them into this page's countries, and replacing them
	 * because the table has no unique key an upsert could update through, leaves
	 * one row per product and issue whose country list is the union across all
	 * of the product's entries, the same result a single-page refresh produces.
	 * The highest severity of the folded-in rows is kept the same way.
	 *
	 * @since 3.9.3
	 *
	 * @param array $product_issues Product issue rows about to be written, keyed by product ID and hashed issue text.
	 *
	 * @return int[] IDs of the folded-in rows, for deletion once the merged rows are written.
	 * @throws NotFoundExceptionInterface  If the class is not found in the container.
	 * @throws ContainerExceptionInterface If the container throws an exception.
	 */
	protected function merge_issue_countries_from_earlier_pages( array $product_issues ): array {
		$this->earlier_page_issue_severities = [];

		if ( empty( $product_issues ) ) {
			return [];
		}

		/** @var MerchantIssueQuery $issue_query */
		$issue_query = $this->container->get( MerchantIssueQuery::class );
		$issue_query->where( 'product_id', array_unique( array_column( $product_issues, 'product_id' ) ), 'IN' );
		$issue_query->where( 'source', 'mc' );
		$issue_query->where( 'type', self::TYPE_PRODUCT );

		$stale_row_ids = [];
		foreach ( $issue_query->get_results() as $row ) {
			$unique_key = $row['product_id'] . '__' . md5( $row['issue'] );
			if ( ! isset( $product_issues[ $unique_key ] ) ) {
				continue;
			}

			$stale_row_ids[] = (int) $row['id'];

			$this->earlier_page_issue_severities[ $unique_key ] = $this->get_higher_product_issue_severity(
				$this->earlier_page_issue_severities[ $unique_key ] ?? null,
				$row['severity'] ?? null
			);

			$stored_countries = json_decode( $row['applicable_countries'], true );

			$this->product_issue_countries[ $unique_key ] = array_merge(
				$this->product_issue_countries[ $unique_key ] ?? [],
				is_array( $stored_countries ) ? $stored_countries : []
			);
		}

		return $stale_row_ids;
	}

	/**
	 * Include local presync product validation issues in the merchant issues table.
	 */
	protected function refresh_presync_product_issues(): void {
		/** @var MerchantIssueQuery $issue_query */
		$issue_query  = $this->container->get( MerchantIssueQuery::class );
		$created_at   = $this->cache_created_time->format( 'Y-m-d H:i:s' );
		$issue_action = __( 'Update this attribute in your product data', 'google-listings-and-ads' );

		/** @var ProductMetaQueryHelper $product_meta_query_helper */
		$product_meta_query_helper = $this->container->get( ProductMetaQueryHelper::class );
		// Get all MC statuses.
		$all_errors = $product_meta_query_helper->get_all_values( ProductMetaHandler::KEY_ERRORS );

		$chunk_size     = apply_filters( 'woocommerce_gla_merchant_status_presync_issues_chunk', 500 );
		$product_issues = [];
		foreach ( $all_errors as $product_id => $presync_errors ) {
			// Don't create issues with empty descriptions
			// or for variable parents (they contain issues of all children).
			$error = $presync_errors[ array_key_first( $presync_errors ) ];
			if ( empty( $error ) || ! is_string( $error ) ) {
				continue;
			}

			$product = get_post( $product_id );
			// Don't store pre-sync errors for unpublished (draft, trashed) products.
			if ( 'publish' !== get_post_status( $product ) ) {
				continue;
			}

			foreach ( $presync_errors as $text ) {
				// Variable parents can mix their own string errors with nested arrays of
				// variation errors, which are already stored under the variation's own ID.
				if ( empty( $text ) || ! is_string( $text ) ) {
					continue;
				}

				$issue_parts      = $this->parse_presync_issue_text( $text );
				$product_issues[] = $this->maybe_override_issue_values(
					[
						'product'              => $product->post_title,
						'product_id'           => $product_id,
						'code'                 => $issue_parts['code'],
						'severity'             => self::SEVERITY_ERROR,
						'issue'                => $issue_parts['issue'],
						'action'               => $issue_action,
						'action_url'           => 'https://support.google.com/merchants/answer/10538362?hl=en&ref_topic=6098333',
						'applicable_countries' => '["all"]',
						'source'               => 'pre-sync',
						'created_at'           => $created_at,
					]
				);
			}

			// Do update-or-insert in chunks.
			if ( count( $product_issues ) >= $chunk_size ) {
				$issue_query->update_or_insert( $product_issues );
				$product_issues = [];
			}
		}

		// Handle any leftover issues.
		$issue_query->update_or_insert( $product_issues );
	}

	/**
	 * Convert one page of Merchant API products into product view statuses and process them.
	 *
	 * Replaces the product_view report as the driver of the status refresh: the aggregated
	 * status is derived from each product's destination statuses, and the same page of
	 * products doubles as the item-level issue source, so no further request is needed.
	 *
	 * @since 3.9.3
	 *
	 * @param Product[] $products One page of Merchant API products.
	 */
	public function process_mapi_products( array $products ): void {
		$this->page_disapproved_product_ids = [];
		$this->page_approved_product_ids    = [];
		$this->page_issue_codes             = [];
		$product_helper                     = $this->container->get( ProductHelper::class );
		$statuses                           = [];
		$products_by_google_id              = [];
		$disapproved_ids                    = [];
		$approved_ids                       = [];

		foreach ( $products as $product ) {
			$product_status = $product->get_product_status();
			$aggregated     = $product_status ? $product_status->get_aggregated_reporting_context_status() : '';

			// No destination statuses yet: the product is still processing, and the
			// product_view report would not return it either. Skip it for parity.
			if ( '' === $aggregated ) {
				continue;
			}

			$wc_product_id = $product_helper->get_wc_product_id( $product->get_id() );
			if ( ! $wc_product_id ) {
				continue;
			}

			$expiration_date = null;
			if ( $product_status->get_google_expiration_date() ) {
				try {
					$expiration_date = new DateTime( $product_status->get_google_expiration_date() );
				} catch ( Exception $e ) {
					// An unparsable timestamp only loses the expiring hint; it must not
					// fail the page and, through the retry chain, kill the refresh.
					$expiration_date = null;
				}
			}

			// The stored status covers Shopping ads and free listings when those programs have a status,
			// so a product that only other programs limit still shows as approved. Otherwise it covers
			// every program.
			$feed_aggregated = $product_status->get_aggregated_status_for_reporting_contexts( self::FEED_ISSUE_REPORTING_CONTEXTS );
			$feed_status     = MCStatus::from_aggregated_reporting_context_status( $feed_aggregated );
			$status          = '' === $feed_aggregated ? MCStatus::from_aggregated_reporting_context_status( $aggregated ) : $feed_status;

			if ( MCStatus::DISAPPROVED === $feed_status ) {
				$disapproved_ids[ $wc_product_id ] = true;
			} elseif ( in_array( $feed_status, [ MCStatus::APPROVED, MCStatus::PARTIALLY_APPROVED ], true ) ) {
				$approved_ids[ $wc_product_id ] = true;
			}

			// Each market's offer is a separate entry, and the status below keeps only the last one.
			$statuses[ $wc_product_id ] = [
				'mc_id'           => $product->get_id(),
				'product_id'      => $wc_product_id,
				'status'          => $status,
				'expiration_date' => $expiration_date,
			];

			$products_by_google_id[ $product->get_id() ] = $product;
		}

		$this->process_product_statuses( $statuses, $products_by_google_id );
		$this->page_disapproved_product_ids = array_keys( $disapproved_ids );
		$this->page_approved_product_ids    = array_keys( $approved_ids );
	}

	/**
	 * Process product status statistics.
	 *
	 * @param array $product_view_statuses Product View statuses.
	 * @param array $products_by_google_id Merchant API products keyed by their Merchant API product id (the resource name's last segment, e.g. en~US~gla_123), the source of item-level issues. When omitted, no product issues are written.
	 * @see UpdateMerchantProductStatuses::process_items
	 *
	 * @throws NotFoundExceptionInterface  If the class is not found in the container.
	 * @throws ContainerExceptionInterface If the container throws an exception.
	 */
	public function process_product_statuses( array $product_view_statuses, array $products_by_google_id = [] ): void {
		$this->mc_statuses = [];
		// This service is a shared singleton, so in a long-lived process the map
		// still holds the countries of previously processed pages, or of an earlier
		// refresh cycle entirely. Earlier pages of the current cycle are re-supplied
		// from their rows by merge_issue_countries_from_earlier_pages(); anything
		// older would pollute the new rows, so each page starts from an empty map.
		$this->product_issue_countries = [];

		$product_repository        = $this->container->get( ProductRepository::class );
		$this->product_data_lookup = $product_repository->find_by_ids_as_associative_array( array_column( $product_view_statuses, 'product_id' ) );

		$this->product_statuses = [
			'products' => [],
			'parents'  => [],
		];

		foreach ( $product_view_statuses as $product_status ) {

			$wc_product_id     = $product_status['product_id'];
			$mc_product_status = $product_status['status'];
			$wc_product        = $this->product_data_lookup[ $wc_product_id ] ?? null;

			if ( ! $wc_product || ! $wc_product_id ) {
				// Skip if the product does not exist in WooCommerce.
				do_action(
					'woocommerce_gla_debug_message',
					sprintf( 'Merchant Center product %s not found in this WooCommerce store.', $wc_product_id ),
					__METHOD__,
				);
				continue;
			}

			if ( $this->product_is_expiring( $product_status['expiration_date'] ) ) {
				$mc_product_status = MCStatus::EXPIRING;
			}

			// Products is used later for global product status statistics.
			$this->product_statuses['products'][ $wc_product_id ][ $mc_product_status ] = 1 + ( $this->product_statuses['products'][ $wc_product_id ][ $mc_product_status ] ?? 0 );

			// Aggregate parent statuses for mc_status postmeta.
			$wc_parent_id = $wc_product->get_parent_id();
			if ( ! $wc_parent_id ) {
				continue;
			}
			$this->product_statuses['parents'][ $wc_parent_id ][ $mc_product_status ] = 1 + ( $this->product_statuses['parents'][ $wc_parent_id ][ $mc_product_status ] ?? 0 );

		}

		$parent_keys               = array_values( array_keys( $this->product_statuses['parents'] ) );
		$parent_products           = $product_repository->find_by_ids_as_associative_array( $parent_keys );
		$this->product_data_lookup = $this->product_data_lookup + $parent_products;

		// Update each product's mc_status and then update the global statistics.
		$this->update_products_meta_with_mc_status();
		$this->update_intermediate_product_statistics();

		$product_issues = $this->get_product_issues( $product_view_statuses, $products_by_google_id );
		$this->refresh_product_issues( $product_issues );
	}

	/**
	 * Whether a product is expiring.
	 *
	 * @param DateTime|null $expiration_date
	 *
	 * @return bool Whether the product is expiring.
	 */
	protected function product_is_expiring( ?DateTime $expiration_date ): bool {
		if ( ! $expiration_date ) {
			return false;
		}

		// Products are considered expiring if they will expire within 3 days.
		return time() + 3 * DAY_IN_SECONDS > $expiration_date->getTimestamp();
	}

	/**
	 * Sum and update the intermediate product status statistics. It will group
	 * the variations for the same parent.
	 *
	 * For the case that one variation is approved and the other disapproved:
	 * 1. Give each status a priority.
	 * 2. Store the last highest priority status in `$parent_statuses`.
	 * 3. Compare if a higher priority status is found for that variable product.
	 * 4. Loop through the `$parent_statuses` array at the end to add the final status counts.
	 *
	 * @return array Product status statistics.
	 */
	protected function update_intermediate_product_statistics(): array {
		$product_statistics = self::DEFAULT_PRODUCT_STATS;

		// If the option is set, use it to sum the total quantity.
		$product_statistics_intermediate_data = $this->options->get( OptionsInterface::PRODUCT_STATUSES_COUNT_INTERMEDIATE_DATA );
		if ( $product_statistics_intermediate_data ) {
			$product_statistics              = $product_statistics_intermediate_data;
			$this->initial_intermediate_data = $product_statistics;
		}

		$product_statistics_priority = [
			MCStatus::APPROVED           => 6,
			MCStatus::PARTIALLY_APPROVED => 5,
			MCStatus::EXPIRING           => 4,
			MCStatus::PENDING            => 3,
			MCStatus::DISAPPROVED        => 2,
			MCStatus::NOT_SYNCED         => 1,
		];

		$parent_statuses = [];

		foreach ( $this->product_statuses['products'] as $product_id => $statuses ) {
			foreach ( $statuses as $status => $num_products ) {
				$product = $this->product_data_lookup[ $product_id ] ?? null;

				if ( ! $product ) {
					continue;
				}

				$parent_id = $product->get_parent_id();

				if ( ! $parent_id ) {
					$product_statistics[ $status ] += $num_products;
				} elseif ( ! isset( $parent_statuses[ $parent_id ] ) ) {
					$parent_statuses[ $parent_id ] = $status;
				} else {
					$current_parent_status = $parent_statuses[ $parent_id ];
					if ( $product_statistics_priority[ $status ] < $product_statistics_priority[ $current_parent_status ] ) {
						$parent_statuses[ $parent_id ] = $status;
					}
				}
			}
		}

		foreach ( $parent_statuses as $parent_id => $new_parent_status ) {
			$current_parent_intermediate_data_status = $product_statistics_intermediate_data['parents'][ $parent_id ] ?? null;

			if ( $current_parent_intermediate_data_status === $new_parent_status ) {
				continue;
			}

			if ( ! $current_parent_intermediate_data_status ) {
				$product_statistics[ $new_parent_status ]   += 1;
				$product_statistics['parents'][ $parent_id ] = $new_parent_status;
				continue;
			}

			// Check if the new parent status has higher priority than the previous one.
			if ( $product_statistics_priority[ $new_parent_status ] < $product_statistics_priority[ $current_parent_intermediate_data_status ] ) {
				$product_statistics[ $current_parent_intermediate_data_status ] -= 1;
				$product_statistics[ $new_parent_status ]                       += 1;
				$product_statistics['parents'][ $parent_id ]                     = $new_parent_status;
			} else {
				$product_statistics['parents'][ $parent_id ] = $current_parent_intermediate_data_status;
			}
		}

		$this->options->update( OptionsInterface::PRODUCT_STATUSES_COUNT_INTERMEDIATE_DATA, $product_statistics );

		return $product_statistics;
	}

	/**
	 * Record the page's feed issue tracking only after it has been processed successfully.
	 *
	 * Keep this state separate from the statistics consumed by older plugin versions.
	 * The token chain, and the keys a check started by an older version lacks, ensure such
	 * a check cannot publish partial counts.
	 *
	 * @since 3.11.0
	 *
	 * @param string|null $page_token      Token of the processed page; null for the first page.
	 * @param string|null $next_page_token Token of the next page; null for the last page.
	 */
	public function record_feed_issue_page( ?string $page_token, ?string $next_page_token ): void {
		try {
			$tracking = null === $page_token
				? [
					'next_page_token'      => null,
					'product_ids'          => [],
					'approved_product_ids' => [],
					'issue_codes'          => [],
					'account_issues'       => $this->feed_account_issues,
				]
				: $this->options->get( OptionsInterface::FEED_ISSUE_TRACKING );

			if ( ! $this->is_feed_issue_tracking( $tracking ) || $page_token !== $tracking['next_page_token'] ) {
				$this->options->delete( OptionsInterface::FEED_ISSUE_TRACKING );
				return;
			}

			// Old versions read product_ids, the products with an offer disapproved in any market.
			$tracking['product_ids']          += array_fill_keys( $this->get_page_top_level_product_ids( $this->page_disapproved_product_ids ), true );
			$tracking['approved_product_ids'] += array_fill_keys( $this->get_page_top_level_product_ids( $this->page_approved_product_ids ), true );
			foreach ( $this->page_issue_codes as $product_id => $codes ) {
				$tracking['issue_codes'][ $product_id ] = ( $tracking['issue_codes'][ $product_id ] ?? [] ) + $codes;
			}
			$tracking['next_page_token'] = $next_page_token;
			$this->options->update( OptionsInterface::FEED_ISSUE_TRACKING, $tracking );
		} catch ( Throwable $e ) {
			do_action( 'woocommerce_gla_debug_message', 'Unable to record feed issue page: ' . $e->getMessage(), __METHOD__ );
		}
	}

	/**
	 * Whether a value is feed issue tracking with every key this version records.
	 *
	 * Tracking started by an older version lacks some keys, so its check is not summarized.
	 *
	 * @since 3.11.0
	 *
	 * @param mixed $tracking
	 *
	 * @return bool
	 */
	private function is_feed_issue_tracking( $tracking ): bool {
		return is_array( $tracking )
			&& array_key_exists( 'next_page_token', $tracking )
			&& is_array( $tracking['product_ids'] ?? null )
			&& is_array( $tracking['approved_product_ids'] ?? null )
			&& is_array( $tracking['issue_codes'] ?? null )
			&& array_key_exists( 'account_issues', $tracking );
	}

	/**
	 * Get the top-level product IDs of the given products on the current page, counting a variation as its parent.
	 *
	 * @since 3.12.0
	 *
	 * @param int[] $product_ids WooCommerce product IDs.
	 *
	 * @return int[]
	 */
	protected function get_page_top_level_product_ids( array $product_ids ): array {
		$ids = [];
		foreach ( $product_ids as $product_id ) {
			$product = $this->product_data_lookup[ $product_id ] ?? null;
			if ( ! $product ) {
				continue;
			}

			$ids[] = $product->get_parent_id() ?: $product_id;
		}

		return $ids;
	}

	/**
	 * Calculate the total count of products in the MC using the statistics.
	 *
	 * @since 2.6.4
	 *
	 * @param array $statistics
	 *
	 * @return int
	 */
	protected function calculate_total_synced_product_statistics( array $statistics ): int {
		if ( ! count( $statistics ) ) {
			return 0;
		}

		$synced_status_values = array_values( array_diff( $statistics, [ $statistics[ MCStatus::NOT_SYNCED ] ] ) );
		return array_sum( $synced_status_values );
	}

	/**
	 * Handle the failure of the Merchant Center statuses fetching.
	 *
	 * @since 2.6.4
	 *
	 * @param string $error_message The error message.
	 *
	 * @throws NotFoundExceptionInterface  If the class is not found in the container.
	 * @throws ContainerExceptionInterface If the container throws an exception.
	 */
	public function handle_failed_mc_statuses_fetching( string $error_message = '' ): void {
		// Reset the intermediate data to the initial state when starting the job.
		$this->options->update( OptionsInterface::PRODUCT_STATUSES_COUNT_INTERMEDIATE_DATA, $this->initial_intermediate_data );
		// Let's remove any issue created during the failed fetch.
		$this->container->get( MerchantIssueTable::class )->delete_specific_product_issues( array_keys( $this->product_data_lookup ) );

		$mc_statuses = [
			'timestamp'  => $this->cache_created_time->getTimestamp(),
			'statistics' => null,
			'loading'    => false,
			'error'      => $error_message,
		];

		$this->container->get( TransientsInterface::class )->set(
			Transients::MC_STATUSES,
			$mc_statuses,
			$this->get_status_lifetime()
		);
	}


	/**
	 * Handle the completion of the Merchant Center statuses fetching.
	 *
	 * @since 2.6.4
	 */
	public function handle_complete_mc_statuses_fetching() {
		$intermediate_data = $this->options->get( OptionsInterface::PRODUCT_STATUSES_COUNT_INTERMEDIATE_DATA, self::DEFAULT_PRODUCT_STATS );

		unset( $intermediate_data['parents'] );

		$total_synced_products = $this->calculate_total_synced_product_statistics( $intermediate_data );

		/** @var ProductRepository $product_repository */
		$product_repository                        = $this->container->get( ProductRepository::class );
		$intermediate_data[ MCStatus::NOT_SYNCED ] = count(
			$product_repository->find_all_product_ids()
		) - $total_synced_products;

		$mc_statuses = [
			'timestamp'  => $this->cache_created_time->getTimestamp(),
			'statistics' => $intermediate_data,
			'loading'    => false,
			'error'      => null,
		];

		$this->container->get( TransientsInterface::class )->set(
			Transients::MC_STATUSES,
			$mc_statuses,
			$this->get_status_lifetime()
		);

		try {
			$tracking = $this->options->get( OptionsInterface::FEED_ISSUE_TRACKING );
			$this->options->delete( OptionsInterface::FEED_ISSUE_TRACKING );
			if ( $this->is_feed_issue_tracking( $tracking ) && null === $tracking['next_page_token'] ) {
				$this->save_feed_issue_summary( $tracking );
			}
		} catch ( Throwable $e ) {
			do_action( 'woocommerce_gla_debug_message', 'Unable to save feed issue summary: ' . $e->getMessage(), __METHOD__ );
		}

		$this->delete_product_statuses_count_intermediate_data();
	}

	/**
	 * Save the feed-blocking issue counts of the completed status check, for the WC Tracker snapshot.
	 *
	 * Merchant Center issue counts and codes cover Shopping ads and free listings only
	 * (FEED_ISSUE_REPORTING_CONTEXTS). Product counts count a variable product once.
	 *
	 * @since 3.11.0
	 *
	 * @param array $tracking Feed issue tracking of the completed check, from record_feed_issue_page().
	 */
	protected function save_feed_issue_summary( array $tracking ): void {
		/** @var ProductMetaQueryHelper $product_meta_query_helper */
		$product_meta_query_helper = $this->container->get( ProductMetaQueryHelper::class );
		/** @var MerchantIssueTable $issue_table */
		$issue_table = $this->container->get( MerchantIssueTable::class );

		$synced_statuses = array_values( array_diff( MCStatus::ALLOWED_VALUES, [ MCStatus::NOT_SYNCED ] ) );
		$account_issues  = is_array( $tracking['account_issues'] ) ? $tracking['account_issues'] : null;

		$summary = [
			'blocking_account_issue_count' => null === $account_issues ? null : count(
				array_filter(
					$account_issues,
					function ( array $issue ): bool {
						return in_array( $issue['severity'], self::BLOCKING_SEVERITIES, true );
					}
				)
			),
			'disapproved_product_count'    => count( $tracking['product_ids'] ),
			'error_issue_product_count'    => count( $tracking['issue_codes'] ),
			'presync_error_product_count'  => $issue_table->count_products_with_issues( 'pre-sync' ),
			'synced_product_count'         => $product_meta_query_helper->count_products_by_value( ProductMetaHandler::KEY_MC_STATUS, $synced_statuses ),
		];

		// Keep the previous summary rather than saving a failed count as zero.
		$failed_counts = array_keys( $summary, null, true );
		if ( ! empty( $failed_counts ) ) {
			do_action( 'woocommerce_gla_debug_message', 'Unable to save feed issue summary; failed counts: ' . implode( ', ', $failed_counts ), __METHOD__ );
			return;
		}

		$summary += $this->get_feed_issue_details( $tracking, $account_issues, $issue_table );

		$this->options->update( OptionsInterface::FEED_ISSUE_SUMMARY, $summary );
	}

	/**
	 * Get the issue codes and approved product count of the completed status check, saved beside the feed issue counts.
	 *
	 * Only codes, counts, an enum and a timestamp are returned. A failed read leaves its own keys null,
	 * and any error leaves every key null, so a failure here never discards the feed issue counts.
	 *
	 * @since 3.12.0
	 *
	 * @param array              $tracking       Feed issue tracking of the completed check.
	 * @param array[]            $account_issues Shopping ads and free listings account issues of the check.
	 * @param MerchantIssueTable $issue_table
	 *
	 * @return array
	 */
	private function get_feed_issue_details( array $tracking, array $account_issues, MerchantIssueTable $issue_table ): array {
		$details = array_fill_keys( self::FEED_ISSUE_DETAIL_FIELDS, null );

		try {
			$details['feed_issue_summary_checked_at'] = time();

			// A product with an offer disapproved in any market counts only as disapproved, so
			// approved_product_count + disapproved_product_count never exceeds synced_product_count.
			$details['approved_product_count'] = count( array_diff_key( $tracking['approved_product_ids'], $tracking['product_ids'] ) );

			$details = array_merge( $details, $this->summarize_account_issues( $account_issues ) );

			$filter_codes = $issue_table->get_account_issue_codes( 'filter' );
			if ( null !== $filter_codes ) {
				$plugin_codes = array_values( array_unique( array_intersect( $filter_codes, self::PLUGIN_ACCOUNT_ISSUE_CODES ) ) );
				sort( $plugin_codes );
				$details['plugin_issue_codes'] = $plugin_codes;
			}

			$top_codes = [
				'top_product_issue_codes' => $this->get_top_feed_product_issue_codes( $tracking['issue_codes'], 5 ),
				'top_presync_issue_codes' => $issue_table->get_top_issue_codes( 'pre-sync', [], 5 ),
			];
			foreach ( $top_codes as $key => $codes ) {
				if ( null === $codes ) {
					continue;
				}

				$details[ $key ] = [];
				foreach ( $codes as $code => $product_count ) {
					// Codes are ordered by count, so a sanitized code that collides keeps the higher count.
					$details[ $key ] += [ $this->sanitize_feed_issue_code( (string) $code ) => $product_count ];
				}
			}
		} catch ( Throwable $e ) {
			do_action( 'woocommerce_gla_debug_message', 'Unable to read feed issue details: ' . $e->getMessage(), __METHOD__ );
			return array_fill_keys( array_keys( $details ), null );
		}

		$failed_details = array_keys( $details, null, true );
		if ( ! empty( $failed_details ) ) {
			do_action( 'woocommerce_gla_debug_message', 'Unable to read feed issue details: ' . implode( ', ', $failed_details ), __METHOD__ );
		}

		return $details;
	}

	/**
	 * Get the most common product issue codes, with the number of products having each.
	 *
	 * @since 3.12.0
	 *
	 * @param array[] $issue_codes Issue codes keyed by top-level product ID, as `[ product ID => [ code => true ] ]`.
	 * @param int     $limit       Maximum number of codes to return.
	 *
	 * @return int[] Product counts keyed by code, most common first (ties by code).
	 */
	private function get_top_feed_product_issue_codes( array $issue_codes, int $limit ): array {
		$counts = [];
		foreach ( $issue_codes as $codes ) {
			foreach ( array_keys( $codes ) as $code ) {
				$code = (string) $code;
				if ( '' !== $code ) {
					$counts[ $code ] = ( $counts[ $code ] ?? 0 ) + 1;
				}
			}
		}

		$codes = array_map( 'strval', array_keys( $counts ) );
		usort(
			$codes,
			function ( string $a, string $b ) use ( $counts ): int {
				return $counts[ $b ] <=> $counts[ $a ] ?: strcmp( $a, $b );
			}
		);

		$top = [];
		foreach ( array_slice( $codes, 0, $limit ) as $code ) {
			$top[ $code ] = $counts[ $code ];
		}

		return $top;
	}

	/**
	 * Summarize the Shopping ads and free listings account issues for the feed issue summary.
	 *
	 * Gives the critical count, the blocking codes and the critical coverage of the target countries.
	 *
	 * @since 3.12.0
	 *
	 * @param array[] $issues Issues with `code`, `severity` and `critical_countries`, from finalize_feed_account_issue().
	 *
	 * @return array
	 */
	private function summarize_account_issues( array $issues ): array {
		$critical_count    = 0;
		$codes             = [];
		$covered_countries = [];
		$covers_all        = false;

		foreach ( $issues as $issue ) {
			$severity = $issue['severity'];
			if ( ! in_array( $severity, self::BLOCKING_SEVERITIES, true ) ) {
				continue;
			}

			$code = $this->sanitize_feed_issue_code( (string) $issue['code'] );
			if ( 'critical' !== ( $codes[ $code ] ?? '' ) ) {
				$codes[ $code ] = $severity;
			}

			if ( 'critical' !== $severity ) {
				continue;
			}

			++$critical_count;

			// The World region means the issue is critical in every country.
			$countries  = (array) $issue['critical_countries'];
			$covers_all = $covers_all || in_array( self::WORLD_REGION_CODE, $countries, true );
			foreach ( $countries as $country ) {
				if ( is_string( $country ) ) {
					$covered_countries[ $country ] = true;
				}
			}
		}

		// Keep at most 10 codes: critical codes first, then error codes, each in code order.
		ksort( $codes, SORT_STRING );
		$codes = array_slice( array_intersect( $codes, [ 'critical' ] ) + $codes, 0, 10, true );

		return [
			'critical_account_issue_count' => $critical_count,
			'account_issue_codes'          => $codes,
			'critical_covers_all_targets'  => $this->get_critical_target_coverage( $covers_all, array_keys( $covered_countries ) ),
		];
	}

	/**
	 * Get how much of the target countries the critical account issues cover.
	 *
	 * The target countries are those of every market that syncs products: the primary market's
	 * target audience and each participating secondary market's country.
	 *
	 * @since 3.12.0
	 *
	 * @param bool     $covers_all        Whether a critical issue applies to every country.
	 * @param string[] $covered_countries Countries where the critical issues are critical.
	 *
	 * @return string 'yes' when every target country is covered, 'partial' when some are, otherwise 'no'.
	 */
	private function get_critical_target_coverage( bool $covers_all, array $covered_countries ): string {
		if ( $covers_all ) {
			return 'yes';
		}

		if ( empty( $covered_countries ) ) {
			return 'no';
		}

		/** @var MarketService $market_service */
		$market_service   = $this->container->get( MarketService::class );
		$target_countries = $market_service->get_all_countries();
		$covered_targets  = array_intersect( $target_countries, $covered_countries );

		if ( empty( $covered_targets ) ) {
			return 'no';
		}

		return count( $covered_targets ) === count( $target_countries ) ? 'yes' : 'partial';
	}

	/**
	 * Replace any character outside [A-Za-z0-9_] in an issue code with `_` and cap it at 64 characters.
	 *
	 * @since 3.12.0
	 *
	 * @param string $code
	 *
	 * @return string
	 */
	private function sanitize_feed_issue_code( string $code ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9_]/', '_', $code ), 0, 64 );
	}


	/**
	 * Update the Merchant Center status for each product.
	 */
	protected function update_products_meta_with_mc_status() {
		// Generate a product_id=>mc_status array.
		$new_product_statuses = [];
		foreach ( $this->product_statuses as $types ) {
			foreach ( $types as $product_id => $statuses ) {
				if ( isset( $statuses[ MCStatus::PENDING ] ) ) {
					$new_product_statuses[ $product_id ] = MCStatus::PENDING;
				} elseif ( isset( $statuses[ MCStatus::EXPIRING ] ) ) {
					$new_product_statuses[ $product_id ] = MCStatus::EXPIRING;
				} elseif ( isset( $statuses[ MCStatus::APPROVED ] ) ) {
					if ( count( $statuses ) > 1 ) {
						$new_product_statuses[ $product_id ] = MCStatus::PARTIALLY_APPROVED;
					} else {
						$new_product_statuses[ $product_id ] = MCStatus::APPROVED;
					}
				} else {
					$new_product_statuses[ $product_id ] = array_key_first( $statuses );
				}
			}
		}

		foreach ( $new_product_statuses as $product_id => $new_status ) {
			$product = $this->product_data_lookup[ $product_id ] ?? null;

			// At this point, the product should exist in WooCommerce but in the case that product is not found, log it.
			if ( ! $product ) {
				do_action(
					'woocommerce_gla_debug_message',
					sprintf( 'Merchant Center product with WooCommerce ID %d is not found in this store.', $product_id ),
					__METHOD__,
				);
				continue;
			}

			$product->add_meta_data( $this->prefix_meta_key( ProductMetaHandler::KEY_MC_STATUS ), $new_status, true );
			// We use save_meta_data so we don't trigger the woocommerce_update_product hook and the Syncer Hooks.
			$product->save_meta_data();
		}
	}

	/**
	 * Allows a hook to modify the lifetime of the statuses data.
	 *
	 * @return int
	 */
	protected function get_status_lifetime(): int {
		return apply_filters( 'woocommerce_gla_mc_status_lifetime', self::STATUS_LIFETIME );
	}

	/**
	 * Valid issues types for issue type filter.
	 *
	 * @return string[]
	 */
	protected function get_valid_issue_types(): array {
		return [
			self::TYPE_ACCOUNT,
			self::TYPE_PRODUCT,
		];
	}

	/**
	 * Parse the code and formatted issue text out of the presync validation error text.
	 *
	 * Converts the error strings:
	 * "[attribute] Error message." > "Error message [attribute]"
	 *
	 * Note:
	 * If attribute is an array the name can be "[attribute[0]]".
	 * So we need to match the additional set of square brackets.
	 *
	 * @param string $text
	 *
	 * @return string[] With indexes `code` and `issue`
	 */
	protected function parse_presync_issue_text( string $text ): array {
		$matches = [];
		preg_match( '/^\[([^\]]+\]?)\]\s*(.+)$/', $text, $matches );
		if ( count( $matches ) !== 3 ) {
			return [
				'code'  => 'presync_error_attrib_' . md5( $text ),
				'issue' => $text,
			];
		}

		// Convert attribute name "imageLink" to "image".
		if ( 'imageLink' === $matches[1] ) {
			$matches[1] = 'image';
		}

		// Convert attribute name "additionalImageLinks[]" to "galleryImage".
		if ( str_starts_with( $matches[1], 'additionalImageLinks' ) ) {
			$matches[1] = 'galleryImage';
		}

		$matches[2] = trim( $matches[2], ' .' );
		return [
			'code'  => 'presync_error_' . $matches[1],
			'issue' => "{$matches[2]} [{$matches[1]}]",
		];
	}

	/**
	 * Return a standardized Merchant Issue severity value.
	 *
	 * @param array $row
	 *
	 * @return string
	 */
	protected function get_issue_severity( array $row ): string {
		$is_warning = in_array( $row['severity'], self::WARNING_SEVERITIES, true );

		return $is_warning ? self::SEVERITY_WARNING : self::SEVERITY_ERROR;
	}

	/**
	 * In very rare instances, issue values need to be overridden manually.
	 *
	 * @param array $issue
	 *
	 * @return array The original issue with any possibly overridden values.
	 */
	private function maybe_override_issue_values( array $issue ): array {
		/**
		 * Code 'merchant_quality_low' for matching the original issue.
		 * Ref: https://developers.google.com/shopping-content/guides/account-issues#merchant_quality_low
		 *
		 * Issue string "Account isn't eligible for free listings" for matching
		 * the updated copy after Free and Enhanced Listings merge.
		 *
		 * TODO: Remove the condition of matching the $issue['issue']
		 *       if its issue code is the same as 'merchant_quality_low'
		 *       after Google replaces the issue title on their side.
		 */
		if ( 'merchant_quality_low' === $issue['code'] || "Account isn't eligible for free listings" === $issue['issue'] ) {
			$issue['issue']      = 'Show products on additional surfaces across Google through product feed';
			$issue['severity']   = self::SEVERITY_WARNING;
			$issue['action_url'] = 'https://support.google.com/merchants/answer/9199328?hl=en';
		}

		/**
		 * Reference: https://github.com/woocommerce/google-listings-and-ads/issues/1688
		 */
		if ( 'home_page_issue' === $issue['code'] ) {
			$issue['issue']      = 'Website claim is lost, need to re verify and claim your website. Please reference the support link';
			$issue['action_url'] = 'https://woocommerce.com/document/google-for-woocommerce/faq/#reverify-website';
		}

		/**
		 * A 'dataSource' presync issue's default action ("Update this attribute in your product
		 * data") is wrong for either of its two known causes — there is no such attribute, and
		 * following the generic link sends the merchant looking for a fix that doesn't exist.
		 * Point them at data-source configuration guidance instead, with text matching the cause.
		 *
		 * The fileInput cause is matched on the bare field name rather than the surrounding
		 * sentence, since the reported message quotes the field inconsistently across accounts.
		 */
		if ( 'presync_error_dataSource' === $issue['code'] ) {
			if ( false !== stripos( $issue['issue'], 'does not match product channel' ) ) {
				$issue['action']     = __( "This data source isn't set up to sync online products; check your Merchant Center data sources", 'google-listings-and-ads' );
				$issue['action_url'] = 'https://support.google.com/merchants/answer/13982673';
			} elseif ( false !== stripos( $issue['issue'], 'fileInput' ) ) {
				$issue['action']     = __( "This data source isn't set up to accept products from Google for WooCommerce; check your Merchant Center data sources", 'google-listings-and-ads' );
				$issue['action_url'] = 'https://support.google.com/merchants/answer/13982673';
			}
		}

		return $issue;
	}

	/**
	 * Getter for get_cache_created_time
	 *
	 * @return DateTime The DateTime stored in cache_created_time
	 */
	public function get_cache_created_time(): DateTime {
		return $this->cache_created_time;
	}
}
