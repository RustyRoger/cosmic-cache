<?php
/**
 * Cleanup: emoji removal, DNS-prefetch/preconnect, query-string strip.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Optimization;

final class Cleanup {

	/**
	 * @param string              $html
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	public function process( string $html, array $settings ): string {
		if ( ! empty( $settings['remove_emoji'] ) ) {
			$html = $this->remove_emoji( $html );
		}

		if ( ! empty( $settings['dns_prefetch'] ) ) {
			$html = $this->dns_prefetch( $html, (array) $settings['dns_prefetch'] );
		}

		if ( ! empty( $settings['remove_query_strings'] ) ) {
			$html = $this->remove_query_strings( $html );
		}

		return $html;
	}

	/**
	 * Strip the WP emoji script + style.
	 *
	 * @param string $html
	 * @return string
	 */
	private function remove_emoji( string $html ): string {
		$html = preg_replace(
			'#<script[^>]+src=[^>]*wp-emoji-release[^>]*>\s*</script>#is',
			'',
			$html
		) ?? $html;

		$html = preg_replace(
			'#<link[^>]+rel=["\']?stylesheet["\']?[^>]*wp-emoji-styles[^>]*/?>#is',
			'',
			$html
		) ?? $html;

		$html = preg_replace(
			'#<style[^>]*id=["\']wp-emoji-styles["\'][^>]*>.*?</style>#is',
			'',
			$html
		) ?? $html;

		return $html;
	}

	/**
	 * Inject dns-prefetch / preconnect links before </head>.
	 *
	 * @param string   $html
	 * @param string[] $hosts
	 * @return string
	 */
	private function dns_prefetch( string $html, array $hosts ): string {
		$links = '';
		foreach ( array_unique( $hosts ) as $host ) {
			$host = esc_url( trim( $host ) );
			if ( '' === $host ) {
				continue;
			}
			$links .= '<link rel="dns-prefetch" href="' . esc_attr( $host ) . '">' . "\n";
			$links .= '<link rel="preconnect" href="' . esc_attr( $host ) . '">' . "\n";
		}

		if ( '' === $links ) {
			return $html;
		}

		return ( false !== stripos( $html, '</head>' ) )
			? preg_replace( '/<\/head>/i', $links . '</head>', $html, 1 ) ?? $html
			: $html;
	}

	/**
	 * Strip the WP assign_files ver query string from local static asset URLs.
	 *
	 * Only `<script src>` and asset `<link>` tags are touched; page links such
	 * as canonical/next/alternate keep their URL intact. HTML entities in the
	 * query string (`&amp;`, `&#038;`) are preserved because the query is split
	 * on the raw separators instead of decoded and re-encoded (OP-9).
	 *
	 * @param string $html
	 * @return string
	 */
	private function remove_query_strings( string $html ): string {
		return preg_replace_callback(
			'#<(link|script)\b([^>]*)>#i',
			function ( $m ) {
				$tag_name = strtolower( $m[1] );
				$attrs    = $m[2];
				$parsed   = HtmlAttributes::parse( $attrs );

				if ( 'link' === $tag_name ) {
					if ( ! self::is_asset_link( $parsed ) ) {
						return $m[0];
					}
					$entry = self::find_attr( $parsed, 'href' );
				} else {
					$entry = self::find_attr( $parsed, 'src' );
					if ( null === $entry ) {
						return $m[0];
					}
				}

				if ( null === $entry || null === $entry['value'] || null === $entry['value_start'] || null === $entry['value_end'] ) {
					return $m[0];
				}

				$raw    = (string) $entry['value'];
				$decoded = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				if ( ! $this->is_local_asset_url( $decoded ) ) {
					return $m[0];
				}

				$stripped = self::strip_ver( $raw );
				if ( $stripped === $raw ) {
					return $m[0];
				}

				return '<' . $m[1] . substr( $attrs, 0, (int) $entry['value_start'] ) . $stripped . substr( $attrs, (int) $entry['value_end'] ) . '>';
			},
			$html
		) ?? $html;
	}

	/**
	 * Is this a script/link whose `ver` query may be stripped?
	 *
	 * @param array<int,array<string,mixed>> $parsed
	 * @return bool
	 */
	private static function is_asset_link( array $parsed ): bool {
		$rel = HtmlAttributes::get( $parsed, 'rel' );
		if ( null === $rel ) {
			return false;
		}
		$tokens  = preg_split( '/\s+/', strtolower( trim( html_entity_decode( $rel, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) ) ?: array();
		$allowed = array( 'stylesheet', 'icon', 'shortcut', 'apple-touch-icon', 'mask-icon', 'preload', 'prefetch', 'modulepreload', 'manifest', 'dns-prefetch', 'preconnect' );
		return array() !== array_intersect( $tokens, $allowed );
	}

	/**
	 * Find a parsed attribute entry by name.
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
	 * Only rewrite same-site (or relative) asset URLs; never external hosts.
	 *
	 * @param string $url Decoded URL.
	 * @return bool
	 */
	private function is_local_asset_url( string $url ): bool {
		if ( 0 === strpos( $url, 'data:' ) ) {
			return false;
		}
		$host = parse_url( $url, PHP_URL_HOST );
		if ( null === $host || '' === (string) $host ) {
			return true; // Relative URL.
		}
		$home_host = function_exists( 'home_url' ) ? (string) parse_url( (string) home_url( '/' ), PHP_URL_HOST ) : '';
		return '' !== $home_host && strtolower( (string) $host ) === strtolower( $home_host );
	}

	/**
	 * Remove the `ver` query parameter while preserving raw HTML separators.
	 *
	 * @param string $raw Raw attribute value (may contain &amp; / &#038;).
	 * @return string
	 */
	private static function strip_ver( string $raw ): string {
		$qpos = strpos( $raw, '?' );
		if ( false === $qpos ) {
			return $raw;
		}
		$base = substr( $raw, 0, $qpos );
		$rest = substr( $raw, $qpos + 1 );
		$frag = '';
		// A literal `#` starts the fragment, but `&#038;` is an HTML entity.
		if ( preg_match( '/#(?![0-9]+;)/', $rest, $fm, PREG_OFFSET_CAPTURE ) ) {
			$fpos = (int) $fm[0][1];
			$frag = substr( $rest, $fpos );
			$rest = substr( $rest, 0, $fpos );
		}

		$parts = preg_split( '/(&amp;|&#0*38;|&)/i', $rest, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $raw;
		}

		$params   = array();
		$sep      = '&';
		$seen_sep = false;
		foreach ( $parts as $idx => $token ) {
			if ( 1 === $idx % 2 ) {
				if ( ! $seen_sep ) {
					$sep      = $token;
					$seen_sep = true;
				}
				continue;
			}
			if ( '' === $token ) {
				continue;
			}
			$decoded = html_entity_decode( $token, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$eq      = strpos( $decoded, '=' );
			$key     = strtolower( trim( false === $eq ? $decoded : substr( $decoded, 0, $eq ) ) );
			if ( 'ver' === $key ) {
				continue;
			}
			$params[] = $token;
		}

		if ( ! $params ) {
			return $base . $frag;
		}
		return $base . '?' . implode( $sep, $params ) . $frag;
	}
}
