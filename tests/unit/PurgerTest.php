<?php
/**
 * Purger URL resolution + purge + event-handler tests.
 *
 * @package cosmic-cache
 */

namespace { // phpcs:ignore
	if ( ! function_exists( 'get_permalink' ) ) {
		function get_permalink( $id ) {
			if ( is_object( $id ) ) {
				$id = $id->ID ?? 0;
			}
			if ( isset( $GLOBALS['cosmic_test_wp']['permalinks'][ (int) $id ] ) ) {
				return $GLOBALS['cosmic_test_wp']['permalinks'][ (int) $id ];
			}
			if ( 7 === (int) $id ) {
				return 'https://example.com/articoli/';
			}
			if ( 6 === (int) $id ) {
				return 'https://example.com/front/';
			}
			return 'https://example.com/hello-world/';
		}
	}

	if ( ! function_exists( 'get_the_terms' ) ) {
		function get_the_terms( $id, $taxonomy ) {
			if ( isset( $GLOBALS['cosmic_test_wp']['terms'][ $taxonomy ] ) ) {
				return $GLOBALS['cosmic_test_wp']['terms'][ $taxonomy ];
			}
			if ( 'post_tag' === $taxonomy ) {
				// Tags are covered via get_the_tags() below.
				return false;
			}
			if ( 'genre' === $taxonomy ) {
				$term          = new \stdClass();
				$term->term_id = 21;
				$term->slug    = 'sci-fi';
				return array( $term );
			}
			$term         = new \stdClass();
			$term->term_id = 9;
			$term->slug    = 'uncategorized';
			return array( $term );
		}
	}

	if ( ! function_exists( 'get_term_link' ) ) {
		function get_term_link( $term, $taxonomy = '' ) {
			$slug = is_object( $term ) && isset( $term->slug ) ? $term->slug : 'uncategorized';
			if ( isset( $GLOBALS['cosmic_test_wp']['term_links'][ $slug ] ) ) {
				return $GLOBALS['cosmic_test_wp']['term_links'][ $slug ];
			}
			if ( 'news' === $slug ) {
				return 'https://example.com/tag/news/';
			}
			if ( 'sci-fi' === $slug ) {
				return 'https://example.com/genre/sci-fi/';
			}
			return 'https://example.com/category/uncategorized/';
		}
	}

	if ( ! function_exists( 'get_the_tags' ) ) {
		function get_the_tags( $id ) {
			$tag           = new \stdClass();
			$tag->term_id   = 11;
			$tag->slug      = 'news';
			$tag->name      = 'News';
			$tag->taxonomy  = 'post_tag';
			return array( $tag );
		}
	}

	if ( ! function_exists( 'get_post_field' ) ) {		function get_post_field( $field, $post_id = 0 ) {
			if ( 'post_author' === $field ) {
				return 5;
			}
			if ( 'post_date' === $field ) {
				return '2026-08-15 10:00:00';
			}
			return '';
		}
	}

	if ( ! function_exists( 'get_author_posts_url' ) ) {
		function get_author_posts_url( $author_id ) {
			return 'https://example.com/author/rusty/';
		}
	}

	if ( ! function_exists( 'get_year_link' ) ) {
		function get_year_link( $year ) {
			return 'https://example.com/' . $year . '/';
		}
	}

	if ( ! function_exists( 'get_month_link' ) ) {
		function get_month_link( $year, $month ) {
			return 'https://example.com/' . $year . '/' . str_pad( (string) $month, 2, '0', STR_PAD_LEFT ) . '/';
		}
	}

	if ( ! function_exists( 'get_day_link' ) ) {
		function get_day_link( $year, $month, $day ) {
			return 'https://example.com/' . $year . '/' . str_pad( (string) $month, 2, '0', STR_PAD_LEFT ) . '/' . str_pad( (string) $day, 2, '0', STR_PAD_LEFT ) . '/';
		}
	}

	if ( ! function_exists( 'add_query_arg' ) ) {
		function add_query_arg( $key, $value, $url ) {
			return $url . ( strpos( (string) $url, '?' ) ? '&' : '?' ) . rawurlencode( $key ) . '=' . rawurlencode( $value );
		}
	}

	if ( ! function_exists( 'get_post_status' ) ) {
		function get_post_status( $id ) {
			return $GLOBALS['cosmic_test_wp']['post_status'] ?? 'publish';
		}
	}

