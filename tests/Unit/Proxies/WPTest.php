<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Proxies;

use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;

defined( 'ABSPATH' ) || exit;

/**
 * Class WPTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Proxies
 */
class WPTest extends UnitTest {

	/**
	 * Runs after each test is executed.
	 */
	public function tearDown(): void {
		unset( $_COOKIE['wp_consent_marketing'], $_COOKIE['custom_marketing'] );
		parent::tearDown();
	}

	public function test_has_consent_ignores_stored_choice_when_consent_api_is_not_active() {
		$_COOKIE['wp_consent_marketing'] = 'deny';

		$this->assertTrue( ( new WP() )->has_consent( 'marketing' ) );
	}

	/**
	 * The stubbed wp_has_consent() always returns true, like the real one does on a
	 * store that declares no consent type.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_has_consent_honors_a_stored_denial() {
		require_once dirname( __DIR__, 2 ) . '/data/wp-consent-api-functions.php';
		$wp = new WP();

		$this->assertTrue( $wp->has_consent( 'marketing' ) );

		$_COOKIE['wp_consent_marketing'] = 'allow';
		$this->assertTrue( $wp->has_consent( 'marketing' ) );

		$_COOKIE['wp_consent_marketing'] = 'deny';
		$this->assertFalse( $wp->has_consent( 'marketing' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_has_consent_coerces_a_non_bool_filtered_value() {
		require_once dirname( __DIR__, 2 ) . '/data/wp-consent-api-functions.php';
		$wp       = new WP();
		$filtered = null;
		add_filter(
			'wp_has_consent',
			function () use ( &$filtered ) {
				return $filtered;
			}
		);

		$this->assertFalse( $wp->has_consent( 'marketing' ) );

		$filtered = 1;
		$this->assertTrue( $wp->has_consent( 'marketing' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_has_consent_uses_the_filtered_cookie_prefix() {
		require_once dirname( __DIR__, 2 ) . '/data/wp-consent-api-functions.php';
		add_filter(
			'wp_consent_cookie_prefix',
			function () {
				return 'custom';
			}
		);

		$_COOKIE['custom_marketing'] = 'deny';

		$this->assertFalse( ( new WP() )->has_consent( 'marketing' ) );
	}
}
