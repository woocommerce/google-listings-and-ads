<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole;

use Automattic\WooCommerce\GoogleListingsAndAds\PluginHelper;
use WP_Post;
use WP_Term;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Class PagePostResolver
 *
 * Resolves a Search Console page URL to the post it belongs to, or to the product category whose page it is.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole
 */
class PagePostResolver {

	use PluginHelper;

	/** @var string Post meta key WordPress uses to remember a post's previous slugs. */
	protected const OLD_SLUG_META_KEY = '_wp_old_slug';

	/** @var string[] Statuses of a post a URL can resolve to. Attachment pages, which use `inherit`, are allowed separately. */
	protected const RESOLVABLE_POST_STATUSES = [ 'publish', 'private' ];

	/** @var int Most posts checked for a former slug, since only those under the URL's parent path match. */
	protected const MAX_OLD_SLUG_CANDIDATES = 10;

	/** @var string Taxonomy of WooCommerce product categories. */
	protected const PRODUCT_CATEGORY_TAXONOMY = 'product_cat';

	/** @var string[] Query variables that name a post by its ID. */
	protected const POST_ID_QUERY_VARS = [ 'p', 'page_id', 'attachment_id' ];

	/** @var wpdb */
	protected $wpdb;

	/** @var array<string, array<string, array{post_id: int, post_type: string}[]>> Former-slug maps built by {@see self::get_old_slug_map()}, keyed by their post types. */
	protected $old_slug_maps = [];

	/**
	 * PagePostResolver constructor.
	 *
	 * @param wpdb $wpdb
	 */
	public function __construct( wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Resolve a page URL to a post ID.
	 *
	 * A URL whose slug has since changed still resolves to the post that used to have it, and a
	 * plain-permalink URL such as `/?product=blue-shirt` resolves to the post its query names,
	 * by its current or a former slug.
	 *
	 * @param string   $url                 Absolute page URL as reported by Search Console.
	 * @param string[] $old_slug_post_types Post types searched for a post that used to have the URL's slug.
	 *
	 * @return int The post ID, or 0 when the URL isn't a post on this site.
	 */
	public function resolve_post_id( string $url, array $old_slug_post_types ): int {
		if ( ! $this->is_store_url( $url ) ) {
			return 0;
		}

		$url         = $this->to_home_url( $url );
		$query_slugs = $this->get_query_slugs( $url );

		// reason: WordPress answers a query that names a post by slug with that post or a 404, whatever the path.
		// url_to_postid() drops the query string, so it would map `/?product=blue-shirt` to a static front page.
		if ( ! empty( $query_slugs ) ) {
			$post_id = $this->find_post_id_by_query_slug( $query_slugs );

			return 0 !== $post_id ? $post_id : $this->find_post_id_by_old_query_slug( $query_slugs, $old_slug_post_types );
		}

		$post_id = url_to_postid( $url );

		// reason: url_to_postid() reads an ID query such as `?page_id=` without checking the post's status or type, and
		// maps every URL at the home path to a static front page, including archive queries such as `?product_cat=`.
		if ( 0 !== $post_id && ( ! $this->is_resolvable_post( $post_id ) || $this->is_front_page_archive_query( $url, $post_id ) ) ) {
			$post_id = 0;
		}

		if ( 0 === $post_id ) {
			$post_id = $this->find_posts_page_id( $url );
		}

		if ( 0 === $post_id ) {
			$post_id = $this->find_page_id_by_permalink( wc_get_page_id( 'shop' ), $url );
		}

		// WordPress only follows a former slug when nothing else answers the URL, so a post type archive keeps its URL.
		if ( 0 === $post_id && ! $this->is_post_type_archive_url( $url ) ) {
			$post_id = $this->find_post_id_by_old_slug( $url, $old_slug_post_types );
		}

		return $post_id;
	}

	/**
	 * Resolve a page URL to the product category whose page it is.
	 *
	 * A URL at the category page's path, such as `/product-category/shoes/`, or a plain-permalink
	 * query at the home path, such as `/?product_cat=shoes`, resolves to the category. A search
	 * results page, or a query that also names a post, doesn't.
	 *
	 * @param string $url Absolute page URL as reported by Search Console.
	 *
	 * @return WP_Term|null The category, or null when the URL isn't a product category page on this site.
	 */
	public function resolve_product_category( string $url ): ?WP_Term {
		if ( ! $this->is_store_url( $url ) || ! taxonomy_exists( self::PRODUCT_CATEGORY_TAXONOMY ) ) {
			return null;
		}

		$url = $this->to_home_url( $url );

		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query_vars );

		if ( isset( $query_vars['s'] ) ) {
			return null;
		}

		if ( self::get_comparable_path( $url ) === self::get_comparable_path( home_url() ) ) {
			return $this->find_product_category_by_query_var( $url, $query_vars );
		}

		$slug = sanitize_title( rawurldecode( basename( untrailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) ) );
		$term = '' === $slug ? false : get_term_by( 'slug', $slug, self::PRODUCT_CATEGORY_TAXONOMY );

		if ( ! $term instanceof WP_Term ) {
			return null;
		}

		// reason: categories under different parents can share a slug, so only the one whose page is at the URL's path matches.
		$link = get_term_link( $term );

		return is_string( $link ) && self::get_comparable_path( $link ) === self::get_comparable_path( $url ) ? $term : null;
	}

