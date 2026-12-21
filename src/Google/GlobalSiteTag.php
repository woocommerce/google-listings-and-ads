<?php
declare( strict_types=1 );

/**
 * Global Site Tag functionality - add main script and track conversions.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds
 */

namespace Automattic\WooCommerce\GoogleListingsAndAds\Google;

use Automattic\WooCommerce\GoogleListingsAndAds\API\TagManager\Connection as TagManagerConnection;
use Automattic\WooCommerce\GoogleListingsAndAds\Assets\AssetsHandlerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Assets\ScriptWithBuiltDependenciesAsset;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Conditional;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Registerable;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\GoogleGtagJs;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Value\BuiltScriptDependencyArray;
use WC_Product;
use WC_Countries;

defined( 'ABSPATH' ) || exit;

/**
 * Main class for Global Site Tag.
 */
class GlobalSiteTag implements Service, Registerable, Conditional, OptionsAwareInterface {

	use OptionsAwareTrait;
	use PluginHelper;

	/** @var string Developer ID */
	protected const DEVELOPER_ID = 'dOGY3NW';

	/** @var string Meta key used to mark orders as converted */
	protected const ORDER_CONVERSION_META_KEY = '_gla_tracked';

	/** @var string Google Analytics for WooCommerce script handle */
	private const WCGA_SCRIPT_HANDLE = 'woocommerce-google-analytics-integration';

	/** @var string Site Kit by Google gtag.js script handle */
	private const SITE_KIT_GTAG_HANDLE = 'google_gtagjs';

	/**
	 * @var AssetsHandlerInterface
	 */
	protected $assets_handler;

	/**
	 * @var GoogleGtagJs
	 */
	protected $gtag_js;

	/**
	 * @var ProductHelper
	 */
	protected $product_helper;

	/**
	 * @var WC
	 */
	protected $wc;

	/**
	 * @var WP
	 */
	protected $wp;

	/**
	 * @var TagManagerConnection
	 */
	protected $tag_manager_connection;

	/**
	 * Additional product data used for tracking add_to_cart events.
	 *
	 * @var array
	 */
	protected $products = [];

	/** @var bool Whether registered tracking is waiting for its Ads configuration. */
	private $defer_events = false;

	/** @var callable[] Events waiting for the Ads configuration, keyed by order ID for purchases. */
	private $pending_events = [];

	/** @var bool|null Whether Ads configuration was attached to Woo Analytics; null before activation. */
	private $use_wcga_handle = null;

	/**
	 * Whether this request printed GLA's own consent default or gtag.js snippet.
	 * Set in activate_consent_defaults() and where display_global_site_tag() is called,
	 * so an override that skips the parent keeps the consent bridge.
	 *
	 * @var bool
	 */
	private $printed_global_site_tag = false;

	/**
	 * Global Site Tag constructor.
	 *
	 * @param AssetsHandlerInterface $assets_handler
	 * @param GoogleGtagJs           $gtag_js
	 * @param ProductHelper          $product_helper
	 * @param WC                     $wc
	 * @param WP                     $wp
	 * @param TagManagerConnection   $tag_manager_connection
	 */
	public function __construct(
		AssetsHandlerInterface $assets_handler,
		GoogleGtagJs $gtag_js,
		ProductHelper $product_helper,
		WC $wc,
		WP $wp,
		TagManagerConnection $tag_manager_connection
	) {
		$this->assets_handler         = $assets_handler;
		$this->gtag_js                = $gtag_js;
		$this->product_helper         = $product_helper;
		$this->wc                     = $wc;
		$this->wp                     = $wp;
		$this->tag_manager_connection = $tag_manager_connection;
	}

