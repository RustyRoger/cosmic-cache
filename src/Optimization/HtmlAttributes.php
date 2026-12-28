<?php
/**
 * Small, quote-aware HTML attribute parser used by the optimization stages.
 *
 * Deliberately dependency-free: parses an attribute list (the part between
 * the tag name and the closing `>`) while respecting quoted values, so
 * `data-src`, `data-type` or `data-defer` can never be mistaken for the real
 * `src`, `type` or `defer` attribute.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Optimization;

final class HtmlAttributes {

	/**
	 * Parse an attribute list into structured entries.
	 *
	 * @param string $attrs Raw attribute text (without the tag name).
	 * @return array<int,array{name:string,value:?string,start:int,end:int,value_start:?int,value_end:?int,quote:?string}>
	 */
	public static function parse( string $attrs ): array {
		$out = array();
		$len = strlen( $attrs );
		$i   = 0;

		while ( $i < $len ) {
			// Skip whitespace and stray slashes.
			while ( $i < $len && ( ctype_space( $attrs[ $i ] ) || '/' === $attrs[ $i ] ) ) {
				++$i;
			}
			if ( $i >= $len ) {
				break;
			}

			$start = $i;
			while ( $i < $len && ! ctype_space( $attrs[ $i ] ) && '=' !== $attrs[ $i ] && '/' !== $attrs[ $i ] ) {
				++$i;
			}
			$name = strtolower( substr( $attrs, $start, $i - $start ) );
			if ( '' === $name ) {
				++$i;
				continue;
			}

			while ( $i < $len && ctype_space( $attrs[ $i ] ) ) {
				++$i;
			}

			$value       = null;
			$value_start = null;
			$value_end   = null;
			$quote       = null;

			if ( $i < $len && '=' === $attrs[ $i ] ) {
				++$i;
				while ( $i < $len && ctype_space( $attrs[ $i ] ) ) {
					++$i;
				}
				if ( $i < $len && ( '"' === $attrs[ $i ] || "'" === $attrs[ $i ] ) ) {
					$quote = $attrs[ $i ];
					++$i;
					$value_start = $i;
					while ( $i < $len && $attrs[ $i ] !== $quote ) {
						++$i;
					}
					$value_end = $i;
					$value     = substr( $attrs, $value_start, $value_end - $value_start );
					if ( $i < $len ) {
						++$i;
					}
				} else {
					$value_start = $i;
					while ( $i < $len && ! ctype_space( $attrs[ $i ] ) && '/' !== $attrs[ $i ] ) {
						++$i;
					}
					$value_end = $i;
					$value     = substr( $attrs, $value_start, $value_end - $value_start );
				}
			}

			$out[] = array(
				'name'        => $name,
				'value'       => $value,
				'start'       => $start,
				'end'         => $i,
				'value_start' => $value_start,
				'value_end'   => $value_end,
				'quote'       => $quote,
			);
		}

		return $out;
	}

	/**
	 * Does the attribute list contain a named attribute?
	 *
	 * @param array<int,array<string,mixed>> $parsed
	 * @param string                         $name Lowercase attribute name.
	 * @return bool
	 */
	public static function has( array $parsed, string $name ): bool {
		foreach ( $parsed as $attr ) {
			if ( $name === $attr['name'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * First raw value of a named attribute, or null when absent/boolean.
	 *
	 * @param array<int,array<string,mixed>> $parsed
	 * @param string                         $name
	 * @return string|null
	 */
	public static function get( array $parsed, string $name ): ?string {
		foreach ( $parsed as $attr ) {
			if ( $name === $attr['name'] ) {
				return is_string( $attr['value'] ) ? $attr['value'] : null;
			}
		}
		return null;
	}

	/**
	 * Is a named attribute present as a boolean/valued HTML attribute?
	 *
	 * @param array<int,array<string,mixed>> $parsed
	 * @param string                         $name
	 * @return bool
	 */
	public static function boolean( array $parsed, string $name ): bool {
		return self::has( $parsed, $name );
	}
}
