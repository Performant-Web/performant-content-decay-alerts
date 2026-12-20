<?php
/**
 * Repo-wide text rules: Must never 4 and 5 (SPEC §6, §12).
 *
 * @package Performant\ContentDecayAlerts
 */

namespace Performant\ContentDecayAlerts\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WP_UnitTestCase;

/**
 * Scans src/**\/*.php and readme.txt as text. The scanner is also run on in-memory strings,
 * so a test shows it can fail.
 */
class StringsTest extends WP_UnitTestCase {

	const READ_ONLY_SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';

	/**
	 * Post-writing WordPress functions the plugin must never call (Must never 5).
	 */
	const POST_WRITERS = array(
		'wp_insert_post',
		'wp_update_post',
		'wp_delete_post',
		'wp_trash_post',
		'wp_untrash_post',
		'wp_publish_post',
		'add_post_meta',
		'update_post_meta',
		'delete_post_meta',
		'wp_set_post_terms',
		'wp_set_object_terms',
		'wp_set_post_categories',
		'wp_set_post_tags',
	);

	public function test_no_string_promises_an_outcome() {
		foreach ( $this->repo_files() as $name => $text ) {
			$this->assertSame( array(), $this->violations( $text ), $name );
		}
	}

	public function test_the_scanner_finds_a_promise() {
		$this->assertNotSame( array(), $this->violations( 'Your clicks will recover.' ) );
		$this->assertNotSame( array(), $this->violations( 'We guarantee more clicks.' ) );
	}

	public function test_the_scanner_finds_a_post_write() {
		$this->assertNotSame( array(), $this->violations( '<?php wp_update_post( $args );' ) );
		$this->assertNotSame( array(), $this->violations( '<?php delete_post_meta ( $id, $key );' ) );
	}

	public function test_the_scanner_finds_a_wider_scope() {
		$this->assertNotSame(
			array(),
			$this->violations( "'https://www.googleapis.com/auth/webmasters'" )
		);
	}

	public function test_the_only_google_scope_is_read_only() {
		foreach ( $this->repo_files() as $name => $text ) {
			preg_match_all( '#https://www\.googleapis\.com/auth/[A-Za-z0-9._/\-]*#', $text, $found );
			foreach ( $found[0] as $scope ) {
				$this->assertSame( self::READ_ONLY_SCOPE, $scope, $name );
			}
		}
	}

	public function test_the_screen_script_translates_every_sentence() {
		$js = implode( '', file( dirname( __DIR__, 2 ) . '/assets/screen.js' ) );
		$this->assertSame( array(), $this->untranslated_sentences( $js ) );
	}

	public function test_the_sentence_scanner_finds_an_untranslated_one() {
		$this->assertNotSame( array(), $this->untranslated_sentences( "notice( id, 'Something went wrong.' );" ) );
		$this->assertSame(
			array(),
			$this->untranslated_sentences( "i18n.__( 'Something went wrong.', 'performant-content-decay-alerts' );" )
		);
	}

	public function test_no_source_calls_a_post_writer() {
		foreach ( $this->repo_files() as $name => $text ) {
			$this->assertSame( array(), $this->post_writer_calls( $text ), $name );
		}
	}

	/**
	 * Every violation of the text rules in one string, as messages.
	 *
	 * @param string $text Text to scan.
	 * @return string[]
	 */
	private function violations( string $text ): array {
		$found = array();
		if ( preg_match( '/guarantee|will recover/i', $text ) ) {
			$found[] = 'promise';
		}
		if ( preg_match_all( '#https://www\.googleapis\.com/auth/[A-Za-z0-9._/\-]*#', $text, $scopes ) ) {
			foreach ( $scopes[0] as $scope ) {
				if ( self::READ_ONLY_SCOPE !== $scope ) {
					$found[] = 'scope ' . $scope;
				}
			}
		}
		return array_merge( $found, $this->post_writer_calls( $text ) );
	}

	/**
	 * Single-quoted English sentences (a capital, then a space and a word) outside an i18n call.
	 *
	 * @param string $js Script text.
	 * @return string[]
	 */
	private function untranslated_sentences( string $js ): array {
		$js = preg_replace( "/i18n\\s*\\.\\s*(?:__|_n|sprintf)\\(\\s*'(?:[^'\\\\]|\\\\.)*'/", '', $js );
		preg_match_all( "/'([A-Z][a-z]+ [^']*)'/", $js, $found );
		return $found[1];
	}

	/**
	 * Calls to a post-writing function, as messages.
	 *
	 * @param string $text Text to scan.
	 * @return string[]
	 */
	private function post_writer_calls( string $text ): array {
		$names = implode( '|', self::POST_WRITERS );
		if ( ! preg_match_all( '/\b(' . $names . ')\s*\(/', $text, $calls ) ) {
			return array();
		}
		return array_map(
			static function ( $call ) {
				return 'call ' . $call;
			},
			array_unique( $calls[1] )
		);
	}

	/**
	 * The plugin's source and readme, by file name.
	 *
	 * @return array<string, string>
	 */
	private function repo_files(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array( 'readme.txt' => $root . '/readme.txt' );
		$tree  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $tree as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[ substr( $file->getPathname(), strlen( $root ) + 1 ) ] = $file->getPathname();
			}
		}
		return array_map( 'file_get_contents', $files );
	}
}
