<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Utility;

use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\ImageUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait\DataTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Utility\DimensionUtility;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Validator\ImageUrlConstraint;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\Symfony\Component\Validator\Validation;

/**
 * Class ImageUtilityTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Utility
 */
class ImageUtilityTest extends UnitTest {

	use DataTrait;

	protected const SUBSIZE_IMAGE_KEY = 'test_subsize_key';

	/** @var ImageUtility $image_utility */
	protected $image_utility;

	/** @var WP $wp */
	protected $wp;

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->wp            = new WP();
		$this->image_utility = new ImageUtility( $this->wp );
	}

	protected function assert_aspect_rate_tolerance( DimensionUtility $suggested, DimensionUtility $recommended, float $tolerance = 0.01 ) {
		$precision = ( $suggested->x / $suggested->y ) * $tolerance;
		$this->assertTrue( wp_fuzzy_number_match( $suggested->x / $suggested->y, $recommended->x / $recommended->y, $precision ) );
	}

	public function test_add_subsize_image() {
		// Image size: 64x64px.
		$image_id = $this->factory()->attachment->create_upload_object( $this->get_data_file_path( 'test-image-1.png' ) );

		$metadata = wp_get_attachment_metadata( $image_id );

		$this->assertArrayNotHasKey( self::SUBSIZE_IMAGE_KEY, $metadata['sizes'] );

		// Add subsize of 20x20px
		$new_subisze = new DimensionUtility( 20, 20 );
		$this->image_utility->maybe_add_subsize_image( $image_id, self::SUBSIZE_IMAGE_KEY, $new_subisze );

		$metadata_updated = wp_get_attachment_metadata( $image_id );

		$this->assertArrayHasKey( self::SUBSIZE_IMAGE_KEY, $metadata_updated['sizes'] );
	}

	public function test_real_size_bigger_than_suggested_square() {
		$real_size        = new DimensionUtility( 1350, 1550 );
		$recommended_size = new DimensionUtility( 1200, 1200 );
		$minimum_size     = new DimensionUtility( 300, 300 );

		$suggested_size = $this->image_utility->recommend_size( $real_size, $recommended_size, $minimum_size );

		$this->assertEquals( 1200, $suggested_size->x );
		$this->assertEquals( 1200, $suggested_size->y );

		$this->assert_aspect_rate_tolerance( $suggested_size, $recommended_size );
	}

	public function test_real_size_bigger_than_suggested_landscape() {
		$real_size        = new DimensionUtility( 850, 600 );
		$recommended_size = new DimensionUtility( 725, 525 );
		$minimum_size     = new DimensionUtility( 300, 200 );

		$suggested_size = $this->image_utility->recommend_size( $real_size, $recommended_size, $minimum_size );

		$this->assertEquals( 725, $suggested_size->x );
		$this->assertEquals( 525, $suggested_size->y );

		$this->assert_aspect_rate_tolerance( $suggested_size, $recommended_size );
	}

	public function test_real_size_smaller_than_suggested_square() {
		$real_size        = new DimensionUtility( 350, 350 );
		$recommended_size = new DimensionUtility( 700, 700 );
		$minimum_size     = new DimensionUtility( 300, 200 );

		$suggested_size = $this->image_utility->recommend_size( $real_size, $recommended_size, $minimum_size );

		$this->assertEquals( 350, $suggested_size->x );
		$this->assertEquals( 350, $suggested_size->y );

		$this->assert_aspect_rate_tolerance( $suggested_size, $recommended_size );
	}

	public function test_real_size_smaller_than_suggested_landscape() {
		$real_size        = new DimensionUtility( 350, 225 );
		$recommended_size = new DimensionUtility( 725, 525 );
		$minimum_size     = new DimensionUtility( 300, 200 );

		$suggested_size = $this->image_utility->recommend_size( $real_size, $recommended_size, $minimum_size );

		$this->assertEquals( 310, $suggested_size->x );
		$this->assertEquals( 225, $suggested_size->y );

		$this->assert_aspect_rate_tolerance( $suggested_size, $recommended_size );
	}

	public function test_recommend_size_less_than_the_minimum() {
		$real_size        = new DimensionUtility( 100, 400 );
		$recommended_size = new DimensionUtility( 600, 300 );
		$minimum_size     = new DimensionUtility( 300, 200 );

		$suggested_size = $this->image_utility->recommend_size( $real_size, $recommended_size, $minimum_size );

		$this->assertFalse( $suggested_size );
	}

	/**
	 * @dataProvider provide_image_urls_to_encode
	 *
	 * @param string|false $url      Image URL, or false for a missing attachment.
	 * @param string|false $expected Expected value after encoding.
	 */
	public function test_encodes_url_path_characters_the_validator_rejects( $url, $expected ) {
		$this->assertSame( $expected, ImageUtility::encode_image_url( $url ) );
	}

	public function provide_image_urls_to_encode(): array {
		$base = 'https://shop.test/wp-content/uploads/2026/12/';

		return [
			'trademark'               => [ $base . 'Sample™-Product.jpg', $base . 'Sample%E2%84%A2-Product.jpg' ],
			'curly apostrophe'        => [ $base . 'Peak’s.png', $base . 'Peak%E2%80%99s.png' ],
			'multiplication sign'     => [ $base . '600-×-300.png', $base . '600-%C3%97-300.png' ],
			'euro keeps letters raw'  => [ $base . 'æą€.jpg', $base . 'æą%E2%82%AC.jpg' ],
			'en dash'                 => [ $base . 'Pads-–-100-sheet-pad.jpg', $base . 'Pads-%E2%80%93-100-sheet-pad.jpg' ],
			'space'                   => [ $base . 'two words.jpg', $base . 'two%20words.jpg' ],
			'mixed percent'           => [ $base . '50%-off%E2%84%A2™.jpg', $base . '50%25-off%E2%84%A2%E2%84%A2.jpg' ],
			'combining mark, no NFC'  => [ $base . "x\u{0301}™.jpg", $base . 'x%CC%81%E2%84%A2.jpg' ],
			'NFC-decomposing letter'  => [ $base . "\u{0958}-™.jpg", $base . '%E0%A5%98-%E2%84%A2.jpg' ],
			'decomposed letters'      => [ $base . "i\u{0308}ma\u{0301}ge\u{0302}.jpg", $base . "i\u{0308}ma\u{0301}ge\u{0302}.jpg" ],
			'plain'                   => [ $base . 'plain-name.jpg', $base . 'plain-name.jpg' ],
			'already encoded'         => [ $base . 'Sample%E2%84%A2.jpg', $base . 'Sample%E2%84%A2.jpg' ],
			'query and fragment kept' => [ $base . 'a™.jpg?v=™ x#f™', $base . 'a%E2%84%A2.jpg?v=™ x#f™' ],
			'host and port kept'      => [ 'https://bücher.test:8080/a™.jpg', 'https://bücher.test:8080/a%E2%84%A2.jpg' ],
			'no path'                 => [ 'https://shop.test', 'https://shop.test' ],
			'relative'                => [ '/uploads/a™.jpg', '/uploads/a™.jpg' ],
			'trailing whitespace'     => [ $base . 'a™.jpg ', $base . 'a™.jpg ' ],
			'invalid UTF-8'           => [ $base . "bad\xC3.jpg", $base . "bad\xC3.jpg" ],
			'missing attachment'      => [ false, false ],
		];
	}

	/**
	 * Ties the encoder to the validator: if either one's path rule changes, encoded URLs must still pass.
	 *
	 * @dataProvider provide_image_urls_the_validator_rejects
	 *
	 * @param string $url Image URL that fails validation as given.
	 */
	public function test_encoded_url_passes_image_url_validation( string $url ) {
		$validator  = Validation::createValidator();
		$constraint = new ImageUrlConstraint();

		$this->assertCount( 1, $validator->validate( $url, $constraint ) );
		$this->assertCount( 0, $validator->validate( ImageUtility::encode_image_url( $url ), $constraint ) );
		$this->assertSame( rawurldecode( $url ), rawurldecode( ImageUtility::encode_image_url( $url ) ) );
	}

	public function provide_image_urls_the_validator_rejects(): array {
		$base = 'https://shop.test/wp-content/uploads/2026/12/';

		return [
			'trademark'              => [ $base . 'Sample™-Product.jpg' ],
			'curly apostrophe'       => [ $base . 'Peak’s.png' ],
			'multiplication sign'    => [ $base . '600-×-300.png' ],
			'euro'                   => [ $base . 'æą€.jpg' ],
			'en dash'                => [ $base . 'Pads-–-100-sheet-pad.jpg' ],
			'space'                  => [ $base . 'two words.jpg' ],
			'stray percent'          => [ $base . '50%-off.png' ],
			'emoji'                  => [ $base . 'gift-🎁.jpg' ],
			'combining mark, no NFC' => [ $base . "x\u{0301}™.jpg" ],
			'NFC-decomposing letter' => [ $base . "\u{0958}-™.jpg" ],
			'Hebrew presentation'    => [ $base . "\u{FB2A}.jpg" ],
		];
	}
}
