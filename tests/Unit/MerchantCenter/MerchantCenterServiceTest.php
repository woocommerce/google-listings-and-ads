<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\MerchantCenter;

use Automattic\Jetpack\Connection\Manager;
use Automattic\WooCommerce\GoogleListingsAndAds\Ads\AdsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\JetpackAuthCircuitBreaker;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\MerchantAccessCircuitBreaker;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Merchant;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Settings;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Query\ShippingRateQuery;
use Automattic\WooCommerce\GoogleListingsAndAds\DB\Query\ShippingTimeQuery;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Integration\WPML;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\ContactInformation;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantStatuses;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\TargetAudience;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\MerchantAccountState;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\TransientsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\MerchantTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\AddressUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Container;
use DateTime;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class MerchantCenterServiceTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\MerchantCenter
 */
class MerchantCenterServiceTest extends UnitTest {

	use MerchantTrait;

	/** @var MockObject|AddressUtility $address_utility */
	protected $address_utility;

	/** @var MockObject|AdsService $ads_service */
	protected $ads_service;

	/** @var MockObject|ContactInformation $contact_information */
	protected $contact_information;

	/** @var MockObject|GoogleHelper $google_helper */
	protected $google_helper;

	/** @var MockObject|JetpackAuthCircuitBreaker $circuit_breaker */
	protected $circuit_breaker;

	/** @var MockObject|MerchantAccessCircuitBreaker $merchant_access_breaker */
	protected $merchant_access_breaker;

	/** @var MockObject|Manager $manager */
	protected $manager;

	/** @var MockObject|Merchant $merchant */
	protected $merchant;

	/** @var MockObject|MerchantAccountState $merchant_account_state */
	protected $merchant_account_state;

	/** @var MockObject|MerchantStatuses $merchant_statuses */
	protected $merchant_statuses;

	/** @var MockObject|Settings $settings */
	protected $settings;

	/** @var MockObject|ShippingRateQuery $shipping_rate_query */
	protected $shipping_rate_query;

	/** @var MockObject|ShippingTimeQuery $shipping_time_query */
	protected $shipping_time_query;

	/** @var MockObject|TargetAudience $target_audience */
	protected $target_audience;

	/** @var MockObject|TransientsInterface $transients */
	protected $transients;

	/** @var MerchantCenterService $mc_service */
	protected $mc_service;

	/** @var MockObject|WC $wc */
	protected $wc;

	/** @var MockObject|WP $wp */
	protected $wp;

	/** @var MockObject|WPML $wpml */
	protected $wpml;

	/** @var Container $container */
	protected $container;

	/** @var OptionsInterface $options */
	protected $options;

	/** @var string $logged_error */
	protected $logged_error = '';

	protected const TEST_SETUP_COMPLETED = 1641038400;

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->address_utility         = $this->createMock( AddressUtility::class );
		$this->ads_service             = $this->createMock( AdsService::class );
		$this->contact_information     = $this->createMock( ContactInformation::class );
		$this->google_helper           = $this->createMock( GoogleHelper::class );
		$this->circuit_breaker         = $this->createMock( JetpackAuthCircuitBreaker::class );
		$this->merchant_access_breaker = $this->createMock( MerchantAccessCircuitBreaker::class );
		$this->manager                 = $this->createMock( Manager::class );
		$this->merchant                = $this->createMock( Merchant::class );
		$this->merchant_account_state  = $this->createMock( MerchantAccountState::class );
		$this->merchant_statuses       = $this->createMock( MerchantStatuses::class );
		$this->settings                = $this->createMock( Settings::class );
		$this->shipping_rate_query     = $this->createMock( ShippingRateQuery::class );
		$this->shipping_time_query     = $this->createMock( ShippingTimeQuery::class );
		$this->target_audience         = $this->createMock( TargetAudience::class );
		$this->transients              = $this->createMock( TransientsInterface::class );
		$this->wc                      = $this->createMock( WC::class );
		$this->wp                      = $this->createMock( WP::class );
		$this->options                 = $this->createMock( OptionsInterface::class );
		$this->wpml                    = $this->createMock( WPML::class );

