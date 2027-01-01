<?php
/**
 * CriticalCSS: inline above-the-fold CSS and load the rest asynchronously.
 *
 * Experimental, off by default. When enabled and a critical CSS snippet is
 * provided, it is inlined in <head> as <style id="cosmic-critical-css"> and
 * every other stylesheet link becomes non-render-blocking: rel=preload
 * as=style with an onload swap to stylesheet plus a <noscript> fallback.
 *
 * Never touches: stylesheets already preloaded/async (onload present),
 * stylesheets with a non-"all" media attribute, and anything listed in
 * critical_css_exclude or exclude_css. Links that are excluded keep the
 * render-blocking rel=stylesheet.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Optimization;

final class CriticalCSS {

	/**
	 * Option flag (timestamp) marking the pasted snippet as possibly stale.
	 * Set when the theme/plugins/customizer change; cleared when the operator
	 * saves a fresh snippet. Never disables anything by itself.
	 *
	 * @var string
	 */
	public const STALE_OPTION = 'cosmic_cache_critical_stale';

	/**
	 * Option holding snippet provenance (hash/time/theme/version) shown in
	 * the Optimization tab so the operator knows what the snippet was made for.
	 *
	 * @var string
	 */
	public const META_OPTION = 'cosmic_cache_critical_meta';

	/**
	 * Option holding a generated draft awaiting review (never live).
	 *
	 * @var string
	 */
	public const DRAFT_OPTION = 'cosmic_cache_critical_draft';

	/**
	 * Option holding the pre-apply snippet for one-click revert.
	 *
	 * @var string
	 */
	public const PREV_OPTION = 'cosmic_cache_critical_prev';

	/**
	 * Mark the pasted snippet as possibly stale (theme/plugin/customizer
	 * change). Fail-open: only sets a flag consumed by the admin notice.
	 *
	 * @return void
	 */
	public static function markStale(): void {
		if ( function_exists( 'update_option' ) ) {
			update_option( self::STALE_OPTION, time(), false );
		}
	}

	/**
	 * Clear the stale flag (fresh snippet saved).
	 *
	 * @return void
	 */
	public static function clearStale(): void {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::STALE_OPTION );
		}
	}

	/**
	 * Is the pasted snippet flagged as possibly stale?
	 *
	 * @return bool
	 */
	public static function isStale(): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}
		return (bool) get_option( self::STALE_OPTION, false );
	}

	/**
	 * Record snippet provenance for the Optimization tab display.
	 *
	 * An empty snippet carries no provenance: any recorded meta is removed
	 * so the tab never shows a hash for zero bytes.
	 *
	 * @param string $snippet The saved critical CSS snippet.
	 * @return void
	 */
	public static function recordMeta( string $snippet ): void {
		if ( ! function_exists( 'update_option' ) ) {
			return;
		}

		if ( '' === trim( $snippet ) ) {
			if ( function_exists( 'delete_option' ) ) {
				delete_option( self::META_OPTION );
			}
			return;
		}

		$theme   = '';
		$version = '';
		if ( function_exists( 'get_stylesheet' ) ) {
			$theme = (string) get_stylesheet();
		}
		if ( function_exists( 'wp_get_theme' ) ) {
			// wp_get_theme() always returns a WP_Theme in a booted WP admin;
			// the function_exists() guard above keeps unit tests (no WP) safe.
			$version = (string) wp_get_theme()->get( 'Version' );
		}

		update_option(
			self::META_OPTION,
			array(
				'hash'    => sha1( $snippet ),
				'length'  => strlen( $snippet ),
				'time'    => time(),
				'theme'   => $theme,
				'version' => $version,
			),
			false
		);
	}

	/**
	 * Snippet provenance meta, or empty array when never recorded.
	 *
	 * @return array<string,mixed>
	 */
	public static function meta(): array {
		if ( ! function_exists( 'get_option' ) ) {
			return array();
		}
		$meta = get_option( self::META_OPTION, array() );
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Store a generated draft for review. Drafts are never live.
	 *
	 * @param array<string,mixed> $draft Generator result array.
	 * @return void
	 */
	public static function saveDraft( array $draft ): void {
		if ( function_exists( 'update_option' ) ) {
			$draft['time'] = time();
			update_option( self::DRAFT_OPTION, $draft, false );
		}
	}

	/**
	 * Generated draft awaiting review, or empty array when none exists.
	 *
	 * @return array<string,mixed>
	 */
	public static function draft(): array {
		if ( ! function_exists( 'get_option' ) ) {
			return array();
		}
		$draft = get_option( self::DRAFT_OPTION, array() );
		return is_array( $draft ) ? $draft : array();
	}

	/**
	 * Discard the draft without applying it.
	 *
	 * @return void
	 */
	public static function discardDraft(): void {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::DRAFT_OPTION );
		}
	}

	/**
	 * Apply the reviewed draft as the live snippet.
	 *
	 * Backs the current snippet up for one-click revert, saves through
	 * Config::save() (sanitize + recompile), purges the page cache (new HTML
	 * embeds the snippet), then clears the stale flag and records provenance
	 * like a manual paste. Never flips `critical_css_enabled` — enabling
	 * stays the operator's explicit choice.
	 *
	 * @param array<string,mixed> $settings Current plugin settings.
	 * @return bool
	 */
	public static function applyDraft( array $settings ): bool {
		$draft = self::draft();
		$css   = trim( (string) ( $draft['css'] ?? '' ) );
		if ( '' === $css || ! function_exists( 'update_option' ) ) {
			return false;
		}

		$previous                 = (string) ( $settings['critical_css'] ?? '' );
		$settings['critical_css'] = $css;

		if ( ! \CosmicCache\Config::save( $settings ) ) {
			// Keep any existing backup untouched when the save fails.
			return false;
		}

		// Only record the pre-apply snippet after the new value was persisted;
		// writing it first would clobber a previous backup on a failed save.
		update_option( self::PREV_OPTION, $previous, false );

		// Config::save() updates the option, which triggers Plugin::sync_settings()
		// and its single page-cache purge; do not purge a second time here.
		self::clearStale();
		self::recordMeta( $css );
		self::discardDraft();
		return true;
	}

	/**
	 * Restore the pre-apply snippet (one-click revert). The backup is consumed
	 * on success so a second revert cannot silently restore stale CSS.
	 *
	 * @return bool False when no backup exists or the save failed.
	 */
	public static function revert(): bool {
		if ( ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return false;
		}
		$prev = get_option( self::PREV_OPTION, null );
		if ( ! is_string( $prev ) ) {
			return false;
		}

		$settings = \CosmicCache\Config::loadWithoutIntegrations();
		$settings['critical_css'] = $prev;
		if ( ! \CosmicCache\Config::save( $settings ) ) {
			return false;
		}

		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::PREV_OPTION );
		}

		// Config::save() triggers Plugin::sync_settings(), which performs the
		// single page-cache purge; do not purge again here.
		self::clearStale();
		self::recordMeta( $prev );
		return true;
	}

	/**
	 * Is a pre-apply backup available for revert?
	 *
	 * @return bool
	 */
	public static function canRevert(): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}
		return is_string( get_option( self::PREV_OPTION, null ) );
	}

	/**
	 * `upgrader_process_complete` callback: flag stale on plugin/theme
	 * updates or installs (CSS sources may have changed).
	 *
	 * @param mixed $upgrader Unused.
	 * @param mixed $options Upgrader options array.
	 * @return void
	 */
	public static function onUpgrader( $upgrader, $options ): void {
		if ( ! is_array( $options ) ) {
			return;
		}
		$type = (string) ( $options['type'] ?? '' );
		if ( 'plugin' === $type || 'theme' === $type ) {
			self::markStale();
		}
	}

	/**
	 * @param string              $html
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	public function process( string $html, array $settings ): string {
		if ( empty( $settings['critical_css_enabled'] ) || '' === trim( (string) ( $settings['critical_css'] ?? '' ) ) ) {
			return $html;
		}

		$excluded = array_merge(
			(array) ( $settings['critical_css_exclude'] ?? array() ),
			(array) ( $settings['exclude_css'] ?? array() )
		);

		if ( ! preg_match_all( '#<link\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		$nonce    = $this->page_nonce( $html );
		$first    = null;
		$rewrites = array();

		foreach ( $m[0] as $match ) {
			$tag   = $match[0];
			$start = (int) $match[1];

			if ( ! $this->is_stylesheet( $tag ) ) {
				continue;
			}
			if ( $this->skip( $tag, $excluded ) ) {
				continue;
			}

			$end        = $start + strlen( $tag );
			$rewrites[] = array( $start, $end, $this->async_link( $tag ) );
			$first      = ( null === $first ) ? $start : $first;
		}

		if ( ! $rewrites ) {
			return $html;
		}

		// Replace right-to-left so earlier offsets stay valid.
		foreach ( array_reverse( $rewrites ) as $r ) {
			$html = substr_replace( $html, $r[2], $r[0], $r[1] - $r[0] );
		}

		// Inline the critical CSS just before the first stylesheet. Escape any
		// `</style` sequence in the snippet so it cannot close the tag early
		// (OP-15).
		$snippet = preg_replace( '#</style#i', '<\\/style', (string) $settings['critical_css'] ) ?? (string) $settings['critical_css'];
		$style   = '<style id="cosmic-critical-css">' . $snippet . '</style>' . "\n";
		$html    = substr_replace( $html, $style, $first, 0 );

		return $this->inject_loader( $html, $nonce );
	}

	/**
	 * Loader script for the CSP-safe preload→stylesheet swap (no inline event
	 * handlers). Reuses the page's CSP nonce when one is present.
	 *
	 * @param string $html
	 * @param string $nonce
	 * @return string
	 */
	private function inject_loader( string $html, string $nonce ): string {
		$nonce_attr = '' !== $nonce ? ' nonce="' . htmlspecialchars( $nonce, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '"' : '';
		$loader     = '<script' . $nonce_attr . '>(function(){var l=document.querySelectorAll(\'link[data-cosmic-preload]\');for(var i=0;i<l.length;i++){(function(e){function a(){e.rel=\'stylesheet\';e.removeAttribute(\'data-cosmic-preload\');}if(e.sheet){a();}else{e.addEventListener(\'load\',a);}})(l[i]);}})();</script>' . "\n";

		if ( preg_match( '#</head\s*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return substr_replace( $html, $loader, (int) $m[0][1], 0 );
		}
		if ( preg_match( '#</body\s*>#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return substr_replace( $html, $loader, (int) $m[0][1], 0 );
		}
		return $html . $loader;
	}

	/**
	 * Find an existing CSP nonce on the page (first script nonce attribute).
	 *
	 * @param string $html
	 * @return string
	 */
	private function page_nonce( string $html ): string {
		if ( ! preg_match_all( '#<script\b([^>]*)>#i', $html, $m ) ) {
			return '';
		}
		foreach ( $m[1] as $attrs ) {
			$parsed = HtmlAttributes::parse( $attrs );
			$nonce  = HtmlAttributes::get( $parsed, 'nonce' );
			if ( null !== $nonce && '' !== trim( $nonce ) ) {
				return trim( $nonce );
			}
		}
		return '';
	}

	/**
	 * Is this <link> tag a render-blocking stylesheet we can defer?
	 *
	 * @param string   $tag
	 * @param string[] $excluded
	 * @return bool
	 */
	private function skip( string $tag, array $excluded ): bool {
		$parsed = HtmlAttributes::parse( substr( $tag, 5, -1 ) );

		// Already async / preloaded: leave alone.
		if ( HtmlAttributes::has( $parsed, 'onload' ) ) {
			return true;
		}
		$rel = HtmlAttributes::get( $parsed, 'rel' );
		if ( null !== $rel ) {
			$tokens = preg_split( '/\s+/', strtolower( trim( $rel ) ) ) ?: array();
			if ( in_array( 'preload', $tokens, true ) || in_array( 'alternate', $tokens, true ) ) {
				return true;
			}
		}

		// Non-"all" media is already non-render-blocking.
		$media = $this->attr( $tag, 'media' );
		if ( '' !== $media && 'all' !== strtolower( trim( $media ) ) ) {
			return true;
		}

		$url = $this->attr( $tag, 'href' );
		if ( '' === $url ) {
			return true;
		}

		foreach ( $excluded as $pattern ) {
			if ( \CosmicCache\Cache\Bypass::matches( (string) $pattern, $tag )
				|| \CosmicCache\Cache\Bypass::matches( (string) $pattern, $url ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Convert a render-blocking stylesheet link into a non-blocking preload
	 * with a CSP-safe loader swap and a <noscript> fallback.
	 *
	 * @param string $tag
	 * @return string
	 */
	private function async_link( string $tag ): string {
		$attrs  = substr( $tag, 5, -1 );
		$parsed = HtmlAttributes::parse( $attrs );

		$edits = array();
		$rel   = null;
		foreach ( $parsed as $entry ) {
			if ( 'rel' === $entry['name'] ) {
				$rel = $entry;
				break;
			}
		}
		if ( null !== $rel ) {
			// Replace the rel attribute content in place with the preload value.
			$edits[] = array(
				'start' => (int) $rel['start'],
				'end'   => (int) $rel['end'],
				'repl'  => 'rel="preload" as="style" data-cosmic-preload="1"',
			);
		} else {
			$attrs = ' rel="preload" as="style" data-cosmic-preload="1"' . $attrs;
		}

		if ( $edits ) {
			usort(
				$edits,
				static function ( $a, $b ) {
					return $b['start'] <=> $a['start'];
				}
			);
			foreach ( $edits as $edit ) {
				$attrs = substr_replace( $attrs, $edit['repl'], $edit['start'], $edit['end'] - $edit['start'] );
			}
		}

		$preload = '<link' . $attrs . '>';
		return $preload . '<noscript>' . $tag . '</noscript>';
	}

	/**
	 * Does this <link> tag reference a stylesheet (exact rel token, never an
	 * alternate stylesheet)?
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
		return in_array( 'stylesheet', $tokens, true ) && ! in_array( 'alternate', $tokens, true );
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
		return null === $value ? '' : html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
