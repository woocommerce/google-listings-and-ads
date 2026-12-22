<?php
declare(strict_types = 1);
namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Coupon;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiClient;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\MerchantApiException;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiDataSourcesService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiPromotionsService;
use Automattic\WooCommerce\GoogleListingsAndAds\Coupon\CouponSyncer;
use Automattic\WooCommerce\GoogleListingsAndAds\Coupon\CouponSyncerException;
use Automattic\WooCommerce\GoogleListingsAndAds\Coupon\CouponHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Coupon\CouponMetaHandler;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\TargetAudience;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\ContainerAwareUnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\CouponTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\SettingsTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Value\SyncStatus;
use PHPUnit\Framework\MockObject\MockObject;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Symfony\Component\Validator\Validator\ValidatorInterface;
use WC_Coupon;

/**
 * Class CouponSyncerTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Coupon
 */
class CouponSyncerTest extends ContainerAwareUnitTest {

	use SettingsTrait;
	use CouponTrait;

	/** Message returned by the mocked Merchant API when a promotion fails to sync. */
	private const INTERNAL_ERROR_MSG = 'Internal error!';

	/** @var MockObject|MapiPromotionsService $promotions_service */
	protected $promotions_service;

	/** @var MockObject|MapiDataSourcesService $data_sources */
	protected $data_sources;

	/** @var MockObject|MerchantCenterService $merchant_center */
	protected $merchant_center;

	/** @var MockObject|TargetAudience $target_audience */
	protected $target_audience;

	/** @var MockObject|ValidatorInterface $validator */
	protected $validator;

	/** @var CouponMetaHandler $coupon_meta */
	protected $coupon_meta;

	/** @var CouponHelper $coupon_helper */
	protected $coupon_helper;

	/** @var CouponSyncer $coupon_syncer */
	protected $coupon_syncer;

	/** @var WC $wc */
	protected $wc;

	public function test_update_succeed() {
		$coupon = $this->create_ready_to_sync_coupon();
		$this->mock_promotions_service( $coupon );
		$this->validator->expects( $this->any() )
			->method( 'validate' )
			->willReturn( [] );

		$this->coupon_syncer->update( $coupon );

		$this->assertEquals( 1, did_action( 'woocommerce_gla_updated_coupon' ) );
		$this->assert_coupon_synced( $coupon );
	}

	public function test_update_fail() {
		$invalid_coupon = $this->create_ready_to_sync_coupon();
		$exist_coupon   = $this->create_ready_to_sync_coupon();
		$this->mock_promotions_service( $exist_coupon );
		$this->validator->expects( $this->any() )
			->method( 'validate' )
			->willReturn( [] );

		$this->coupon_syncer->update( $invalid_coupon );

		$this->assertEquals(
			1,
			did_action( 'woocommerce_gla_retry_update_coupons' )
		);
		$this->assert_coupon_has_errors( $invalid_coupon );
	}

	public function test_update_handles_data_source_resolution_failure() {
		// A Merchant API failure while resolving the promotion data source must be handled
		// as a coupon sync error, not escape update(), the same as an insert failure.
		$coupon = $this->create_ready_to_sync_coupon();
		$this->validator->expects( $this->any() )
			->method( 'validate' )
			->willReturn( [] );
		$this->data_sources->expects( $this->any() )
			->method( 'ensure_promotion_data_source_for' )
			->willThrowException(
				new MerchantApiException(
					CouponSyncer::INTERNAL_ERROR_CODE,
					[ 'error' => [ 'message' => self::INTERNAL_ERROR_MSG ] ],
					'ensure_promotion_data_source_for'
				)
			);
		$this->promotions_service->expects( $this->never() )
			->method( 'insert_promotion' );

		$this->coupon_syncer->update( $coupon );

		$this->assertEquals(
			1,
			did_action( 'woocommerce_gla_retry_update_coupons' )
		);
		$this->assert_coupon_has_errors( $coupon );
	}

