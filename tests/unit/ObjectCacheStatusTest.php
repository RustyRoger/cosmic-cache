<?php
/**
 * Object-cache drop-in detection, backend probing and benchmark regression
 * tests (OC-9, QA-5, QA-12, LC-12, OC-10, OC-13).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests { // phpcs:ignore

	use CosmicCache\ObjectCache\Status;
	use PHPUnit\Framework\TestCase;

	class ObjectCacheStatusTest extends TestCase {

		/**
		 * @runInSeparateProcess
		 */
		public function test_baked_dropin_backend_and_config_are_authoritative(): void {
			if ( ! cosmic_test_has_apcu_stub() ) {
				$this->markTestSkipped( 'ext-apcu is loaded: the fake APCu store is unavailable.' );
			}
			@mkdir( WP_CONTENT_DIR, 0777, true );
			$file = WP_CONTENT_DIR . '/object-cache.php';
			file_put_contents(
				$file,
				"<?php\n/* COSMIC_CACHE_GENERATED */\n\$cosmic_config = array (\n"
				. "  'backend' => 'apcu',\n  'prefix' => 'cosmic_v2_test',\n"
				. "  'host' => 'redis.internal',\n  'port' => 6380,\n"
				. "  'database' => 2,\n  'timeout' => 0.5,\n);\n"
			);
			$GLOBALS['cosmic_test_apcu_enabled'] = false;

			try {
				$config = Status::dropin_config();
				$this->assertSame( 'apcu', $config['backend'] );
				$this->assertSame( 'cosmic_v2_test', $config['prefix'] );
				$this->assertSame( 'redis.internal', $config['host'] );
				$this->assertSame( 6380, $config['port'] );
				$this->assertSame( 2, $config['database'] );
				$this->assertSame( 0.5, $config['timeout'] );

				// Template text mentions redis/apcu, but the baked backend wins.
				$this->assertSame( 'apcu', Status::active_backend()['type'] );
				$this->assertNotContains( 'apcu', Status::available_backends() );

				$GLOBALS['cosmic_test_apcu_enabled'] = true;
				$this->assertContains( 'apcu', Status::available_backends() );
				$this->assertSame( 'apcu', Status::active_backend()['type'] );
			} finally {
				$GLOBALS['cosmic_test_apcu_enabled'] = false;
				@unlink( $file );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_redis_version_probe_uses_baked_connection_and_bounded_timeout(): void {
			if ( ! cosmic_test_has_redis_stub() ) {
				$this->markTestSkipped( 'ext-redis is loaded: the fake Redis class cannot be installed.' );
			}
			if ( ! class_exists( 'Redis' ) ) {
				eval(
					'class Redis {
						const OPT_READ_TIMEOUT = 1;
						const OPT_SSL_CONTEXT = 2;
						public static $connect = array();
						public static $options = array();
						public static $selected = 0;
						public static $closed = false;
						public function setOption( $name, $value ) { self::$options[ $name ] = $value; }
						public function connect( $host, $port, $timeout ) {
							self::$connect = array( $host, $port, $timeout );
							return true;
						}
						public function auth( $auth ) { return true; }
						public function select( $database ) { self::$selected = (int) $database; return true; }
						public function info( $section = null ) { return array( "redis_version" => "8.0.1" ); }
						public function close() { self::$closed = true; }
					}'
				);
			}
			@mkdir( WP_CONTENT_DIR, 0777, true );
			$file = WP_CONTENT_DIR . '/object-cache.php';
			file_put_contents(
				$file,
				"<?php\n/* COSMIC_CACHE_GENERATED */\n\$cosmic_config = array (\n"
				. "  'backend' => 'redis',\n  'prefix' => 'cosmic_v2_test',\n"
				. "  'host' => 'redis.internal',\n  'port' => 6380,\n"
				. "  'database' => 2,\n  'timeout' => 1.5,\n);\n"
			);

			try {
				$active = Status::active_backend();
				$this->assertSame( array( 'type' => 'redis', 'version' => '8.0.1' ), $active );
				$this->assertSame( 'redis.internal', \Redis::$connect[0] );
				$this->assertSame( 6380, \Redis::$connect[1] );
				// Bounded probe timeout instead of the configured 1.5s.
				$this->assertSame( 0.2, \Redis::$connect[2] );
				$this->assertSame( 0.2, \Redis::$options[1] );
				$this->assertSame( 2, \Redis::$selected );
				$this->assertTrue( \Redis::$closed );
			} finally {
				@unlink( $file );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_benchmark_uses_short_ttl_and_cleans_up_persistent_keys(): void {
			if ( ! cosmic_test_has_apcu_stub() ) {
				$this->markTestSkipped( 'ext-apcu is loaded: the fake APCu store is unavailable.' );
			}
			require_once dirname( __DIR__, 2 ) . '/dropins/object-cache.php';

			$GLOBALS['cosmic_test_apcu_enabled'] = true;
			$GLOBALS['cosmic_test_apcu_store']   = array();
			$GLOBALS['cosmic_test_apcu_ttls']    = array();
			$GLOBALS['cosmic_object_cache']      = new \CosmicCache_ObjectCache(
				array( 'backend' => 'apcu', 'prefix' => 'tb' )
			);

			try {
				$result = Status::benchmark( 5 );
				$this->assertTrue( $result['success'] );
				$this->assertSame( 5, $result['ops'] );
				foreach ( $GLOBALS['cosmic_test_apcu_ttls'] as $ttl ) {
					$this->assertSame( 5, $ttl );
				}
				$this->assertNotEmpty( $GLOBALS['cosmic_test_apcu_ttls'] );
				// Every benchmark key was removed from the persistent backend.
				$this->assertSame( array(), $GLOBALS['cosmic_test_apcu_store'] );
			} finally {
				$GLOBALS['cosmic_test_apcu_enabled'] = false;
				$GLOBALS['cosmic_test_apcu_store']   = array();
				$GLOBALS['cosmic_test_apcu_ttls']    = array();
				$GLOBALS['cosmic_object_cache']      = null;
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_benchmark_reports_failure_when_backend_fails_over_to_array(): void {
			if ( ! cosmic_test_has_redis_stub() ) {
				$this->markTestSkipped( 'ext-redis is loaded: cannot force a missing Redis class.' );
			}
			require_once dirname( __DIR__, 2 ) . '/dropins/object-cache.php';

			$previous_log = ini_get( 'error_log' );
			ini_set( 'error_log', '/dev/null' );
			$GLOBALS['cosmic_object_cache'] = new \CosmicCache_ObjectCache(
				array( 'backend' => 'redis', 'prefix' => 'tb' )
			);

			try {
				$result = Status::benchmark( 3 );
				$this->assertFalse( $result['success'] );
				$this->assertSame( 3, $result['ops'] );
			} finally {
				$GLOBALS['cosmic_object_cache'] = null;
				ini_set( 'error_log', false === $previous_log ? '' : (string) $previous_log );
			}
		}
	}
}
