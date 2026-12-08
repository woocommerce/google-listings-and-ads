<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Google;

use Automattic\WooCommerce\GoogleListingsAndAds\Google\SiteVerificationMeta;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class SiteVerificationMetaTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Google
 */
class SiteVerificationMetaTest extends UnitTest {

	/** @var MockObject|OptionsInterface $options */
	protected $options;

	/** @var SiteVerificationMeta $meta */
	protected $meta;

	protected const TEST_META_TAG = '<meta name="google-site-verification" content="abc" />';

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->options = $this->createMock( OptionsInterface::class );

		$this->meta = new SiteVerificationMeta();
		$this->meta->set_options_object( $this->options );
		$this->meta->register();
	}

	public function test_meta_tag_in_header() {
		$this->options->expects( $this->once() )
			->method( 'get' )
			->with( OptionsInterface::SITE_VERIFICATION )
			->willReturn( [ 'meta_tag' => self::TEST_META_TAG ] );

		$this->assertSame( 'abc', $this->get_verification_meta_content() );
	}

	public function test_meta_tag_not_in_header() {
		$this->assertNull( $this->get_verification_meta_content() );
	}

	/**
	 * Gets the content of the site verification meta tag printed in wp_head.
	 *
	 * Parses the markup instead of matching a literal string, because kses
	 * serializes tags differently across WordPress versions (WordPress 7.2
	 * reorders the attributes and drops the self-closing slash).
	 *
	 * @return string|null The meta tag content, or null if the tag isn't printed.
	 */
	protected function get_verification_meta_content(): ?string {
		$processor = new \WP_HTML_Tag_Processor( $this->get_wp_head() );

		while ( $processor->next_tag( 'meta' ) ) {
			if ( 'google-site-verification' === $processor->get_attribute( 'name' ) ) {
				return $processor->get_attribute( 'content' );
			}
		}

		return null;
	}

	protected function get_wp_head() {
		ob_start();
		do_action( 'wp_head' );
		return ob_get_clean();
	}
}
