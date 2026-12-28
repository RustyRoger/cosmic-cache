<?php
/**
 * WP_CACHE handling tests (LC-2 / SEC-7): tokenizer-aware parsing, respect
 * for WP_CACHE=false, parent-directory config, symlink safety and atomic
 * backup/restore.
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests { // phpcs:ignore

	use CosmicCache\Plugin;
	use PHPUnit\Framework\TestCase;

	class WpConfigTest extends TestCase {

		/** @var string */
		private $config;

		protected function setUp(): void {
			$this->config = ABSPATH . 'wp-config.php';
			@unlink( $this->config );
		}

		protected function tearDown(): void {
			@unlink( $this->config );
			$backup = \CosmicCache\Config::cacheDir() . '/wp-config.php.cosmic.bak';
			@unlink( $backup );
		}

		/**
		 * @param mixed ...$args
		 * @return mixed
		 */
		private function callPrivate( string $method, ...$args ) {
			$ref = new \ReflectionMethod( Plugin::class, $method );
			$ref->setAccessible( true );
			return $ref->invoke( Plugin::instance(), ...$args );
		}

		public function test_commented_or_quoted_defines_are_ignored_and_enable_adds_one(): void {
			$original = "<?php\n"
				. "// define('WP_CACHE', true);\n"
				. "/* define( 'WP_CACHE', false ); */\n"
				. "\$example = 'define(\"WP_CACHE\", true);';\n"
				. "require_once ABSPATH . 'wp-settings.php';\n";
			file_put_contents( $this->config, $original );

			$this->assertSame( 'absent', $this->callPrivate( 'parse_wp_cache_state', $original ) );
			$this->assertTrue( $this->callPrivate( 'enable_wp_cache' ) );

			$updated = (string) file_get_contents( $this->config );
			$this->assertSame( 'true', $this->callPrivate( 'parse_wp_cache_state', $updated ) );
			$this->assertSame( 1, substr_count( $updated, 'Added by Cosmic Cache' ) );
			$this->assertStringContainsString( "// define('WP_CACHE', true);", $updated );
			$this->assertStringContainsString( "/* define( 'WP_CACHE', false ); */", $updated );

			$backup = \CosmicCache\Config::cacheDir() . '/wp-config.php.cosmic.bak';
			$this->assertFileExists( $backup );
			$this->assertStringStartsWith( '<?php exit; ?>', (string) file_get_contents( $backup ) );
		}

		public function test_explicit_wp_cache_false_is_respected(): void {
			$original = "<?php\ndefine( 'WP_CACHE', false );\nrequire_once ABSPATH . 'wp-settings.php';\n";
			file_put_contents( $this->config, $original );

			$this->assertSame( 'false', $this->callPrivate( 'parse_wp_cache_state', $original ) );
			$this->assertFalse( $this->callPrivate( 'enable_wp_cache' ) );
			$this->assertSame( $original, file_get_contents( $this->config ) );
		}

		public function test_existing_true_define_is_left_alone(): void {
			$original = "<?php\ndefine( 'WP_CACHE', true );\n";
			file_put_contents( $this->config, $original );

			$this->assertSame( 'true', $this->callPrivate( 'parse_wp_cache_state', $original ) );
			$this->assertFalse( $this->callPrivate( 'enable_wp_cache' ) );
			$this->assertSame( $original, file_get_contents( $this->config ) );
		}

		public function test_disable_removes_only_cosmic_line(): void {
			$original = "<?php\n"
				. "define( 'WP_CACHE', true ); // Added by Cosmic Cache\n"
				. "define( 'OTHER', true );\n";
			file_put_contents( $this->config, $original );

			$this->assertTrue( $this->callPrivate( 'disable_wp_cache' ) );
			$updated = (string) file_get_contents( $this->config );
			$this->assertStringNotContainsString( 'Added by Cosmic Cache', $updated );
			$this->assertStringContainsString( "define( 'OTHER', true );", $updated );

			// An operator-owned define without our marker is never removed.
			$operator = "<?php\ndefine( 'WP_CACHE', true );\n";
			file_put_contents( $this->config, $operator );
			$this->assertFalse( $this->callPrivate( 'disable_wp_cache' ) );
			$this->assertSame( $operator, file_get_contents( $this->config ) );
		}

		public function test_symlinked_wp_config_is_not_modified(): void {
			$base   = sys_get_temp_dir() . '/cosmic-wpcfg-' . bin2hex( random_bytes( 4 ) );
			mkdir( $base, 0755, true );
			$target = $base . '/real-wp-config.php';
			$original = "<?php\n// untouched\n";
			file_put_contents( $target, $original );
			symlink( $target, $this->config );

			try {
				$this->assertFalse( $this->callPrivate( 'enable_wp_cache' ) );
				$this->assertSame( $original, file_get_contents( $target ) );
				$this->assertTrue( is_link( $this->config ) );
			} finally {
				@unlink( $this->config );
				@unlink( $target );
				@rmdir( $base );
			}
		}

		public function test_parent_directory_wp_config_is_found(): void {
			$parent = dirname( rtrim( ABSPATH, '/\\' ) ) . '/wp-config.php';
			if ( file_exists( $parent ) ) {
				$this->markTestSkipped( 'Parent-dir wp-config.php already exists in test environment.' );
			}
			$original = "<?php\n// parent config\n";
			file_put_contents( $parent, $original );

			try {
				$this->assertFalse( is_file( $this->config ) );
				$this->assertTrue( $this->callPrivate( 'enable_wp_cache' ) );
				$updated = (string) file_get_contents( $parent );
				$this->assertSame( 'true', $this->callPrivate( 'parse_wp_cache_state', $updated ) );
				$this->assertTrue( $this->callPrivate( 'disable_wp_cache' ) );
				$this->assertStringNotContainsString( 'Added by Cosmic Cache', (string) file_get_contents( $parent ) );
			} finally {
				@unlink( $parent );
			}
		}
	}
}
