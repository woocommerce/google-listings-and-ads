<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping;

use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ZoneMethodsParser;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;
use ReflectionMethod;
use RuntimeException;
use WC_Shipping_Flat_Rate;
use WC_Shipping_Free_Shipping;
use WC_Shipping_Method;
use WC_Shipping_Zone;

/**
 * Class ZoneMethodsParserTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Shipping
 */
class ZoneMethodsParserTest extends UnitTest {

	/** @var MockObject|WC $wc */
	protected $wc;

	/** @var ZoneMethodsParser $methods_parser */
	protected $methods_parser;

	public function test_returns_flat_rate_methods() {
		$flat_rate     = $this->createMock( WC_Shipping_Flat_Rate::class );
		$flat_rate->id = ZoneMethodsParser::METHOD_FLAT_RATE;
		$flat_rate->expects( $this->any() )
			->method( 'get_option' )
			->willReturnMap(
				[
					[ 'cost', null, 10 ],
				]
			);

		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->expects( $this->any() )
			->method( 'get_shipping_methods' )
			->willReturn( [ $flat_rate ] );

		$shipping_rates = $this->methods_parser->parse( $zone );
		$this->assertCount( 1, $shipping_rates );
		$this->assertEquals( 10, $shipping_rates[0]->get_rate() );
	}

	public function test_returns_flat_rate_methods_with_decimals_and_comma() {
		$flat_rate     = $this->createMock( WC_Shipping_Flat_Rate::class );
		$flat_rate->id = ZoneMethodsParser::METHOD_FLAT_RATE;
		$flat_rate->expects( $this->any() )
			->method( 'get_option' )
			->willReturnMap(
				[
					[ 'cost', null, '10,6' ],
				]
			);

		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->expects( $this->any() )
			->method( 'get_shipping_methods' )
			->willReturn( [ $flat_rate ] );

		$shipping_rates = $this->methods_parser->parse( $zone );
		$this->assertCount( 1, $shipping_rates );
		$this->assertEquals( 10.6, $shipping_rates[0]->get_rate() );
	}

	public function test_returns_flat_rate_methods_with_decimals_and_dot() {
		$flat_rate     = $this->createMock( WC_Shipping_Flat_Rate::class );
		$flat_rate->id = ZoneMethodsParser::METHOD_FLAT_RATE;
		$flat_rate->expects( $this->any() )
			->method( 'get_option' )
			->willReturnMap(
				[
					[ 'cost', null, '10.6' ],
				]
			);

		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->expects( $this->any() )
			->method( 'get_shipping_methods' )
			->willReturn( [ $flat_rate ] );

		$shipping_rates = $this->methods_parser->parse( $zone );
		$this->assertCount( 1, $shipping_rates );
		$this->assertEquals( 10.6, $shipping_rates[0]->get_rate() );
	}

	public function test_returns_flat_rate_methods_with_more_than_two_decimals() {
		$flat_rate     = $this->createMock( WC_Shipping_Flat_Rate::class );
		$flat_rate->id = ZoneMethodsParser::METHOD_FLAT_RATE;
		$flat_rate->expects( $this->any() )
			->method( 'get_option' )
			->willReturnMap(
				[
					[ 'cost', null, '10.6123' ],
				]
			);

		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->expects( $this->any() )
			->method( 'get_shipping_methods' )
			->willReturn( [ $flat_rate ] );

		$shipping_rates = $this->methods_parser->parse( $zone );
		$this->assertCount( 1, $shipping_rates );
		$this->assertEquals( 10.61, $shipping_rates[0]->get_rate() );
	}

