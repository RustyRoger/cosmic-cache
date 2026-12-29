<?php
/**
 * Redis connection settings tests (SEC-3, OC-4, D-3).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests { // phpcs:ignore

	use CosmicCache\Config;
	use CosmicCache\ObjectCache\DropInGenerator;
	use CosmicCache\ObjectCache\RedisConnection;
	use PHPUnit\Framework\TestCase;

class RedisConnectionTest extends TestCase {

	public function test_sanitizes_host_port_database_and_timeout(): void {
		$this->assertSame( '127.0.0.1', RedisConnection::sanitizeHost( "evil.com/path\n" ) );
		$this->assertSame( 'redis.example.com', RedisConnection::sanitizeHost( 'Redis.Example.COM' ) );
		$this->assertSame( 6379, RedisConnection::sanitizePort( '99999' ) );
		$this->assertSame( 6380, RedisConnection::sanitizePort( '6380' ) );
		$this->assertSame( 0, RedisConnection::sanitizeDatabase( '-1' ) );
		$this->assertSame( 4, RedisConnection::sanitizeDatabase( '4' ) );
		$this->assertSame( 0.2, RedisConnection::sanitizeTimeout( 'abc' ) );
		$this->assertSame( 0.2, RedisConnection::sanitizeTimeout( '99' ) );
		$this->assertSame( 0.5, RedisConnection::sanitizeTimeout( '0.5' ) );
	}

	public function test_connection_uses_settings_without_secrets(): void {
		$conn = RedisConnection::connection(
			array(
				'object_cache_host'     => 'Redis.Local',
				'object_cache_port'     => '6380',
				'object_cache_database' => 2,
				'object_cache_timeout'  => 0.4,
			)
		);

		$this->assertSame( 'redis.local', $conn['host'] );
		$this->assertSame( 6380, $conn['port'] );
		$this->assertSame( 2, $conn['database'] );
		$this->assertSame( 0.4, $conn['timeout'] );
		$this->assertSame( '', $conn['username'] );
		$this->assertSame( '', $conn['password'] );
		$this->assertFalse( $conn['tls'] );
		$this->assertSame( 'redis.local', $conn['connect_host'] );
	}

	/**
	 * @runInSeparateProcess
	 */
	public function test_constants_override_credentials_tls_and_database(): void {
		define( 'COSMIC_CACHE_REDIS_USERNAME', 'cacheuser' );
		define( 'COSMIC_CACHE_REDIS_PASSWORD', 's3cret' );
		define( 'COSMIC_CACHE_REDIS_TLS', true );
		define( 'COSMIC_CACHE_REDIS_DATABASE', 5 );

		$conn = RedisConnection::connection(
			array(
				'object_cache_host'     => 'redis.internal',
				'object_cache_port'     => 6380,
				'object_cache_database' => 1,
			)
		);

		$this->assertSame( 'cacheuser', $conn['username'] );
		$this->assertSame( 's3cret', $conn['password'] );
		$this->assertTrue( $conn['tls'] );
		$this->assertSame( 5, $conn['database'] );
		$this->assertSame( 'tls://redis.internal', $conn['connect_host'] );
		$this->assertTrue( RedisConnection::passwordConfigured() );
		$this->assertStringNotContainsString( 's3cret', (string) file_get_contents( dirname( __DIR__, 2 ) . '/dropins/object-cache.php' ) );
	}

	/**
	 * @runInSeparateProcess
	 */
	public function test_generated_dropin_bakes_non_secret_connection_fields_only(): void {
		if ( ! defined( 'DB_NAME' ) ) {
			define( 'DB_NAME', 'cosmic_test_db' );
		}
		if ( ! class_exists( 'Redis' ) ) {
			eval(
				'class Redis {
					const OPT_READ_TIMEOUT = 1;
					public function setOption( $name, $value ) {}
					public function connect( $host, $port, $timeout ) { return false; }
					public function auth( $auth ) { return true; }
					public function select( $db ) { return true; }
					public function scan( &$it, $pattern, $count ) { return array(); }
					public function del( $keys ) { return 0; }
					public function close() {}
				}'
			);
		}

		$settings = Config::sanitize(
			array(
				'object_cache_enabled'  => true,
				'object_cache_backend'  => 'redis',
				'object_cache_host'     => 'redis.internal',
				'object_cache_port'     => 6380,
				'object_cache_database' => 2,
				'object_cache_timeout'  => 0.5,
			)
		);

		$this->assertTrue( DropInGenerator::generate( $settings, true ) );
		$dropin = (string) file_get_contents( WP_CONTENT_DIR . '/object-cache.php' );
		@unlink( WP_CONTENT_DIR . '/object-cache.php' );

		$this->assertStringContainsString( "'database' => 2", $dropin );
		$this->assertStringContainsString( "'timeout' => 0.5", $dropin );
		$this->assertStringContainsString( "'host' => 'redis.internal'", $dropin );
		$this->assertStringContainsString( 'COSMIC_CACHE_REDIS_', $dropin );
		$this->assertStringContainsString( "'PASSWORD'", $dropin );
		$this->assertStringNotContainsString( 'object_cache_password', $dropin );
	}
	}
}