	if ( ! function_exists( 'wp_is_post_revision' ) ) {
		function wp_is_post_revision( $id ) {
			return (bool) ( $GLOBALS['cosmic_test_wp']['is_revision'] ?? false );
		}
	}

	if ( ! function_exists( 'wp_is_post_autosave' ) ) {
		function wp_is_post_autosave( $id ) {
			return (bool) ( $GLOBALS['cosmic_test_wp']['is_autosave'] ?? false );
		}
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data ) {
			return (string) json_encode( $data );
		}
	}

	if ( ! function_exists( 'get_comment' ) ) {
		function get_comment( $id ) {
			$comment = new \stdClass();
			$comment->comment_post_ID = 42;
			return $comment;
		}
	}

	if ( ! function_exists( 'get_post_type' ) ) {
		function get_post_type( $id = null ) {
			return $GLOBALS['cosmic_test_wp']['post_type'] ?? 'post';
		}
	}

	if ( ! function_exists( 'get_object_taxonomies' ) ) {
		function get_object_taxonomies( $post_type, $output = 'names' ) {
			if ( isset( $GLOBALS['cosmic_test_wp']['taxonomies'] ) ) {
				return $GLOBALS['cosmic_test_wp']['taxonomies'];
			}
			return array( 'category' );
		}
	}

	if ( ! function_exists( 'get_post_type_archive_link' ) ) {
		function get_post_type_archive_link( $post_type ) {
			if ( array_key_exists( 'archive_link', $GLOBALS['cosmic_test_wp'] ?? array() ) ) {
				return $GLOBALS['cosmic_test_wp']['archive_link'];
			}
			if ( 'bottle' === $post_type ) {
				return 'https://example.com/bottles/';
			}
			return false;
		}
	}

	if ( ! function_exists( 'get_term' ) ) {
		function get_term( $term_id, $taxonomy = '' ) {
			if ( isset( $GLOBALS['cosmic_test_wp']['term_objects'][ (int) $term_id ] ) ) {
				return $GLOBALS['cosmic_test_wp']['term_objects'][ (int) $term_id ];
			}
			$term          = new \stdClass();
			$term->term_id = (int) $term_id;
			$term->slug    = 'uncategorized';
			return $term;
		}
	}

	if ( ! function_exists( 'wp_get_post_parent_id' ) ) {
		function wp_get_post_parent_id( $id ) {
			return (int) ( $GLOBALS['cosmic_test_wp']['attachment_parent'] ?? 0 );
		}
	}
}

namespace CosmicCache\Tests { // phpcs:ignore

	use CosmicCache\Cache\Purger;
	use CosmicCache\Cache\Vary;
	use PHPUnit\Framework\TestCase;

class PurgerTest extends TestCase {

	/** @var string */
	private $root;

	protected function setUp(): void {
		// Single-site installs store files with NO blog segment (blogId()=0),
		// mirroring the pre-boot hot path.
		$this->root = Vary::cacheRoot() . '/https/example.com';
		mkdir( $this->root, 0755, true );

		update_option( 'cosmic_cache_settings', array(
			'purge_on_post'    => true,
			'purge_on_comment' => true,
			'purge_on_terms'   => true,
		) );
		$GLOBALS['cosmic_test_wp'] = array();
	}

	protected function tearDown(): void {
		update_option( 'cosmic_cache_settings', array() );

		// Reset reading-settings + per-test WP doubles so state never leaks
		// into the next test.
		unset(
			$GLOBALS['cosmic_test_options']['show_on_front'],
			$GLOBALS['cosmic_test_options']['page_for_posts'],
			$GLOBALS['cosmic_test_options']['page_on_front'],
			$GLOBALS['cosmic_test_options']['sticky_posts']
		);
		$GLOBALS['cosmic_test_wp'] = array();

		// Reset the deferred-purge queue between tests.
		$pending = new \ReflectionProperty( Purger::class, 'pending' );
		$pending->setAccessible( true );
		$pending->setValue( null, array() );

		$base = Vary::cacheRoot();
		if ( is_dir( $base ) ) {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $it as $f ) {
				$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
			}
		}
	}

	private function queued_urls(): array {
		$pending = new \ReflectionProperty( Purger::class, 'pending' );
		$pending->setAccessible( true );
		$urls = array();
		foreach ( (array) $pending->getValue() as $entry ) {
			if ( 'url' === $entry[0] ) {
				$urls = array_merge( $urls, (array) $entry[1] );
			}
		}
		return $urls;
	}

