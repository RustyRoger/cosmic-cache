<?php
/**
 * Hardening tests: drop-in overwrite guard, fail-open config validation,
 * WP-CLI capability guard (SPEC §15/§16).
 *
 * @package cosmic-cache
 */

namespace { // phpcs:ignore
	if ( ! function_exists( 'current_user_can' ) ) {
		function current_user_can( $cap ) {
			return (bool) ( $GLOBALS['cosmic_test_user_can'] ?? true );
		}
	}

	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			/** @var bool */
			public static $error_called = false;
			/** @var string */
			public static $last_error = '';
			/** @var bool */
			public static $success_called = false;
			/** @var string */
			public static $last_success = '';
			/** @var array<int,string> */
			public static $logs = array();

			public static function error( $message = '' ) {
				self::$error_called = true;
				self::$last_error   = (string) $message;
			}

			public static function success( $message = '' ) {
				self::$success_called = true;
				self::$last_success   = (string) $message;
			}

			public static function log( $message = '' ) {
				self::$logs[] = (string) $message;
			}

			public static function warning( $message = '' ) {}
		}
	}
}

namespace CosmicCache\Tests {

	use CosmicCache\Cache\Purger;
	use CosmicCache\Cache\Serve;
	use CosmicCache\Cache\Storage\Disk;
	use CosmicCache\Cache\Vary;
	use CosmicCache\Cli\Command;
	use CosmicCache\Config;
	use CosmicCache\Plugin;
	use PHPUnit\Framework\TestCase;

	class HardeningTest extends TestCase {

		/** @var string */
		private $dropin;

		protected function setUp(): void {
			$this->dropin = WP_CONTENT_DIR . '/advanced-cache.php';
			@unlink( $this->dropin );
			$GLOBALS['cosmic_test_transients'] = array();
			$GLOBALS['cosmic_test_user_id']    = 1;
			$GLOBALS['cosmic_test_user_can']   = true;
			\WP_CLI::$error_called             = false;
			\WP_CLI::$last_error               = '';
			\WP_CLI::$success_called           = false;
			\WP_CLI::$last_success             = '';
			\WP_CLI::$logs                     = array();
		}

		protected function tearDown(): void {
			@unlink( $this->dropin );
		}

		public function test_foreign_advanced_dropin_is_not_overwritten(): void {
			$foreign = "<?php\n/* someone else's cache */\n";
			file_put_contents( $this->dropin, $foreign );

			$ok = Plugin::instance()->write_advanced_cache();

			$this->assertFalse( $ok );
			$this->assertSame( $foreign, file_get_contents( $this->dropin ) );
			$this->assertSame( 'advanced_cache_foreign', get_transient( 'cosmic_cache_notice' ) );
		}

		public function test_cosmic_dropin_is_regenerated(): void {
			$stale = "<?php\n/* Cosmic Cache — advanced-cache drop-in. */\nstale();\n";
			file_put_contents( $this->dropin, $stale );

			$ok  = Plugin::instance()->write_advanced_cache();
			$out = (string) file_get_contents( $this->dropin );

			$this->assertTrue( $ok );
			$this->assertStringNotContainsString( 'stale()', $out );
			// Template markers must have been replaced by inlined sources.
			$this->assertStringNotContainsString( 'COSMIC_SRC_VARY', $out );
			$this->assertStringContainsString( 'Serve::dispatch()', $out );
		}

		private function looks_like_config( string $file ): bool {
			$method = new \ReflectionMethod( Serve::class, 'looksLikeConfig' );
			$method->setAccessible( true );
			return (bool) $method->invoke( null, $file );
		}

		public function test_config_fail_open_accepts_generated_header(): void {
			$file = sys_get_temp_dir() . '/cosmic-config-' . bin2hex( random_bytes( 4 ) ) . '.php';
			file_put_contents( $file, "<?php\n// Cosmic Cache runtime config. Generated 2026-01-01T00:00:00+00:00. Do not edit.\nreturn array();\n" );
			$this->assertTrue( $this->looks_like_config( $file ) );
			@unlink( $file );
		}

		public function test_config_fail_open_rejects_foreign_and_broken_files(): void {
			$base = sys_get_temp_dir() . '/cosmic-config-' . bin2hex( random_bytes( 4 ) );

			$no_marker = $base . '-nomarker.php';
			file_put_contents( $no_marker, "<?php\nreturn array();\n" );
			$this->assertFalse( $this->looks_like_config( $no_marker ) );

			$no_tag = $base . '-notag.php';
			file_put_contents( $no_tag, "return array();\n" );
			$this->assertFalse( $this->looks_like_config( $no_tag ) );

			$empty = $base . '-empty.php';
			file_put_contents( $empty, '' );
			$this->assertFalse( $this->looks_like_config( $empty ) );

			@unlink( $no_marker );
			@unlink( $no_tag );
			@unlink( $empty );
		}

