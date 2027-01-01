<?php
/**
 * Uninstall cleanup regression tests (LC-11): .htaccess block, WP_CACHE line,
 * cache root ownership/multisite safety and per-site option cleanup.
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests { // phpcs:ignore

	use PHPUnit\Framework\TestCase;

	class UninstallTest extends TestCase {

		private function runUninstall( string $cache_root, bool $multisite = false, array $sites = array() ): void {
			if ( ! defined( 'COSMIC_CACHE_DIR' ) ) {
				define( 'COSMIC_CACHE_DIR', $cache_root );
			}
			if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
				define( 'WP_UNINSTALL_PLUGIN', 'cosmic-cache/cosmic-cache.php' );
			}
			$GLOBALS['cosmic_test_multisite']       = $multisite;
			$GLOBALS['cosmic_test_current_blog_id'] = 1;
			$GLOBALS['cosmic_test_sites']           = $sites;
			$GLOBALS['cosmic_test_switched_blogs']  = array();
			include dirname( __DIR__, 2 ) . '/uninstall.php';
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_uninstall_cleans_htaccess_wp_config_options_and_owned_cache(): void {
			$base   = sys_get_temp_dir() . '/cosmic-uninst-' . bin2hex( random_bytes( 4 ) );
			$root   = $base . '/cache';
			mkdir( $root . '/https/example.com', 0755, true );
			file_put_contents( $root . '/.htaccess', "# Cosmic Cache: never serve the cache root directly.\n" );
			file_put_contents( $root . '/https/example.com/index.html', 'cached' );
			$htaccess_original = "# BEGIN WordPress\nRewriteEngine On\n# END WordPress\n";
			file_put_contents(
				ABSPATH . '.htaccess',
				$htaccess_original . "\n# BEGIN Cosmic Cache\nrules\n# END Cosmic Cache\n"
			);
			$wp_config = "<?php\n"
				. "define( 'WP_CACHE', true ); // Added by Cosmic Cache\n"
				. "define( 'OPERATOR_SETTING', true );\n";
			file_put_contents( ABSPATH . 'wp-config.php', $wp_config );
			$GLOBALS['cosmic_test_options'] = array(
				'cosmic_cache_settings'       => array( 'enabled' => true ),
				'cosmic_cache_schema_version' => 1,
				'cosmic_cache_plugin_version' => '1.1.4',
			);
			$GLOBALS['cosmic_test_transients'] = array( 'cosmic_cache_notice' => 'x' );
			$GLOBALS['cosmic_test_cron']       = array( 'cosmic_cache_cleanup' => 123 );

			try {
				$this->runUninstall( $root );

				$this->assertDirectoryDoesNotExist( $root );
				$htaccess = (string) file_get_contents( ABSPATH . '.htaccess' );
				$this->assertStringNotContainsString( '# BEGIN Cosmic Cache', $htaccess );
				$this->assertStringContainsString( 'RewriteEngine On', $htaccess );
				$config = (string) file_get_contents( ABSPATH . 'wp-config.php' );
				$this->assertStringNotContainsString( 'Added by Cosmic Cache', $config );
				$this->assertStringContainsString( "define( 'OPERATOR_SETTING', true );", $config );
				$this->assertArrayNotHasKey( 'cosmic_cache_settings', $GLOBALS['cosmic_test_options'] );
				$this->assertArrayNotHasKey( 'cosmic_cache_schema_version', $GLOBALS['cosmic_test_options'] );
				$this->assertArrayNotHasKey( 'cosmic_cache_notice', $GLOBALS['cosmic_test_transients'] );
				$this->assertArrayNotHasKey( 'cosmic_cache_cleanup', $GLOBALS['cosmic_test_cron'] );
			} finally {
				@unlink( ABSPATH . '.htaccess' );
				@unlink( ABSPATH . 'wp-config.php' );
				foreach ( array( $root . '/https/example.com/index.html', $root . '/https/example.com', $root . '/https', $root . '/.htaccess', $root, $base ) as $path ) {
					is_dir( $path ) ? @rmdir( $path ) : @unlink( $path );
				}
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_uninstall_does_not_delete_unowned_or_unsupported_multisite_cache_root(): void {
			$base = sys_get_temp_dir() . '/cosmic-uninst-' . bin2hex( random_bytes( 4 ) );
			$root = $base . '/cache';
			mkdir( $root, 0755, true );
			file_put_contents( $root . '/.htaccess', "# Cosmic Cache: never serve the cache root directly.\n" );
			file_put_contents( $root . '/keep.html', 'cached' );
			$GLOBALS['cosmic_test_options'] = array( 'cosmic_cache_settings' => array() );
			$GLOBALS['cosmic_test_transients'] = array();
			$GLOBALS['cosmic_test_cron']       = array();

			try {
				$this->runUninstall( $root, true, array( 1, 2 ) );
				// Unsupported multisite: shared root is left untouched, but
				// every other site's options/transients/cron are cleaned.
				$this->assertFileExists( $root . '/keep.html' );
				$this->assertArrayNotHasKey( 'cosmic_cache_settings', $GLOBALS['cosmic_test_options'] );
				$this->assertContains( 2, $GLOBALS['cosmic_test_switched_blogs'] );
			} finally {
				@unlink( $root . '/keep.html' );
				@unlink( $root . '/.htaccess' );
				@rmdir( $root );
				@rmdir( $base );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_uninstall_flushes_apcu_object_cache_namespace_before_removing_dropin(): void {
			if ( ! cosmic_test_has_apcu_stub() ) {
				$this->markTestSkipped( 'ext-apcu is loaded: the fake APCu store is unavailable.' );
			}
			$base = sys_get_temp_dir() . '/cosmic-uninst-' . bin2hex( random_bytes( 4 ) );
			$root = $base . '/cache';
			mkdir( $root, 0755, true );
			file_put_contents( $root . '/.htaccess', "# Cosmic Cache: never serve the cache root directly.\n" );

			$GLOBALS['table_prefix'] = 'wp_';
			$dropin                  = WP_CONTENT_DIR . '/object-cache.php';
			@mkdir( WP_CONTENT_DIR, 0777, true );
			file_put_contents(
				$dropin,
				"<?php\n/* COSMIC_CACHE_GENERATED */\n\$cosmic_config = array (\n"
				. "  'backend' => 'apcu',\n  'prefix' => 'cosmic_v2_old',\n"
				. "  'host' => '127.0.0.1',\n  'port' => 6379,\n"
				. "  'database' => 0,\n  'timeout' => 0.2,\n);\n"
			);
			$current = 'cosmic_v2_' . substr( md5( 'wp|wp_' ), 0, 16 );
			$GLOBALS['cosmic_test_apcu_enabled'] = true;
			$GLOBALS['cosmic_test_apcu_store']   = array(
				'cosmic_v2_old:1:g:k'  => array( 'value' => 'old', 'expire' => 0 ),
				$current . ':1:g:k'    => array( 'value' => 'cur', 'expire' => 0 ),
				'cosmic_wp:1:g:k'      => array( 'value' => 'legacy', 'expire' => 0 ),
				'cosmic_v2_old2:1:g:k' => array( 'value' => 'neighbor', 'expire' => 0 ),
			);
			$GLOBALS['cosmic_test_options'] = array(
				'cosmic_cache_settings' => array(
					'object_cache_enabled' => true,
					'object_cache_backend' => 'apcu',
					'object_cache_prefix'  => '',
				),
			);
			$GLOBALS['cosmic_test_transients'] = array();
			$GLOBALS['cosmic_test_cron']       = array();

			try {
				$this->runUninstall( $root );
				$this->assertFileDoesNotExist( $dropin );
				$this->assertDirectoryDoesNotExist( $root );
				$this->assertSame(
					array( 'cosmic_v2_old2:1:g:k' => array( 'value' => 'neighbor', 'expire' => 0 ) ),
					$GLOBALS['cosmic_test_apcu_store']
				);
			} finally {
				@unlink( $dropin );
				$GLOBALS['cosmic_test_apcu_enabled'] = false;
				$GLOBALS['cosmic_test_apcu_store']   = array();
				$GLOBALS['cosmic_test_apcu_ttls']    = array();
				@rmdir( $base );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_uninstall_skips_cache_root_without_cosmic_marker(): void {
			$base = sys_get_temp_dir() . '/cosmic-uninst-' . bin2hex( random_bytes( 4 ) );
			$root = $base . '/cache';
			mkdir( $root, 0755, true );
			file_put_contents( $root . '/foreign.html', 'not ours' );
			$GLOBALS['cosmic_test_options'] = array();
			$GLOBALS['cosmic_test_transients'] = array();
			$GLOBALS['cosmic_test_cron']       = array();

			try {
				$this->runUninstall( $root );
				$this->assertFileExists( $root . '/foreign.html' );
			} finally {
				@unlink( $root . '/foreign.html' );
				@rmdir( $root );
				@rmdir( $base );
			}
		}
	}
}