	private function settings(): array {
		return array(
			'cache_whitelist_query' => array( 'p', 'paged', 'cpage' ),
		);
	}

	private function path( string $hash ): string {
		return $this->root . '/' . $hash . '.html';
	}

	public function test_purge_url_removes_base_variants_and_pagination(): void {
		$base     = sha1( 'https://example.com/hello-world/' );
		$cpage    = sha1( 'https://example.com/hello-world/?cpage=2' );
		$paged    = sha1( 'https://example.com/hello-world/?paged=3' );
		$unrelated = sha1( 'https://example.com/other/' );

		file_put_contents( $this->path( $base ), 'a' );
		file_put_contents( $this->path( $cpage ), 'b' );
		file_put_contents( $this->path( $paged ), 'c' );
		file_put_contents( $this->path( $unrelated ), 'd' );

		$purger  = new Purger();
		$count   = $purger->purge_urls( array( 'https://example.com/hello-world/' ), $this->settings() );

		$this->assertGreaterThanOrEqual( 3, $count );
		$this->assertFileDoesNotExist( $this->path( $base ) );
		$this->assertFileDoesNotExist( $this->path( $cpage ) );
		$this->assertFileDoesNotExist( $this->path( $paged ) );
		$this->assertFileExists( $this->path( $unrelated ) );
	}

	public function test_purge_url_removes_compound_query_variants_without_purging_home(): void {
		$settings = array( 'cache_whitelist_query' => array( 'p', 'cat', 'paged', 'cpage' ) );
		$hash_for = static function ( string $path, array $query ) use ( $settings ): string {
			return sha1(
				Vary::hashKey(
					$settings,
					array(
						'scheme'  => 'https',
						'host'    => 'example.com',
						'path'    => $path,
						'method'  => 'GET',
						'ua'      => '',
						'query'   => $query,
						'cookies' => array(),
					)
				)
			);
		};
		$post     = $hash_for( '/', array( 'p' => '42' ) );
		$cpage2   = $hash_for( '/', array( 'p' => '42', 'cpage' => '2' ) );
		$cpage3   = $hash_for( '/', array( 'p' => '42', 'cpage' => '3' ) );
		$cat      = $hash_for( '/', array( 'cat' => '1' ) );
		$catpage  = $hash_for( '/', array( 'cat' => '1', 'paged' => '2' ) );
		$home     = $hash_for( '/', array() );

		foreach ( array( $post, $cpage2, $cpage3, $cat, $catpage, $home ) as $hash ) {
			file_put_contents( $this->path( $hash ), 'x' );
		}

		$purger = new Purger();
		$purger->purge_urls( array( 'https://example.com/?p=42' ), $settings );

		$this->assertFileDoesNotExist( $this->path( $post ) );
		$this->assertFileDoesNotExist( $this->path( $cpage2 ) );
		$this->assertFileDoesNotExist( $this->path( $cpage3 ) );
		$this->assertFileExists( $this->path( $home ) );

		$purger->purge_urls( array( 'https://example.com/?cat=1' ), $settings );
		$this->assertFileDoesNotExist( $this->path( $cat ) );
		$this->assertFileDoesNotExist( $this->path( $catpage ) );
		$this->assertFileExists( $this->path( $home ) );
	}

	public function test_purge_urls_report_counts_urls_files_and_missing_urls(): void {
		$url      = 'https://example.com/hello-world/';
		$base     = sha1( $url );
		$missing  = 'https://example.com/never-cached/';
		file_put_contents( $this->path( $base ), 'x' );
		file_put_contents( $this->path( $base ) . '.gz', 'x' );

		$purger = new Purger();
		$report = $purger->purge_urls_report( array( $url, $missing ), $this->settings() );

		$this->assertSame( 2, $report['urls'] );
		$this->assertSame( 2, $report['files'] );
		$this->assertSame( array( $missing ), $report['missing'] );
		$this->assertSame( 0, $purger->purge_urls( array( $url ), $this->settings() ) );
		}

