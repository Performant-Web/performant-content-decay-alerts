<?php
/**
 * PageMatcher: a URL to a post, the home page or other (SPEC F3 step 3).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use Performant\ContentDecayAlerts\PageMatcher;
use WP_UnitTestCase;

/**
 * Covers PageMatcher::match() and PageMatcher::qualifies().
 */
class PageMatcherTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
	}

	/**
	 * A published post with the given slug.
	 *
	 * @param string $slug Post name.
	 * @return int
	 */
	private function published( string $slug ): int {
		return self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_name'   => $slug,
			)
		);
	}

	public function test_published_post_permalink_matches_the_post() {
		$id = $this->published( 'hello-there' );

		$this->assertSame(
			array(
				'object_type' => 'post',
				'object_id'   => $id,
			),
			PageMatcher::match( get_permalink( $id ) )
		);
	}

	public function test_query_string_and_fragment_are_ignored() {
		$id  = $this->published( 'with-query' );
		$url = get_permalink( $id );

		$this->assertSame( $id, PageMatcher::match( $url . '?utm_source=x' )['object_id'] );
		$this->assertSame( $id, PageMatcher::match( $url . '#top' )['object_id'] );
		$this->assertSame( 'post', PageMatcher::match( $url . '?utm_source=x#top' )['object_type'] );
	}

	public function test_published_page_and_custom_post_type_match_as_posts() {
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'about-us',
			)
		);

		register_post_type(
			'perfdecay_book',
			array(
				'public'      => true,
				'has_archive' => false,
			)
		);
		flush_rewrite_rules();
		$book = self::factory()->post->create(
			array(
				'post_type'   => 'perfdecay_book',
				'post_status' => 'publish',
				'post_name'   => 'a-book',
			)
		);

		$this->assertSame( 'post', PageMatcher::match( get_permalink( $page ) )['object_type'] );
		$this->assertSame( $page, PageMatcher::match( get_permalink( $page ) )['object_id'] );
		$this->assertSame( 'post', PageMatcher::match( get_permalink( $book ) )['object_type'] );
		$this->assertSame( $book, PageMatcher::match( get_permalink( $book ) )['object_id'] );

		unregister_post_type( 'perfdecay_book' );
	}

	public function test_trashed_post_and_draft_are_other() {
		$trashed = $this->published( 'gone' );
		$url     = get_permalink( $trashed );
		wp_trash_post( $trashed );
		self::factory()->post->create(
			array(
				'post_status' => 'draft',
				'post_name'   => 'not-yet',
			)
		);

		$this->assertSame(
			array(
				'object_type' => 'other',
				'object_id'   => 0,
			),
			PageMatcher::match( $url )
		);
		$this->assertSame( 'other', PageMatcher::match( home_url( '/not-yet/' ) )['object_type'] );
	}

	public function test_category_and_author_archives_are_other() {
		// WordPress's default category, "Uncategorized", is judged like any archive: no special case.
		$author = self::factory()->user->create(
			array(
				'user_login' => 'writer',
				'role'       => 'author',
			)
		);

		$this->assertSame( 'other', PageMatcher::match( home_url( '/category/uncategorized/' ) )['object_type'] );
		$this->assertSame( 'other', PageMatcher::match( get_author_posts_url( $author ) )['object_type'] );
		$this->assertSame( 0, PageMatcher::match( get_author_posts_url( $author ) )['object_id'] );
	}

	public function test_home_url_matches_with_or_without_slash_and_either_scheme() {
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$home = array(
			'object_type' => 'home',
			'object_id'   => 0,
		);

		$this->assertSame( $home, PageMatcher::match( home_url( '/' ) ) );
		$this->assertSame( $home, PageMatcher::match( untrailingslashit( home_url( '/' ) ) ) );
		$this->assertSame( $home, PageMatcher::match( 'https://' . $host . '/' ) );
		$this->assertSame( $home, PageMatcher::match( 'http://' . $host . '/?utm=1' ) );
	}

	public function test_static_front_page_is_home_with_its_id() {
		$front = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_name'   => 'front',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );

		$this->assertSame(
			array(
				'object_type' => 'home',
				'object_id'   => $front,
			),
			PageMatcher::match( home_url( '/' ) )
		);
	}

	public function test_unpublished_front_page_gives_home_with_zero() {
		$draft = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_name'   => 'front-draft',
			)
		);
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $draft );

		$this->assertSame(
			array(
				'object_type' => 'home',
				'object_id'   => 0,
			),
			PageMatcher::match( home_url( '/' ) )
		);
	}

	public function test_url_on_another_host_is_other() {
		$this->assertSame(
			array(
				'object_type' => 'other',
				'object_id'   => 0,
			),
			PageMatcher::match( 'https://elsewhere.example/hello/' )
		);
	}

	public function test_non_ascii_slug_matches_by_its_percent_encoded_permalink() {
		$id  = self::factory()->post->create(
			array(
				'post_status' => 'publish',
				'post_title'  => 'Ünïcödé 日本語',
			)
		);
		$url = get_permalink( $id );

		$this->assertStringContainsString( '%', $url );
		$this->assertSame( $id, PageMatcher::match( $url )['object_id'] );
	}

	public function test_qualifies_is_true_for_published_and_false_after_trash() {
		$id = $this->published( 'still-here' );
		$this->assertTrue( PageMatcher::qualifies( $id ) );

		wp_trash_post( $id );
		$this->assertFalse( PageMatcher::qualifies( $id ) );
	}

	public function test_qualifies_is_false_for_a_post_of_a_non_viewable_type() {
		register_post_type(
			'perfdecay_hidden',
			array(
				'public'             => false,
				'publicly_queryable' => false,
			)
		);
		$id = self::factory()->post->create(
			array(
				'post_type'   => 'perfdecay_hidden',
				'post_status' => 'publish',
			)
		);

		$this->assertFalse( PageMatcher::qualifies( $id ) );

		unregister_post_type( 'perfdecay_hidden' );
	}

	public function test_qualifies_is_false_for_a_missing_post() {
		$this->assertFalse( PageMatcher::qualifies( 999999 ) );
	}

	public function test_on_this_site_checks_host_and_subdirectory() {
		add_filter( 'pre_option_home', static fn() => 'https://example.com/blog' );
		$this->assertTrue( PageMatcher::on_this_site( 'https://example.com/blog/x' ) );
		$this->assertTrue( PageMatcher::on_this_site( 'http://EXAMPLE.com/blog' ) );
		$this->assertFalse( PageMatcher::on_this_site( 'https://example.com/blogger/x' ) );
		$this->assertFalse( PageMatcher::on_this_site( 'https://www.example.com/blog/x' ) );
	}
}