	public function test_returns_flat_rate_methods_including_shipping_classes() {
		// Return three sample shipping classes.
		$light_class          = new \stdClass();
		$light_class->term_id = 0;
		$light_class->slug    = 'light';
		$heavy_class          = new \stdClass();
		$heavy_class->term_id = 1;
		$heavy_class->slug    = 'heavy';
		$qty_class            = new \stdClass();
		$qty_class->term_id   = 2;
		$qty_class->slug      = 'qty';
		$shipping_classes     = [ $light_class, $heavy_class, $qty_class ];
		$this->wc->expects( $this->any() )
			->method( 'get_shipping_classes' )
			->willReturn( $shipping_classes );

		$flat_rate     = $this->createMock( WC_Shipping_Flat_Rate::class );
		$flat_rate->id = ZoneMethodsParser::METHOD_FLAT_RATE;
		$flat_rate->expects( $this->any() )
			->method( 'get_option' )
			->willReturnMap(
				[
					[ 'cost', null, 10 ],
					[ 'class_cost_0', null, '5,20' ], // Comma decimal separator will be converted to dot.
					[ 'class_cost_1', null, 15 ],
					[ 'class_cost_2', null, '[qty] / 10' ],
					[ 'no_class_cost', null, '6,7' ],
				]
			);

		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->expects( $this->any() )
			->method( 'get_shipping_methods' )
			->willReturn( [ $flat_rate ] );

		$shipping_rates = $this->methods_parser->parse( $zone );

		// The shipping class with a dynamic price should be ignored. The third rate is the one with no class.
		$this->assertCount( 3, $shipping_rates );

		$classes = array_map(
			function ( ShippingRate $shipping_rate ) {
				return $shipping_rate->get_applicable_classes();
			},
			$shipping_rates
		);
		$this->assertEqualSets(
			[
				[],
				[ 'light' ],
				[ 'heavy' ],
			],
			$classes
		);

		foreach ( $shipping_rates as $shipping_rate ) {
			if ( [] === $shipping_rate->get_applicable_classes() ) {
				// The `no_class_cost` should be added to the flat rate method cost (10+6.7=16.7).
				$this->assertEquals( 16.7, $shipping_rate->get_rate() );
			} elseif ( [ 'light' ] === $shipping_rate->get_applicable_classes() ) {
				// The shipping class costs should be added to the flat rate method cost (10+5.20=15.20).
				$this->assertEquals( 15.20, $shipping_rate->get_rate() );
			} elseif ( [ 'heavy' ] === $shipping_rate->get_applicable_classes() ) {
				// The shipping class costs should be added to the flat rate method cost (10+15=25).
				$this->assertEquals( 25, $shipping_rate->get_rate() );
			}
		}
	}

	/**
	 * @param string $requires
	 *
	 * @dataProvider return_free_shipping_min_amount_requirements
	 */
	public function test_returns_free_shipping_methods( string $requires ) {
		$free_shipping     = $this->createMock( WC_Shipping_Free_Shipping::class );
		$free_shipping->id = ZoneMethodsParser::METHOD_FREE;
		$free_shipping->expects( $this->any() )
			->method( 'get_option' )
			->willReturnMap(
				[
					[ 'requires', null, $requires ],
					[ 'min_amount', null, 99.99 ],
				]
			);

		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->expects( $this->any() )
			->method( 'get_shipping_methods' )
			->willReturn( [ $free_shipping ] );

		$shipping_rates = $this->methods_parser->parse( $zone );
		$this->assertCount( 1, $shipping_rates );
		$this->assertEquals( 0, $shipping_rates[0]->get_rate() );
		$this->assertEquals( 99.99, $shipping_rates[0]->get_min_order_amount() );
	}

	/**
	 * @param string $requires
	 *
	 * @dataProvider return_free_shipping_coupon_requirements
	 */
	public function test_ignores_free_shipping_methods_if_they_require_coupons( string $requires ) {
		$free_shipping     = $this->createMock( WC_Shipping_Free_Shipping::class );
		$free_shipping->id = ZoneMethodsParser::METHOD_FREE;
		$free_shipping->expects( $this->any() )
			->method( 'get_option' )
			->willReturnMap(
				[
					[ 'requires', null, $requires ],
					[ 'min_amount', null, 99.99 ],
				]
			);

		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->expects( $this->any() )
			->method( 'get_shipping_methods' )
			->willReturn( [ $free_shipping ] );

		$this->assertEmpty( $this->methods_parser->parse( $zone ) );
	}

	public function test_ignores_unsupported_methods() {
		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->expects( $this->any() )
			->method( 'get_shipping_methods' )
			->willReturn(
				[
					(object) [
						'enabled' => true,
						'title'   => 'Unsupported method',
						'id'      => 'a_random_unsupported_method',
					],
				]
			);

		$this->assertEmpty( $this->methods_parser->parse( $zone ) );
	}

	public function test_filter_returns_rates_for_unsupported_method() {
		$method = $this->create_third_party_method();
		$zone   = $this->create_zone_with_methods( [ $method ] );
		$rate   = new ShippingRate( 4.95 );

		$filter_args = [];
		add_filter(
			'woocommerce_gla_handle_shipping_method_to_rates',
			function ( ...$args ) use ( $rate, &$filter_args ) {
				$filter_args = $args;

				return [ $rate ];
			},
			10,
			3
		);

		$this->assertSame( [ $rate ], $this->methods_parser->parse( $zone ) );
		$this->assertSame( [ [], $method, $zone ], $filter_args );
	}

