<?php
/**
 * DeferJS: add defer to eligible external scripts without reordering them.
 *
 * The stage is intentionally conservative: external `defer` scripts execute
 * after parsing (before DOMContentLoaded), while inline and blocking scripts
 * execute during parsing. Defer is therefore only added to a trailing suffix
 * of eligible scripts that comes after the last script executing during parse,
 * so document order is preserved. Inline scripts are wrapped in
 * DOMContentLoaded only when the page contains no external scripts at all.
 *
 * Never touches scripts matching defer_exclude, JSON-LD/JSON data scripts,
 * ES modules, or external tags carrying an inline body.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Optimization;

final class DeferJS {

	/**
	 * @param string              $html
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	public function process( string $html, array $settings ): string {
		if ( empty( $settings['defer_js'] ) ) {
			return $html;
		}

		$excluded = (array) ( $settings['defer_exclude'] ?? array() );

		if ( ! preg_match_all( '#<script\b([^>]*)>(.*?)</script>#is', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}

		$scripts   = array();
		$has_ext   = false;
		$has_mod   = false;
		$last_imm  = -1;

		foreach ( $matches as $i => $m ) {
			$full  = $m[0][0];
			$start = (int) $m[0][1];
			$attrs = $m[1][0];
			$body  = $m[2][0];
			$parsed = HtmlAttributes::parse( $attrs );

			$type = HtmlAttributes::get( $parsed, 'type' );
			if ( null !== $type && 'module' === strtolower( trim( $type ) ) ) {
				$has_mod = true;
			}

			$is_external = HtmlAttributes::has( $parsed, 'src' );
			$has_body    = '' !== trim( $body );
			$is_classic  = self::is_classic_js( $parsed );

			if ( $is_external ) {
				$has_ext = true;
			}

			$candidate = false;
			$blocking  = false;

			if ( ! $is_classic ) {
				// Non-JS data blocks do not execute: neutral.
				$blocking = false;
			} elseif ( $is_external ) {
				$defer_like = HtmlAttributes::boolean( $parsed, 'defer' ) || HtmlAttributes::boolean( $parsed, 'async' );
				if ( $has_body ) {
					// Preserve the body verbatim: never drop inline content just
					// because a src attribute is present (OP-2).
					$blocking = true;
				} elseif ( self::excluded( $attrs, $excluded ) || $defer_like ) {
					// Excluded scripts stay blocking unless async/defer.
					$blocking = ! HtmlAttributes::boolean( $parsed, 'async' ) && ! HtmlAttributes::boolean( $parsed, 'defer' );
				} else {
					$candidate = true;
				}
			} else {
				// Executable inline script: runs during parse (immediate).
				$blocking = $has_body;
			}

			if ( $blocking ) {
				$last_imm = $i;
			}

			$scripts[] = array(
				'full'      => $full,
				'start'     => $start,
				'attrs'     => $attrs,
				'body'      => $body,
				'parsed'    => $parsed,
				'candidate' => $candidate,
			);
		}

		// ES modules have defer-like semantics of their own; mixing them with
		// rewritten classic defers is not safe, so leave the page untouched.
		if ( $has_mod ) {
			return $html;
		}

		$replacements = array();

		if ( ! $has_ext ) {
			// Inline-only page: safe to move non-essential inline scripts to
			// DOMContentLoaded (listeners run in document order).
			foreach ( $scripts as $script ) {
				$parsed = $script['parsed'];
				if ( HtmlAttributes::has( $parsed, 'src' ) && self::is_classic_js( $parsed ) ) {
					continue;
				}
				if ( ! self::is_classic_js( $parsed ) || self::excluded( $script['attrs'], $excluded ) || self::already_deferred( $script['body'] ) || '' === trim( $script['body'] ) ) {
					continue;
				}
				$wrapped = "document.addEventListener('DOMContentLoaded',function(){/*<![CDATA[*/" . $script['body'] . "\n/*]]>*/});";
				$replacements[] = array(
					'start' => $script['start'],
					'len'   => strlen( $script['full'] ),
					'repl'  => '<script' . $script['attrs'] . '>' . $wrapped . '</script>',
				);
			}
		} else {
			foreach ( $scripts as $i => $script ) {
				if ( ! $script['candidate'] || $i <= $last_imm ) {
					continue;
				}
				$replacements[] = array(
					'start' => $script['start'],
					'len'   => strlen( $script['full'] ),
					'repl'  => '<script' . $script['attrs'] . ' defer>' . $script['body'] . '</script>',
				);
			}
		}

		// Apply right-to-left so earlier offsets stay valid.
		foreach ( array_reverse( $replacements ) as $r ) {
			$html = substr_replace( $html, $r['repl'], $r['start'], $r['len'] );
		}

		return $html;
	}

	/**
	 * Is the script classic JavaScript (no type, or JS MIME type)?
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
	 * Does the tag match an exclusion pattern (src URL or attributes)?
	 *
	 * @param string   $attrs
	 * @param string[] $excluded
	 * @return bool
	 */
	private static function excluded( string $attrs, array $excluded ): bool {
		foreach ( $excluded as $pattern ) {
			if ( \CosmicCache\Cache\Bypass::matches( (string) $pattern, $attrs ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Skip inline scripts that already defer themselves.
	 *
	 * @param string $body
	 * @return bool
	 */
	private static function already_deferred( string $body ): bool {
		foreach ( array( 'DOMContentLoaded', 'jQuery(document).ready', 'jQuery(function', '$(function', 'window.addEventListener(\'load\'', 'window.onload' ) as $needle ) {
			if ( false !== strpos( $body, $needle ) ) {
				return true;
			}
		}
		return false;
	}
}
