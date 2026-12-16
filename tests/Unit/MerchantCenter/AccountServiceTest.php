<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\MerchantCenter;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Ads;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Mapi\Services\MapiAccountHomepageService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Merchant;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Middleware;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\SiteVerification;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Table\MerchantIssueTable;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Table\ShippingRateTable;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Table\ShippingTimeTable;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\ApiNotReady;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\ExceptionWithResponseData;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\CleanupSyncedProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\AccountService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationService;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\AdsAccountState;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\MerchantAccountState;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\Options;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\ServiceBasedMerchantState;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\TransientsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\MerchantTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Container;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class AccountServiceTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\MerchantCenter
 * @group AccountService
 */
class AccountServiceTest extends UnitTest {

	use MerchantTrait;

	/** @var MockObject|Ads $ads */
	protected $ads;

	/** @var MockObject|CleanupSyncedProducts $cleanup_synced */
	protected $cleanup_synced;

	/** @var MockObject|Merchant $merchant */
	protected $merchant;

	/** @var MockObject|MapiAccountHomepageService $homepage_service */
	protected $homepage_service;

	/** @var MockObject|MerchantCenterService $mc_service */
	protected $mc_service;

	/** @var MockObject|MerchantIssueTable $issue_table */
	protected $issue_table;

	/** @var MockObject|MarketService $market_service */
	protected $market_service;

	/** @var MockObject|MerchantStatuses $merchant_statuses */
	protected $merchant_statuses;

	/** @var MockObject|Middleware $middleware */
	protected $middleware;

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var int The merchant ID held in the request cache of use_options_with_request_cache(). */
	private $cached_merchant_id = 0;

	/** @var int The merchant ID saved in the database for use_options_with_request_cache(). */
	private $saved_merchant_id = 0;

	/** @var MockObject|SiteVerification $site_verification */
	protected $site_verification;

	/** @var MockObject|ShippingRateTable $rate_table */
	protected $rate_table;

	/** @var MockObject|ShippingTimeTable $time_table */
	protected $time_table;

	/** @var MockObject|MerchantAccountState $state */
	protected $state;

	/** @var MockObject|AdsAccountState $ads_state */
	protected $ads_state;

	/** @var MockObject|TransientsInterface $transients */
	protected $transients;

	/** @var MockObject|ServiceBasedMerchantState $service_based_merchant_state */
	protected $service_based_merchant_state;

	/** @var MockObject|NotificationService $notification_service */
	protected $notification_service;

	/** @var AccountService $account */
	protected $account;

	/** @var Container $container */
	protected $container;

	/** @var JobRepository $job_repository */
	protected $job_repository;

	protected const TEST_ACCOUNT_ID     = 12345678;
	protected const TEST_OLD_ACCOUNT_ID = 23456781;
	protected const TEST_ADS_ID         = 1234567890;
	protected const TEST_ACCOUNTS       = [
		[
			'id'         => self::TEST_ACCOUNT_ID,
			'subaccount' => true,
			'name'       => 'One',
			'domain'     => 'https://account.one',
		],
		[
			'id'         => 23456781,
			'subaccount' => true,
			'name'       => 'Two',
			'domain'     => 'https://account.two',
		],
	];
	protected const TEST_CLEANURL       = 'example.org';
	protected const TEST_OLD_URL        = 'https://oldsite.com';
	protected const TEST_OLD_CLEANURL   = 'oldsite.com';
	protected const TEST_ACCOUNT_DATA   = [ 'id' => self::TEST_ACCOUNT_ID ];

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->ads                          = $this->createMock( Ads::class );
		$this->cleanup_synced               = $this->createMock( CleanupSyncedProducts::class );
		$this->merchant                     = $this->createMock( Merchant::class );
		$this->homepage_service             = $this->createMock( MapiAccountHomepageService::class );
		$this->mc_service                   = $this->createMock( MerchantCenterService::class );
		$this->issue_table                  = $this->createMock( MerchantIssueTable::class );
		$this->market_service               = $this->createMock( MarketService::class );
		$this->merchant_statuses            = $this->createMock( MerchantStatuses::class );
		$this->middleware                   = $this->createMock( Middleware::class );
		$this->site_verification            = $this->createMock( SiteVerification::class );
		$this->rate_table                   = $this->createMock( ShippingRateTable::class );
		$this->time_table                   = $this->createMock( ShippingTimeTable::class );
		$this->state                        = $this->createMock( MerchantAccountState::class );
		$this->ads_state                    = $this->createMock( AdsAccountState::class );
		$this->options                      = $this->createMock( OptionsInterface::class );
		$this->transients                   = $this->createMock( TransientsInterface::class );
		$this->service_based_merchant_state = $this->createMock( ServiceBasedMerchantState::class );
		$this->notification_service         = $this->createMock( NotificationService::class );

