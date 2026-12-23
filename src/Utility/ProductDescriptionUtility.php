<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Utility;

use Exception;
use Throwable;
use WP_Block;
use WP_Block_Type;
use WP_Block_Type_Registry;
use WP_Hook;

defined( 'ABSPATH' ) || exit;

/**
 * A class of utilities for dealing with product descriptions.
 *
 * @since 3.14.0
 */
class ProductDescriptionUtility {

	/**
	 * How the names of the shortcodes of the known page builders start: WPBakery Page Builder,
	 * Avada, Divi and Enfold.
	 *
	 * @since x.x.x
	 */
	private const PAGE_BUILDER_SHORTCODE_PREFIXES = [ 'vc_', 'fusion_', 'et_pb_', 'av_' ];

	/**
	 * Render the blocks in a product description.
	 *
	 * Descriptions can hold block markup, such as synced patterns or dynamic blocks. Merchant Center
	 * needs the rendered HTML, not the block markup. Product sync runs in the background without a
	 * global post, so the given post is passed to the blocks as their `postId` and `postType` context.
	 *
	 * Content without blocks is returned unchanged. If a block throws while rendering, the error is
	 * logged and that block renders as empty, so one faulty block does not stop the product from
	 * syncing. If a block rendering filter throws, the error is logged and the filter is skipped.
	 * If rendering fails anywhere else, the original content is used with its block comments removed.
	 *
	 * @since 3.14.0
	 *
	 * @param string $content The description content.
	 * @param int    $post_id The ID of the product or variation the content belongs to.
	 *
	 * @return string The rendered content.
	 */
	public static function render_blocks( string $content, int $post_id ): string {
		if ( ! has_blocks( $content ) ) {
			return $content;
		}

		$post_type = (string) get_post_type( $post_id );

		$set_context = static function ( $context, $parsed_block, $parent_block ) use ( $post_id, $post_type ) {
			if ( ! is_array( $context ) ) {
				$context = [];
			}

			// Top-level blocks always get the product. Inner blocks keep any post context their parent provides, such as a query loop.
			if ( ! $parent_block instanceof WP_Block || ! isset( $context['postId'] ) ) {
				$context['postId']   = $post_id;
				$context['postType'] = $post_type;
			}

			return $context;
		};

		// Priority 0 runs before the core and WooCommerce context filters, so a block that selects its
		// own post, such as a Single Product block or a query loop, overrides this default.
		add_filter( 'render_block_context', $set_context, 0, 3 );

		$restore_render_callbacks = self::guard_render_callbacks();
		$restore_render_filters   = self::guard_render_filters();

		try {
			$content = do_blocks( $content );
		} catch ( Throwable $failure ) {
			// Keep the original content. Its block comments are removed below.
			self::report_failure( $failure );
		} finally {
			$restore_render_filters();
			$restore_render_callbacks();
			remove_filter( 'render_block_context', $set_context, 0 );
		}

		// Remove script and style elements with their contents, as wp_strip_all_tags() does.
		$content = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $content ) ?? $content;

		// Remove any block delimiter comments left after rendering.
		$content = preg_replace( '@<!--\s*/?wp:.*?-->@s', '', $content ) ?? $content;

