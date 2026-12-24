<?php
/**
 * Turns a Search Console URL into the post, the home page or other.
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts;

/**
 * Pure lookup, no writes (SPEC F3 step 3). Judged once per row by Finalizer.
 */
final class PageMatcher {

	/**
	 * Classify a URL.
	 *
	 * @param string $url A URL as Search Console reports it.
	 * @return array{object_type: string, object_id: int} object_type is post, home or other.
	 */
	public static function match( string $url ): array {
		// The query string and fragment are not part of the page: the same post under ?utm_source=x is still the post.
		$bare = preg_replace( '/[?#].*/s', '', $url );

		if ( self::is_home( (string) $bare ) ) {
			return array(
				'object_type' => 'home',
				'object_id'   => self::front_page_id(),
			);
		}

		$post_id = self::post_for( (string) $bare );
		if ( $post_id > 0 && self::qualifies( $post_id ) ) {
			return array(
				'object_type' => 'post',
				'object_id'   => $post_id,
			);
		}

		return array(
			'object_type' => 'other',
			'object_id'   => 0,
		);
	}

	/**
	 * Whether a URL is on this site: same host, and under the home URL's path.
	 *
	 * @param string $url A page URL from Google.
	 */
	public static function on_this_site( string $url ): bool {
		$home = wp_parse_url( home_url() );
		$page = wp_parse_url( $url );
		if ( ! is_array( $page ) || strtolower( (string) ( $page['host'] ?? '' ) ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return false;
		}
		$base = rtrim( (string) ( $home['path'] ?? '' ), '/' );
		$path = (string) ( $page['path'] ?? '' );
		return '' === $base || $path === $base || str_starts_with( $path, $base . '/' );
	}

	/**
	 * Whether a post still counts as a page of this report: published, and of a viewable post type.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function qualifies( int $post_id ): bool {
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return false;
		}
		return is_post_type_viewable( (string) get_post_type( $post_id ) );
	}

	/**
	 * The home URL's host and path, compared with the URL's: the scheme is ignored, one trailing slash too.
	 *
	 * @param string $url URL without query or fragment.
	 * @return bool
	 */
	private static function is_home( string $url ): bool {
		return self::same_host( $url ) && self::path( $url ) === self::path( home_url( '/' ) );
	}

	/**
	 * The static front page's ID when it is set and published, otherwise 0.
	 *
	 * @return int
	 */
	private static function front_page_id(): int {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return 0;
		}
		$front = (int) get_option( 'page_on_front' );
		return 'publish' === get_post_status( $front ) ? $front : 0;
	}

	/**
	 * The post a URL on this site points to, or 0. A URL on another host is never ours.
	 *
	 * @param string $url URL without query or fragment.
	 * @return int
	 */
	private static function post_for( string $url ): int {
		if ( ! self::same_host( $url ) ) {
			return 0;
		}
		return (int) url_to_postid( $url );
	}

	/**
	 * Whether the URL's host is the site's, ignoring case.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function same_host( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) && strtolower( $host ) === strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	}

	/**
	 * The path with its trailing slash removed, so "/blog" and "/blog/" are the same.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function path( string $url ): string {
		return rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
	}
}