	/**
	 * Register the service.
	 */
	public function register(): void {
		$is_native_ads_tag_enabled = $this->is_native_ads_tag_enabled();

		// Ads gtag.js snippets need conversion_action; the GTM dataLayer pushes need a connected
		// Tag Manager container instead — either on its own is reason enough to hook in, since the
		// two are otherwise independent of each other.
		if ( ! $is_native_ads_tag_enabled && ! $this->is_tag_manager_connected() ) {
			return;
		}

		$this->defer_events = true;

		// See activate_consent_defaults()'s own docblock for why this runs at priority 999998.
		// The Tag-Manager-only path (no native Ads tag) has no later wp_head step, so this is
		// also where its buffered events get flushed.
		add_action(
			'wp_head',
			function () use ( $is_native_ads_tag_enabled ) {
				$this->activate_consent_defaults();

				if ( ! $is_native_ads_tag_enabled ) {
					$this->flush_pending_events();
				}
			},
			999998
		);

		$conversion_action    = $this->options->get( OptionsInterface::ADS_CONVERSION_ACTION );
		$ads_conversion_id    = $is_native_ads_tag_enabled ? $conversion_action['conversion_id'] : '';
		$ads_conversion_label = $is_native_ads_tag_enabled ? $conversion_action['conversion_label'] : '';

		if ( $is_native_ads_tag_enabled ) {
			add_action(
				'wp_head',
				function () use ( $ads_conversion_id ) {
					$this->activate_global_site_tag( $ads_conversion_id );
					$this->flush_pending_events();
				},
				999999
			);

			add_action(
				'wp_body_open',
				function () {
					$this->display_page_view_event_snippet();
				}
			);
		}

		add_action(
			'wp_footer',
			function () use ( $ads_conversion_id ) {
				if ( $this->defer_events && $this->pending_events ) {
					// A custom template may omit wp_head, including Woo Analytics' framework output.
					$this->printed_global_site_tag = true;
					$this->display_global_site_tag( $ads_conversion_id );
					$this->use_wcga_handle = false;
					$this->flush_pending_events();
				}
			}
		);

		add_action(
			'woocommerce_before_thankyou',
			function ( $order_id ) use ( $ads_conversion_id, $ads_conversion_label ) {
				// Themes and other plugins can fire this hook with a string order ID.
				$order_id = is_numeric( $order_id ) ? (int) $order_id : 0;
				if ( $order_id <= 0 ) {
					return;
				}

				$this->maybe_display_purchase_event_snippet( $ads_conversion_id, $ads_conversion_label, $order_id );
			},
		);

		add_action(
			'woocommerce_after_single_product',
			function () use ( $is_native_ads_tag_enabled ) {
				$this->display_view_item_event_snippet( $is_native_ads_tag_enabled );
			}
		);

		$this->product_data_hooks();
		$this->register_assets( $is_native_ads_tag_enabled );
	}

	/**
	 * Whether a Google Ads conversion action is configured and should fire — false when the
	 * connected Tag Manager container's own snippet already tracks the same conversion.
	 *
	 * @return bool
	 */
	private function is_native_ads_tag_enabled(): bool {
		$conversion_action = $this->options->get( OptionsInterface::ADS_CONVERSION_ACTION );

		return self::should_fire_native_ads_tag(
			$conversion_action['conversion_id'] ?? null,
			$conversion_action['conversion_label'] ?? null,
			$this->is_tag_manager_connected() && $this->tag_manager_connection->has_ads_conversion_conflict()
		);
	}

	/**
	 * Whether a configured native Ads conversion tag should fire. The single source of truth for
	 * this, shared with {@see \Automattic\WooCommerce\GoogleListingsAndAds\Ads\AccountService},
	 * so the Ads connection card's indicator never disagrees with what actually fires.
	 *
	 * @param string|null $conversion_id The stored `ADS_CONVERSION_ACTION` option's conversion ID.
	 * @param string|null $conversion_label The stored `ADS_CONVERSION_ACTION` option's conversion label.
	 * @param bool        $container_tracks_same_conversion Whether the connected Tag Manager container's own snippet is
	 *   live on the storefront and already tracks the same conversion.
	 *
	 * @return bool
	 */
	public static function should_fire_native_ads_tag( ?string $conversion_id, ?string $conversion_label, bool $container_tracks_same_conversion ): bool {
		if ( empty( $conversion_id ) || empty( $conversion_label ) ) {
			return false;
		}

		/**
		 * Filters whether the Google Ads tag and event snippets are disabled. Doesn't affect a
		 * connected Tag Manager container's own shim, consent state, or ecommerce events.
		 *
		 * This is read once per request, early (from `register()`, on `plugins_loaded`), and that
		 * one decision is reused everywhere else the request needs it. Add this filter from a
		 * plugin or mu-plugin so it's in place by then — a callback added later (e.g. from a theme
		 * hook, or one that depends on conditional tags not yet available at `plugins_loaded`) won't
		 * affect this request.
		 *
		 * @param bool $disable True to disable the Google Ads tag and event snippets. Default false.
		 */
		if ( apply_filters( 'woocommerce_gla_disable_gtag_tracking', false ) ) {
			return false;
		}

		return ! $container_tracks_same_conversion;
	}

	/**
	 * Attach filters to add product data required for tracking events.
	 */
	protected function product_data_hooks() {
		// Add product data for any add_to_cart link.
		add_filter(
			'woocommerce_loop_add_to_cart_link',
			function ( $link, $product ) {
				$this->add_product_data( $product );
				return $link;
			},
			10,
			2
		);

		// A variation has no categories of its own — carry the parent's, so add_to_cart reports
		// the same value view_item does.
		add_filter(
			'woocommerce_available_variation',
			function ( $data, $instance, $variation ) {
				$data['display_name'] = self::to_plain_text( $variation->get_name() );
				$data['category']     = $this->get_item_category( $instance );
				return $data;
			},
			10,
			3
		);
	}

