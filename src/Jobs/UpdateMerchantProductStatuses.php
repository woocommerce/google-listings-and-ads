<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are context-neutral data; escape only at the eventual output boundary.
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\ActionScheduler\ActionSchedulerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiProductsService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Class UpdateMerchantProductStatuses
 *
 * Update Product Stats
 *
 * Note: The job will not start if it is already running or if the Google Merchant Center account is not connected.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Jobs
 *
 * @since 2.6.4
 */
class UpdateMerchantProductStatuses extends AbstractActionSchedulerJob {
	/**
	 * @var MerchantCenterService
	 */
	protected $merchant_center;

	/**
	 * @var MapiProductsService
	 */
	protected $mapi_products;

	/**
	 * @var MerchantStatuses
	 */

	protected $merchant_statuses;

	/**
	 * UpdateMerchantProductStatuses constructor.
	 *
	 * @param ActionSchedulerInterface  $action_scheduler
	 * @param ActionSchedulerJobMonitor $monitor
	 * @param MerchantCenterService     $merchant_center
	 * @param MapiProductsService       $mapi_products
	 * @param MerchantStatuses          $merchant_statuses
	 */
	public function __construct( ActionSchedulerInterface $action_scheduler, ActionSchedulerJobMonitor $monitor, MerchantCenterService $merchant_center, MapiProductsService $mapi_products, MerchantStatuses $merchant_statuses ) {
		parent::__construct( $action_scheduler, $monitor );
		$this->merchant_center   = $merchant_center;
		$this->mapi_products     = $mapi_products;
		$this->merchant_statuses = $merchant_statuses;
	}

	/**
	 * Get the name of the job.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'update_merchant_product_statuses';
	}

	/**
	 * Can the job be scheduled.
	 *
	 * Not while the failure rate is too high: the action would be stopped as soon as
	 * it starts, and that counts as another failure, so each attempt would extend the
	 * pause instead of letting it end.
	 *
	 * @param array|null $args
	 *
	 * @return bool Returns true if the job can be scheduled.
	 */
	public function can_schedule( $args = [] ): bool {
		return parent::can_schedule( $args )
			&& $this->merchant_center->is_connected()
			&& null === $this->get_failure_rate_message();
	}

	/**
	 * Process the job.
	 *
	 * @param array $items Job arguments, optionally carrying the next_page_token to continue from.
	 *
	 * @throws JobException If the merchant product statuses cannot be retrieved.
	 */
	public function process_items( array $items ) {
		try {
			// The status service is shared, so drop the previous page's products
			// before anything here can fail and trigger the failure handler.
			$this->merchant_statuses->reset_page_state();

			$page_token      = $items['next_page_token'] ?? null;
			$next_page_token = $page_token;

			// Clear the cache if we're starting from the beginning. Strict check: a
			// pagination token is an opaque string, and PHP would treat "0" as falsy.
			if ( null === $next_page_token ) {
				$this->merchant_statuses->clear_product_statuses_cache_and_issues();
				$this->merchant_statuses->refresh_account_and_presync_issues();
			}

			// One list page per action: the token travels in the action args, exactly
			// like the report page token did, but each page also carries the item-level
			// issues, so the whole refresh costs one request per list page.
			/**
			 * Filters the page size of the status refresh source.
			 *
			 * The hook predates the list-driven refresh: it originally sized the
			 * product_view report pages, and its name is kept on purpose so caps set
			 * by constrained hosts keep working now that the pages come from
			 * products.list instead. The default stays at the report era's 500: a
			 * list entry is far heavier than a report row (productStatus carries the
			 * item-level issues with per-reporting-context country lists), so a full
			 * 1000-entry page can cost hundreds of MB of decode peak on issue-heavy
			 * catalogues. Clamped to the API range 1-1000.
			 *
			 * @param int $page_size Products per list page.
			 */
			$page_size = min( 1000, max( 1, (int) apply_filters( 'woocommerce_gla_product_view_report_page_size', 500 ) ) );

			$page            = $this->mapi_products->list_page( $next_page_token, $page_size );
			$next_page_token = $page['next_page_token'];

			$this->merchant_statuses->process_mapi_products( $page['products'] );
			$this->merchant_statuses->record_feed_issue_page( $page_token, $next_page_token );

			if ( null !== $next_page_token ) {
				$this->schedule( [ [ 'next_page_token' => $next_page_token ] ] );
			} else {
				$this->merchant_statuses->handle_complete_mc_statuses_fetching();
			}
		} catch ( Throwable $e ) {
			$this->merchant_statuses->handle_failed_mc_statuses_fetching( $e->getMessage() );
			throw new JobException( 'Error updating merchant product statuses: ' . $e->getMessage() );
		}
	}

	/**
	 * Count failures on every page of the refresh, not just this page's token.
	 *
	 * A failed page restarts from the first page, and each run hands out new page
	 * tokens, so failures with the same arguments would rarely add up to the limit
	 * and a refresh that keeps failing would restart without end.
	 *
	 * @since 3.14.0
	 *
	 * @param array $process_args The current action's arguments.
	 *
	 * @return array|null
	 */
	protected function get_failure_rate_args( array $process_args ): ?array {
		return null;
	}

	/**
	 * Restart the refresh from the first page after a failure.
	 *
	 * A failed page can reset the statistics gathered from the earlier pages, so
	 * resuming from the failed page's token would complete with partial counts.
	 *
	 * @since 3.14.0
	 *
	 * @param array $items The job items that failed.
	 *
	 * @return array
	 */
	protected function get_retry_items( array $items ): array {
		return [];
	}

	/**
	 * Schedule the job.
	 *
	 * @param array $args - arguments.
	 */
	public function schedule( array $args = [] ) {
		if ( $this->can_schedule( $args ) ) {
			$this->action_scheduler->schedule_immediate( $this->get_process_item_hook(), $args );
		}
	}

	/**
	 * The job is considered to be scheduled if the "process_item" action is currently pending or in-progress regardless of the arguments.
	 *
	 * @return bool
	 */
	public function is_scheduled(): bool {
		// We set 'args' to null so it matches any arguments. This is because it's possible to have multiple instances of the job running with different page tokens
		return $this->is_running( null );
	}

	/**
	 * Validate the failure rate of the job.
	 *
	 * @return string|void Returns an error message if the failure rate is too high, otherwise null.
	 */
	public function get_failure_rate_message() {
		try {
			$this->monitor->validate_failure_rate( $this, $this->get_process_item_hook() );
		} catch ( JobException $e ) {
			return $e->getMessage();
		}
	}
}
