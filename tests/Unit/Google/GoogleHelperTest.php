<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Google;

use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Class GoogleHelperTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Google
 */
class GoogleHelperTest extends UnitTest {

	/** @var GoogleHelper $google_helper */
	protected $google_helper;

	/** @var MockObject|WC $wc */
	protected $wc;

	public function test_get_mc_supported_countries_currencies() {
		$supported = $this->google_helper->get_mc_supported_countries_currencies();
		$this->assertNotEmpty( $supported );
		$this->assertArrayHasKey( 'US', $supported );
		$this->assertEquals( 'USD', $supported['US'] );

		// Verify South Korea is not included if the store currency is not KRW.
		$this->assertArrayNotHasKey( 'KR', $supported );
	}

	public function test_get_mc_supported_countries_currencies_includes_south_korea_if_currency_is_KRW() {
		$wc = $this->createMock( WC::class );
		$wc->expects( $this->any() )
			->method( 'get_woocommerce_currency' )
			->willReturn( 'KRW' );
		$google_helper = new GoogleHelper( $wc );

		$supported = $google_helper->get_mc_supported_countries_currencies();
		$this->assertArrayHasKey( 'KR', $supported );
		$this->assertEquals( 'KRW', $supported['KR'] );
	}

	public function test_get_mc_supported_countries() {
		$supported = $this->google_helper->get_mc_supported_countries();
		$this->assertNotEmpty( $supported );
		$this->assertContains( 'US', $supported );
	}

	/**
	 * @dataProvider data_provider_newly_supported_eu_countries
	 *
	 * @param string $country_code Country code.
	 * @param int    $country_id Google location ID.
	 */
	public function test_newly_supported_eu_country( string $country_code, int $country_id ) {
		$supported = $this->google_helper->get_mc_supported_countries_currencies();

		$this->assertArrayHasKey( $country_code, $supported );
		$this->assertSame( 'EUR', $supported[ $country_code ] );
		$this->assertTrue( $this->google_helper->is_country_supported( $country_code ) );
		$this->assertSame( $country_id, $this->google_helper->find_country_id_by_code( $country_code ) );
		$this->assertSame( $country_code, $this->google_helper->find_country_code_by_id( $country_id ) );
	}

	public function data_provider_newly_supported_eu_countries(): array {
		return [
			'Bulgaria'   => [ 'BG', 2100 ],
			'Cyprus'     => [ 'CY', 2196 ],
			'Estonia'    => [ 'EE', 2233 ],
			'Latvia'     => [ 'LV', 2428 ],
			'Lithuania'  => [ 'LT', 2440 ],
			'Luxembourg' => [ 'LU', 2442 ],
			'Malta'      => [ 'MT', 2470 ],
			'Slovenia'   => [ 'SI', 2705 ],
		];
	}

	public function test_get_mc_promotion_supported_countries() {
		$supported = $this->google_helper->get_mc_promotion_supported_countries();
		$this->assertNotEmpty( $supported );
		$this->assertContains( 'US', $supported );
	}

	public function test_get_mc_supported_languages() {
		$supported = $this->google_helper->get_mc_supported_languages();
		$this->assertNotEmpty( $supported );
		$this->assertArrayHasKey( 'en', $supported );
		$this->assertEquals( 'en', $supported['en'] );
		// Hindi is supported by Merchant Center; keep it listed so those merchants are not
		// downgraded to 'en' by resolve_mc_content_language().
		$this->assertArrayHasKey( 'hi', $supported );
	}

	public function test_resolve_mc_content_language_uses_supported_code() {
		$this->assertSame( 'fr', GoogleHelper::resolve_mc_content_language( 'fr_BE' ) );
		// A region-suffixed multilingual plugin code resolves to its two-letter code.
		$this->assertSame( 'pt', GoogleHelper::resolve_mc_content_language( 'pt-pt' ) );
	}

