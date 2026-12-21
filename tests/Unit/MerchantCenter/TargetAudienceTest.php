<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\MerchantCenter;

use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\TargetAudience;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\Options;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class TargetAudienceTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\MerchantCenter
 */
class TargetAudienceTest extends UnitTest {

	/** @var MockObject|WC */
	protected $wc;

	/** @var MockObject|OptionsInterface */
	protected $options;

	/** @var MockObject|GoogleHelper */
	protected $google_helper;

	/** @var TargetAudience */
	protected $target_audience;

	public function setUp(): void {
		parent::setUp();

		$this->wc            = $this->createMock( WC::class );
		$this->options       = $this->createMock( OptionsInterface::class );
		$this->google_helper = $this->createMock( GoogleHelper::class );

		$this->wc->method( 'get_base_country' )->willReturn( 'US' );
		$this->google_helper->method( 'is_country_supported' )->willReturnCallback(
			function ( string $country ): bool {
				return in_array( $country, [ 'US', 'DE', 'FR' ], true );
			}
		);

		$this->target_audience = new TargetAudience( $this->wc, $this->options, $this->google_helper );
	}

	public function test_get_target_countries_defaults_to_base_country() {
		$this->options->method( 'get' )->willReturn( [] );

		$this->assertSame( [ 'US' ], $this->target_audience->get_target_countries() );
	}

	public function test_get_target_countries_returns_all_supported_countries() {
		$this->options->method( 'get' )->willReturn( [ 'location' => 'all' ] );
		$this->google_helper->method( 'get_mc_supported_countries' )->willReturn( [ 'US', 'DE', 'FR' ] );

		$this->assertSame( [ 'US', 'DE', 'FR' ], $this->target_audience->get_target_countries() );
	}

	public function test_get_target_countries_returns_selected_countries() {
		$this->options->method( 'get' )->willReturn(
			[
				'location'  => 'selected',
				'countries' => [ 'DE', 'FR' ],
			]
		);

		$this->assertSame( [ 'DE', 'FR' ], $this->target_audience->get_target_countries() );
	}

	public function test_get_target_countries_leaves_out_unsupported_selected_countries() {
		$this->options->method( 'get' )->willReturn(
			[
				'location'  => 'selected',
				'countries' => [ 'DE', 'LT', 'FR', 'MT' ],
			]
		);

		$this->assertSame( [ 'DE', 'FR' ], $this->target_audience->get_target_countries() );
	}

	public function test_get_target_countries_falls_back_to_base_country_when_no_selected_country_is_supported() {
		$this->options->method( 'get' )->willReturn(
			[
				'location'  => 'selected',
				'countries' => [ 'LT', 'MT' ],
			]
		);

		$this->assertSame( [ 'US' ], $this->target_audience->get_target_countries() );
	}

	public function test_get_main_target_country_skips_unsupported_first_country() {
		$this->options->method( 'get' )->willReturn(
			[
				'location'  => 'selected',
				'countries' => [ 'LT', 'DE' ],
			]
		);

		$this->assertSame( 'DE', $this->target_audience->get_main_target_country() );
	}

	public function test_has_only_unsupported_countries_when_no_selected_country_is_supported() {
		$this->options->method( 'get' )->willReturn(
			[
				'location'  => 'selected',
				'countries' => [ 'LT', 'MT' ],
			]
		);

		$this->assertTrue( $this->target_audience->has_only_unsupported_countries() );
	}

	public function test_has_only_unsupported_countries_when_some_selected_countries_are_supported() {
		$this->options->method( 'get' )->willReturn(
			[
				'location'  => 'selected',
				'countries' => [ 'LT', 'DE' ],
			]
		);

		$this->assertFalse( $this->target_audience->has_only_unsupported_countries() );
	}

	public function test_has_only_unsupported_countries_for_all_location() {
		$this->options->method( 'get' )->willReturn( [ 'location' => 'all' ] );

		$this->assertFalse( $this->target_audience->has_only_unsupported_countries() );
	}

	public function test_has_only_unsupported_countries_without_saved_audience() {
		$this->options->method( 'get' )->willReturn( null );

		$this->assertFalse( $this->target_audience->has_only_unsupported_countries() );
	}

	/**
	 * Options keeps the first value it reads, default included, so a null read here
	 * would reach later callers that expect an array.
	 */
	public function test_has_only_unsupported_countries_does_not_cache_null_for_a_missing_audience() {
		delete_option( 'gla_' . OptionsInterface::TARGET_AUDIENCE );

		$options = new Options();
		$options->set_wp_proxy_object( new WP() );
		$target_audience = new TargetAudience( $this->wc, $options, $this->google_helper );

		$this->assertFalse( $target_audience->has_only_unsupported_countries() );
		$this->assertSame( [], $options->get( OptionsInterface::TARGET_AUDIENCE, [] ) );
	}
}
