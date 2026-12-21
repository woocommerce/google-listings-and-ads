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
