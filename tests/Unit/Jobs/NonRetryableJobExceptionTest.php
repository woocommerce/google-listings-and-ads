<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs;

use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchInvalidProductEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchProductEntry;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\BatchProductResponse;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleProductService;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobException;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\NonRetryableJobException;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;

/**
 * Class NonRetryableJobExceptionTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Jobs
 */
class NonRetryableJobExceptionTest extends UnitTest {

	public function test_is_a_job_exception() {
		$this->assertInstanceOf( JobException::class, NonRetryableJobException::delete_failed( [ $this->invalid_entry( 1 ) ] ) );
	}

	public function test_throw_if_delete_failed_does_nothing_without_errors() {
		NonRetryableJobException::throw_if_delete_failed(
			new BatchProductResponse( [ new BatchProductEntry( 1, null ) ], [] )
		);

		$this->addToAssertionCount( 1 );
	}

	public function test_throw_if_delete_failed_ignores_not_found_and_internal_errors() {
		NonRetryableJobException::throw_if_delete_failed(
			new BatchProductResponse(
				[],
				[
					new BatchInvalidProductEntry( 1, 'NO~gla_1', [ GoogleProductService::NOT_FOUND_ERROR_REASON => 'Not found' ] ),
					new BatchInvalidProductEntry( 2, 'NO~gla_2', [ GoogleProductService::INTERNAL_ERROR_REASON => 'Service unavailable' ] ),
				]
			)
		);

		$this->addToAssertionCount( 1 );
	}

	public function test_throw_if_delete_failed_ignores_errors_that_are_not_invalid_entries() {
		NonRetryableJobException::throw_if_delete_failed( new BatchProductResponse( [], [ 'error' => 'boom' ] ) );

		$this->addToAssertionCount( 1 );
	}

	public function test_throw_if_delete_failed_throws_for_non_retryable_errors() {
		$this->expectException( NonRetryableJobException::class );
		$this->expectExceptionMessage(
			'1 product could not be deleted from Google Merchant Center and will not be retried: ' .
			'WooCommerce product 7 (Google ID "no~NO~gla_7"): The item does not belong to the given data source.'
		);

		NonRetryableJobException::throw_if_delete_failed(
			new BatchProductResponse(
				[],
				[
					new BatchInvalidProductEntry( 6, 'no~NO~gla_6', [ GoogleProductService::NOT_FOUND_ERROR_REASON => 'Not found' ] ),
					new BatchInvalidProductEntry( 7, 'no~NO~gla_7', [ 'invalid' => 'The item does not belong to the given data source.' ] ),
					new BatchInvalidProductEntry( 8, 'no~NO~gla_8', [ GoogleProductService::INTERNAL_ERROR_REASON => 'Service unavailable' ] ),
				]
			)
		);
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
