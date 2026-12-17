<?php
/**
 * Old page addresses keep working after a page is renamed.
 *
 * @package DGL
 */

declare( strict_types=1 );

namespace DGL\Frontend;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress remembers a post's old slug and sends its old address on to
 * the new one, but deliberately not a page's: `wp_check_for_changed_slugs`
 * skips hierarchical types, and `wp_old_slug_redirect` only looks at the
 * `name` query var, which a page address never sets. So a renamed page
 * simply 404s at its old address, and every link to it out in the world
 * breaks.
 *
 * This does the same for pages, with the same meta key: a published page
 * renamed while published gains an `_wp_old_slug` row, and a request that
 * 404s on that slug is sent on, permanently, to the page as it is now. An
 * old slug claimed by two pages is ambiguous and goes nowhere.
 *
 * A rename done where plugins are not loaded (the host's WP-CLI console)
 * records nothing on its own; add the row by hand:
 *
 *   wp post meta add <page id> _wp_old_slug <old-slug>
 *
 * It also folds a single page's numbered copies back into the page.
 * WordPress answers `/page/2/`, `/about/page/9/` and so on with the page
 * itself, unchanged, because the `paged` query var means nothing to a page.
 * The old site's blog list lived at `/page/<n>/` (over 800 of them), and
 * search engines still crawl those addresses: each one served the home page
 * with the home page's canonical, which Bing reports as a large number of
 * pages pointing to the same canonical URL. Each is sent on, permanently, to
 * the page it copies. Lists (news, events, training) are archives, not
 * single pages, and keep their own numbered pages.
 */
final class PageRedirects {

	public const META = '_wp_old_slug';

	public static function init(): void {
		// Before redirect_canonical (10), which would otherwise guess.
		add_action( 'template_redirect', [ self::class, 'redirect' ], 5 );
		add_action( 'post_updated', [ self::class, 'remember' ], 10, 3 );
	}

	/**
	 * Send a 404 on a page's old slug to the page.
	 */
	public static function redirect(): void {
		if ( is_singular() && ! is_attachment() ) {
			$id     = get_queried_object_id();
			$pages  = 1 + substr_count( (string) get_post_field( 'post_content', $id ), '<!--nextpage-->' );
			$target = self::paged_target( (string) get_permalink( $id ), (int) get_query_var( 'paged' ), (int) get_query_var( 'page' ), $pages );

			if ( '' !== $target ) {
				wp_safe_redirect( $target, 301, 'DGLP' );
				exit;
			}
		}

		if ( ! is_404() ) {
			return;
		}

		$path   = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- reduced to one sanitised slug below.
		$target = self::target( self::slug_from_path( $path ) );

		if ( '' !== $target ) {
			wp_safe_redirect( $target, 301, 'DGLP' );
			exit;
		}
	}

	/**
	 * Where a numbered copy of a single page belongs: the page itself, or ''
	 * when the request is the page's own address or one of its real parts.
	 *
	 * The number arrives as `paged` on most pages, but WordPress moves it to
	 * `page` on the static front page. `page` is also how a post split with
	 * <!--nextpage--> numbers its parts, so a number within those parts is
	 * left alone. Pure.
	 *
	 * @param string $permalink The page's address.
	 * @param int    $paged     The request's `paged` query var (0 when absent).
	 * @param int    $page      The request's `page` query var (0 when absent).
	 * @param int    $parts     How many parts the post is split into (1 when not split).
	 */
	public static function paged_target( string $permalink, int $paged, int $page = 0, int $parts = 1 ): string {
		if ( '' === $permalink ) {
			return '';
		}

		if ( $paged > 1 || $page > max( 1, $parts ) ) {
			return $permalink;
		}

		return '';
	}

	/**
	 * The last segment of a path, as a slug, or ''. Pure.
	 */
	public static function slug_from_path( string $path ): string {
		$segments = array_values( array_filter( explode( '/', $path ), static fn( string $s ): bool => '' !== $s ) );

		if ( [] === $segments ) {
			return '';
		}

		return sanitize_title( rawurldecode( (string) end( $segments ) ) );
	}

	/**
	 * Where a page's old slug now lives, or '' when no one page claims it.
	 */
	public static function target( string $slug ): string {
		if ( '' === $slug ) {
			return '';
		}

		$ids = get_posts(
			[
				'post_type'        => 'page',
				'post_status'      => 'publish',
				'meta_key'         => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery -- only on a 404.
				'meta_value'       => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery -- only on a 404.
				'fields'           => 'ids',
				'numberposts'      => 2,
				'suppress_filters' => true,
			]
		);

		return 1 === count( $ids ) ? (string) get_permalink( (int) $ids[0] ) : '';
	}

	/**
	 * Keep a published page's previous slug when it is renamed, as WordPress
	 * does for posts. The new slug is never kept as an old one.
	 */
	public static function remember( int $post_id, WP_Post $after, WP_Post $before ): void {
		if ( 'page' !== $after->post_type || 'publish' !== $after->post_status || 'publish' !== $before->post_status ) {
			return;
		}

		if ( '' === $before->post_name || $before->post_name === $after->post_name ) {
			return;
		}

		if ( ! in_array( $before->post_name, (array) get_post_meta( $post_id, self::META ), true ) ) {
			add_post_meta( $post_id, self::META, $before->post_name );
		}

		delete_post_meta( $post_id, self::META, $after->post_name );
	}
}
