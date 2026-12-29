<?php
/**
 * Object-cache drop-in generator tests: versioned prefix and upgrade flush
 * (OC-3, SEC-4, D-8).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests { // phpcs:ignore

	use CosmicCache\Config;
	use CosmicCache\ObjectCache\DropInGenerator;
	use PHPUnit\Framework\TestCase;

	class DropInGeneratorTest extends TestCase {

		public function test_prefix_is_versioned_and_depends_on_table_prefix(): void {
			$previous = isset( $GLOBALS['table_prefix'] ) ? $GLOBALS['table_prefix'] : null;

			try {
				$GLOBALS['table_prefix'] = 'wp_';
				$first = DropInGenerator::prefix( array() );
				$GLOBALS['table_prefix'] = 'wp2_';
				$second = DropInGenerator::prefix( array() );

				$this->assertMatchesRegularExpression( '/^cosmic_v2_[a-f0-9]{16}$/', $first );
				$this->assertMatchesRegularExpression( '/^cosmic_v2_[a-f0-9]{16}$/', $second );
				$this->assertNotSame( $first, $second );

				$this->assertSame( 'cosmic_v2_mysite', DropInGenerator::prefix( array( 'object_cache_prefix' => 'my*site?' ) ) );
			} finally {
				if ( null === $previous ) {
					unset( $GLOBALS['table_prefix'] );
				} else {
					$GLOBALS['table_prefix'] = $previous;
				}
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_regeneration_flushes_old_prefix_and_preserves_adjacent_site(): void {
			if ( ! defined( 'DB_NAME' ) ) {
				define( 'DB_NAME', 'cosmic_test_db' );
			}
			if ( ! class_exists( 'Redis' ) ) {
				eval(
					'class Redis {
						const OPT_READ_TIMEOUT = 1;
						public static $store = array();
						public static $scans = array();
						public function setOption( $name, $value ) {}
						public function connect( $host, $port, $timeout ) { return true; }
						public function auth( $auth ) { return true; }
						public function select( $db ) { return true; }
						public function scan( &$it, $pattern, $count ) {
							self::$scans[] = $pattern;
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
			\Redis::$store = array(
				'cosmic_legacy:1:options:a'  => 'x',
				'cosmic_legacy2:1:options:b' => 'y',
				'cosmic_cosmic_test_db:1:options:c' => 'z',
			);
			\Redis::$scans = array();

			@mkdir( WP_CONTENT_DIR, 0777, true );
			$file = WP_CONTENT_DIR . '/object-cache.php';
			file_put_contents(
				$file,
				"<?php\n/* COSMIC_CACHE_GENERATED */\n\$cosmic_config = array (\n  'backend' => 'redis',\n  'prefix' => 'cosmic_legacy',\n);\n"
			);

			$settings = Config::sanitize(
				array(
					'object_cache_enabled' => true,
					'object_cache_backend' => 'redis',
					'object_cache_host'    => '127.0.0.1',
					'object_cache_port'    => 6379,
				)
			);

			try {
				$this->assertTrue( DropInGenerator::generate( $settings, true ) );
				$contents = (string) file_get_contents( $file );
				$prefix   = DropInGenerator::prefix( $settings );
				$this->assertStringContainsString( "'prefix' => '" . $prefix . "'", $contents );

				$this->assertArrayNotHasKey( 'cosmic_legacy:1:options:a', \Redis::$store );
				$this->assertArrayNotHasKey( 'cosmic_cosmic_test_db:1:options:c', \Redis::$store );
				$this->assertArrayHasKey( 'cosmic_legacy2:1:options:b', \Redis::$store );
				$this->assertContains( 'cosmic_legacy:*', \Redis::$scans );
				$this->assertContains( 'cosmic_cosmic_test_db:*', \Redis::$scans );
			} finally {
				@unlink( $file );
			}
		}
	}
}