	/**
	 * Register and enqueue assets for gtag events in blocks.
	 *
	 * @param bool $is_native_ads_tag_enabled The value register() already computed, so this request
	 *             uses one consistent decision instead of re-reading a filter that may have since
	 *             changed (e.g. a theme adding it conditionally after plugins_loaded).
	 */
	protected function register_assets( bool $is_native_ads_tag_enabled ) {
		$gtag_events = new ScriptWithBuiltDependenciesAsset(
			'gla-gtag-events',
			'js/build/gtag-events',
			"{$this->get_root_dir()}/js/build/gtag-events.asset.php",
			new BuiltScriptDependencyArray(
				[
					'dependencies' => [],
					'version'      => $this->get_version(),
				]
			),
			function () {
				return is_page() || is_woocommerce() || is_cart();
			}
		);

		$this->assets_handler->register( $gtag_events );

		$wp_consent_api = new ScriptWithBuiltDependenciesAsset(
			'gla-wp-consent-api',
			'js/build/wp-consent-api',
			"{$this->get_root_dir()}/js/build/wp-consent-api.asset.php",
			new BuiltScriptDependencyArray(
				[
					'dependencies' => [ 'wp-consent-api' ],
					'version'      => $this->get_version(),
				]
			)
		);

		$this->assets_handler->register( $wp_consent_api );

		add_action(
			'wp_footer',
			function () use ( $gtag_events, $wp_consent_api, $is_native_ads_tag_enabled ) {
				$gtag_events->add_localization(
					'glaGtagData',
					[
						'currency_minor_unit'       => wc_get_price_decimals(),
						'currency_code'             => get_woocommerce_currency(),
						'products'                  => $this->products,
						'developer_id'              => self::DEVELOPER_ID,
						'tag_manager_connected'     => $this->is_tag_manager_connected(),
						'ads_conversion_configured' => $is_native_ads_tag_enabled,
					]
				);

				$this->register_js_for_fast_refresh_dev();
				$this->assets_handler->enqueue( $gtag_events );

				// Woo Analytics may be active without printing its tag, so follow GLA's own output:
				// this bridge is the only GLA script that lifts the consent default it prints,
				// with or without GLA's own Google Ads tag.
				if ( $this->printed_global_site_tag && function_exists( 'wp_has_consent' ) ) {
					$this->assets_handler->enqueue( $wp_consent_api );
				}
			}
		);
	}

	/**
	 * Activate the Global Site Tag framework:
	 * - Include the Google Ads conversion ID in WooCommerce Google Analytics for WooCommerce output, if available, or
	 * - Configure Google Ads on the gtag.js library Site Kit by Google already printed, if available, or
	 * - Insert GST code
	 *
	 * @param string $ads_conversion_id Google Ads account conversion ID.
	 */
	public function activate_global_site_tag( string $ads_conversion_id ) {
		$this->use_wcga_handle = false;
		if ( $this->gtag_js->is_adding_framework() ) {
			if ( $this->gtag_js->ga4w_v2 ) {
				$inline_script  = $this->get_gtag_config( $ads_conversion_id );
				$inline_script .= "\n" . $this->get_enhanced_conversion_tag();

				if ( $this->wp->wp_script_is( self::WCGA_SCRIPT_HANDLE, 'enqueued' ) ) {
					$inline_script .= "\n" . $this->get_gtag_fallback_script( $ads_conversion_id );

					if ( $this->wp->wp_script_is( self::WCGA_SCRIPT_HANDLE, 'done' ) ) {
						$this->wp->wp_print_inline_script_tag( $inline_script );
						return;
					}

					if ( $this->wp->wp_add_inline_script( self::WCGA_SCRIPT_HANDLE, $inline_script ) ) {
						$this->use_wcga_handle = true;
						return;
					}
				}
			} else {
				// Legacy code to support Google Analytics for WooCommerce version < 2.0.0.
				add_filter(
					'woocommerce_gtag_snippet',
					function ( $gtag_snippet ) use ( $ads_conversion_id ) {
						return preg_replace(
							'~(\s)</script>~',
							"\tgtag('config', '" . $ads_conversion_id . "', { 'groups': 'GLA', 'send_page_view': false });\n$1</script>",
							$gtag_snippet
						);
					}
				);
				return;
			}
		}

		$this->printed_global_site_tag = true;

		if ( $this->should_reuse_site_kit_gtag() ) {
			$this->display_site_kit_gtag_config( $ads_conversion_id );
			return;
		}

		$this->display_global_site_tag( $ads_conversion_id );
	}

	/**
	 * Whether to configure Google Ads on the gtag.js library Site Kit by Google already printed on this page,
	 * instead of loading a second copy of the library.
	 *
	 * @return bool
	 */
	private function should_reuse_site_kit_gtag(): bool {
		if ( ! $this->wp->wp_script_is( self::SITE_KIT_GTAG_HANDLE, 'done' ) ) {
			return false;
		}

		/**
		 * Filters whether Google for WooCommerce reuses the gtag.js library already loaded by Site Kit by Google.
		 *
		 * Return false to load a separate copy of gtag.js for Google Ads.
		 *
		 * @since 3.13.0
		 *
		 * @param bool $reuse Whether to reuse Site Kit's gtag.js. Default true.
		 */
		return true === apply_filters( 'woocommerce_gla_reuse_site_kit_gtag', true );
	}

