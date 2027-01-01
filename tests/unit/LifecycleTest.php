<?php
/**
 * Lifecycle/config regression tests: first settings save (LC-1), settings
 * changes outside admin (PC-5), and save order/rollback (PC-21).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests { // phpcs:ignore

	use CosmicCache\Config;
	use CosmicCache\Plugin;
	use PHPUnit\Framework\TestCase;

	class LifecycleTest extends TestCase {

		/**
		 * Fresh temp cache root + booted plugin hooks in a child process.
		 *
		 * @return array{0:string,1:string}
		 */
		private function bootFresh(): array {
			$base = sys_get_temp_dir() . '/cosmic-life-' . bin2hex( random_bytes( 4 ) );
			$dir  = $base . '/cache';
			mkdir( $base, 0755, true );
			define( 'COSMIC_CACHE_DIR', $dir );

			$GLOBALS['cosmic_test_options']    = array(
				'cosmic_cache_schema_version' => Config::SCHEMA_VERSION,
				'cosmic_cache_plugin_version' => Config::version(),
			);
			$GLOBALS['cosmic_test_transients'] = array();
			$GLOBALS['cosmic_test_cron']       = array();
			$GLOBALS['cosmic_test_is_admin']   = false;
			$GLOBALS['cosmic_test_user_can']   = false;
			$GLOBALS['cosmic_test_user_id']    = 0;
			GLOBALS_actions_clear();

			Plugin::instance()->boot();

			return array( $base, $dir );
		}

		private function cleanup( string $base, string $dir ): void {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::CHILD_FIRST
			);
			foreach ( $it as $f ) {
				if ( $f->isLink() || ! $f->isDir() ) {
					@unlink( $f->getPathname() );
				} else {
					@rmdir( $f->getPathname() );
				}
			}
			@rmdir( $base );
			@unlink( ABSPATH . '.htaccess' );
			@unlink( WP_CONTENT_DIR . '/object-cache.php' );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_first_settings_save_runs_full_lifecycle(): void {
			list( $base, $dir ) = $this->bootFresh();

			try {
				$this->assertFalse( is_file( $dir . '/config.php' ) );
				// Warm the cache dir with a cached page that must be purged.
				$this->assertTrue( Config::ensureCacheDir() );
				mkdir( $dir . '/https/example.com', 0755, true );
				file_put_contents( $dir . '/https/example.com/index.html', 'cached' );

				// Option absent → WP calls add_option, not update_option.
				$result = update_option(
					Config::OPTION_KEY,
					array(
						'enabled'          => true,
						'ttl'              => 3600,
						'preload_enabled'  => true,
						'preload_interval' => 600,
					),
					true
				);
				$this->assertTrue( $result );

				$compiled = Config::read();
				$this->assertIsArray( $compiled );
				$this->assertTrue( $compiled['enabled'] );
				$this->assertSame( 3600, $compiled['ttl'] );

				$this->assertFileDoesNotExist( $dir . '/https/example.com/index.html' );
				$this->assertArrayHasKey( 'cosmic_cache_preload', $GLOBALS['cosmic_test_cron'] );
				$this->assertStringContainsString(
					'# BEGIN Cosmic Cache',
					(string) file_get_contents( ABSPATH . '.htaccess' )
				);
			} finally {
				$this->cleanup( $base, $dir );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_cli_settings_update_syncs_without_user_capability(): void {
			list( $base, $dir ) = $this->bootFresh();

			try {
				$GLOBALS['cosmic_test_options'][ Config::OPTION_KEY ] = array( 'enabled' => true, 'ttl' => 100 );
				$this->assertTrue( Config::compile() );
				mkdir( $dir . '/https/example.com', 0755, true );
				file_put_contents( $dir . '/https/example.com/page.html', 'stale' );

				// Simulates `wp option update cosmic_cache_settings ...`:
				// non-admin, no logged-in user, no manage_options capability.
				update_option( Config::OPTION_KEY, array( 'enabled' => true, 'ttl' => 900 ), true );

				$compiled = Config::read();
				$this->assertSame( 900, $compiled['ttl'] );
				$this->assertFileDoesNotExist( $dir . '/https/example.com/page.html' );
			} finally {
				$this->cleanup( $base, $dir );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_critical_css_changes_clear_stale_only_on_snippet_edit(): void {
			list( $base, $dir ) = $this->bootFresh();

			try {
				$GLOBALS['cosmic_test_options'][ Config::OPTION_KEY ] = array(
					'enabled'       => false,
					'critical_css'  => 'body{color:#111}',
				);
				\CosmicCache\Optimization\CriticalCSS::markStale();
				$this->assertTrue( \CosmicCache\Optimization\CriticalCSS::isStale() );

				update_option(
					Config::OPTION_KEY,
					array(
						'enabled'               => true,
						'critical_css_enabled'  => true,
						'critical_css'          => 'body{color:#111}',
						'critical_css_exclude'  => array( 'keep' ),
					),
					true
				);
				$this->assertTrue( \CosmicCache\Optimization\CriticalCSS::isStale() );

				update_option(
					Config::OPTION_KEY,
					array(
						'enabled'               => true,
						'critical_css_enabled'  => true,
						'critical_css'          => 'body{color:#333}',
						'critical_css_exclude'  => array( 'keep' ),
					),
					true
				);
				$this->assertFalse( \CosmicCache\Optimization\CriticalCSS::isStale() );
				$this->assertSame( sha1( 'body{color:#333}' ), \CosmicCache\Optimization\CriticalCSS::meta()['hash'] ?? '' );
			} finally {
				$this->cleanup( $base, $dir );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_critical_apply_and_revert_purge_once_and_consume_backup(): void {
			list( $base, $dir ) = $this->bootFresh();

			try {
				$GLOBALS['cosmic_test_options'][ Config::OPTION_KEY ] = array(
					'enabled'      => false,
					'critical_css' => 'body{color:#111}',
				);
				$this->assertTrue( Config::ensureCacheDir() );
				mkdir( $dir . '/https/example.com', 0755, true );
				file_put_contents( $dir . '/https/example.com/index.html', 'cached' );

				$purges = 0;
				add_action(
					'cosmic_cache_purged_all',
					static function () use ( &$purges ) {
						++$purges;
					}
				);

				\CosmicCache\Optimization\CriticalCSS::saveDraft(
					array(
						'css'     => 'body{color:#222}',
						'kept'    => 1,
						'dropped' => 0,
					)
				);
				$this->assertTrue( \CosmicCache\Optimization\CriticalCSS::applyDraft( Config::loadWithoutIntegrations() ) );
				$this->assertSame( 1, $purges );
				$this->assertFileDoesNotExist( $dir . '/https/example.com/index.html' );
				$this->assertSame( 'body{color:#222}', get_option( Config::OPTION_KEY )['critical_css'] );
				$this->assertSame( 'body{color:#111}', get_option( \CosmicCache\Optimization\CriticalCSS::PREV_OPTION ) );

				// Recreate a cached page, then revert: still exactly one purge
				// for the revert action and the backup is consumed.
				file_put_contents( $dir . '/https/example.com/index.html', 'cached-again' );
				$this->assertTrue( \CosmicCache\Optimization\CriticalCSS::revert() );
				$this->assertSame( 2, $purges );
				$this->assertFileDoesNotExist( $dir . '/https/example.com/index.html' );
				$this->assertSame( 'body{color:#111}', get_option( Config::OPTION_KEY )['critical_css'] );
				$this->assertFalse( \CosmicCache\Optimization\CriticalCSS::canRevert() );
			} finally {
				$this->cleanup( $base, $dir );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_save_does_not_update_option_when_compile_fails(): void {
			$base    = sys_get_temp_dir() . '/cosmic-life-' . bin2hex( random_bytes( 4 ) );
			$blocked = $base . '/blocked';
			mkdir( $base, 0755, true );
			file_put_contents( $blocked, 'not a directory' );
			define( 'COSMIC_CACHE_DIR', $blocked );

			try {
				$GLOBALS['cosmic_test_options']    = array();
				$GLOBALS['cosmic_test_transients'] = array();

				$this->assertFalse( Config::save( array( 'enabled' => true, 'ttl' => 1234 ) ) );
				$this->assertArrayNotHasKey( Config::OPTION_KEY, $GLOBALS['cosmic_test_options'] );

				// Existing option must also stay untouched on failure.
				$old = array( 'enabled' => false, 'ttl' => 86400 );
				$GLOBALS['cosmic_test_options'][ Config::OPTION_KEY ] = $old;
				$this->assertFalse( Config::save( array( 'enabled' => true, 'ttl' => 1234 ) ) );
				$this->assertSame( $old, $GLOBALS['cosmic_test_options'][ Config::OPTION_KEY ] );
			} finally {
				@unlink( $blocked );
				@rmdir( $base );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_option_update_keeps_old_value_and_reports_error_when_compile_fails(): void {
			$base    = sys_get_temp_dir() . '/cosmic-life-' . bin2hex( random_bytes( 4 ) );
			$blocked = $base . '/cache';
			mkdir( $base, 0755, true );
			file_put_contents( $blocked, 'not a directory' );
			define( 'COSMIC_CACHE_DIR', $blocked );

			$old = array( 'enabled' => false, 'ttl' => 100 );
			try {
				$GLOBALS['cosmic_test_options']         = array(
					Config::OPTION_KEY             => $old,
					'cosmic_cache_schema_version'  => Config::SCHEMA_VERSION,
					'cosmic_cache_plugin_version'  => Config::version(),
				);
				$GLOBALS['cosmic_test_transients']      = array();
				$GLOBALS['cosmic_test_settings_errors'] = array();
				$GLOBALS['cosmic_test_is_admin']        = false;
				GLOBALS_actions_clear();
				GLOBALS_filters_clear();
				Plugin::instance()->boot();

				$candidate = Config::sanitize( array( 'enabled' => true, 'ttl' => 900 ) );
				$updated   = update_option( Config::OPTION_KEY, $candidate, true );

				$this->assertFalse( $updated );
				$this->assertSame( $old, $GLOBALS['cosmic_test_options'][ Config::OPTION_KEY ] );
				$this->assertSame( 'not a directory', file_get_contents( $blocked ) );

				$errors = get_settings_errors( Config::OPTION_KEY );
				$this->assertSame( 'cosmic_cache_config_write_failed', $errors[0]['code'] ?? '' );
				$this->assertSame( 'error', $errors[0]['type'] ?? '' );
				$this->assertSame( 'config_write_failed', get_transient( 'cosmic_cache_notice' ) );
			} finally {
				GLOBALS_filters_clear();
				@unlink( $blocked );
				@rmdir( $base );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_settings_overlay_stores_only_non_default_values(): void {
			list( $base, $dir ) = $this->bootFresh();

			try {
				$full = Config::defaults();
				$full['enabled']          = true;
				$full['ttl']              = 3600;
				$full['exclude_urls'][]   = '/custom';
				$overrides = Plugin::instance()->strip_default_settings( $full, array() );

				$this->assertSame( array( 'enabled' => true, 'ttl' => 3600, 'exclude_urls' => array( '/custom' ) ), $overrides );

				update_option( Config::OPTION_KEY, $full, true );
				$stored = $GLOBALS['cosmic_test_options'][ Config::OPTION_KEY ];
				$this->assertSame( array( 'enabled' => true, 'ttl' => 3600, 'exclude_urls' => array( '/custom' ) ), $stored );
				$loaded = Config::loadWithoutIntegrations();
				$this->assertTrue( $loaded['enabled'] );
				$this->assertSame( 3600, $loaded['ttl'] );
				$this->assertContains( '/custom', $loaded['exclude_urls'] );
			} finally {
				$this->cleanup( $base, $dir );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_disable_constant_wins_over_enable_constant(): void {
			define( 'COSMIC_CACHE_ENABLE', true );
			define( 'COSMIC_CACHE_DISABLE', true );
			$GLOBALS['cosmic_test_options'] = array();

			$this->assertFalse( Config::runtime()['enabled'] );

			$settings = array( 'enabled' => true );
			$method   = new \ReflectionMethod( \CosmicCache\Cache\Serve::class, 'applyConstants' );
			$method->setAccessible( true );
			$args = array( &$settings );
			$method->invokeArgs( null, $args );
			$this->assertFalse( $settings['enabled'] );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_save_updates_option_and_config_together(): void {
			$base = sys_get_temp_dir() . '/cosmic-life-' . bin2hex( random_bytes( 4 ) );
			$dir  = $base . '/cache';
			mkdir( $base, 0755, true );
			define( 'COSMIC_CACHE_DIR', $dir );
			$GLOBALS['cosmic_test_options'] = array();

			try {
				$this->assertTrue( Config::save( array( 'enabled' => true, 'ttl' => 777 ) ) );
				$compiled = Config::read();
				$this->assertTrue( $compiled['enabled'] );
				$this->assertSame( 777, $compiled['ttl'] );
				$stored = $GLOBALS['cosmic_test_options'][ Config::OPTION_KEY ];
				$this->assertSame( 777, $stored['ttl'] );
				$this->assertTrue( $stored['enabled'] );
			} finally {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS ),
					\RecursiveIteratorIterator::CHILD_FIRST
				);
				foreach ( $it as $f ) {
					$f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
				}
				@rmdir( $base );
			}
		}
	}
}