	public function test_purge_url_removes_vary_siblings(): void {
		$base     = sha1( 'https://example.com/hello-world/' );
		$sibling  = $base . '.vary-' . sha1( 'mobile' ) . '.html';

		file_put_contents( $this->root . '/' . $sibling, 'x' );

		$purger = new Purger();
		$purger->purge_urls( array( 'https://example.com/hello-world/' ), $this->settings() );
		$this->assertFileDoesNotExist( $this->root . '/' . $sibling );
	}

	public function test_full_purge_keeps_config(): void {
		file_put_contents( $this->root . '/a.html', 'x' );
		@mkdir( Vary::cacheRoot() . '/combined', 0755, true );
		file_put_contents( Vary::cacheRoot() . '/combined/abc.css', 'body{}' );
		file_put_contents( Vary::cacheRoot() . '/combined/def.js', 'var x=1;' );
		file_put_contents( Vary::cacheRoot() . '/config.php', "<?php return array();\n" );

		$purger = new Purger();
		$purger->purge_all();

		$this->assertFileDoesNotExist( $this->root . '/a.html' );
		$this->assertFileDoesNotExist( Vary::cacheRoot() . '/combined/abc.css' );
		$this->assertFileDoesNotExist( Vary::cacheRoot() . '/combined/def.js' );
		$this->assertFileExists( Vary::cacheRoot() . '/config.php' );
	}

	public function test_invalid_url_is_ignored(): void {
		$purger = new Purger();
		$this->assertSame( 0, $purger->purge_urls( array( 'not a url' ), $this->settings() ) );
	}

	public function test_purge_prefix_rejects_traversal(): void {
		$purger = new Purger();

		// `..` anywhere and leading slashes must be refused (0, no files touched).
		$this->assertSame( 0, $purger->purge_prefix( '..' ) );
		$this->assertSame( 0, $purger->purge_prefix( '../' ) );
		$this->assertSame( 0, $purger->purge_prefix( 'a/../b' ) );
		$this->assertSame( 0, $purger->purge_prefix( '/etc' ) );

		// A harmless prefix still works (paths are relative to the cache root).
		$base = Vary::cacheRoot();
		mkdir( $base . '/p', 0755, true );
		file_put_contents( $base . '/p/a.html', 'x' );
		$this->assertSame( 1, $purger->purge_prefix( 'p' ) );
	}

	public function test_purge_regex_rejects_invalid_pattern_without_fatal(): void {
		$purger = new Purger();
		// "Unknown modifier" → @preg_match guard must bail out returning 0.
		$this->assertSame( 0, $purger->purge_regex( '/foo]' ) );
	}

	public function test_unpublish_transition_queues_permalink_feed_home_and_terms(): void {
		$post  = (object) array( 'ID' => 42 );
		$purger = new Purger();

		$purger->on_transition_post_status( 'draft', 'publish', $post );

		$urls = $this->queued_urls();
		$this->assertContains( 'https://example.com/hello-world/', $urls );
		$this->assertContains( 'https://example.com/hello-world/feed/', $urls );
		$this->assertContains( 'https://example.com', $urls );
		$this->assertContains( 'https://example.com/category/uncategorized/', $urls );
		$this->assertContains( 'https://example.com/category/uncategorized/feed/', $urls );
	}

	public function test_save_post_includes_feed_and_skips_revisions(): void {
		$purger = new Purger();

		// Revisions/autosaves must not purge.
		$GLOBALS['cosmic_test_wp']['is_revision'] = true;
		$purger->on_save_post( 42, (object) array( 'ID' => 42 ) );
		$this->assertSame( array(), $this->queued_urls() );

		$pending = new \ReflectionProperty( Purger::class, 'pending' );
		$pending->setAccessible( true );
		$pending->setValue( null, array() );

		// A real published save purges permalink + feed.
		$GLOBALS['cosmic_test_wp']['is_revision'] = false;
		$purger->on_save_post( 42, (object) array( 'ID' => 42 ) );
		$this->assertContains( 'https://example.com/hello-world/feed/', $this->queued_urls() );
	}

	public function test_save_post_queues_tags_author_and_date_archives(): void {
		$purger = new Purger();
		$purger->on_save_post( 42, (object) array( 'ID' => 42 ) );

		$urls = $this->queued_urls();
		$this->assertContains( 'https://example.com/tag/news/', $urls );
		$this->assertContains( 'https://example.com/tag/news/feed/', $urls );
		$this->assertContains( 'https://example.com/author/rusty/', $urls );
		$this->assertContains( 'https://example.com/2026/', $urls );
		$this->assertContains( 'https://example.com/2026/08/', $urls );
		$this->assertContains( 'https://example.com/2026/08/15/', $urls );
	}