		$this->container = new Container();
		$this->container->addShared( AddressUtility::class, $this->address_utility );
		$this->container->addShared( AdsService::class, $this->ads_service );
		$this->container->addShared( ContactInformation::class, $this->contact_information );
		$this->container->addShared( GoogleHelper::class, $this->google_helper );
		$this->container->addShared( JetpackAuthCircuitBreaker::class, $this->circuit_breaker );
		$this->container->addShared( MerchantAccessCircuitBreaker::class, $this->merchant_access_breaker );
		$this->container->addShared( Manager::class, $this->manager );
		$this->container->addShared( Merchant::class, $this->merchant );
		$this->container->addShared( MerchantAccountState::class, $this->merchant_account_state );
		$this->container->addShared( MerchantStatuses::class, $this->merchant_statuses );
		$this->container->addShared( Settings::class, $this->settings );
		$this->container->addShared( ShippingRateQuery::class, $this->shipping_rate_query );
		$this->container->addShared( ShippingTimeQuery::class, $this->shipping_time_query );
		$this->container->addShared( TargetAudience::class, $this->target_audience );
		$this->container->addShared( TransientsInterface::class, $this->transients );
		$this->container->addShared( WC::class, $this->wc );
		$this->container->addShared( WP::class, $this->wp );
		$this->container->addShared( WPML::class, $this->wpml );

		$this->mc_service = new MerchantCenterService();
		$this->mc_service->set_container( $this->container );
		$this->mc_service->set_options_object( $this->options );

