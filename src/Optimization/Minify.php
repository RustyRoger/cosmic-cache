<?php
/**
 * Minify: conservative HTML whitespace/comment cleanup.
 *
 * Preserves IE conditionals, <pre>/<textarea>/<style>/<script> verbatim and
 * never touches text-node or attribute whitespace. Only whitespace that sits
 * exclusively between two tags is collapsed to a single space, so adjacent
 * inline elements stay visually separated.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Optimization;

final class Minify {

	/**
	 * @param string              $html
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	public function process( string $html, array $settings ): string {
		// Master gate: HTML-level minification is opt-in. With minify_html off
		// (the default) the pipeline leaves the markup byte-identical.
		if ( empty( $settings['minify_html'] ) ) {
			return $html;
		}
		return $this->minify_html( $html );
	}

	/**
	 * Minify HTML, protecting sensitive regions.
	 *
	 * @param string $html
	 * @return string
	 */
	private function minify_html( string $html ): string {
		$protected = array();

		// Protect pre/textarea and raw-text tags verbatim. CSS/JS minification
		// is intentionally not supported: regex-based minifiers corrupt valid
		// stylesheets and scripts (audit OP-1/OP-6).
		$html = preg_replace_callback(
			'#<(pre|textarea|style|script)\b[^>]*>.*?</\1>#is',
			static function ( $m ) use ( &$protected ) {
				$key = "\x1A" . count( $protected ) . "\x1A";
				$protected[ $key ] = $m[0];
				return $key;
			},
			$html
		) ?? $html;

		// Protect IE conditionals.
		$html = preg_replace_callback(
			'#<!--\[if[^>]*>.*?<!\[endif\]-->#is',
			static function ( $m ) use ( &$protected ) {
				$key = "\x1A" . count( $protected ) . "\x1A";
				$protected[ $key ] = $m[0];
				return $key;
			},
			$html
		) ?? $html;

		// Protect comments that carry meaning: SSI includes/directives (#),
		// Gutenberg block markers (wp: / wp:), WP <!--more--> / <!--nextpage-->.
		$html = preg_replace_callback(
			'#<!--\s*([\#]|/?wp:|more|nextpage)[^\n]*?-->#i',
			static function ( $m ) use ( &$protected ) {
				$key = "\x1A" . count( $protected ) . "\x1A";
				$protected[ $key ] = $m[0];
				return $key;
			},
			$html
		) ?? $html;

		// Drop the remaining plain comments.
		$html = preg_replace( '#<!--(?!\[if)[\s\S]*?(?<!\[endif\])-->#', '', $html ) ?? $html;

		// Collapse whitespace-only gaps between tags to a single space. Text
		// nodes (even whitespace-only runs inside white-space:pre content) and
		// attribute values are never touched, and inline siblings keep their
		// separating space: `</a> <a>` must not become `</a><a>`.
		$html = preg_replace( '/>\s+</', '> <', $html ) ?? $html;

		// Restore protected regions.
		return strtr( $html, $protected );
	}
}
