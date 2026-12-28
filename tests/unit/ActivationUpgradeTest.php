<?php
/**
 * Activation fail-safe tests (LC-4) and upgrade regeneration tests (PC-2).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests { // phpcs:ignore

	use CosmicCache\Config;
	use CosmicCache\Plugin;
	use PHPUnit\Framework\TestCase;

	class ActivationUpgradeTest extends TestCase {

		/** @var array<int,string> */
		private $cleanup_files = array();

		/** @var array<int,string> */
		private $cleanup_dirs = array();

		/** @var string|null */
		private $htaccess_backup = null;

		/** @var bool */
		private $htaccess_existed = false;

		protected function setUp(): void {
			$this->cleanup_files  = array();
			$this->cleanup_dirs   = array();
			$this->htaccess_existed = is_file( ABSPATH . '.htaccess' );
			$this->htaccess_backup  = $this->htaccess_existed ? (string) file_get_contents( ABSPATH . '.htaccess' ) : null;

			$GLOBALS['cosmic_test_options']    = array();
			$GLOBALS['cosmic_test_transients'] = array();
			$GLOBALS['cosmic_test_cron']       = array();
			$GLOBALS['cosmic_test_is_admin']   = false;
			GLOBALS_actions_clear();
			GLOBALS_filters_clear();

			@unlink( WP_CONTENT_DIR . '/advanced-cache.php' );
			@unlink( WP_CONTENT_DIR . '/object-cache.php' );
			@unlink( ABSPATH . 'wp-config.php' );
		}

		protected function tearDown(): void {
			foreach ( $this->cleanup_files as $file ) {
				@unlink( $file );
			}
			foreach ( array_reverse( $this->cleanup_dirs ) as $dir ) {
				if ( is_link( $dir ) ) {
					@unlink( $dir );
				} elseif ( is_dir( $dir ) ) {
					$it = new \RecursiveIteratorIterator(
						new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
						\RecursiveIteratorIterator::CHILD_FIRST
					);
					foreach ( $it as $f ) {
						$f->isLink() || ! $f->isDir() ? @unlink( $f->getPathname() ) : @rmdir( $f->getPathname() );
					}
					@rmdir( $dir );
				}
			}
			@unlink( WP_CONTENT_DIR . '/advanced-cache.php' );
			@unlink( WP_CONTENT_DIR . '/object-cache.php' );
			@unlink( ABSPATH . 'wp-config.php' );
			if ( $this->htaccess_existed && null !== $this->htaccess_backup ) {
				file_put_contents( ABSPATH . '.htaccess', $this->htaccess_backup );
			} elseif ( is_file( ABSPATH . '.htaccess' ) ) {
				@unlink( ABSPATH . '.htaccess' );
			}
		}

		private function tempBase(): string {
			$base = sys_get_temp_dir() . '/cosmic-act-' . bin2hex( random_bytes( 4 ) );
			mkdir( $base, 0755, true );
			$this->cleanup_dirs[] = $base;
			return $base;
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_activation_aborts_on_foreign_advanced_dropin(): void {
			$base = $this->tempBase();
			define( 'COSMIC_CACHE_DIR', $base . '/cache' );
			$foreign = "<?php\n/* someone else's cache */\n";
			file_put_contents( WP_CONTENT_DIR . '/advanced-cache.php', $foreign );

			Plugin::instance()->activate();

			$this->assertSame( $foreign, file_get_contents( WP_CONTENT_DIR . '/advanced-cache.php' ) );
			$this->assertSame( 'advanced_cache_foreign', get_transient( 'cosmic_cache_notice' ) );
			$this->assertSame( 0, (int) get_option( 'cosmic_cache_schema_version', 0 ) );
			$this->assertArrayNotHasKey( 'cosmic_cache_cleanup', $GLOBALS['cosmic_test_cron'] );
			$this->assertFileDoesNotExist( Config::configFile() );
			$this->assertFileDoesNotExist( ABSPATH . 'wp-config.php' );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_activation_aborts_when_dropin_template_is_missing(): void {
			$base = $this->tempBase();
			define( 'COSMIC_CACHE_DIR', $base . '/cache' );
			$broken = $base . '/broken-plugin';
			mkdir( $broken, 0755, true );
			$dir_prop = new \ReflectionProperty( Plugin::class, 'dir' );
			$dir_prop->setAccessible( true );
			$dir_prop->setValue( Plugin::instance(), $broken );

			Plugin::instance()->activate();

			$this->assertSame( 'advanced_cache_write_failed', get_transient( 'cosmic_cache_notice' ) );
			$this->assertSame( 0, (int) get_option( 'cosmic_cache_schema_version', 0 ) );
			$this->assertArrayNotHasKey( 'cosmic_cache_cleanup', $GLOBALS['cosmic_test_cron'] );
			$this->assertFileDoesNotExist( WP_CONTENT_DIR . '/advanced-cache.php' );
			$this->assertFileDoesNotExist( Config::configFile() );
			$this->assertFileDoesNotExist( ABSPATH . 'wp-config.php' );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_activation_aborts_when_cache_dir_cannot_be_created(): void {
			$base    = $this->tempBase();
			$blocked = $base . '/blocked';
			file_put_contents( $blocked, 'file' );
			$this->cleanup_files[] = $blocked;
			define( 'COSMIC_CACHE_DIR', $blocked );

			Plugin::instance()->activate();

			$this->assertSame( 'cache_dir_unwritable', get_transient( 'cosmic_cache_notice' ) );
			$this->assertSame( 0, (int) get_option( 'cosmic_cache_schema_version', 0 ) );
			$this->assertFileDoesNotExist( WP_CONTENT_DIR . '/advanced-cache.php' );
			$this->assertFileDoesNotExist( ABSPATH . 'wp-config.php' );
			$this->assertArrayNotHasKey( 'cosmic_cache_cleanup', $GLOBALS['cosmic_test_cron'] );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_activation_respects_explicit_wp_cache_false(): void {
			$base = $this->tempBase();
			define( 'COSMIC_CACHE_DIR', $base . '/cache' );
			$wp_config = "<?php\ndefine( 'WP_CACHE', false );\n";
			file_put_contents( ABSPATH . 'wp-config.php', $wp_config );

			Plugin::instance()->activate();

			$this->assertSame( $wp_config, file_get_contents( ABSPATH . 'wp-config.php' ) );
			$this->assertSame( 'wp_cache_disabled', get_transient( 'cosmic_cache_notice' ) );
			$this->assertSame( 0, (int) get_option( 'cosmic_cache_owns_wp_cache', 0 ) );
			$this->assertFileExists( WP_CONTENT_DIR . '/advanced-cache.php' );
			$this->assertFileExists( Config::configFile() );
			$this->assertSame( Config::SCHEMA_VERSION, (int) get_option( 'cosmic_cache_schema_version', 0 ) );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_upgrade_regenerates_stale_artifacts(): void {
			$base = $this->tempBase();
			define( 'COSMIC_CACHE_DIR', $base . '/cache' );
			$GLOBALS['cosmic_test_options'] = array(
				Config::OPTION_KEY               => array( 'enabled' => true, 'ttl' => 1234 ),
				'cosmic_cache_schema_version'    => 1,
				'cosmic_cache_plugin_version'    => '0.9.0',
			);
			file_put_contents(
				WP_CONTENT_DIR . '/advanced-cache.php',
				"<?php\n/* Cosmic Cache — advanced-cache drop-in. */\nstale();\n"
			);
			$this->assertTrue( Config::ensureCacheDir() );
			file_put_contents(
				Config::configFile(),
				"<?php\n// old config\nreturn array( 'enabled' => false, 'ttl' => 1 );\n"
			);

			Config::upgrade();

			$dropin = (string) file_get_contents( WP_CONTENT_DIR . '/advanced-cache.php' );
			$this->assertStringNotContainsString( 'stale();', $dropin );
			$this->assertStringContainsString( 'Serve::dispatch()', $dropin );
			$compiled = Config::read();
			$this->assertTrue( $compiled['enabled'] );
			$this->assertSame( 1234, $compiled['ttl'] );
			$this->assertSame( Config::version(), get_option( 'cosmic_cache_plugin_version', '' ) );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_admin_boot_regenerates_after_plugin_update(): void {
			$base = $this->tempBase();
			define( 'COSMIC_CACHE_DIR', $base . '/cache' );
			$GLOBALS['cosmic_test_options'] = array(
				Config::OPTION_KEY            => array( 'enabled' => true, 'ttl' => 4321 ),
				'cosmic_cache_schema_version' => 1,
				'cosmic_cache_plugin_version' => '0.9.0',
			);
			$GLOBALS['cosmic_test_is_admin'] = true;
			file_put_contents(
				WP_CONTENT_DIR . '/advanced-cache.php',
				"<?php\n/* Cosmic Cache — advanced-cache drop-in. */\nstale();\n"
			);

			Plugin::instance()->boot();

			$dropin = (string) file_get_contents( WP_CONTENT_DIR . '/advanced-cache.php' );
			$this->assertStringNotContainsString( 'stale();', $dropin );
			$this->assertStringContainsString( 'Serve::dispatch()', $dropin );
			$compiled = Config::read();
			$this->assertTrue( $compiled['enabled'] );
			$this->assertSame( 4321, $compiled['ttl'] );
			$this->assertSame( Config::version(), get_option( 'cosmic_cache_plugin_version', '' ) );
		}
	}
}