	/**
	 * Print the Google Ads configuration for the gtag.js library Site Kit by Google already loaded.
	 * Matches display_global_site_tag(), without loading the library or repeating Site Kit's gtag('js') call.
	 * The `gtag()` shim and consent defaults come from activate_consent_defaults(), as on that path.
	 *
	 * @param string $ads_conversion_id Google Ads account conversion ID.
	 */
	private function display_site_kit_gtag_config( string $ads_conversion_id ): void {
		$inline_script = implode(
			"\n",
			array_filter(
				[
					sprintf( "gtag('set', 'developer_id.%s', true);", esc_js( self::DEVELOPER_ID ) ),
					$this->get_gtag_config( $ads_conversion_id ),
					$this->get_enhanced_conversion_tag(),
				]
			)
		);

		$this->wp->wp_print_inline_script_tag( $inline_script );
	}

	/**
	 * Publish the shared `window.dataLayer`/`gtag()` shim and default consent state, ahead of
	 * anything that reads either. Tag Manager's own container snippet (`TagManagerSiteTag`,
	 * a separate service) and, when configured, the Ads conversion tag both depend on this
	 * having already run.
	 */
	protected function activate_consent_defaults(): void {
		if ( $this->is_google_analytics_printing_google_tag() ) {
			return;
		}

		// The WP Consent API bridge lifts this default, so it must follow it.
		$this->printed_global_site_tag = true;

		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript
		?>

		<script>
			window.dataLayer = window.dataLayer || [];
			function gtag() { dataLayer.push(arguments); }
			<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo $this->get_consent_mode_config();
			?>
		</script>

		<?php
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript
	}

	/**
	 * Whether Google Analytics for WooCommerce prints the Google tag and shim itself, and
	 * `activate_global_site_tag()` hands the Ads config over to it. That's the case for
	 * version 2.0 and later with its script enqueued, and for any version before 2.0.
	 * When its script isn't on the page, this plugin prints the shim and consent default.
	 *
	 * @return bool
	 */
	private function is_google_analytics_printing_google_tag(): bool {
		if ( ! $this->gtag_js->is_adding_framework() ) {
			return false;
		}

		return ! $this->gtag_js->ga4w_v2 || $this->wp->wp_script_is( self::WCGA_SCRIPT_HANDLE, 'enqueued' );
	}

	/**
	 * Display the JavaScript code to load the Global Site Tag framework. The `window.dataLayer`/
	 * `gtag()` shim and consent defaults are already published by `activate_consent_defaults()`
	 * by the time this runs — this only adds the Ads-specific config on top of it.
	 *
	 * @param string $ads_conversion_id Google Ads account conversion ID.
	 */
	protected function display_global_site_tag( string $ads_conversion_id ) {
		// phpcs:disable WordPress.WP.EnqueuedResources.NonEnqueuedScript
		?>

		<!-- Global site tag (gtag.js) - Google Ads: <?php echo esc_js( $ads_conversion_id ); ?> - Google for WooCommerce -->
		<script async src="https://www.googletagmanager.com/gtag/js?id=<?php echo esc_js( $ads_conversion_id ); ?>"></script>
		<script>
			gtag('js', new Date());
			gtag('set', 'developer_id.<?php echo esc_js( self::DEVELOPER_ID ); ?>', true);
			<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo $this->get_gtag_config( $ads_conversion_id );

				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo $this->get_enhanced_conversion_tag();
			?>
		</script>

		<?php
		// phpcs:enable WordPress.WP.EnqueuedResources.NonEnqueuedScript
	}

	/**
	 * Get the ads conversion configuration for the Global Site Tag
	 *
	 * @param string $ads_conversion_id Google Ads account conversion ID.
	 */
	protected function get_gtag_config( string $ads_conversion_id ) {
		return sprintf(
			'gtag("config", "%1$s", { "groups": "GLA", "send_page_view": false });',
			esc_js( $ads_conversion_id )
		);
	}

