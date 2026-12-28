<?php
/**
 * LazyLoad: defer off-screen images via data-cosmic-src and add native
 * loading="lazy" to iframes.
 *
 * Images keep their exact attribute bytes (including HTML entities such as
 * `&amp;`) when moved into data-cosmic-src/data-cosmic-srcset; `<picture>`
 * blocks and raw-text/script blocks are left untouched. Iframes use the
 * browser-native loading="lazy" attribute so no placeholder iframe or
 * duplicate <noscript> markup is needed.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Optimization;

final class LazyLoad {

	/**
	 * Transparent placeholder (1x1 gif).
	 */
	private const PLACEHOLDER = 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';

	/**
	 * @param string              $html
	 * @param array<string,mixed> $settings
	 * @return string
	 */
	public function process( string $html, array $settings ): string {
		if ( empty( $settings['lazyload'] ) && empty( $settings['lazyload_iframes'] ) ) {
			return $html;
		}

		$do_images = ! empty( $settings['lazyload'] );
		$do_iframes = ! empty( $settings['lazyload_iframes'] );

		if ( $do_images ) {
			$html = $this->lazy_images( $html );
		}
		if ( $do_iframes ) {
			$html = $this->lazy_iframes( $html );
		}

		if ( $do_images && false !== strpos( $html, 'data-cosmic-src' ) ) {
			$html = $this->inject_observer( $html );
		}

		return $html;
	}

	/**
	 * Swap lazy-loadable images.
	 *
	 * @param string $html
	 * @return string
	 */
	private function lazy_images( string $html ): string {
		$protected = array();
		$html      = $this->protect( $html, '#<(script|style|textarea|noscript|picture)\b[^>]*>.*?</\1>#is', $protected );

		$html = (string) preg_replace_callback(
			'#<img\b[^>]*>#i',
			static function ( $m ) {
				return self::swap_image( $m[0] );
			},
			$html
		);

		return strtr( $html, $protected );
	}

	/**
	 * Rewrite one <img> tag, or return it unchanged when ineligible.
	 *
	 * @param string $tag
	 * @return string
	 */
	private static function swap_image( string $tag ): string {
		$attrs  = substr( $tag, 4, -1 ); // Strip `<img` and closing `>`.
		$parsed = HtmlAttributes::parse( $attrs );

		// Skip already processed / forced eager / placeholder images.
		if ( HtmlAttributes::has( $parsed, 'data-cosmic-src' ) ) {
			return $tag;
		}
		$loading = HtmlAttributes::get( $parsed, 'loading' );
		if ( null !== $loading && 'eager' === strtolower( trim( html_entity_decode( $loading, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) ) {
			return $tag;
		}
		$class = HtmlAttributes::get( $parsed, 'class' );
		if ( null !== $class && false !== strpos( strtolower( (string) $class ), 'skip-lazy' ) ) {
			return $tag;
		}

		// Only swap imgs that carry BOTH src and class, so a bare/tracker
		// <img> is never rewritten (audit C4).
		$src_entry  = self::attr_entry( $parsed, 'src' );
		$class_entry = self::attr_entry( $parsed, 'class' );
		if ( null === $src_entry || null === $class_entry ) {
			return $tag;
		}
		$raw_src = (string) $src_entry['value'];
		if ( '' === $raw_src ) {
			return $tag;
		}
		$decoded_src = html_entity_decode( $raw_src, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( 0 === stripos( $decoded_src, 'data:image' ) ) {
			return $tag;
		}

		$edits = array();
		// Replace the src attribute with the placeholder, keeping the tag's
		// other attributes and raw values byte-identical.
		$edits[] = array(
			'start' => (int) $src_entry['start'],
			'end'   => (int) $src_entry['end'],
			'repl'  => 'src="' . self::PLACEHOLDER . '"',
		);

		// Rename srcset to data-cosmic-srcset in place (raw value untouched).
		$srcset_entry = self::attr_entry( $parsed, 'srcset' );
		if ( null !== $srcset_entry ) {
			$edits[] = array(
				'start' => (int) $srcset_entry['start'],
				'end'   => (int) $srcset_entry['start'] + strlen( 'srcset' ),
				'repl'  => 'data-cosmic-srcset',
			);
		}

		$new_attrs = self::apply_edits( $attrs, $edits );
		$new_attrs .= ' data-cosmic-src="' . $raw_src . '"';
		$has_loading = HtmlAttributes::has( $parsed, 'loading' );
		if ( ! $has_loading ) {
			$new_attrs .= ' loading="lazy"';
		}

		return '<img' . $new_attrs . '><noscript>' . $tag . '</noscript>';
	}

	/**
	 * Add native loading="lazy" to iframes (no placeholder/duplicate markup).
	 *
	 * @param string $html
	 * @return string
	 */
	private function lazy_iframes( string $html ): string {
		$protected = array();
		$html      = $this->protect( $html, '#<(script|style|textarea|noscript)\b[^>]*>.*?</\1>#is', $protected );

		$html = (string) preg_replace_callback(
			'#<iframe\b[^>]*>#i',
			static function ( $m ) {
				$tag    = $m[0];
				$attrs  = substr( $tag, 7, -1 ); // Strip `<iframe` and closing `>`.
				$parsed = HtmlAttributes::parse( $attrs );

				if ( HtmlAttributes::has( $parsed, 'data-cosmic-src' ) ) {
					return $tag;
				}
				$loading = HtmlAttributes::get( $parsed, 'loading' );
				if ( null !== $loading ) {
					// Respect eager and avoid duplicating an existing loading attr.
					return $tag;
				}
				$src = HtmlAttributes::get( $parsed, 'src' );
				if ( null === $src || '' === trim( $src ) || 0 === stripos( trim( html_entity_decode( $src, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), 'about:blank' ) ) {
					return $tag;
				}

				return '<iframe' . $attrs . ' loading="lazy">';
			},
			$html
		);

		return strtr( $html, $protected );
	}

	/**
	 * Protect raw-text/structural blocks behind placeholders.
	 *
	 * @param string              $html
	 * @param string              $pattern
	 * @param array<string,string> $protected
	 * @return string
	 */
	private function protect( string $html, string $pattern, array &$protected ): string {
		return preg_replace_callback(
			$pattern,
			static function ( $m ) use ( &$protected ) {
				$key = "\x1D" . count( $protected ) . "\x1D";
				$protected[ $key ] = $m[0];
				return $key;
			},
			$html
		) ?? $html;
	}

	/**
	 * Find a parsed attribute entry by exact name.
	 *
	 * @param array<int,array<string,mixed>> $parsed
	 * @param string                         $name
	 * @return array<string,mixed>|null
	 */
	private static function attr_entry( array $parsed, string $name ): ?array {
		foreach ( $parsed as $entry ) {
			if ( $name === $entry['name'] ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Apply offset edits right-to-left.
	 *
	 * @param string                                    $text
	 * @param array<int,array{start:int,end:int,repl:string}> $edits
	 * @return string
	 */
	private static function apply_edits( string $text, array $edits ): string {
		usort(
			$edits,
			static function ( $a, $b ) {
				return $b['start'] <=> $a['start'];
			}
		);
		foreach ( $edits as $edit ) {
			$text = substr_replace( $text, $edit['repl'], $edit['start'], $edit['end'] - $edit['start'] );
		}
		return $text;
	}

	/**
	 * Inject the IntersectionObserver bootstrap before </body>.
	 *
	 * @param string $html
	 * @return string
	 */
	private function inject_observer( string $html ): string {
		$script = '<script type="text/javascript">'
			. "(function(){var t=[].slice.call(document.querySelectorAll('[data-cosmic-src],[data-cosmic-srcset]'));"
			. 'if(!("IntersectionObserver"in window)){t.forEach(function(e){var s=e.getAttribute("data-cosmic-src");'
			. 'var ss=e.getAttribute("data-cosmic-srcset");if(ss){e.setAttribute("srcset",ss);}'
			. 'if(s){e.setAttribute("src",s);}});return;}'
			. 'var o=new IntersectionObserver(function(es){es.forEach(function(en){if(en.isIntersecting){'
			. 'var e=en.target,s=e.getAttribute("data-cosmic-src"),ss=e.getAttribute("data-cosmic-srcset");'
			. 'if(ss){e.setAttribute("srcset",ss);}if(s){e.setAttribute("src",s);}o.unobserve(e);}});},'
			. '{rootMargin:"200px"});t.forEach(function(e){o.observe(e);});})();'
			. '</script>';

		return ( false !== stripos( $html, '</body>' ) )
			? (string) preg_replace( '/<\/body>/i', $script . '</body>', $html, 1 )
			: $html . $script;
	}
}