		$this->container = new Container();
		$this->container->addShared( Ads::class, $this->ads );
		$this->container->addShared( AdsAccountState::class, $this->ads_state );
		$this->container->addShared( CleanupSyncedProducts::class, $this->cleanup_synced );
		$this->container->addShared( Merchant::class, $this->merchant );
		$this->container->addShared( MapiAccountHomepageService::class, $this->homepage_service );
		$this->container->addShared( MerchantCenterService::class, $this->mc_service );
		$this->container->addShared( MerchantIssueTable::class, $this->issue_table );
		$this->container->addShared( MarketService::class, $this->market_service );
		$this->container->addShared( MerchantStatuses::class, $this->merchant_statuses );
		$this->container->addShared( Middleware::class, $this->middleware );
		$this->container->addShared( SiteVerification::class, $this->site_verification );
		$this->container->addShared( ShippingRateTable::class, $this->rate_table );
		$this->container->addShared( ShippingTimeTable::class, $this->time_table );
		$this->container->addShared( TransientsInterface::class, $this->transients );
		$this->container->addShared( ServiceBasedMerchantState::class, $this->service_based_merchant_state );
		$this->container->addShared( NotificationService::class, $this->notification_service );

		$this->job_repository = new JobRepository();
		$this->job_repository->set_container( $this->container );
		$this->container->addShared( JobRepository::class, $this->job_repository );

