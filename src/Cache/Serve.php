<?php
/**
 * Hot-path serving: encoding negotiation, headers, 304/HEAD handling,
 * readfile() + exit().
 *
 * This is the canonical source that is compiled into
 * wp-content/advanced-cache.php by Plugin::writeAdvancedCache(). It must run
 * before WordPress boots: no WP APIs, no Config, no plugin requires.
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Cache;

final class Serve {

	/** Max debug log size before truncation (bytes). */
	private const MAX_DEBUG_BYTES = 5 * 1024 * 1024;

	/** Internal Nginx location that aliases the cache root (see readme FAQ). */
	private const ACCEL_URI_PREFIX = '/cosmic-cache/';

	/**
	 * Full hot-path dispatch. Returns (without serving) when the request is not
	 * cacheable or no file exists, so WordPress boots normally (fail-open).
	 *
	 * @return void
	 */
	public static function dispatch(): void {
		$root = Vary::cacheRoot();
		if ( '' === $root ) {
			return;
		}

		$config_file = $root . '/config.php';
		if ( ! is_file( $config_file ) || ! self::looksLikeConfig( $config_file ) ) {
			return;
		}

		// Fail-open: anything that throws on the hot path (bad config, hostile
		// request env, IO hiccup) lets WordPress boot normally instead of
		// taking the site down.
		try {
			$settings = include $config_file;
			if ( ! is_array( $settings ) ) {
				return;
			}

			self::applyConstants( $settings );

			// Single-site only: the compiled config carries this flag when the
			// site is multisite without COSMIC_CACHE_ALLOW_MULTISITE. Fail open.
			if ( ! empty( $settings['multisite_disabled'] ) || empty( $settings['enabled'] ) ) {
				return;
			}

			$env = Vary::requestEnv();

			if ( Bypass::shouldBypassHotPath( $settings, $env ) ) {
				return;
			}

			$file = Vary::resolveFile( $settings, $env );
			if ( '' === $file || ! is_file( $file ) ) {
				self::logDebug( $settings, 'miss', $env['path'] );
				return;
			}

			// Serve-time TTL: an entry older than ttl is deleted (all variants)
			// and treated as a miss so WordPress re-renders and re-caches.
			if ( self::expired( $settings, $file ) ) {
				self::expire_variants( $file );
				self::logDebug( $settings, 'miss', $env['path'] );
				return;
			}

			self::serve( $settings, $file );
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Is a cached file past its TTL (filemtime + ttl < now)? TTL 0 disables.
	 *
	 * @param array<string,mixed> $settings
	 * @param string              $file
	 * @return bool
	 */
	private static function expired( array $settings, string $file ): bool {
		$ttl = (int) ( $settings['ttl'] ?? 0 );
		if ( $ttl <= 0 ) {
			return false;
		}
		$mtime = (int) @filemtime( $file );
		return $mtime > 0 && ( time() - $mtime ) > $ttl;
	}

	/**
	 * Delete a cache file and its precompressed variants. Self-contained so it
	 * runs pre-boot (Disk is not compiled into the advanced-cache drop-in).
	 *
	 * @param string $file
	 * @return void
	 */
	private static function expire_variants( string $file ): void {
		$variants = array( $file, $file . '.gz', $file . '.br' );

		// Remove every `.vary-*` sibling sharing the same request hash (mobile,
		// cookie, logged-in variants) so no stale variant survives expiry (PC-25).
		if ( preg_match( '#^([0-9a-f]{40})\.html$#', basename( $file ), $m ) ) {
			$siblings = glob( dirname( $file ) . '/' . $m[1] . '.vary-*.html*' );
			if ( is_array( $siblings ) ) {
				$variants = array_merge( $variants, $siblings );
			}
		}

		foreach ( array_unique( $variants ) as $candidate ) {
			if ( is_file( $candidate ) ) {
				@unlink( $candidate );
			}
		}
	}

	/**
	 * Append a structured line to the bounded debug log when the debug flag is
	 * set. Self-contained: runs pre-boot with no WP API or Config dependency.
	 *
	 * @param array<string,mixed> $settings
	 * @param string              $channel
	 * @param string              $message
	 * @return void
	 */
	private static function logDebug( array $settings, string $channel, string $message ): void {
		if ( empty( $settings['debug'] ) ) {
			return;
		}

		if ( defined( 'COSMIC_CACHE_DIR' ) && COSMIC_CACHE_DIR ) {
			// Mirror Config::cacheDir() so a custom cache root (SPEC §4/§6.3)
			// also receives the debug log. Self-contained pre-boot.
			$file = rtrim( (string) COSMIC_CACHE_DIR, '/\\' ) . '/debug.log';
			self::appendDebug( $file, $channel, $message );
			return;
		}

		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$dir = WP_CONTENT_DIR . '/cache/cosmic';
		} elseif ( defined( 'ABSPATH' ) ) {
			$dir = ABSPATH . 'wp-content/cache/cosmic';
		} else {
			return;
		}

		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0755, true );
		}

		self::appendDebug( $dir . '/debug.log', $channel, $message );
	}

	/**
	 * Append a bounded debug line to a log file (size-capped + LOCK_EX).
	 *
	 * @param string $file
	 * @param string $channel
	 * @param string $message
	 * @return void
	 */
	private static function appendDebug( string $file, string $channel, string $message ): void {
		if ( is_file( $file ) && filesize( $file ) > self::MAX_DEBUG_BYTES ) {
			@file_put_contents( $file, '' );
		}

		$line = gmdate( 'c' ) . " [cosmic-cache:{$channel}] {$message}\n";
		@file_put_contents( $file, $line, FILE_APPEND | LOCK_EX );
	}

	/**
	 * Cheap fail-open guard: only include files that look like a generated
	 * Cosmic config (PHP opening tag + our header marker). Prevents a foreign
	 * or partially-written file from producing a fatal on the hot path.
	 *
	 * @param string $file Absolute path.
	 * @return bool
	 */
	private static function looksLikeConfig( string $file ): bool {
		$head = (string) @file_get_contents( $file, false, null, 0, 512 );
		if ( 0 !== strpos( $head, '<?php' ) ) {
			return false;
		}
		return false !== strpos( $head, 'Cosmic Cache runtime config' );
	}

	/**
	 * Evaluate COSMIC_CACHE_* constants at request time (SPEC §6.3).
	 *
	 * @param array<string,mixed> $settings
	 * @return void
	 */
	private static function applyConstants( array &$settings ): void {
		// COSMIC_CACHE_DISABLE is a hard kill-switch and wins over ENABLE.
		if ( defined( 'COSMIC_CACHE_DISABLE' ) && COSMIC_CACHE_DISABLE ) {
			$settings['enabled'] = false;
		} elseif ( defined( 'COSMIC_CACHE_ENABLE' ) && COSMIC_CACHE_ENABLE ) {
			$settings['enabled'] = true;
		}

		if ( defined( 'COSMIC_CACHE_TTL' ) ) {
			$settings['ttl'] = (int) COSMIC_CACHE_TTL;
		}

		if ( defined( 'COSMIC_CACHE_DEBUG' ) && COSMIC_CACHE_DEBUG ) {
			$settings['debug'] = true;
		}
	}

	/**
	 * Emit headers and body for a cache hit.
	 *
	 * @param array<string,mixed> $settings
	 * @param string              $file Absolute path to the .html file.
	 * @return void
	 */
	public static function serve( array $settings, string $file ): void {
		$is_head = 'HEAD' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
		$t0      = microtime( true );

		list( $path, $encoding ) = self::negotiate( $settings, $file );

		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=UTF-8' );
			if ( $encoding ) {
				header( 'Content-Encoding: ' . $encoding );
			}
			$vary = self::varyHeader( $settings );
			if ( '' !== $vary ) {
				header( $vary );
			}
			$mtime = (int) @filemtime( $path );
			$size  = (int) @filesize( $path );
			$etag  = sha1( $mtime . ':' . $size );

			foreach ( self::cacheHeaders( $settings, $mtime, $size ) as $line ) {
				header( $line );
			}
			$cache_headers = ! empty( $settings['cache_headers'] );
			header( 'X-Cache: HIT' );

			if ( ! empty( $settings['debug'] ) ) {
				header( 'X-Cosmic-Cache: hit ' . $path );
			}

			if ( $cache_headers && self::isNotModified( $mtime, $etag ) ) {
				http_response_code( 304 );
				self::logServeHit( $settings, $path, $t0 );
				exit;
			}

			http_response_code( 200 );
			header( 'Content-Length: ' . $size );
		}

		if ( $is_head ) {
			self::logServeHit( $settings, $path, $t0 );
			exit;
		}

		$sendfile = self::sendfileHeader( $settings, $path );
		if ( null !== $sendfile ) {
			header( $sendfile );
			self::logServeHit( $settings, $path, $t0 );
			exit;
		}

		@readfile( $path );
		self::logServeHit( $settings, $path, $t0 );
		exit;
	}

	/**
	 * Zero-copy body delivery header when the server supports it, or null to
	 * fall back to readfile().
	 *
	 * - serve_method = x-sendfile  → Apache mod_xsendfile, absolute path.
	 * - serve_method = x-accel-redirect → Nginx, internal URI aliased to the
	 *   cache root (see readme FAQ for the location block).
	 *
	 * The path is only ever converted when it lies inside the cache root;
	 * otherwise null (fail-open) so a misconfiguration can never redirect the
	 * server to a file outside the cache directory.
	 *
	 * @param array<string,mixed> $settings
	 * @param string              $path Absolute path to the chosen variant.
	 * @return string|null Header line ("Name: value") or null.
	 */
	public static function sendfileHeader( array $settings, string $path ): ?string {
		$method = (string) ( $settings['serve_method'] ?? 'php' );

		$root = Vary::cacheRoot();
		if ( '' === $root || 0 !== strpos( $path, $root . '/' ) ) {
			return null;
		}

		if ( 'x-sendfile' === $method ) {
			return 'X-Sendfile: ' . $path;
		}

		if ( 'x-accel-redirect' === $method ) {
			$relative = substr( $path, strlen( $root ) );
			return 'X-Accel-Redirect: ' . self::ACCEL_URI_PREFIX . ltrim( $relative, '/' );
		}

		return null;
	}

	/**
	 * Log a served hit with PHP execution time (SPEC §17 perf gate) when
	 * debug logging is enabled.
	 *
	 * @param array<string,mixed> $settings
	 * @param string              $path
	 * @param float               $t0 microtime() at serve() entry.
	 * @return void
	 */
	private static function logServeHit( array $settings, string $path, float $t0 ): void {
		if ( empty( $settings['debug'] ) ) {
			return;
		}
		$ms = ( microtime( true ) - $t0 ) * 1000;
		self::logDebug( $settings, 'serve', 'hit ' . $path . ' in ' . number_format( $ms, 3, '.', '' ) . ' ms' );
	}

	/**
	 * Choose the best precompressed variant for the client.
	 *
	 * @param array<string,mixed> $settings
	 * @param string              $file
	 * @return array{0:string,1:string|null} [path, encoding]
	 */
	private static function negotiate( array $settings, string $file ): array {
		$accept = strtolower( (string) ( $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '' ) );
		$gzip   = ! empty( $settings['gzip'] );
		$brotli = ! empty( $settings['brotli'] );

		$prefs = self::encodingPrefs( $accept );
		$br_q  = self::encodingQuality( $prefs, array( 'br' ) );
		$gz_q  = self::encodingQuality( $prefs, array( 'gzip', 'x-gzip' ) );

		// Only serve a coding the client explicitly accepts (or via `*`), and
		// pick the highest q-value; ties keep brotli as the better variant.
		if ( $brotli && is_file( $file . '.br' ) && $br_q > 0 && $br_q >= $gz_q ) {
			return array( $file . '.br', 'br' );
		}

		if ( $gzip && is_file( $file . '.gz' ) && $gz_q > 0 ) {
			return array( $file . '.gz', 'gzip' );
		}

		return array( $file, null );
	}

	/**
	 * Parse Accept-Encoding into an ordered q-value map. Handles splats
	 * ("*") and absent values (default q=1). Unknown values default to q=1
	 * so a plain "gzip" header still enables gzip variants.
	 *
	 * @param string $header
	 * @return array<string,int|float>
	 */
	private static function encodingPrefs( string $header ): array {
		$prefs = array();
		if ( '' === $header ) {
			return $prefs;
		}
		foreach ( explode( ',', $header ) as $item ) {
			$item = trim( $item );
			if ( '' === $item ) {
				continue;
			}
			$parts = explode( ';', $item );
			$name  = strtolower( trim( $parts[0] ) );
			$q     = 1;
			for ( $i = 1, $n = count( $parts ); $i < $n; $i++ ) {
				$kv = explode( '=', trim( $parts[ $i ] ) );
				if ( 2 === count( $kv ) && 'q' === strtolower( trim( $kv[0] ) ) && is_numeric( trim( $kv[1] ) ) ) {
					$q = (float) trim( $kv[1] );
				}
			}
			$prefs[ $name ] = max( $prefs[ $name ] ?? 0, $q );
		}
		return $prefs;
	}

	/**
	 * Resolve the effective q-value for a coding and its known aliases. An
	 * explicit alias with a positive q wins over another alias disabled with
	 * q=0 (e.g. `gzip;q=0, x-gzip;q=1`); otherwise the best explicit value is
	 * used, falling back to `*` when present.
	 *
	 * @param array<string,int|float> $prefs
	 * @param array<int,string>       $names Coding + aliases.
	 * @return float
	 */
	private static function encodingQuality( array $prefs, array $names ): float {
		$explicit = array();
		foreach ( $names as $name ) {
			if ( isset( $prefs[ $name ] ) ) {
				$explicit[] = (float) $prefs[ $name ];
			}
		}
		if ( $explicit ) {
			return max( $explicit );
		}
		return isset( $prefs['*'] ) ? (float) $prefs['*'] : 0.0;
	}

	/**
	 * Vary header: Accept-Encoding (+ Cookie/User-Agent when variants active).
	 *
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	private static function varyHeader( array $settings ): string {
		$vary = array();

		if ( ! empty( $settings['gzip'] ) || ! empty( $settings['brotli'] ) ) {
			$vary[] = 'Accept-Encoding';
		}

		if ( Vary::hasVariants( $settings ) ) {
			$vary[] = 'Cookie, User-Agent';
		}

		return $vary ? 'Vary: ' . implode( ', ', $vary ) : '';
	}

	/**
	 * Browser/CDN caching header lines per TTL (SPEC §7.4). Empty when
	 * `cache_headers` is disabled: no Cache-Control, ETag or Last-Modified is
	 * emitted and conditional 304 responses are skipped (F-02).
	 *
	 * @param array<string,mixed> $settings
	 * @param int                 $mtime
	 * @param int                 $size
	 * @return array<int,string>
	 */
	private static function cacheHeaders( array $settings, int $mtime, int $size ): array {
		if ( empty( $settings['cache_headers'] ) ) {
			return array();
		}

		$ttl = (int) ( $settings['ttl'] ?? 0 );
		$cc  = $ttl > 0
			? 'Cache-Control: public, max-age=' . $ttl
			: 'Cache-Control: public, max-age=0, must-revalidate';
		$etag = sha1( $mtime . ':' . $size );

		return array(
			$cc,
			'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT',
			'ETag: "' . $etag . '"',
		);
	}

	/**
	 * Honor If-Modified-Since / If-None-Match → 304.
	 *
	 * @param int    $mtime
	 * @param string $etag
	 * @return bool
	 */
	private static function isNotModified( int $mtime, string $etag ): bool {
		// RFC 9110: If-None-Match takes precedence over If-Modified-Since.
		$if_none_match = trim( (string) ( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) );
		if ( '' !== $if_none_match ) {
			if ( '*' === $if_none_match ) {
				return true;
			}
			foreach ( explode( ',', $if_none_match ) as $candidate ) {
				$candidate = trim( $candidate );
				if ( 0 === stripos( $candidate, 'W/' ) ) {
					$candidate = trim( substr( $candidate, 2 ) );
				}
				if ( strlen( $candidate ) >= 2 && '"' === $candidate[0] && '"' === substr( $candidate, -1 ) ) {
					$candidate = substr( $candidate, 1, -1 );
				}
				if ( $candidate === $etag ) {
					return true;
				}
			}
			return false;
		}

		$if_modified_since = trim( (string) ( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '' ) );
		if ( '' !== $if_modified_since ) {
			$since = strtotime( $if_modified_since );
			if ( false !== $since && (int) $since >= $mtime ) {
				return true;
			}
		}

		return false;
	}
}