	public function test_filter_callback_with_two_parameters_still_works() {
		$zone = $this->create_zone_with_methods( [ $this->create_third_party_method() ] );

		add_filter(
			'woocommerce_gla_handle_shipping_method_to_rates',
			function ( array $rates, object $method ) {
				$rates[] = new ShippingRate( 'third_party' === $method->id ? 7 : 0 );

				return $rates;
			},
			10,
			2
		);

		$shipping_rates = $this->methods_parser->parse( $zone );
		$this->assertCount( 1, $shipping_rates );
		$this->assertEquals( 7, $shipping_rates[0]->get_rate() );
	}

	/**
	 * @dataProvider return_invalid_filter_values
	 *
	 * @param mixed $filter_value
	 * @param int   $ignored_count
	 */
	public function test_invalid_filter_values_are_ignored_and_logged( $filter_value, int $ignored_count ) {
		$zone = $this->create_zone_with_methods( [ $this->create_third_party_method() ] );

		add_filter(
			'woocommerce_gla_handle_shipping_method_to_rates',
			function () use ( $filter_value ) {
				return $filter_value;
			}
		);

		$errors = [];
		add_action(
			'woocommerce_gla_error',
			function ( $message ) use ( &$errors ) {
				$errors[] = $message;
			}
		);

		$this->assertSame( [], $this->methods_parser->parse( $zone ) );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( "Ignored {$ignored_count} invalid", $errors[0] );
		$this->assertStringContainsString( 'third_party', $errors[0] );
	}

	public function test_invalid_rate_does_not_discard_the_valid_rates_of_the_method() {
		$zone       = $this->create_zone_with_methods( [ $this->create_third_party_method() ] );
		$valid_rate = new ShippingRate( 5 );

		add_filter(
			'woocommerce_gla_handle_shipping_method_to_rates',
			function () use ( $valid_rate ) {
				return [ new ShippingRate( -1 ), $valid_rate ];
			}
		);

		$this->assertSame( [ $valid_rate ], $this->methods_parser->parse( $zone ) );
	}

	/**
	 * @testWith [false]
	 *           [true]
	 *
	 * @param bool $nested_parse_fails
	 */
	public function test_filter_receives_the_zone_of_the_method_after_a_nested_parse( bool $nested_parse_fails ) {
		$inner_zone = $this->create_zone_with_methods( [ $this->create_third_party_method( 'inner' ) ] );
		$outer_zone = $this->create_zone_with_methods(
			[
				$this->create_third_party_method( 'nesting' ),
				$this->create_third_party_method( 'outer' ),
			]
		);

		$zones = [];
		add_filter(
			'woocommerce_gla_handle_shipping_method_to_rates',
			function ( $rates, $method, $zone ) use ( $inner_zone, $nested_parse_fails, &$zones ) {
				$zones[ $method->id ] = $zone;

				if ( 'inner' === $method->id && $nested_parse_fails ) {
					throw new RuntimeException( 'Broken extension.' );
				}

				if ( 'nesting' === $method->id ) {
					try {
						$this->methods_parser->parse( $inner_zone );
					} catch ( RuntimeException $exception ) {
						$zones['exception'] = $exception;
					}

					// A class that overrides this protected method can also call it after a nested parse.
					$shipping_method_to_rates = new ReflectionMethod( ZoneMethodsParser::class, 'shipping_method_to_rates' );
					$shipping_method_to_rates->setAccessible( true );
					$shipping_method_to_rates->invoke( $this->methods_parser, $this->create_third_party_method( 'direct' ) );
				}

				return $rates;
			},
			10,
			3
		);

		$this->methods_parser->parse( $outer_zone );

		$this->assertSame( $outer_zone, $zones['nesting'] );
		$this->assertSame( $inner_zone, $zones['inner'] );
		$this->assertSame( $outer_zone, $zones['direct'] );
		$this->assertSame( $outer_zone, $zones['outer'] );
		$this->assertSame( $nested_parse_fails, isset( $zones['exception'] ) );
	}

