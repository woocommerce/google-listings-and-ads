<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Ads;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Merchant;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Middleware;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\ExceptionWithResponseData;
use Automattic\WooCommerce\GoogleListingsAndAds\Exception\InvalidDomainName;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\TransientsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\GuzzleClientTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\DateTimeUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\ISOUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Container;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class MiddlewareTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Google
 * @group Middleware
 */
class MiddlewareTest extends UnitTest {

	use GuzzleClientTrait;

	/** @var MockObject|Ads $ads */
	protected $ads;

	/** @var MockObject|DateTimeUtility $date_utility */
	protected $date_utility;

	/** @var MockObject|GoogleHelper $google_helper */
	protected $google_helper;

	/** @var MockObject|ISOUtility $iso_utility */
	protected $iso_utility;

	/** @var MockObject|Merchant $merchant */
	protected $merchant;

	/** @var MockObject|WC $wc */
	protected $wc;

	/** @var MockObject|WP $wp */
	protected $wp;

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var MockObject|TransientsInterface $transients */
	protected $transients;

	/** @var Middleware $middleware */
	protected $middleware;

	/** @var Container $container */
	protected $container;

	protected const TEST_ADS_ID      = 12345678;
	protected const TEST_MERCHANT_ID = 23456781;
	protected const TEST_BILLING_URL = 'https://domain.test/billing/setup/';
	protected const DEFAULT_NAME     = '/^Account \d{2}[A-Za-z]{3}\d{2}$/';
	protected const TEST_OFFERS      = [
		[
			'country'  => 'GB',
			'currency' => 'JPY',
			'spending' => 40000,
			'credit'   => 45000,
		],
		[
			'country'  => 'GB',
			'currency' => 'GBP',
			'spending' => 400,
			'credit'   => 450,
		],
		[
			'country'  => 'GB',
			'currency' => 'USD',
			'spending' => 500,
			'credit'   => 550,
		],
	];


	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->container = new Container();
		$this->guzzle_client_setup();

		$this->ads           = $this->createMock( Ads::class );
		$this->date_utility  = $this->createMock( DateTimeUtility::class );
		$this->google_helper = $this->createMock( GoogleHelper::class );
		$this->iso_utility   = $this->createMock( ISOUtility::class );
		$this->merchant      = $this->createMock( Merchant::class );
		$this->options       = $this->createMock( OptionsInterface::class );
		$this->transients    = $this->createMock( TransientsInterface::class );
		$this->wc            = $this->createMock( WC::class );
		$this->wp            = $this->createMock( WP::class );

		$this->container->addShared( Ads::class, $this->ads );
		$this->container->addShared( DateTimeUtility::class, $this->date_utility );
		$this->container->addShared( GoogleHelper::class, $this->google_helper );
		$this->container->addShared( ISOUtility::class, $this->iso_utility );
		$this->container->addShared( Merchant::class, $this->merchant );
		$this->container->addShared( TransientsInterface::class, $this->transients );
		$this->container->addShared( WC::class, $this->wc );
		$this->container->addShared( WP::class, $this->wp );

		$this->middleware = new Middleware();
		$this->middleware->set_container( $this->container );
		$this->middleware->set_options_object( $this->options );

