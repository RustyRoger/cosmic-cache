<?php
/**
 * Cosmic Cache — object-cache drop-in.
 *
 * Generated at plugin activation/save by CosmicCache\ObjectCache\DropInGenerator.
 * Backend and connection details are baked in below. On a Redis connection
 * failure the cache fails open to an in-process array cache (site never breaks).
 *
 * @package cosmic-cache
 */

/*
 * COSMIC_CACHE_GENERATED v1.0.0
 * Machine marker. Used to identify this file as Cosmic-owned: foreign
 * drop-ins are never overwritten, and deactivation/uninstall only ever
 * remove a file carrying this marker.
 */

defined( 'ABSPATH' ) || exit;

if ( PHP_VERSION_ID < 70000 ) {
	// PHP too old to parse this drop-in's modern syntax. Fall back to the
	// WordPress core array cache so the site keeps working after the plugin
	// is removed from a legacy host.
	require_once ABSPATH . WPINC . '/class-wp-object-cache.php';

	if ( ! function_exists( 'wp_cache_init' ) ) {
		function wp_cache_init() {
			global $wp_object_cache;
			$wp_object_cache = new WP_Object_Cache();
		}
		function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
			global $wp_object_cache;
			return $wp_object_cache->add( $key, $data, $group, $expire );
		}
		function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
			global $wp_object_cache;
			return $wp_object_cache->set( $key, $data, $group, $expire );
		}
		function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
			global $wp_object_cache;
			$value = $wp_object_cache->get( $key, $group, $force );
			$hit   = false;
			if ( isset( $wp_object_cache->cache ) && is_array( $wp_object_cache->cache ) ) {
				$hit = isset( $wp_object_cache->cache[ $group ] )
					&& is_array( $wp_object_cache->cache[ $group ] )
					&& array_key_exists( $key, $wp_object_cache->cache[ $group ] );
			}
			$found = $hit || ( null !== $value && false !== $value );
			return $value;
		}
		function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
			$found = array();
			foreach ( (array) $keys as $key ) {
				$found[ $key ] = wp_cache_get( $key, $group, $force );
			}
			return $found;
		}
		function wp_cache_set_multiple( $data, $group = '', $expire = 0 ) {
			$results = array();
			foreach ( (array) $data as $key => $value ) {
				$results[ $key ] = wp_cache_set( $key, $value, $group, $expire );
			}
			return $results;
		}
		function wp_cache_add_multiple( $data, $group = '', $expire = 0 ) {
			$results = array();
			foreach ( (array) $data as $key => $value ) {
				$results[ $key ] = wp_cache_add( $key, $value, $group, $expire );
			}
			return $results;
		}
		function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
			global $wp_object_cache;
			return $wp_object_cache->replace( $key, $data, $group, $expire );
		}
		function wp_cache_delete( $key, $group = '' ) {
			global $wp_object_cache;
			return $wp_object_cache->delete( $key, $group );
		}
		function wp_cache_flush() {
			global $wp_object_cache;
			return $wp_object_cache->flush();
		}
		function wp_cache_flush_runtime() {
			global $wp_object_cache;
			return $wp_object_cache->flush();
		}
		function wp_cache_flush_group( $group ) {
			return false;
		}
		function wp_cache_incr( $key, $offset = 1, $group = '' ) {
			global $wp_object_cache;
			return $wp_object_cache->incr( $key, $offset, $group );
		}
		function wp_cache_decr( $key, $offset = 1, $group = '' ) {
			global $wp_object_cache;
			return $wp_object_cache->decr( $key, $offset, $group );
		}
		function wp_cache_close() {
			global $wp_object_cache;
			return $wp_object_cache->close();
		}
		function wp_cache_add_global_groups( $groups ) {
			global $wp_object_cache;
			$wp_object_cache->add_global_groups( $groups );
		}
		function wp_cache_add_non_persistent_groups( $groups ) {
			global $wp_object_cache;
			$wp_object_cache->add_non_persistent_groups( $groups );
		}
		function wp_cache_switch_to_blog( $blog_id ) {
			global $wp_object_cache;
			$wp_object_cache->switch_to_blog( $blog_id );
		}
		function wp_cache_supports( $feature ) {
			return false;
		}
		function wp_cache_reset() {
			global $wp_object_cache;
			$wp_object_cache = new WP_Object_Cache();
		}
	}
	$GLOBALS['wp_object_cache'] = new WP_Object_Cache();
	return;
}

