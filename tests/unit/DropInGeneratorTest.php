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
			if ( ! cosmic_test_has_redis_stub() ) {
				$this->markTestSkipped( 'ext-redis is loaded: the fake Redis class cannot be installed.' );
			}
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

		/**
		 * @runInSeparateProcess
		 */
		public function test_flush_active_removes_baked_current_and_legacy_namespaces(): void {
			if ( ! cosmic_test_has_redis_stub() ) {
				$this->markTestSkipped( 'ext-redis is loaded: the fake Redis class cannot be installed.' );
			}
			if ( ! defined( 'DB_NAME' ) ) {
				define( 'DB_NAME', 'cosmic_test_db' );
			}
			$GLOBALS['table_prefix'] = 'wp_';
			if ( ! class_exists( 'Redis' ) ) {
				eval(
					'class Redis {
						const OPT_READ_TIMEOUT = 1;
						public static $store = array();
						public static $scans = array();
						public static $hosts = array();
						public static $selected = -1;
						public function setOption( $name, $value ) {}
						public function connect( $host, $port, $timeout ) {
							self::$hosts[] = array( $host, $port, $timeout );
							return true;
						}
						public function auth( $auth ) { return true; }
						public function select( $db ) { self::$selected = (int) $db; return true; }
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

			@mkdir( WP_CONTENT_DIR, 0777, true );
			$file = WP_CONTENT_DIR . '/object-cache.php';
			file_put_contents(
				$file,
				"<?php\n/* COSMIC_CACHE_GENERATED */\n\$cosmic_config = array (\n"
				. "  'backend' => 'redis',\n  'prefix' => 'cosmic_v2_baked',\n"
				. "  'host' => '10.1.2.3',\n  'port' => 6381,\n"
				. "  'database' => 3,\n  'timeout' => 0.5,\n);\n"
			);

			$settings  = Config::sanitize(
				array(
					'object_cache_enabled' => true,
					'object_cache_backend' => 'redis',
					'object_cache_host'    => '127.0.0.1',
					'object_cache_port'    => 6379,
				)
			);
			$current   = DropInGenerator::prefix( $settings );
			$legacy    = 'cosmic_cosmic_test_db';
			\Redis::$store = array(
				'cosmic_v2_baked:1:g:k'  => 'old',
				$current . ':1:g:k'      => 'cur',
				$legacy . ':1:g:k'       => 'legacy',
				'cosmic_v2_baked2:1:g:k' => 'neighbor',
			);
			\Redis::$scans = array();
			\Redis::$hosts = array();

			try {
				$this->assertTrue( DropInGenerator::flush_active( $settings ) );
				$this->assertSame( array( 'cosmic_v2_baked2:1:g:k' => 'neighbor' ), \Redis::$store );
				$this->assertSame( 3, \Redis::$selected );
				$this->assertNotEmpty( \Redis::$hosts );
				$this->assertSame( '10.1.2.3', \Redis::$hosts[0][0] );
				$this->assertSame( 6381, \Redis::$hosts[0][1] );
				$this->assertContains( 'cosmic_v2_baked:*', \Redis::$scans );
				$this->assertContains( $current . ':*', \Redis::$scans );
				$this->assertContains( $legacy . ':*', \Redis::$scans );
			} finally {
				@unlink( $file );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_apcu_regeneration_flushes_old_and_current_namespaces_only(): void {
			if ( ! cosmic_test_has_apcu_stub() ) {
				$this->markTestSkipped( 'ext-apcu is loaded: the fake APCu store is unavailable.' );
			}
			if ( ! defined( 'DB_NAME' ) ) {
				define( 'DB_NAME', 'cosmic_apcu_db' );
			}
			$GLOBALS['table_prefix'] = 'wp_';
			@mkdir( WP_CONTENT_DIR, 0777, true );
			$file = WP_CONTENT_DIR . '/object-cache.php';
			file_put_contents(
				$file,
				"<?php\n/* COSMIC_CACHE_GENERATED */\n\$cosmic_config = array (\n"
				. "  'backend' => 'apcu',\n  'prefix' => 'cosmic_v2_old',\n"
				. "  'host' => '127.0.0.1',\n  'port' => 6379,\n"
				. "  'database' => 0,\n  'timeout' => 0.2,\n);\n"
			);

			$settings = Config::sanitize(
				array(
					'object_cache_enabled' => true,
					'object_cache_backend' => 'apcu',
				)
			);
			$current  = DropInGenerator::prefix( $settings );
			$legacy   = 'cosmic_cosmic_apcu_db';
			$GLOBALS['cosmic_test_apcu_enabled'] = true;
			$GLOBALS['cosmic_test_apcu_store']   = array(
				'cosmic_v2_old:1:g:k'  => array( 'value' => 'old', 'expire' => 0 ),
				$current . ':1:g:k'    => array( 'value' => 'cur', 'expire' => 0 ),
				$legacy . ':1:g:k'     => array( 'value' => 'legacy', 'expire' => 0 ),
				'cosmic_v2_old2:1:g:k' => array( 'value' => 'neighbor', 'expire' => 0 ),
			);

			try {
				$this->assertTrue( DropInGenerator::generate( $settings, true ) );
				$contents = (string) file_get_contents( $file );
				$this->assertStringContainsString( "'backend' => 'apcu'", $contents );
				$this->assertSame(
					array( 'cosmic_v2_old2:1:g:k' => array( 'value' => 'neighbor', 'expire' => 0 ) ),
					$GLOBALS['cosmic_test_apcu_store']
				);
			} finally {
				@unlink( $file );
				$GLOBALS['cosmic_test_apcu_enabled'] = false;
				$GLOBALS['cosmic_test_apcu_store']   = array();
				$GLOBALS['cosmic_test_apcu_ttls']    = array();
			}
		}
	}
}
