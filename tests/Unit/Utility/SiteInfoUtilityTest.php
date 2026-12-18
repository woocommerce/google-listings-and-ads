<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Utility;

use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\SiteInfoUtility;

defined( 'ABSPATH' ) || exit;

/**
 * Class SiteInfoUtilityTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Utility
 */
class SiteInfoUtilityTest extends UnitTest {

	/**
	 * @dataProvider site_text_provider
	 *
	 * @param string $saved    The text as saved in Settings > General.
	 * @param string $stored   The form WordPress stores it in.
	 * @param string $expected The plain text.
	 */
	public function test_get_site_name( string $saved, string $stored, string $expected ) {
		update_option( 'blogname', $saved );

		$this->assertSame( $stored, get_option( 'blogname' ) );
		$this->assertSame( $expected, SiteInfoUtility::get_site_name() );
	}

	/**
	 * @dataProvider site_text_provider
	 *
	 * @param string $saved    The text as saved in Settings > General.
	 * @param string $stored   The form WordPress stores it in.
	 * @param string $expected The plain text.
	 */
	public function test_get_site_description( string $saved, string $stored, string $expected ) {
		update_option( 'blogdescription', $saved );

		$this->assertSame( $stored, get_option( 'blogdescription' ) );
		$this->assertSame( $expected, SiteInfoUtility::get_site_description() );
	}

	public function test_non_string_values_give_an_empty_string() {
		add_filter( 'pre_option_blogname', '__return_empty_array' );
		add_filter( 'pre_option_blogdescription', '__return_empty_array' );

		$this->assertSame( '', SiteInfoUtility::get_site_name() );
		$this->assertSame( '', SiteInfoUtility::get_site_description() );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function site_text_provider(): array {
		return [
			'apostrophe'               => [ "Tom's fancy store", 'Tom&#039;s fancy store', "Tom's fancy store" ],
			'ampersand'                => [ 'Salt & Pepper', 'Salt &amp; Pepper', 'Salt & Pepper' ],
			'double quotes'            => [ 'Say "Cheese"', 'Say &quot;Cheese&quot;', 'Say "Cheese"' ],
			'angle bracket'            => [ 'Shop <3', 'Shop &lt;3', 'Shop <3' ],
			'entity typed by merchant' => [ 'Caf&eacute;', 'Caf&eacute;', 'Café' ],
			'decoded only once'        => [ 'Tom &amp;lt; Jerry', 'Tom &amp;lt; Jerry', 'Tom &lt; Jerry' ],
			'no special characters'    => [ 'Plain Store', 'Plain Store', 'Plain Store' ],
		];
	}
}