	/**
	 * Find the product category a plain-permalink query names, such as `?product_cat=shoes`.
	 *
	 * A query that also names a post, such as `?product=blue-shirt&product_cat=shoes`, shows that post, so it
	 * isn't a category page.
	 *
	 * @param string $url        A URL at the home path.
	 * @param array  $query_vars The URL's query variables.
	 *
	 * @return WP_Term|null The category, or null when the query names none.
	 */
	protected function find_product_category_by_query_var( string $url, array $query_vars ): ?WP_Term {
		$query_var = get_taxonomy( self::PRODUCT_CATEGORY_TAXONOMY )->query_var;
		$value     = is_string( $query_var ) ? ( $query_vars[ $query_var ] ?? null ) : null;

		if ( ! is_string( $value ) || '' === $value ) {
			return null;
		}

		if ( ! empty( $this->get_query_slugs( $url ) ) || ! empty( array_intersect_key( $query_vars, array_flip( self::POST_ID_QUERY_VARS ) ) ) ) {
			return null;
		}

		// A child category can be named by its full path, such as `clothing/shirts`.
		$term = get_term_by( 'slug', sanitize_title( basename( $value ) ), self::PRODUCT_CATEGORY_TAXONOMY );

		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * Whether a URL can resolve to the post: it's published or private, or it's an attachment page.
	 *
	 * Revisions share the attachments' `inherit` status, so the post type is checked too.
	 *
	 * @param int $post_id
	 *
	 * @return bool
	 */
	protected function is_resolvable_post( int $post_id ): bool {
		$post_type = (string) get_post_type( $post_id );

		// A variation isn't viewable on its own, but the product report resolves its URL to the parent product.
		if ( ! is_post_type_viewable( $post_type ) && 'product_variation' !== $post_type ) {
			return false;
		}

		$status = get_post_status( $post_id );

		if ( in_array( $status, self::RESOLVABLE_POST_STATUSES, true ) ) {
			return true;
		}

		return 'inherit' === $status && 'attachment' === $post_type;
	}

	/**
	 * Whether the URL is an archive query, such as `/?product_cat=shoes` or `/?s=shoes`, that `url_to_postid()`
	 * mapped to the static front page.
	 *
	 * @param string $url
	 * @param int    $post_id Post ID from `url_to_postid()`.
	 *
	 * @return bool
	 */
	protected function is_front_page_archive_query( string $url, int $post_id ): bool {
		if ( 'page' !== get_option( 'show_on_front' ) || (int) get_option( 'page_on_front' ) !== $post_id ) {
			return false;
		}

		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query_vars );

		$archive_query_vars = [ 's', 'post_type', 'cat', 'tag', 'author', 'author_name', 'm', 'year', 'monthnum', 'day', 'feed' ];

		foreach ( get_taxonomies( [ 'public' => true ], 'objects' ) as $taxonomy ) {
			if ( is_string( $taxonomy->query_var ) && '' !== $taxonomy->query_var ) {
				$archive_query_vars[] = $taxonomy->query_var;
			}
		}

		return ! empty( array_intersect_key( $query_vars, array_flip( $archive_query_vars ) ) );
	}

