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
				new BatchInvalidProductEntry( 107, 'no~NO~gla_7', [ 'invalid' => 'The item does not belong to the given data source.' ] ),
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
			$this->assertMatchesRegularExpression( '/^1\b/', $message );
			$this->assertMatchesRegularExpression( '/\b107\b/', $message );
			$this->assertMatchesRegularExpression( '/\bno~NO~gla_7\b/', $message );
			$this->assertDoesNotMatchRegularExpression( '/\bno~NO~gla_[689]\b/', $message );
			$this->assertStringContainsString( 'The item does not belong to the given data source.', $message );
		}
	}

	public function test_delete_failed_lists_up_to_ten_products() {
		$entries = array_map( [ $this, 'invalid_entry' ], range( 1, 12 ) );

		$message = NonRetryableJobException::delete_failed( $entries )->getMessage();

		// The total leads the message, the first ten products are listed, and the unlisted count ends it.
		$this->assertMatchesRegularExpression( '/^12\b/', $message );
		foreach ( range( 1, 10 ) as $wc_product_id ) {
			$this->assertMatchesRegularExpression( "/\\bno~NO~gla_{$wc_product_id}\\b/", $message );
		}
		$this->assertDoesNotMatchRegularExpression( '/\bno~NO~gla_1[12]\b/', $message );
		$this->assertSame( 10, substr_count( $message, 'Bad request' ) );
		$this->assertMatchesRegularExpression( '/\b2\D*$/', $message );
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
