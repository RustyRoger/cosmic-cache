<?php
/**
 * AJAX purge controller tests: authorize guards, counts and missing URLs
 * (WS-3 UI-M6/F-06).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests {


	use CosmicCache\Admin\PurgeController;
	use CosmicCache\Cache\Vary;
	use CosmicCache\Config;
	use CosmicCache\Cache\Purger;
	use CosmicCache\Plugin;
	use PHPUnit\Framework\TestCase;

	class PurgeControllerTest extends TestCase {

		/** @var string */
		private $root;

		/** @var array<string,mixed> */
		private $post;

		protected function setUp(): void {
			$this->root = Vary::cacheRoot() . '/https/example.com';
			@mkdir( $this->root, 0755, true );
			$this->post = $_POST;
			$_POST      = array();
			$GLOBALS['cosmic_test_options']    = array( Config::OPTION_KEY => array( 'enabled' => true ) );
			$GLOBALS['cosmic_test_user_can']   = true;
			$plugin = Plugin::instance();
			$prop   = new \ReflectionProperty( Plugin::class, 'purger' );
			$prop->setAccessible( true );
			$prop->setValue( $plugin, new Purger() );
		}

		protected function tearDown(): void {
			$_POST = $this->post;
			$base  = Vary::cacheRoot();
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

		private function call( callable $fn ): \CosmicJsonResponseException {
			try {
				$fn();
			} catch ( \CosmicJsonResponseException $e ) {
				return $e;
			}
			$this->fail( 'Expected a JSON response' );
		}

		public function test_authorize_rejects_missing_capability_and_bad_nonce(): void {
			$controller = new PurgeController();

			$GLOBALS['cosmic_test_user_can'] = false;
			$response = $this->call( static function () use ( $controller ) {
				$controller->purge_all();
			} );
			$this->assertFalse( $response->success );
			$this->assertSame( 403, $response->status );
			$this->assertSame( 'Not allowed.', $response->data['message'] );

			$GLOBALS['cosmic_test_user_can'] = true;
			$_POST['nonce'] = 'wrong';
			$response = $this->call( static function () use ( $controller ) {
				$controller->purge_all();
			} );
			$this->assertSame( 403, $response->status );
			$this->assertSame( 'Invalid nonce.', $response->data['message'] );
		}

		public function test_purge_all_reports_plural_files_with_formatted_counts(): void {
			file_put_contents( $this->root . '/a.html', 'x' );
			file_put_contents( $this->root . '/b.html', 'x' );
			$_POST['nonce'] = wp_create_nonce( 'cosmic_cache_admin' );

			$controller = new PurgeController();
			$response   = $this->call( static function () use ( $controller ) {
				$controller->purge_all();
			} );

			$this->assertTrue( $response->success );
			$this->assertSame( 2, $response->data['files'] );
			$this->assertSame( 'Cache purged (2 files removed).', $response->data['message'] );
		}

		public function test_purge_urls_reports_urls_files_and_missing_detail(): void {
			$base = sha1( 'https://example.com/hello/' );
			file_put_contents( $this->root . '/' . $base . '.html', 'x' );
			$_POST['nonce'] = wp_create_nonce( 'cosmic_cache_admin' );
			$_POST['urls']  = "https://example.com/hello/\nhttps://example.com/missing/";

			$controller = new PurgeController();
			$response   = $this->call( static function () use ( $controller ) {
				$controller->purge_urls();
			} );

			$this->assertTrue( $response->success );
			$this->assertSame( 2, $response->data['urls'] );
			$this->assertSame( 1, $response->data['files'] );
			$this->assertSame( array( 'https://example.com/missing/' ), $response->data['missing'] );
			$this->assertSame( 'Processed 2 URLs. 1 cache file removed. 1 URL had no cached files.', $response->data['message'] );
		}

		public function test_purge_urls_requires_non_empty_list(): void {
			$controller = new PurgeController();
			$_POST['nonce'] = wp_create_nonce( 'cosmic_cache_admin' );
			$_POST['urls']  = "  \n ";

			$response = $this->call( static function () use ( $controller ) {
				$controller->purge_urls();
			} );
			$this->assertFalse( $response->success );
			$this->assertSame( 400, $response->status );
		}
	}
}