	public function test_save_post_queues_paginated_home(): void {
		$purger = new Purger();
		$purger->on_save_post( 42, (object) array( 'ID' => 42 ) );

		$urls = $this->queued_urls();
		$this->assertContains( 'https://example.com?paged=2', $urls );
		$this->assertContains( 'https://example.com?paged=10', $urls );
	}

	public function test_comment_change_queues_cpage_variant(): void {
		$purger = new Purger();

		$purger->on_comment_change( 7, 'approved' );

		$urls = $this->queued_urls();
		$this->assertContains( 'https://example.com/hello-world/?cpage=2', $urls );
	}

	public function test_publish_transition_queues_posts_page_and_pretty_variants(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_for_posts', 7 );
		update_option( 'page_on_front', 6 );

		$purger = new Purger();
		$purger->on_transition_post_status( 'publish', 'future', (object) array( 'ID' => 42 ) );

		$urls = $this->queued_urls();
		$this->assertContains( 'https://example.com/hello-world/', $urls );
		$this->assertContains( 'https://example.com/articoli/', $urls );
		$this->assertContains( 'https://example.com/articoli/page/2/', $urls );
		$this->assertContains( 'https://example.com/articoli/page/10/', $urls );
	}

	public function test_draft_to_publish_transition_queues_permalink(): void {
		$purger = new Purger();
		$purger->on_transition_post_status( 'publish', 'draft', (object) array( 'ID' => 42 ) );

		$this->assertContains( 'https://example.com/hello-world/', $this->queued_urls() );
	}

	public function test_publish_future_post_hook_queues_permalink(): void {
		$purger = new Purger();
		$purger->on_future_publish( 42 );

		$this->assertContains( 'https://example.com/hello-world/', $this->queued_urls() );
	}

	public function test_purge_url_removes_pretty_pagination_siblings(): void {
		$base = sha1( 'https://example.com/articoli/' );
		$page = sha1( 'https://example.com/articoli/page/2/' );

		file_put_contents( $this->path( $base ), 'a' );
		file_put_contents( $this->path( $page ), 'b' );

		$purger = new Purger();
		$count  = $purger->purge_urls( array( 'https://example.com/articoli/' ), $this->settings() );

		$this->assertGreaterThanOrEqual( 2, $count );
		$this->assertFileDoesNotExist( $this->path( $base ) );
		$this->assertFileDoesNotExist( $this->path( $page ) );
	}

	public function test_save_post_includes_custom_taxonomy_and_cpt_archive(): void {
		$GLOBALS['cosmic_test_wp']['post_type']    = 'bottle';
		$GLOBALS['cosmic_test_wp']['taxonomies']   = array( 'category', 'genre' );
		$GLOBALS['cosmic_test_wp']['archive_link'] = 'https://example.com/bottles/';

		$purger = new Purger();
		$purger->on_save_post( 42, (object) array( 'ID' => 42 ) );

		$urls = $this->queued_urls();
		$this->assertContains( 'https://example.com/genre/sci-fi/', $urls );
		$this->assertContains( 'https://example.com/bottles/', $urls );
		$this->assertContains( 'https://example.com/bottles/page/2/', $urls );
	}

	public function test_reading_settings_change_purges_all(): void {
		file_put_contents( $this->root . '/a.html', 'x' );

		$purger = new Purger();
		$purger->on_reading_change( 'posts', 'page' );

		$this->assertFileDoesNotExist( $this->root . '/a.html' );
	}

	public function test_customize_save_purges_all(): void {
		file_put_contents( $this->root . '/a.html', 'x' );

		$purger = new Purger();
		$purger->on_customize_save();

		$this->assertFileDoesNotExist( $this->root . '/a.html' );
	}

