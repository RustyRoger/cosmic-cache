<?php
/**
 * Object-cache drop-in generator (SPEC §8).
 *
 * Writes wp-content/object-cache.php from the source template, baking in the
 * backend + connection details. Never overwrites a non-Cosmic drop-in without
 * explicit confirmation.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\ObjectCache;

final class DropInGenerator {

	/**
	 * Version of the key layout/prefix format. Bump together with the
	 * drop-in's build_key format whenever an incompatible change ships.
	 */
	public const KEY_FORMAT_VERSION = 2;

	/**
	 * Generate (or remove when disabled) the object-cache drop-in.
	 *
	 * @param array<string,mixed> $settings
	 * @param bool                $force Overwrite a non-Cosmic drop-in.
	 * @return bool
	 */
	public static function generate( array $settings, bool $force = false ): bool {
		// Single-site only: refuse to write the object-cache drop-in on
		// multisite (blog_id is never initialized pre-boot, so every blog
		// would share site 1's keys, leaking alloptions across sites).
		if ( ! \CosmicCache\Config::multisiteAllowed() ) {
			return self::remove_if_cosmic();
		}

		if ( empty( $settings['object_cache_enabled'] ) ) {
			return self::remove_if_cosmic();
		}

		$backend = strtolower( trim( (string) ( $settings['object_cache_backend'] ?? 'redis' ) ) );
		if ( ! in_array( $backend, array( 'redis', 'apcu' ), true ) ) {
			\CosmicCache\Config::debug( 'object-cache', 'Unknown object-cache backend requested; refusing to generate drop-in' );
			if ( Status::dropin_is_cosmic() ) {
				self::flush_active( $settings );
				self::remove_if_cosmic();
			}
			return false;
		}

		if ( 'redis' === $backend && ! class_exists( 'Redis' ) ) {
			\CosmicCache\Config::debug( 'object-cache', 'Redis backend requested but ext-redis is not installed' );
			if ( Status::dropin_is_cosmic() ) {
				self::flush_active( $settings );
				self::remove_if_cosmic();
			}
			return false;
		}
		if ( 'apcu' === $backend && ! Status::apcuAvailable() ) {
			\CosmicCache\Config::debug( 'object-cache', 'APCu backend requested but ext-apcu is not installed or disabled' );
			if ( Status::dropin_is_cosmic() ) {
				self::flush_active( $settings );
				self::remove_if_cosmic();
			}
			return false;
		}

		// Never clobber a non-Cosmic drop-in without explicit confirmation.
		$existing_is_cosmic = Status::dropin_exists() && Status::dropin_is_cosmic();
		if ( Status::dropin_exists() && ! $existing_is_cosmic && ! $force ) {
			\CosmicCache\Config::debug( 'object-cache', 'Refusing to overwrite a non-Cosmic object-cache drop-in' );
			return false;
		}

		$existing = $existing_is_cosmic ? Status::dropin_config() : array(
			'backend'  => '',
			'prefix'   => '',
			'host'     => '',
			'port'     => 0,
			'database' => -1,
			'timeout'  => 0.0,
		);
		$old_prefixes = array();
		if ( '' !== $existing['prefix'] ) {
			$old_prefixes[] = $existing['prefix'];
		}
		// Always include the pre-versioning (1.1.x) prefix for this site so an
		// upgrade from a drop-in that predates the key format is cleaned too.
		$old_prefixes[] = self::legacy_prefix( $settings );

		$conn   = RedisConnection::connection( $settings );
		$config = array(
			'backend'  => $backend,
			'host'     => $conn['host'],
			'port'     => $conn['port'],
			'database' => $conn['database'],
			'timeout'  => $conn['timeout'],
			'prefix'   => self::prefix( $settings ),
		);

		// Suppressed read: a missing template (incomplete upload) fails
		// cleanly instead of printing warnings.
		$template = @file_get_contents( dirname( __DIR__, 2 ) . '/dropins/object-cache.php' );
		if ( false === $template ) {
			return false;
		}

		$config_code = "\$cosmic_config = " . var_export( $config, true ) . ";\n"
			. "global \$cosmic_object_cache, \$wp_object_cache;\n"
			. "\$cosmic_object_cache = new CosmicCache_ObjectCache( \$cosmic_config );\n"
			. "\$GLOBALS['wp_object_cache'] = \$cosmic_object_cache;\n";

		$dropin = str_replace( '/* COSMIC_OC_CONFIG */', $config_code, $template );

		$target = WP_CONTENT_DIR . '/object-cache.php';
		$ok     = \CosmicCache\Config::atomicWrite( $target, $dropin );

		if ( $ok ) {
			@chmod( $target, 0644 );
			// A fresh drop-in must not read stale data left behind while it was
			// absent (e.g. deactivation → reactivation), and a format upgrade
			// must drop the old namespace (D-8). Flush every distinct prefix
			// with a colon boundary so adjacent sites are never touched.
			$to_flush = array_unique( array_merge( $old_prefixes, array( $config['prefix'] ) ) );
			$old_conn = array();
			if ( '' !== $existing['backend'] && '' !== $existing['host'] ) {
				$old_conn = array(
					'object_cache_host'     => $existing['host'],
					'object_cache_port'     => $existing['port'],
					'object_cache_database' => $existing['database'],
					'object_cache_timeout'  => $existing['timeout'],
				);
			}
			foreach ( $to_flush as $prefix ) {
				$is_current     = $prefix === $config['prefix'];
				$flush_backend  = $is_current
					? $backend
					: ( '' !== $existing['backend'] ? $existing['backend'] : $backend );
				$flush_settings = $is_current || empty( $old_conn )
					? $settings
					: array_merge( $settings, $old_conn );
				self::flush_prefix( $prefix, $flush_settings, $flush_backend );
			}
		}

		return $ok;
	}

	/**
	 * Prefix produced by 1.1.x (pre key-format v2) for these settings.
	 *
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	private static function legacy_prefix( array $settings ): string {
		$override = trim( (string) ( $settings['object_cache_prefix'] ?? '' ) );
		$override = preg_replace( '/[^A-Za-z0-9_.\-]/', '', $override ) ?? '';
		$override = substr( $override, 0, 64 );
		if ( '' !== $override ) {
			return 'cosmic_' . $override;
		}
		$db = defined( 'DB_NAME' ) ? preg_replace( '/[^A-Za-z0-9_.\-]/', '', (string) DB_NAME ) : 'wp';
		return 'cosmic_' . ( '' !== (string) $db ? $db : 'wp' );
	}

	/**
	 * Flush the object-cache namespace(s) owned by Cosmic Cache for these
	 * settings (current + legacy prefixes, or the prefix baked in the active
	 * Cosmic drop-in). Used on deactivate/uninstall (OC-7) and regeneration.
	 *
	 * @param array<string,mixed> $settings
	 * @return bool True when no flush was needed or every flush succeeded.
	 */
	public static function flush_active( array $settings ): bool {
		$existing = Status::dropin_config();
		if ( Status::dropin_exists() && ! Status::dropin_is_cosmic() ) {
			// Foreign drop-in: its keys are not ours to delete.
			return true;
		}

		$prefixes = array();
		if ( '' !== $existing['prefix'] ) {
			$prefixes[] = $existing['prefix'];
		}
		if ( ! empty( $settings['object_cache_enabled'] ) || '' !== $existing['prefix'] ) {
			$prefixes[] = self::prefix( $settings );
			$prefixes[] = self::legacy_prefix( $settings );
		}
		$prefixes = array_values( array_unique( array_filter( $prefixes ) ) );
		if ( empty( $prefixes ) ) {
			return true;
		}

		$backend = '' !== $existing['backend']
			? $existing['backend']
			: strtolower( trim( (string) ( $settings['object_cache_backend'] ?? 'redis' ) ) );
		$flush_settings = $settings;
		if ( '' !== $existing['prefix'] && '' !== $existing['backend'] && '' !== $existing['host'] ) {
			$flush_settings = array_merge(
				$settings,
				array(
					'object_cache_host'     => $existing['host'],
					'object_cache_port'     => $existing['port'],
					'object_cache_database' => $existing['database'],
					'object_cache_timeout'  => $existing['timeout'],
				)
			);
		}
		$ok = true;
		foreach ( $prefixes as $prefix ) {
			if ( ! self::flush_prefix( $prefix, $flush_settings, $backend, true ) ) {
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * Delete every key under the given prefix in the Redis/APCu backend.
	 *
	 * Runs with a throwaway connection so it also works when the drop-in was
	 * not loaded (e.g. right after activation re-creates it).
	 *
	 * @param string               $prefix
	 * @param array<string,mixed>  $settings
	 * @param string|null          $backend  Override backend (defaults to settings).
	 * @param bool                 $quiet    Suppress debug log on failure.
	 * @return bool
	 */
	private static function flush_prefix( string $prefix, array $settings, ?string $backend = null, bool $quiet = false ): bool {
		$backend = null !== $backend && '' !== $backend
			? strtolower( trim( $backend ) )
			: strtolower( trim( (string) ( $settings['object_cache_backend'] ?? 'redis' ) ) );
		if ( 'apcu' === $backend ) {
			return self::flush_apcu_prefix( $prefix, $quiet );
		}

		$error = null;
		$conn  = RedisConnection::connection( $settings );
		$redis = RedisConnection::connect( $settings, max( 0.5, $conn['timeout'] ), $error );
		if ( null === $redis ) {
			if ( ! $quiet && class_exists( 'Redis' ) ) {
				\CosmicCache\Config::debug( 'object-cache', 'Could not flush prefix on drop-in regeneration: ' . (string) $error );
			}
			return false;
		}
		try {
			$pattern = addcslashes( $prefix, '\\*?[]' ) . ':*';
			$it      = null;
			$keys    = array();
			do {
				$batch = $redis->scan( $it, $pattern, 500 );
				if ( false === $batch ) {
					$redis->close();
					return false;
				}
				if ( $batch ) {
					$keys = array_merge( $keys, (array) $batch );
				}
			} while ( 0 !== (int) $it );

			if ( $keys ) {
				$redis->del( $keys );
			}
			$redis->close();
			return true;
		} catch ( \Throwable $e ) {
			if ( ! $quiet ) {
				\CosmicCache\Config::debug( 'object-cache', 'Could not flush prefix on drop-in regeneration: ' . $e->getMessage() );
			}
			return false;
		}
	}

	/**
	 * Delete every APCu key under the given prefix with the same colon
	 * boundary used by the drop-in.
	 *
	 * @param string $prefix
	 * @param bool   $quiet
	 * @return bool
	 */
	private static function flush_apcu_prefix( string $prefix, bool $quiet = false ): bool {
		if ( ! function_exists( 'apcu_delete' ) || ! Status::apcuAvailable() ) {
			if ( ! $quiet ) {
				\CosmicCache\Config::debug( 'object-cache', 'Could not flush prefix on drop-in regeneration: APCu unavailable' );
			}
			return false;
		}
		$regex = '/^' . preg_quote( $prefix . ':', '/' ) . '/';
		if ( class_exists( 'APCUIterator' ) ) {
			$iterator = new \APCUIterator( $regex, \APC_ITER_KEY );
			foreach ( $iterator as $entry ) {
				if ( isset( $entry['key'] ) ) {
					apcu_delete( (string) $entry['key'] );
				}
			}
			return true;
		}
		if ( function_exists( 'apcu_cache_info' ) ) {
			$info = apcu_cache_info();
			if ( is_array( $info ) && isset( $info['cache_list'] ) && is_array( $info['cache_list'] ) ) {
				foreach ( $info['cache_list'] as $entry ) {
					if ( isset( $entry['info'] ) && preg_match( $regex, (string) $entry['info'] ) ) {
						apcu_delete( (string) $entry['info'] );
					}
				}
			}
			return true;
		}
		return false;
	}

	/**
	 * Remove the object-cache drop-in only when Cosmic generated it.
	 *
	 * @return bool
	 */
	public static function remove_if_cosmic(): bool {
		$target = WP_CONTENT_DIR . '/object-cache.php';
		if ( ! is_file( $target ) ) {
			return true;
		}
		if ( ! Status::dropin_is_cosmic() ) {
			return false;
		}
		return @unlink( $target );
	}

	/**
	 * Versioned stable prefix: setting override, else derived from DB_NAME
	 * and the WordPress table prefix (so two installs sharing a database
	 * never share keys).
	 *
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	public static function prefix( array $settings ): string {
		$version = 'cosmic_v' . self::KEY_FORMAT_VERSION . '_';

		$prefix = trim( (string) ( $settings['object_cache_prefix'] ?? '' ) );
		$prefix = preg_replace( '/[^A-Za-z0-9_.\-]/', '', $prefix ) ?? '';
		$prefix = substr( $prefix, 0, 64 );
		if ( '' !== $prefix ) {
			return $version . $prefix;
		}

		$db           = defined( 'DB_NAME' ) ? (string) DB_NAME : 'wp';
		$db           = '' !== $db ? $db : 'wp';
		$table_prefix = isset( $GLOBALS['table_prefix'] ) ? (string) $GLOBALS['table_prefix'] : 'wp_';
		return $version . substr( md5( $db . '|' . $table_prefix ), 0, 16 );
	}
}
