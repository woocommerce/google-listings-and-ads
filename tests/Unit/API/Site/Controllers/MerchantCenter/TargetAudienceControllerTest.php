<?php

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers\MerchantCenter;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Site\Controllers\MerchantCenter\TargetAudienceController;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\TargetAudience;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingZone;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\RESTControllerUnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\ISO3166\ISO3166DataProvider;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Class TargetAudienceControllerTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\Site\Controllers\MerchantCenter
 */
class TargetAudienceControllerTest extends RESTControllerUnitTest {

	/** @var WP $wp */
	protected $wp;

	/** @var WC $wc */
	protected $wc;

	/** @var MockObject|ShippingZone $shipping_zone */
	protected $shipping_zone;

	/** @var MockObject|ISO3166DataProvider $iso_provider */
	protected $iso_provider;

	/** @var MockObject|GoogleHelper $google_helper */
	protected $google_helper;

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var MockObject|TargetAudience $target_audience */
	protected $target_audience;

	/** @var MockObject|MarketService $market_service */
	protected $market_service;

	/** @var string[] Country codes the mocked GoogleHelper reports as unsupported. */
	protected $unsupported_countries = [];

	/** @var TargetAudienceController $controller */
	protected $controller;

	protected const ROUTE_TARGET_AUDIENCE = '/wc/gla/mc/target_audience';

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->wp              = $this->createMock( WP::class );
		$this->wc              = $this->createMock( WC::class );
		$this->shipping_zone   = $this->createMock( ShippingZone::class );
		$this->iso_provider    = $this->createMock( ISO3166DataProvider::class );
		$this->google_helper   = $this->createMock( GoogleHelper::class );
		$this->options         = $this->createMock( OptionsInterface::class );
		$this->target_audience = $this->createMock( TargetAudience::class );
		$this->market_service  = $this->createMock( MarketService::class );

		$this->controller = new TargetAudienceController( $this->server, $this->wp, $this->wc, $this->shipping_zone, $this->google_helper, $this->target_audience, $this->market_service );

		$this->controller->set_iso3166_provider( $this->iso_provider );
		$this->controller->set_options_object( $this->options );
		$this->controller->register();

