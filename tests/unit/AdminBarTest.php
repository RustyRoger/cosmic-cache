<?php
/**
 * Admin-bar purge PRG/POST and notice tests (UI-H3, F-14).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests {

	use CosmicCache\Cache\Purger;
	use CosmicCache\Cache\Vary;
	use CosmicCache\Config;
	use PHPUnit\Framework\TestCase;

	class AdminBarTest extends TestCase {

		/** @var string */
		private $root;

		/** @var array<string,mixed> */
		private $server;
		/** @var array<string,mixed> */
		private $post;
		/** @var array<string,mixed> */
		private $get;

		protected function setUp(): void {
			$this->root = Vary::cacheRoot() . '/https/example.com';
			@mkdir( $this->root, 0755, true );
			$GLOBALS['cosmic_test_options']      = array(
				Config::OPTION_KEY => array( 'show_admin_bar_button' => true ),
			);
			$GLOBALS['cosmic_test_transients']   = array();
			$GLOBALS['cosmic_test_user_can']     = true;
			$GLOBALS['cosmic_test_user_id']      = 1;
			$GLOBALS['cosmic_test_user_logged_in'] = true;
			$GLOBALS['cosmic_test_referer']      = 'https://example.com/wp-admin/index.php';
			$this->server                        = $_SERVER;
			$this->post                          = $_POST;
			$this->get                           = $_GET;
			$_SERVER['REQUEST_METHOD']           = 'POST';
			$_POST                               = array();
			$_GET                                = array();
		}

		protected function tearDown(): void {
			$_SERVER = $this->server;
			$_POST   = $this->post;
			$_GET    = $this->get;
			unset( $GLOBALS['cosmic_test_referer'] );
			unset( $GLOBALS['cosmic_test_user_logged_in'] );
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

		public function test_admin_bar_node_is_post_form_with_nonce_and_confirmation(): void {
			GLOBALS_actions_clear();
			$purger = new Purger();
			$purger->register_admin_bar();
			$store = \GLOBALS_actions_store();
			$this->assertArrayHasKey( 'admin_bar_menu', $store );
			$this->assertArrayHasKey( 'admin_post_cosmic_purge_all', $store );
			$this->assertArrayNotHasKey( 'admin_init', $store );

			$bar = new class() {
				/** @var array<string,mixed>|null */
				public $node = null;
				public function add_node( $args ) {
					$this->node = $args;
				}
			};
			$purger->render_admin_bar_node( $bar );

			$this->assertIsArray( $bar->node );
			$this->assertSame( 'cosmic-cache-clear', $bar->node['id'] );
			$this->assertFalse( $bar->node['href'] );
			$title = (string) $bar->node['title'];
			$this->assertStringContainsString( '<form method="post"', $title );
			$this->assertStringContainsString( 'action="https://example.com/wp-admin/admin-post.php"', $title );
			$this->assertStringContainsString( 'name="action" value="cosmic_purge_all"', $title );
			$this->assertStringContainsString( 'name="_wpnonce" value="' . wp_create_nonce( 'cosmic_cache_admin' ) . '"', $title );
			$this->assertStringContainsString( 'window.confirm(', $title );
			$this->assertStringContainsString( 'Purge the entire cache? Visitors will hit a cold cache.', $title );
			$this->assertStringContainsString( 'Clear cache', $title );
		}

		public function test_post_purges_once_redirects_and_sets_success_notice(): void {
			file_put_contents( $this->root . '/a.html', 'x' );
			$_POST['_wpnonce'] = wp_create_nonce( 'cosmic_cache_admin' );

			$location = null;
			try {
				( new Purger() )->handle_admin_bar_purge();
				$this->fail( 'Expected redirect' );
			} catch ( \CosmicRedirectException $e ) {
				$location = $e->location;
			}

			$this->assertSame( 'https://example.com/wp-admin/index.php', $location );
			$this->assertFileDoesNotExist( $this->root . '/a.html' );
			$notice = get_transient( 'cosmic_cache_admin_notice' );
			$this->assertIsArray( $notice );
			$this->assertSame( 'success', $notice['type'] );
			$this->assertStringContainsString( 'Cache purged (1 file removed).', $notice['message'] );

			// The next render consumes the notice once.
			ob_start();
			( new \CosmicCache\Admin\Notice() )->render();
			$out = (string) ob_get_clean();
			$this->assertStringContainsString( 'notice-success', $out );
			$this->assertStringContainsString( 'Cache purged (1 file removed).', $out );
			$this->assertFalse( get_transient( 'cosmic_cache_admin_notice' ) );
		}

		public function test_get_request_never_purges_and_reports_error(): void {
			file_put_contents( $this->root . '/a.html', 'x' );
			$_SERVER['REQUEST_METHOD'] = 'GET';

			try {
				( new Purger() )->handle_admin_bar_purge();
				$this->fail( 'Expected redirect' );
			} catch ( \CosmicRedirectException $e ) {
				$this->assertSame( 'https://example.com/wp-admin/index.php', $e->location );
			}

			$this->assertFileExists( $this->root . '/a.html' );
			$notice = get_transient( 'cosmic_cache_admin_notice' );
			$this->assertSame( 'error', $notice['type'] );
			$this->assertStringContainsString( 'requires a POST request', $notice['message'] );
		}

		public function test_invalid_nonce_never_purges_and_reports_error(): void {
			file_put_contents( $this->root . '/a.html', 'x' );
			$_POST['_wpnonce'] = 'bad-nonce';

			try {
				( new Purger() )->handle_admin_bar_purge();
				$this->fail( 'Expected redirect' );
			} catch ( \CosmicRedirectException $e ) {
				$this->assertSame( 'https://example.com/wp-admin/index.php', $e->location );
			}

			$this->assertFileExists( $this->root . '/a.html' );
			$notice = get_transient( 'cosmic_cache_admin_notice' );
			$this->assertSame( 'error', $notice['type'] );
			$this->assertStringContainsString( 'security check failed', $notice['message'] );
		}

		public function test_missing_capability_dies_with_403(): void {
			file_put_contents( $this->root . '/a.html', 'x' );
			$GLOBALS['cosmic_test_user_can'] = false;

			try {
				( new Purger() )->handle_admin_bar_purge();
				$this->fail( 'Expected wp_die' );
			} catch ( \CosmicWpDieException $e ) {
				$this->assertSame( 403, $e->args['response'] ?? 0 );
			}

			$this->assertFileExists( $this->root . '/a.html' );
		}
	}
}
