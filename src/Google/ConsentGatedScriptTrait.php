<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Google;

defined( 'ABSPATH' ) || exit;

/**
 * Trait ConsentGatedScriptTrait
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Google
 */
trait ConsentGatedScriptTrait {

	/**
	 * Milliseconds a `true` consent reading is given to be corrected before being acted on.
	 *
	 * Not a real `const` — traits can't declare constants until PHP 8.2, and this codebase
	 * still tests against PHP 7.4. A protected static property is the trait-compatible
	 * equivalent. 300ms comfortably covers the ~40ms correction gap measured against a real
	 * CookieYes install (see {@see self::get_consent_gated_script_markup()}'s docblock).
	 *
	 * @var int
	 */
	protected static $consent_grace_period_ms = 300;

	/**
	 * Wrap script-loading JavaScript so the browser doesn't fetch the script at all until
	 * marketing consent is confirmed via the WP Consent API's client-side layer. Fails open
	 * (loads immediately) only when the WP Consent API plugin isn't active at all, matching
	 * WP::has_consent()'s own fail-open behavior on the PHP side. When the plugin is active but
	 * its client-side layer is missing from the page (e.g. deferred or dequeued by an
	 * optimization plugin), nothing loads until a consent event arrives or, if that layer
	 * turns up by `window.load` (or shortly after, if the page already loaded) with consent granted,
	 * it is acted on then, with the same grace window. If consent isn't yet
	 * granted, loading is deferred until a wp_listen_for_consent_change event grants it, so a
	 * shopper who accepts later in the same visit doesn't need to reload the page.
	 *
	 * A literal `<script src>` tag starts fetching as soon as the HTML parser reaches it,
	 * regardless of surrounding JS, so $load_js must create and append the script element
	 * itself rather than the caller emitting a `<script src>` tag directly. $load_js should
	 * not set `.async`/`.defer` on the element it creates — both attributes only affect
	 * scripts inserted by the HTML parser; a script created via `createElement` and appended
	 * later is already non-blocking (fetched and executed async) by default regardless.
	 *
	 * The consent check itself waits for DOMContentLoaded before running. Both call sites
	 * (wp_head, wp_body_open) fire before the WP Consent API plugin's own script, which is
	 * enqueued in the footer — checking wp_has_consent immediately would always see it as
	 * undefined and fail open regardless of the shopper's actual choice.
	 *
	 * **A `true` reading at that point is not treated as immediately final.** Confirmed via a
	 * real headless-browser trace against CookieYes (`cookie-law-info`) + WP Consent API: its
	 * consent engine is fetched live from `cdn-cookieyes.com`, a cross-origin request, and in
	 * that trace `wp_has_consent('marketing')` returned `true` at DOMContentLoaded (a default,
	 * not a confirmed grant) and only corrected itself to `false` ~40ms later, by `window.load`
	 * — after this method had already fetched the script, which cannot be un-fetched. A same
	 * consent-plugin, different-CMP trace (GDPR Cookie Compliance, same-origin script) showed no
	 * such gap — `false` was already stable at DOMContentLoaded. So a `true` reading gets a
	 * short grace window ({@see self::$consent_grace_period_ms}) before being acted on, giving
	 * a CMP whose consent engine loads asynchronously/cross-origin a chance to correct a stale
	 * default first. A `false` reading is still acted on immediately — there's no correctness
	 * risk in *not* loading yet, only in loading too eagerly.
	 *
	 * If a banner asks the WP Consent API to wait for a client-side consent type, the
	 * provisional default is unsafe even after the grace period. Recheck consent when
	 * the banner signals wp_consent_type_defined, including for returning shoppers.
	 *
	 * A stored marketing denial always blocks loading. When no consent type is declared,
	 * wp_has_consent() returns true whatever the shopper chose, so the stored choice is read
	 * as well, matching WP::has_consent() on the PHP side.
	 *
	 * **Still no unit coverage of this branching logic, deliberately, not by oversight.**
	 * Extracting it into a real webpack module would let it run under Jest, but would also
	 * require `wp_enqueue_script()`-registering it unconditionally on every front-end page —
	 * reintroducing the exact risk this trait was originally built to avoid instead of
	 * `GlobalSiteTag`'s existing `wp-consent-api` bundle, which only enqueues when a merchant
	 * has Ads conversion tracking configured and would silently break this for review-only
	 * merchants otherwise. No equivalent Jest-testable pattern exists elsewhere in this
	 * codebase for PHP-templated inline JS either — this would be a new one, not a reuse of an
	 * existing one. Given that cost, this fix relies on the same real-CMP Playwright trace
	 * verification described above instead. Revisit if this logic grows further.
	 *
	 * @param string $load_js Raw JavaScript that creates and appends the actual script element.
	 *
	 * @return string
	 */
	protected function get_consent_gated_script_markup( string $load_js ): string {
		$fail_open_js = $this->is_consent_api_active() ? 'false' : 'true';

		return sprintf(
			'<script>(function(){function gclCheck(){' .
			'var gclLoaded=false;function gclLoad(){if(gclLoaded)return;gclLoaded=true;%1$s}' .
			'function gclDenied(){return "function"===typeof consent_api_get_cookie&&!!window.consent_api&&' .
			'"deny"===consent_api_get_cookie(window.consent_api.cookie_prefix+"_marketing");}' .
			'function gclWaiting(){return window.waitfor_consent_hook&&"undefined"===typeof window.wp_consent_type;}' .
			'function gclAllowed(explicitGrant){return !gclWaiting()&&!gclDenied()&&' .
			'("function"===typeof wp_has_consent?wp_has_consent("marketing"):explicitGrant);}' .
			'function gclEvaluate(){if("function"!==typeof wp_has_consent){return false;}' .
			'if(gclAllowed()){setTimeout(function(){' .
			'if(!gclLoaded&&gclAllowed()){gclLoad();}},%2$d);}return true;}' .
			'document.addEventListener("wp_consent_type_defined",gclEvaluate);' .
			'document.addEventListener("wp_listen_for_consent_change",function(e){' .
			'if(e.detail&&"allow"===e.detail.marketing&&gclAllowed(true)){gclLoad();}});' .
			'if(!gclEvaluate()&&!gclWaiting()){if(%3$s){gclLoad();}' .
			'else if("complete"===document.readyState){setTimeout(gclEvaluate,%2$d);}' .
			'else{window.addEventListener("load",gclEvaluate);}}}' .
			'if("loading"===document.readyState){document.addEventListener("DOMContentLoaded",gclCheck);}else{gclCheck();}})();</script>',
			$load_js,
			static::$consent_grace_period_ms,
			$fail_open_js
		);
	}

	/**
	 * Whether the WP Consent API plugin is active on this site.
	 *
	 * @return bool
	 */
	protected function is_consent_api_active(): bool {
		return function_exists( 'wp_has_consent' );
	}
}
