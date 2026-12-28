<?php
/**
 * PageCache fail-open tests: a throwing settings or HTML-stage filter must
 * never 500 a request — capture() and maybe_start_buffer() degrade to serving
 * WordPress normally (SPEC §7, production audit A5).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests { // phpcs:ignore

	use CosmicCache\Cache\PageCache;
	use PHPUnit\Framework\TestCase;

	class PageCacheTest extends TestCase {

		/**
		 * @var array<string,mixed>
		 */
		private $server;

		protected function setUp(): void {
			GLOBALS_filters_clear();
			$this->server = $_SERVER;
			$_SERVER['HTTP_HOST']    = 'example.com';
			$_SERVER['REQUEST_URI']  = '/';
			$_SERVER['REQUEST_METHOD'] = 'GET';
		}

		protected function tearDown(): void {
			$_SERVER = $this->server;
			GLOBALS_filters_clear();
		}

		public function test_capture_returns_html_when_a_stage_filter_throws(): void {
			add_filter(
				'cosmic_cache_html_stage_cleanup',
				static function () {
					throw new \RuntimeException( 'boom' );
				}
			);

			$html = '<p>hello world</p>';
			$this->assertSame( $html, ( new PageCache() )->capture( $html ) );
		}

		public function test_maybe_start_buffer_survives_a_throwing_settings_filter(): void {
			add_filter(
				'cosmic_cache_settings',
				static function () {
					throw new \RuntimeException( 'boom' );
				}
			);

			$level = ob_get_level();
			( new PageCache() )->maybe_start_buffer();

			// No buffer was opened (the throw happened before ob_start) and the
			// request did not fatal.
			$this->assertSame( $level, ob_get_level() );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_capture_does_not_store_non_200_or_redirect_responses(): void {
			$cache = new PageCache();
			$file  = \CosmicCache\Cache\Vary::resolveFile(
				\CosmicCache\Config::runtime(),
				\CosmicCache\Cache\Vary::requestEnv(),
				0
			);
			@unlink( $file );

			try {
				http_response_code( 403 );
				$out = $cache->capture( '<html><body>Forbidden</body></html>' );
				$this->assertStringContainsString( 'Forbidden', $out );
				$this->assertFileDoesNotExist( $file );

				http_response_code( 302 );
				$cache->capture( '<html><body>Redirect</body></html>' );
				$this->assertFileDoesNotExist( $file );

				http_response_code( 200 );
				$cache->capture( '<html><body>OK page</body></html>' );
				$this->assertFileExists( $file );
			} finally {
				http_response_code( 200 );
				@unlink( $file );
				@unlink( $file . '.gz' );
				@unlink( $file . '.br' );
			}
		}
	}
}