		add_action(
			'woocommerce_gla_error',
			function ( $message ) {
				$this->logged_error = $message;
			}
		);
	}

	/**
	 * Stub the Jetpack connection state.
	 *
	 * @param bool $connected   Whether the site has a blog token.
	 * @param bool $has_owner   Whether the connection has an owner user.
	 * @param bool $auth_paused Whether syncing is paused after an authentication failure.
	 */
	protected function mock_jetpack_connection( bool $connected, bool $has_owner, bool $auth_paused = false ): void {
		$this->manager->method( 'is_connected' )->willReturn( $connected );
		$this->manager->method( 'has_connected_owner' )->willReturn( $has_owner );
		$this->circuit_breaker->method( 'is_open' )->willReturn( $auth_paused );
	}

	public function test_is_setup_complete() {
		$this->options->method( 'get' )
			->with( OptionsInterface::MC_SETUP_COMPLETED_AT, false )
			->willReturn( self::TEST_SETUP_COMPLETED );

		$this->assertTrue( $this->mc_service->is_setup_complete() );
	}

	public function test_is_not_setup_complete() {
		$this->options->method( 'get' )
			->with( OptionsInterface::MC_SETUP_COMPLETED_AT, false )
			->willReturn( false );

		$this->assertFalse( $this->mc_service->is_setup_complete() );
	}

	public function test_is_connected() {
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				true,
				self::TEST_SETUP_COMPLETED
			);

		$this->assertTrue( $this->mc_service->is_connected() );
	}

	public function test_is_not_connected() {
		$this->options->method( 'get' )
		->withConsecutive(
			[ OptionsInterface::GOOGLE_CONNECTED, false ],
			[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
		)
		->willReturnOnConsecutiveCalls(
			true,
			false
		);

		$this->assertFalse( $this->mc_service->is_connected() );
	}

	public function test_is_google_connected() {
		$this->options->method( 'get' )
			->with( OptionsInterface::GOOGLE_CONNECTED, false )
			->willReturn( true );

		$this->assertTrue( $this->mc_service->is_google_connected() );
	}

	public function test_is_not_google_connected() {
		$this->options->method( 'get' )
			->with( OptionsInterface::GOOGLE_CONNECTED, false )
			->willReturn( false );

		$this->assertFalse( $this->mc_service->is_google_connected() );
	}

	public function test_is_ready_for_syncing() {
		$this->mock_jetpack_connection( true, true );
		$hash = md5( site_url() );
		$this->merchant->method( 'get_claimed_url_hash' )->willReturn( $hash );
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				true,
				self::TEST_SETUP_COMPLETED
			);

		$this->assertTrue( $this->mc_service->is_ready_for_syncing() );
	}

	public function test_is_ready_for_syncing_not_setup() {
		$this->mock_jetpack_connection( true, true );
		$hash = md5( site_url() );
		$this->merchant->method( 'get_claimed_url_hash' )->willReturn( $hash );
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				true,
				false
			);

		$this->transients->expects( $this->never() )
			->method( 'get' )
			->with( TransientsInterface::URL_MATCHES );

		$this->assertFalse( $this->mc_service->is_ready_for_syncing() );
	}

	public function test_is_ready_for_syncing_filter_override() {
		$this->mock_jetpack_connection( true, true );
		$hash = md5( 'https://staging-site.test' );
		$this->merchant->method( 'get_claimed_url_hash' )->willReturn( $hash );
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				true,
				self::TEST_SETUP_COMPLETED
			);

		add_filter( 'woocommerce_gla_ready_for_syncing', '__return_true' );

		$this->assertTrue( $this->mc_service->is_ready_for_syncing() );
	}

	public function test_is_ready_for_syncing_fetch_from_transient() {
		$this->mock_jetpack_connection( true, true );
		$hash = md5( site_url() );
		$this->merchant->expects( $this->once() )
			->method( 'get_claimed_url_hash' )
			->willReturn( $hash );

		$this->options->expects( $this->exactly( 4 ) )
			->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ],
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				true,
				self::TEST_SETUP_COMPLETED,
				true,
				self::TEST_SETUP_COMPLETED
			);

		$this->transients->expects( $this->exactly( 2 ) )
			->method( 'get' )
			->with( TransientsInterface::URL_MATCHES )
			->willReturnOnConsecutiveCalls(
				null,
				'yes'
			);

		$this->transients->expects( $this->once() )
			->method( 'set' )
			->with( TransientsInterface::URL_MATCHES, 'yes', HOUR_IN_SECONDS * 12 );

		// Call twice to ensure we are getting the value from the transient the second time.
		$this->assertTrue( $this->mc_service->is_ready_for_syncing() );
		$this->assertTrue( $this->mc_service->is_ready_for_syncing() );
	}

	public function test_is_ready_for_syncing_on_another_language_domain() {
		$this->mock_jetpack_connection( true, true );
		$this->merchant->method( 'get_claimed_url_hash' )->willReturn( md5( 'https://example.nl' ) );
		$this->options->method( 'get' )->willReturn( true );

		// WPML returns the home URL of the requested domain, whatever language is switched to.
		add_filter(
			'home_url',
			function () {
				return 'https://example.de';
			}
		);
		add_filter(
			'wpml_default_language',
			function () {
				return 'nl';
			}
		);
		add_filter(
			'wpml_permalink',
			function ( $url, $language ) {
				return 'nl' === $language ? 'https://example.nl/' : $url;
			},
			10,
			2
		);

		$this->transients->expects( $this->once() )
			->method( 'set' )
			->with( TransientsInterface::URL_MATCHES, 'yes', HOUR_IN_SECONDS * 12 );

		// phpcs:ignore Universal.Classes.RequireAnonClassParentheses.Missing
		$mc_service = new class extends MerchantCenterService {
			protected function is_wpml_active(): bool {
				return true;
			}
		};
		$mc_service->set_container( $this->container );
		$mc_service->set_options_object( $this->options );

		$this->assertTrue( $mc_service->is_ready_for_syncing() );
		$this->assertEquals( 0, did_action( 'woocommerce_gla_error' ) );
	}

	public function test_is_ready_for_syncing_when_another_language_url_is_claimed() {
		$this->mock_jetpack_connection( true, true );
		// The store onboarded from the German domain, so that URL is the one claimed.
		$this->merchant->method( 'get_claimed_url_hash' )->willReturn( md5( 'https://example.de' ) );
		$this->options->method( 'get' )->willReturn( true );

		// A request on the default-language domain.
		add_filter(
			'home_url',
			function () {
				return 'https://example.nl';
			}
		);
		add_filter(
			'wpml_default_language',
			function () {
				return 'nl';
			}
		);
		add_filter(
			'wpml_active_languages',
			function () {
				return [
					'nl' => [ 'code' => 'nl' ],
					'de' => [ 'code' => 'de' ],
				];
			}
		);
		add_filter(
			'wpml_permalink',
			function ( $url, $language ) {
				return 'de' === $language ? 'https://example.de/' : 'https://example.nl/';
			},
			10,
			2
		);

		$this->wpml->method( 'is_active' )->willReturn( true );

		$this->transients->expects( $this->once() )
			->method( 'set' )
			->with( TransientsInterface::URL_MATCHES, 'yes', HOUR_IN_SECONDS * 12 );

		$this->assertTrue( $this->mc_service->is_ready_for_syncing() );
		$this->assertEquals( 0, did_action( 'woocommerce_gla_error' ) );
	}

	public function test_is_ready_for_syncing_logs_url_mismatch() {
		$this->mock_jetpack_connection( true, true );
		$this->merchant->method( 'get_claimed_url_hash' )->willReturn( md5( 'https://claimed.test' ) );
		$this->options->method( 'get' )->willReturn( true );

		$this->transients->expects( $this->once() )
			->method( 'set' )
			->with( TransientsInterface::URL_MATCHES, 'no', HOUR_IN_SECONDS * 12 );

		$this->assertFalse( $this->mc_service->is_ready_for_syncing() );
		$this->assertStringContainsString( 'does not match the URL claimed', $this->logged_error );
	}

	public function test_is_ready_for_syncing_logs_unreadable_claimed_url() {
		$this->mock_jetpack_connection( true, true );
		$this->merchant->method( 'get_claimed_url_hash' )->willReturn( null );
		$this->options->method( 'get' )->willReturn( true );

		$this->assertFalse( $this->mc_service->is_ready_for_syncing() );
		$this->assertStringContainsString( 'could not be read', $this->logged_error );
	}

	public function test_is_ready_for_syncing_logs_filter_override() {
		$this->mock_jetpack_connection( true, true );
		$this->merchant->method( 'get_claimed_url_hash' )->willReturn( md5( untrailingslashit( get_home_url() ) ) );
		$this->options->method( 'get' )->willReturn( true );

		add_filter( 'woocommerce_gla_ready_for_syncing', '__return_false' );

		$this->assertFalse( $this->mc_service->is_ready_for_syncing() );
		$this->assertStringContainsString( 'woocommerce_gla_ready_for_syncing filter', $this->logged_error );
	}

	public function test_is_ready_for_syncing_does_not_log_url_mismatch_from_transient() {
		$this->mock_jetpack_connection( true, true );
		$this->options->method( 'get' )->willReturn( true );
		$this->transients->method( 'get' )->willReturn( 'no' );

		$this->assertFalse( $this->mc_service->is_ready_for_syncing() );
		$this->assertEquals( 0, did_action( 'woocommerce_gla_error' ) );
	}

	public function test_is_ready_for_syncing_without_jetpack_owner() {
		$this->mock_jetpack_connection( true, false );
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				true,
				self::TEST_SETUP_COMPLETED
			);

		// The claimed URL must not be checked once the owner check fails.
		$this->merchant->expects( $this->never() )->method( 'get_claimed_url_hash' );
		$this->transients->expects( $this->never() )->method( 'get' );

		$this->assertFalse( $this->mc_service->is_ready_for_syncing() );
	}

	public function test_is_ready_for_syncing_without_jetpack_connection() {
		$this->mock_jetpack_connection( false, false );
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				true,
				self::TEST_SETUP_COMPLETED
			);

		$this->assertFalse( $this->mc_service->is_ready_for_syncing() );
	}

	public function test_is_ready_for_syncing_while_merchant_access_paused() {
		$this->mock_jetpack_connection( true, true );
		$this->merchant_access_breaker->method( 'is_open' )->willReturn( true );
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				true,
				self::TEST_SETUP_COMPLETED
			);

		$this->merchant->expects( $this->never() )->method( 'get_claimed_url_hash' );
		$this->transients->expects( $this->never() )->method( 'get' );

		$this->assertFalse( $this->mc_service->is_ready_for_syncing() );
	}

	public function test_is_ready_for_syncing_with_only_unsupported_countries() {
		$this->mock_jetpack_connection( true, true );
		$this->target_audience->method( 'has_only_unsupported_countries' )->willReturn( true );
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				true,
				self::TEST_SETUP_COMPLETED
			);

		$this->merchant->expects( $this->never() )->method( 'get_claimed_url_hash' );
		$this->transients->expects( $this->never() )->method( 'get' );

		$this->assertFalse( $this->mc_service->is_ready_for_syncing() );
	}

	public function test_is_ready_for_syncing_while_jetpack_auth_paused() {
		$this->mock_jetpack_connection( true, true, true );
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::GOOGLE_CONNECTED, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				true,
				self::TEST_SETUP_COMPLETED
			);

		$this->merchant->expects( $this->never() )->method( 'get_claimed_url_hash' );
		$this->transients->expects( $this->never() )->method( 'get' );

		$this->assertFalse( $this->mc_service->is_ready_for_syncing() );
	}

	public function test_is_jetpack_owner_connected() {
		$this->mock_jetpack_connection( true, true );
		$this->assertTrue( $this->mc_service->is_jetpack_owner_connected() );
	}

	public function test_is_jetpack_owner_connected_without_owner() {
		$this->mock_jetpack_connection( true, false );
		$this->assertFalse( $this->mc_service->is_jetpack_owner_connected() );
	}

	public function test_is_store_country_supported() {
		$this->wc->method( 'get_base_country' )->willReturn( 'US' );
		$this->google_helper->method( 'is_country_supported' )->with( 'US' )->willReturn( true );
		$this->assertTrue( $this->mc_service->is_store_country_supported() );
	}

	public function test_is_not_store_country_supported() {
		$this->wc->method( 'get_base_country' )->willReturn( 'XX' );
		$this->google_helper->method( 'is_country_supported' )->with( 'XX' )->willReturn( false );
		$this->assertFalse( $this->mc_service->is_store_country_supported() );
	}

	public function test_is_language_supported() {
		$this->wp->method( 'get_locale' )->willReturn( 'en_US' );
		$this->google_helper->method( 'get_mc_supported_languages' )->willReturn( [ 'en' => 'en' ] );
		$this->assertTrue( $this->mc_service->is_language_supported() );
		$this->assertTrue( $this->mc_service->is_language_supported( 'en' ) );
		$this->assertFalse( $this->mc_service->is_language_supported( 'xx' ) );
	}

	public function test_is_contact_information_setup() {
		$this->options->method( 'get' )
			->with( OptionsInterface::CONTACT_INFO_SETUP, false )
			->willReturn( true );

		$this->assertTrue( $this->mc_service->is_contact_information_setup() );
	}

	public function test_is_not_contact_information_setup() {
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::CONTACT_INFO_SETUP, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				false,
				false
			);

		$this->assertFalse( $this->mc_service->is_contact_information_setup() );
	}

	public function test_is_contact_information_setup_already_completed_onboarding() {
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::CONTACT_INFO_SETUP, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				false,
				self::TEST_SETUP_COMPLETED
			);

		$this->contact_information->method( 'get_contact_information' )
			->willReturn( $this->get_valid_business_info() );
		$this->settings->method( 'get_store_address' )
			->willReturn( $this->get_sample_address() );
		$this->address_utility->method( 'compare_addresses' )
			->willReturn( true );

		$this->assertTrue( $this->mc_service->is_contact_information_setup() );
	}

	public function test_is_not_contact_information_setup_already_completed_onboarding() {
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::CONTACT_INFO_SETUP, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				false,
				self::TEST_SETUP_COMPLETED
			);

		$this->assertFalse( $this->mc_service->is_contact_information_setup() );
	}

	public function test_is_promotion_supported_country() {
		$this->wc->method( 'get_base_country' )->willReturn( 'US' );
		$this->google_helper->method( 'get_mc_promotion_supported_countries' )
			->willReturn(
				[
					'AU',
					'CA',
					'DE',
					'FR',
					'GB',
					'IN',
					'US',
				]
			);

		$this->assertTrue( $this->mc_service->is_promotion_supported_country() );
		$this->assertTrue( $this->mc_service->is_promotion_supported_country( 'AU' ) );
		$this->assertTrue( $this->mc_service->is_promotion_supported_country( 'CA' ) );
		$this->assertTrue( $this->mc_service->is_promotion_supported_country( 'DE' ) );
		$this->assertTrue( $this->mc_service->is_promotion_supported_country( 'FR' ) );
		$this->assertTrue( $this->mc_service->is_promotion_supported_country( 'GB' ) );
		$this->assertTrue( $this->mc_service->is_promotion_supported_country( 'IN' ) );
		$this->assertTrue( $this->mc_service->is_promotion_supported_country( 'US' ) );
		$this->assertFalse( $this->mc_service->is_promotion_supported_country( 'XX' ) );
	}

	public function test_is_promotion_currency_supported_in_country() {
		$this->google_helper->method( 'get_mc_promotion_currency_for_country' )
			->willReturnMap(
				[
					[ 'DE', 'EUR' ],
					[ 'XX', null ],
				]
			);

		$this->assertTrue( $this->mc_service->is_promotion_currency_supported_in_country( 'EUR', 'DE' ) );
		$this->assertFalse( $this->mc_service->is_promotion_currency_supported_in_country( 'USD', 'DE' ) );
		$this->assertFalse( $this->mc_service->is_promotion_currency_supported_in_country( 'EUR', 'XX' ) );
	}

	public function test_get_setup_status_complete() {
		$this->options->method( 'get' )
			->with( OptionsInterface::MC_SETUP_COMPLETED_AT, false )
			->willReturn( self::TEST_SETUP_COMPLETED );

		$this->assertEquals(
			[ 'status' => 'complete' ],
			$this->mc_service->get_setup_status()
		);
	}

	public function test_get_setup_status_step_accounts() {
		$this->assertEquals(
			[
				'status' => 'incomplete',
				'step'   => 'accounts',
			],
			$this->mc_service->get_setup_status()
		);
	}

	public function test_get_setup_status_step_product_listings() {
		$this->options->method( 'get_merchant_id' )->willReturn( 1234 );
		$this->merchant_account_state->method( 'last_incomplete_step' )->willReturn( '' );
		$this->ads_service->method( 'connected_account' )->willReturn( true );
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ],
				[ OptionsInterface::TARGET_AUDIENCE ]
			)->willReturnOnConsecutiveCalls(
				false,
				[
					'location'  => 'selected',
					'countries' => [ 'US' ],
				]
			);
		// No shipping times or rates saved yet, so setup stays on this step.
		$this->shipping_time_query->method( 'get_results' )->willReturn( [] );
		$this->shipping_rate_query->method( 'get_results' )->willReturn( [] );
		$this->target_audience->method( 'get_target_countries' )->willReturn( [ 'US' ] );
		$this->contact_information->method( 'get_contact_information' )
			->willReturn( $this->get_valid_business_info() );
		$this->settings->method( 'get_store_address' )
			->willReturn( $this->get_sample_address() );
		$this->address_utility->method( 'compare_addresses' )
			->willReturn( true );

		$this->assertEquals(
			[
				'status' => 'incomplete',
				'step'   => 'product_listings',
			],
			$this->mc_service->get_setup_status()
		);
	}

	public function test_get_setup_status_shipping_selected_rates() {
		$this->options->method( 'get_merchant_id' )->willReturn( 1234 );
		$this->merchant_account_state->method( 'last_incomplete_step' )->willReturn( '' );
		$this->ads_service->method( 'connected_account' )->willReturn( true );
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ],
				[ OptionsInterface::TARGET_AUDIENCE ]
			)->willReturnOnConsecutiveCalls(
				false,
				[
					'location'  => 'selected',
					'countries' => [ 'US' ],
				]
			);
		$this->shipping_time_query->method( 'get_results' )
			->willReturn(
				[
					[
						'time'    => '1',
						'country' => 'GB',
					],
				]
			);
		$this->shipping_rate_query->method( 'get_results' )
			->willReturn(
				[
					[
						'rate'    => '10',
						'country' => 'GB',
					],
				]
			);
		$this->target_audience->method( 'get_target_countries' )->willReturn( [ 'GB' ] );
		$this->contact_information->method( 'get_contact_information' )
			->willReturn( $this->get_valid_business_info() );
		$this->settings->method( 'get_store_address' )
			->willReturn( $this->get_sample_address() );
		$this->address_utility->method( 'compare_addresses' )
			->willReturn( true );

		$this->assertEquals(
			[
				'status' => 'incomplete',
				'step'   => 'paid_ads',
			],
			$this->mc_service->get_setup_status()
		);
	}

	public function test_get_setup_status_step_paid_ads() {
		$this->options->method( 'get_merchant_id' )->willReturn( 1234 );
		$this->merchant_account_state->method( 'last_incomplete_step' )->willReturn( '' );
		$this->ads_service->method( 'connected_account' )->willReturn( true );
		$this->options->expects( $this->exactly( 3 ) )->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ],
				[ OptionsInterface::TARGET_AUDIENCE ],
				[ OptionsInterface::MERCHANT_CENTER, [] ]
			)->willReturnOnConsecutiveCalls(
				false,
				[
					'location'  => 'selected',
					'countries' => [ 'GB' ],
				],
				[]
			);
		$this->shipping_time_query->method( 'get_results' )
			->willReturn(
				[
					[
						'time'    => '1',
						'country' => 'GB',
					],
				]
			);
		$this->shipping_rate_query->method( 'get_results' )
			->willReturn(
				[
					[
						'rate'    => '10',
						'country' => 'GB',
					],
				]
			);
		$this->target_audience->method( 'get_target_countries' )->willReturn( [ 'GB' ] );
		$this->contact_information->method( 'get_contact_information' )
			->willReturn( $this->get_valid_business_info() );
		$this->settings->method( 'get_store_address' )
			->willReturn( $this->get_sample_address() );
		$this->address_utility->method( 'compare_addresses' )
			->willReturn( true );

		$this->assertEquals(
			[
				'status' => 'incomplete',
				'step'   => 'paid_ads',
			],
			$this->mc_service->get_setup_status()
		);
	}

	public function test_get_setup_status_step_paid_ads_for_us_without_tax_rate() {
		$this->options->method( 'get_merchant_id' )->willReturn( 1234 );
		$this->merchant_account_state->method( 'last_incomplete_step' )->willReturn( '' );
		$this->ads_service->method( 'connected_account' )->willReturn( true );
		$this->options->expects( $this->exactly( 3 ) )->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ],
				[ OptionsInterface::TARGET_AUDIENCE ],
				[ OptionsInterface::MERCHANT_CENTER, [] ]
			)->willReturnOnConsecutiveCalls(
				false,
				[
					'location'  => 'selected',
					'countries' => [ 'US' ],
				],
				[
					'shipping_rate' => 'automatic',
					'shipping_time' => 'manual',
				]
			);
		$this->target_audience->method( 'get_target_countries' )->willReturn( [ 'US' ] );
		$this->contact_information->method( 'get_contact_information' )
			->willReturn( $this->get_valid_business_info() );
		$this->settings->method( 'get_store_address' )
			->willReturn( $this->get_sample_address() );
		$this->address_utility->method( 'compare_addresses' )
			->willReturn( true );

		$this->assertEquals(
			[
				'status' => 'incomplete',
				'step'   => 'paid_ads',
			],
			$this->mc_service->get_setup_status()
		);
	}

	public function test_filter_contact_info_issue() {
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ],
				[ OptionsInterface::CONTACT_INFO_SETUP, false ],
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ]
			)
			->willReturnOnConsecutiveCalls(
				self::TEST_SETUP_COMPLETED,
				false,
				false
			);

		$issues = apply_filters( 'woocommerce_gla_custom_merchant_issues', [], new DateTime() );
		$this->assertEquals( 'missing_contact_information', $issues[0]['code'] );
		$this->assertEquals( 'account', $issues[0]['type'] );
		$this->assertEquals( 'error', $issues[0]['severity'] );
	}

	public function test_filter_contact_info_already_added() {
		$this->options->method( 'get' )
			->withConsecutive(
				[ OptionsInterface::MC_SETUP_COMPLETED_AT, false ],
				[ OptionsInterface::CONTACT_INFO_SETUP, false ]
			)
			->willReturnOnConsecutiveCalls(
				self::TEST_SETUP_COMPLETED,
				true
			);

		$this->assertTrue( has_filter( 'woocommerce_gla_custom_merchant_issues' ) );
		$this->assertEquals(
			[],
			apply_filters( 'woocommerce_gla_custom_merchant_issues', [], new DateTime() )
		);
	}

	public function test_has_account_issues() {
		$this->merchant_statuses->method( 'get_issues' )
			->with( MerchantStatuses::TYPE_ACCOUNT )
			->willReturn(
				[
					'issues' => [
						'code'     => 'issue_code',
						'type'     => 'account',
						'severity' => 'error',
					],
				]
			);

		$this->assertTrue( $this->mc_service->has_account_issues() );
	}

	public function test_has_at_least_one_synced_product() {
		$this->merchant_statuses->method( 'get_product_statistics' )
			->willReturn(
				[
					'statistics' => [
						'active'     => 1,
						'pending'    => 4,
						'not_synced' => 5,
					],
				]
			);

		$this->assertTrue( $this->mc_service->has_at_least_one_synced_product() );
	}

	public function test_has_at_least_one_synced_product_when_no_actives() {
		$this->merchant_statuses->method( 'get_product_statistics' )
								->willReturn(
									[
										'statistics' => [
											'active'     => 0,
											'pending'    => 4,
											'not_synced' => 5,
										],
									]
								);

		$this->assertFalse( $this->mc_service->has_at_least_one_synced_product() );
	}

	public function test_has_at_least_one_synced_product_when_null_statistics() {
		$this->merchant_statuses->method( 'get_product_statistics' )
								->willReturn(
									[
										'statistics' => null,
									]
								);

		$this->assertFalse( $this->mc_service->has_at_least_one_synced_product() );
	}
}
