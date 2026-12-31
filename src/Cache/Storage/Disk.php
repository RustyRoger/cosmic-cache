<?php
/**
 * Disk storage: atomic writes, precompression, TTL GC.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Cache\Storage;

final class Disk {

	use \CosmicCache\AtomicWriteTrait;

	/**
	 * Store HTML atomically with precompressed variants.
	 *
	 * Variants are prepared before anything is published, then the whole set is
	 * published under the cache-generation lock: stale variants are removed
	 * before the new HTML is renamed in, so concurrent readers never mix old
	 * and new bytes (PC-11, PC-23). A compression/write failure removes the
	 * stale variant instead of leaving it to be served for the new HTML, and
	 * makes the call return false.
	 *
	 * When `$expected_generation` is given (request snapshot taken before
	 * rendering), the store is aborted if any purge bumped the generation in
	 * the meantime, preventing a request started before a purge from
	 * repopulating stale content.
	 *
	 * @param string   $file Absolute cache file path.
	 * @param string   $html
	 * @param array<string,mixed> $settings
	 * @param int|null $expected_generation Generation snapshot or null to skip check.
	 * @return bool
	 */
	public static function store( string $file, string $html, array $settings, ?int $expected_generation = null ): bool {
		$dir = dirname( $file );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
			return false;
		}

		$ok = true;

		// Prepare the HTML payload in a temp file first.
		$html_tmp = self::prepareTemp( $file, $html );
		if ( null === $html_tmp ) {
			return false;
		}

		// Prepare compressed variants; keep track of which ones are expected.
		$variants = array(); // extension => temp path|null.
		if ( ! empty( $settings['gzip'] ) ) {
			$gz = function_exists( 'gzencode' ) ? gzencode( $html, 6 ) : false;
			if ( is_string( $gz ) ) {
				$tmp = self::prepareTemp( $file . '.gz', $gz );
				if ( null !== $tmp ) {
					$variants['.gz'] = $tmp;
				} else {
					$variants['.gz'] = null;
					$ok              = false;
				}
			} else {
				$variants['.gz'] = null;
				$ok              = false;
			}
		}

		if ( ! empty( $settings['brotli'] ) ) {
			if ( function_exists( 'brotli_compress' ) ) {
				$mode = defined( 'BROTLI_GENERIC' ) ? BROTLI_GENERIC : 0;
				$br   = brotli_compress( $html, 6, $mode );
				if ( is_string( $br ) ) {
					$tmp = self::prepareTemp( $file . '.br', $br );
					if ( null !== $tmp ) {
						$variants['.br'] = $tmp;
					} else {
						$variants['.br'] = null;
						$ok              = false;
					}
				} else {
					$variants['.br'] = null;
					$ok              = false;
				}
			} else {
				// Extension unavailable: never leave a stale .br behind.
				$variants['.br'] = null;
			}
		}

		$lock = self::lockGeneration();
		if ( false !== $lock && null !== $expected_generation && self::readGenerationLocked( $lock ) !== $expected_generation ) {
			// A purge happened while this page was rendering: discard.
			self::releaseGeneration( $lock );
			self::cleanupTemp( $html_tmp );
			foreach ( $variants as $tmp ) {
				if ( null !== $tmp ) {
					self::cleanupTemp( $tmp );
				}
			}
			return false;
		}

		// Remove old compressed variants first: a reader can serve the old HTML
		// (still coherent) or fall back to the new HTML, never old bytes under
		// a new HTML file.
		foreach ( array( '.gz', '.br' ) as $ext ) {
			if ( is_file( $file . $ext ) ) {
				@unlink( $file . $ext );
			}
		}

		if ( ! @rename( $html_tmp, $file ) ) {
			self::cleanupTemp( $html_tmp );
			$ok = false;
		} else {
			@chmod( $file, 0644 );
		}

		foreach ( $variants as $ext => $tmp ) {
			if ( null === $tmp ) {
				if ( is_file( $file . $ext ) ) {
					@unlink( $file . $ext );
				}
				continue;
			}
			if ( ! @rename( $tmp, $file . $ext ) ) {
				self::cleanupTemp( $tmp );
				if ( is_file( $file . $ext ) ) {
					@unlink( $file . $ext );
				}
				$ok = false;
			} else {
				@chmod( $file . $ext, 0644 );
			}
		}

		if ( false !== $lock ) {
			self::releaseGeneration( $lock );
		}

		return $ok;
	}

	/**
	 * Write `$content` to a unique temp file next to `$file` and return its
	 * path (or null on failure). Publication happens later via rename().
	 *
	 * @param string $file
	 * @param string $content
	 * @return string|null
	 */
	private static function prepareTemp( string $file, string $content ): ?string {
		$tmp = $file . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		$fp  = @fopen( $tmp, 'xb' );
		if ( false === $fp ) {
			return null;
		}

		$ok = false;
		if ( flock( $fp, LOCK_EX ) ) {
			$length  = strlen( $content );
			$written = 0;
			while ( $written < $length ) {
				$chunk = @fwrite( $fp, substr( $content, $written ) );
				if ( false === $chunk || 0 === $chunk ) {
					break;
				}
				$written += $chunk;
			}
			$flushed = fflush( $fp );
			if ( function_exists( 'fsync' ) ) {
				@fsync( $fp );
			}
			flock( $fp, LOCK_UN );
			$ok = ( $written === $length ) && $flushed;
		}
		fclose( $fp );

		if ( ! $ok ) {
			@unlink( $tmp );
			return null;
		}
		return $tmp;
	}

	/**
	 * Remove a prepared temp file.
	 *
	 * @param string $tmp
	 * @return void
	 */
	private static function cleanupTemp( string $tmp ): void {
		if ( is_file( $tmp ) ) {
			@unlink( $tmp );
		}
	}

	/**
	 * Current cache generation for the active cache root.
	 *
	 * @param string|null $root Optional explicit root.
	 * @return int
	 */
	public static function generation( ?string $root = null ): int {
		$root = $root ?? \CosmicCache\Cache\Vary::cacheRoot();
		if ( '' === $root ) {
			return 0;
		}
		return self::readGenerationFile( $root . '/.generation' );
	}

	/**
	 * Advance the generation (called on every purge) so in-flight renders
	 * cannot repopulate stale cache entries (PC-23).
	 *
	 * @param string|null $root Optional explicit root.
	 * @return int The new generation.
	 */
	public static function bumpGeneration( ?string $root = null ): int {
		$root = $root ?? \CosmicCache\Cache\Vary::cacheRoot();
		if ( '' === $root ) {
			return 0;
		}
		if ( ! is_dir( $root ) && ! @mkdir( $root, 0755, true ) && ! is_dir( $root ) ) {
			return 0;
		}

		$lock = self::lockGeneration( $root );
		if ( false === $lock ) {
			return self::readGenerationFile( $root . '/.generation' );
		}

		$next = self::readGenerationLocked( $lock ) + 1;
		$file = $root . '/.generation';
		$tmp  = $file . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		if ( false !== @file_put_contents( $tmp, (string) $next, LOCK_EX ) ) {
			if ( ! @rename( $tmp, $file ) ) {
				@unlink( $tmp );
				$next = self::readGenerationLocked( $lock );
			} else {
				@chmod( $file, 0644 );
			}
		} else {
			$next = self::readGenerationLocked( $lock );
		}

		self::releaseGeneration( $lock );
		return $next;
	}

	/**
	 * Acquire the exclusive generation lock for a root.
	 *
	 * @param string|null $root
	 * @return resource|false
	 */
	private static function lockGeneration( ?string $root = null ) {
		$root = $root ?? \CosmicCache\Cache\Vary::cacheRoot();
		if ( '' === $root ) {
			return false;
		}
		if ( ! is_dir( $root ) && ! @mkdir( $root, 0755, true ) && ! is_dir( $root ) ) {
			return false;
		}
		$fp = @fopen( $root . '/.generation.lock', 'c+' );
		if ( false === $fp ) {
			return false;
		}
		if ( ! flock( $fp, LOCK_EX ) ) {
			fclose( $fp );
			return false;
		}
		return $fp;
	}

	/**
	 * Release the generation lock.
	 *
	 * @param resource $fp
	 * @return void
	 */
	private static function releaseGeneration( $fp ): void {
		flock( $fp, LOCK_UN );
		fclose( $fp );
	}

	/**
	 * Read the generation file relative to an already-locked root.
	 *
	 * @param resource $fp Lock handle; its stream path gives the root.
	 * @return int
	 */
	private static function readGenerationLocked( $fp ): int {
		$meta = stream_get_meta_data( $fp );
		$path = isset( $meta['uri'] ) ? (string) $meta['uri'] : '';
		$root = '' !== $path ? dirname( $path ) : '';
		if ( '' === $root ) {
			return 0;
		}
		return self::readGenerationFile( $root . '/.generation' );
	}

	/**
	 * Read a generation file, tolerating absence/corruption.
	 *
	 * @param string $file
	 * @return int
	 */
	private static function readGenerationFile( string $file ): int {
		if ( ! is_file( $file ) ) {
			return 0;
		}
		$raw = @file_get_contents( $file );
		if ( false === $raw || ! ctype_digit( trim( $raw ) ) ) {
			return 0;
		}
		return (int) trim( $raw );
	}

	/**
	 * Delete a cache file and its precompressed variants.
	 *
	 * @param string $file
	 * @return void
	 */
	public static function delete( string $file ): void {
		foreach ( array( $file, $file . '.gz', $file . '.br' ) as $candidate ) {
			if ( is_file( $candidate ) ) {
				@unlink( $candidate );
			}
		}
	}

	/**
	 * Hard cap on cached HTML entries. Beyond this the GC evicts oldest-first.
	 */
	public const MAX_FILES = 50000;

	/**
	 * Hard cap on combined CSS/JS bundles. Beyond this the GC evicts oldest.
	 */
	public const MAX_COMBINED_FILES = 2000;

	/**
	 * An orphaned atomic-write temp file older than this is removed.
	 */
	private const TMP_ORPHAN_AGE = 1800;

	/**
	 * Garbage-collect expired files under the cache root (SPEC §7.5), sweep
	 * orphaned temp files, and enforce the disk cap (oldest-first eviction).
	 * All three passes share a per-run budget of max_files deletions.
	 *
	 * @param array<string,mixed> $settings
	 * @param int                 $max_files Budget for one run.
	 * @param string|null         $root Optional explicit root (tests).
	 * @param int                 $cap Highest allowed cache-entry count.
	 * @param int                 $combined_cap Highest allowed combined asset count.
	 * @return int Number of files deleted.
	 */
	public static function gc( array $settings, int $max_files = 1000, ?string $root = null, int $cap = self::MAX_FILES, int $combined_cap = self::MAX_COMBINED_FILES ): int {
		$root = $root ?? \CosmicCache\Cache\Vary::cacheRoot();
		if ( '' === $root || is_link( $root ) || ! is_dir( $root ) ) {
			return 0;
		}

		$now          = time();
		$deleted      = 0;
		$ttl          = (int) ( $settings['ttl'] ?? 0 );
		$combined_ttl = $ttl > 0 ? $ttl + 3600 : 0;

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::LEAVES_ONLY
		);

		foreach ( $iterator as $file ) {
			if ( $deleted >= $max_files ) {
				break;
			}
			if ( ! $file->isFile() ) {
				continue;
			}
			$name = $file->getFilename();
			$path = $file->getPathname();

			// Orphaned temp files from interrupted writes.
			if ( '.tmp' === substr( $name, -4 ) ) {
				if ( ( $now - (int) $file->getMTime() ) > self::TMP_ORPHAN_AGE ) {
					@unlink( $path );
					++$deleted;
				}
				continue;
			}

			// Combined bundles are content-hashed; Combine touches them on
			// reference, so they expire after TTL + grace once unreferenced.
			if ( self::is_combined_asset( $path ) ) {
				if ( $combined_ttl > 0 && ( $now - (int) $file->getMTime() ) > $combined_ttl ) {
					@unlink( $path );
					++$deleted;
				}
				continue;
			}

			// TTL expiry on cache entries (html only; variants share the html
			// mtime they were written from, so deleting the html clears them).
			if ( $ttl > 0 && '.html' === substr( $name, -5 ) && ( $now - (int) $file->getMTime() ) > $ttl ) {
				self::delete( $path );
				++$deleted;
			}
		}

		// Disk cap: evict the oldest entries first when over the cap, bounded
		// by the remaining per-run budget.
		if ( $deleted < $max_files ) {
			foreach ( self::over_cap_entries( $root, $cap, false ) as $path ) {
				if ( $deleted >= $max_files ) {
					break;
				}
				self::delete( $path );
				++$deleted;
			}
		}

		// Combined bundle cap: oldest content-hashed files are evicted first.
		if ( $deleted < $max_files ) {
			foreach ( self::over_cap_entries( $root, $combined_cap, true ) as $path ) {
				if ( $deleted >= $max_files ) {
					break;
				}
				@unlink( $path );
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Is this path a combined CSS/JS bundle under <root>/combined/?
	 *
	 * @param string $path
	 * @return bool
	 */
	private static function is_combined_asset( string $path ): bool {
		return 1 === preg_match( '#[/\\\\]combined[/\\\\][^/\\\\]+\.(?:css|js)$#i', $path );
	}

	/**
	 * The oldest entries that must be evicted to get back under $cap, or an
	 * empty array when already at or below the cap.
	 *
	 * @param string $root
	 * @param int    $cap
	 * @param bool   $combined_only Restrict to combined css/js bundles.
	 * @return array<int,string> File paths, oldest first.
	 */
	private static function over_cap_entries( string $root, int $cap, bool $combined_only = false ): array {
		if ( '' === $root || is_link( $root ) || ! is_dir( $root ) ) {
			return array();
		}
		$entries = array();

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::LEAVES_ONLY
		);

		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$name = $file->getFilename();
			$path = $file->getPathname();
			if ( $combined_only ) {
				if ( ! self::is_combined_asset( $path ) ) {
					continue;
				}
			} elseif ( '.html' !== substr( $name, -5 ) || 'config.php' === $name || 'debug.log' === $name ) {
				continue;
			}
			$entries[] = array( (int) $file->getMTime(), $path );
		}

		if ( count( $entries ) <= $cap ) {
			return array();
		}

		usort(
			$entries,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);

		$excess = count( $entries ) - $cap;
		$out    = array();
		for ( $i = 0; $i < $excess; $i++ ) {
			$out[] = $entries[ $i ][1];
		}
		return $out;
	}
}
