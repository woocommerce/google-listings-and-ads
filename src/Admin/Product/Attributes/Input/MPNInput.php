<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Admin\Product\Attributes\Input;

use Automattic\WooCommerce\GoogleListingsAndAds\Admin\Input\Text;
use Automattic\WooCommerce\GoogleListingsAndAds\HelperTraits\MPNMigrationUtilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class MPN
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes
 *
 * @since 1.5.0
 */
class MPNInput extends Text {

	use MPNMigrationUtilities;

	/**
	 * MPNInput constructor.
	 */
	public function __construct() {
		parent::__construct();

		$this->set_label( __( 'Manufacturer Part Number (MPN)', 'google-listings-and-ads' ) );
		$this->set_description( __( 'This code uniquely identifies the product to its manufacturer.', 'google-listings-and-ads' ) );
		$this->set_field_visibility();
	}

	/**
	 * Controls the input's visibility based on whether WooCommerce has a core MPN field
	 * and the WooCommerce version at the time Google for WooCommerce was installed.
	 *
	 * @since 3.14.0
	 * @return void
	 */
	public function set_field_visibility(): void {
		if ( $this->is_mpn_available_in_core() ) {
			// Hide the MPN field from the G4W tab for stores that never needed it. Otherwise, set as readonly.
			if ( $this->should_hide_mpn() ) {
				$this->set_hidden( true );
			} else {
				$this->set_readonly( true );
				$this->set_description( __( 'WooCommerce now has its own MPN field, so this one can\'t be edited. Enter the MPN in the product\'s inventory settings. Google for WooCommerce sends that value first.', 'google-listings-and-ads' ) );
			}
		}
	}
}