	public function test_update_marks_coupon_invalid_and_cools_down_when_the_promotion_data_source_is_rejected() {
		// Uses the real data source service, so the create rejection is stored and the second
		// sync is failed from it without another create.
		$client = $this->createMock( MerchantApiClient::class );
		$client->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->willReturn( [ 'dataSources' => [] ] );
		$client->expects( $this->once() )
			->method( 'post' )
			->willThrowException(
				new MerchantApiException(
					400,
					[
						'error' => [
							'message' => 'INVALID_STATE_PRIMARY_DATA_SOURCE_UPDATE',
							'status'  => 'FAILED_PRECONDITION',
						],
					],
					'post'
				)
			);

		$stored  = [];
		$options = $this->createMock( OptionsInterface::class );
		$options->method( 'get_merchant_id' )->willReturn( 12345 );
		$options->method( 'get' )->willReturnCallback(
			function ( string $key, $fallback = false ) use ( &$stored ) {
				return $stored[ $key ] ?? $fallback;
			}
		);
		$options->method( 'update' )->willReturnCallback(
			function ( string $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);

		$data_sources = new MapiDataSourcesService( $client );
		$data_sources->set_options_object( $options );

		$this->validator->expects( $this->any() )
			->method( 'validate' )
			->willReturn( [] );
		$this->promotions_service->expects( $this->never() )
			->method( 'insert_promotion' );

		$coupon        = $this->create_ready_to_sync_coupon();
		$coupon_syncer = $this->get_coupon_syncer( [ 'data_sources' => $data_sources ] );

		$coupon_syncer->update( $coupon );
		$coupon_syncer->update( $coupon );

		$reloaded_coupon = new WC_Coupon( $coupon->get_id() );
		$this->assertEquals(
			[ 400 => 'INVALID_STATE_PRIMARY_DATA_SOURCE_UPDATE' ],
			$this->coupon_meta->get_errors( $reloaded_coupon )
		);
		$this->assertEquals(
			SyncStatus::HAS_ERRORS,
			$this->coupon_meta->get_sync_status( $reloaded_coupon )
		);
		$this->assertSame( 0, did_action( 'woocommerce_gla_retry_update_coupons' ) );
	}

	public function test_update_retries_once_with_a_re_resolved_promotion_data_source() {
		// A promotion data source deleted on the Google side after it was resolved must be
		// re-resolved and the upsert retried, not left as a coupon error.
		$coupon = $this->create_ready_to_sync_coupon();
		$this->validator->expects( $this->any() )
			->method( 'validate' )
			->willReturn( [] );

		$this->data_sources->expects( $this->exactly( 2 ) )
			->method( 'ensure_promotion_data_source_for' )
			->willReturnOnConsecutiveCalls( 'dataSources/stale', 'dataSources/fresh' );
		$this->data_sources->expects( $this->once() )
			->method( 'forget_promotion_data_source_for' );

		$seen_sources = [];
		$this->promotions_service->expects( $this->exactly( 2 ) )
			->method( 'insert_promotion' )
			->willReturnCallback(
				function ( string $data_source ) use ( &$seen_sources ) {
					$seen_sources[] = $data_source;

					if ( 1 === count( $seen_sources ) ) {
						throw new MerchantApiException(
							404,
							[ 'error' => [ 'message' => '[dataSource] Data source with id 999 was not found.' ] ],
							'insert_promotion'
						);
					}

					return [ 'promotionId' => 'promo-1' ];
				}
			);

		$this->coupon_syncer->update( $coupon );

		$this->assertSame( [ 'dataSources/stale', 'dataSources/fresh' ], $seen_sources );
		$this->assertEquals( 0, did_action( 'woocommerce_gla_retry_update_coupons' ) );
	}

	public function test_update_does_not_retry_on_non_5xx_error() {
		$coupon = $this->create_ready_to_sync_coupon();
		$this->validator->expects( $this->any() )
			->method( 'validate' )
			->willReturn( [] );
		$this->data_sources->expects( $this->any() )
			->method( 'ensure_promotion_data_source_for' )
			->willReturn( 'datasources/v1/accounts/12345/dataSources/67890' );
		$this->promotions_service->expects( $this->any() )
			->method( 'insert_promotion' )
			->willThrowException(
				new MerchantApiException(
					400,
					[ 'error' => [ 'message' => 'Bad request!' ] ],
					'insert_promotion'
				)
			);

		$this->coupon_syncer->update( $coupon );

		// A non-5xx error is flagged on the coupon but must not trigger a retry.
		$this->assertEquals(
			0,
			did_action( 'woocommerce_gla_retry_update_coupons' )
		);
		$reloaded_coupon = new WC_Coupon( $coupon->get_id() );
		$this->assertEquals(
			[ 400 => 'Bad request!' ],
			$this->coupon_meta->get_errors( $reloaded_coupon )
		);
		$this->assertEquals(
			SyncStatus::HAS_ERRORS,
			$this->coupon_meta->get_sync_status( $reloaded_coupon )
		);
	}

	public function test_update_syncs_to_every_supported_target_country() {
		$coupon = $this->create_ready_to_sync_coupon();
		$this->use_target_countries( [ 'US', 'GB', 'XX', 'DE' ], [ 'XX' ] );
		$seen = $this->record_inserted_promotions();

		$this->coupon_syncer->update( $coupon );

		// The main target country first, then the other supported ones. XX has no promotions.
		$this->assertSame( [ 'US', 'GB', 'DE' ], array_column( $seen->promotions, 'targetCountry' ) );
		$this->assertSame( [ 'en|US', 'en|GB', 'en|DE' ], $seen->data_sources );
		$this->assertEquals( 3, did_action( 'woocommerce_gla_updated_coupon' ) );

		// Every country keeps its own entry, although the promotion ID is the same in all of them.
		$google_id = sprintf( 'gla_%d', $coupon->get_id() );
		$reloaded  = new WC_Coupon( $coupon->get_id() );
		$this->assertSame(
			[
				'US' => $google_id,
				'GB' => $google_id,
				'DE' => $google_id,
			],
			$this->coupon_meta->get_google_ids( $reloaded )
		);
		$this->assertEquals( SyncStatus::SYNCED, $this->coupon_meta->get_sync_status( $reloaded ) );
	}

	public function test_update_does_not_sync_the_main_target_country_twice() {
		$coupon = $this->create_ready_to_sync_coupon();
		$this->use_target_countries( [ 'GB', 'US', 'US', 'GB' ] );
		$seen = $this->record_inserted_promotions();

		$this->coupon_syncer->update( $coupon );

		$this->assertSame( [ 'US', 'GB' ], array_column( $seen->promotions, 'targetCountry' ) );
	}

	public function test_update_keeps_syncing_other_countries_when_one_fails() {
		$coupon = $this->create_ready_to_sync_coupon();
		$this->use_target_countries( [ 'US', 'GB', 'DE' ] );
		$seen = $this->record_inserted_promotions( [ 'GB' ] );

		$this->coupon_syncer->update( $coupon );

		$this->assertSame( [ 'US', 'GB', 'DE' ], array_column( $seen->promotions, 'targetCountry' ) );
		$this->assertEquals( 2, did_action( 'woocommerce_gla_updated_coupon' ) );
		$this->assertEquals( 1, did_action( 'woocommerce_gla_retry_update_coupons' ) );

		$reloaded = new WC_Coupon( $coupon->get_id() );
		$this->assertSame( [ 'US', 'DE' ], array_keys( $this->coupon_meta->get_google_ids( $reloaded ) ) );
		$this->assertEquals(
			[ CouponSyncer::INTERNAL_ERROR_CODE => 'GB: ' . self::INTERNAL_ERROR_MSG ],
			$this->coupon_meta->get_errors( $reloaded )
		);
		$this->assertEquals( SyncStatus::HAS_ERRORS, $this->coupon_meta->get_sync_status( $reloaded ) );
	}

	public function test_update_lists_the_errors_of_every_failed_country() {
		$coupon = $this->create_ready_to_sync_coupon();
		$this->use_target_countries( [ 'US', 'GB', 'DE', 'FR' ] );
		$this->record_inserted_promotions( [ 'GB', 'DE' ] );

		$this->coupon_syncer->update( $coupon );

		$reloaded = new WC_Coupon( $coupon->get_id() );
		$this->assertEquals(
			[ CouponSyncer::INTERNAL_ERROR_CODE => sprintf( 'GB: %1$s; DE: %1$s', self::INTERNAL_ERROR_MSG ) ],
			$this->coupon_meta->get_errors( $reloaded )
		);
		$this->assertEquals( SyncStatus::HAS_ERRORS, $this->coupon_meta->get_sync_status( $reloaded ) );

		// The countries that synced keep their promotion ID, also the one after the failures.
		$google_id = sprintf( 'gla_%d', $coupon->get_id() );
		$this->assertSame(
			[
				'US' => $google_id,
				'FR' => $google_id,
			],
			$this->coupon_meta->get_google_ids( $reloaded )
		);
		$this->assertEquals( 2, did_action( 'woocommerce_gla_updated_coupon' ) );
	}

	public function test_update_clears_the_stored_errors_once_every_country_syncs_again() {
		$coupon = $this->create_ready_to_sync_coupon();
		$this->use_target_countries( [ 'US', 'GB', 'DE' ] );
		$this->record_inserted_promotions( [ 'GB', 'DE' ] );
		$this->coupon_syncer->update( $coupon );
		$this->assertNotEmpty( $this->coupon_meta->get_errors( new WC_Coupon( $coupon->get_id() ) ) );

		// Saving the coupon marks it as pending before the update job syncs it again.
		$coupon = new WC_Coupon( $coupon->get_id() );
		$this->coupon_helper->mark_as_pending( $coupon );
		$this->promotions_service = $this->createMock( MapiPromotionsService::class );
		$this->data_sources       = $this->createMock( MapiDataSourcesService::class );
		$this->use_target_countries( [ 'US', 'GB', 'DE' ] );
		$this->record_inserted_promotions();
		$this->coupon_syncer->update( $coupon );

		$reloaded = new WC_Coupon( $coupon->get_id() );
		$this->assertEmpty( $this->coupon_meta->get_errors( $reloaded ) );
		$this->assertEquals( SyncStatus::SYNCED, $this->coupon_meta->get_sync_status( $reloaded ) );
		$this->assertSame( [ 'US', 'GB', 'DE' ], array_keys( $this->coupon_meta->get_google_ids( $reloaded ) ) );
	}

	public function test_update_expires_other_currency_countries_when_a_percent_coupon_becomes_a_fixed_amount() {
		$coupon = $this->create_ready_to_sync_coupon();
		$this->use_target_countries( [ 'US', 'GB', 'DE' ] );
		$this->record_inserted_promotions();
		$this->coupon_syncer->update( $coupon );
		$this->assertSame(
			[ 'US', 'GB', 'DE' ],
			array_keys( $this->coupon_meta->get_google_ids( new WC_Coupon( $coupon->get_id() ) ) )
		);

		$coupon = new WC_Coupon( $coupon->get_id() );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->save();
		$seen = $this->resync_with_no_other_country_using_the_store_currency();
		$this->coupon_syncer->update( $coupon );

		$this->assert_expired_in_gb_and_de_and_synced_to_us_only( $coupon, $seen );
	}

	public function test_update_expires_other_currency_countries_when_a_minimum_amount_is_added() {
		$coupon = $this->create_ready_to_sync_coupon();
		$this->use_target_countries( [ 'US', 'GB', 'DE' ] );
		$this->record_inserted_promotions();
		$this->coupon_syncer->update( $coupon );

		$coupon = new WC_Coupon( $coupon->get_id() );
		$coupon->set_minimum_amount( 50 );
		$coupon->save();
		$seen = $this->resync_with_no_other_country_using_the_store_currency();
		$this->coupon_syncer->update( $coupon );

		$this->assert_expired_in_gb_and_de_and_synced_to_us_only( $coupon, $seen );
	}

	public function test_update_syncs_a_money_off_coupon_only_where_the_currency_matches() {
		$coupon = $this->create_ready_to_sync_coupon();
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->save();
		$currency = get_woocommerce_currency();

		// DE does not use the currency of the coupon amount, CA does.
		$this->use_target_countries( [ 'US', 'DE', 'CA' ], [], [ $currency => [ 'CA' ] ] );
		$seen = $this->record_inserted_promotions();

		$this->coupon_syncer->update( $coupon );

		$this->assertSame( [ 'US', 'CA' ], array_column( $seen->promotions, 'targetCountry' ) );
		$this->assertSame( $currency, $seen->promotions[0]['attributes']['moneyOffAmount']['currencyCode'] );
	}

	public function test_update_checks_the_currency_of_a_minimum_purchase_amount() {
		$coupon = $this->create_ready_to_sync_coupon();
		$coupon->set_minimum_amount( 50 );
		$coupon->save();

		$this->use_target_countries( [ 'US', 'DE', 'CA' ], [], [ get_woocommerce_currency() => [ 'CA' ] ] );
		$seen = $this->record_inserted_promotions();

		$this->coupon_syncer->update( $coupon );

		$this->assertSame( [ 'US', 'CA' ], array_column( $seen->promotions, 'targetCountry' ) );
	}

	public function test_update_syncs_a_percent_coupon_without_amounts_regardless_of_currency() {
		$coupon = $this->create_ready_to_sync_coupon();
		$this->use_target_countries( [ 'US', 'DE', 'JP' ], [], [] );
		$seen = $this->record_inserted_promotions();

		$this->coupon_syncer->update( $coupon );

		$this->assertSame( [ 'US', 'DE', 'JP' ], array_column( $seen->promotions, 'targetCountry' ) );
	}

	public function test_update_expires_the_promotion_in_countries_that_are_no_longer_targeted() {
		$coupon = $this->create_ready_to_sync_coupon();
		$coupon->update_meta_data(
			'_wc_gla_google_ids',
			[
				'US' => 'google_id',
				'GB' => 'google_id',
			]
		);
		$coupon->save();

		$this->use_target_countries( [ 'US', 'DE' ] );
		$seen = $this->record_inserted_promotions();

		$this->coupon_syncer->update( $coupon );

		// GB is expired first, then the coupon is synced to the current countries.
		$this->assertSame( [ 'GB', 'US', 'DE' ], array_column( $seen->promotions, 'targetCountry' ) );

		$expired_period = $seen->promotions[0]['attributes']['promotionEffectiveTimePeriod'];
		$active_period  = $seen->promotions[1]['attributes']['promotionEffectiveTimePeriod'];
		$this->assertLessThanOrEqual( time(), strtotime( $expired_period['endTime'] ) );
		$this->assertGreaterThan( time(), strtotime( $active_period['endTime'] ) );

		$this->assertSame(
			[ 'US', 'DE' ],
			array_keys( $this->coupon_meta->get_google_ids( new WC_Coupon( $coupon->get_id() ) ) )
		);
		// Expiring a removed country is not a coupon update.
		$this->assertEquals( 2, did_action( 'woocommerce_gla_updated_coupon' ) );
	}

	public function test_update_keeps_a_removed_country_that_failed_to_expire() {
		$coupon = $this->create_ready_to_sync_coupon();
		$coupon->update_meta_data(
			'_wc_gla_google_ids',
			[
				'US' => 'google_id',
				'GB' => 'google_id',
			]
		);
		$coupon->save();

		$this->use_target_countries( [ 'US' ] );
		$seen = $this->record_inserted_promotions( [ 'GB' ] );

		$this->coupon_syncer->update( $coupon );

		$this->assertSame( [ 'GB', 'US' ], array_column( $seen->promotions, 'targetCountry' ) );

		// GB stays stored so the next sync tries to expire it again, and the coupon itself is fine.
		$reloaded = new WC_Coupon( $coupon->get_id() );
		$this->assertSame( [ 'US', 'GB' ], array_keys( $this->coupon_meta->get_google_ids( $reloaded ) ) );
		$this->assertEquals( SyncStatus::SYNCED, $this->coupon_meta->get_sync_status( $reloaded ) );
		$this->assertEmpty( $this->coupon_meta->get_errors( $reloaded ) );
	}

	public function test_delete_expires_the_promotion_in_every_synced_country() {
		$coupon = $this->create_ready_to_delete_coupon();
		$coupon->update_meta_data(
			'_wc_gla_google_ids',
			[
				'US' => 'google_id',
				'GB' => 'google_id',
			]
		);
		$coupon->save();
		$seen = $this->record_inserted_promotions();

		$this->coupon_syncer->delete( $this->generate_delete_coupon_entry( $coupon ) );

		$this->assertSame( [ 'US', 'GB' ], array_column( $seen->promotions, 'targetCountry' ) );
		$this->assert_coupon_unsynced( $coupon );
	}

	public function test_delete_succeed() {
		$coupon = $this->create_ready_to_delete_coupon();
		$this->mock_promotions_service( $coupon );

		$this->coupon_syncer->delete(
			$this->generate_delete_coupon_entry( $coupon )
		);

		$this->assertEquals(
			1,
			did_action( 'woocommerce_gla_deleted_promotions' )
		);
		$this->assert_coupon_unsynced( $coupon );
	}

	public function test_delete_fail() {
		$invalid_coupon = $this->create_ready_to_delete_coupon();
		$exist_coupon   = $this->create_ready_to_delete_coupon();
		$this->mock_promotions_service( $exist_coupon );

		$this->coupon_syncer->delete(
			$this->generate_delete_coupon_entry( $invalid_coupon )
		);

		$this->assertEquals(
			1,
			did_action( 'woocommerce_gla_deleted_promotions' )
		);
		$this->assertEquals(
			1,
			did_action( 'woocommerce_gla_retry_delete_coupons' )
		);
	}

	protected function assert_coupon_synced( $coupon ) {
		$reloaded_coupon = new WC_Coupon( $coupon->get_id() );
		$this->assertTrue(
			$this->coupon_helper->is_coupon_synced( $reloaded_coupon )
		);
	}

	protected function assert_coupon_unsynced( $coupon ) {
		$reloaded_coupon = new WC_Coupon( $coupon->get_id() );
		$this->assertFalse(
			$this->coupon_helper->is_coupon_synced( $reloaded_coupon )
		);
	}

	protected function assert_coupon_has_errors( $coupon ) {
		$reloaded_coupon = new WC_Coupon( $coupon->get_id() );
		$this->assertNotEmpty(
			$this->coupon_meta->get_errors( $reloaded_coupon )
		);
		$this->assertEquals(
			[ CouponSyncer::INTERNAL_ERROR_CODE => self::INTERNAL_ERROR_MSG ],
			$this->coupon_meta->get_errors( $reloaded_coupon )
		);
		$this->assertEquals(
			SyncStatus::HAS_ERRORS,
			$this->coupon_meta->get_sync_status( $reloaded_coupon )
		);
	}

	/**
	 * Mock the Merchant API promotion services so that inserting the given coupon
	 * succeeds and any other coupon fails with an internal error.
	 *
	 * @param WC_Coupon $coupon
	 */
	protected function mock_promotions_service( WC_Coupon $coupon ): void {
		$this->data_sources->expects( $this->any() )
			->method( 'ensure_promotion_data_source_for' )
			->willReturn( 'datasources/v1/accounts/12345/dataSources/67890' );

		$callback = function ( $data_source, $promotion ) use ( $coupon ) {
			if ( ( $promotion['attributes']['genericRedemptionCode'] ?? null ) === $coupon->get_code() ) {
				return [ 'promotionId' => sprintf( 'gla_%d', $coupon->get_id() ) ];
			}

			throw new MerchantApiException(
				CouponSyncer::INTERNAL_ERROR_CODE,
				[ 'error' => [ 'message' => self::INTERNAL_ERROR_MSG ] ],
				'insert_promotion'
			);
		};

		$this->promotions_service->expects( $this->any() )
			->method( 'insert_promotion' )
			->willReturnCallback( $callback );
	}

	/**
	 * Rebuild the syncer for a second sync of US, GB and DE, where GB and DE do not use the
	 * store currency.
	 *
	 * @return object The promotions inserted from now on.
	 */
	protected function resync_with_no_other_country_using_the_store_currency() {
		$this->promotions_service = $this->createMock( MapiPromotionsService::class );
		$this->data_sources       = $this->createMock( MapiDataSourcesService::class );
		$this->use_target_countries( [ 'US', 'GB', 'DE' ], [], [] );

		return $this->record_inserted_promotions();
	}

	/**
	 * @param WC_Coupon $coupon
	 * @param object    $seen   The promotions inserted by the second sync.
	 */
	protected function assert_expired_in_gb_and_de_and_synced_to_us_only( WC_Coupon $coupon, $seen ): void {
		$this->assertSame( [ 'GB', 'DE', 'US' ], array_column( $seen->promotions, 'targetCountry' ) );
		foreach ( [ 0, 1 ] as $index ) {
			$this->assertLessThanOrEqual(
				time(),
				strtotime( $seen->promotions[ $index ]['attributes']['promotionEffectiveTimePeriod']['endTime'] )
			);
		}
		$this->assertGreaterThan(
			time(),
			strtotime( $seen->promotions[2]['attributes']['promotionEffectiveTimePeriod']['endTime'] )
		);

		$reloaded = new WC_Coupon( $coupon->get_id() );
		$this->assertSame( [ 'US' ], array_keys( $this->coupon_meta->get_google_ids( $reloaded ) ) );
		$this->assertEquals( SyncStatus::SYNCED, $this->coupon_meta->get_sync_status( $reloaded ) );
	}

	/**
	 * Rebuild the syncer with the given target countries. The main target country stays the
	 * sample target country.
	 *
	 * @param string[]        $target_countries
	 * @param string[]        $unsupported           Countries where promotions are not supported.
	 * @param array<string[]> $currency_countries    Countries that support promotions per currency.
	 */
	protected function use_target_countries( array $target_countries, array $unsupported = [], array $currency_countries = [] ): void {
		$this->validator->expects( $this->any() )
			->method( 'validate' )
			->willReturn( [] );

		$this->target_audience = $this->createMock( TargetAudience::class );
		$this->target_audience->expects( $this->any() )
			->method( 'get_main_target_country' )
			->willReturn( $this->get_sample_target_country() );
		$this->target_audience->expects( $this->any() )
			->method( 'get_target_countries' )
			->willReturn( $target_countries );

		$this->merchant_center = $this->createMock( MerchantCenterService::class );
		$this->merchant_center->expects( $this->any() )
			->method( 'is_ready_for_syncing' )
			->willReturn( true );
		$this->merchant_center->expects( $this->any() )
			->method( 'should_push' )
			->willReturn( true );
		$this->merchant_center->expects( $this->any() )
			->method( 'is_promotion_supported_country' )
			->willReturnCallback(
				function ( string $country ) use ( $unsupported ) {
					return ! in_array( $country, $unsupported, true );
				}
			);
		$this->merchant_center->expects( $this->any() )
			->method( 'is_promotion_currency_supported_in_country' )
			->willReturnCallback(
				function ( string $currency, string $country ) use ( $currency_countries ) {
					return in_array( $country, $currency_countries[ $currency ] ?? [], true );
				}
			);

		$this->coupon_syncer = $this->get_coupon_syncer();
	}

	/**
	 * Mock the Merchant API promotion services and record what is sent to them.
	 *
	 * @param string[] $failing_countries Countries where inserting fails with an internal error.
	 *
	 * @return object With the inserted `promotions` and the requested `data_sources`, in order.
	 */
	protected function record_inserted_promotions( array $failing_countries = [] ) {
		$seen = (object) [
			'promotions'   => [],
			'data_sources' => [],
		];

		$this->data_sources->expects( $this->any() )
			->method( 'ensure_promotion_data_source_for' )
			->willReturnCallback(
				function ( string $content_language, string $target_country ) use ( $seen ) {
					$seen->data_sources[] = "{$content_language}|{$target_country}";

					return "dataSources/{$target_country}";
				}
			);

		$this->promotions_service->expects( $this->any() )
			->method( 'insert_promotion' )
			->willReturnCallback(
				function ( string $data_source, array $promotion ) use ( $seen, $failing_countries ) {
					$seen->promotions[] = $promotion;

					if ( in_array( $promotion['targetCountry'], $failing_countries, true ) ) {
						throw new MerchantApiException(
							CouponSyncer::INTERNAL_ERROR_CODE,
							[ 'error' => [ 'message' => self::INTERNAL_ERROR_MSG ] ],
							'insert_promotion'
						);
					}

					return [ 'promotionId' => $promotion['promotionId'] ];
				}
			);

		return $seen;
	}

	/**
	 * Function to return an instance of CouponSyncer.
	 *
	 * @param object[] $args
	 */
	private function get_coupon_syncer( $args = [] ): CouponSyncer {
		$args['promotions_service'] = $args['promotions_service'] ?? $this->promotions_service;
		$args['data_sources']       = $args['data_sources'] ?? $this->data_sources;
		$args['coupon_helper']      = $args['coupon_helper'] ?? $this->coupon_helper;
		$args['validator']          = $args['validator'] ?? $this->validator;
		$args['merchant_center']    = $args['merchant_center'] ?? $this->merchant_center;
		$args['target_audience']    = $args['target_audience'] ?? $this->target_audience;
		$args['wc']                 = $args['wc'] ?? $this->wc;

		return new CouponSyncer(
			$args['promotions_service'],
			$args['data_sources'],
			$args['coupon_helper'],
			$args['validator'],
			$args['merchant_center'],
			$args['target_audience'],
			$args['wc']
		);
	}

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->merchant_center = $this->createMock( MerchantCenterService::class );
		$this->merchant_center->expects( $this->any() )
			->method( 'is_ready_for_syncing' )
			->willReturn( true );
		$this->merchant_center->expects( $this->any() )
			->method( 'should_push' )
			->willReturn( true );
		$this->merchant_center->expects( $this->any() )
			->method( 'is_promotion_supported_country' )
			->willReturn( true );

		$this->target_audience = $this->createMock( TargetAudience::class );
		$this->target_audience->expects( $this->any() )
			->method( 'get_main_target_country' )
			->willReturn( $this->get_sample_target_country() );

		$this->promotions_service = $this->createMock( MapiPromotionsService::class );
		$this->data_sources       = $this->createMock( MapiDataSourcesService::class );
		$this->validator          = $this->createMock( ValidatorInterface::class );

		$this->coupon_meta   = $this->container->get( CouponMetaHandler::class );
		$this->coupon_helper = $this->container->get( CouponHelper::class );
		$this->wc            = $this->container->get( WC::class );
		$this->coupon_syncer = $this->get_coupon_syncer();
	}
}