	/**
	 * Get the script that loads gtag.js for Google Ads when the gtag.js of Google Analytics for
	 * WooCommerce did not start.
	 *
	 * That plugin loads gtag.js with its own Measurement ID. When the request fails (Google answers
	 * 404 for some IDs), no library runs, so the Google Ads configuration and events stay in
	 * `dataLayer` and are never sent. A library that loads later reads `dataLayer` from the start,
	 * so the consent defaults queued there still apply.
	 *
	 * Any Google tag library on the page sends the queued events, a Tag Manager container too, so
	 * the script checks `window.google_tag_manager` and not the Google Ads ID in it. It also does
	 * nothing unless the browser really requested a gtag.js script on this page: a consent or
	 * optimization plugin holds that script back by changing its `type` or `src`, and this must not
	 * load the library behind it.
	 *
	 * @since x.x.x
	 *
	 * @param string $ads_conversion_id Google Ads account conversion ID.
	 *
	 * @return string The script, or an empty string when the fallback is disabled.
	 */
	private function get_gtag_fallback_script( string $ads_conversion_id ): string {
		/**
		 * Filters whether Google for WooCommerce loads gtag.js for Google Ads itself when the
		 * gtag.js of Google Analytics for WooCommerce fails to load.
		 *
		 * Return false to rely only on the gtag.js of Google Analytics for WooCommerce.
		 *
		 * @since x.x.x
		 *
		 * @param bool $enabled Whether the fallback is enabled. Default true.
		 */
		if ( true !== apply_filters( 'woocommerce_gla_gtag_fallback_enabled', true ) ) {
			return '';
		}

		return sprintf(
			'/* Google for WooCommerce: load gtag.js for Google Ads when the gtag.js on this page failed to load. */
window.addEventListener( "load", function () {
	if ( window.google_tag_manager ) {
		return;
	}
	var runnableTypes = [ "", "text/javascript", "application/javascript", "module" ];
	for ( var i = 0; i < document.scripts.length; i++ ) {
		var loader = document.scripts[ i ];
		if ( 0 === loader.src.indexOf( "https://www.googletagmanager.com/gtag/js" ) && -1 !== runnableTypes.indexOf( loader.type.toLowerCase() ) ) {
			var script = document.createElement( "script" );
			script.async = true;
			script.src = "https://www.googletagmanager.com/gtag/js?id=%s";
			document.head.appendChild( script );
			return;
		}
	}
} );',
			esc_js( rawurlencode( $ads_conversion_id ) )
		);
	}

	/**
	 * Get the default consent mode configuration.
	 */
	protected function get_consent_mode_config() {
		return ConsentModeSnippet::get_config();
	}

	/**
	 * Attach inline JavaScript to the Google Analytics for WooCommerce script when
	 * its framework is available and the script is enqueued but not yet printed.
	 * Otherwise, or if attachment fails, print it as a standalone script.
	 * After register(), events arriving before Ads configuration are buffered until wp_head.
	 *
	 * @param string $inline_script The JavaScript code to display
	 *
	 * @return void
	 */
	public function add_inline_event_script( string $inline_script ) {
		if ( $this->defer_events ) {
			$this->pending_events[] = function () use ( $inline_script ) {
				$this->add_inline_event_script( $inline_script );
			};
			return;
		}

		if (
			( $this->use_wcga_handle ?? $this->gtag_js->is_adding_framework() )
			&& $this->wp->wp_script_is( self::WCGA_SCRIPT_HANDLE, 'enqueued' )
			&& ! $this->wp->wp_script_is( self::WCGA_SCRIPT_HANDLE, 'done' )
			&& $this->wp->wp_add_inline_script( self::WCGA_SCRIPT_HANDLE, $inline_script )
		) {
			return;
		}

		$this->wp->wp_print_inline_script_tag( $inline_script );
	}

	/**
	 * Emit buffered events after configuration. Keep an event queued if output throws.
	 */
	private function flush_pending_events(): void {
		$this->defer_events = false;
		foreach ( $this->pending_events as $key => $event ) {
			$event();
			unset( $this->pending_events[ $key ] );
		}
	}