		$this->google_helper->method( 'is_country_supported' )->willReturnCallback(
			function ( string $country ): bool {
				return ! in_array( $country, $this->unsupported_countries, true );
			}
		);
	}

	/**
	 * Test that GET target audience response includes language_code derived from locale.
	 */
	public function test_get_target_audience_includes_language_code() {
		$this->wp->method( 'get_locale' )->willReturn( 'en_US' );
		$this->options->method( 'get' )->willReturn( [] );

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'GET' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertArrayHasKey( 'language_code', $response->get_data() );
		$this->assertEquals( 'en', $response->get_data()['language_code'] );
	}

	/**
	 * Test that GET target audience response includes main_target_country from TargetAudience.
	 */
	public function test_get_target_audience_includes_main_target_country() {
		$this->wp->method( 'get_locale' )->willReturn( 'en_US' );
		$this->options->method( 'get' )->willReturn( [] );
		$this->target_audience->method( 'get_main_target_country' )->willReturn( 'US' );

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'GET' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertArrayHasKey( 'main_target_country', $response->get_data() );
		$this->assertEquals( 'US', $response->get_data()['main_target_country'] );
	}

	/**
	 * Test that GET target audience lists the selected countries Merchant Center does not support.
	 */
	public function test_get_target_audience_includes_unsupported_countries() {
		$this->unsupported_countries = [ 'LT' ];

		$this->wp->method( 'get_locale' )->willReturn( 'en_US' );
		$this->options->method( 'get' )->willReturnMap(
			[
				[
					OptionsInterface::TARGET_AUDIENCE,
					[],
					[
						'location'  => 'selected',
						'countries' => [ 'DE', 'LT' ],
					],
				],
				[ OptionsInterface::UNSUPPORTED_COUNTRIES_REMOVED, [], [] ],
			]
		);

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'GET' );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( [ 'LT' ], $response->get_data()['unsupported_countries'] );
	}

	/**
	 * Test that GET target audience returns the stored list and lists every country as unsupported
	 * when none of the selected countries is supported.
	 */
	public function test_get_target_audience_when_every_selected_country_is_unsupported() {
		$this->unsupported_countries = [ 'LT', 'MT' ];

		$this->wp->method( 'get_locale' )->willReturn( 'en_US' );
		$this->options->method( 'get' )->willReturnMap(
			[
				[
					OptionsInterface::TARGET_AUDIENCE,
					[],
					[
						'location'  => 'selected',
						'countries' => [ 'LT', 'MT' ],
					],
				],
				[ OptionsInterface::UNSUPPORTED_COUNTRIES_REMOVED, [], [] ],
			]
		);

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'GET' );

		$this->assertEquals( [ 'LT', 'MT' ], $response->get_data()['countries'] );
		$this->assertEquals( [ 'LT', 'MT' ], $response->get_data()['unsupported_countries'] );
	}

	/**
	 * Test that GET target audience lists no unsupported countries when every country is targeted.
	 */
	public function test_get_target_audience_has_no_unsupported_countries_for_all_location() {
		$this->wp->method( 'get_locale' )->willReturn( 'en_US' );
		$this->options->method( 'get' )->willReturnMap(
			[
				[
					OptionsInterface::TARGET_AUDIENCE,
					[],
					[
						'location'  => 'all',
						'countries' => [ 'LT' ],
					],
				],
				[ OptionsInterface::UNSUPPORTED_COUNTRIES_REMOVED, [], [] ],
			]
		);

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'GET' );

		$this->assertEquals( [], $response->get_data()['unsupported_countries'] );
	}

	/**
	 * Test that GET target audience lists the countries the migration removed.
	 */
	public function test_get_target_audience_includes_removed_unsupported_countries() {
		$this->wp->method( 'get_locale' )->willReturn( 'en_US' );
		$this->options->method( 'get' )->willReturnMap(
			[
				[ OptionsInterface::TARGET_AUDIENCE, [], [] ],
				[ OptionsInterface::UNSUPPORTED_COUNTRIES_REMOVED, [], [ 'LT', 'MT' ] ],
			]
		);

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'GET' );

		$this->assertEquals( [ 'LT', 'MT' ], $response->get_data()['removed_unsupported_countries'] );
	}

	/**
	 * Test a successful update of target audience.
	 */
	public function test_update_target_audience() {
		$payload = [
			'location'  => 'selected',
			'countries' => [ 'US', 'GB' ],
		];

		// No countries dropped, so no shipping rows should be cleaned up.
		$this->options->method( 'get' )->willReturn( $payload );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::TARGET_AUDIENCE, $payload );
		$this->market_service->expects( $this->never() )->method( 'remove_shipping_rows_for_country' );

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'POST', $payload );

		$this->assertEquals( 'success', $response->get_data()['status'] );
		$this->assertEquals( 201, $response->get_status() );
	}

	/**
	 * Test a successful update of target audience with empty country codes.
	 */
	public function test_update_target_audience_empty_countries() {
		$payload = [
			'location'  => 'all',
			'countries' => [],
		];

		$this->options->method( 'get' )->willReturn( $payload );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::TARGET_AUDIENCE, $payload );

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'POST', $payload );

		$this->assertEquals( 'success', $response->get_data()['status'] );
		$this->assertEquals( 201, $response->get_status() );
	}

	/**
	 * Test that removing a country from the target audience deletes its shipping
	 * rate/time rows, while countries that remain are left untouched.
	 */
	public function test_update_target_audience_removes_shipping_rows_for_dropped_countries() {
		$previous = [
			'location'  => 'selected',
			'countries' => [ 'US', 'GB', 'FR' ],
		];
		$payload  = [
			'location'  => 'selected',
			'countries' => [ 'US', 'GB' ],
		];

		$this->options->method( 'get' )->willReturn( $previous );
		$this->options->expects( $this->once() )
			->method( 'update' )
			->with( OptionsInterface::TARGET_AUDIENCE, $payload );

		$this->market_service->expects( $this->once() )
			->method( 'remove_shipping_rows_for_country' )
			->with( 'FR' );

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'POST', $payload );

		$this->assertEquals( 'success', $response->get_data()['status'] );
		$this->assertEquals( 201, $response->get_status() );
	}

	/**
	 * Test that switching the target audience to "all" countries does not treat the
	 * previously "selected" countries as removed, since they remain targeted.
	 */
	public function test_update_target_audience_switching_to_all_does_not_remove_shipping_rows() {
		$previous = [
			'location'  => 'selected',
			'countries' => [ 'US', 'GB' ],
		];
		$payload  = [
			'location'  => 'all',
			'countries' => [],
		];

		$this->options->method( 'get' )->willReturn( $previous );
		$this->options->method( 'update' )->willReturn( true );
		$this->google_helper->method( 'get_mc_supported_countries' )->willReturn( [ 'US', 'GB', 'FR' ] );

		$this->market_service->expects( $this->never() )->method( 'remove_shipping_rows_for_country' );

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'POST', $payload );

		$this->assertEquals( 'success', $response->get_data()['status'] );
		$this->assertEquals( 201, $response->get_status() );
	}

	/**
	 * Test a failed update of target audience with invalid country codes.
	 */
	public function test_update_target_audience_invalid_countries() {
		$this->iso_provider
			->method( 'alpha2' )
			->willThrowException( new Exception( 'invalid_country' ) );

		$payload = [
			'location'  => 'selected',
			'countries' => [ 'United States' ],
		];

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'POST', $payload );

		$this->assertEquals( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertEquals( 'Invalid parameter(s): countries', $response->get_data()['message'] );
		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Test that an update with a country Google Merchant Center does not support is rejected.
	 */
	public function test_update_target_audience_rejects_unsupported_country() {
		$this->unsupported_countries = [ 'LT' ];

		$this->options->expects( $this->never() )->method( 'update' );

		$payload = [
			'location'  => 'selected',
			'countries' => [ 'DE', 'LT' ],
		];

		$response = $this->do_request( self::ROUTE_TARGET_AUDIENCE, 'POST', $payload );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals(
			'Google Merchant Center does not support LT yet. Remove it to save your settings.',
			$response->get_data()['data']['params']['countries']
		);
	}
}
