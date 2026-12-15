<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchInvalidProductEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchProductResponse;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleProductService;

defined( 'ABSPATH' ) || exit;

/**
 * Class NonRetryableJobException
 *
 * Thrown when a job action failed in a way that running it again with the same
 * arguments would fail the same way. The job marks the action as failed without
 * rescheduling it.
 *
 * @since 3.12.0
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Jobs
 */
class NonRetryableJobException extends JobException {

	/**
	 * The maximum number of failed products listed in the exception message.
	 */
	protected const MAX_LISTED_ENTRIES = 10;

	/**
	 * Throw if a delete response contains failures that will not be retried.
	 *
	 * Not-found failures are skipped because the product is already gone from Google Merchant Center.
	 * Internal-error failures are skipped because the product syncer handles them: it schedules a
	 * retry only while the product is under the delete failure threshold, is still found as ready to
	 * delete, and the `woocommerce_gla_products_delete_retry_on_failure` filter allows it. Otherwise
	 * nothing retries it, and the action still completes.
	 *
	 * @param BatchProductResponse $response The response of a product delete request.
	 *
	 * @throws NonRetryableJobException If any product failed to delete for a non-retryable reason.
	 */
	public static function throw_if_delete_failed( BatchProductResponse $response ): void {
		$failed_entries = array_values(
			array_filter(
				$response->get_errors(),
				static function ( $entry ): bool {
					if ( ! $entry instanceof BatchInvalidProductEntry ) {
						return false;
					}

					// Match on the error reason itself, not its message, which Google may leave empty.
					// ProductSyncer's has_error() needs a non-empty message, so it neither clears nor
					// retries a not-found or internal-error entry with an empty one. Skipping such an
					// entry here too keeps the action's outcome as it was before this check existed.
					$reasons = $entry->get_errors();

					return ! array_key_exists( GoogleProductService::NOT_FOUND_ERROR_REASON, $reasons )
						&& ! array_key_exists( GoogleProductService::INTERNAL_ERROR_REASON, $reasons );
				}
			)
		);

		if ( ! empty( $failed_entries ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are context-neutral data; escape only at the eventual output boundary.
			throw static::delete_failed( $failed_entries );
		}
	}

	/**
	 * Create a new exception instance for products that failed to delete from Google Merchant Center.
	 *
	 * @param BatchInvalidProductEntry[] $failed_entries The failed delete entries.
	 *
	 * @return static
	 */
	public static function delete_failed( array $failed_entries ): NonRetryableJobException {
		$total  = count( $failed_entries );
		$listed = array_map(
			static function ( BatchInvalidProductEntry $entry ): string {
				$errors = $entry->get_errors();

				return sprintf(
					/* translators: 1: WooCommerce product ID, 2: Google product ID, 3: error message from Google */
					__( 'WooCommerce product %1$d (Google ID "%2$s"): %3$s', 'google-listings-and-ads' ),
					$entry->get_wc_product_id(),
					(string) $entry->get_google_product_id(),
					(string) reset( $errors )
				);
			},
			array_slice( $failed_entries, 0, self::MAX_LISTED_ENTRIES )
		);

		$unlisted = $total - count( $listed );
		if ( $unlisted > 0 ) {
			$listed[] = sprintf(
				/* translators: %d: number of failed products not listed in the message */
				_n( 'and %d more', 'and %d more', $unlisted, 'google-listings-and-ads' ),
				$unlisted
			);
		}

		return new static(
			sprintf(
				/* translators: 1: number of products, 2: list of failed products */
				_n(
					'%1$d product could not be deleted from Google Merchant Center and will not be retried: %2$s',
					'%1$d products could not be deleted from Google Merchant Center and will not be retried: %2$s',
					$total,
					'google-listings-and-ads'
				),
				$total,
				implode( '; ', $listed )
			)
		);
	}
}
