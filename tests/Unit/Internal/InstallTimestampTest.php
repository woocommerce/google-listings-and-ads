<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Internal;

use Automattic\WooCommerce\GoogleListingsAndAds\Internal\InstallTimestamp;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\ContainerAwareUnitTest;

/**
 * Class InstallTimestampTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Internal
 */
class InstallTimestampTest extends ContainerAwareUnitTest {

	/** @var OptionsInterface $options */
	protected $options;

	/** @var InstallTimestamp $install_timestamp */
	protected $install_timestamp;

	public function setUp(): void {
		parent::setUp();

		$this->options = $this->container->get( OptionsInterface::class );
		$this->options->delete( OptionsInterface::INSTALL_TIMESTAMP );
		$this->options->delete( OptionsInterface::INSTALL_VERSION );
		$this->options->delete( OptionsInterface::INSTALL_WC_VERSION );

		$this->install_timestamp = new InstallTimestamp();
		$this->install_timestamp->set_options_object( $this->options );
	}

	public function tearDown(): void {
		// Clear the cached values, so the stored ones come back with the database rollback.
		$this->options->delete( OptionsInterface::INSTALL_TIMESTAMP );
		$this->options->delete( OptionsInterface::INSTALL_VERSION );
		$this->options->delete( OptionsInterface::INSTALL_WC_VERSION );
		parent::tearDown();
	}

	public function test_first_install_records_the_woocommerce_version() {
		$this->install_timestamp->first_install();

		$this->assertSame( WC_VERSION, $this->options->get_fresh( OptionsInterface::INSTALL_WC_VERSION ) );
		$this->assertSame( WC_GLA_VERSION, $this->options->get_fresh( OptionsInterface::INSTALL_VERSION ) );
	}

	public function test_first_install_keeps_a_stored_woocommerce_version() {
		$this->options->update( OptionsInterface::INSTALL_WC_VERSION, '11.3.1' );

		$this->install_timestamp->first_install();

		$this->assertSame( '11.3.1', $this->options->get_fresh( OptionsInterface::INSTALL_WC_VERSION ) );
	}
}
