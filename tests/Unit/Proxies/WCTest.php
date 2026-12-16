<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Proxies;

use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use WC_Countries;
use WC_Session;

/**
 * Class WCTest
 *
 * @group Proxies
 */
class WCTest extends UnitTest {

	/** @var WC_Session|null */
	private $original_session;

	/** @var WC */
	private $wc;

	public function setUp(): void {
		parent::setUp();
		$this->original_session = WC()->session;
		$this->wc               = new WC( $this->createMock( WC_Countries::class ) );
	}

	public function tearDown(): void {
		WC()->session = $this->original_session;
		parent::tearDown();
	}

	public function test_get_customer_details_returns_session_customer() {
		$customer = [ 'email' => 'customer@example.org' ];

		$session = $this->createMock( WC_Session::class );
		$session->expects( $this->once() )
			->method( 'get' )
			->with( 'customer', [] )
			->willReturn( $customer );
		WC()->session = $session;

		$this->assertSame( $customer, $this->wc->get_customer_details() );
	}

	public function test_get_customer_details_returns_empty_array_when_session_is_not_loaded() {
		WC()->session = null;

		$this->assertSame( [], $this->wc->get_customer_details() );
	}

	public function test_get_shipping_countries_returns_and_caches_woocommerce_shipping_countries() {
		$countries = [
			'MU' => 'Mauritius',
			'MZ' => 'Mozambique',
		];

		$wc_countries = $this->createMock( WC_Countries::class );
		$wc_countries->expects( $this->once() )
			->method( 'get_shipping_countries' )
			->willReturn( $countries );

		$wc = new WC( $wc_countries );

		$this->assertSame( $countries, $wc->get_shipping_countries() );
		$this->assertSame( $countries, $wc->get_shipping_countries() );
	}

	public function test_get_shipping_countries_is_empty_when_shipping_is_disabled_by_filter() {
		$wc_countries = $this->createMock( WC_Countries::class );
		$wc_countries->method( 'get_shipping_countries' )->willReturn( [ 'MU' => 'Mauritius' ] );

		add_filter( 'wc_shipping_enabled', '__return_false' );

		$this->assertSame( [], ( new WC( $wc_countries ) )->get_shipping_countries() );
	}
}
