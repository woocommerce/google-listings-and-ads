<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Utility;

use Throwable;
use WP_Block;

defined( 'ABSPATH' ) || exit;

/**
 * A class of utilities for dealing with product descriptions.
 *
 * @since x.x.x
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
	 * logged and the original content is used with its block comments removed, so one faulty block
	 * does not stop the product from syncing.
	 *
	 * @since x.x.x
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

		add_filter( 'render_block_context', $set_context, 10, 3 );

		try {
			$content = do_blocks( $content );
		} catch ( Throwable $e ) {
			// Keep the original content. Its block comments are removed below.
			do_action( 'woocommerce_gla_exception', $e, __METHOD__ );
		} finally {
			remove_filter( 'render_block_context', $set_context, 10 );
		}

		// Remove script and style elements with their contents, as wp_strip_all_tags() does.
		$content = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $content ) ?? $content;

		// Remove any block delimiter comments left after rendering.
		$content = preg_replace( '@<!--\s*/?wp:.*?-->@s', '', $content ) ?? $content;

		return trim( $content );
	}
}