		return trim( $content );
	}

	/**
	 * Apply or strip the shortcodes in a product description.
	 *
	 * WordPress applies or strips only the shortcodes that are registered in the current request.
	 * Product sync runs in the background, where a theme or page builder may not have registered
	 * its shortcodes, so their tags would reach Merchant Center as text. Those tags are removed
	 * here, and the text between them is kept.
	 *
	 * WordPress strips a registered shortcode together with the content it encloses. A page builder
	 * puts the whole description inside its shortcodes, so stripping them would leave a blank
	 * description, which fails validation. When stripping leaves no text, the shortcodes of the
	 * known page builders lose only their tags instead, and the text between them is kept. Any
	 * other registered shortcode is still stripped with its content, also inside a page builder
	 * layout: it may hide that content from some visitors on purpose. A layout that holds no text,
	 * only a tag without attributes such as "[spacer]", stays blank: that tag is no description.
	 *
	 * @since x.x.x
	 *
	 * @param string $content The description content.
	 * @param bool   $apply   Whether to apply the registered shortcodes instead of stripping them.
	 *
	 * @return string The content without shortcodes.
	 */
	public static function process_shortcodes( string $content, bool $apply ): string {
		if ( $apply ) {
			return self::strip_shortcode_tags( do_shortcode( $content ) );
		}

		$stripped = self::strip_shortcode_tags( strip_shortcodes( $content ) );

		if ( self::has_text( $stripped ) ) {
			return $stripped;
		}

		$unwrapped = self::strip_shortcode_tags( self::strip_shortcodes_except_page_builders( $content ), true );

		return self::has_text_besides_tags( $unwrapped ) ? $unwrapped : $stripped;
	}

	/**
	 * Check whether content has any text for a shopper to read.
	 *
	 * @since x.x.x
	 *
	 * @param string $content The description content.
	 *
	 * @return bool False if the content is empty or only has markup, white space and non-breaking spaces.
	 */
	private static function has_text( string $content ): bool {
		$text = html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return '' !== trim( $text, " \t\n\r\0\x0B\xC2\xA0" );
	}

	/**
	 * Check whether content has any text for a shopper to read, not counting tags without attributes.
	 *
	 * Such a tag, like "[spacer]" or "[/note]", can be what is left of a shortcode.
	 *
	 * @since x.x.x
	 *
	 * @param string $content The description content.
	 *
	 * @return bool False if the content only has such tags, markup, white space and non-breaking spaces.
	 */
	private static function has_text_besides_tags( string $content ): bool {
		$without_tags = preg_replace( '@(?<!\[)\[/?\w[\w-]*\s*\](?!\])@', '', $content );

		return self::has_text( $without_tags ?? $content );
	}

	/**
	 * Strip the registered shortcodes with their content, as WordPress does, except those of the
	 * known page builders. Those stay in the content, with their tags.
	 *
	 * @since x.x.x
	 *
	 * @param string $content The description content.
	 *
	 * @return string The content without the other registered shortcodes.
	 */
	private static function strip_shortcodes_except_page_builders( string $content ): string {
		$keep_page_builders = static function ( $names ) {
			if ( ! is_array( $names ) ) {
				return $names;
			}

			return array_filter(
				$names,
				static function ( $name ): bool {
					return ! is_string( $name ) || ! self::is_page_builder_shortcode( $name );
				}
			);
		};

		add_filter( 'strip_shortcodes_tagnames', $keep_page_builders, PHP_INT_MAX );

		try {
			return strip_shortcodes( $content );
		} finally {
			remove_filter( 'strip_shortcodes_tagnames', $keep_page_builders, PHP_INT_MAX );
		}
	}

	/**
	 * Check whether a shortcode belongs to one of the known page builders, by its name.
	 *
	 * @since x.x.x
	 *
	 * @param string $name The name of the shortcode.
	 *
	 * @return bool
	 */
	private static function is_page_builder_shortcode( string $name ): bool {
		foreach ( self::PAGE_BUILDER_SHORTCODE_PREFIXES as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Remove the tags of shortcodes, and keep the text between them.
	 *
	 * Square brackets are also used in normal text, such as "[Limited edition]". So the tag of a
	 * shortcode that is not registered is only removed when its name is used like a shortcode
	 * somewhere in the content: with a closing tag after an opening one, as a self-closing tag, or
	 * with an attribute whose value is in quotes. A tag with none of these, such as "[spacer]" or
	 * "[L=20 W=10]", is left alone. So is text that only looks like one of them: a bracket that
	 * holds an HTML element, such as "[See <a href="/sizes">the size guide</a>]", or one that ends
	 * with the slash of a path, such as "[S/M/L/]".
	 *
	 * A page builder writes an element with default settings as a tag without attributes and
	 * without a closing tag, such as "[vc_separator]". Such a tag is removed too when its name
	 * starts like the name of a shortcode found in the content, as "vc_" in "[vc_row]".
	 *
	 * By default, tags of registered shortcodes are left alone too. WordPress has already applied
	 * or stripped those, and what it leaves is text, such as an escaped shortcode: "[[tag]]"
	 * becomes "[tag]". An escaped tag always keeps its brackets.
	 *
	 * @since x.x.x
	 *
	 * @param string $content       The description content.
	 * @param bool   $page_builders Whether to remove the tags of the registered shortcodes of the known page builders as well.
	 *
	 * @return string The content without the shortcode tags.
	 */
	private static function strip_shortcode_tags( string $content, bool $page_builders = false ): string {
		if ( false === strpos( $content, '[' ) ) {
			return $content;
		}

		if ( ! preg_match_all( '@' . self::get_shortcode_tag_regex( '\w[\w-]*' ) . '@', $content, $tags, PREG_SET_ORDER ) ) {
			return $content;
		}

		$names  = [];
		$opened = [];

		foreach ( $tags as [ 'closing' => $closing, 'name' => $name, 'attributes' => $attributes ] ) {
			if ( isset( $names[ $name ] ) ) {
				continue;
			}

			if ( shortcode_exists( $name ) ) {
				$is_shortcode = $page_builders && self::is_page_builder_shortcode( $name );
			} elseif ( '/' === $closing ) {
				$is_shortcode = '' === $attributes && isset( $opened[ $name ] );
			} else {
				$opened[ $name ] = true;
				$before_html     = explode( '<', $attributes, 2 )[0];
				$is_shortcode    = 1 === preg_match( '@(?:^|\s)[A-Za-z_][\w-]*=["\']@', $before_html )
					|| ( $before_html === $attributes && 1 === preg_match( '@(?:^|[\s"\'])/$@', $attributes ) );
			}

			if ( $is_shortcode ) {
				$names[ $name ] = preg_quote( $name, '@' );
			}
		}

		if ( ! $names ) {
			return $content;
		}

		$prefixes = [];

		foreach ( array_keys( $names ) as $name ) {
			$prefixes[] = self::get_shortcode_name_prefix( (string) $name );
		}

		$prefixes = array_filter( $prefixes );

		foreach ( $tags as [ 'closing' => $closing, 'name' => $name, 'attributes' => $attributes ] ) {
			if ( '' !== $closing || '' !== $attributes || isset( $names[ $name ] ) || shortcode_exists( $name ) ) {
				continue;
			}

			if ( in_array( self::get_shortcode_name_prefix( $name ), $prefixes, true ) ) {
				$names[ $name ] = preg_quote( $name, '@' );
			}
		}

		$tag      = self::get_shortcode_tag_regex( implode( '|', $names ) );
		$stripped = preg_replace_callback(
			"@(?:$tag)++@",
			static function ( array $run ) use ( $content ): string {
				[ $removed, $start ] = $run[0];
				$end                 = $start + strlen( $removed );

				$joins_text = $start > 0 && $end < strlen( $content ) && '' !== trim( $content[ $start - 1 ] ) && '' !== trim( $content[ $end ] );

				return $joins_text ? ' ' : '';
			},
			$content,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);

		return null === $stripped ? $content : trim( $stripped );
	}

	/**
	 * Get the start of a shortcode name, up to its first underscore or hyphen: "vc_" for "vc_row".
	 *
	 * @since x.x.x
	 *
	 * @param string $name The name of the shortcode.
	 *
	 * @return string|null Null if the name has no underscore or hyphen after its first character.
	 */
	private static function get_shortcode_name_prefix( string $name ): ?string {
		return 1 === preg_match( '@^[^_-]+[_-]@', $name, $prefix ) ? $prefix[0] : null;
	}

	/**
	 * Get the regular expression for one tag of the given shortcodes: opening, self-closing or closing.
	 *
	 * An escaped tag, in two pairs of brackets, does not match.
	 *
	 * @since x.x.x
	 *
	 * @param string $names Regular expression for the shortcode names.
	 *
	 * @return string The regular expression, without delimiters.
	 */
	private static function get_shortcode_tag_regex( string $names ): string {
		return "(?<!\\[)\\[(?<closing>/?)(?<name>$names)(?=[\\s/=\\]])(?<attributes>[^\\[\\]]*)\\](?!\\])";
	}

	/**
	 * Wrap the render callback of each registered block, so a block that throws renders as empty.
	 *
	 * The synced pattern block is not wrapped. A failure inside a pattern is caught by the inner block's
	 * own wrapper, or by the filter wrappers from guard_render_filters(), so the pattern block still
	 * finishes and clears its recursion guard. Without that, later renders of the same pattern in the
	 * request would return empty content.
	 *
	 * @since 3.14.0
	 *
	 * @return callable Restores the original render callbacks.
	 */
	private static function guard_render_callbacks(): callable {
		$originals = [];

		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $block_type ) {
			if ( ! $block_type instanceof WP_Block_Type || 'core/block' === $block_type->name || ! is_callable( $block_type->render_callback ) ) {
				continue;
			}

			$callback    = $block_type->render_callback;
			$originals[] = [ $block_type, $callback ];

			$block_type->render_callback = static function ( ...$args ) use ( $callback ) {
				try {
					return call_user_func_array( $callback, $args );
				} catch ( Throwable $failure ) {
					self::report_failure( $failure );
					return '';
				}
			};
		}

		return static function () use ( $originals ): void {
			foreach ( $originals as [ $block_type, $callback ] ) {
				$block_type->render_callback = $callback;
			}
		};
	}

	/**
	 * Wrap the callbacks on the block rendering filters, so a callback that throws is skipped.
	 *
	 * These filters also run for the blocks inside a synced pattern. If one of them threw, the failure
	 * would leave the pattern block before it clears its recursion guard. Later renders of the same
	 * pattern in the request would then return empty content.
	 *
	 * Each callback is replaced under its existing key, so remove_filter() and has_filter() still find
	 * it during rendering. A callback that throws returns the value it was given. Callbacks added
	 * during rendering are not wrapped.
	 *
	 * @since 3.14.0
	 *
	 * @return callable Restores the original filter callbacks.
	 */
	private static function guard_render_filters(): callable {
		global $wp_filter;

		$originals = [];

		foreach ( (array) $wp_filter as $hook_name => $hook ) {
			$hook_name = (string) $hook_name;

			if ( ! $hook instanceof WP_Hook || ( 'pre_render_block' !== $hook_name && 'render_block' !== $hook_name && 0 !== strpos( $hook_name, 'render_block_' ) ) ) {
				continue;
			}

			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $key => $callback ) {
					$original = $callback['function'];
					$wrapper  = static function ( ...$args ) use ( $original ) {
						try {
							return call_user_func_array( $original, $args );
						} catch ( Throwable $failure ) {
							self::report_failure( $failure );
							return $args[0] ?? null;
						}
					};

					$hook->callbacks[ $priority ][ $key ]['function'] = $wrapper;
					$originals[]                                      = [ $hook, $priority, $key, $original, $wrapper ];
				}
			}
		}

		return static function () use ( $originals ): void {
			foreach ( $originals as [ $hook, $priority, $key, $original, $wrapper ] ) {
				// Skip a callback that was removed or replaced during rendering.
				if ( isset( $hook->callbacks[ $priority ][ $key ] ) && $wrapper === $hook->callbacks[ $priority ][ $key ]['function'] ) {
					$hook->callbacks[ $priority ][ $key ]['function'] = $original;
				}
			}
		};
	}

	/**
	 * Log a failure that happened while rendering blocks.
	 *
	 * Callbacks on the exception action may expect an Exception, so any other Throwable is reported
	 * by its message through the error action.
	 *
	 * @since 3.14.0
	 *
	 * @param Throwable $failure The failure to log.
	 */
	private static function report_failure( Throwable $failure ): void {
		$method = self::class . '::render_blocks';

		if ( $failure instanceof Exception ) {
			do_action( 'woocommerce_gla_exception', $failure, $method );
		} else {
			do_action( 'woocommerce_gla_error', $failure->getMessage(), $method );
		}
	}
}