if ( ! class_exists( 'CosmicCache_ObjectCache' ) ) :

	/**
	 * Object cache backend abstraction.
	 */
	class CosmicCache_ObjectCache {

		/**
		 * Backend: 'redis', 'apcu' or 'array' (after failover).
		 *
		 * @var string
		 */
		private $backend;

		/**
		 * Redis connection (phpredis).
		 *
		 * @var \Redis|null
		 */
		private $redis;

		/**
		 * Stable prefix.
		 *
		 * @var string
		 */
		private $prefix;

		/**
		 * In-process fallback storage.
		 *
		 * @var array
		 */
		private $cache = array();

		/**
		 * Request-scoped read cache for persistent backends (Redis/APCu).
		 *
		 * @var array
		 */
		private $runtime = array();

		/**
		 * Cached allowed_classes filter value for decode().
		 *
		 * @var true|array|null
		 */
		private $allowed_classes = null;

		/**
		 * Groups that are not per-site.
		 *
		 * @var array
		 */
		private $global_groups = array();

		/**
		 * Groups that are never persisted (request-only).
		 *
		 * @var array
		 */
		private $non_persistent_groups = array();

		/**
		 * Current multisite blog id.
		 *
		 * @var int
		 */
		private $blog_id = 1;

		/**
		 * Whether a backend failure was already logged.
		 *
		 * @var bool
		 */
		private $failed = false;

		/**
		 * Constructor.
		 *
		 * @param array $config Baked config: backend, host, port, database, timeout, prefix.
		 */
		public function __construct( array $config ) {
			$this->prefix = ! empty( $config['prefix'] ) ? $config['prefix'] : $this->default_prefix();
			$this->backend = isset( $config['backend'] ) ? $config['backend'] : 'array';

			if ( 'redis' === $this->backend && class_exists( 'Redis' ) ) {
				$this->redis = new Redis();
				try {
					$timeout = isset( $config['timeout'] ) ? (float) $config['timeout'] : 0.2;
					if ( $timeout < 0.05 || $timeout > 10 ) {
						$timeout = 0.2;
					}
					$host = isset( $config['host'] ) ? (string) $config['host'] : '127.0.0.1';
					$port = isset( $config['port'] ) ? (int) $config['port'] : 6379;
					if ( $port < 1 || $port > 65535 ) {
						$port = 6379;
					}

					$database_override = self::env_or_constant( 'DATABASE' );
					$database          = ( null !== $database_override && '' !== $database_override )
						? (int) $database_override
						: ( isset( $config['database'] ) ? (int) $config['database'] : 0 );
					$database          = max( 0, min( 65535, $database ) );

					$username = self::env_or_constant( 'USERNAME' );
					$password = self::env_or_constant( 'PASSWORD' );
					$username = is_scalar( $username ) ? trim( (string) $username ) : '';
					$password = is_scalar( $password ) ? (string) $password : '';

					$tls_raw = self::env_or_constant( 'TLS' );
					$tls     = null !== $tls_raw && '' !== $tls_raw && (bool) filter_var( $tls_raw, FILTER_VALIDATE_BOOLEAN );
					$connect_host = $tls ? 'tls://' . preg_replace( '#^tls://#i', '', $host ) : $host;

					if ( method_exists( $this->redis, 'setOption' ) && defined( 'Redis::OPT_READ_TIMEOUT' ) ) {
						$this->redis->setOption( constant( 'Redis::OPT_READ_TIMEOUT' ), $timeout );
					}
					if ( $tls && method_exists( $this->redis, 'setOption' ) && defined( 'Redis::OPT_SSL_CONTEXT' ) ) {
						$this->redis->setOption(
							constant( 'Redis::OPT_SSL_CONTEXT' ),
							array(
								'verify_peer'      => true,
								'verify_peer_name' => true,
							)
						);
					}

					if ( ! $this->redis->connect( $connect_host, $port, $timeout ) ) {
						throw new Exception( 'Redis connect failed' );
					}
					if ( '' !== $username || '' !== $password ) {
						$auth = '' !== $username
							? array( $username, $password )
							: $password;
						if ( false === $this->redis->auth( $auth ) ) {
							throw new Exception( 'Redis authentication failed' );
						}
					}
					if ( $database > 0 && false === $this->redis->select( $database ) ) {
						throw new Exception( 'Redis database select failed' );
					}
				} catch ( \Throwable $e ) {
					$this->backend = 'array';
					$this->redis   = null;
					$this->failover( $e->getMessage() );
				}
			} elseif ( 'redis' === $this->backend ) {
				// Backend requested but ext-redis is missing: never leave a
				// null-$redis 'redis' backend (that fatals on every op).
				$this->backend = 'array';
				$this->redis   = null;
				$this->failover( 'ext-redis not installed' );
			} elseif ( 'apcu' === $this->backend && ( ! function_exists( 'apcu_fetch' ) || ! function_exists( 'apcu_enabled' ) || ! apcu_enabled() ) ) {
				$this->backend = 'array';
				$this->failover( 'APCu extension not available or disabled' );
			}
		}

		/**
		 * Reset request-scoped state (called by wp_cache_init).
		 */
		public function init() {
			$this->cache   = array();
			$this->runtime = array();
		}

		/**
		 * Add only if not present.
		 *
		 * @param mixed  $key
		 * @param mixed  $data
		 * @param string $group
		 * @param int    $expire
		 * @return bool
		 */
		public function add( $key, $data, $group = '', $expire = 0 ) {
			if ( ! $this->is_valid_key( $key ) ) {
				return false;
			}
			if ( function_exists( 'wp_suspend_cache_addition' ) && wp_suspend_cache_addition() ) {
				return false;
			}
			$id   = $this->build_key( $key, $group );
			$data = $this->clone_value( $data );

			if ( $this->in_non_persistent( $group ) ) {
				if ( $this->local_exists( $id ) ) {
					return false;
				}
				$this->cache[ $id ] = array(
					'data'   => $data,
					'expire' => $expire > 0 ? time() + $expire : 0,
				);
				return true;
			}

			if ( 'redis' === $this->backend ) {
				$ttl = max( 0, (int) $expire );
				try {
					$encoded = $this->encode( $data );
				} catch ( \Throwable $e ) {
					// A non-serializable value must not fail over the whole
					// Redis backend for the rest of the request (OC-6).
					return false;
				}
				try {
					if ( $ttl > 0 ) {
						// Only set when absent (atomic).
						$ok = $this->redis->set( $id, $encoded, array( 'nx', 'ex' => $ttl ) );
					} else {
						$ok = $this->redis->setnx( $id, $encoded );
					}
					if ( $ok ) {
						$this->runtime_write( $id, $data, $ttl );
					}
					return (bool) $ok;
				} catch ( \Throwable $e ) {
					$this->failover_redis( $e );
				}
			}

			if ( 'apcu' === $this->backend ) {
				$ok = (bool) apcu_add( $id, $data, max( 0, (int) $expire ) );
				if ( $ok ) {
					$this->runtime_write( $id, $data, $expire );
				}
				return $ok;
			}

			if ( $this->local_exists( $id ) ) {
				return false;
			}
			$this->cache[ $id ] = array(
				'data'   => $data,
				'expire' => $expire > 0 ? time() + $expire : 0,
			);
			return true;
		}

		/**
		 * Set unconditionally.
		 *
		 * @param mixed  $key
		 * @param mixed  $data
		 * @param string $group
		 * @param int    $expire
		 * @return bool
		 */
		public function set( $key, $data, $group = '', $expire = 0 ) {
			if ( ! $this->is_valid_key( $key ) ) {
				return false;
			}
			$id   = $this->build_key( $key, $group );
			$data = $this->clone_value( $data );

			if ( $this->in_non_persistent( $group ) ) {
				$this->cache[ $id ] = array(
					'data'   => $data,
					'expire' => $expire > 0 ? time() + $expire : 0,
				);
				return true;
			}

			if ( 'redis' === $this->backend ) {
				$ttl = max( 0, (int) $expire );
				try {
					$encoded = $this->encode( $data );
				} catch ( \Throwable $e ) {
					return false;
				}
				try {
					$ok = $ttl > 0
						? $this->redis->setex( $id, $ttl, $encoded )
						: $this->redis->set( $id, $encoded );
					if ( $ok ) {
						$this->runtime_write( $id, $data, $ttl );
					}
					return (bool) $ok;
				} catch ( \Throwable $e ) {
					$this->failover_redis( $e );
				}
			}

			if ( 'apcu' === $this->backend ) {
				$ok = (bool) apcu_store( $id, $data, max( 0, (int) $expire ) );
				if ( $ok ) {
					$this->runtime_write( $id, $data, $expire );
				}
				return $ok;
			}

			$this->cache[ $id ] = array(
				'data'   => $data,
				'expire' => $expire > 0 ? time() + $expire : 0,
			);
			return true;
		}

		/**
		 * Get a value.
		 *
		 * @param mixed  $key
		 * @param string $group
		 * @param bool   $force
		 * @param bool   $found Set to whether the key existed (WP contract).
		 * @return mixed
		 */
		public function get( $key, $group = '', $force = false, &$found = null ) {
			$found = false;
			if ( ! $this->is_valid_key( $key ) ) {
				return false;
			}
			$id = $this->build_key( $key, $group );

			if ( $this->in_non_persistent( $group ) ) {
				return $this->local_read( $id, $found );
			}

			if ( ! $force ) {
				$hit = false;
				$cached = $this->runtime_read( $id, $hit );
				if ( $hit ) {
					$found = true;
					return $cached;
				}
			}

			if ( 'redis' === $this->backend ) {
				try {
					$value = $this->redis->get( $id );
					if ( false === $value ) {
						$found = false;
						return false;
					}
					$found   = true;
					$decoded = $this->decode( $value );
					$ttl     = $this->runtime_ttl_redis( $id );
					if ( null !== $ttl ) {
						$this->runtime_write( $id, $decoded, $ttl );
					}
					return $decoded;
				} catch ( \Throwable $e ) {
					$this->failover_redis( $e );
				}
			}

			if ( 'apcu' === $this->backend ) {
				$hit   = false;
				$value = apcu_fetch( $id, $hit );
				$found = (bool) $hit;
				if ( ! $found ) {
					return false;
				}
				$ttl = $this->runtime_ttl_apcu( $id );
				if ( null !== $ttl ) {
					$this->runtime_write( $id, $value, $ttl );
				}
				return $this->clone_value( $value );
			}

			return $this->local_read( $id, $found );
		}

		/**
		 * Get multiple values.
		 *
		 * @param array  $keys
		 * @param string $group
		 * @param bool   $force
		 * @return array
		 */
		public function get_multiple( $keys, $group = '', $force = false ) {
			$keys = (array) $keys;
			if ( empty( $keys ) ) {
				return array();
			}

			$found = array();
			$ids   = array();
			foreach ( $keys as $key ) {
				if ( ! $this->is_valid_key( $key ) ) {
					$found[ $key ] = false;
					continue;
				}
				$ids[ $key ] = $this->build_key( $key, $group );
			}
			if ( empty( $ids ) ) {
				return $found;
			}

			if ( $this->in_non_persistent( $group ) ) {
				foreach ( $ids as $key => $id ) {
					$found[ $key ] = $this->local_read( $id );
				}
				return $found;
			}

			if ( 'redis' === $this->backend ) {
				$missing = array();
				foreach ( $ids as $key => $id ) {
					if ( ! $force ) {
						$hit    = false;
						$cached = $this->runtime_read( $id, $hit );
						if ( $hit ) {
							$found[ $key ] = $cached;
							continue;
						}
					}
					$missing[ $key ] = $id;
				}
				if ( $missing ) {
					try {
						$values = $this->redis->mget( array_values( $missing ) );
						$i      = 0;
						foreach ( array_keys( $missing ) as $key ) {
							$found[ $key ] = ( false === $values[ $i ] ) ? false : $this->decode( $values[ $i ] );
							++$i;
						}
					} catch ( \Throwable $e ) {
						$this->failover_redis( $e );
					}
				}
				if ( count( $found ) >= count( $ids ) ) {
					return $found;
				}
			}

			if ( 'apcu' === $this->backend ) {
				foreach ( $ids as $key => $id ) {
					if ( ! $force ) {
						$hit    = false;
						$cached = $this->runtime_read( $id, $hit );
						if ( $hit ) {
							$found[ $key ] = $cached;
							continue;
						}
					}
					$hit   = false;
					$value = apcu_fetch( $id, $hit );
					if ( ! $hit ) {
						$found[ $key ] = false;
						continue;
					}
					$ttl = $this->runtime_ttl_apcu( $id );
					if ( null !== $ttl ) {
						$this->runtime_write( $id, $value, $ttl );
					}
					$found[ $key ] = $this->clone_value( $value );
				}
				return $found;
			}

			foreach ( $ids as $key => $id ) {
				if ( ! array_key_exists( $key, $found ) ) {
					$found[ $key ] = $this->local_read( $id );
				}
			}
			return $found;
		}

		/**
		 * Read from the in-process cache applying expiry (like get()).
		 *
		 * @param string $id
		 * @param bool   $found Set to whether the entry existed and was fresh.
		 * @return mixed
		 */
		private function local_read( $id, &$found = null ) {
			$found = false;
			if ( ! array_key_exists( $id, $this->cache ) ) {
				return false;
			}
			$entry = $this->cache[ $id ];
			if ( $entry['expire'] > 0 && time() > $entry['expire'] ) {
				unset( $this->cache[ $id ] );
				return false;
			}
			$found = true;
			return $this->clone_value( $entry['data'] );
		}

		/**
		 * Clone objects crossing the cache boundary, matching WP core.
		 *
		 * @param mixed $value
		 * @return mixed
		 */
		private function clone_value( $value ) {
			return is_object( $value ) ? clone $value : $value;
		}

		/**
		 * Read a request-scoped runtime entry for a persistent backend.
		 *
		 * @param string $id
		 * @param bool   $found
		 * @return mixed
		 */
		private function runtime_read( $id, &$found = null ) {
			$found = false;
			if ( ! array_key_exists( $id, $this->runtime ) ) {
				return false;
			}
			$entry = $this->runtime[ $id ];
			if ( $entry['expire'] > 0 && time() > $entry['expire'] ) {
				unset( $this->runtime[ $id ] );
				return false;
			}
			$found = true;
			return $this->clone_value( $entry['data'] );
		}

		/**
		 * Store a request-scoped runtime entry for a persistent backend.
		 *
		 * @param string $id
		 * @param mixed  $data
		 * @param int    $expire Seconds.
		 * @return void
		 */
		private function runtime_write( $id, $data, $expire = 0 ) {
			$ttl                  = max( 0, (int) $expire );
			$this->runtime[ $id ] = array(
				'data'   => $this->clone_value( $data ),
				'expire' => $ttl > 0 ? time() + $ttl : 0,
			);
		}

		/**
		 * Remaining TTL (seconds) of a Redis key, or null when unknown.
		 *
		 * @param string $id
		 * @return int|null
		 */
		private function runtime_ttl_redis( $id ) {
			if ( ! method_exists( $this->redis, 'pttl' ) ) {
				return null;
			}
			try {
				$ms = $this->redis->pttl( $id );
			} catch ( \Throwable $e ) {
				return null;
			}
			if ( ! is_numeric( $ms ) ) {
				return null;
			}
			$ms = (int) $ms;
			if ( -1 === $ms ) {
				return 0;
			}
			if ( $ms <= 0 ) {
				return null;
			}
			return max( 1, (int) ceil( $ms / 1000 ) );
		}

		/**
		 * Remaining TTL (seconds) of an APCu key, or null when unknown.
		 *
		 * @param string $id
		 * @return int|null
		 */
		private function runtime_ttl_apcu( $id ) {
			if ( ! function_exists( 'apcu_key_info' ) ) {
				return null;
			}
			$info = apcu_key_info( $id );
			if ( ! is_array( $info ) || ! isset( $info['ttl'] ) ) {
				return null;
			}
			return max( 0, (int) $info['ttl'] );
		}

		/**
		 * Reorder per-key batch results to match the input order.
		 *
		 * @param array $data    Input key => value map.
		 * @param array $results Results keyed by stringified key.
		 * @return array<int|string,bool>
		 */
		private function order_multiple_results( array $data, array $results ) {
			$ordered = array();
			foreach ( array_keys( $data ) as $key ) {
				$rk             = (string) $key;
				$ordered[ $rk ] = isset( $results[ $rk ] ) ? (bool) $results[ $rk ] : false;
			}
			return $ordered;
		}

		/**
		 * Add multiple values (only when absent). On Redis a single MULTI/EXEC
		 * batches all writes per call (OC-14).
		 *
		 * @param array  $data key => value
		 * @param string $group
		 * @param int    $expire
		 * @return array<int|string,bool> key => added?
		 */
		public function add_multiple( array $data, $group = '', $expire = 0 ) {
			if ( function_exists( 'wp_suspend_cache_addition' ) && wp_suspend_cache_addition() ) {
				return $this->order_multiple_results( $data, array() );
			}
			if ( 'redis' !== $this->backend || $this->in_non_persistent( $group )
				|| ! method_exists( $this->redis, 'multi' ) || ! method_exists( $this->redis, 'exec' ) ) {
				$results = array();
				foreach ( $data as $key => $value ) {
					$results[ (string) $key ] = $this->add( $key, $value, $group, $expire );
				}
				return $results;
			}

			$ttl     = max( 0, (int) $expire );
			$results = array();
			$pending = array();
			foreach ( $data as $key => $value ) {
				$rk = (string) $key;
				if ( ! $this->is_valid_key( $key ) ) {
					$results[ $rk ] = false;
					continue;
				}
				$value = $this->clone_value( $value );
				try {
					$encoded = $this->encode( $value );
				} catch ( \Throwable $e ) {
					$results[ $rk ] = false;
					continue;
				}
				$pending[ $rk ] = array(
					'key'     => $key,
					'id'      => $this->build_key( $key, $group ),
					'data'    => $value,
					'encoded' => $encoded,
				);
			}
			if ( empty( $pending ) ) {
				return $this->order_multiple_results( $data, $results );
			}

			try {
				$this->redis->multi();
				foreach ( $pending as $op ) {
					if ( $ttl > 0 ) {
						$this->redis->set( $op['id'], $op['encoded'], array( 'nx', 'ex' => $ttl ) );
					} else {
						$this->redis->setnx( $op['id'], $op['encoded'] );
					}
				}
				$raw = $this->redis->exec();
				if ( is_array( $raw ) ) {
					$i = 0;
					foreach ( $pending as $rk => $op ) {
						$ok = ! empty( $raw[ $i ] );
						$results[ $rk ] = $ok;
						if ( $ok ) {
							$this->runtime_write( $op['id'], $op['data'], $ttl );
						}
						++$i;
					}
					return $this->order_multiple_results( $data, $results );
				}
				foreach ( $pending as $rk => $op ) {
					$results[ $rk ] = false;
				}
				return $this->order_multiple_results( $data, $results );
			} catch ( \Throwable $e ) {
				$this->failover_redis( $e );
				foreach ( $pending as $rk => $op ) {
					$results[ $rk ] = $this->add( $op['key'], $op['data'], $group, $expire );
				}
				return $this->order_multiple_results( $data, $results );
			}
		}

		/**
		 * Set multiple values. On Redis a single MULTI/EXEC batches all
		 * writes per call (OC-14).
		 *
		 * @param array  $data key => value
		 * @param string $group
		 * @param int    $expire
		 * @return array<int|string,bool> key => stored?
		 */
		public function set_multiple( array $data, $group = '', $expire = 0 ) {
			if ( 'redis' !== $this->backend || $this->in_non_persistent( $group )
				|| ! method_exists( $this->redis, 'multi' ) || ! method_exists( $this->redis, 'exec' ) ) {
				$results = array();
				foreach ( $data as $key => $value ) {
					$results[ (string) $key ] = $this->set( $key, $value, $group, $expire );
				}
				return $results;
			}

			$ttl     = max( 0, (int) $expire );
			$results = array();
			$pending = array();
			foreach ( $data as $key => $value ) {
				$rk = (string) $key;
				if ( ! $this->is_valid_key( $key ) ) {
					$results[ $rk ] = false;
					continue;
				}
				$value = $this->clone_value( $value );
				try {
					$encoded = $this->encode( $value );
				} catch ( \Throwable $e ) {
					$results[ $rk ] = false;
					continue;
				}
				$pending[ $rk ] = array(
					'key'     => $key,
					'id'      => $this->build_key( $key, $group ),
					'data'    => $value,
					'encoded' => $encoded,
				);
			}
			if ( empty( $pending ) ) {
				return $this->order_multiple_results( $data, $results );
			}

			try {
				$this->redis->multi();
				foreach ( $pending as $op ) {
					if ( $ttl > 0 ) {
						$this->redis->setex( $op['id'], $ttl, $op['encoded'] );
					} else {
						$this->redis->set( $op['id'], $op['encoded'] );
					}
				}
				$raw = $this->redis->exec();
				if ( is_array( $raw ) ) {
					$i = 0;
					foreach ( $pending as $rk => $op ) {
						$ok = ! empty( $raw[ $i ] );
						$results[ $rk ] = $ok;
						if ( $ok ) {
							$this->runtime_write( $op['id'], $op['data'], $ttl );
						} else {
							unset( $this->runtime[ $op['id'] ] );
						}
						++$i;
					}
					return $this->order_multiple_results( $data, $results );
				}
				foreach ( $pending as $rk => $op ) {
					$results[ $rk ] = false;
					unset( $this->runtime[ $op['id'] ] );
				}
				return $this->order_multiple_results( $data, $results );
			} catch ( \Throwable $e ) {
				$this->failover_redis( $e );
				foreach ( $pending as $rk => $op ) {
					$results[ $rk ] = $this->set( $op['key'], $op['data'], $group, $expire );
				}
				return $this->order_multiple_results( $data, $results );
			}
		}

		/**
		 * Replace a value, only when the key already exists.
		 *
		 * @param mixed  $key
		 * @param mixed  $data
		 * @param string $group
		 * @param int    $expire
		 * @return bool
		 */
		public function replace( $key, $data, $group = '', $expire = 0 ) {
			if ( ! $this->is_valid_key( $key ) ) {
				return false;
			}
			$id   = $this->build_key( $key, $group );
			$data = $this->clone_value( $data );

			if ( $this->in_non_persistent( $group ) ) {
				if ( ! $this->local_exists( $id ) ) {
					return false;
				}
				$this->cache[ $id ] = array(
					'data'   => $data,
					'expire' => $expire > 0 ? time() + $expire : 0,
				);
				return true;
			}

			if ( 'redis' === $this->backend ) {
				$ttl = max( 0, (int) $expire );
				try {
					$encoded = $this->encode( $data );
				} catch ( \Throwable $e ) {
					return false;
				}
				try {
					// SET XX is atomic: the key is only replaced if it still
					// exists (OC-5). A positive TTL replaces any old expiry.
					if ( $ttl > 0 ) {
						$ok = (bool) $this->redis->set( $id, $encoded, array( 'xx', 'ex' => $ttl ) );
					} else {
						$ok = (bool) $this->redis->set( $id, $encoded, array( 'xx' ) );
					}
					if ( $ok ) {
						$this->runtime_write( $id, $data, $ttl );
					} else {
						unset( $this->runtime[ $id ] );
					}
					return $ok;
				} catch ( \Throwable $e ) {
					$this->failover_redis( $e );
				}
			}

			if ( 'apcu' === $this->backend ) {
				if ( ! apcu_exists( $id ) ) {
					unset( $this->runtime[ $id ] );
					return false;
				}
				$ok = (bool) apcu_store( $id, $data, max( 0, (int) $expire ) );
				if ( $ok ) {
					$this->runtime_write( $id, $data, $expire );
				}
				return $ok;
			}

			if ( ! $this->local_exists( $id ) ) {
				return false;
			}
			$this->cache[ $id ] = array(
				'data'   => $data,
				'expire' => $expire > 0 ? time() + $expire : 0,
			);
			return true;
		}

		/**
		 * Whether an in-process entry exists and has not expired.
		 *
		 * @param string $id
		 * @return bool
		 */
		private function local_exists( $id ) {
			if ( ! array_key_exists( $id, $this->cache ) ) {
				return false;
			}
			$entry = $this->cache[ $id ];
			if ( $entry['expire'] > 0 && time() > $entry['expire'] ) {
				unset( $this->cache[ $id ] );
				return false;
			}
			return true;
		}

		/**
		 * Does the key exist in storage (regardless of the stored value, which
		 * may legitimately be false)?
		 *
		 * @param string $key
		 * @param string $group
		 * @return bool
		 */
		private function exists( $key, $group = '' ) {
			$id = $this->build_key( $key, $group );

			if ( $this->in_non_persistent( $group ) ) {
				return $this->local_exists( $id );
			}

			if ( 'redis' === $this->backend ) {
				try {
					return (bool) $this->redis->exists( $id );
				} catch ( \Throwable $e ) {
					$this->failover_redis( $e );
				}
			}

			if ( 'apcu' === $this->backend ) {
				return (bool) apcu_exists( $id );
			}

			return $this->local_exists( $id );
		}

		/**
		 * Delete a value.
		 *
		 * @param mixed  $key
		 * @param string $group
		 * @return bool
		 */
		public function delete( $key, $group = '' ) {
			if ( ! $this->is_valid_key( $key ) ) {
				return false;
			}
			$id = $this->build_key( $key, $group );
			unset( $this->runtime[ $id ] );

			if ( $this->in_non_persistent( $group ) ) {
				$existed = $this->local_exists( $id );
				unset( $this->cache[ $id ] );
				return $existed;
			}

			if ( 'redis' === $this->backend ) {
				try {
					return 1 === $this->redis->del( $id );
				} catch ( \Throwable $e ) {
					$this->failover_redis( $e );
				}
			}

			if ( 'apcu' === $this->backend ) {
				return (bool) apcu_delete( $id );
			}

			$existed = $this->local_exists( $id );
			unset( $this->cache[ $id ] );
			return $existed;
		}

		/**
		 * Delete multiple values (Redis batches a single DEL per key through
		 * a pipeline; other backends delegate to delete()).
		 *
		 * @param array  $keys
		 * @param string $group
		 * @return array<int|string,bool>
		 */
		public function delete_multiple( array $keys, $group = '' ) {
			$results = array();
			if ( empty( $keys ) ) {
				return $results;
			}
			$ids        = array();
			$valid_keys = array();
			foreach ( $keys as $key ) {
				if ( ! $this->is_valid_key( $key ) ) {
					$results[ (string) $key ] = false;
					continue;
				}
				$ids[ $key ] = $this->build_key( $key, $group );
				$valid_keys[] = $key;
			}
			if ( empty( $ids ) ) {
				return $results;
			}

			if ( $this->in_non_persistent( $group ) ) {
				foreach ( $ids as $key => $id ) {
					$existed = $this->local_exists( $id );
					unset( $this->cache[ $id ] );
					$results[ (string) $key ] = $existed;
				}
				return $results;
			}

			if ( 'redis' === $this->backend && method_exists( $this->redis, 'multi' ) && method_exists( $this->redis, 'exec' ) ) {
				try {
					foreach ( $ids as $id ) {
						unset( $this->runtime[ $id ] );
					}
					$this->redis->multi();
					foreach ( $ids as $id ) {
						$this->redis->del( $id );
					}
					$deleted = $this->redis->exec();
					if ( is_array( $deleted ) ) {
						$i = 0;
						foreach ( $ids as $key => $id ) {
							$results[ (string) $key ] = 1 === (int) ( $deleted[ $i ] ?? 0 );
							++$i;
						}
						return $results;
					}
				} catch ( \Throwable $e ) {
					$this->failover_redis( $e );
				}
			}

			foreach ( $valid_keys as $key ) {
				$results[ (string) $key ] = $this->delete( $key, $group );
			}
			return $results;
		}

		/**
		 * Flush the entire cache (persistent backend + in-process entries).
		 *
		 * @return bool
		 */
		public function flush() {
			$success = true;
			if ( 'redis' === $this->backend ) {
				try {
					// Only flush keys under our prefix, iterating the SCAN
					// cursor until exhausted (>500 keys are returned in batches).
					// The colon boundary keeps adjacent prefixes (cosmic_wp and
					// cosmic_wp2) from being deleted, and glob characters in a
					// custom prefix are escaped (OC-3, SEC-4).
					$pattern = $this->escape_glob( $this->prefix ) . ':*';
					$it      = null;
					do {
						$batch = $this->redis->scan( $it, $pattern, 500 );
						if ( false === $batch ) {
							$success = false;
							break;
						}
						if ( is_array( $batch ) && $batch ) {
							$this->redis->del( $batch );
						}
					} while ( 0 !== (int) $it );
				} catch ( \Throwable $e ) {
					$success = false;
					$this->failover_redis( $e );
				}
			}

			if ( 'apcu' === $this->backend ) {
				// Scoped flush: only keys under our prefix. A raw global APCu
				// purge would nuke every key on the host (shared object cache
				// for other apps) and was removed for that reason (audit D7).
				$regex = '/^' . preg_quote( $this->prefix . ':', '/' ) . '/';
				if ( class_exists( 'APCUIterator' ) ) {
					foreach ( new APCUIterator( $regex, APC_ITER_KEY ) as $entry ) {
						apcu_delete( $entry['key'] );
					}
				} elseif ( function_exists( 'apcu_cache_info' ) ) {
					$info = apcu_cache_info();
					if ( is_array( $info ) && isset( $info['cache_list'] ) && is_array( $info['cache_list'] ) ) {
						foreach ( $info['cache_list'] as $entry ) {
							if ( isset( $entry['info'] ) && preg_match( $regex, (string) $entry['info'] ) ) {
								apcu_delete( (string) $entry['info'] );
							}
						}
					}
				}
			}

			// A full flush invalidates the request-scoped caches too.
			$this->cache   = array();
			$this->runtime = array();
			return $success;
		}

		/**
		 * Flush only the in-memory (request-scoped) caches, never the
		 * persistent backend. Mirrors WP's wp_cache_flush_runtime() contract.
		 *
		 * @return bool
		 */
		public function flush_runtime() {
			$this->cache   = array();
			$this->runtime = array();
			return true;
		}

		/**
		 * Flush one cache group (SPEC: group-scoped invalidation).
		 *
		 * Redis keys are `prefix:<blog_id>:<encoded_group>:<encoded_key>`
		 * (per-site) or `prefix:g:<encoded_group>:<encoded_key>` (global),
		 * so two unambiguous scan patterns cover both layouts without
		 * over-matching other groups. Group names are URL-encoded to keep
		 * ':' and Redis glob characters out of the key layout (OC-11,
		 * SEC-4). Keys are deleted batch-by-batch while scanning so large
		 * groups never accumulate in PHP memory (OC-14). In-process copies
		 * of the group are cleared too.
		 *
		 * @param string $group
		 * @return bool
		 */
		public function flush_group( $group ) {
			$group = (string) $group;
			if ( '' === $group ) {
				return false;
			}

			$encoded_group = rawurlencode( $group );
			$success       = true;

			if ( 'redis' === $this->backend ) {
				try {
					$base = $this->escape_glob( $this->prefix );
					foreach ( array(
						$base . ':g:' . $encoded_group . ':*',
						$base . ':*:' . $encoded_group . ':*',
					) as $pattern ) {
						$it = null;
						do {
							$batch = $this->redis->scan( $it, $pattern, 500 );
							if ( false === $batch ) {
								$success = false;
								break 2;
							}
							if ( is_array( $batch ) && $batch ) {
								$this->redis->del( $batch );
							}
						} while ( 0 !== (int) $it );
					}
				} catch ( \Throwable $e ) {
					$success = false;
					$this->failover_redis( $e );
				}
			}

			if ( 'apcu' === $this->backend ) {
				$regex = '/^' . preg_quote( $this->prefix . ':', '/' ) . '(?:g|\d+):' . preg_quote( $encoded_group, '/' ) . ':/';
				if ( class_exists( 'APCUIterator' ) ) {
					foreach ( new APCUIterator( $regex, APC_ITER_KEY ) as $entry ) {
						apcu_delete( $entry['key'] );
					}
				} elseif ( function_exists( 'apcu_cache_info' ) ) {
					$info = apcu_cache_info();
					if ( is_array( $info ) && isset( $info['cache_list'] ) && is_array( $info['cache_list'] ) ) {
						foreach ( $info['cache_list'] as $entry ) {
							if ( isset( $entry['info'] ) && preg_match( $regex, (string) $entry['info'] ) ) {
								apcu_delete( (string) $entry['info'] );
							}
						}
					}
				}
			}

			// Never leave a group's in-process copies behind.
			$this->purge_local_group( $group );

			return $success;
		}

		/**
		 * Purge every in-process entry belonging to a group.
		 *
		 * @param string $group
		 * @return void
		 */
		private function purge_local_group( $group ) {
			$encoded_group = rawurlencode( (string) $group );
			$match         = '/^' . preg_quote( $this->prefix . ':', '#' ) . '(?:g|\d+):' . preg_quote( $encoded_group, '#' ) . ':/';
			foreach ( array_keys( $this->cache ) as $id ) {
				if ( preg_match( $match, $id ) ) {
					unset( $this->cache[ $id ] );
				}
			}
			foreach ( array_keys( $this->runtime ) as $id ) {
				if ( preg_match( $match, $id ) ) {
					unset( $this->runtime[ $id ] );
				}
			}
		}

		/**
		 * Increment a counter. Returns false when the key does not exist (WP
		 * semantics — a counter is never auto-created) and clamps at zero.
		 *
		 * @param string $key
		 * @param int    $offset
		 * @param string $group
		 * @return int|false
		 */
		public function incr( $key, $offset = 1, $group = '' ) {
			if ( ! $this->is_valid_key( $key ) ) {
				return false;
			}
			return $this->adjust_counter( $key, $offset, $group, false );
		}

		/**
		 * Decrement a counter (never below zero). Returns false on a miss.
		 *
		 * @param string $key
		 * @param int    $offset
		 * @param string $group
		 * @return int|false
		 */
		public function decr( $key, $offset = 1, $group = '' ) {
			if ( ! $this->is_valid_key( $key ) ) {
				return false;
			}
			return $this->adjust_counter( $key, $offset, $group, true );
		}

		/**
		 * Atomic counter update with TTL preservation (OC-5).
		 *
		 * Redis uses a Lua script so the read-modify-write, zero clamp and
		 * TTL copy happen atomically and the serialized storage format
		 * (`i:5;`) is kept intact (raw INCRBY would hit WRONGTYPE and fail
		 * the backend over). Local entries keep their absolute expiry; APCu
		 * reads the remaining TTL with apcu_key_info() when available.
		 *
		 * @param string $key
		 * @param int    $offset
		 * @param string $group
		 * @param bool   $decrement
		 * @return int|float|false
		 */
		private function adjust_counter( $key, $offset, $group, $decrement ) {
			$id = $this->build_key( $key, $group );

			if ( $this->in_non_persistent( $group ) ) {
				return $this->adjust_local_counter( $id, $offset, $decrement );
			}

			// The request-scoped copy would become stale after a counter update.
			unset( $this->runtime[ $id ] );

			if ( 'redis' === $this->backend ) {
				try {
					$result = $this->redis->eval(
						$this->counter_script(),
						array( $id, (string) $offset, $decrement ? 'decr' : 'incr' ),
						1
					);
					if ( false === $result || null === $result ) {
						return false;
					}
					return $result + 0;
				} catch ( \Throwable $e ) {
					$this->failover_redis( $e );
				}
			}

			if ( 'apcu' === $this->backend ) {
				$hit     = false;
				$current = apcu_fetch( $id, $hit );
				if ( ! $hit ) {
					return false;
				}
				$value = $this->counter_value( $current, $offset, $decrement );
				$ttl   = 0;
				if ( function_exists( 'apcu_key_info' ) ) {
					$info = apcu_key_info( $id );
					if ( is_array( $info ) && isset( $info['ttl'] ) ) {
						$ttl = max( 0, (int) $info['ttl'] );
					}
				}
				apcu_store( $id, $value, $ttl );
				return $value;
			}

			return $this->adjust_local_counter( $id, $offset, $decrement );
		}

		/**
		 * Counter update in the request-scoped/array cache.
		 *
		 * @param string $id
		 * @param int    $offset
		 * @param bool   $decrement
		 * @return int|float|false
		 */
		private function adjust_local_counter( $id, $offset, $decrement ) {
			if ( ! $this->local_exists( $id ) ) {
				return false;
			}
			// Preserve the original absolute expiry timestamp.
			$this->cache[ $id ]['data'] = $this->counter_value( $this->cache[ $id ]['data'], $offset, $decrement );
			return $this->cache[ $id ]['data'];
		}

		/**
		 * Apply WP's counter semantics to a decoded value.
		 *
		 * @param mixed $current
		 * @param int   $offset
		 * @param bool  $decrement
		 * @return int|float
		 */
		private function counter_value( $current, $offset, $decrement ) {
			$base  = is_numeric( $current ) ? $current : 0;
			$value = $decrement ? $base - (int) $offset : $base + (int) $offset;
			return $value < 0 ? 0 : $value;
		}

		/**
		 * Lua script for atomic, TTL-preserving counter updates over the
		 * serialized values stored in Redis (OC-5).
		 *
		 * @return string
		 */
		private function counter_script() {
			return <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then
	return false
end
local base = 0
local i = string.match(raw, '^i:(%-?%d+);$')
if i then
	base = tonumber(i) or 0
else
	local d = string.match(raw, '^d:([^;]+);$')
	if d then
		base = tonumber(d) or 0
	else
		local s = string.match(raw, '^s:%d+:"(.*)";$')
		if s and tonumber(s) then
			base = tonumber(s)
		end
	end
end
local offset = tonumber(ARGV[1]) or 0
local value
if ARGV[2] == 'decr' then
	value = base - offset
else
	value = base + offset
end
if value < 0 then
	value = 0
end
local newraw
if value == math.floor(value) and math.abs(value) < 9007199254740991 then
	newraw = string.format('i:%d;', value)
else
	newraw = string.format('d:%.17g;', value)
end
local ttl = redis.call('PTTL', KEYS[1])
if ttl and ttl > 0 then
	redis.call('SET', KEYS[1], newraw, 'PX', ttl)
else
	redis.call('SET', KEYS[1], newraw)
end
return value
LUA;
		}

		/**
		 * Close the connection (WP documents wp_cache_close() as returning true).
		 *
		 * @return bool
		 */
		public function close() {
			if ( $this->redis ) {
				try {
					$this->redis->close();
				} catch ( \Throwable $e ) {
					// Ignore.
				}
			}
			return true;
		}

		/**
		 * Reset request-scoped state and return to the main site (wp_cache_reset).
		 *
		 * @return void
		 */
		public function reset() {
			$this->cache   = array();
			$this->runtime = array();
			$this->blog_id = 1;
		}

		/**
		 * Add global groups (not per-site).
		 *
		 * @param array $groups
		 */
		public function add_global_groups( $groups ) {
			$this->global_groups = array_merge( $this->global_groups, (array) $groups );
		}

		/**
		 * Add groups that must never be persisted (kept in the in-process cache).
		 *
		 * @param array $groups
		 */
		public function add_non_persistent_groups( $groups ) {
			$this->non_persistent_groups = array_merge( $this->non_persistent_groups, (array) $groups );
		}

		/**
		 * Whether a group must stay in the request-scoped array cache.
		 *
		 * @param string $group
		 * @return bool
		 */
		private function in_non_persistent( $group ) {
			return in_array( $group, $this->non_persistent_groups, true );
		}

		/**
		 * Switch multisite blog.
		 *
		 * @param int $blog_id
		 */
		public function switch_to_blog( $blog_id ) {
			$this->blog_id = (int) $blog_id;
		}

		/**
		 * Supports (WP ≥ 6.1).
		 *
		 * @param string $feature
		 * @return bool
		 */
		public function supports( $feature ) {
			switch ( $feature ) {
				case 'flush_runtime':
				case 'flush_group':
				case 'add_multiple':
				case 'set_multiple':
				case 'get_multiple':
				case 'delete_multiple':
				case 'replace':
					return true;
				default:
					return false;
			}
		}

		/**
		 * Validate a cache key like WP_Object_Cache::is_valid_key() (WP 6.1+).
		 * Integers and non-empty strings are valid; empty strings, arrays and
		 * objects are rejected with a doing_it_wrong notice.
		 *
		 * @param mixed $key
		 * @return bool
		 */
		private function is_valid_key( $key ) {
			if ( is_int( $key ) ) {
				return true;
			}
			if ( is_string( $key ) && '' !== trim( $key ) ) {
				return true;
			}
			if ( function_exists( '_doing_it_wrong' ) ) {
				$message = is_string( $key )
					? 'Cache key must not be an empty string.'
					: sprintf( 'Cache key must be an integer or a non-empty string, %s given.', gettype( $key ) );
				_doing_it_wrong( 'CosmicCache_ObjectCache::is_valid_key', $message, '6.1.0' );
			}
			return false;
		}

		/**
		 * Build the namespaced cache key (format v2).
		 *
		 * Components are URL-encoded so a ':' or a Redis glob character
		 * inside a group/key can never collide with another key or widen a
		 * flush_group SCAN pattern (OC-3, OC-11, SEC-4). Layout:
		 * `prefix:<blog_id>:<encoded_group>:<encoded_key>` for per-site
		 * entries and `prefix:g:<encoded_group>:<encoded_key>` for globals.
		 *
		 * @param string $key
		 * @param string $group
		 * @return string
		 */
		private function build_key( $key, $group ) {
			$group     = '' === $group || null === $group ? 'default' : (string) $group;
			$is_global = in_array( $group, $this->global_groups, true );
			$scope     = $is_global ? 'g' : (string) $this->blog_id;

			return $this->prefix . ':' . $scope . ':' . rawurlencode( $group ) . ':' . rawurlencode( (string) $key );
		}

		/**
		 * Escape Redis glob metacharacters for literal SCAN matching.
		 *
		 * @param string $value
		 * @return string
		 */
		private function escape_glob( $value ) {
			return addcslashes( (string) $value, '\\*?[]' );
		}

		/**
		 * Encode a value for storage.
		 *
		 * @param mixed $value
		 * @return string
		 */
		private function encode( $value ) {
			return serialize( $value );
		}

		/**
		 * Decode a stored value using standard PHP unserialization so any
		 * class WordPress or a plugin stored in the cache round-trips like
		 * it does with APCu and other drop-ins. Operators who want to tighten
		 * the surface can return an array of allowed class names from the
		 * cosmic_cache_object_cache_allowed_classes filter (default true =
		 * no restriction); the filter only runs for payloads that actually
		 * contain an object.
		 *
		 * @param string $value
		 * @return mixed
		 */
		private function decode( $value ) {
			$has_object = is_string( $value )
				&& ( false !== strpos( $value, 'O:' ) || false !== strpos( $value, 'C:' ) );

			if ( $has_object && function_exists( 'apply_filters' ) ) {
				if ( null === $this->allowed_classes ) {
					$allowed               = apply_filters( 'cosmic_cache_object_cache_allowed_classes', true );
					$this->allowed_classes = is_array( $allowed )
						? array_values( array_unique( array_map( 'strval', $allowed ) ) )
						: true;
				}
				if ( is_array( $this->allowed_classes ) ) {
					$decoded = @unserialize( $value, array( 'allowed_classes' => $this->allowed_classes ) );
					return false === $decoded && 'b:0;' !== $value ? false : $decoded;
				}
			}

			$decoded = @unserialize( $value );
			return false === $decoded && 'b:0;' !== $value ? false : $decoded;
		}

		/**
		 * Read a Redis connection option from a wp-config.php constant or
		 * environment variable (same name, COSMIC_CACHE_REDIS_*).
		 *
		 * @param string $name
		 * @return mixed|null
		 */
		private static function env_or_constant( $name ) {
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
		 * Stable default prefix from DB_NAME and table prefix, versioned so a
		 * key-format upgrade gets a clean namespace (D-8, OC-3).
		 *
		 * @return string
		 */
		private function default_prefix() {
			$db           = defined( 'DB_NAME' ) ? (string) DB_NAME : 'wp';
			$table_prefix = isset( $GLOBALS['table_prefix'] ) ? (string) $GLOBALS['table_prefix'] : 'wp_';
			return 'cosmic_v2_' . substr( md5( $db . '|' . $table_prefix ), 0, 16 );
		}

		/**
		 * Log a failover event.
		 *
		 * @param string $reason
		 */
		private function failover( $reason ) {
			if ( $this->failed ) {
				return;
			}
			$this->failed = true;
			if ( function_exists( 'error_log' ) ) {
				error_log( 'Cosmic Cache object cache failover to in-process array: ' . $reason );
			}
		}

		/**
		 * Recover from a live Redis failure: degrade to the in-process array
		 * backend so a mid-request Redis crash never fatals the site.
		 *
		 * @param \Throwable $e
		 */
		private function failover_redis( $e ) {
			if ( 'array' === $this->backend ) {
				return;
			}
			$this->backend = 'array';
			$this->redis   = null;
			$this->runtime = array();
			$this->failover( $e instanceof \Throwable ? $e->getMessage() : 'Redis operation failed' );
		}
	}

endif;

/**
 * Singleton accessor. Fail-open: if the generated bootstrap failed for any
 * reason (e.g. the config block was damaged) a working in-process array cache
 * is supplied so the site never crashes on a missing instance.
 *
 * @return CosmicCache_ObjectCache
 */
function cosmic_cache_object_cache() {
	global $cosmic_object_cache;
	if ( ! $cosmic_object_cache instanceof CosmicCache_ObjectCache ) {
		$db           = defined( 'DB_NAME' ) ? (string) DB_NAME : 'wp';
		$table_prefix = isset( $GLOBALS['table_prefix'] ) ? (string) $GLOBALS['table_prefix'] : 'wp_';
		$cosmic_object_cache = new CosmicCache_ObjectCache( array(
			'backend' => 'array',
			'prefix'  => 'cosmic_v2_' . substr( md5( $db . '|' . $table_prefix ), 0, 16 ),
		) );
	}
	return $cosmic_object_cache;
}

/* --- WordPress object cache API --- */

function wp_cache_init() {
	cosmic_cache_object_cache()->init();
}

function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
	return cosmic_cache_object_cache()->add( $key, $data, $group, $expire );
}

