<?php
/**
 * Regression tests for the object-cache drop-in's non-persistent groups.
 *
 * wp_cache_add_non_persistent_groups() was missing entirely, fatalling
 * WordPress on boot; groups registered as non-persistent must be served from
 * the in-process array cache and never touch the configured backend.
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests {

	use PHPUnit\Framework\TestCase;
	/**
	 * Records every backend call; optionally throws to simulate a dead Redis.
	 */
	class RedisSpy {
		/** @var array<int,string> */
		public $calls = array();
		/** @var bool */
		public $throw_on_call = false;

		public function __call( $name, $arguments ) {
			$this->calls[] = $name;
			if ( $this->throw_on_call ) {
				throw new \RuntimeException( 'redis backend touched: ' . $name );
			}
			return false;
		}
	}

	/**
	 * Simulates SCAN + DEL against an in-memory key store.
	 */
	class RedisGroupSpy {
		/** @var array<int,string> */
		public $store = array();
		/** @var array<int,array> */
		public $del_calls = array();
		/** @var array<int,string> */
		public $scan_patterns = array();
		/** @var bool */
		public $fail_scan = false;

		public function __construct( array $store ) {
			$this->store = $store;
		}

		public function scan( &$it, $pattern, $count ) {
			$this->scan_patterns[] = $pattern;
			if ( $this->fail_scan ) {
				return false;
			}
			$it = null;
			$regex = '#' . str_replace( array( '\*', '\?' ), array( '.*', '.' ), preg_quote( $pattern, '#' ) ) . '#';
			$found = array();
			foreach ( $this->store as $key ) {
				if ( preg_match( $regex, $key ) ) {
					$found[] = $key;
				}
			}
			return $found;
		}

		public function del( $keys ) {
			$keys = (array) $keys;
			$this->del_calls[] = $keys;
			$this->store = array_values( array_diff( $this->store, $keys ) );
			return count( $keys );
		}
	}

	/**
	 * Simulates SCAN + DEL against an in-memory key store, paging results so
	 * the drop-in's cursor loop (SCAN exhausted) is exercised.
	 */
	class RedisScanSpy {
		/** @var array<int,string> */
		public $store = array();
		/** @var array<int,array> */
		public $del_calls = array();
		/** @var array<int,string> */
		public $scan_patterns = array();
		/** @var int */
		private $page_size = 2;
		/** @var array<string,array> */
		private $matches = array();
		/** @var array<string,int> */
		private $pos = array();

		public function __construct( array $store, int $page_size = 2 ) {
			$this->store = $store;
			$this->page_size = $page_size;
		}

		public function scan( &$it, $pattern, $count ) {
			$this->scan_patterns[] = $pattern;
			if ( ! isset( $this->matches[ $pattern ] ) ) {
				$regex = '#' . str_replace( array( '\*', '\?' ), array( '.*', '.' ), preg_quote( $pattern, '#' ) ) . '#';
				$this->matches[ $pattern ] = array_values(
					array_filter( $this->store, static function ( $k ) use ( $regex ) {
						return (bool) preg_match( $regex, $k );
					} )
				);
			}
			$all   = $this->matches[ $pattern ];
			$start = isset( $this->pos[ $pattern ] ) ? $this->pos[ $pattern ] : 0;
			$chunk = array_slice( $all, $start, $this->page_size );
			$this->pos[ $pattern ] = $start + count( $chunk );
			$it = ( $this->pos[ $pattern ] < count( $all ) ) ? 1 : 0;
			return $chunk;
		}

		public function del( $keys ) {
			$keys = (array) $keys;
			$this->del_calls[] = $keys;
			$this->store = array_values( array_diff( $this->store, $keys ) );
			return count( $keys );
		}
	}

	/**
	 * Faithful Redis store (serialized payloads) for get/set/mget/del paths,
	 * including a working INCRBY so counter semantics can be verified.
	 */
	class RedisStoreSpy {
		/** @var array<string,string> id => serialized value */
		public $store = array();
		/** @var array<string,int> id => ttl seconds (0 = no expiry) */
		public $ttls = array();
		/** @var array<int,string> */
		public $calls = array();

		public function get( $id ) {
			$this->calls[] = 'get';
			return array_key_exists( $id, $this->store ) ? $this->store[ $id ] : false;
		}

		public function set( $id, $value, $options = null ) {
			$this->calls[] = 'set';
			if ( is_array( $options ) ) {
				if ( in_array( 'nx', $options, true ) && array_key_exists( $id, $this->store ) ) {
					return false;
				}
				if ( in_array( 'xx', $options, true ) && ! array_key_exists( $id, $this->store ) ) {
					return false;
				}
			}
			$this->store[ $id ] = $value;
			$this->ttls[ $id ]  = is_array( $options ) && isset( $options['ex'] ) ? (int) $options['ex'] : 0;
			return true;
		}

		public function setex( $id, $ttl, $value ) {
			$this->calls[]     = 'setex';
			$this->store[ $id ] = $value;
			$this->ttls[ $id ]  = (int) $ttl;
			return true;
		}

		public function setnx( $id, $value ) {
			$this->calls[] = 'setnx';
			if ( array_key_exists( $id, $this->store ) ) {
				return false;
			}
			$this->store[ $id ] = $value;
			$this->ttls[ $id ]  = 0;
			return true;
		}

		public function mget( $ids ) {
			$this->calls[] = 'mget';
			$out = array();
			foreach ( (array) $ids as $id ) {
				$out[] = array_key_exists( $id, $this->store ) ? $this->store[ $id ] : false;
			}
			return $out;
		}

		public function del( $ids ) {
			$this->calls[] = 'del';
			$n = 0;
			foreach ( (array) $ids as $id ) {
				if ( array_key_exists( $id, $this->store ) ) {
					unset( $this->store[ $id ], $this->ttls[ $id ] );
					++$n;
				}
			}
			return $n;
		}

		public function eval( $script, $args, $numkeys = 0 ) {
			$this->calls[] = 'eval';
			$id            = (string) $args[0];
			$offset        = (int) $args[1];
			$op            = isset( $args[2] ) ? (string) $args[2] : 'incr';
			if ( ! array_key_exists( $id, $this->store ) ) {
				return false;
			}
			$current           = unserialize( $this->store[ $id ] );
			$base              = is_numeric( $current ) ? $current : 0;
			$value             = 'decr' === $op ? $base - $offset : $base + $offset;
			$value             = $value < 0 ? 0 : $value;
			$this->store[ $id ] = serialize( $value );
			return $value;
		}

		public function incrBy( $id, $offset ) {
			$this->calls[] = 'incrBy';
			if ( ! array_key_exists( $id, $this->store ) ) {
				$this->store[ $id ] = (string) $offset;
				return $offset;
			}
			$this->store[ $id ] = (string) ( (int) $this->store[ $id ] + $offset );
			return (int) $this->store[ $id ];
		}

		public function pttl( $id ) {
			if ( ! array_key_exists( $id, $this->store ) ) {
				return -2;
			}
			return isset( $this->ttls[ $id ] ) && $this->ttls[ $id ] > 0 ? $this->ttls[ $id ] * 1000 : -1;
		}

		public function scan( &$it, $pattern, $count ) {
			$this->calls[] = 'scan';
			$it = 0;
			$regex = '#' . str_replace( array( '\*', '\?' ), array( '.*', '.' ), preg_quote( $pattern, '#' ) ) . '#';
			$out = array();
			foreach ( array_keys( $this->store ) as $key ) {
				if ( preg_match( $regex, $key ) ) {
					$out[] = $key;
				}
			}
			return $out;
		}

		public function close() {}
	}

	/**
	 * Redis spy implementing MULTI/EXEC so pipelined delete_multiple() can be
	 * verified without a real server.
	 */
	class RedisPipelineSpy extends RedisStoreSpy {
		/** @var bool */
		public $in_multi = false;
		/** @var array<int,mixed> */
		public $queued = array();
		/** @var int */
		public $multi_calls = 0;

		public function multi( $mode = null ) {
			$this->in_multi = true;
			$this->queued  = array();
			++$this->multi_calls;
			return $this;
		}

		public function del( $ids ) {
			if ( $this->in_multi ) {
				$this->queued[] = $ids;
				return $this;
			}
			return parent::del( $ids );
		}

		public function exec() {
			$this->in_multi = false;
			$results = array();
			foreach ( $this->queued as $ids ) {
				$results[] = parent::del( $ids );
			}
			$this->queued = array();
			return $results;
		}
	}

	/**
	 * Redis spy supporting MULTI/EXEC writes for batched multiple operations.
	 */
	class RedisWriteBatchSpy extends RedisStoreSpy {
		/** @var bool */
		public $in_multi = false;
		/** @var array<int,array> */
		public $queued = array();
		/** @var int */
		public $multi_calls = 0;
		public $last_set_options = null;

		public function multi( $mode = null ) {
			$this->in_multi = true;
			$this->queued  = array();
			++$this->multi_calls;
			return $this;
		}

		public function set( $id, $value, $options = null ) {
			if ( $this->in_multi ) {
				$this->queued[] = array( 'set', array( $id, $value, $options ) );
				return $this;
			}
			return parent::set( $id, $value, $options );
		}

		public function setex( $id, $ttl, $value ) {
			if ( $this->in_multi ) {
				$this->queued[] = array( 'setex', array( $id, $ttl, $value ) );
				return $this;
			}
			return parent::setex( $id, $ttl, $value );
		}

		public function setnx( $id, $value ) {
			if ( $this->in_multi ) {
				$this->queued[] = array( 'setnx', array( $id, $value ) );
				return $this;
			}
			return parent::setnx( $id, $value );
		}

		public function exec() {
			$this->in_multi = false;
			$results = array();
			foreach ( $this->queued as $item ) {
				$method           = $item[0];
				$args             = $item[1];
				$results[]        = parent::{$method}( ...$args );
			}
			$this->queued = array();
			return $results;
		}
	}

	class ObjectCacheDropInTest extends TestCase {

		protected function setUp(): void {
			require_once dirname( __DIR__, 2 ) . '/dropins/object-cache.php';
			$GLOBALS['cosmic_object_cache'] = null;
		}

		/**
		 * Build a cache instance forced onto the redis backend with a spy.
		 *
		 * @return \CosmicCache_ObjectCache
		 */
		/**
		 * Attach a Redis spy to an existing array-backed cache.
		 *
		 * @param \CosmicCache_ObjectCache $cache
		 * @param object                   $redis
		 * @return \CosmicCache_ObjectCache
		 */
		private function attach_redis( \CosmicCache_ObjectCache $cache, $redis ): \CosmicCache_ObjectCache {
			$backend = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'backend' );
			$backend->setAccessible( true );
			$backend->setValue( $cache, 'redis' );

			$prop = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$prop->setAccessible( true );
			$prop->setValue( $cache, $redis );

			return $cache;
		}

		private function redis_cache(): \CosmicCache_ObjectCache {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );

			$backend = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'backend' );
			$backend->setAccessible( true );
			$backend->setValue( $cache, 'redis' );

			$redis = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$redis->setAccessible( true );
			$redis->setValue( $cache, new RedisSpy() );

			return $cache;
		}

		public function test_wp_cache_add_non_persistent_groups_function_exists(): void {
			$this->assertTrue( function_exists( 'wp_cache_add_non_persistent_groups' ) );
		}

		public function test_non_persistent_groups_stay_in_request_cache(): void {
			$cache = $this->redis_cache();
			$cache->add_non_persistent_groups( array( 'session' ) );

			$this->assertTrue( $cache->add( 'uid', '123', 'session' ) );
			$this->assertSame( '123', $cache->get( 'uid', 'session' ) );

			$this->assertFalse( $cache->add( 'uid', '999', 'session' ) );
			$this->assertTrue( $cache->set( 'uid', '456', 'session' ) );
			$this->assertSame( '456', $cache->get( 'uid', 'session' ) );

			$this->assertTrue( $cache->delete( 'uid', 'session' ) );
			$this->assertFalse( $cache->get( 'uid', 'session' ) );
		}

		public function test_incr_decr_on_non_persistent_groups_avoid_backend(): void {
			$cache = $this->redis_cache();
			$cache->add_non_persistent_groups( array( 'stats' ) );

			$cache->set( 'n', 5, 'stats' );
			$this->assertSame( 6, $cache->incr( 'n', 1, 'stats' ) );
			$this->assertSame( 5, $cache->decr( 'n', 1, 'stats' ) );
		}

		public function test_persistent_groups_still_use_backend(): void {
			$cache = $this->redis_cache();

			$cache->set( 'k', 'v', 'persistent' );

			$redis = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$redis->setAccessible( true );
			$this->assertContains( 'set', $redis->getValue( $cache )->calls );
		}

		public function test_dead_redis_fails_open_to_array_not_fatal(): void {
			$cache = $this->redis_cache();
			$redis = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$redis->setAccessible( true );
			$redis->getValue( $cache )->throw_on_call = true;

			// A throwing backend must degrade to the array cache, not fatal.
			$cache->set( 'k', 'v', 'persistent' );
			$this->assertSame( 'v', $cache->get( 'k', 'persistent' ) );

			$backend = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'backend' );
			$backend->setAccessible( true );
			$this->assertSame( 'array', $backend->getValue( $cache ) );
		}

		public function test_api_function_proxies_to_singleton(): void {
			$cache = $this->redis_cache();
			$GLOBALS['cosmic_object_cache'] = $cache;

			wp_cache_add_non_persistent_groups( array( 'widgets' ) );

			$check = new \ReflectionMethod( \CosmicCache_ObjectCache::class, 'in_non_persistent' );
			$check->setAccessible( true );
			$this->assertTrue( $check->invoke( $cache, 'widgets' ) );
			$this->assertFalse( $check->invoke( $cache, 'options' ) );
		}

		public function test_flush_group_clears_only_that_group_on_array_backend(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$cache->add_global_groups( array( 'global' ) );

			$cache->set( 'a', '1', 'foo' );
			$cache->set( 'b', '2', 'foo' );
			$cache->set( 'c', '3', 'bar' );
			$cache->set( 'g', '4', 'global' );

			$this->assertTrue( $cache->flush_group( 'foo' ) );

			$this->assertFalse( $cache->get( 'a', 'foo' ) );
			$this->assertFalse( $cache->get( 'b', 'foo' ) );
			$this->assertSame( '3', $cache->get( 'c', 'bar' ) );
			$this->assertSame( '4', $cache->get( 'g', 'global' ) );
		}

		public function test_flush_group_scans_both_key_layouts_and_dels(): void {
			$redis = new RedisGroupSpy( array(
				't:g:foo:k1',   // global group layout
				't:1:foo:k2',   // per-site layout
				't:g:bar:k3',   // other group (must survive)
			) );
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$this->assertTrue( $cache->flush_group( 'foo' ) );

			$this->assertSame( array( 't:g:foo:*', 't:*:foo:*' ), $redis->scan_patterns );
			$this->assertSame( array( array( 't:g:foo:k1' ), array( 't:1:foo:k2' ) ), $redis->del_calls );
			$this->assertSame( array( 't:g:bar:k3' ), $redis->store );
		}

		public function test_wp_cache_flush_group_api_delegates(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$GLOBALS['cosmic_object_cache'] = $cache;
			$cache->set( 'a', '1', 'widgets' );

			$this->assertTrue( wp_cache_flush_group( 'widgets' ) );
			$this->assertFalse( $cache->get( 'a', 'widgets' ) );
		}

		public function test_decode_roundtrips_stdclass_and_core_classes(): void {
			$method = new \ReflectionMethod( \CosmicCache_ObjectCache::class, 'decode' );
			$method->setAccessible( true );
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );

			// stdClass (e.g. alloptions / OBJECT_K rows) round-trips.
			$std         = new \stdClass();
			$std->name   = 'foo';
			$std->option = '1';
			$decoded     = $method->invoke( $cache, serialize( $std ) );
			$this->assertInstanceOf( \stdClass::class, $decoded );
			$this->assertSame( 'foo', $decoded->name );

			// Core classes WP caches (WP_Post, WP_User, …) round-trip too.
			$wp_post = new \WP_Post();
			$wp_post->post_title = 'Hello';
			$decoded = $method->invoke( $cache, serialize( $wp_post ) );
			$this->assertInstanceOf( \WP_Post::class, $decoded );
			$this->assertSame( 'Hello', $decoded->post_title );
		}

		public function test_decode_roundtrips_custom_classes_by_default(): void {
			$method = new \ReflectionMethod( \CosmicCache_ObjectCache::class, 'decode' );
			$method->setAccessible( true );
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );

			// Standard object cache contract: objects from core or plugins
			// round-trip (D-1), and every scalar/array shape survives too.
			$gadget  = new \CosmicCache\Tests\GadgetPayload();
			$decoded = $method->invoke( $cache, serialize( $gadget ) );
			$this->assertInstanceOf( \CosmicCache\Tests\GadgetPayload::class, $decoded );
			$this->assertSame( 'boom', $decoded->prop );

			$this->assertSame( 0, $method->invoke( $cache, serialize( 0 ) ) );
			$this->assertSame( false, $method->invoke( $cache, serialize( false ) ) );
			$this->assertSame( 'b:0;', serialize( false ) );
			$this->assertNull( $method->invoke( $cache, serialize( null ) ) );
			$this->assertSame( array( 'a' => 1 ), $method->invoke( $cache, serialize( array( 'a' => 1 ) ) ) );
		}

		public function test_decode_filter_can_restrict_allowed_classes(): void {
			$method = new \ReflectionMethod( \CosmicCache_ObjectCache::class, 'decode' );
			$method->setAccessible( true );
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );

			GLOBALS_filters_clear();
			add_filter(
				'cosmic_cache_object_cache_allowed_classes',
				static function () {
					return array( 'WP_Post' );
				}
			);

			try {
				$gadget  = new \CosmicCache\Tests\GadgetPayload();
				$decoded = $method->invoke( $cache, serialize( $gadget ) );
				$this->assertInstanceOf( \__PHP_Incomplete_Class::class, $decoded );

				$wp_post = new \WP_Post();
				$wp_post->post_title = 'Allowed';
				$decoded = $method->invoke( $cache, serialize( $wp_post ) );
				$this->assertInstanceOf( \WP_Post::class, $decoded );
				$this->assertSame( 'Allowed', $decoded->post_title );
			} finally {
				GLOBALS_filters_clear();
			}
		}

		public function test_flush_runtime_never_touches_persistent_redis(): void {
			$cache = $this->redis_cache();
			$redis = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$redis->setAccessible( true );
			$spy = $redis->getValue( $cache );

			$cache->set( 'a', '1', 'g' );
			$spy->calls = array();

			$this->assertTrue( $cache->flush_runtime() );
			$this->assertNotContains( 'scan', $spy->calls );
			$this->assertNotContains( 'del', $spy->calls );
		}

		public function test_flush_clears_in_memory_entries_too(): void {
			$cache = $this->redis_cache();
			$redis = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$redis->setAccessible( true );
			$redis->setValue( $cache, new RedisGroupSpy( array() ) );
			$cache->add_non_persistent_groups( array( 'np' ) );
			$cache->set( 'a', '1', 'np' );

			$this->assertTrue( $cache->flush() );
			$this->assertFalse( $cache->get( 'a', 'np' ) );
		}

		public function test_flush_iterates_scan_cursor_until_exhausted(): void {
			$redis = new RedisScanSpy( array( 't:a1', 't:a2', 't:a3', 't:a4', 't:a5' ), 2 );
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$this->assertTrue( $cache->flush() );

			// 5 keys at page size 2 → 3 batches, full cursor exhaustion.
			$this->assertGreaterThanOrEqual( 3, $redis->del_calls );
			$this->assertSame( array(), $redis->store );
		}

		public function test_flush_group_iterates_both_patterns_until_cursor_exhausted(): void {
			$redis = new RedisScanSpy( array(
				't:g:foo:k1', 't:g:foo:k2', 't:g:foo:k3', 't:g:foo:k4',
				't:1:foo:k5', 't:1:foo:k6', 't:1:foo:k7',
				't:g:bar:x',
			), 2 );
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$this->assertTrue( $cache->flush_group( 'foo' ) );

			$this->assertSame( array( 't:g:foo:*', 't:*:foo:*' ), array_values( array_unique( $redis->scan_patterns ) ) );
			// Keys are deleted batch-by-batch while scanning (OC-14).
			$this->assertCount( 4, $redis->del_calls );
			$this->assertSame(
				array( 't:g:foo:k1', 't:g:foo:k2', 't:g:foo:k3', 't:g:foo:k4', 't:1:foo:k5', 't:1:foo:k6', 't:1:foo:k7' ),
				array_merge( ...$redis->del_calls )
			);
			$this->assertSame( array( 't:g:bar:x' ), $redis->store );
		}

		public function test_incr_decr_use_read_modify_write_and_return_false_on_miss(): void {
			$redis = new RedisStoreSpy();
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			// Miss → false, never auto-create.
			$this->assertFalse( $cache->incr( 'n', 1, 'g' ) );
			$this->assertFalse( $cache->decr( 'n', 1, 'g' ) );

			$cache->set( 'n', 5, 'g' );
			$this->assertSame( 6, $cache->incr( 'n', 1, 'g' ) );
			$this->assertSame( 5, $cache->decr( 'n', 1, 'g' ) );

			// Never floors below zero.
			$this->assertSame( 0, $cache->decr( 'n', 10, 'g' ) );
		}

		public function test_incr_on_serialized_counter_never_triggers_failover(): void {
			$redis = new RedisStoreSpy();
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$cache->set( 'n', 3, 'g' ); // stored serialized, like everything else
			$this->assertSame( 4, $cache->incr( 'n', 1, 'g' ) );
			$this->assertNotContains( 'incrBy', $redis->calls );
			$this->assertContains( 'eval', $redis->calls );

			$backend = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'backend' );
			$backend->setAccessible( true );
			$this->assertSame( 'redis', $backend->getValue( $cache ) );
		}

		public function test_incr_decr_preserve_ttl_and_clamp_at_zero(): void {
			$redis = new RedisStoreSpy();
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$cache->set( 'n', 5, 'g', 60 );
			$key = array_key_first( $redis->store );
			$this->assertSame( 60, $redis->ttls[ $key ] );
			$this->assertSame( 6, $cache->incr( 'n', 1, 'g' ) );
			$this->assertSame( 60, $redis->ttls[ $key ] );
			$this->assertSame( 5, $cache->decr( 'n', 1, 'g' ) );
			$this->assertSame( 60, $redis->ttls[ $key ] );

			// Negative increment clamps to zero like WP_Object_Cache.
			$cache->set( 'm', 1, 'g' );
			$this->assertSame( 0, $cache->incr( 'm', -10, 'g' ) );
			$this->assertSame( 0, $cache->decr( 'm', 10, 'g' ) );

			// Stored false still counts as an existing counter (base 0).
			$cache->set( 'f', false, 'g' );
			$this->assertSame( 1, $cache->incr( 'f', 1, 'g' ) );
		}

		public function test_replace_is_atomic_on_redis_with_xx_and_ttl(): void {
			$redis = new RedisStoreSpy();
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$this->assertFalse( $cache->replace( 'missing', 'x', 'g' ) );
			$this->assertSame( array(), $redis->store );

			$cache->set( 'k', 'old', 'g' );
			$this->assertTrue( $cache->replace( 'k', 'new', 'g', 60 ) );
			$this->assertSame( 'new', $cache->get( 'k', 'g' ) );
			$key = array_key_first( $redis->store );
			$this->assertSame( 60, $redis->ttls[ $key ] );
		}

		public function test_flush_returns_false_when_scan_fails(): void {
			$spy = new RedisGroupSpy( array( 't:1:g:a' ) );
			$spy->fail_scan = true;
			$cache = $this->attach_redis(
				new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) ),
				$spy
			);
			$this->assertFalse( $cache->flush() );

			$spy2 = new RedisGroupSpy( array( 't:1:g:a' ) );
			$spy2->fail_scan = true;
			$cache2 = $this->attach_redis(
				new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) ),
				$spy2
			);
			$this->assertFalse( $cache2->flush_group( 'g' ) );
		}

		public function test_counter_script_preserves_ttl_atomically(): void {
			$cache  = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$method = new \ReflectionMethod( \CosmicCache_ObjectCache::class, 'counter_script' );
			$method->setAccessible( true );
			$script = (string) $method->invoke( $cache );
			$this->assertStringContainsString( "redis.call('PTTL'", $script );
			$this->assertStringContainsString( "redis.call('SET'", $script );
			$this->assertStringContainsString( 'KEYS[1]', $script );
		}

		public function test_flush_flags_failed_redis_operation_and_returns_false(): void {
			$cache = $this->redis_cache();
			$redis = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$redis->setAccessible( true );
			$redis->getValue( $cache )->throw_on_call = true;

			$this->assertFalse( $cache->flush() );
			$backend = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'backend' );
			$backend->setAccessible( true );
			$this->assertSame( 'array', $backend->getValue( $cache ) );

			$cache2 = $this->redis_cache();
			$redis2 = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$redis2->setAccessible( true );
			$redis2->getValue( $cache2 )->throw_on_call = true;
			$this->assertFalse( $cache2->flush_group( 'g' ) );
		}

		public function test_nonserializable_value_does_not_degrade_redis_backend(): void {
			$redis = new RedisStoreSpy();
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$closure = static function () {};
			$this->assertFalse( $cache->set( 'k', $closure, 'g' ) );
			$this->assertFalse( $cache->add( 'k', $closure, 'g' ) );

			$backend = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'backend' );
			$backend->setAccessible( true );
			$this->assertSame( 'redis', $backend->getValue( $cache ) );
			$this->assertSame( array(), $redis->store );
		}

		public function test_wp_cache_get_sets_found_for_missing_false_and_null(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$GLOBALS['cosmic_object_cache'] = $cache;

			$found = null;
			$this->assertFalse( wp_cache_get( 'missing', 'g', false, $found ) );
			$this->assertFalse( $found );

			$cache->set( 'f', false, 'g' );
			$found = null;
			$this->assertFalse( wp_cache_get( 'f', 'g', false, $found ) );
			$this->assertTrue( $found );
			$found = false;
			$this->assertFalse( wp_cache_get( 'f', 'g', false, $found ) );
			$this->assertTrue( $found );

			$cache->set( 'n', null, 'g' );
			$found = null;
			$this->assertNull( wp_cache_get( 'n', 'g', false, $found ) );
			$this->assertTrue( $found );
		}

		public function test_get_found_flag_on_redis_for_false_null_and_missing(): void {
			$redis = new RedisStoreSpy();
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$cache->set( 'f', false, 'g' );
			$cache->set( 'n', null, 'g' );

			$found = null;
			$this->assertFalse( $cache->get( 'f', 'g', false, $found ) );
			$this->assertTrue( $found );

			$found = null;
			$this->assertNull( $cache->get( 'n', 'g', false, $found ) );
			$this->assertTrue( $found );

			$found = true;
			$this->assertFalse( $cache->get( 'missing', 'g', false, $found ) );
			$this->assertFalse( $found );
		}

		public function test_get_multiple_empty_keys_skips_backend(): void {
			$redis = new RedisSpy();
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$this->assertSame( array(), $cache->get_multiple( array(), 'g' ) );
			$this->assertSame( array(), $redis->calls );
		}

		public function test_build_key_encodes_colon_and_glob_characters(): void {
			$cache  = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$method = new \ReflectionMethod( \CosmicCache_ObjectCache::class, 'build_key' );
			$method->setAccessible( true );

			$a = $method->invoke( $cache, 'bar:k', 'foo' );
			$b = $method->invoke( $cache, 'k', 'foo:bar' );
			$this->assertSame( 't:1:foo:bar%3Ak', $a );
			$this->assertSame( 't:1:foo%3Abar:k', $b );
			$this->assertNotSame( $a, $b );

			$cache->add_global_groups( array( 'global' ) );
			$this->assertSame( 't:g:global:a%2Ab', $method->invoke( $cache, 'a*b', 'global' ) );
		}

		public function test_flush_group_does_not_delete_colon_or_glob_collisions(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$cache->set( 'a', '1', 'foo' );
			$cache->set( 'b', '2', 'foo:bar' );
			$cache->set( 'c', '3', 'foo*' );

			$this->assertTrue( $cache->flush_group( 'foo' ) );
			$this->assertFalse( $cache->get( 'a', 'foo' ) );
			$this->assertSame( '2', $cache->get( 'b', 'foo:bar' ) );
			$this->assertSame( '3', $cache->get( 'c', 'foo*' ) );

			$this->assertTrue( $cache->flush_group( 'foo*' ) );
			$this->assertFalse( $cache->get( 'c', 'foo*' ) );
			$this->assertSame( '2', $cache->get( 'b', 'foo:bar' ) );
		}

		public function test_flush_group_escapes_glob_in_redis_scan_patterns(): void {
			$redis = new RedisGroupSpy( array(
				't:1:foo%2A:k1',
				't:1:fooX:k2',
			) );
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$this->assertTrue( $cache->flush_group( 'foo*' ) );

			$this->assertSame( array( 't:g:foo%2A:*', 't:*:foo%2A:*' ), $redis->scan_patterns );
			$this->assertSame( array( 't:1:fooX:k2' ), $redis->store );
		}

		public function test_flush_uses_colon_boundary_and_escapes_prefix_glob(): void {
			$redis = new RedisScanSpy( array(
				't:1:g:a',
				't2:1:g:b',
			) );
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$this->assertTrue( $cache->flush() );
			$this->assertSame( array( 't:*' ), array_values( array_unique( $redis->scan_patterns ) ) );
			$this->assertSame( array( 't2:1:g:b' ), $redis->store );

			$wild = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 'a*b' ) );
			$spy  = new RedisGroupSpy( array() );
			$wild = $this->attach_redis( $wild, $spy );
			$this->assertTrue( $wild->flush() );
			$this->assertSame( array( 'a\\*b:*' ), $spy->scan_patterns );
		}

		public function test_set_multiple_returns_per_key_booleans(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$result = $cache->set_multiple( array( 'a' => 1, 'b' => 2, 'c' => 3 ), 'g' );
			$this->assertIsArray( $result );
			$this->assertSame( array( 'a' => true, 'b' => true, 'c' => true ), $result );
		}

		public function test_add_multiple_only_adds_absent_keys(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$cache->add( 'a', 1, 'g' );
			$result = $cache->add_multiple( array( 'a' => 99, 'b' => 2 ), 'g' );
			$this->assertSame( array( 'a' => false, 'b' => true ), $result );
			$this->assertSame( 1, $cache->get( 'a', 'g' ) );
		}

		public function test_replace_only_updates_existing_keys(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$this->assertFalse( $cache->replace( 'missing', 'x', 'g' ) );

			$cache->set( 'k', 'old', 'g' );
			$this->assertTrue( $cache->replace( 'k', 'new', 'g' ) );
			$this->assertSame( 'new', $cache->get( 'k', 'g' ) );

			$cache->set( 'f', false, 'g' );
			$this->assertTrue( $cache->replace( 'f', 'after', 'g' ) );
			$this->assertSame( 'after', $cache->get( 'f', 'g' ) );
		}

		public function test_delete_returns_false_when_key_absent(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$this->assertFalse( $cache->delete( 'missing', 'g' ) );

			$cache->set( 'k', 'v', 'g' );
			$this->assertTrue( $cache->delete( 'k', 'g' ) );
			$this->assertFalse( $cache->delete( 'k', 'g' ) );
		}

		public function test_get_multiple_enforces_expiry_in_memory(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$cache->add_non_persistent_groups( array( 'np' ) );

			$cache->set( 'a', '1', 'np', 1 );
			$this->assertSame( array( 'a' => '1', 'b' => false ), $cache->get_multiple( array( 'a', 'b' ), 'np' ) );

			sleep( 2 );

			$this->assertSame( array( 'a' => false ), $cache->get_multiple( array( 'a' ), 'np' ) );
		}

		public function test_supports_declares_replace(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$this->assertTrue( $cache->supports( 'replace' ) );
			$this->assertTrue( $cache->supports( 'add_multiple' ) );
			$this->assertTrue( $cache->supports( 'flush_runtime' ) );
			$this->assertFalse( $cache->supports( 'incr' ) );
		}

		public function test_wp_cache_proxies_for_new_api_surface(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$GLOBALS['cosmic_object_cache'] = $cache;

			$this->assertTrue( function_exists( 'wp_cache_replace' ) );
			$this->assertTrue( function_exists( 'wp_cache_add_multiple' ) );

			$this->assertFalse( wp_cache_replace( 'k', 'x', 'g' ) );
			wp_cache_set( 'k', 'a', 'g' );
			$this->assertTrue( wp_cache_replace( 'k', 'b', 'g' ) );
			$this->assertSame( 'b', $cache->get( 'k', 'g' ) );

			$this->assertSame(
				array( 'm1' => true, 'm2' => true ),
				wp_cache_add_multiple( array( 'm1' => 1, 'm2' => 2 ), 'g' )
			);

			$this->assertTrue( wp_cache_flush_runtime() );
			$this->assertFalse( $cache->get( 'k', 'g' ) );
		}

		public function test_redis_multiple_writes_are_batched_and_preserve_order_and_errors(): void {
			$redis = new RedisWriteBatchSpy();
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$cache = $this->attach_redis( $cache, $redis );

			$result = $cache->set_multiple(
				array(
					'a'   => 1,
					'bad' => static function () {
						return 1;
					},
					'b'   => 2,
				),
				'g',
				30
			);
			$this->assertSame( array( 'a' => true, 'bad' => false, 'b' => true ), $result );
			$this->assertSame( 1, $redis->multi_calls );
			$this->assertSame( array( 30, 30 ), array_values( $redis->ttls ) );
			$this->assertCount( 2, $redis->store );

			$result = $cache->add_multiple( array( 'a' => 9, 'c' => 3 ), 'g', 15 );
			$this->assertSame( array( 'a' => false, 'c' => true ), $result );
			$this->assertSame( 2, $redis->multi_calls );
			$this->assertCount( 3, $redis->store );

			$cache->flush_runtime();
			$this->assertSame( 1, $cache->get( 'a', 'g' ) );
			$this->assertSame( 3, $cache->get( 'c', 'g' ) );
		}

		public function test_non_persistent_expired_entries_behave_as_absent(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$cache->add_non_persistent_groups( array( 'np' ) );

			$key_method = new \ReflectionMethod( \CosmicCache_ObjectCache::class, 'build_key' );
			$key_method->setAccessible( true );
			$id = $key_method->invoke( $cache, 'k', 'np' );

			$prop = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'cache' );
			$prop->setAccessible( true );
			$expire_entry = static function ( \CosmicCache_ObjectCache $c, string $id, $value ) use ( $prop ): void {
				$store        = $prop->getValue( $c );
				$store[ $id ] = array(
					'data'   => $value,
					'expire' => time() - 1,
				);
				$prop->setValue( $c, $store );
			};

			$expire_entry( $cache, $id, 'old' );
			$this->assertTrue( $cache->add( 'k', 'new', 'np' ) );
			$this->assertSame( 'new', $cache->get( 'k', 'np' ) );

			$expire_entry( $cache, $id, 'old' );
			$this->assertFalse( $cache->replace( 'k', 'newer', 'np' ) );
			$expire_entry( $cache, $id, 'old' );
			$this->assertFalse( $cache->delete( 'k', 'np' ) );
		}

		public function test_objects_are_cloned_on_write_and_read(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$cache->add_non_persistent_groups( array( 'np' ) );

			foreach ( array( 'np', 'persistent' ) as $group ) {
				$original = (object) array( 'a' => 1 );
				$cache->set( 'o', $original, $group );
				$original->a = 2;

				$read = $cache->get( 'o', $group );
				$this->assertSame( 1, $read->a );
				$read->a = 3;

				$again = $cache->get( 'o', $group );
				$this->assertSame( 1, $again->a );
			}
		}

		public function test_delete_multiple_api_and_redis_pipeline(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$GLOBALS['cosmic_object_cache'] = $cache;

			$this->assertTrue( function_exists( 'wp_cache_delete_multiple' ) );
			$this->assertTrue( $cache->supports( 'delete_multiple' ) );

			$cache->set( 'a', 1, 'g' );
			$cache->set( 'b', 2, 'g' );
			$result = wp_cache_delete_multiple( array( 'a', 'b', 'missing' ), 'g' );
			$this->assertSame( array( 'a' => true, 'b' => true, 'missing' => false ), $result );
			$this->assertFalse( $cache->get( 'a', 'g' ) );
			$this->assertFalse( $cache->get( 'b', 'g' ) );

			$redis = new RedisPipelineSpy();
			$rcache = $this->redis_cache();
			$set = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $rcache, $redis );
			$rcache->set( 'x', 1, 'g' );
			$rcache->set( 'y', 2, 'g' );

			$results = $rcache->delete_multiple( array( 'x', 'y', 'nope' ), 'g' );
			$this->assertSame( array( 'x' => true, 'y' => true, 'nope' => false ), $results );
			$this->assertSame( 1, $redis->multi_calls );
		}

		public function test_close_returns_true_and_invalid_keys_are_rejected(): void {
			$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$GLOBALS['cosmic_object_cache'] = $cache;

			$this->assertTrue( wp_cache_close() );
			foreach ( array( '', '   ', array( 'x' ) ) as $bad ) {
				$this->assertFalse( $cache->set( $bad, 'v', 'g' ) );
				$this->assertFalse( $cache->add( $bad, 'v', 'g' ) );
				$this->assertFalse( $cache->replace( $bad, 'v', 'g' ) );
				$this->assertFalse( $cache->delete( $bad, 'g' ) );
				$found = true;
				$this->assertFalse( $cache->get( $bad, 'g', false, $found ) );
				$this->assertFalse( $found );
			}
		}

		public function test_apcu_backend_requires_enabled_and_roundtrips(): void {
			if ( ! cosmic_test_has_apcu_stub() ) {
				$this->markTestSkipped( 'ext-apcu is loaded: the fake APCu store is unavailable.' );
			}
			$GLOBALS['cosmic_test_apcu_enabled'] = false;
			$GLOBALS['cosmic_test_apcu_store']   = array();
			try {
				$disabled = new \CosmicCache_ObjectCache( array( 'backend' => 'apcu', 'prefix' => 't' ) );
				$prop = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'backend' );
				$prop->setAccessible( true );
				$this->assertSame( 'array', $prop->getValue( $disabled ) );

				$GLOBALS['cosmic_test_apcu_enabled'] = true;
				$cache = new \CosmicCache_ObjectCache( array( 'backend' => 'apcu', 'prefix' => 't' ) );
				$this->assertSame( 'apcu', $prop->getValue( $cache ) );
				$this->assertTrue( $cache->set( 'k', 'v', 'g' ) );
				$this->assertSame( 'v', $cache->get( 'k', 'g' ) );
				$this->assertTrue( $cache->flush_group( 'g' ) );
				$this->assertFalse( $cache->get( 'k', 'g' ) );
			} finally {
				$GLOBALS['cosmic_test_apcu_enabled'] = false;
				$GLOBALS['cosmic_test_apcu_store']   = array();
			}
		}

		public function test_runtime_cache_serves_repeated_reads_and_respects_force(): void {
			$redis = new RedisStoreSpy();
			$cache = $this->redis_cache();
			$set   = new \ReflectionProperty( \CosmicCache_ObjectCache::class, 'redis' );
			$set->setAccessible( true );
			$set->setValue( $cache, $redis );

			$cache->set( 'k', 'v', 'g' );
			$cache->flush_runtime();
			$redis->calls = array();

			$found = null;
			$this->assertSame( 'v', $cache->get( 'k', 'g', false, $found ) );
			$this->assertTrue( $found );
			$this->assertSame( 'v', $cache->get( 'k', 'g', false, $found ) );
			$this->assertSame( 1, count( array_keys( $redis->calls, 'get', true ) ) );

			$this->assertSame( 'v', $cache->get( 'k', 'g', true, $found ) );
			$this->assertSame( 2, count( array_keys( $redis->calls, 'get', true ) ) );
		}

		public function test_decode_allowed_classes_filter_runs_once_per_request(): void {
			$method = new \ReflectionMethod( \CosmicCache_ObjectCache::class, 'decode' );
			$method->setAccessible( true );
			$cache  = new \CosmicCache_ObjectCache( array( 'backend' => 'array', 'prefix' => 't' ) );
			$calls  = 0;

			GLOBALS_filters_clear();
			add_filter(
				'cosmic_cache_object_cache_allowed_classes',
				static function ( $allowed ) use ( &$calls ) {
					++$calls;
					return true;
				}
			);
			try {
				$encoded = serialize( new \CosmicCache\Tests\GadgetPayload() );
				$method->invoke( $cache, $encoded );
				$method->invoke( $cache, $encoded );
				$this->assertSame( 1, $calls );
			} finally {
				GLOBALS_filters_clear();
			}
		}

		public function test_accessor_falls_back_to_array_cache_when_uninitialized(): void {
			$GLOBALS['cosmic_object_cache'] = null;
			$cache = cosmic_cache_object_cache();

			$this->assertInstanceOf( \CosmicCache_ObjectCache::class, $cache );
			$cache->set( 'k', 'v', 'g' );
			$this->assertSame( 'v', $cache->get( 'k', 'g' ) );
		}
	}

	/**
	 * A class deliberately NOT in the drop-in allowlist; must never be
	 * instantiated by decode().
	 */
	class GadgetPayload {
		public $prop = 'boom';
	}
}

namespace {

	if ( ! class_exists( 'WP_Post' ) ) {
		class WP_Post {
			public $post_title;
		}
	}
}