	public function test_edit_attachment_queues_parent_post(): void {
		$GLOBALS['cosmic_test_wp']['attachment_parent'] = 42;

		$purger = new Purger();
		$purger->on_edit_attachment( 99 );

		$this->assertContains( 'https://example.com/hello-world/', $this->queued_urls() );
	}
	public function test_purge_url_removes_vary_siblings_of_pagination_variants(): void {
		$base     = sha1( 'https://example.com/articoli/' );
		$page2    = sha1( 'https://example.com/articoli/page/2/' );
		$paged3   = sha1( 'https://example.com/articoli/?paged=3' );
		$vary     = '.vary-' . sha1( 'mobile' ) . '.html';
		$vary_gz  = $vary . '.gz';

		file_put_contents( $this->root . '/' . $base . $vary, 'base-mobile' );
		file_put_contents( $this->root . '/' . $page2 . $vary, 'page2-mobile' );
		file_put_contents( $this->root . '/' . $page2 . $vary_gz, 'page2-mobile-gz' );
		file_put_contents( $this->root . '/' . $paged3 . $vary, 'paged3-mobile' );

		$purger = new Purger();
		$purger->purge_urls( array( 'https://example.com/articoli/' ), $this->settings() );

		foreach ( array( $base . $vary, $page2 . $vary, $page2 . $vary_gz, $paged3 . $vary ) as $sibling ) {
			$this->assertFileDoesNotExist( $this->root . '/' . $sibling );
		}
	}

	public function test_purge_url_normalizes_trailing_slash(): void {
		$with    = sha1( 'https://example.com/foo/' );
		$without = sha1( 'https://example.com/foo' );
		$paged   = sha1( 'https://example.com/foo/page/2/' );

		file_put_contents( $this->path( $with ), 'a' );
		file_put_contents( $this->path( $without ), 'b' );
		file_put_contents( $this->path( $paged ), 'c' );

		$purger = new Purger();
		$purger->purge_urls( array( 'https://example.com/foo' ), $this->settings() );

		$this->assertFileDoesNotExist( $this->path( $with ) );
		$this->assertFileDoesNotExist( $this->path( $without ) );
		$this->assertFileDoesNotExist( $this->path( $paged ) );

		file_put_contents( $this->path( $without ), 'b' );
		$purger->purge_urls( array( 'https://example.com/foo/' ), $this->settings() );
		$this->assertFileDoesNotExist( $this->path( $without ) );
	}

	public function test_purge_url_supports_host_port_and_ipv6(): void {
		$settings = $this->settings();
		$env      = static function ( string $host, string $path ) use ( $settings ): array {
			return array(
				'scheme'  => 'https',
				'host'    => $host,
				'path'    => $path,
				'method'  => 'GET',
				'ua'      => '',
				'query'   => array(),
				'cookies' => array(),
			);
		};

		$port_file = Vary::resolveFile( $settings, $env( 'example.com_8443', '/foo/' ), 0 );
		$ipv6_file = Vary::resolveFile( $settings, $env( '[2001-db8--1]_8443', '/foo/' ), 0 );
		@mkdir( dirname( $port_file ), 0755, true );
		@mkdir( dirname( $ipv6_file ), 0755, true );
		file_put_contents( $port_file, 'port' );
		file_put_contents( $ipv6_file, 'ipv6' );

		$purger = new Purger();
		$purger->purge_urls( array( 'https://example.com:8443/foo/' ), $settings );
		$this->assertFileDoesNotExist( $port_file );

		$purger->purge_urls( array( 'https://[2001:db8::1]:8443/foo/' ), $settings );
		$this->assertFileDoesNotExist( $ipv6_file );
	}

	public function test_register_hooks_includes_missing_invalidation_events(): void {
		GLOBALS_actions_clear();
		$purger = new Purger();
		$purger->register_hooks();
		$store = \GLOBALS_actions_store();

		foreach ( array( 'upgrader_process_complete', 'profile_update', 'user_register', 'deleted_user', 'updated_option', 'added_option', 'deleted_option', 'edit_comment', 'delete_comment', 'edit_terms', 'pre_delete_term' ) as $hook ) {
			$this->assertArrayHasKey( $hook, $store, "missing hook {$hook}" );
		}
		$this->assertTrue( has_filter( 'wp_insert_post_data' ) );
	}

	public function test_upgrader_user_and_widget_changes_purge_all(): void {
		$purger = new Purger();

		file_put_contents( $this->path( 'a' ), 'x' );
		$purger->on_upgrader_process_complete();
		$this->assertFileDoesNotExist( $this->path( 'a' ) );

		file_put_contents( $this->path( 'b' ), 'x' );
		$purger->on_user_change( 5 );
		$this->assertFileDoesNotExist( $this->path( 'b' ) );

		file_put_contents( $this->path( 'c' ), 'x' );
		$purger->on_option_change( 'blogname', 'old', 'new' );
		$this->assertFileExists( $this->path( 'c' ) );

		$purger->on_option_change( 'widget_text', array(), array() );
		$this->assertFileDoesNotExist( $this->path( 'c' ) );
	}

