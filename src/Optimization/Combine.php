<?php
/**
 * Combine: merge same-directory local CSS/JS into content-hashed single files.
 *
 * Preserves document order, honors homogeneous media/execution attributes,
 * drops already-combined files, and rewrites relative url()/@import references
 * in combined CSS to root-absolute paths. ES modules, async/nomodule scripts
 * and SRI-protected scripts are never combined.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Optimization;

final class Combine {

	use AssetFetch;

	/**
	 * Combined asset directory relative to the cache root.
	 */
	private const COMBINED_DIR = 'combined';

	/**
	 * @param string              $html
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	public function process( string $html, array $settings ): string {
		if ( ! empty( $settings['combine_css'] ) ) {
			$html = $this->combine_css( $html, $settings );
		}
		if ( ! empty( $settings['combine_js'] ) ) {
			$html = $this->combine_js( $html, $settings );
		}
		return $html;
	}

	/**
	 * Combine consecutive same-directory stylesheet links.
	 *
	 * @param string              $html
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	private function combine_css( string $html, array $settings ): string {
		if ( ! preg_match_all( '#<link\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		$excluded = (array) ( $settings['exclude_css'] ?? array() );
		$meta     = array();

		foreach ( $m[0] as $match ) {
			$tag = $match[0];
			if ( ! $this->is_stylesheet( $tag ) ) {
				continue;
			}
			$url   = $this->href( $tag );
			$start = $match[1];
			$media = trim( (string) $this->attr( $tag, 'media' ) );
			$meta[] = array(
				'tag'       => $tag,
				'start'     => $start,
				'end'       => $start + strlen( $tag ),
				'url'       => $url,
				'media'     => $media,
				'media_key' => '' === $media ? 'all' : strtolower( $media ),
				'eligible'  => $this->eligible( $url, 'css', $excluded ),
			);
		}

		// Group consecutive eligible links with the same directory and media.
		// A run is only joined when the gap between two tags is pure whitespace,
		// so inline <style>/<script> or comments are never swallowed (audit C2).
		$groups     = array();
		$current    = array();
		$last_dir   = null;
		$last_media = null;
		$prev_end   = null;

		foreach ( $meta as $info ) {
			$dir     = $info['eligible'] ? $this->asset_dir( $info['url'] ) : null;
			$gap     = ( null === $prev_end ) ? '' : substr( $html, $prev_end, $info['start'] - $prev_end );
			$joined  = '' === trim( $gap ) && null !== $dir && $dir === $last_dir && $info['media_key'] === $last_media;

			if ( $joined ) {
				$current[] = $info;
			} else {
				if ( count( $current ) >= 2 ) {
					$groups[] = $current;
				}
				$current    = $dir ? array( $info ) : array();
				$last_dir   = $dir;
				$last_media = $info['media_key'];
			}
			$prev_end = $info['end'];
		}
		if ( count( $current ) >= 2 ) {
			$groups[] = $current;
		}

		if ( ! $groups ) {
			return $html;
		}

		// Replace groups right-to-left so earlier offsets stay valid.
		foreach ( array_reverse( $groups ) as $group ) {
			$combined_url = $this->build_combined( array_column( $group, 'url' ), 'css', $group[0]['url'] );
			if ( null === $combined_url ) {
				continue;
			}
			$attrs = $this->carry_attrs( array_column( $group, 'tag' ), array( 'media' ) );
			$replacement = '<link rel="stylesheet" href="' . esc_attr( $combined_url ) . '"' . $attrs . '>';
			$html        = $this->replace_group( $html, $group, $replacement );
		}

		return $html;
	}

	/**
	 * Combine consecutive same-directory local classic scripts.
	 *
	 * @param string              $html
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	private function combine_js( string $html, array $settings ): string {
		if ( ! preg_match_all( '#<script\b([^>]*)>(.*?)</script>#is', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		$excluded = (array) ( $settings['exclude_js'] ?? array() );
		$meta     = array();

		foreach ( $m[0] as $i => $match ) {
			$full   = $match[0];
			$start  = (int) $match[1];
			$attrs  = (string) $m[1][ $i ][0];
			$body   = (string) $m[2][ $i ][0];
			$parsed = HtmlAttributes::parse( $attrs );

			$src = HtmlAttributes::get( $parsed, 'src' );
			if ( null === $src || '' === trim( $src ) ) {
				continue;
			}
			// External scripts with an inline body are non-standard: leave them.
			if ( '' !== trim( $body ) ) {
				continue;
			}
			// Preserve cross-origin/SRI attributes; combining would invalidate
			// integrity and drop CORS semantics.
			if ( HtmlAttributes::has( $parsed, 'integrity' ) || HtmlAttributes::has( $parsed, 'crossorigin' ) ) {
				continue;
			}
			if ( ! self::is_classic_js( $parsed ) || HtmlAttributes::has( $parsed, 'async' ) || HtmlAttributes::has( $parsed, 'nomodule' ) ) {
				continue;
			}

			$url = html_entity_decode( $src, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$meta[] = array(
				'tag'      => $full,
				'attrs'    => $attrs,
				'start'    => $start,
				'end'      => $start + strlen( $full ),
				'url'      => $url,
				'defer'    => HtmlAttributes::has( $parsed, 'defer' ),
				'eligible' => $this->eligible( $url, 'js', $excluded ),
			);
		}

		// Group consecutive eligible scripts with identical execution attributes
		// (defer present or absent). Joins require a pure-whitespace gap so inline
		// script content between them is never swallowed.
		$groups   = array();
		$current  = array();
		$last_dir = null;
		$last_def = null;
		$prev_end = null;

		foreach ( $meta as $info ) {
			$dir     = $info['eligible'] ? $this->asset_dir( $info['url'] ) : null;
			$gap     = ( null === $prev_end ) ? '' : substr( $html, $prev_end, $info['start'] - $prev_end );
			$joined  = '' === trim( $gap ) && null !== $dir && $dir === $last_dir && $info['defer'] === $last_def;

			if ( $joined ) {
				$current[] = $info;
			} else {
				if ( count( $current ) >= 2 ) {
					$groups[] = $current;
				}
				$current  = $dir ? array( $info ) : array();
				$last_dir = $dir;
				$last_def = $info['defer'];
			}
			$prev_end = $info['end'];
		}
		if ( count( $current ) >= 2 ) {
			$groups[] = $current;
		}

		if ( ! $groups ) {
			return $html;
		}

		foreach ( array_reverse( $groups ) as $group ) {
			$combined_url = $this->build_combined( array_column( $group, 'url' ), 'js', $group[0]['url'] );
			if ( null === $combined_url ) {
				continue;
			}
			$defer       = ! empty( $group[0]['defer'] ) ? ' defer' : '';
			$replacement = '<script src="' . esc_attr( $combined_url ) . '"' . $defer . '></script>';
			$html        = $this->replace_group( $html, $group, $replacement );
		}

		return $html;
	}

	/**
	 * Build a combined asset file, returning its absolute URL.
	 *
	 * @param string[] $urls
	 * @param string   $type css|js
	 * @param string   $first Base URL for relative css url() resolution.
	 * @return string|null
	 */
	private function build_combined( array $urls, string $type, string $first ): ?string {
		$dir = \CosmicCache\Cache\Vary::cacheRoot() . '/' . self::COMBINED_DIR;

		// Refuse to combine when the cache root cannot be exposed over HTTP
		// (e.g. COSMIC_CACHE_DIR lives outside WP_CONTENT_DIR): writing a
		// combined file we cannot serve would leave the page with dead links.
		$public_dir = $this->public_combined_dir( $dir );
		if ( null === $public_dir ) {
			return null;
		}

		$contents = array();
		foreach ( $urls as $url ) {
			$content = $this->fetch( $url );
			if ( null === $content ) {
				return null;
			}
			// Strip a leading UTF-8 BOM so it cannot corrupt the concatenation.
			if ( 0 === strpos( $content, "\xEF\xBB\xBF" ) ) {
				$content = substr( $content, 3 );
			}
			if ( 'css' === $type ) {
				$content = $this->rewrite_css_urls( $content, $url );
			}
			$contents[] = $content;
		}

		$hash    = sha1( implode( "\n", $contents ) );
		$file    = $dir . '/' . $hash . '.' . $type;
		// Join with "\n;\n" so a trailing line comment cannot comment out the
		// separator and ASI hazards (`var a=1\n(function(){})()`) are avoided.
		$content = implode( "\n;\n", $contents );

		if ( ! is_file( $file ) ) {
			\CosmicCache\Cache\Storage\Disk::atomicWrite( $file, $content );
		} else {
			// Refresh the mtime: the bundle is still referenced by a freshly
			// captured page, so GC must not treat it as orphaned (OP-14).
			@touch( $file );
		}

		return $public_dir . '/' . $hash . '.' . $type;
	}

	/**
	 * Map a directory inside the cache root to its public URL prefix, or null
	 * when it is not web-addressable (outside WP_CONTENT_DIR).
	 *
	 * @param string $dir
	 * @return string|null
	 */
	private function public_combined_dir( string $dir ): ?string {
		$wp_content   = rtrim( WP_CONTENT_DIR, '/\\' );
		$dir_norm     = str_replace( '\\', '/', $dir );
		$content_norm = str_replace( '\\', '/', $wp_content );

		if ( $dir_norm !== $content_norm && 0 !== strpos( $dir_norm, $content_norm . '/' ) ) {
			return null;
		}

		$rel      = ltrim( substr( $dir_norm, strlen( $content_norm ) ), '/' );
		$base_url = defined( 'WP_CONTENT_URL' ) ? WP_CONTENT_URL : home_url( '/wp-content' );

		return rtrim( $base_url, '/' ) . ( '' === $rel ? '' : '/' . $rel );
	}

	/**
	 * Rewrite relative url() and quoted @import references in CSS to
	 * root-absolute paths (valid from the combined directory).
	 *
	 * @param string $css
	 * @param string $base_url
	 * @return string
	 */
	private function rewrite_css_urls( string $css, string $base_url ): string {
		$base_dir = $this->asset_dir( $base_url );
		$rewrite  = static function ( string $url ) use ( $base_dir ): string {
			$url = trim( $url );
			if ( '' === $url || 0 === strpos( $url, 'data:' ) || 0 === strpos( $url, '#' )
				|| preg_match( '#^https?://#i', $url ) || 0 === strpos( $url, '//' )
				|| 0 === strpos( $url, '/' ) ) {
				return $url;
			}
			$dir = trim( $base_dir, '/' );
			return '' === $dir ? '/' . ltrim( $url, '/' ) : '/' . $dir . '/' . ltrim( $url, '/' );
		};

		$css = (string) preg_replace_callback(
			'#url\(\s*(["\']?)(.*?)\1\s*\)#is',
			static function ( $m ) use ( $rewrite ) {
				$new = $rewrite( $m[2] );
				if ( $new === $m[2] ) {
					return $m[0];
				}
				return 'url(' . $m[1] . $new . $m[1] . ')';
			},
			$css
		);

		return (string) preg_replace_callback(
			'#(@import\s+)(["\'])(.*?)\2#is',
			static function ( $m ) use ( $rewrite ) {
				$new = $rewrite( $m[3] );
				if ( $new === $m[3] ) {
					return $m[0];
				}
				return $m[1] . $m[2] . $new . $m[2];
			},
			$css
		);
	}

	/**
	 * Is an asset eligible (local, not excluded, not already combined)?
	 *
	 * @param string   $url
	 * @param string   $type css|js
	 * @param string[] $excluded
	 * @return bool
	 */
	private function eligible( string $url, string $type, array $excluded ): bool {
		if ( '' === $url ) {
			return false;
		}
		// Only real asset URLs with a matching extension (and, for CSS, only
		// stylesheet rel — enforced by the caller for <link>). Prevents a
		// crafted href that traverses the filesystem from being fetched.
		$path = (string) parse_url( $url, PHP_URL_PATH );
		$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( 'css' === $type && 'css' !== $ext ) {
			return false;
		}
		if ( 'js' === $type && 'js' !== $ext ) {
			return false;
		}
		if ( preg_match( '#(^|/)\.\.(/|$)#', $path ) ) {
			return false;
		}
		if ( ! $this->is_local( $url ) ) {
			return false;
		}
		if ( preg_match( '#(^|/)' . preg_quote( self::COMBINED_DIR, '#' ) . '(/|$)#', $path ) ) {
			return false;
		}
		foreach ( $excluded as $pattern ) {
			if ( \CosmicCache\Cache\Bypass::matches( (string) $pattern, $url ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Is this classic JavaScript (no type or a JS MIME type)?
	 *
	 * @param array<int,array<string,mixed>> $parsed
	 * @return bool
	 */
	private static function is_classic_js( array $parsed ): bool {
		$type = HtmlAttributes::get( $parsed, 'type' );
		if ( null === $type || '' === trim( $type ) ) {
			return true;
		}
		return 1 === preg_match( '/^(?:text\/)?(?:javascript|ecmascript)$/i', trim( $type ) );
	}

	/**
	 * Is this <link> tag a stylesheet?
	 *
	 * @param string $tag
	 * @return bool
	 */
	private function is_stylesheet( string $tag ): bool {
		$parsed = HtmlAttributes::parse( substr( $tag, 5, -1 ) );
		$rel    = HtmlAttributes::get( $parsed, 'rel' );
		if ( null === $rel ) {
			return false;
		}
		$tokens = preg_split( '/\s+/', strtolower( trim( $rel ) ) ) ?: array();
		return in_array( 'stylesheet', $tokens, true );
	}

	/**
	 * Carry over attributes shared identically by every tag in a group.
	 *
	 * @param string[] $tags
	 * @param string[] $names
	 * @return string "" or " name=\"value\" name2"
	 */
	private function carry_attrs( array $tags, array $names ): string {
		$carried = array();
		foreach ( $names as $name ) {
			$common = null;
			$value  = null;
			foreach ( $tags as $tag ) {
				$parsed = HtmlAttributes::parse( substr( $tag, 5, -1 ) );
				$v      = HtmlAttributes::get( $parsed, $name );
				if ( null === $common ) {
					$common = true;
					$value  = $v;
				} elseif ( $v !== $value ) {
					$common = false;
					break;
				}
			}
			// Only carry an attribute that is present and identical on all tags.
			if ( true === $common && null !== $value && '' !== $value ) {
				$carried[] = ' ' . $name . '="' . esc_attr( $value ) . '"';
			}
		}
		return implode( '', $carried );
	}

	/**
	 * Replace the exact source span of a group (first tag start to last tag
	 * end). Uses captured offsets, so content literally printed between the two
	 * tags is never part of a group (groups only join across whitespace) and
	 * an identical tag string elsewhere in the page can never be grabbed.
	 *
	 * @param string         $html
	 * @param array<int,array<string,mixed>> $group
	 * @param string         $replacement
	 * @return string
	 */
	private function replace_group( string $html, array $group, string $replacement ): string {
		$start = (int) $group[0]['start'];
		$end   = (int) $group[ count( $group ) - 1 ]['end'];

		if ( $end <= $start ) {
			return $html;
		}

		return substr_replace( $html, $replacement, $start, $end - $start );
	}

	/**
	 * Directory of an asset URL (path dirname without the query).
	 *
	 * @param string $url
	 * @return string
	 */
	private function asset_dir( string $url ): string {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		$dir  = dirname( $path );
		return ( '/' === $dir || '.' === $dir ) ? '' : $dir;
	}

	/**
	 * Extract href attribute.
	 *
	 * @param string $tag
	 * @return string
	 */
	private function href( string $tag ): string {
		return html_entity_decode( $this->attr( $tag, 'href' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Extract an attribute value.
	 *
	 * @param string $tag
	 * @param string $name
	 * @return string
	 */
	private function attr( string $tag, string $name ): string {
		$parsed = HtmlAttributes::parse( substr( $tag, 5, -1 ) );
		$value  = HtmlAttributes::get( $parsed, $name );
		return $value ?? '';
	}
}
