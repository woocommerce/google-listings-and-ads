## Shipping extensions

When a merchant chooses to sync the shipping settings of their store automatically, Google for WooCommerce reads the WooCommerce shipping zones and sends their rates to Google Merchant Center. It reads the rates of the flat rate and free shipping methods by itself. The rates of any other shipping method are unknown to it, until the extension that adds the method provides them.

An extension needs to do three things:

1. [Provide the rates](#1-provide-the-rates) of its shipping methods.
2. [Label the products](#2-label-the-products), only when the rates depend on the product or its package.
3. [Report a change](#3-report-a-change) of the rates, so they are synced again.

Add the hooks no later than the `init` action. They also run in background jobs, where there is no cart, customer or session.

### 1. Provide the rates

Use the `woocommerce_gla_handle_shipping_method_to_rates` filter. It runs for each enabled shipping method that Google for WooCommerce doesn't support by itself, once per shipping zone.

| Parameter | Type                     | Description                                                           |
| --------- | ------------------------ | --------------------------------------------------------------------- |
| `$rates`  | `ShippingRate[]`         | The rates for this method. Empty, unless another callback added some. |
| `$method` | `WC_Shipping_Method`     | The shipping method, with its instance ID and settings.               |
| `$zone`   | `WC_Shipping_Zone\|null` | The shipping zone of the method.                                      |

Return an array of `Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate` objects. The amount is in the currency of the store. A rate applies to the whole shipping zone and to all products, unless you limit it:

-   `set_applicable_countries( [ 'NL', 'BE' ] )` limits the rate to some countries of the zone. It can't add countries that the zone doesn't cover.
-   `set_applicable_classes( [ 'acme-box-s' ] )` limits the rate to the products with this [shipping label](https://support.google.com/merchants/answer/6324504). Add one label to a rate, and create a rate for each label.
-   `set_min_order_amount( 50 )` limits a rate of `0` to orders from this amount, for free shipping above a threshold. The zone also needs a rate without a label, for the smaller orders.

An empty array removes a limit, so leave out the rate when it applies to none of the countries or labels.

A rate without a label applies to all products that have no rate for their own label. Without such a rate, those products have no shipping cost from this method.

When a shipping zone has more than one rate for the same country and label, the highest one is synced.

Read the rates from your own settings or a cache. Don't request them from a carrier in the callback, because the filter also runs when the settings of Google for WooCommerce are loaded. When you can't determine the current rates, return the last known ones: with an empty array, the next sync sends no rates for this method.

If your callback throws an exception, no shipping settings are synced at all. Google keeps the rates of the last sync, and the merchant sees that the sync failed.

Older versions of Google for WooCommerce have the filter, but not the `$zone` parameter and the `set_applicable_countries()` method. If your extension supports those versions, check for them with `method_exists( ShippingRate::class, 'set_applicable_countries' )`.

### 2. Label the products

Google finds the rate for a product by its shipping label, and a product has one label. By default, this is the slug of its WooCommerce shipping class. If your rates depend on the shipping class, use that slug in `set_applicable_classes()` and skip this step.

If they depend on something else, such as the package that a product fits in, set the label with the `woocommerce_gla_product_attribute_values` filter. The label must be a string that is identical to the one of the rate. Start the label with the name of your extension, so it can't be the same as a shipping class.

Your label replaces the slug of the shipping class, so a flat rate for that class no longer applies to the product. Only set it for the products that your rates need it for.

The label is sent with the product. When the label of a product changes, it reaches Google the next time that the product is synced, for example after it is saved.

### 3. Report a change

Fire the `woocommerce_gla_shipping_rates_changed` action after all new rates are saved:

```php
do_action( 'woocommerce_gla_shipping_rates_changed' );
```

It schedules a sync of the shipping settings in the background. It does nothing when the merchant hasn't connected Google Merchant Center or doesn't sync the shipping settings automatically, so you don't need to check that. You can fire it more than once: no second sync is scheduled while one is waiting or running. A change that is saved while a sync is running can be too late for that sync, and then reaches Google with the next one.

Also fire it when your extension is activated and deactivated. Google otherwise keeps the rates of the last sync until something else starts a new one.

Google for WooCommerce already detects changes to the shipping zones, and when a shipping method is added, removed, enabled or disabled.

### Example

This extension has a price for each country and box. It puts products that are heavier than 10 in the large box.

```php
use Automattic\WooCommerce\GoogleListingsAndAds\Shipping\ShippingRate;

// 1. Provide the rates. The option contains, for example, [ 'NL' => [ 'acme-box-s' => 4.95, 'acme-box-l' => 9.95 ] ].
add_filter(
	'woocommerce_gla_handle_shipping_method_to_rates',
	function ( $rates, $method ) {
		if ( 'acme_parcel' !== $method->id ) {
			return $rates;
		}

		foreach ( get_option( 'acme_parcel_rates', [] ) as $country => $box_rates ) {
			foreach ( $box_rates as $label => $cost ) {
				// An empty or invalid cost would become a rate of 0, which is free shipping.
				if ( ! is_numeric( $cost ) ) {
					continue;
				}

				$rate = new ShippingRate( (float) $cost );
				$rate->set_applicable_countries( [ $country ] );
				$rate->set_applicable_classes( [ $label ] );
				$rates[] = $rate;
			}
		}

		return $rates;
	},
	10,
	2
);

// 2. Label the products.
add_filter(
	'woocommerce_gla_product_attribute_values',
	function ( $attributes, $product ) {
		$attributes['shippingLabel'] = (float) $product->get_weight() > 10 ? 'acme-box-l' : 'acme-box-s';

		return $attributes;
	},
	10,
	2
);

// 3. Report a change. WordPress fires the first action when the option is saved for the first time.
$report_change = function () {
	do_action( 'woocommerce_gla_shipping_rates_changed' );
};
add_action( 'add_option_acme_parcel_rates', $report_change );
add_action( 'update_option_acme_parcel_rates', $report_change );
```

### Rates that can't be synced

Google calculates the shipping cost for one product at a time. Rules that depend on the whole cart, such as a price for a combination of packages, can't be synced.

Return no rate for a rule that you can't express. Don't return a rate of `0`, because Google shows that as free shipping.

A warning at **Marketing > Google > Product Feed** lists the enabled third-party shipping methods without any rate for the countries that use their zone and that the merchant sells to on Google. It doesn't list pickup methods, which are recognized by their support for the `local-pickup` feature. The warning disappears after the next refresh of the issues, once a method has a rate for one of those countries. The issues table hides warnings while the account has an error. If you can only provide some of the rates of a method, no warning is added. You can add your own with the `woocommerce_gla_custom_merchant_issues` filter.

The warning tells the merchant to first choose to enter the shipping rates manually in the settings, and then add all their rates in Google Merchant Center. The order matters: while the shipping settings are synced automatically, each sync replaces all shipping settings in Google Merchant Center.

Values that aren't a `ShippingRate`, and negative rates, are ignored. They are logged at **WooCommerce > Status > Logs**, with the source `google-for-woocommerce`.
