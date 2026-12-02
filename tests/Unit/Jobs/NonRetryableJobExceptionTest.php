<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchInvalidProductEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchProductResponse;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleProductService;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\NonRetryableJobException;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;

/**
 * Class NonRetryableJobExceptionTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs
 */
class NonRetryableJobExceptionTest extends UnitTest {

	public function test_throw_if_delete_failed_throws_only_for_non_retryable_errors() {
		$response = new BatchProductResponse(
			[],
			[
				new BatchInvalidProductEntry( 6, 'no~NO~gla_6', [ GoogleProductService::NOT_FOUND_ERROR_REASON => 'Not found' ] ),
				new BatchInvalidProductEntry( 7, 'no~NO~gla_7', [ 'invalid' => 'The item does not belong to the given data source.' ] ),
				new BatchInvalidProductEntry( 8, 'no~NO~gla_8', [ GoogleProductService::INTERNAL_ERROR_REASON => 'Service unavailable' ] ),
				new BatchInvalidProductEntry( 9, 'no~NO~gla_9', [ GoogleProductService::NOT_FOUND_ERROR_REASON => '' ] ),
			]
		);

		try {
			NonRetryableJobException::throw_if_delete_failed( $response );
			$this->fail( 'Expected a NonRetryableJobException.' );
		} catch ( NonRetryableJobException $exception ) {
			$message = $exception->getMessage();

			// Only the non-retryable entry counts, even when a skipped entry has an empty message.
			$this->assertStringStartsWith( '1 product ', $message );
			$this->assertStringContainsString( 'WooCommerce product 7', $message );
			$this->assertStringContainsString( 'no~NO~gla_7', $message );
			$this->assertStringContainsString( 'The item does not belong to the given data source.', $message );
		}
	}

	public function test_delete_failed_lists_up_to_ten_products() {
		$entries = array_map( [ $this, 'invalid_entry' ], range( 1, 12 ) );

		$message = NonRetryableJobException::delete_failed( $entries )->getMessage();

		$this->assertStringStartsWith( '12 products could not be deleted', $message );
		$this->assertStringContainsString( 'WooCommerce product 10 (Google ID "no~NO~gla_10")', $message );
		$this->assertStringNotContainsString( 'WooCommerce product 11 ', $message );
		$this->assertStringEndsWith( '; and 2 more', $message );
	}

	/**
	 * @param int $wc_product_id
	 *
	 * @return BatchInvalidProductEntry
	 */
	protected function invalid_entry( int $wc_product_id ): BatchInvalidProductEntry {
		return new BatchInvalidProductEntry( $wc_product_id, "no~NO~gla_{$wc_product_id}", [ 'invalid' => 'Bad request' ] );
	}
}