	/**
	 * Display the JavaScript code to track purchase on the order confirmation page.
	 *
	 * @param string $ads_conversion_id Google Ads account conversion ID, or an empty string when
	 *   no conversion action is configured (registered purely for a Tag Manager connection instead).
	 * @param string $ads_conversion_label Google Ads conversion label, or an empty string — see
	 *   $ads_conversion_id.
	 * @param int    $order_id The order id.
	 */
	public function maybe_display_purchase_event_snippet( string $ads_conversion_id, string $ads_conversion_label, int $order_id ): void {
		// Only display on the order confirmation page.
		if ( ! is_order_received_page() ) {
			return;
		}

		$order = wc_get_order( $order_id );
		// Make sure there is a valid order object and it is not already marked as tracked
		if ( ! $order || 1 === (int) $order->get_meta( self::ORDER_CONVERSION_META_KEY, true ) ) {
			return;
		}

		if ( $this->defer_events ) {
			// Queue each order once, and leave its tracked marker untouched until output completes.
			$this->pending_events[ 'purchase_' . $order_id ] = function () use ( $ads_conversion_id, $ads_conversion_label, $order_id ) {
				$this->maybe_display_purchase_event_snippet( $ads_conversion_id, $ads_conversion_label, $order_id );
			};
			return;
		}

		// Get the item info in the order
		$item_info     = [];
		$ga4_item_info = [];
		foreach ( $order->get_items() as $item_id => $item ) {
			$product_id   = $item->get_variation_id() ?: $item->get_product_id();
			$product_name = self::to_plain_text( $item->get_name() );
			$quantity     = $item->get_quantity();
			$price        = $order->get_item_total( $item );
			$item_info [] = sprintf(
				'{
				id: "gla_%s",
				price: %F,
				google_business_vertical: "retail",
				name: %s,
				quantity: %d,
				}',
				esc_js( $product_id ),
				$price,
				self::to_js_string( $product_name ),
				$quantity,
			);

			$product         = wc_get_product( $product_id );
			$category        = $product instanceof WC_Product ? $this->get_item_category( $product ) : '';
			$ga4_item_info[] = sprintf(
				'{
				item_id: "gla_%s",
				item_name: %s,
				price: %F,
				item_category: %s,
				quantity: %d,
				}',
				esc_js( $product_id ),
				self::to_js_string( $product_name ),
				$price,
				self::to_js_string( $category ),
				$quantity,
			);
		}

		if ( $ads_conversion_id && $ads_conversion_label ) {
			// Check if this is the first time customer
			$is_new_customer = $this->is_first_time_customer( $order->get_billing_email() );

			// Track the purchase page
			$language = $this->wp->get_locale();
			if ( 'en_US' === $language ) {
				$language = 'English';
			}
			$purchase_page_gtag =
			sprintf(
				'gtag("event", "purchase", {
				ecomm_pagetype: "purchase",
				send_to: "%s",
				"developer_id.%s": true,
				transaction_id: "%s",
				currency: "%s",
				country: "%s",
				value: %F,
				new_customer: %s,
				tax: %F,
				shipping: %F,
				delivery_postal_code: "%s",
				aw_feed_country: "%s",
				aw_feed_language: "%s",
				items: [%s]});',
				esc_js( "{$ads_conversion_id}/{$ads_conversion_label}" ),
				esc_js( self::DEVELOPER_ID ),
				esc_js( $order->get_id() ),
				esc_js( $order->get_currency() ),
				esc_js( $this->wc->get_base_country() ),
				$order->get_total(),
				$is_new_customer ? 'true' : 'false',
				(float) $order->get_cart_tax(),
				$order->get_total_shipping(),
				esc_js( $order->get_billing_postcode() ),
				esc_js( $this->wc->get_base_country() ),
				esc_js( $language ),
				join( ',', $item_info ),
			);
			$this->add_inline_event_script( $purchase_page_gtag );
		}

		if ( $this->is_tag_manager_connected() ) {
			// Parallel GA4-schema push to window.dataLayer for the merchant's own GTM tags.
			$purchase_data_layer = sprintf(
				'window.dataLayer = window.dataLayer || [];
				dataLayer.push({
				event: "purchase",
				ecommerce: {
					transaction_id: "%s",
					currency: "%s",
					value: %F,
					tax: %F,
					shipping: %F,
					items: [%s]
				}});',
				esc_js( $order->get_id() ),
				esc_js( $order->get_currency() ),
				$order->get_total(),
				(float) $order->get_cart_tax(),
				$order->get_total_shipping(),
				join( ',', $ga4_item_info ),
			);
			$this->add_inline_event_script( $purchase_data_layer );
		}

		// Mark the order as tracked, to avoid double-reporting if the confirmation page is reloaded.
		$order->update_meta_data( self::ORDER_CONVERSION_META_KEY, 1 );
		$order->save_meta_data();
	}

	/**
	 * Display the JavaScript code to track the product view page.
	 *
	 * @param bool $is_native_ads_tag_enabled The value register() already computed, so this request
	 *             uses one consistent decision instead of re-reading a filter that may have since
	 *             changed (e.g. a theme adding it conditionally after plugins_loaded).
	 */
	private function display_view_item_event_snippet( bool $is_native_ads_tag_enabled ): void {
		$product = wc_get_product( get_the_ID() );
		if ( ! $product instanceof WC_Product ) {
			return;
		}

		$this->add_product_data( $product );

		if ( $is_native_ads_tag_enabled ) {
			$view_item_gtag = sprintf(
				'gtag("event", "view_item", {
				send_to: "GLA",
				"developer_id.%s": true,
				ecomm_pagetype: "product",
				value: %F,
				items:[{
					id: "gla_%s",
					price: %F,
					google_business_vertical: "retail",
					name: %s,
					category: %s,
				}]});',
				esc_js( self::DEVELOPER_ID ),
				wc_get_price_to_display( $product ),
				esc_js( $product->get_id() ),
				wc_get_price_to_display( $product ),
				self::to_js_string( self::to_plain_text( $product->get_name() ) ),
				self::to_js_string( $this->get_item_category( $product ) ),
			);
			$this->add_inline_event_script( $view_item_gtag );
		}

		if ( ! $this->is_tag_manager_connected() ) {
			return;
		}

		// Parallel GA4-schema push to window.dataLayer for the merchant's own GTM tags.
		$view_item_data_layer = sprintf(
			'window.dataLayer = window.dataLayer || [];
			dataLayer.push({
			event: "view_item",
			ecommerce: {
				currency: "%s",
				value: %F,
				items: [{
					item_id: "gla_%s",
					item_name: %s,
					price: %F,
					item_category: %s,
					quantity: 1,
				}]
			}});',
			esc_js( get_woocommerce_currency() ),
			wc_get_price_to_display( $product ),
			esc_js( $product->get_id() ),
			self::to_js_string( self::to_plain_text( $product->get_name() ) ),
			wc_get_price_to_display( $product ),
			self::to_js_string( $this->get_item_category( $product ) ),
		);
		$this->add_inline_event_script( $view_item_data_layer );
	}

	/**
	 * Display the JavaScript code to track all pages.
	 */
	private function display_page_view_event_snippet(): void {
		if ( ! is_cart() ) {
			$this->add_inline_event_script(
				sprintf(
					'gtag("event", "page_view", {send_to: "GLA", "developer_id.%s": true});',
					esc_js( self::DEVELOPER_ID )
				)
			);
			return;
		}
		// display the JavaScript code to track the cart page
		$item_info = [];

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			// gets the product id
			$id = ! empty( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : $cart_item['product_id'];

			// gets the product object
			$product = $cart_item['data'];
			$name    = $product->get_name();
			$price   = WC()->cart->display_prices_including_tax() ? wc_get_price_including_tax( $product ) : wc_get_price_excluding_tax( $product );
			// gets the cart item quantity
			$quantity = $cart_item['quantity'];

			$item_info[] = sprintf(
				'{
				id: "gla_%s",
				price: %F,
				google_business_vertical: "retail",
				name:"%s",
				quantity: %d,
				}',
				esc_js( $id ),
				$price,
				esc_js( $name ),
				$quantity,
			);
		}
		$value          = WC()->cart->total;
		$page_view_gtag = sprintf(
			'gtag("event", "page_view", {
			send_to: "GLA",
			"developer_id.%s": true,
			ecomm_pagetype: "cart",
			value: %F,
			items: [%s]});',
			esc_js( self::DEVELOPER_ID ),
			$value,
			join( ',', $item_info ),
		);
		$this->add_inline_event_script( $page_view_gtag );
	}

	/**
	 * Add product data to include in JS data.
	 *
	 * @since 2.0.3
	 *
	 * @param WC_Product $product
	 */
	protected function add_product_data( $product ) {
		$this->products[ $product->get_id() ] = [
			'name'     => self::to_plain_text( $product->get_name() ),
			'price'    => wc_get_price_to_display( $product ),
			'category' => $this->get_item_category( $product ),
		];
	}

	/**
	 * Get the category value the tracking events report for a product: its category names as
	 * plain text, joined with ` & `.
	 *
	 * @param WC_Product $product
	 *
	 * @return string
	 */
	private function get_item_category( WC_Product $product ): string {
		return join( ' & ', array_map( [ self::class, 'to_plain_text' ], $this->product_helper->get_categories( $product ) ) );
	}

	/**
	 * Decode the HTML entities WordPress may store in product and category names, such as
	 * `&amp;`, so the tracking events report them as plain text.
	 *
	 * @param string $value
	 *
	 * @return string
	 */
	private static function to_plain_text( string $value ): string {
		return html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Encode a value as a quoted JS string for an inline event script. `<` and `>` are encoded too,
	 * so text entered for a product can't end or alter the surrounding `<script>` element.
	 *
	 * @param string $value
	 *
	 * @return string
	 */
	private static function to_js_string( string $value ): string {
		// An empty string rather than invalid JS if encoding fails, so the rest of the script still runs.
		return wp_json_encode( $value, JSON_HEX_TAG ) ?: '""';
	}

	/**
	 * Whether a Tag Manager container is connected. Checks the public ID, since that's what the storefront snippet needs.
	 *
	 * @return bool
	 */
	private function is_tag_manager_connected(): bool {
		return $this->tag_manager_connection->has_container_public_id();
	}

	/**
	 * @return bool True — gating happens inside register(), not here. See
	 *              {@see self::should_fire_native_ads_tag()} for the Ads-tag-specific filter.
	 */
	public static function is_needed(): bool {
		return true;
	}

	/**
	 * Check if the customer has previous orders.
	 * Called after order creation (check for older orders including the order which was just created).
	 *
	 * @param string $customer_email Customer email address.
	 * @return bool True if this customer has previous orders.
	 */
	private static function is_first_time_customer( $customer_email ): bool {
		$query = new \WC_Order_Query(
			[
				'limit'  => 2,
				'return' => 'ids',
			]
		);
		$query->set( 'customer', $customer_email );
		$orders = $query->get_orders();
		return count( $orders ) === 1 ? true : false;
	}

	/**
	 * This method ONLY works during development in the Fast Refresh mode.
	 *
	 * The runtime.js and react-refresh-runtime.js files are created when the front-end development is
	 * running `npm run start:hot`, and they need to be loaded to make the gtag-events scrips work.
	 */
	private function register_js_for_fast_refresh_dev() {
		// This file exists only when running `npm run start:hot`
		$runtime_path = "{$this->get_root_dir()}/js/build/runtime.js";

		if ( ! file_exists( $runtime_path ) ) {
			return;
		}

		$plugin_url = $this->get_plugin_url();

		wp_enqueue_script(
			'gla-webpack-runtime',
			"{$plugin_url}/js/build/runtime.js",
			[],
			(string) filemtime( $runtime_path ),
			false
		);

		// This script is one of the gtag-events dependencies, and its handle is wp-react-refresh-runtime.
		// Ref: js/build/gtag-events.asset.php
		wp_register_script(
			'wp-react-refresh-runtime',
			"{$plugin_url}/js/build-dev/react-refresh-runtime.js",
			[ 'gla-webpack-runtime' ],
			$this->get_version(),
			false
		);
	}

	/**
	 * Set user data config when Enhanced Conversions is enabled.
	 *
	 * Only returned on the order-received page, where the purchase conversion fires. The data
	 * comes from the visitor's session, so printing it on cacheable pages would let a full-page
	 * cache serve one shopper's details to other visitors. WooCommerce already marks the
	 * order-received page as not cacheable.
	 *
	 * @return string|null
	 */
	public function get_enhanced_conversion_tag() {
		$enhanced_conversions = $this->options->get( OptionsInterface::ADS_ENHANCED_CONVERSIONS_ENABLED );

		if ( ! $enhanced_conversions ) {
			return;
		}

		if ( ! is_order_received_page() ) {
			return;
		}

		// Retrieve user data from the current session, returns an empty array if not set.
		$customer = $this->wc->get_customer_details();

		$ec_data = [];

		// Add email address to enhanced conversion data.
		if ( ! empty( $customer['email'] ) ) {
			$ec_data['sha256_email_address'] = $this->normalize_and_hash( $customer['email'] );
		}

		// Add address details if available.
		if ( ! empty( $customer['first_name'] ) && ! empty( $customer['last_name'] ) && ! empty( $customer['postcode'] ) && ! empty( $customer['country'] ) ) {
			$ec_data['address'] = [
				'sha256_first_name' => $this->normalize_and_hash( $customer['first_name'] ),
				'sha256_last_name'  => $this->normalize_and_hash( $customer['last_name'] ),
				'postal_code'       => $customer['postcode'],
				'country'           => $customer['country'],
			];

			if ( ! empty( $customer['address'] ) ) {
				$ec_data['address']['street'] = $customer['address'];
			}

			if ( ! empty( $customer['city'] ) ) {
				$ec_data['address']['city'] = $customer['city'];
			}

			if ( ! empty( $customer['state'] ) ) {
				$ec_data['address']['region'] = $customer['state'];
			}
		}

		// Phone number can only be added when email and/or address is present.
		if ( empty( $ec_data ) ) {
			return;
		}

		// Add phone number if available, requires country code for correct format.
		if ( ! empty( $customer['phone'] ) && ! empty( $customer['country'] ) ) {
			$phone = $this->format_phone_to_international( $customer['phone'], $customer['country'] );

			if ( ! empty( $phone ) ) {
				$ec_data['sha256_phone_number'] = $this->normalize_and_hash( $phone );
			}
		}

		// Return the tag.
		return sprintf(
			'gtag("set", "user_data", %s);',
			wp_json_encode( $ec_data )
		);
	}

	/**
	 * Converts a customers phone number to E.164 format.
	 *
	 * @param string $phone The customer entered phone number.
	 * @param string $country The customer country code.
	 * @return string
	 */
	private function format_phone_to_international( $phone, $country ) {
		// Get the calling code for the customers country.
		$countries    = new WC_Countries();
		$calling_code = $countries->get_country_calling_code( $country );

		// Cannot create a international number if there is no valid call code.
		if ( empty( $calling_code ) ) {
			return '';
		}

		// Remove any non-digit characters and the leading 0 from the phone number.
		$phone = ltrim( preg_replace( '/[^0-9]/', '', $phone ), '0' );

		// Prepend the calling code.
		$phone = $calling_code . $phone;

		// Validate the number is the correct length.
		if ( strlen( $phone ) < 11 || strlen( $phone ) > 15 ) {
			return '';
		}

		return $phone;
	}

	/**
	 * Normalize and hash enhanced conversion data.
	 *
	 * @param string $value The value to hash.
	 * @param string $algo The hashing algorithm to use.
	 *
	 * @return string
	 */
	private function normalize_and_hash( $value, $algo = 'sha256' ): string {
		return hash( $algo, strtolower( trim( $value ) ) );
	}
}