	public function test_get_unsupported_methods_returns_only_third_party_methods_without_rates() {
		$handled   = $this->create_third_party_method( 'handled' );
		$unhandled = $this->create_third_party_method( 'unhandled' );

		// A flat rate with a formula and free shipping with a coupon have no rate to sync either.
		$flat_rate     = $this->createMock( WC_Shipping_Flat_Rate::class );
		$flat_rate->id = ZoneMethodsParser::METHOD_FLAT_RATE;
		$flat_rate->method( 'get_option' )->willReturn( '[qty] * 5' );
		$free_shipping     = $this->createMock( WC_Shipping_Free_Shipping::class );
		$free_shipping->id = ZoneMethodsParser::METHOD_FREE;
		$free_shipping->method( 'get_option' )->willReturn( 'coupon' );

		$third_party_pickup     = $this->createMock( WC_Shipping_Method::class );
		$third_party_pickup->id = 'third_party_pickup';
		$third_party_pickup->method( 'supports' )->with( 'local-pickup' )->willReturn( true );

		$zone = $this->create_zone_with_methods(
			[
				$flat_rate,
				$free_shipping,
				$this->create_third_party_method( 'local_pickup' ),
				$third_party_pickup,
				$handled,
				$unhandled,
			]
		);

		add_filter(
			'woocommerce_gla_handle_shipping_method_to_rates',
			function ( $rates, $method ) {
				return 'handled' === $method->id ? [ new ShippingRate( 5 ) ] : $rates;
			},
			10,
			2
		);

		$this->assertSame( [ $unhandled ], $this->methods_parser->get_unsupported_methods( $zone, [ 'NL' ] ) );
	}

	public function test_ignores_flat_rate_methods_with_no_rate() {
		$flat_rate     = $this->createMock( WC_Shipping_Flat_Rate::class );
		$flat_rate->id = ZoneMethodsParser::METHOD_FLAT_RATE;
		$flat_rate->expects( $this->any() )
			->method( 'get_option' )
			->willReturnMap(
				[
					[ 'cost', null ],
					[ 'no_class_cost', null ],
				]
			);

		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->expects( $this->any() )
			->method( 'get_shipping_methods' )
			->willReturn( [ $flat_rate ] );

		$this->assertEmpty( $this->methods_parser->parse( $zone ) );
	}

	public function test_ignores_flat_rate_methods_with_non_numeric_rate() {
		$flat_rate     = $this->createMock( WC_Shipping_Flat_Rate::class );
		$flat_rate->id = ZoneMethodsParser::METHOD_FLAT_RATE;
		$flat_rate->expects( $this->any() )
			->method( 'get_option' )
			->willReturnMap(
				[
					[ 'cost', '[qty] * 5' ],
				]
			);

		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->expects( $this->any() )
			->method( 'get_shipping_methods' )
			->willReturn( [ $flat_rate ] );

		$this->assertEmpty( $this->methods_parser->parse( $zone ) );
	}

	/**
	 * Returns two options for the `requires` options of a free-shipping method that require a minimum order amount.
	 *
	 * @return array
	 */
	public function return_free_shipping_min_amount_requirements(): array {
		return [
			[ 'min_amount' ],
			[ 'either' ],
		];
	}

	/**
	 * Returns two options for the `requires` options of a free-shipping method that require a coupon.
	 *
	 * @return array
	 */
	public function return_free_shipping_coupon_requirements(): array {
		return [
			[ 'coupon' ],
			[ 'both' ],
		];
	}

	/**
	 * Returns values that the filter for unsupported shipping methods should not return.
	 *
	 * @return array
	 */
	public function return_invalid_filter_values(): array {
		return [
			'null'            => [ null, 1 ],
			'number'          => [ 5, 1 ],
			'false'           => [ false, 1 ],
			'array of floats' => [ [ 5.0, 6.0 ], 2 ],
			'negative rate'   => [ [ new ShippingRate( -5 ) ], 1 ],
			'not a number'    => [ [ ( new ShippingRate( 0 ) )->set_rate( NAN ) ], 1 ],
			'infinite rate'   => [ [ ( new ShippingRate( 0 ) )->set_rate( INF ) ], 1 ],
		];
	}

	/**
	 * Creates a shipping method that this plugin doesn't support by itself.
	 *
	 * @param string $id
	 *
	 * @return object
	 */
	private function create_third_party_method( string $id = 'third_party' ): object {
		return (object) [
			'enabled' => true,
			'title'   => 'Third-party method',
			'id'      => $id,
		];
	}

	/**
	 * Creates a shipping zone with the given shipping methods.
	 *
	 * @param object[] $methods
	 *
	 * @return MockObject|WC_Shipping_Zone
	 */
	private function create_zone_with_methods( array $methods ): WC_Shipping_Zone {
		$zone = $this->createMock( WC_Shipping_Zone::class );
		$zone->method( 'get_shipping_methods' )->willReturn( $methods );

		return $zone;
	}

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->wc             = $this->createMock( WC::class );
		$this->methods_parser = new ZoneMethodsParser( $this->wc );
	}
}