		$this->login_as_administrator();
	}

	public function test_get_merchant_accounts_empty_list() {
		$this->generate_request_mock( [] );
		$this->assertEquals( [], $this->middleware->get_merchant_accounts() );
	}

	public function test_get_merchant_accounts() {
		$accounts = [
			[
				'id'         => self::TEST_MERCHANT_ID,
				'subaccount' => true,
				'name'       => 'One',
				'domain'     => 'https://account.one',
			],
			[
				'id'         => 34567812,
				'subaccount' => true,
				'name'       => 'Two',
				'domain'     => 'https://account.two',
			],
		];

		$this->generate_request_mock( $accounts );
		$this->assertEquals( $accounts, $this->middleware->get_merchant_accounts() );
	}

	public function test_get_merchant_accounts_exception() {
		$this->generate_request_mock_exception( 'error' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Error retrieving accounts' );
		$this->expectExceptionCode( 400 );

		$this->middleware->get_merchant_accounts();
	}

	public function test_create_merchant_account_failed_tos() {
		$this->generate_tos_failed_mock();

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Unable to log accepted TOS' );
		$this->middleware->create_merchant_account();
	}

	public function test_create_merchant_account_invalid_url() {
		$this->generate_tos_accepted_mock();

		add_filter(
			'woocommerce_gla_site_url',
			function () {
				return 'invalid://url';
			}
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid site URL.' );
		$this->middleware->create_merchant_account();
	}

	// Invalid term is caught and repeats the request with a default account name.
	public function test_create_merchant_account_invalid_term() {
		$this->generate_create_account_exception_mock(
			'The term foobar is not allowed',
			[ 'id' => self::TEST_MERCHANT_ID ]
		);

		$this->assertEquals( self::TEST_MERCHANT_ID, $this->middleware->create_merchant_account() );
	}

	public function test_create_merchant_account_invalid_term_retries_with_default_name() {
		update_option( 'blogname', "Tom's fancy store" );

		$this->generate_create_account_exception_mock(
			'The term foobar is not allowed',
			[ 'id' => self::TEST_MERCHANT_ID ]
		);
		$this->middleware->create_merchant_account();

		$this->assertCount( 2, $this->captured_request_bodies );
		$this->assertSame( "Tom's fancy store", $this->captured_request_bodies[0]['name'] );
		$this->assertMatchesRegularExpression( self::DEFAULT_NAME, $this->captured_request_bodies[1]['name'] );
	}

	public function test_create_merchant_account_invalid_top_level_domain() {
		$this->generate_create_account_exception_mock(
			'URL ends with an invalid top-level domain name'
		);

		$this->expectException( InvalidDomainName::class );
		$this->expectExceptionMessage( 'must end with a valid top-level domain name' );
		$this->middleware->create_merchant_account();
	}

	public function test_create_merchant_account_merchant_api_name_error() {
		$this->generate_create_account_exception_mock(
			'The account did not pass validation',
			[ 'id' => self::TEST_MERCHANT_ID ]
		);

		$this->assertEquals( self::TEST_MERCHANT_ID, $this->middleware->create_merchant_account() );
	}

	public function test_create_merchant_account_merchant_api_invalid_homepage_url() {
		$this->generate_create_account_exception_mock(
			'Unable to set homepage URL'
		);

		$this->expectException( InvalidDomainName::class );
		$this->expectExceptionMessage( 'The homepage URL' );
		$this->middleware->create_merchant_account();
	}

	public function test_create_merchant_account_exception() {
		$this->generate_create_account_exception_mock( 'error' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Error creating account: error' );
		$this->middleware->create_merchant_account();
	}

	public function test_create_merchant_account_invalid_response() {
		$this->generate_create_account_mock(
			[ 'status' => 'failed' ]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid response when creating account' );
		$this->middleware->create_merchant_account();
	}

	public function test_create_merchant_account_zero_id() {
		$this->generate_create_account_mock( [ 'id' => 0 ] );

		$this->merchant->expects( $this->never() )->method( 'update_merchant_id' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid response when creating account' );
		$this->middleware->create_merchant_account();
	}

	public function test_create_merchant_account() {
		$test_timezone = 'America/New_York';
		$test_bcp47    = 'en-US';

		$this->wp->method( 'wp_timezone_string' )->willReturn( $test_timezone );
		$this->date_utility->method( 'maybe_convert_tz_string' )->willReturn( $test_timezone );
		$this->iso_utility->method( 'wp_locale_to_bcp47' )->willReturn( $test_bcp47 );

		$this->generate_create_account_mock( [ 'id' => self::TEST_MERCHANT_ID ] );

		$this->assertEquals( self::TEST_MERCHANT_ID, $this->middleware->create_merchant_account() );
		$this->assertEquals( $test_timezone, $this->captured_request_body['timeZone'] );
		$this->assertEquals( $test_bcp47, $this->captured_request_body['languageCode'] );
	}

	/**
	 * @dataProvider site_title_provider
	 *
	 * @param string $site_title    Site title as saved in Settings > General.
	 * @param string $expected_name Name the request should carry.
	 */
	public function test_create_merchant_account_sends_site_title_as_plain_text( string $site_title, string $expected_name ) {
		update_option( 'blogname', $site_title );

		$this->generate_create_account_mock( [ 'id' => self::TEST_MERCHANT_ID ] );
		$this->middleware->create_merchant_account();

		$this->assertSame( $expected_name, $this->captured_request_body['name'] );
	}

	/**
	 * @dataProvider unusable_site_title_provider
	 *
	 * @param callable $set_site_title Puts the site title in the state under test.
	 */
	public function test_create_merchant_account_uses_default_name_without_site_title( callable $set_site_title ) {
		$set_site_title();

		$this->generate_create_account_mock( [ 'id' => self::TEST_MERCHANT_ID ] );
		$this->middleware->create_merchant_account();

		$this->assertMatchesRegularExpression( self::DEFAULT_NAME, $this->captured_request_body['name'] );
	}

	/**
	 * Site titles as a merchant saves them, and the plain text Google should receive.
	 * WordPress stores each title with its HTML entities encoded. Angle brackets are
	 * left out, because Merchant Center rejects account names that contain them.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function site_title_provider(): array {
		return [
			'apostrophe'               => [ "Tom's fancy store", "Tom's fancy store" ],
			'ampersand'                => [ 'Salt & Pepper', 'Salt & Pepper' ],
			'double quotes'            => [ 'Say "Cheese"', 'Say "Cheese"' ],
			'angle bracket'            => [ 'Shop <3', 'Shop 3' ],
			'angle brackets in a name' => [ "Tom's <fancy> store", "Tom's fancy store" ],
			'spaced angle bracket'     => [ 'Shop < 3', 'Shop 3' ],
			'zero left after cleanup'  => [ '<0>', '0' ],
			'entity typed by merchant' => [ 'Caf&eacute;', 'Café' ],
			'decoded only once'        => [ 'Tom &amp;lt; Jerry', 'Tom &lt; Jerry' ],
			'no special characters'    => [ 'Plain Store', 'Plain Store' ],
		];
	}

	/**
	 * States in which there is no site title to use.
	 *
	 * @return array<string, array{0: callable}>
	 */
	public function unusable_site_title_provider(): array {
		return [
			'empty site title'          => [
				function () {
					update_option( 'blogname', '' );
				},
			],
			'only angle brackets'       => [
				function () {
					update_option( 'blogname', '< >' );
				},
			],
			'only a non-breaking space' => [
				function () {
					update_option( 'blogname', '&nbsp;' );
				},
			],
			'non-string site title'     => [
				function () {
					add_filter( 'pre_option_blogname', fn() => [ 'x' ] );
				},
			],
		];
	}

	public function test_link_merchant_account() {
		$this->merchant->expects( $this->once() )
			->method( 'update_merchant_id' )
			->with( self::TEST_MERCHANT_ID );

		$this->assertEquals(
			self::TEST_MERCHANT_ID,
			$this->middleware->link_merchant_account( self::TEST_MERCHANT_ID )
		);
	}

	public function test_link_merchant_to_mca_exception() {
		$this->generate_request_mock_exception( 'error', 'post' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Error linking merchant to MCA' );
		$this->expectExceptionCode( 400 );
		$this->middleware->link_merchant_to_mca();
	}

	public function test_link_merchant_to_mca_invalid_response() {
		$this->generate_request_mock(
			[ 'status' => 'failed' ],
			'post'
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid response when linking merchant to MCA' );
		$this->middleware->link_merchant_to_mca();
	}

	public function test_link_merchant_to_mca() {
		$this->generate_request_mock(
			[ 'status' => 'success' ],
			'post'
		);

		$this->assertTrue( $this->middleware->link_merchant_to_mca() );
	}

	public function test_claim_merchant_website_exception() {
		$this->generate_request_mock_exception( 'error', 'post' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Error claiming website' );
		$this->expectExceptionCode( 400 );
		$this->middleware->claim_merchant_website( true );
	}

	public function test_claim_merchant_website_bad_response_exception() {
		$exception = $this->generate_exception_mock( 'creation failed', 400 );
		$this->client->method( 'post' )->willThrowException( $exception );

		try {
			$this->middleware->claim_merchant_website( true );
			$this->fail( 'Expected ExceptionWithResponseData was not thrown.' );
		} catch ( ExceptionWithResponseData $e ) {
			$this->assertSame( 400, $e->getCode() );
			$this->assertStringContainsString( 'creation failed', $e->getMessage() );

			$data = $e->get_response_data();
			$this->assertSame( 'API_ERROR', $data['code'] );
			$this->assertArrayHasKey( 'error', $data );
			$this->assertEquals( 1, did_action( 'woocommerce_gla_site_claim_failure' ) );
		}
	}

	public function test_claim_merchant_website_invalid_response() {
		$this->generate_request_mock(
			[ 'status' => 'failed' ],
			'post'
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid response when claiming website' );
		$this->middleware->claim_merchant_website( true );
	}

	public function test_claim_merchant_website() {
		$this->generate_request_mock(
			[ 'status' => 'success' ],
			'post'
		);

		$this->assertTrue( $this->middleware->claim_merchant_website( true ) );
		$this->assertEquals( 1, did_action( 'woocommerce_gla_site_claim_success' ) );
	}

	public function test_create_ads_account_unsupported_country() {
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Store country is not supported' );
		$this->middleware->create_ads_account();
	}

	public function test_create_ads_account_failed_tos() {
		$this->google_helper->method( 'is_country_supported' )->willReturn( true );
		$this->generate_tos_failed_mock();

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Unable to log accepted TOS' );
		$this->middleware->create_ads_account();
	}

	public function test_create_ads_account_exception() {
		$this->google_helper->method( 'is_country_supported' )->willReturn( true );
		$this->generate_create_account_exception_mock( 'error' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Error creating account: error' );
		$this->middleware->create_ads_account();
	}

	public function test_create_ads_account_invalid_response() {
		$this->google_helper->method( 'is_country_supported' )->willReturn( true );
		$this->generate_create_account_mock(
			[ 'status' => 'failed' ]
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid response when creating account' );
		$this->middleware->create_ads_account();
	}

	public function test_create_ads_account() {
		$this->google_helper->method( 'is_country_supported' )->willReturn( true );

		$this->ads->expects( $this->once() )->method( 'parse_ads_id' )->willReturn( self::TEST_ADS_ID );
		$this->ads->expects( $this->once() )->method( 'update_ads_id' )->with( self::TEST_ADS_ID );
		$this->ads->expects( $this->once() )->method( 'use_store_currency' );
		$this->ads->expects( $this->once() )->method( 'update_billing_url' )->with( self::TEST_BILLING_URL );

		$this->generate_create_account_mock(
			[
				'resourceName'   => 'customers/' . self::TEST_ADS_ID,
				'invitationLink' => self::TEST_BILLING_URL,
			]
		);

		$this->assertEquals(
			[
				'id'          => self::TEST_ADS_ID,
				'billing_url' => self::TEST_BILLING_URL,
			],
			$this->middleware->create_ads_account()
		);
	}

	/**
	 * @dataProvider site_title_provider
	 *
	 * @param string $site_title    Site title as saved in Settings > General.
	 * @param string $expected_name Name the request should carry.
	 */
	public function test_create_ads_account_sends_site_title_as_plain_text( string $site_title, string $expected_name ) {
		update_option( 'blogname', $site_title );

		$this->google_helper->method( 'is_country_supported' )->willReturn( true );
		$this->ads->method( 'parse_ads_id' )->willReturn( self::TEST_ADS_ID );

		$this->generate_create_account_mock(
			[
				'resourceName'   => 'customers/' . self::TEST_ADS_ID,
				'invitationLink' => self::TEST_BILLING_URL,
			]
		);
		$this->middleware->create_ads_account();

		$this->assertSame( $expected_name, $this->captured_request_body['descriptive_name'] );
	}

	/**
	 * @dataProvider unusable_site_title_provider
	 *
	 * @param callable $set_site_title Puts the site title in the state under test.
	 */
	public function test_create_ads_account_uses_default_name_without_site_title( callable $set_site_title ) {
		$set_site_title();

		$this->google_helper->method( 'is_country_supported' )->willReturn( true );
		$this->ads->method( 'parse_ads_id' )->willReturn( self::TEST_ADS_ID );

		$this->generate_create_account_mock(
			[
				'resourceName'   => 'customers/' . self::TEST_ADS_ID,
				'invitationLink' => self::TEST_BILLING_URL,
			]
		);
		$this->middleware->create_ads_account();

		$this->assertMatchesRegularExpression( self::DEFAULT_NAME, $this->captured_request_body['descriptive_name'] );
	}

	public function test_link_ads_account_exception() {
		$this->generate_request_mock_exception( 'error', 'post' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Error linking account' );
		$this->expectExceptionCode( 400 );
		$this->middleware->link_ads_account( self::TEST_ADS_ID );
	}

	public function test_link_ads_account_invalid_response() {
		$this->generate_request_mock(
			[ 'status' => 'failed' ],
			'post'
		);

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid response when linking account' );
		$this->middleware->link_ads_account( self::TEST_ADS_ID );
	}

	public function test_link_ads_account() {
		$this->generate_request_mock(
			[
				'resourceName' => 'customers/' . self::TEST_ADS_ID,
			],
			'post'
		);

		$this->ads->expects( $this->once() )->method( 'update_ads_id' )->with( self::TEST_ADS_ID );
		$this->ads->expects( $this->once() )->method( 'request_ads_currency' );

		$this->assertEquals(
			[
				'id' => self::TEST_ADS_ID,
			],
			$this->middleware->link_ads_account( self::TEST_ADS_ID )
		);
	}

	public function test_check_tos_accepted() {
		$this->generate_request_mock( [ 'status' => 'accepted' ] );
		$this->assertTrue( $this->middleware->check_tos_accepted( 'google-mc' )->accepted() );
	}

	public function test_check_tos_accepted_exception() {
		$this->generate_request_mock_exception( 'error' );
		$tos = $this->middleware->check_tos_accepted( 'google-mc' );
		$this->assertFalse( $tos->accepted() );
		$this->assertEquals( 'error', $tos->message() );
	}

	public function test_mark_tos_accepted_exception() {
		$this->generate_request_mock_exception( 'error', 'post' );
		$tos = $this->middleware->mark_tos_accepted( 'google-mc', 'user@email.test' );
		$this->assertFalse( $tos->accepted() );
		$this->assertEquals( 'error', $tos->message() );
	}

	public function test_mark_tos_accepted_account_reconnect_exception() {
		$this->generate_account_reconnect_exception( 'jetpack', 'post' );
		$tos = $this->middleware->mark_tos_accepted( 'google-mc', 'user@email.test' );
		$this->assertFalse( $tos->accepted() );
		$this->assertEquals( 'Please reconnect your Jetpack account.', $tos->message() );
	}

	public function test_get_incentive_credits_success_with_ads_currency() {
		$this->ads->expects( $this->once() )->method( 'get_ads_currency' )->willReturn( 'GBP' );
		$this->wc->expects( $this->once() )->method( 'get_base_country' )->willReturn( 'GB' );
		$this->wc->expects( $this->once() )->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->generate_request_mock( [ 'offers' => self::TEST_OFFERS ] );

		$expected = [
			'country'      => 'GB',
			'currency'     => 'GBP',
			'spending'     => 400,
			'credit'       => 450,
			'ads_currency' => 'GBP',
		];

		$this->assertEquals( $expected, $this->middleware->get_incentive_credits() );
	}

	public function test_get_incentive_credits_success_with_store_currency() {
		$this->ads->expects( $this->once() )->method( 'get_ads_currency' )->willReturn( 'CAD' );
		$this->wc->expects( $this->once() )->method( 'get_base_country' )->willReturn( 'GB' );
		$this->wc->expects( $this->once() )->method( 'get_woocommerce_currency' )->willReturn( 'USD' );
		$this->generate_request_mock( [ 'offers' => self::TEST_OFFERS ] );

		$expected = [
			'country'      => 'GB',
			'currency'     => 'USD',
			'spending'     => 500,
			'credit'       => 550,
			'ads_currency' => 'CAD',
		];

		$this->assertEquals( $expected, $this->middleware->get_incentive_credits() );
	}

	public function test_get_incentive_credits_success_with_fallback() {
		$this->ads->expects( $this->once() )->method( 'get_ads_currency' )->willReturn( 'AUD' );
		$this->wc->expects( $this->once() )->method( 'get_base_country' )->willReturn( 'GB' );
		$this->wc->expects( $this->once() )->method( 'get_woocommerce_currency' )->willReturn( 'CAD' );
		$this->generate_request_mock( [ 'offers' => self::TEST_OFFERS ] );

		$expected = [
			'country'      => 'GB',
			'currency'     => 'JPY',
			'spending'     => 40000,
			'credit'       => 45000,
			'ads_currency' => 'AUD',
		];

		$this->assertEquals( $expected, $this->middleware->get_incentive_credits() );
	}

	public function test_get_incentive_credits_empty_offers() {
		$this->wc->expects( $this->once() )->method( 'get_base_country' )->willReturn( 'GB' );
		$this->generate_request_mock( [ 'offers' => [] ] );

		$this->assertEquals( [], $this->middleware->get_incentive_credits() );
	}

	public function test_get_incentive_credits_invalid_response() {
		$this->wc->expects( $this->once() )->method( 'get_base_country' )->willReturn( 'GB' );
		$this->generate_request_mock( [], 'get', 400 );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid response when fetching incentive credits.' );

		$this->middleware->get_incentive_credits();
	}

	public function test_get_incentive_credits_exception() {
		$this->wc->expects( $this->once() )->method( 'get_base_country' )->willReturn( 'GB' );
		$this->generate_request_mock_exception( 'Error fetching incentive credits.' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Error fetching incentive credits.' );

		$this->middleware->get_incentive_credits();
	}

	public function test_is_subaccount_true() {
		$accounts = [
			[
				'id'         => self::TEST_MERCHANT_ID,
				'subaccount' => true,
			],
			[
				'id'         => 34567890,
				'subaccount' => false,
			],
		];

		$this->options->method( 'get_merchant_id' )->willReturn( self::TEST_MERCHANT_ID );
		$this->transients->method( 'get' )->with( $this->transients::MC_IS_SUBACCOUNT )->willReturn( null );
		$this->generate_request_mock( $accounts );

		$this->transients->expects( $this->once() )
			->method( 'set' )
			->with( $this->transients::MC_IS_SUBACCOUNT, 1 );

		$this->assertTrue( $this->middleware->is_subaccount() );
	}

	public function test_is_subaccount_false() {
		$accounts = [
			[
				'id'         => self::TEST_MERCHANT_ID,
				'subaccount' => false,
			],
			[
				'id'         => 34567890,
				'subaccount' => true,
			],
		];

		$this->options->method( 'get_merchant_id' )->willReturn( self::TEST_MERCHANT_ID );
		$this->transients->method( 'get' )->with( $this->transients::MC_IS_SUBACCOUNT )->willReturn( null );
		$this->generate_request_mock( $accounts );

		$this->transients->expects( $this->once() )
			->method( 'set' )
			->with( $this->transients::MC_IS_SUBACCOUNT, 0 );

		$this->assertFalse( $this->middleware->is_subaccount() );
	}

	public function test_is_subaccount_cached_true() {
		$this->transients->method( 'get' )->with( $this->transients::MC_IS_SUBACCOUNT )->willReturn( 1 );

		$this->transients->expects( $this->never() )->method( 'set' );
		$this->assertTrue( $this->middleware->is_subaccount() );
	}

	public function test_is_subaccount_cached_false() {
		$this->transients->method( 'get' )->with( $this->transients::MC_IS_SUBACCOUNT )->willReturn( 0 );

		$this->transients->expects( $this->never() )->method( 'set' );
		$this->assertFalse( $this->middleware->is_subaccount() );
	}

	public function test_is_subaccount_no_accounts() {
		$this->options->method( 'get_merchant_id' )->willReturn( self::TEST_MERCHANT_ID );
		$this->transients->method( 'get' )->with( $this->transients::MC_IS_SUBACCOUNT )->willReturn( null );
		$this->generate_request_mock( [] );

		$this->transients->expects( $this->once() )
			->method( 'set' )
			->with( $this->transients::MC_IS_SUBACCOUNT, 0 );

		$this->assertFalse( $this->middleware->is_subaccount() );
	}

	public function test_get_wcs_mca_id() {
		$mca_id = 987654321;
		$this->generate_request_mock( [ 'mcaId' => $mca_id ] );

		$this->assertSame( $mca_id, $this->middleware->get_wcs_mca_id() );
	}

	public function test_get_wcs_mca_id_accepts_numeric_string() {
		$this->generate_request_mock( [ 'mcaId' => '987654321' ] );

		$this->assertSame( 987654321, $this->middleware->get_wcs_mca_id() );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public function invalid_wcs_mca_id_provider(): array {
		return [
			'zero'         => [ 0 ],
			'negative'     => [ -1 ],
			'non_numeric'  => [ 'not-a-number' ],
			'empty_string' => [ '' ],
			'array'        => [ [] ],
			'object'       => [ new \stdClass() ],
		];
	}

	/**
	 * @dataProvider invalid_wcs_mca_id_provider
	 *
	 * @param mixed $mca_id Invalid mcaId from the connect server response.
	 */
	public function test_get_wcs_mca_id_throws_when_mca_id_not_positive_integer( $mca_id ): void {
		$this->generate_request_mock( [ 'mcaId' => $mca_id ] );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid response when retrieving MCA ID from WooCommerce Connect Server.' );

		$this->middleware->get_wcs_mca_id();
	}

	public function test_get_wcs_mca_id_exception() {
		$this->generate_request_mock_exception( 'error' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Error retrieving MCA ID from WooCommerce Connect Server' );
		$this->expectExceptionCode( 400 );

		$this->middleware->get_wcs_mca_id();
	}

	public function test_get_wcs_mca_id_invalid_http_status() {
		$this->generate_request_mock( [ 'mcaId' => 123456 ], 'get', 500 );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid response when retrieving MCA ID from WooCommerce Connect Server.' );
		$this->expectExceptionCode( 500 );

		$this->middleware->get_wcs_mca_id();
	}
}
