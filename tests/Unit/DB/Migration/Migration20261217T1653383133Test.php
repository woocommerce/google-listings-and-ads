<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\DB\Migration;

use Automattic\WooCommerce\GoogleListingsAndAds\DB\Migration\Migration20261217T1653383133;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\GoogleHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateAllProducts;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\UpdateShippingSettings;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MarketService;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class Migration20261217T1653383133Test
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\DB\Migration
 */
class Migration20261217T1653383133Test extends UnitTest {

	/** @var MockObject|OptionsInterface */
	protected $options;

	/** @var MockObject|GoogleHelper */
	protected $google_helper;

	/** @var MockObject|MarketService */
	protected $market_service;

	/** @var MockObject|JobRepository */
	protected $job_repository;

	/** @var MockObject|UpdateShippingSettings */
	protected $update_shipping_settings;

	/** @var MockObject|UpdateAllProducts */
	protected $update_all_products;

	/** @var MockObject|WC */
	protected $wc;

	/** @var Migration20261217T1653383133 */
	protected $migration;

	/** @var array Stored option values keyed by option name. */
	protected $stored = [];

	public function setUp(): void {
		global $wpdb;

		parent::setUp();

		$this->options                  = $this->createMock( OptionsInterface::class );
		$this->google_helper            = $this->createMock( GoogleHelper::class );
		$this->market_service           = $this->createMock( MarketService::class );
		$this->job_repository           = $this->createMock( JobRepository::class );
		$this->update_shipping_settings = $this->createMock( UpdateShippingSettings::class );
		$this->update_all_products      = $this->createMock( UpdateAllProducts::class );
		$this->wc                       = $this->createMock( WC::class );

		$this->google_helper->method( 'is_country_supported' )->willReturnCallback(
			function ( string $country ): bool {
				return in_array( $country, [ 'US', 'DE', 'FR' ], true );
			}
		);

		$this->options->method( 'get' )->willReturnCallback(
			function ( string $name, $default_value = null ) {
				return $this->stored[ $name ] ?? $default_value;
			}
		);

		$this->job_repository->method( 'get' )->willReturnMap(
			[
				[ UpdateShippingSettings::class, $this->update_shipping_settings ],
				[ UpdateAllProducts::class, $this->update_all_products ],
			]
		);

		$this->wc->method( 'get_base_country' )->willReturn( 'US' );

		$this->migration = new Migration20261217T1653383133(
			$wpdb,
			$this->options,
			$this->google_helper,
			$this->market_service,
			$this->job_repository,
			$this->wc
		);
	}

	public function test_applicable_version() {
		$this->assertSame( '3.13.1', $this->migration->get_applicable_version() );
	}

	public function test_removes_unsupported_countries_from_target_audience() {
		$this->stored[ OptionsInterface::TARGET_AUDIENCE ] = [
			'location'  => 'selected',
			'countries' => [ 'DE', 'LT', 'FR', 'MT' ],
		];

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::TARGET_AUDIENCE,
				[
					'location'  => 'selected',
					'countries' => [ 'DE', 'FR' ],
				]
			);

		$removed = [];
		$this->market_service->expects( $this->exactly( 2 ) )
			->method( 'remove_shipping_rows_for_country' )
			->willReturnCallback(
				function ( string $country ) use ( &$removed ) {
					$removed[] = $country;
				}
			);

		$this->update_shipping_settings->expects( $this->once() )->method( 'schedule' );
		$this->update_all_products->expects( $this->once() )->method( 'schedule' );

		$this->migration->apply();

		$this->assertSame( [ 'LT', 'MT' ], $removed );
	}

	public function test_falls_back_to_supported_base_country_when_no_country_is_left() {
		$this->stored[ OptionsInterface::TARGET_AUDIENCE ] = [
			'location'  => 'selected',
			'countries' => [ 'LT' ],
		];

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::TARGET_AUDIENCE,
				[
					'location'  => 'selected',
					'countries' => [ 'US' ],
				]
			);

		$this->migration->apply();
	}

	public function test_leaves_list_empty_when_base_country_is_unsupported() {
		$this->wc = $this->createMock( WC::class );
		$this->wc->method( 'get_base_country' )->willReturn( 'LV' );

		global $wpdb;
		$this->migration = new Migration20261217T1653383133(
			$wpdb,
			$this->options,
			$this->google_helper,
			$this->market_service,
			$this->job_repository,
			$this->wc
		);

		$this->stored[ OptionsInterface::TARGET_AUDIENCE ] = [
			'location'  => 'selected',
			'countries' => [ 'LV' ],
		];

		$this->options->expects( $this->once() )
			->method( 'update' )
			->with(
				OptionsInterface::TARGET_AUDIENCE,
				[
					'location'  => 'selected',
					'countries' => [],
				]
			);

		$this->migration->apply();
	}

	public function test_does_nothing_when_all_countries_are_supported() {
		$this->stored[ OptionsInterface::TARGET_AUDIENCE ] = [
			'location'  => 'selected',
			'countries' => [ 'DE', 'FR' ],
		];
		$this->stored[ OptionsInterface::MARKETS ]         = [
			'us' => [ 'country' => 'US' ],
		];

		$this->options->expects( $this->never() )->method( 'update' );
		$this->market_service->expects( $this->never() )->method( 'remove_shipping_rows_for_country' );
		$this->market_service->expects( $this->never() )->method( 'delete_market' );
		$this->update_shipping_settings->expects( $this->never() )->method( 'schedule' );
		$this->update_all_products->expects( $this->never() )->method( 'schedule' );

		$this->migration->apply();
	}

	public function test_does_nothing_for_all_countries_audience() {
		$this->stored[ OptionsInterface::TARGET_AUDIENCE ] = [
			'location'  => 'all',
			'countries' => [],
		];

		$this->options->expects( $this->never() )->method( 'update' );
		$this->update_shipping_settings->expects( $this->never() )->method( 'schedule' );

		$this->migration->apply();
	}

	public function test_deletes_secondary_markets_with_unsupported_countries() {
		$this->stored[ OptionsInterface::MARKETS ] = [
			'de' => [ 'country' => 'DE' ],
			'lt' => [ 'country' => 'LT' ],
			'si' => [ 'country' => 'SI' ],
		];

		$deleted = [];
		$this->market_service->expects( $this->exactly( 2 ) )
			->method( 'delete_market' )
			->willReturnCallback(
				function ( string $id ) use ( &$deleted ) {
					$deleted[] = $id;
				}
			);

		$this->migration->apply();

		$this->assertSame( [ 'lt', 'si' ], $deleted );
	}

	public function test_continues_when_a_market_delete_fails() {
		$this->stored[ OptionsInterface::MARKETS ]         = [
			'lt' => [ 'country' => 'LT' ],
			'si' => [ 'country' => 'SI' ],
		];
		$this->stored[ OptionsInterface::TARGET_AUDIENCE ] = [
			'location'  => 'selected',
			'countries' => [ 'DE', 'EE' ],
		];

		$deleted = [];
		$this->market_service->method( 'delete_market' )->willReturnCallback(
			function ( string $id ) use ( &$deleted ) {
				if ( 'lt' === $id ) {
					throw new Exception( 'Delete failed.' );
				}
				$deleted[] = $id;
			}
		);

		$exceptions = 0;
		add_action(
			'woocommerce_gla_exception',
			function () use ( &$exceptions ) {
				++$exceptions;
			}
		);

		$this->options->expects( $this->once() )->method( 'update' );

		$this->migration->apply();

		$this->assertSame( [ 'si' ], $deleted );
		$this->assertSame( 1, $exceptions );
	}
}
