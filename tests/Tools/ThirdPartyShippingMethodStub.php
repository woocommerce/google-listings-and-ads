<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools;

use WC_Shipping_Method;

/**
 * Class ThirdPartyShippingMethodStub
 *
 * A shipping method as a shipping extension could add it. Like many of them, it keeps its rates outside of the options
 * of the shipping method.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools
 */
class ThirdPartyShippingMethodStub extends WC_Shipping_Method {

	public const METHOD_ID    = 'gla_test_parcel';
	public const RATES_OPTION = 'gla_test_parcel_rates';

	/**
	 * ThirdPartyShippingMethodStub constructor.
	 *
	 * @param int $instance_id
	 */
	public function __construct( $instance_id = 0 ) {
		parent::__construct( $instance_id );

		$this->id           = self::METHOD_ID;
		$this->method_title = 'Test parcel';
		$this->title        = 'Test parcel';
		$this->supports     = [ 'shipping-zones', 'instance-settings' ];
	}
}
