<?php
/**
 * Vary key computation + cache file path resolution.
 *
 * This class runs on the HOT PATH (before WordPress boots) and therefore must
 * never call WordPress APIs. It is compiled into wp-content/advanced-cache.php
 * by Plugin::writeAdvancedCache(), so keep it self-contained.
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Cache;

final class Vary {

	/**
	 * Default mobile UA regex (SPEC §7.3).
	 */
	private const MOBILE_REGEX = 'iPhone|iPod|iPad|Android|Mobile|Opera Mini|Opera Mobi|IEMobile|Windows Phone|BlackBerry|Kindle|Silk|webOS|Fennec';

	/**
	 * Build a normalized request context from superglobals.
	 *
	 * @return array<string,mixed>
	 */
	public static function requestEnv(): array {
		$server = $_SERVER;

		$scheme = 'http';
		$remote = isset( $server['REMOTE_ADDR'] ) ? trim( (string) $server['REMOTE_ADDR'] ) : '';

		// X-Forwarded-Proto is only trusted when the direct peer is listed in
		// COSMIC_CACHE_TRUSTED_PROXIES (IPs/CIDRs in wp-config.php). Use the
		// last chain value (added by the trusted proxy closest to the origin).
		$forwarded = '';
		if ( self::isTrustedProxy( $remote ) && ! empty( $server['HTTP_X_FORWARDED_PROTO'] ) ) {
			$parts = array_values(
				array_filter(
					array_map( 'trim', explode( ',', (string) $server['HTTP_X_FORWARDED_PROTO'] ) ),
					static function ( $part ) {
						return '' !== $part;
					}
				)
			);
			if ( $parts ) {
				$forwarded = strtolower( (string) end( $parts ) );
			}
		}

		if ( '' !== $forwarded ) {
			$scheme = in_array( $forwarded, array( 'https', 'on' ), true ) ? 'https' : 'http';
		} elseif ( ( ! empty( $server['HTTPS'] ) && 'off' !== $server['HTTPS'] )
			|| ( isset( $server['SERVER_PORT'] ) && 443 === (int) $server['SERVER_PORT'] ) ) {
			$scheme = 'https';
		}

		$host = self::sanitizeHost( isset( $server['HTTP_HOST'] ) ? (string) $server['HTTP_HOST'] : '' );

		$uri   = isset( $server['REQUEST_URI'] ) ? (string) $server['REQUEST_URI'] : '/';
		$path  = (string) parse_url( $uri, PHP_URL_PATH );
		$query = array();
		$qs    = (string) parse_url( $uri, PHP_URL_QUERY );
		if ( '' !== $qs ) {
			parse_str( $qs, $query );
		}

		return array(
			'scheme'  => $scheme,
			'host'    => $host,
			'path'    => ( '' === $path ) ? '/' : '/' . ltrim( $path, '/' ),
			'method'  => isset( $server['REQUEST_METHOD'] ) ? strtoupper( (string) $server['REQUEST_METHOD'] ) : 'GET',
			'ua'      => isset( $server['HTTP_USER_AGENT'] ) ? (string) $server['HTTP_USER_AGENT'] : '',
			'query'   => $query,
			'cookies' => $_COOKIE,
		);
	}

	/**
	 * Is a remote peer IP in the configured trusted proxy list?
	 *
	 * @param string $remote REMOTE_ADDR.
	 * @return bool
	 */
	private static function isTrustedProxy( string $remote ): bool {
		if ( '' === $remote || ! defined( 'COSMIC_CACHE_TRUSTED_PROXIES' ) ) {
			return false;
		}
		$remote_bin = @inet_pton( $remote );
		if ( false === $remote_bin ) {
			return false;
		}

		$configured = COSMIC_CACHE_TRUSTED_PROXIES;
		$entries    = is_array( $configured ) ? $configured : explode( ',', (string) $configured );
		foreach ( $entries as $entry ) {
			$entry = trim( (string) $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( false !== strpos( $entry, '/' ) ) {
				list( $subnet, $bits ) = array_pad( explode( '/', $entry, 2 ), 2, '' );
				if ( ! is_numeric( $bits ) ) {
					continue;
				}
				$subnet_bin = @inet_pton( (string) $subnet );
				if ( false === $subnet_bin || strlen( $subnet_bin ) !== strlen( $remote_bin ) ) {
					continue;
				}
				$bits = (int) $bits;
				$max  = strlen( $subnet_bin ) * 8;
				if ( $bits < 0 || $bits > $max ) {
					continue;
				}
				$bytes = intdiv( $bits, 8 );
				$rem   = $bits % 8;
				if ( substr( $remote_bin, 0, $bytes ) !== substr( $subnet_bin, 0, $bytes ) ) {
					continue;
				}
				if ( $rem > 0 ) {
					$mask = ( 0xFF << ( 8 - $rem ) ) & 0xFF;
					if ( ( ord( $remote_bin[ $bytes ] ) & $mask ) !== ( ord( $subnet_bin[ $bytes ] ) & $mask ) ) {
						continue;
					}
				}
				return true;
			}
			$exact = @inet_pton( $entry );
			if ( false !== $exact && $exact === $remote_bin ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Sanitize a host header: lowercase, strip userinfo, validate DNS labels or
	 * IPv6 literals and keep an explicit non-default port so vhosts on different
	 * ports never collide (PC-20). Rejects dot path components (`.`, `..`) so a
	 * crafted Host can never escape the per-host cache directory.
	 *
	 * Ports are encoded with `_<port>` (underscores are invalid in DNS names,
	 * so they cannot collide with a real hostname). IPv6 literals become
	 * `[2001-db8--1]`-style directory-safe tokens.
	 *
	 * @param string $host
	 * @return string
	 */
	public static function sanitizeHost( string $host ): string {
		$host = strtolower( trim( $host ) );
		// Strip any userinfo (scheme-less userinfo is not valid in Host but be safe).
		$at = strrpos( $host, '@' );
		if ( false !== $at ) {
			$host = substr( $host, $at + 1 );
		}
		if ( '' === $host ) {
			return '';
		}

		$port = null;
		if ( '[' === $host[0] ) {
			if ( ! preg_match( '/^\[([0-9a-f:.]+)\](?::([0-9]{1,5}))?$/', $host, $m ) ) {
				return '';
			}
			$packed = @inet_pton( $m[1] );
			if ( false === $packed || 16 !== strlen( $packed ) ) {
				return '';
			}
			if ( isset( $m[2] ) && '' !== $m[2] ) {
				$port = (int) $m[2];
			}
			$token = '[' . str_replace( ':', '-', (string) inet_ntop( $packed ) ) . ']';
		} elseif ( substr_count( $host, ':' ) > 1 ) {
			// Bare IPv6 literal (HTTP_HOST normally brackets it, tolerate both).
			$packed = @inet_pton( $host );
			if ( false === $packed || 16 !== strlen( $packed ) ) {
				return '';
			}
			$token = '[' . str_replace( ':', '-', (string) inet_ntop( $packed ) ) . ']';
		} else {
			if ( false !== strpos( $host, ':' ) ) {
				list( $host, $port_str ) = explode( ':', $host, 2 );
				if ( ! preg_match( '/^[0-9]{1,5}$/', $port_str ) ) {
					return '';
				}
				$port = (int) $port_str;
			}
			// Keep only valid host characters.
			if ( ! preg_match( '/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/', $host ) ) {
				return '';
			}
			// No `..` labels: both would escape $root/scheme/<host>.
			if ( false !== strpos( $host, '..' ) ) {
				return '';
			}
			$token = $host;
		}

		if ( null !== $port && ( $port < 1 || $port > 65535 ) ) {
			return '';
		}

		return null !== $port ? $token . '_' . $port : $token;
	}

	/**
	 * Is the request variant-dependent (mobile/cookie/lang)?
	 *
	 * @param array<string,mixed> $settings
	 * @return bool
	 */
	public static function hasVariants( array $settings ): bool {
		if ( ! empty( $settings['cache_mobile'] ) ) {
			return true;
		}
		if ( ! empty( $settings['cache_cookies'] ) ) {
			return true;
		}
		if ( ! empty( $settings['cache_logged_in'] ) ) {
			return true;
		}
		return false;
	}

	/**
	 * The cache root directory. Mirrors Config::cacheDir() but without any WP
	 * dependency so it can run on the hot path.
	 *
	 * @return string
	 */
	public static function cacheRoot(): string {
		if ( defined( 'COSMIC_CACHE_DIR' ) && COSMIC_CACHE_DIR ) {
			return rtrim( (string) COSMIC_CACHE_DIR, '/\\' );
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			return WP_CONTENT_DIR . '/cache/cosmic';
		}
		return '';
	}

	/**
	 * Is the cache root safe to traverse/delete (not a symlink)?
	 *
	 * @return bool
	 */
	public static function cacheRootIsSafe(): bool {
		$root = self::cacheRoot();
		return '' !== $root && ! is_link( $root );
	}

	/**
	 * Resolve the blog id for a host on the hot path. Single-site installs and
	 * unknown hosts resolve to 0 (no blog segment in the file path).
	 *
	 * @param array<string,mixed> $settings Compiled config (may include 'blogs').
	 * @param string              $host
	 * @return int
	 */
	public static function blogId( array $settings, string $host = '' ): int {
		if ( empty( $settings['blogs'] ) || ! is_array( $settings['blogs'] ) ) {
			return 0;
		}
		$host = strtolower( trim( $host ) );
		if ( '' === $host ) {
			return 0;
		}
		return (int) ( $settings['blogs'][ $host ] ?? 0 );
	}

	/**
	 * Hashable key: scheme://host/path?canonical-query.
	 *
	 * @param array<string,mixed> $settings
	 * @param array<string,mixed> $env
	 * @return string
	 */
	public static function hashKey( array $settings, array $env ): string {
		$path = strtolower( $env['path'] );
		$path = '/' . ltrim( $path, '/' );

		$whitelist = array_flip( (array) ( $settings['cache_whitelist_query'] ?? array() ) );
		$filtered  = array();
		foreach ( (array) ( $env['query'] ?? array() ) as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $whitelist[ $key ] ) ) {
				continue;
			}
			if ( is_scalar( $value ) ) {
				$filtered[ $key ] = (string) $value;
			} elseif ( is_array( $value ) ) {
				// Keep array query values distinct (PC-12) and canonical.
				$filtered[ $key ] = self::normalizeQueryArray( $value );
			}
		}
		ksort( $filtered, SORT_STRING );

		$query = '';
		if ( $filtered ) {
			$query = '?' . http_build_query( $filtered );
		}

		return $env['scheme'] . '://' . $env['host'] . $path . $query;
	}

	/**
	 * Recursively stringify scalar values and sort keys so array query params
	 * hash deterministically and never collapse into an empty/scalar query.
	 *
	 * @param array<mixed,mixed> $value
	 * @return array<mixed,string|array<mixed,mixed>>
	 */
	private static function normalizeQueryArray( array $value ): array {
		$out = array();
		foreach ( $value as $key => $item ) {
			if ( is_scalar( $item ) ) {
				$out[ $key ] = (string) $item;
			} elseif ( is_array( $item ) ) {
				$out[ $key ] = self::normalizeQueryArray( $item );
			}
		}
		ksort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Vary suffix (`.vary-<sha1>`) or an empty string.
	 *
	 * @param array<string,mixed> $settings
	 * @param array<string,mixed> $env
	 * @return string
	 */
	public static function varySuffix( array $settings, array $env ): string {
		$parts = array();

		if ( ! empty( $settings['cache_mobile'] ) && self::isMobile( $env['ua'] ?? '' ) ) {
			$parts[] = 'mobile';
		}

		$cookies = (array) ( $env['cookies'] ?? array() );

		foreach ( (array) ( $settings['cache_cookies'] ?? array() ) as $name ) {
			$name = (string) $name;
			if ( '' === $name ) {
				continue;
			}
			if ( isset( $cookies[ $name ] ) ) {
				// Encode components so delimiters inside cookie names/values
				// can never collide with another cookie set (PC-17).
				$parts[] = rawurlencode( $name ) . '=' . rawurlencode( (string) $cookies[ $name ] );
			}
		}

		if ( ! empty( $settings['cache_logged_in'] ) ) {
			$logged_in = array();
			foreach ( $cookies as $name => $value ) {
				if ( 0 === strpos( (string) $name, 'wordpress_logged_in_' ) ) {
					$logged_in[ (string) $name ] = (string) $value;
				}
			}
			if ( $logged_in ) {
				ksort( $logged_in, SORT_STRING );
				foreach ( $logged_in as $name => $value ) {
					$parts[] = 'logged_in:' . rawurlencode( $name ) . '=' . rawurlencode( $value );
				}
			}
		}

		if ( empty( $parts ) ) {
			return '';
		}

		return '.vary-' . sha1( implode( '|', $parts ) );
	}

	/**
	 * Resolve the absolute cache file path for a request.
	 *
	 * @param array<string,mixed> $settings
	 * @param array<string,mixed> $env
	 * @param int                 $blog_id Capture-path blog id (0 on hot path).
	 * @return string
	 */
	public static function resolveFile( array $settings, array $env, int $blog_id = 0 ): string {
		$root = self::cacheRoot();
		if ( '' === $root || '' === $env['host'] ) {
			return '';
		}

		if ( 0 === $blog_id ) {
			$blog_id = self::blogId( $settings, (string) $env['host'] );
		}

		$key  = self::hashKey( $settings, $env );
		$name = sha1( $key ) . self::varySuffix( $settings, $env ) . '.html';

		$dir = $root . '/' . $env['scheme'] . '/' . $env['host'];
		if ( $blog_id ) {
			$dir .= '/' . $blog_id;
		}

		return $dir . '/' . $name;
	}

	/**
	 * Mobile UA detection using the default mobile regex.
	 *
	 * @param string $ua
	 * @return bool
	 */
	public static function isMobile( string $ua ): bool {
		if ( '' === $ua ) {
			return false;
		}
		return (bool) preg_match( '/(?:' . self::MOBILE_REGEX . ')/i', $ua );
	}
}
