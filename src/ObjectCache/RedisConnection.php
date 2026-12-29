<?php
/**
 * Redis connection settings resolution shared by the generator, Status and UI.
 *
 * Connection host/port/database/timeout/prefix live in the plugin settings.
 * Secrets (username/password) and TLS/database overrides are read at runtime
 * from constants or environment variables defined in wp-config.php, so they
 * are never written to the compiled config.php or baked into the drop-in.
 *
 * Supported names (constant or environment variable, same name):
 * - COSMIC_CACHE_REDIS_USERNAME
 * - COSMIC_CACHE_REDIS_PASSWORD
 * - COSMIC_CACHE_REDIS_TLS
 * - COSMIC_CACHE_REDIS_DATABASE
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\ObjectCache;

final class RedisConnection {

	public const DEFAULT_HOST    = '127.0.0.1';
	public const DEFAULT_PORT    = 6379;
	public const DEFAULT_TIMEOUT = 0.2;
	public const MIN_TIMEOUT     = 0.05;
	public const MAX_TIMEOUT     = 10.0;
	public const MAX_DATABASE    = 65535;

	/**
	 * Read a connection option from a constant or environment variable.
	 *
	 * @param string $name Short name without the COSMIC_CACHE_REDIS_ prefix.
	 * @return mixed Null when neither a constant nor an env var is set.
	 */
	public static function envOrConstant( string $name ) {
		$key = 'COSMIC_CACHE_REDIS_' . $name;
		if ( defined( $key ) ) {
			return constant( $key );
		}
		$value = getenv( $key );
		if ( false !== $value ) {
			return $value;
		}
		if ( isset( $_ENV[ $key ] ) ) {
			return $_ENV[ $key ];
		}
		if ( isset( $_SERVER[ $key ] ) ) {
			return $_SERVER[ $key ];
		}
		return null;
	}

	/**
	 * Whether a Redis password is configured via constant/env.
	 *
	 * @return bool
	 */
	public static function passwordConfigured(): bool {
		$password = self::envOrConstant( 'PASSWORD' );
		return is_scalar( $password ) && '' !== (string) $password;
	}

	/**
	 * Validate a configured Redis host.
	 *
	 * @param mixed $host
	 * @return string
	 */
	public static function sanitizeHost( $host ): string {
		$host = trim( is_scalar( $host ) ? (string) $host : '' );
		if ( '' === $host || 1 !== preg_match( '/^[A-Za-z0-9._:\-\[\]]+$/', $host ) ) {
			return self::DEFAULT_HOST;
		}
		return strtolower( $host );
	}

	/**
	 * Validate a configured Redis port.
	 *
	 * @param mixed $port
	 * @return int
	 */
	public static function sanitizePort( $port ): int {
		$port = (int) $port;
		return ( $port >= 1 && $port <= 65535 ) ? $port : self::DEFAULT_PORT;
	}

	/**
	 * Validate a configured Redis database index.
	 *
	 * @param mixed $database
	 * @return int
	 */
	public static function sanitizeDatabase( $database ): int {
		$database = (int) $database;
		return ( $database >= 0 && $database <= self::MAX_DATABASE ) ? $database : 0;
	}

	/**
	 * Validate a connection/read timeout in seconds.
	 *
	 * @param mixed $timeout
	 * @return float
	 */
	public static function sanitizeTimeout( $timeout ): float {
		if ( ! is_scalar( $timeout ) || ! is_numeric( $timeout ) ) {
			return self::DEFAULT_TIMEOUT;
		}
		$timeout = (float) $timeout;
		if ( $timeout < self::MIN_TIMEOUT || $timeout > self::MAX_TIMEOUT ) {
			return self::DEFAULT_TIMEOUT;
		}
		return round( $timeout, 2 );
	}

	/**
	 * Resolve the effective connection settings for host/port/database/timeout.
	 *
	 * @param array<string,mixed> $settings Plugin settings.
	 * @return array{host:string,port:int,database:int,timeout:float,username:string,password:string,tls:bool,connect_host:string}
	 */
	public static function connection( array $settings ): array {
		$host = self::sanitizeHost( $settings['object_cache_host'] ?? self::DEFAULT_HOST );
		$port = self::sanitizePort( $settings['object_cache_port'] ?? self::DEFAULT_PORT );

		$database_override = self::envOrConstant( 'DATABASE' );
		$database          = null !== $database_override && '' !== $database_override
			? self::sanitizeDatabase( $database_override )
			: self::sanitizeDatabase( $settings['object_cache_database'] ?? 0 );

		$timeout  = self::sanitizeTimeout( $settings['object_cache_timeout'] ?? self::DEFAULT_TIMEOUT );
		$username = self::envOrConstant( 'USERNAME' );
		$password = self::envOrConstant( 'PASSWORD' );
		$tls_raw  = self::envOrConstant( 'TLS' );

		$username = is_scalar( $username ) ? trim( (string) $username ) : '';
		$password = is_scalar( $password ) ? (string) $password : '';
		$tls      = null !== $tls_raw && (bool) filter_var( $tls_raw, FILTER_VALIDATE_BOOLEAN );

		$connect_host = $tls ? 'tls://' . preg_replace( '#^tls://#i', '', $host ) : $host;

		return array(
			'host'         => $host,
			'port'         => $port,
			'database'     => $database,
			'timeout'      => $timeout,
			'username'     => $username,
			'password'     => $password,
			'tls'          => $tls,
			'connect_host' => $connect_host,
		);
	}

	/**
	 * Open an authenticated Redis connection using the resolved settings.
	 *
	 * Returns null when ext-redis is unavailable or the connection/auth/select
	 * fails; callers decide whether to log or ignore the failure.
	 *
	 * @param array<string,mixed> $settings Plugin settings.
	 * @param float|null          $timeout  Optional override for the connect timeout.
	 * @param string|null         $error    Receives the failure message.
	 * @return \Redis|null
	 */
	public static function connect( array $settings, ?float $timeout = null, ?string &$error = null ): ?\Redis {
		if ( ! class_exists( 'Redis' ) ) {
			$error = 'ext-redis is not installed';
			return null;
		}

		$config  = self::connection( $settings );
		$timeout = null !== $timeout ? max( self::MIN_TIMEOUT, $timeout ) : $config['timeout'];

		try {
			$redis = new \Redis();
			if ( defined( 'Redis::OPT_READ_TIMEOUT' ) ) {
				$redis->setOption( \Redis::OPT_READ_TIMEOUT, $timeout );
			}
			if ( $config['tls'] && defined( 'Redis::OPT_SSL_CONTEXT' ) ) {
				$redis->setOption(
					\Redis::OPT_SSL_CONTEXT,
					array(
						'verify_peer'      => true,
						'verify_peer_name' => true,
					)
				);
			}

			if ( ! $redis->connect( $config['connect_host'], $config['port'], $timeout ) ) {
				$error = 'connect failed';
				return null;
			}

			if ( '' !== $config['username'] || '' !== $config['password'] ) {
				$auth = '' !== $config['username']
					? array( $config['username'], $config['password'] )
					: $config['password'];
				if ( false === $redis->auth( $auth ) ) {
					$error = 'authentication failed';
					return null;
				}
			}

			if ( $config['database'] > 0 && false === $redis->select( $config['database'] ) ) {
				$error = 'database select failed';
				return null;
			}

			return $redis;
		} catch ( \Throwable $e ) {
			$error = $e->getMessage();
			return null;
		}
	}
}