function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
	return cosmic_cache_object_cache()->set( $key, $data, $group, $expire );
}

function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
	$hit   = false;
	$value = cosmic_cache_object_cache()->get( $key, $group, $force, $hit );
	$found = (bool) $hit;
	return $value;
}

function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
	return cosmic_cache_object_cache()->get_multiple( $keys, $group, $force );
}

function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) {
	return cosmic_cache_object_cache()->set_multiple( $data, $group, $expire );
}

function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) {
	return cosmic_cache_object_cache()->add_multiple( $data, $group, $expire );
}

function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
	return cosmic_cache_object_cache()->replace( $key, $data, $group, $expire );
}

function wp_cache_delete( $key, $group = '' ) {
	return cosmic_cache_object_cache()->delete( $key, $group );
}

function wp_cache_delete_multiple( array $keys, $group = '' ) {
	return cosmic_cache_object_cache()->delete_multiple( $keys, $group );
}

function wp_cache_flush() {
	return cosmic_cache_object_cache()->flush();
}

function wp_cache_flush_runtime() {
	return cosmic_cache_object_cache()->flush_runtime();
}

function wp_cache_flush_group( $group ) {
	return cosmic_cache_object_cache()->flush_group( $group );
}

function wp_cache_incr( $key, $offset = 1, $group = '' ) {
	return cosmic_cache_object_cache()->incr( $key, $offset, $group );
}

function wp_cache_decr( $key, $offset = 1, $group = '' ) {
	return cosmic_cache_object_cache()->decr( $key, $offset, $group );
}

function wp_cache_close() {
	return cosmic_cache_object_cache()->close();
}

function wp_cache_add_global_groups( $groups ) {
	cosmic_cache_object_cache()->add_global_groups( $groups );
}

function wp_cache_add_non_persistent_groups( $groups ) {
	cosmic_cache_object_cache()->add_non_persistent_groups( $groups );
}

function wp_cache_switch_to_blog( $blog_id ) {
	cosmic_cache_object_cache()->switch_to_blog( $blog_id );
}

function wp_cache_supports( $feature ) {
	return cosmic_cache_object_cache()->supports( $feature );
}

/**
 * Deprecated alias kept for legacy plugins.
 */
function wp_cache_reset() {
	cosmic_cache_object_cache()->reset();
}

/* COSMIC_OC_CONFIG */