	public function test_before_post_update_queues_old_permalink_and_terms(): void {
		$GLOBALS['cosmic_test_wp']['permalinks'][42] = 'https://example.com/old-slug/';

		$purger = new Purger();
		$purger->on_before_post_update( array(), array( 'ID' => 42 ) );

		$urls = $this->queued_urls();
		$this->assertContains( 'https://example.com/old-slug/', $urls );
		$this->assertContains( 'https://example.com/category/uncategorized/', $urls );

		$GLOBALS['cosmic_test_wp']['permalinks'][42] = 'https://example.com/new-slug/';
		$purger->on_save_post( 42, (object) array( 'ID' => 42 ) );
		$urls = $this->queued_urls();
		$this->assertContains( 'https://example.com/old-slug/', $urls );
		$this->assertContains( 'https://example.com/new-slug/', $urls );
	}

	public function test_term_slug_change_and_deletion_queue_old_archives(): void {
		$term          = new \stdClass();
		$term->term_id = 9;
		$term->slug    = 'old-slug';
		$GLOBALS['cosmic_test_wp']['term_objects'][9]     = $term;
		$GLOBALS['cosmic_test_wp']['term_links']['old-slug'] = 'https://example.com/category/old-slug/';

		$purger = new Purger();
		$purger->on_before_term_update( 9, 'category' );
		$this->assertContains( 'https://example.com/category/old-slug/', $this->queued_urls() );

		$pending = new \ReflectionProperty( Purger::class, 'pending' );
		$pending->setAccessible( true );
		$pending->setValue( null, array() );

		$deleted           = new \stdClass();
		$deleted->term_id  = 9;
		$deleted->slug     = 'old-slug';
		$purger->on_term_delete( 9, 1, 'category', $deleted );
		$this->assertContains( 'https://example.com/category/old-slug/', $this->queued_urls() );
	}

	public function test_every_purge_advances_generation(): void {
		$disk = \CosmicCache\Cache\Storage\Disk::class;
		$purger = new Purger();

		$before = $disk::generation();
		$purger->purge_all();
		$after_all = $disk::generation();
		$this->assertGreaterThan( $before, $after_all );

		$purger->purge_urls( array( 'https://example.com/hello-world/' ), $this->settings() );
		$after_url = $disk::generation();
		$this->assertGreaterThan( $after_all, $after_url );

		$purger->purge_prefix( 'https', $this->settings() );
		$after_prefix = $disk::generation();
		$this->assertGreaterThan( $after_url, $after_prefix );

		$purger->purge_regex( '#/x/#' );
		$this->assertGreaterThan( $after_prefix, $disk::generation() );
	}

	public function test_pagination_limits_are_filterable(): void {
		add_filter(
			'cosmic_cache_purge_path_limit',
			static function () {
				return 12;
			}
		);
		add_filter(
			'cosmic_cache_purge_query_limit',
			static function () {
				return 105;
			}
		);
		try {
			$base  = sha1( 'https://example.com/articoli/' );
			$p11   = sha1( 'https://example.com/articoli/page/11/' );
			$p13   = sha1( 'https://example.com/articoli/page/13/' );
			$q101  = sha1( 'https://example.com/articoli/?paged=101' );
			$q106  = sha1( 'https://example.com/articoli/?paged=106' );
			file_put_contents( $this->path( $base ), 'a' );
			file_put_contents( $this->path( $p11 ), 'b' );
			file_put_contents( $this->path( $p13 ), 'c' );
			file_put_contents( $this->path( $q101 ), 'd' );
			file_put_contents( $this->path( $q106 ), 'e' );

			$purger = new Purger();
			$purger->purge_urls( array( 'https://example.com/articoli/' ), $this->settings() );

			$this->assertFileDoesNotExist( $this->path( $p11 ) );
			$this->assertFileExists( $this->path( $p13 ) );
			$this->assertFileDoesNotExist( $this->path( $q101 ) );
			$this->assertFileExists( $this->path( $q106 ) );
		} finally {
			GLOBALS_filters_clear();
		}
	}
}
}
