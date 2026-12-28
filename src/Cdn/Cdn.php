<?php
/**
 * CDN rewrite: rewrite local asset URLs to the configured CDN host.
 *
 * Supports absolute, scheme-relative and `//` CDN URLs; when the CDN URL is
 * scheme-relative the rewritten URL keeps the original asset scheme/page
 * scheme. Only exact src/href attribute values of asset tags are rewritten
 * (other attributes sharing the same value are untouched); inline scripts,
 * styles, templates, comments and JSON-LD blocks are protected. Skips
 * cdn_exclude paths and extensions.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Cdn;

use CosmicCache\Optimization\HtmlAttributes;

final class Cdn {

	/**
	 * @param string              $html
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	public function process( string $html, array $settings ): string {
		$cdn = trim( (string) ( $settings['cdn_url'] ?? '' ) );
		if ( '' === $cdn ) {
			return $html;
		}

		$local = $this->local_host();
		if ( '' === $local ) {
			return $html;
		}

		$cdn_host = $this->cdn_host( $cdn );
		if ( '' === $cdn_host ) {
			return $html;
		}

		$excluded = (array) ( $settings['cdn_exclude'] ?? array() );

		// Protect comments, raw-text blocks and inline scripts so markup that
		// only looks like tags inside strings is never rewritten.
		$protected = array();
		$html      = $this->protect_inline_blocks( $html, $protected );

		// Rewrite exact src/href asset attributes.
		$html = (string) preg_replace_callback(
			'#<(link|script|img)\b([^>]*)>#i',
			static function ( $m ) use ( $local, $cdn_host, $excluded ) {
				$tag_name = strtolower( $m[1] );
				$attrs    = $m[2];
				$parsed   = HtmlAttributes::parse( $attrs );

				if ( 'link' === $tag_name && ! self::is_asset_link( $parsed ) ) {
					return $m[0];
				}

				$attr_name = ( 'link' === $tag_name ) ? 'href' : 'src';
				$entry     = self::find_attr( $parsed, $attr_name );
				if ( null === $entry || null === $entry['value'] || null === $entry['value_start'] || null === $entry['value_end'] ) {
					return $m[0];
				}

				$value     = (string) $entry['value'];
				$rewritten = self::rewrite_value( $value, $local, $cdn_host );
				if ( $value === $rewritten ) {
					return $m[0];
				}

				if ( has_filter( 'cosmic_cache_cdn_rewrite' ) && ! apply_filters( 'cosmic_cache_cdn_rewrite', true, $value, $m[1] ) ) {
					return $m[0];
				}
				foreach ( $excluded as $pattern ) {
					if ( \CosmicCache\Cache\Bypass::matches( (string) $pattern, $value ) ) {
						return $m[0];
					}
				}

				return '<' . $m[1]
					. substr( $attrs, 0, (int) $entry['value_start'] )
					. $rewritten
					. substr( $attrs, (int) $entry['value_end'] )
					. '>';
			},
			$html
		);

		// Rewrite srcset URL lists (with their descriptors) on img/source.
		$html = (string) preg_replace_callback(
			'#<(img|source)\b([^>]*)>#i',
			static function ( $m ) use ( $local, $cdn_host, $excluded ) {
				$attrs  = $m[2];
				$parsed = HtmlAttributes::parse( $attrs );
				$entry  = self::find_attr( $parsed, 'srcset' );
				if ( null === $entry || null === $entry['value'] || null === $entry['value_start'] || null === $entry['value_end'] ) {
					return $m[0];
				}

				$candidates = self::parse_srcset( (string) $entry['value'] );
				if ( ! $candidates ) {
					return $m[0];
				}

				$output  = array();
				$changed = false;
				foreach ( $candidates as $candidate ) {
					$url  = $candidate[0];
					$desc = $candidate[1];

					$skip = false;
					foreach ( $excluded as $pattern ) {
						if ( \CosmicCache\Cache\Bypass::matches( (string) $pattern, $url ) ) {
							$skip = true;
							break;
						}
					}
					if ( ! $skip && has_filter( 'cosmic_cache_cdn_rewrite' )
						&& ! apply_filters( 'cosmic_cache_cdn_rewrite', true, $url, $m[1] ) ) {
						$skip = true;
					}

					$new = $skip ? $url : self::rewrite_value( $url, $local, $cdn_host );
					if ( $new !== $url ) {
						$changed = true;
					}
					$output[] = $new . ( '' !== $desc ? ' ' . $desc : '' );
				}

				if ( ! $changed ) {
					return $m[0];
				}

				$urls = implode( ', ', $output );
				return '<' . $m[1]
					. substr( $attrs, 0, (int) $entry['value_start'] )
					. $urls
					. substr( $attrs, (int) $entry['value_end'] )
					. '>';
			},
			$html
		);

		return strtr( $html, $protected );
	}

	/**
	 * Protect comments, style/template/textarea and inline scripts.
	 *
	 * @param string               $html
	 * @param array<string,string> $protected
	 * @return string
	 */
	private function protect_inline_blocks( string $html, array &$protected ): string {
		$html = (string) preg_replace_callback(
			'#<!--[\s\S]*?-->|<(style|template|textarea)\b[^>]*>.*?</\1>#is',
			static function ( $m ) use ( &$protected ) {
				$key = "\x1C" . count( $protected ) . "\x1C";
				$protected[ $key ] = $m[0];
				return $key;
			},
			$html
		);

		return $this->protect_scripts( $html, $protected );
	}

	/**
	 * Protect `<script>` blocks that do not carry a real src attribute.
	 *
	 * @param string               $html
	 * @param array<string,string> $protected
	 * @return string
	 */
	private function protect_scripts( string $html, array &$protected ): string {
		return (string) preg_replace_callback(
			'#<script\b([^>]*)>.*?</script>#is',
			static function ( $m ) use ( &$protected ) {
				$parsed = HtmlAttributes::parse( $m[1] );
				$src    = HtmlAttributes::get( $parsed, 'src' );
				if ( null !== $src && '' !== trim( $src ) ) {
					// External script: keep the opening tag rewritable, but
					// protect its body so tags inside strings are untouched.
					$body_start = strpos( $m[0], '>' );
					if ( false === $body_start ) {
						return $m[0];
					}
					$open = substr( $m[0], 0, $body_start + 1 );
					$body = substr( $m[0], $body_start + 1 );
					$key  = "\x1C" . count( $protected ) . "\x1C";
					$protected[ $key ] = $body;
					return $open . $key;
				}
				$key = "\x1C" . count( $protected ) . "\x1C";
				$protected[ $key ] = $m[0];
				return $key;
			},
			$html
		);
	}

	/**
	 * Is a <link> tag an asset link (stylesheet/icon/preload/prefetch/...)?
	 * Page links (canonical, next/prev, RSS, wp-json…) keep the origin URL.
	 *
	 * @param array<int,array<string,mixed>> $parsed
	 * @return bool
	 */
	private static function is_asset_link( array $parsed ): bool {
		$rel = HtmlAttributes::get( $parsed, 'rel' );
		if ( null === $rel ) {
			return false;
		}
		$tokens = preg_split( '/\s+/', strtolower( trim( html_entity_decode( $rel, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) ) ?: array();
		$allowed = array( 'stylesheet', 'icon', 'shortcut', 'apple-touch-icon', 'mask-icon', 'preload', 'prefetch', 'modulepreload', 'manifest', 'dns-prefetch', 'preconnect' );
		return array() !== array_intersect( $tokens, $allowed );
	}

	/**
	 * Find a parsed attribute entry by exact name.
	 *
	 * @param array<int,array<string,mixed>> $parsed
	 * @param string                         $name
	 * @return array<string,mixed>|null
	 */
	private static function find_attr( array $parsed, string $name ): ?array {
		foreach ( $parsed as $entry ) {
			if ( $name === $entry['name'] ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Parse a srcset value into [url, descriptor] candidates without breaking
	 * data URIs (which contain commas).
	 *
	 * @param string $value
	 * @return array<int,array{0:string,1:string}>
	 */
	private static function parse_srcset( string $value ): array {
		$out = array();
		$len = strlen( $value );
		$i   = 0;

		while ( $i < $len ) {
			while ( $i < $len && ( ctype_space( $value[ $i ] ) || ',' === $value[ $i ] ) ) {
				++$i;
			}
			if ( $i >= $len ) {
				break;
			}

			$url_start = $i;
			if ( 0 === stripos( substr( $value, $i ), 'data:' ) ) {
				// Data URI: can contain commas; ends at whitespace.
				while ( $i < $len && ! ctype_space( $value[ $i ] ) ) {
					++$i;
				}
			} else {
				while ( $i < $len && ! ctype_space( $value[ $i ] ) && ',' !== $value[ $i ] ) {
					++$i;
				}
			}
			$url = substr( $value, $url_start, $i - $url_start );

			while ( $i < $len && ctype_space( $value[ $i ] ) ) {
				++$i;
			}
			$desc_start = $i;
			while ( $i < $len && ',' !== $value[ $i ] ) {
				++$i;
			}
			$desc = trim( substr( $value, $desc_start, $i - $desc_start ) );
			if ( ',' === ( $value[ $i ] ?? '' ) ) {
				++$i;
			}

			if ( '' !== $url ) {
				$out[] = array( $url, $desc );
			}
		}

		return $out;
	}

	/**
	 * Rewrite a single asset URL value to the CDN host.
	 *
	 * @param string $value
	 * @param string $local Local origin, e.g. https://example.com.
	 * @param string $cdn_host CDN origin, e.g. https://cdn.example.com or //cdn.example.com.
	 * @return string
	 */
	private static function rewrite_value( string $value, string $local, string $cdn_host ): string {
		$local_host   = (string) parse_url( $local, PHP_URL_HOST );
		$local_scheme = (string) parse_url( $local, PHP_URL_SCHEME );
		$cdn_relative = 0 === strpos( $cdn_host, '//' );
		$cdn_prefix   = $cdn_relative ? ( $local_scheme ? $local_scheme . ':' : '' ) . $cdn_host : $cdn_host;

		if ( 0 === strpos( $value, $local . '/' ) || $value === $local ) {
			return $cdn_prefix . substr( $value, strlen( $local ) );
		}

		// Scheme-relative local asset (//host/...).
		if ( '' !== $local_host && 0 === strpos( $value, '//' . $local_host . '/' ) ) {
			$suffix = substr( $value, strlen( '//' . $local_host ) );
			return $cdn_relative ? $cdn_host . $suffix : $cdn_prefix . $suffix;
		}

		// Root-relative path → prefix with CDN host.
		if ( 0 === strpos( $value, '/' ) && 0 !== strpos( $value, '//' ) && '/' !== $value ) {
			return $cdn_host . $value;
		}

		return $value;
	}

	/**
	 * Local origin (scheme + host) of this site.
	 *
	 * @return string
	 */
	private function local_host(): string {
		$home = function_exists( 'home_url' ) ? home_url( '/' ) : '';
		if ( '' === $home ) {
			return '';
		}
		return rtrim( $home, '/' );
	}

	/**
	 * Normalize the CDN URL to an origin (scheme-relative stays //host).
	 *
	 * @param string $cdn
	 * @return string
	 */
	private function cdn_host( string $cdn ): string {
		if ( 0 === strpos( $cdn, '//' ) ) {
			return '//' . ltrim( substr( $cdn, 2 ), '/' );
		}
		if ( ! preg_match( '#^https?://#i', $cdn ) ) {
			$cdn = 'https://' . ltrim( $cdn, '/' );
		}
		return rtrim( $cdn, '/' );
	}
}