	public function test_resolve_mc_content_language_falls_back_to_en_when_unsupported() {
		// Multilingual plugins can report non-ISO-639-1 codes, e.g. Albanian as 'als' -> 'al'.
		$this->assertSame( 'en', GoogleHelper::resolve_mc_content_language( 'als' ) );
		// Real languages the Merchant Center does not accept fall back too.
		$this->assertSame( 'en', GoogleHelper::resolve_mc_content_language( 'sr' ) );
	}

	public function test_resolve_mc_content_language_falls_back_to_en_for_empty_locale() {
		$this->assertSame( 'en', GoogleHelper::resolve_mc_content_language( '' ) );
	}

	public function test_find_mc_content_language_resolves_supported_codes() {
		$this->assertSame( 'pt', GoogleHelper::find_mc_content_language( 'pt-pt' ) );
		$this->assertSame( 'zh', GoogleHelper::find_mc_content_language( 'zh-hant' ) );
		$this->assertSame( 'nb', GoogleHelper::find_mc_content_language( 'nb' ) );
		$this->assertSame( 'fr', GoogleHelper::find_mc_content_language( 'FR_be' ) );
	}

	public function test_find_mc_content_language_returns_null_when_unsupported() {
		$this->assertNull( GoogleHelper::find_mc_content_language( 'bg' ) );
		$this->assertNull( GoogleHelper::find_mc_content_language( 'sr-latn' ) );
		$this->assertNull( GoogleHelper::find_mc_content_language( '' ) );
	}

	public function test_is_country_supported() {
		$this->assertTrue( $this->google_helper->is_country_supported( 'US' ) );
		$this->assertFalse( $this->google_helper->is_country_supported( 'XX' ) );
	}

	public function test_find_country_code_by_id() {
		$this->assertEquals( 'US', $this->google_helper->find_country_code_by_id( 2840 ) );
	}

	public function test_find_subdivision_code_by_id() {
		$this->assertEquals( 'OR', $this->google_helper->find_subdivision_code_by_id( 21170 ) );
	}

	public function test_find_location_id_by_country_code() {
		$this->assertEquals( 2840, $this->google_helper->find_country_id_by_code( 'US' ) );
	}

	public function test_find_location_id_by_subdivision_code() {
		$this->assertEquals( 21170, $this->google_helper->find_subdivision_id_by_code( 'OR', 'US' ) );
		$this->assertEquals( 20035, $this->google_helper->find_subdivision_id_by_code( 'NSW', 'AU' ) );

		// With an invalid country code provided.
		$this->assertNull( $this->google_helper->find_subdivision_id_by_code( 'NSW', 'US' ) );
		$this->assertNull( $this->google_helper->find_subdivision_id_by_code( 'NSW', 'XX' ) );

		// If there is no matching location code.
		$this->assertNull( $this->google_helper->find_subdivision_id_by_code( 'XX', 'US' ) );

		// If there are no subdivision codes for the country code.
		$this->assertNull( $this->google_helper->find_subdivision_id_by_code( 'OR', 'LB' ) );
	}

	public function test_returns_supported_countries_from_continent() {
		// Mock the WC_Countries class to return the list of countries for the EU continent.
		$this->wc->expects( $this->any() )
			->method( 'get_continents' )
			->willReturn(
				[
					'EU' => [
						'name'      => 'Europe',
						'countries' => [
							// A random country code, not supported by Merchant Center. This should be ignored.
							'OO1',
							// Another random country code, not supported by Merchant Center. This should be ignored.
							'OO2',
							// Countries supported by MC
							'GB',
							'FR',
							'DE',
							'DK',
							// And many more ...
						],
					],
				]
			);

		$this->assertEqualSets(
			[
				'GB',
				'FR',
				'DE',
				'DK',
			],
			$this->google_helper->get_supported_countries_from_continent( 'EU' )
		);
	}

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->wc = $this->createMock( WC::class );
		$this->wc->expects( $this->any() )
			->method( 'get_woocommerce_currency' )
			->willReturn( 'USD' );

		$this->google_helper = new GoogleHelper( $this->wc );
	}
}
