<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\DependencyManagement;

use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Activateable;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Deactivateable;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Registerable;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\DependencyManagement\AbstractServiceProvider;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\DeprecatedFilters;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\ContainerAwareUnitTest;

defined( 'ABSPATH' ) || exit;

/**
 * Check the startup collection against the original service list.
 */
class BootstrapServicesTest extends ContainerAwareUnitTest {

	public function test_bootstrap_keeps_lifecycle_services_and_constructor_filters_in_order(): void {
		$bootstrap = $this->container->get( AbstractServiceProvider::BOOTSTRAP_TAG );
		$services  = $this->container->get( Service::class );
		$expected  = array_filter(
			$services,
			static function ( $service ): bool {
				return $service instanceof Registerable ||
					$service instanceof Activateable ||
					$service instanceof Deactivateable ||
					$service instanceof MerchantCenterService ||
					$service instanceof DeprecatedFilters;
			}
		);

		$this->assertLessThan( count( $services ), count( $bootstrap ) );
		$this->assertSame( array_values( $expected ), array_values( $bootstrap ) );
	}
}