		$this->account = new AccountService( $this->state );
		$this->account->set_container( $this->container );
		$this->account->set_options_object( $this->options );
	}

	public function test_get_accounts() {
		$this->middleware->expects( $this->once() )
			->method( 'get_merchant_accounts' )
			->willReturn( self::TEST_ACCOUNTS );

		$this->assertEquals( self::TEST_ACCOUNTS, $this->account->get_accounts() );
	}

	public function test_get_accounts_with_api_exception() {
		$this->middleware->expects( $this->once() )
			->method( 'get_merchant_accounts' )
			->willThrowException( new Exception( 'error' ) );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'error' );
		$this->account->get_accounts();
	}

	public function test_existing_account_already_connected() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_OLD_ACCOUNT_ID );

		$this->mc_service->expects( $this->once() )
			->method( 'is_setup_complete' )
			->willReturn( true );

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage(
			sprintf(
				'Merchant Center account already connected: %d',
				self::TEST_OLD_ACCOUNT_ID
			)
		);
		$this->account->use_existing_account_id( self::TEST_ACCOUNT_ID );
	}

	public function test_existing_account_already_completed() {
		$this->options->expects( $this->once() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_DONE ],
				]
			);

		$this->options->expects( $this->never() )->method( 'delete' );
		$this->middleware->expects( $this->never() )->method( 'link_merchant_account' );

		$this->account->use_existing_account_id( self::TEST_ACCOUNT_ID );
	}

	public function test_existing_account_completed_without_account_id_is_linked() {
		$this->options->expects( $this->once() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturnOnConsecutiveCalls(
				[ 'set_id' => [ 'status' => MerchantAccountState::STEP_DONE ] ],
				[ 'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ] ],
				[ 'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ] ]
			);

		$this->options->expects( $this->atLeastOnce() )
			->method( 'delete' )
			->withConsecutive(
				[ OptionsInterface::CONTACT_INFO_SETUP ],
				[ OptionsInterface::MAPI_DATA_SOURCES ],
				[ OptionsInterface::MAPI_FAILED_DATA_SOURCES ],
				[ OptionsInterface::MAPI_RECREATED_DATA_SOURCES ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT ],
				[ OptionsInterface::MERCHANT_ACCOUNT_STATE ]
			);

		$this->middleware->expects( $this->once() )
			->method( 'link_merchant_account' )
			->with( self::TEST_ACCOUNT_ID );

		$this->account->use_existing_account_id( self::TEST_ACCOUNT_ID );
	}

	public function test_existing_account_completed_without_account_id_ignores_setup_completed() {
		$this->options->expects( $this->once() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->mc_service->expects( $this->any() )
			->method( 'is_setup_complete' )
			->willReturn( true );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturnOnConsecutiveCalls(
				[ 'set_id' => [ 'status' => MerchantAccountState::STEP_DONE ] ],
				[ 'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ] ],
				[ 'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ] ]
			);

		$this->middleware->expects( $this->once() )
			->method( 'link_merchant_account' )
			->with( self::TEST_ACCOUNT_ID );

		$this->account->use_existing_account_id( self::TEST_ACCOUNT_ID );
	}

	public function test_existing_account() {
		$this->options->expects( $this->once() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->middleware->expects( $this->once() )
			->method( 'link_merchant_account' )
			->with( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->never() )
			->method( 'update' );

		$this->state->expects( $this->once() )
			->method( 'update_steps' )
			->with(
				[
					'set_id' => [
						'status' => MerchantAccountState::STEP_DONE,
						'data'   => [ 'from_mca' => false ],
					],
				]
			);

		$this->account->use_existing_account_id( self::TEST_ACCOUNT_ID );
	}

	public function test_existing_account_url_already_set() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->homepage_service->expects( $this->once() )
			->method( 'get_homepage' )
			->with( self::TEST_ACCOUNT_ID )
			->willReturn(
				[
					'uri'     => trailingslashit( get_home_url() ),
					'claimed' => true,
				]
			);

		$this->homepage_service->expects( $this->never() )
			->method( 'update_uri' );

		$this->account->use_existing_account_id( self::TEST_ACCOUNT_ID );
	}

	public function test_existing_account_unclaimed_url_is_updated() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->homepage_service->expects( $this->once() )
			->method( 'get_homepage' )
			->with( self::TEST_ACCOUNT_ID )
			->willReturn(
				[
					'uri'     => self::TEST_OLD_URL,
					'claimed' => false,
				]
			);

		$this->homepage_service->expects( $this->once() )
			->method( 'update_uri' )
			->with( get_home_url(), self::TEST_ACCOUNT_ID );

		$this->options->expects( $this->once() )
			->method( 'delete' )
			->with( OptionsInterface::CLAIMED_URL_HASH );

		$this->account->use_existing_account_id( self::TEST_ACCOUNT_ID );
	}

	public function test_existing_account_api_error() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->middleware->expects( $this->once() )
			->method( 'get_merchant_accounts' )
			->willThrowException( new Exception( 'error' ) );

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'error' );
		$this->expectExceptionCode( 400 );
		$this->account->use_existing_account_id( self::TEST_ACCOUNT_ID );
	}

	public function test_existing_account_invalid_url() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		add_filter(
			'woocommerce_gla_site_url',
			function () {
				return 'invalid://url';
			}
		);

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'Invalid site URL.' );
		$this->account->use_existing_account_id( self::TEST_ACCOUNT_ID );
	}

	public function test_existing_account_update_url() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->homepage_service->expects( $this->any() )
			->method( 'get_homepage' )
			->with( self::TEST_ACCOUNT_ID )
			->willReturn(
				[
					'uri'     => self::TEST_OLD_URL,
					'claimed' => true,
				]
			);

		$this->homepage_service->expects( $this->never() )
			->method( 'update_uri' );

		try {
			$this->account->use_existing_account_id( self::TEST_ACCOUNT_ID );
		} catch ( Exception $e ) {
			$this->assertInstanceOf( ExceptionWithResponseData::class, $e );
			$this->assertEquals( 409, $e->getCode() );
			$this->assertEquals(
				[
					'id'          => self::TEST_ACCOUNT_ID,
					'claimed_url' => self::TEST_OLD_CLEANURL,
					'new_url'     => self::TEST_CLEANURL,
				],
				$e->get_response_data()
			);
		}
	}

	public function test_setup_account_step_set_id_already_created() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->middleware->expects( $this->never() )
			->method( 'create_merchant_account' );

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->setup_account( 0 ) );
	}

	public function test_setup_account_step_set_id() {
		$this->use_options_with_request_cache( 0, 0 );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->expect_account_created();

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->setup_account( 0 ) );
	}

	public function test_setup_account_step_set_id_completed_without_account_id() {
		$options = $this->use_options_with_request_cache( 0, 0 );

		$this->state->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->willReturnOnConsecutiveCalls(
				[ 'set_id' => [ 'status' => MerchantAccountState::STEP_DONE ] ],
				[ 'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ] ]
			);

		$options->expects( $this->atLeastOnce() )
			->method( 'delete' );

		$this->expect_account_created();

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->setup_account( 0 ) );
	}

	public function test_setup_account_ends_without_account_id() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->once() )
			->method( 'get' )
			->willReturn(
				[
					'verify' => [ 'status' => MerchantAccountState::STEP_DONE ],
				]
			);

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'Unable to connect a Merchant Center account. Please try again.' );

		$this->account->setup_account( 0 );
	}

	public function test_setup_account_invalid_success_response_is_an_error() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'link' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		// Middleware throws with the upstream status code, which is 200 for an invalid body.
		$this->middleware->expects( $this->once() )
			->method( 'link_merchant_to_mca' )
			->willThrowException( new Exception( 'Invalid response when linking merchant to MCA', 200 ) );

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'Invalid response when linking merchant to MCA' );
		$this->expectExceptionCode( 400 );

		$this->account->setup_account( self::TEST_ACCOUNT_ID );
	}

	public function test_setup_account_step_verify() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'verify' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->site_verification->expects( $this->once() )
			->method( 'verify_site' )
			->with( get_home_url() );

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->setup_account( self::TEST_ACCOUNT_ID ) );
	}

	public function test_setup_account_step_verify_already_verified() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'verify' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->state->expects( $this->any() )
			->method( 'is_site_verified' )
			->willReturn( true );

		$this->site_verification->expects( $this->never() )
			->method( 'verify_site' )
			->with( get_home_url() );

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->setup_account( self::TEST_ACCOUNT_ID ) );
	}

	public function test_setup_account_step_link() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'link' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->middleware->expects( $this->once() )
			->method( 'link_merchant_to_mca' );

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->setup_account( self::TEST_ACCOUNT_ID ) );
	}

	public function test_setup_account_step_link_retry_response() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'link' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->middleware->expects( $this->once() )
			->method( 'link_merchant_to_mca' )
			->willThrowException( new Exception( 'error', 401 ) );

		try {
			$this->account->setup_account( self::TEST_ACCOUNT_ID );
		} catch ( ApiNotReady $e ) {
			$this->assertInstanceOf( ApiNotReady::class, $e );
			$this->assertEquals( 503, $e->getCode() );
			$this->assertEquals(
				[
					'retry_after' => MerchantAccountState::MC_DELAY_AFTER_CREATE,
				],
				$e->get_response_data()
			);
		}
	}

	public function test_setup_account_step_link_retry_response_writes_new_created_timestamp() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [
						'status' => MerchantAccountState::STEP_DONE,
						'data'   => [ 'created_timestamp' => 1 ],
					],
					'link'   => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->middleware->expects( $this->once() )
			->method( 'link_merchant_to_mca' )
			->willThrowException( new Exception( 'error', 401 ) );

		// The set_id step is written with a new timestamp, so the next attempt waits
		// again, and the link step is written as failed.
		$this->state->expects( $this->once() )
			->method( 'update_steps' )
			->with(
				$this->callback(
					function ( array $steps ) {
						return [ 'set_id', 'link' ] === array_keys( $steps )
							&& $steps['set_id']['data']['created_timestamp'] > 1
							&& MerchantAccountState::STEP_DONE === $steps['set_id']['status']
							&& MerchantAccountState::STEP_ERROR === $steps['link']['status'];
					}
				)
			);

		$this->expectException( ApiNotReady::class );

		$this->account->setup_account( self::TEST_ACCOUNT_ID );
	}

	public function test_setup_account_step_claim() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'claim' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->merchant->expects( $this->once() )
			->method( 'claimwebsite' );

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->setup_account( self::TEST_ACCOUNT_ID ) );
	}

	public function test_setup_account_step_claim_already_claimed() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'claim' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->homepage_service->expects( $this->any() )
			->method( 'get_homepage' )
			->with( self::TEST_ACCOUNT_ID )
			->willReturn( [ 'claimed' => true ] );

		$this->merchant->expects( $this->never() )
			->method( 'claimwebsite' );

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->setup_account( self::TEST_ACCOUNT_ID ) );
	}

	public function test_setup_account_step_claim_overwrite_required() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'claim' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->merchant->expects( $this->once() )
			->method( 'claimwebsite' )
			->willThrowException( new Exception( 'error', 403 ) );

		$this->state->expects( $this->once() )
			->method( 'update_steps' )
			->with(
				[
					'claim' => [
						'status'  => MerchantAccountState::STEP_ERROR,
						'message' => 'error',
						'data'    => [ 'overwrite_required' => true ],
					],
				]
			);

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'error' );
		$this->expectExceptionCode( 403 );

		$this->account->setup_account( self::TEST_ACCOUNT_ID );
	}

	public function test_setup_account_step_claim_overwrite_not_possible() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [
						'status' => MerchantAccountState::STEP_DONE,
						'data'   => [ 'from_mca' => false ],
					],
					'claim'  => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->merchant->expects( $this->once() )
			->method( 'claimwebsite' )
			->willThrowException( new Exception( 'error', 403 ) );

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'Unable to claim website URL with this Merchant Center Account.' );
		$this->expectExceptionCode( 406 );

		$this->account->setup_account( self::TEST_ACCOUNT_ID );
	}

	public function test_setup_account_step_invalid() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->once() )
			->method( 'get' )
			->willReturn(
				[
					'invalid' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Unknown merchant account creation step invalid' );

		$this->account->setup_account( self::TEST_ACCOUNT_ID );
	}

	public function test_switch_url() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [
						'status' => MerchantAccountState::STEP_PENDING,
						'data'   => [ 'old_url' => self::TEST_OLD_URL ],
					],
				]
			);

		$this->homepage_service->expects( $this->any() )
			->method( 'get_homepage' )
			->with( self::TEST_ACCOUNT_ID )
			->willReturn(
				[
					'uri'     => self::TEST_OLD_URL,
					'claimed' => true,
				]
			);

		$this->homepage_service->expects( $this->once() )
			->method( 'update_uri' )
			->with( get_home_url(), self::TEST_ACCOUNT_ID );

		$this->options->expects( $this->once() )
			->method( 'delete' )
			->with( OptionsInterface::CLAIMED_URL_HASH );

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->switch_url( self::TEST_ACCOUNT_ID ) );
	}

	public function test_setup_account_step_link_ads() {
		$this->options->expects( $this->any() )
			->method( 'get_ads_id' )
			->willReturn( self::TEST_ADS_ID );

		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->once() )
			->method( 'get' )
			->willReturn(
				[
					'link_ads' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->merchant->expects( $this->once() )
			->method( 'link_ads_id' )
			->with( self::TEST_ADS_ID )
			->willReturn( true );

		$this->ads->expects( $this->once() )
			->method( 'accept_merchant_link' )
			->with( self::TEST_ACCOUNT_ID );

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->setup_account( self::TEST_ACCOUNT_ID ) );
	}

	public function test_setup_account_step_link_ads_already_linked() {
		$this->options->expects( $this->any() )
			->method( 'get_ads_id' )
			->willReturn( self::TEST_ADS_ID );

		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->once() )
			->method( 'get' )
			->willReturn(
				[
					'link_ads' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->merchant->expects( $this->once() )
			->method( 'link_ads_id' )
			->with( self::TEST_ADS_ID )
			->willReturn( false );

		$this->ads->expects( $this->never() )->method( 'accept_merchant_link' );

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->setup_account( self::TEST_ACCOUNT_ID ) );
	}

	public function test_setup_account_step_link_ads_without_ads() {
		$mc_account_state = [
			'link_ads' => [ 'status' => MerchantAccountState::STEP_PENDING ],
		];

		$this->options->expects( $this->any() )
			->method( 'get_ads_id' )
			->willReturn( 0 );

		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->once() )
			->method( 'get' )
			->willReturn( $mc_account_state );

		$this->state->expects( $this->once() )
			->method( 'update_steps' )
			->with( $mc_account_state );

		$this->middleware->expects( $this->never() )
			->method( 'link_ads_account' );

		$this->assertEquals( [ 'id' => self::TEST_ACCOUNT_ID ], $this->account->setup_account( self::TEST_ACCOUNT_ID ) );
	}

	public function test_setup_account_step_link_ads_without_mc() {
		$this->options->expects( $this->any() )
			->method( 'get_ads_id' )
			->willReturn( self::TEST_ADS_ID );

		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->once() )
			->method( 'get' )
			->willReturn(
				[
					'link_ads' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'A Merchant Center account must be connected' );

		$this->account->setup_account( 0 );
	}

	public function test_setup_account_with_account_id_no_longer_saved() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->never() )->method( 'get' );
		$this->middleware->expects( $this->never() )->method( 'create_merchant_account' );

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'The Merchant Center account was disconnected while connecting. Please try again.' );

		$this->account->setup_account( self::TEST_ACCOUNT_ID );
	}

	public function test_setup_account_with_account_id_still_cached_after_disconnect() {
		$this->use_options_with_request_cache( self::TEST_ACCOUNT_ID, 0 );

		$this->state->expects( $this->never() )->method( 'get' );
		$this->middleware->expects( $this->never() )->method( 'create_merchant_account' );

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'The Merchant Center account was disconnected while connecting. Please try again.' );

		$this->account->setup_account( self::TEST_ACCOUNT_ID );
	}

	public function test_setup_account_disconnected_during_setup_step() {
		$this->use_options_with_request_cache( self::TEST_ACCOUNT_ID, self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'verify' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		// A disconnect deletes the saved ID while the step waits on Google.
		$this->site_verification->expects( $this->once() )
			->method( 'verify_site' )
			->willReturnCallback(
				function () {
					$this->saved_merchant_id = 0;
				}
			);

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'Unable to connect a Merchant Center account. Please try again.' );

		$this->account->setup_account( self::TEST_ACCOUNT_ID );
	}

	public function test_switch_url_invalid() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'Attempting invalid URL switch.' );

		$this->account->switch_url( self::TEST_ACCOUNT_ID );
	}

	public function test_overwrite_claim() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'claim' => [
						'status' => MerchantAccountState::STEP_PENDING,
						'data'   => [ 'overwrite_required' => true ],
					],
				]
			);

		$this->middleware->expects( $this->once() )
			->method( 'claim_merchant_website' )
			->with( true );

		$this->assertEquals( self::TEST_ACCOUNT_DATA, $this->account->overwrite_claim( self::TEST_ACCOUNT_ID ) );
	}

	public function test_overwrite_claim_invalid() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'claim' => [ 'status' => MerchantAccountState::STEP_PENDING ],
				]
			);

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'Attempting invalid claim overwrite.' );

		$this->account->overwrite_claim( self::TEST_ACCOUNT_ID );
	}

	public function test_overwrite_claim_without_account_id() {
		$this->options->expects( $this->any() )
			->method( 'get_merchant_id' )
			->willReturn( 0 );

		$this->state->expects( $this->any() )
			->method( 'get' )
			->willReturn(
				[
					'set_id' => [ 'status' => MerchantAccountState::STEP_DONE ],
					'claim'  => [
						'status' => MerchantAccountState::STEP_ERROR,
						'data'   => [ 'overwrite_required' => true ],
					],
				]
			);

		// The disconnect clears the setup progress along with the other account options.
		$this->options->expects( $this->atLeastOnce() )
			->method( 'delete' )
			->withConsecutive(
				[ OptionsInterface::CONTACT_INFO_SETUP ],
				[ OptionsInterface::MAPI_DATA_SOURCES ],
				[ OptionsInterface::MAPI_FAILED_DATA_SOURCES ],
				[ OptionsInterface::MAPI_RECREATED_DATA_SOURCES ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT ],
				[ OptionsInterface::MERCHANT_ACCOUNT_STATE ]
			);

		$this->middleware->expects( $this->never() )->method( 'create_merchant_account' );
		$this->middleware->expects( $this->never() )->method( 'claim_merchant_website' );

		$this->expectException( ExceptionWithResponseData::class );
		$this->expectExceptionMessage( 'The Merchant Center account was disconnected while connecting. Please try again.' );

		$this->account->overwrite_claim( 0 );
	}

	public function test_get_connected_status() {
		$this->options->expects( $this->once() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->assertEquals(
			[
				'id'     => self::TEST_ACCOUNT_ID,
				'status' => 'connected',
			],
			$this->account->get_connected_status()
		);
	}

	public function test_get_connected_status_incomplete() {
		$this->options->expects( $this->once() )
			->method( 'get_merchant_id' )
			->willReturn( self::TEST_ACCOUNT_ID );

		$this->state->expects( $this->once() )
			->method( 'last_incomplete_step' )
			->willReturn( 'verify' );

		$this->assertEquals(
			[
				'id'     => self::TEST_ACCOUNT_ID,
				'status' => 'incomplete',
				'step'   => 'verify',
			],
			$this->account->get_connected_status()
		);
	}

	public function test_get_setup_status() {
		$this->mc_service->expects( $this->once() )
			->method( 'get_setup_status' )
			->willReturn( [ 'status' => 'complete' ] );

		$this->assertEquals( [ 'status' => 'complete' ], $this->account->get_setup_status() );
	}

	public function test_disconnect() {
		$this->options->expects( $this->exactly( 11 ) )
			->method( 'delete' )
			->withConsecutive(
				[ OptionsInterface::CONTACT_INFO_SETUP ],
				[ OptionsInterface::MAPI_DATA_SOURCES ],
				[ OptionsInterface::MAPI_FAILED_DATA_SOURCES ],
				[ OptionsInterface::MAPI_RECREATED_DATA_SOURCES ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT ],
				[ OptionsInterface::MERCHANT_ACCOUNT_STATE ],
				[ OptionsInterface::MERCHANT_CENTER ],
				[ OptionsInterface::SITE_VERIFICATION ],
				[ OptionsInterface::MERCHANT_ID ],
				[ OptionsInterface::CLAIMED_URL_HASH ],
				[ OptionsInterface::PLUGIN_UPDATE_PENDING_JOBS ]
			);

		$this->market_service->expects( $this->once() )->method( 'reset_markets' );
		$this->merchant_statuses->expects( $this->once() )->method( 'delete' );
		$this->issue_table->expects( $this->once() )->method( 'truncate' );
		$this->rate_table->expects( $this->once() )->method( 'truncate' );
		$this->time_table->expects( $this->once() )->method( 'truncate' );

		$this->cleanup_synced->expects( $this->once() )->method( 'schedule' );

		$this->transients->expects( $this->exactly( 3 ) )
			->method( 'delete' )
			->withConsecutive(
				[ TransientsInterface::MC_ACCOUNT_REVIEW ],
				[ TransientsInterface::URL_MATCHES ],
				[ TransientsInterface::MC_IS_SUBACCOUNT ]
			);

		$this->service_based_merchant_state->expects( $this->once() )
			->method( 'reset_service_based_merchant_status' );

		$this->notification_service->expects( $this->once() )
			->method( 'clear_cached_results' );

		$this->account->disconnect();
	}

	public function test_disconnect_never_updates_options() {
		// GOOGLE_CUSTOMER_REVIEWS is its own dedicated option, untouched by disconnect() — it
		// naturally survives a disconnect/reconnect cycle without any special-case preservation.
		// (test_disconnect above already proves delete() only ever targets its exact keys,
		// which don't include GOOGLE_CUSTOMER_REVIEWS.)
		$this->options->expects( $this->never() )
			->method( 'update' );

		$this->account->disconnect();
	}


	/**
	 * Use an options mock that keeps the merchant ID in a request cache, as Options does.
	 * get_merchant_id() returns the cached ID until get_fresh() reloads the saved one.
	 *
	 * @param int $cached_merchant_id The ID this request read earlier.
	 * @param int $saved_merchant_id  The ID currently saved.
	 *
	 * @return MockObject|Options
	 */
	private function use_options_with_request_cache( int $cached_merchant_id, int $saved_merchant_id ) {
		$this->cached_merchant_id = $cached_merchant_id;
		$this->saved_merchant_id  = $saved_merchant_id;

		$options = $this->createMock( Options::class );
		$options->method( 'get_fresh' )
			->willReturnCallback(
				function ( string $name ) {
					if ( OptionsInterface::MERCHANT_ID === $name ) {
						$this->cached_merchant_id = $this->saved_merchant_id;
					}
				}
			);
		$options->method( 'get_merchant_id' )
			->willReturnCallback(
				function () {
					return $this->cached_merchant_id;
				}
			);

		$this->account->set_options_object( $options );

		return $options;
	}

	/**
	 * Expect one account creation, which saves the new ID as Middleware does.
	 */
	private function expect_account_created(): void {
		$this->middleware->expects( $this->once() )
			->method( 'create_merchant_account' )
			->willReturnCallback(
				function () {
					$this->saved_merchant_id  = self::TEST_ACCOUNT_ID;
					$this->cached_merchant_id = self::TEST_ACCOUNT_ID;
					return self::TEST_ACCOUNT_ID;
				}
			);
	}
}
