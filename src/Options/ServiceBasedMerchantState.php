<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Options;

use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;

defined( 'ABSPATH' ) || exit;

/**
 * Class ServiceBasedMerchantState
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Options
 */
class ServiceBasedMerchantState implements Service, OptionsAwareInterface {

	use OptionsAwareTrait;

	/**
	 * Batch size for product queries.
	 *
	 * @var int
	 */
	private const BATCH_SIZE = 100;

	/**
	 * Check if the store is service-based.
	 *
	 * If the option has not been calculated yet, it will be calculated automatically
	 * based on whether the store has physical products.
	 *
	 * @return bool True if service-based, false otherwise.
	 */
	public function is_service_based_merchant(): bool {
		if ( $this->has_confirmed_supported_products() ) {
			return false;
		}

		$option_value = $this->options->get( OptionsInterface::IS_SERVICE_BASED_MERCHANT );

		// If option is null, calculate it now.
		if ( null === $option_value ) {
			$service_based = ! $this->has_physical_products() ? 'yes' : 'no';
			$this->options->update( OptionsInterface::IS_SERVICE_BASED_MERCHANT, $service_based );
			return 'yes' === $service_based;
		}

		return 'yes' === $option_value;
	}

	/**
	 * Check whether the merchant has confirmed that they sell products supported by Google.
	 *
	 * @return bool True when the merchant has confirmed supported products.
	 */
	public function has_confirmed_supported_products(): bool {
		return 'yes' === $this->options->get( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED );
	}

	/**
	 * Record that the merchant has confirmed that they sell products supported by Google.
	 *
	 * @return bool True when the confirmation was already present or was saved successfully.
	 */
	public function confirm_supported_products(): bool {
		if ( $this->has_confirmed_supported_products() ) {
			return true;
		}

		return $this->options->update( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED, 'yes' );
	}

	/**
	 * Clear the merchant's supported-products confirmation.
	 *
	 * Also clears the catalog-derived status cache so the next status check
	 * recalculates it from the current catalog.
	 *
	 * @return void
	 */
	public function reset_supported_products_confirmation(): void {
		$this->options->delete( OptionsInterface::SUPPORTED_PRODUCTS_CONFIRMED );
		$this->reset_service_based_merchant_status();
	}

	/**
	 * Check if the store has at least one physical product that requires shipping.
	 *
	 * A batch that contains no product the scan has not seen before means another extension
	 * is overriding the pagination or ordering arguments of the query, so the catalog cannot be
	 * scanned completely. The loop stops instead of running forever, and the store is treated as
	 * having physical products, because an incomplete scan must not classify the store as
	 * service-based.
	 *
	 * @return bool True if at least one physical product requiring shipping is found, or if the
	 *              catalog could not be scanned completely. False otherwise.
	 */
	public function has_physical_products(): bool {
		$offset   = 0;
		$seen_ids = [];

		do {
			$products = wc_get_products(
				[
					'limit'  => self::BATCH_SIZE,
					'offset' => $offset,
					'status' => 'publish',
				]
			);

			$has_new_products = false;

			foreach ( $products as $product ) {
				$product_id = $product->get_id();

				if ( isset( $seen_ids[ $product_id ] ) ) {
					continue;
				}

				$seen_ids[ $product_id ] = true;
				$has_new_products        = true;

				if ( $product->needs_shipping() ) {
					return true;
				}
			}

			$products_count = count( $products );

			if ( $products_count > 0 && ! $has_new_products ) {
				// The scan cannot complete, so do not conclude that the store is service-based.
				return true;
			}

			$offset += self::BATCH_SIZE;
		} while ( self::BATCH_SIZE === $products_count );

		return false;
	}

	/**
	 * Reset the service-based merchant status by clearing the option.
	 *
	 * This forces a recalculation on the next call to is_service_based_merchant().
	 *
	 * @return void
	 */
	public function reset_service_based_merchant_status(): void {
		$this->options->delete( OptionsInterface::IS_SERVICE_BASED_MERCHANT );
	}
}