		public function test_cli_guard_rejects_without_capability(): void {
			$GLOBALS['cosmic_test_user_can'] = false;
			$method = new \ReflectionMethod( Command::class, 'assert_permission' );
			$method->setAccessible( true );

			$method->invoke( new Command() );

			$this->assertTrue( \WP_CLI::$error_called );
		}

		public function test_cli_guard_allows_with_capability(): void {
			$GLOBALS['cosmic_test_user_can'] = true;
			$method = new \ReflectionMethod( Command::class, 'assert_permission' );
			$method->setAccessible( true );

			$method->invoke( new Command() );

			$this->assertFalse( \WP_CLI::$error_called );
		}

		public function test_cli_guard_allows_without_user_context(): void {
			// Server-side runs (wp-cli as root / cron) have no user: allowed.
			$GLOBALS['cosmic_test_user_id']  = 0;
			$GLOBALS['cosmic_test_user_can'] = false;
			$method = new \ReflectionMethod( Command::class, 'assert_permission' );
			$method->setAccessible( true );

			$method->invoke( new Command() );

			$this->assertFalse( \WP_CLI::$error_called );
		}

		public function test_delete_tree_does_not_follow_directory_symlinks(): void {
			$base = sys_get_temp_dir() . '/cosmic-dtree-' . bin2hex( random_bytes( 4 ) );
			$tree = $base . '/cache';
			$outside = $base . '/outside';
			mkdir( $tree, 0755, true );
			mkdir( $outside, 0755, true );

			// A hostile symlink inside the cache tree pointing OUTSIDE it.
			file_put_contents( $outside . '/keep.txt', 'precious' );
			symlink( $outside, $tree . '/escape' );
			// A legit nested dir.
			mkdir( $tree . '/sub', 0755, true );
			file_put_contents( $tree . '/sub/a.html', 'x' );

			$plugin    = ( new \ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor();
			$method    = new \ReflectionMethod( Plugin::class, 'delete_tree' );
			$method->setAccessible( true );
			$method->invoke( $plugin, $tree );

			// The symlink itself is gone (unlinked, not followed)...
			$this->assertFileDoesNotExist( $tree . '/escape' );
			// ...and the outside target is untouched.
			$this->assertFileExists( $outside . '/keep.txt' );
			$this->assertSame( 'precious', file_get_contents( $outside . '/keep.txt' ) );
			// Tree fully removed.
			$this->assertDirectoryDoesNotExist( $tree );

			@unlink( $outside . '/keep.txt' );
			@rmdir( $outside );
			@rmdir( $base );
		}

		public function test_deactivate_preserves_foreign_dropins_mentioning_cosmic_cache(): void {
			$advanced = WP_CONTENT_DIR . '/advanced-cache.php';
			$object   = WP_CONTENT_DIR . '/object-cache.php';
			$foreign  = "<?php\n// Cosmic Cache is mentioned here by a third party.\n";

			$prev_owns = get_option( 'cosmic_cache_owns_wp_cache', 0 );
			$this->assertTrue( Config::ensureCacheDir() );
			file_put_contents( $advanced, $foreign );
			file_put_contents( $object, $foreign );
			update_option( 'cosmic_cache_owns_wp_cache', 0, false );

			try {
				Plugin::instance()->deactivate();
				$this->assertFileExists( $advanced );
				$this->assertFileExists( $object );
				$this->assertSame( $foreign, file_get_contents( $advanced ) );
				$this->assertSame( $foreign, file_get_contents( $object ) );
			} finally {
				@unlink( $advanced );
				@unlink( $object );
				update_option( 'cosmic_cache_owns_wp_cache', $prev_owns, false );
			}
		}

		public function test_deactivate_removes_only_cosmic_dropins(): void {
			$advanced = WP_CONTENT_DIR . '/advanced-cache.php';
			$object   = WP_CONTENT_DIR . '/object-cache.php';

			$prev_owns = get_option( 'cosmic_cache_owns_wp_cache', 0 );
			$this->assertTrue( Config::ensureCacheDir() );
			file_put_contents( $advanced, "<?php\n/* Cosmic Cache — advanced-cache drop-in. */\n" );
			file_put_contents( $object, "<?php\n/* COSMIC_CACHE_GENERATED */\n" );
			update_option( 'cosmic_cache_owns_wp_cache', 0, false );

			try {
				Plugin::instance()->deactivate();
				$this->assertFileDoesNotExist( $advanced );
				$this->assertFileDoesNotExist( $object );
			} finally {
				@unlink( $advanced );
				@unlink( $object );
				update_option( 'cosmic_cache_owns_wp_cache', $prev_owns, false );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_cache_root_symlink_is_rejected_by_guard_and_delete_tree(): void {
			$base    = sys_get_temp_dir() . '/cosmic-symroot-' . bin2hex( random_bytes( 4 ) );
			$victim  = $base . '/victim';
			$link    = $base . '/cache';
			mkdir( $base, 0755, true );
			mkdir( $victim, 0755, true );
			file_put_contents( $victim . '/keep.txt', 'precious' );
			file_put_contents( $victim . '/.htaccess', 'original' );
			symlink( $victim, $link );
			define( 'COSMIC_CACHE_DIR', $link );

			try {
				$this->assertFalse( Config::cacheRootIsSafe() );
				$this->assertFalse( Config::ensureCacheDir() );
				$this->assertSame( 'original', file_get_contents( $victim . '/.htaccess' ) );
				$this->assertFileExists( $victim . '/keep.txt' );

				$plugin = ( new \ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor();
				$method = new \ReflectionMethod( Plugin::class, 'delete_tree' );
				$method->setAccessible( true );
				$method->invoke( $plugin, $link );

				$this->assertFileExists( $victim . '/keep.txt' );
				$this->assertSame( 'precious', file_get_contents( $victim . '/keep.txt' ) );
				$this->assertTrue( is_link( $link ) );
			} finally {
				@unlink( $link );
				@unlink( $victim . '/keep.txt' );
				@unlink( $victim . '/.htaccess' );
				@rmdir( $victim );
				@rmdir( $base );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_cli_debug_fails_when_compile_fails(): void {
			$base    = sys_get_temp_dir() . '/cosmic-cli-' . bin2hex( random_bytes( 4 ) );
			$blocked = $base . '/blocked';
			mkdir( $base, 0755, true );
			file_put_contents( $blocked, 'not a directory' );
			define( 'COSMIC_CACHE_DIR', $blocked );
			$GLOBALS['cosmic_test_options'] = array();

			try {
				( new Command() )->debug( array( 'on' ), array() );

				$this->assertTrue( \WP_CLI::$error_called );
				$this->assertFalse( \WP_CLI::$success_called );
			} finally {
				@unlink( $blocked );
				@rmdir( $base );
			}
		}

		public function test_cli_critical_css_percentage_uses_bytes(): void {
			$method = new \ReflectionMethod( Command::class, 'analyzed_css_percent' );
			$method->setAccessible( true );

			$this->assertEqualsWithDelta( 50.0, $method->invoke( null, array( 'bytes' => 500, 'total_bytes' => 1000, 'kept' => 90, 'dropped' => 10 ) ), 0.001 );
			$this->assertSame( 0.0, $method->invoke( null, array( 'bytes' => 100, 'total_bytes' => 0 ) ) );
			$this->assertSame( 100.0, $method->invoke( null, array( 'bytes' => 1200, 'total_bytes' => 1000 ) ) );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_purge_and_gc_refuse_symlinked_cache_root(): void {
			$base   = sys_get_temp_dir() . '/cosmic-symops-' . bin2hex( random_bytes( 4 ) );
			$victim = $base . '/victim';
			$link   = $base . '/cache';
			mkdir( $base, 0755, true );
			mkdir( $victim . '/https/example.com', 0755, true );
			file_put_contents( $victim . '/https/example.com/a.html', 'cached' );
			file_put_contents( $victim . '/config.php', 'config' );
			file_put_contents( $victim . '/keep.txt', 'precious' );
			symlink( $victim, $link );
			define( 'COSMIC_CACHE_DIR', $link );

			try {
				$purger = new Purger();
				$this->assertSame( 0, $purger->purge_all() );
				$this->assertSame( 0, $purger->purge_prefix( 'https/example.com' ) );
				$this->assertSame( 0, $purger->purge_regex( '#a\.html$#' ) );
				$this->assertSame( 0, $purger->purge_url( 'https://example.com/a/', array( 'cache_whitelist_query' => array() ) ) );
				$this->assertSame( 0, Disk::gc( array( 'ttl' => 1, 'gzip' => false, 'brotli' => false ), 100, $link ) );
				$this->assertFalse( Vary::cacheRootIsSafe() );

				$this->assertFileExists( $victim . '/https/example.com/a.html' );
				$this->assertFileExists( $victim . '/config.php' );
				$this->assertSame( 'precious', file_get_contents( $victim . '/keep.txt' ) );
				$this->assertTrue( is_link( $link ) );
			} finally {
				@unlink( $link );
				@unlink( $victim . '/https/example.com/a.html' );
				@rmdir( $victim . '/https/example.com' );
				@rmdir( $victim . '/https' );
				@unlink( $victim . '/config.php' );
				@unlink( $victim . '/keep.txt' );
				@rmdir( $victim );
				@rmdir( $base );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_deactivate_flushes_object_cache_namespace_before_removing_dropin(): void {
			if ( ! cosmic_test_has_redis_stub() ) {
				$this->markTestSkipped( 'ext-redis is loaded: the fake Redis class cannot be installed.' );
			}
			if ( ! class_exists( 'Redis' ) ) {
				eval(
					'class Redis {
						const OPT_READ_TIMEOUT = 1;
						public static $store = array();
						public function setOption( $name, $value ) {}
						public function connect( $host, $port, $timeout ) { return true; }
						public function auth( $auth ) { return true; }
						public function select( $db ) { return true; }
						public function scan( &$it, $pattern, $count ) {
							$it = null;
							$regex = "#^" . str_replace( array( "\\\\*", "\\\\?" ), array( ".*", "." ), preg_quote( $pattern, "#" ) ) . "$#";
							$out = array();
							foreach ( array_keys( self::$store ) as $key ) {
								if ( preg_match( $regex, $key ) ) {
									$out[] = $key;
								}
							}
							return $out;
						}
						public function del( $keys ) {
							foreach ( (array) $keys as $key ) {
								unset( self::$store[ $key ] );
							}
							return count( (array) $keys );
						}
						public function close() {}
					}'
				);
			}
			@mkdir( WP_CONTENT_DIR, 0777, true );
			$file = WP_CONTENT_DIR . '/object-cache.php';
			file_put_contents(
				$file,
				"<?php\n/* COSMIC_CACHE_GENERATED */\n\$cosmic_config = array (\n"
				. "  'backend' => 'redis',\n  'prefix' => 'cosmic_v2_baked',\n"
				. "  'host' => '127.0.0.1',\n  'port' => 6379,\n"
				. "  'database' => 0,\n  'timeout' => 0.2,\n);\n"
			);
			\Redis::$store = array(
				'cosmic_v2_baked:1:g:k'  => 'ours',
				'cosmic_v2_baked2:1:g:k' => 'neighbor',
			);

			try {
				Plugin::instance()->deactivate();
				$this->assertFileDoesNotExist( $file );
				$this->assertSame( array( 'cosmic_v2_baked2:1:g:k' => 'neighbor' ), \Redis::$store );
			} finally {
				@unlink( $file );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_sync_settings_sets_notice_when_object_cache_dropin_cannot_be_generated(): void {
			if ( ! cosmic_test_has_apcu_stub() ) {
				$this->markTestSkipped( 'ext-apcu is loaded: cannot simulate an unavailable APCu extension.' );
			}
			$base = sys_get_temp_dir() . '/cosmic-sync-' . bin2hex( random_bytes( 4 ) );
			if ( ! defined( 'COSMIC_CACHE_DIR' ) ) {
				define( 'COSMIC_CACHE_DIR', $base . '/cache' );
			}
			$GLOBALS['cosmic_test_options']      = array();
			$GLOBALS['cosmic_test_transients']   = array();
			$GLOBALS['cosmic_test_apcu_enabled'] = false;
			@unlink( WP_CONTENT_DIR . '/object-cache.php' );

			$new = Config::sanitize(
				array(
					'object_cache_enabled' => true,
					'object_cache_backend' => 'apcu',
				)
			);
			$GLOBALS['cosmic_test_options'][ Config::OPTION_KEY ] = $new;

			try {
				Plugin::instance()->sync_settings( array(), $new );
				$this->assertSame( 'object_cache_dropin_failed', get_transient( 'cosmic_cache_notice' ) );
				$this->assertFileDoesNotExist( WP_CONTENT_DIR . '/object-cache.php' );
			} finally {
				$cleanup = static function ( string $dir ) use ( &$cleanup ): void {
					if ( ! is_dir( $dir ) ) {
						return;
					}
					foreach ( (array) scandir( $dir ) as $item ) {
						if ( '.' === $item || '..' === $item ) {
							continue;
						}
						$path = $dir . '/' . $item;
						is_dir( $path ) ? $cleanup( $path ) : @unlink( $path );
					}
					@rmdir( $dir );
				};
				$cleanup( $base );
				@unlink( WP_CONTENT_DIR . '/object-cache.php' );
			}
		}

		public function test_object_cache_dropin_flush_is_prefix_scoped(): void {
			$template = (string) file_get_contents( dirname( __DIR__, 2 ) . '/dropins/object-cache.php' );

			// D7: must never nuke the whole APCu store via apcu_clear_cache().
			$this->assertStringNotContainsString( 'apcu_clear_cache', $template );
			// The scoped iterator path is present.
			$this->assertStringContainsString( 'APCUIterator', $template );
		}
	}
}