	/**
	 * Whether the URL's path is the archive of a public post type, such as the WooCommerce shop page.
	 *
	 * @param string $url
	 *
	 * @return bool
	 */
	protected function is_post_type_archive_url( string $url ): bool {
		$path = self::get_comparable_path( $url );

		foreach ( get_post_types( [ 'public' => true ] ) as $post_type ) {
			$archive_link = get_post_type_archive_link( $post_type );

			if ( is_string( $archive_link ) && self::get_comparable_path( $archive_link ) === $path ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the URL is the store's own: the same host, ignoring a leading "www.", under the store's path.
	 *
	 * Compared against the plugin's canonical site URL, the same one Search Console properties are matched on.
	 * The path matters for a store installed in a subdirectory, since a domain property covers the whole host.
	 *
	 * @param string $url
	 *
	 * @return bool
	 */
	public function is_store_url( string $url ): bool {
		return $this->is_under_url( $url, $this->get_site_url() );
	}

	/**
	 * Whether the URL's path is the store's home path, ignoring its query string.
	 *
	 * @param string $url
	 *
	 * @return bool
	 */
	public function is_home_path( string $url ): bool {
		return $this->is_store_url( $url ) && self::get_comparable_path( $this->to_home_url( $url ) ) === self::get_comparable_path( home_url() );
	}

	/**
	 * Whether a URL is on the same host as a base URL, ignoring a leading "www.", and under its path.
	 *
	 * @param string $url
	 * @param string $base_url
	 *
	 * @return bool
	 */
	protected function is_under_url( string $url, string $base_url ): bool {
		$url_host  = wp_parse_url( $url, PHP_URL_HOST );
		$base_host = wp_parse_url( $base_url, PHP_URL_HOST );

		if ( ! is_string( $url_host ) || ! is_string( $base_host ) ) {
			return false;
		}

		if ( preg_replace( '/^www\./i', '', strtolower( $url_host ) ) !== preg_replace( '/^www\./i', '', strtolower( $base_host ) ) ) {
			return false;
		}

		$url_path  = trailingslashit( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$base_path = trailingslashit( (string) wp_parse_url( $base_url, PHP_URL_PATH ) );

		return 0 === strpos( $url_path, $base_path );
	}

	/**
	 * Rewrite a store URL onto `home_url()`, which `url_to_postid()` and permalinks are built on.
	 *
	 * The store URL comes from the plugin's filterable site URL, so it can differ from `home_url()` in its
	 * scheme, host or path, and `url_to_postid()` matches nothing on a URL outside `home_url()`. A URL that's
	 * already under `home_url()` is kept as it is.
	 *
	 * @param string $url A URL that {@see self::is_store_url()} accepted.
	 *
	 * @return string
	 */
	protected function to_home_url( string $url ): string {
		if ( $this->is_under_url( $url, home_url() ) ) {
			return $url;
		}

		$path       = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query      = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$store_path = untrailingslashit( (string) wp_parse_url( $this->get_site_url(), PHP_URL_PATH ) );

		return untrailingslashit( home_url() ) . '/' . ltrim( (string) substr( $path, strlen( $store_path ) ), '/' ) . ( '' === $query ? '' : '?' . $query );
	}

	/**
	 * Find the page that shows the latest posts, which `url_to_postid()` doesn't map since it isn't a singular view.
	 *
	 * @param string $url
	 *
	 * @return int The page ID, or 0 when the URL isn't the posts page.
	 */
	protected function find_posts_page_id( string $url ): int {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return 0;
		}

		return $this->find_page_id_by_permalink( (int) get_option( 'page_for_posts' ), $url );
	}

	/**
	 * Get a page's ID when it can resolve to a post and its permalink is at the URL's path.
	 *
	 * Used for pages that `url_to_postid()` doesn't map, such as the posts page and the WooCommerce Shop page,
	 * whose URL the product archive answers.
	 *
	 * @param int    $page_id The page to check, or a value below 1 when the store has none.
	 * @param string $url
	 *
	 * @return int The page ID, or 0 when the URL isn't the page's.
	 */
	protected function find_page_id_by_permalink( int $page_id, string $url ): int {
		if ( $page_id <= 0 || ! $this->is_resolvable_post( $page_id ) ) {
			return 0;
		}

		$permalink = get_permalink( $page_id );

		return is_string( $permalink ) && self::get_comparable_path( $permalink ) === self::get_comparable_path( $url ) ? $page_id : 0;
	}

	/**
	 * Get the post slugs a plain-permalink query names, such as `?product=blue-shirt`.
	 *
	 * `url_to_postid()` drops the query string, so it only sees ID queries such as `?p=` and `?page_id=`.
	 *
	 * @param string $url
	 *
	 * @return array[] Each `{ post_type: string, slug: string }`, in the order WordPress reads the query.
	 */
	protected function get_query_slugs( string $url ): array {
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		if ( '' === $query ) {
			return [];
		}

		wp_parse_str( $query, $query_vars );

		// WordPress reads these built-in query variables itself, since the core post types don't register their own.
		$query_var_post_types = [
			'name'       => 'post',
			'pagename'   => 'page',
			'attachment' => 'attachment',
		];

		foreach ( get_post_types( [ 'public' => true ], 'objects' ) as $post_type ) {
			if ( is_string( $post_type->query_var ) && '' !== $post_type->query_var ) {
				$query_var_post_types[ $post_type->query_var ] = $post_type->name;
			}
		}

		$query_slugs = [];

		foreach ( $query_var_post_types as $query_var => $post_type ) {
			if ( ! empty( $query_vars[ $query_var ] ) && is_string( $query_vars[ $query_var ] ) ) {
				$query_slugs[] = [
					'post_type' => $post_type,
					'slug'      => $query_vars[ $query_var ],
				];
			}
		}

		return $query_slugs;
	}

	/**
	 * Find the post a plain-permalink query names by its current slug, when a URL can resolve to it.
	 *
	 * @param array[] $query_slugs From {@see self::get_query_slugs()}.
	 *
	 * @return int The post ID, or 0 when the query names no post.
	 */
	protected function find_post_id_by_query_slug( array $query_slugs ): int {
		foreach ( $query_slugs as $query_slug ) {
			$post = get_page_by_path( $query_slug['slug'], OBJECT, $query_slug['post_type'] );

			if ( $post instanceof WP_Post && $this->is_resolvable_post( $post->ID ) ) {
				return $post->ID;
			}
		}

		return 0;
	}

	/**
	 * Find the published or private post that previously used the slug a plain-permalink query names,
	 * such as `?product=old-slug`, which WordPress redirects to the renamed post.
	 *
	 * The query names the post type, so only that type is searched, and only when it's one of the given types.
	 *
	 * @param array[]  $query_slugs From {@see self::get_query_slugs()}.
	 * @param string[] $post_types
	 *
	 * @return int The post ID, or 0 when no post used that slug.
	 */
	protected function find_post_id_by_old_query_slug( array $query_slugs, array $post_types ): int {
		foreach ( $query_slugs as $query_slug ) {
			if ( ! in_array( $query_slug['post_type'], $post_types, true ) ) {
				continue;
			}

			$slug = sanitize_title( basename( $query_slug['slug'] ) );

			if ( '' === $slug ) {
				continue;
			}

			$candidates = $this->get_old_slug_map( $post_types )[ $slug ] ?? [];

			// The map spans every given post type, so the exact type the query names is matched here, not just any of them.
			foreach ( $candidates as $candidate ) {
				if ( $candidate['post_type'] === $query_slug['post_type'] ) {
					return $candidate['post_id'];
				}
			}
		}

		return 0;
	}

	/**
	 * Find the published or private post that previously used the slug at the end of the URL.
	 *
	 * Private posts are matched so both lookups agree: `url_to_postid()` matches them for a
	 * user who can read them, and their clicks still count in the report.
	 *
	 * Only a post whose permalink sits under the same parent path matches, so a term archive that
	 * happens to share a former slug, such as `/product-category/sale/`, isn't credited to it. A term
	 * archive under the same parent path as the post, such as a category base set to the root, still can be.
	 *
	 * @param string   $url
	 * @param string[] $post_types
	 *
	 * @return int The post ID, or 0 when no post used that slug.
	 */
	protected function find_post_id_by_old_slug( string $url, array $post_types ): int {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$slug = sanitize_title( rawurldecode( basename( untrailingslashit( $path ) ) ) );

		if ( '' === $slug || empty( $post_types ) ) {
			return 0;
		}

		$candidates  = array_slice( $this->get_old_slug_map( $post_types )[ $slug ] ?? [], 0, self::MAX_OLD_SLUG_CANDIDATES );
		$parent_path = self::get_parent_path( $path );

		foreach ( $candidates as $candidate ) {
			$permalink = get_permalink( $candidate['post_id'] );

			if ( is_string( $permalink ) && $parent_path === self::get_parent_path( (string) wp_parse_url( $permalink, PHP_URL_PATH ) ) ) {
				return $candidate['post_id'];
			}
		}

		return 0;
	}

	/**
	 * Get every former slug of a published or private post of the given types, as one query per distinct
	 * set of post types, instead of one query per slug looked up.
	 *
	 * Memoized for the lifetime of the resolver instance, which spans a whole report run, so every URL
	 * resolved against the same post types reuses this map instead of querying again.
	 *
	 * @param string[] $post_types
	 *
	 * @return array<string, array{post_id: int, post_type: string}[]> Former slug => every post that ever used it,
	 *                                                                  most recently published first.
	 */
	protected function get_old_slug_map( array $post_types ): array {
		$post_types = array_values( array_unique( $post_types ) );
		sort( $post_types );
		$cache_key = implode( ',', $post_types );

		if ( isset( $this->old_slug_maps[ $cache_key ] ) ) {
			return $this->old_slug_maps[ $cache_key ];
		}

		$map                      = [];
		$posts                    = $this->wpdb->posts;
		$postmeta                 = $this->wpdb->postmeta;
		$post_type_placeholders   = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$post_status_placeholders = implode( ',', array_fill( 0, count( self::RESOLVABLE_POST_STATUSES ), '%s' ) );

		// reason: `_wp_old_slug` is only reachable through postmeta, and there is no cheaper lookup for a former
		// slug. A raw query selects only the three columns the map needs, instead of get_posts() loading a full
		// post object and priming all meta/terms for every row — so no row cap is needed, unlike an earlier
		// version of this method. The meta_key index keeps the scan to _wp_old_slug rows only, so the cost
		// depends on the number of renames, not the size of postmeta. A raw query also runs no posts_where
		// filters, so a multilingual plugin can't narrow it to the current language either. Ordered by post_date
		// DESC, with ID DESC as a stable tie-break, so the most recently published post wins a shared former slug.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names from $wpdb, and built %s placeholders.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT pm.meta_value AS old_slug, p.ID AS post_id, p.post_type
				FROM {$postmeta} pm
				INNER JOIN {$posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s
				AND p.post_type IN ( {$post_type_placeholders} )
				AND p.post_status IN ( {$post_status_placeholders} )
				ORDER BY p.post_date DESC, p.ID DESC",
				array_merge( [ self::OLD_SLUG_META_KEY ], $post_types, self::RESOLVABLE_POST_STATUSES )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$map[ $row->old_slug ][] = [
				'post_id'   => (int) $row->post_id,
				'post_type' => $row->post_type,
			];
		}

		$this->old_slug_maps[ $cache_key ] = $map;

		return $map;
	}

	/**
	 * Get a URL's path, decoded and without a trailing slash, so two URLs of the same page compare equal.
	 *
	 * @param string $url
	 *
	 * @return string
	 */
	protected static function get_comparable_path( string $url ): string {
		return untrailingslashit( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
	}

	/**
	 * Get a URL path without its last segment, decoded so encoded and plain slugs compare equal.
	 *
	 * @param string $path
	 *
	 * @return string
	 */
	protected static function get_parent_path( string $path ): string {
		return rawurldecode( dirname( '/' . trim( $path, '/' ) ) );
	}
}
