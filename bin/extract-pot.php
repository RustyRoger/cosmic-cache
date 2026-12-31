#!/usr/bin/env php
<?php
/**
 * Build script: extract translatable strings (GNU gettext .pot) for the
 * cosmic-cache text domain.
 *
 * The extractor is dependency-free (no WP-CLI, no gettext PHP extension) and
 * tokenizes PHP instead of using regular expressions, so comments, dynamic
 * strings, concatenated literals, contexts, plurals and PHP escapes are
 * handled correctly (QA-14).
 *
 * Usage:
 *   php bin/extract-pot.php            # regenerate languages/cosmic-cache.pot
 *   php bin/extract-pot.php --check    # fail when the tracked POT is stale
 *
 * @package cosmic-cache
 */

/**
 * Decode a PHP single/double-quoted literal token to its runtime value.
 *
 * @param string $literal Token source, including quotes.
 * @return string
 */
function cosmic_decode_php_string( string $literal ): string {
	$quote = $literal[0] ?? '';
	$inner = substr( $literal, 1, -1 );
	$len   = strlen( $inner );
	$out   = '';

	for ( $i = 0; $i < $len; $i++ ) {
		$ch = $inner[ $i ];
		if ( '\\' !== $ch || $i + 1 >= $len ) {
			$out .= $ch;
			continue;
		}

		$next = $inner[ $i + 1 ];
		if ( "'" === $quote ) {
			if ( '\\' === $next || "'" === $next ) {
				$out .= $next;
				++$i;
				continue;
			}
			$out .= $ch;
			continue;
		}

		// Double-quoted string escapes.
		switch ( $next ) {
			case 'n':
				$out .= "\n";
				++$i;
				break;
			case 'r':
				$out .= "\r";
				++$i;
				break;
			case 't':
				$out .= "\t";
				++$i;
				break;
			case 'v':
				$out .= "\v";
				++$i;
				break;
			case 'e':
				$out .= "\x1b";
				++$i;
				break;
			case 'f':
				$out .= "\f";
				++$i;
				break;
			case '\\':
			case '$':
			case '"':
				$out .= $next;
				++$i;
				break;
			case 'x':
				if ( preg_match( '/^[0-9A-Fa-f]{1,2}/', substr( $inner, $i + 2 ), $m ) ) {
					$out .= chr( (int) hexdec( $m[0] ) );
					$i  += 1 + strlen( $m[0] );
				} else {
					$out .= $ch;
				}
				break;
			case 'u':
				if ( preg_match( '/^\{([0-9A-Fa-f]+)\}/', substr( $inner, $i + 2 ), $m ) ) {
					$code = (int) hexdec( $m[1] );
					if ( $code >= 0 && $code <= 0x10FFFF ) {
						$out .= cosmic_utf8_chr( $code );
					}
					$i += 1 + strlen( $m[0] );
				} else {
					$out .= $ch;
				}
				break;
			default:
				if ( $next >= '0' && $next <= '7' ) {
					preg_match( '/^[0-7]{1,3}/', substr( $inner, $i + 1 ), $m );
					$out .= chr( (int) octdec( $m[0] ) & 0xFF );
					$i   += strlen( $m[0] );
				} else {
					// PHP keeps the backslash for unknown escapes.
					$out .= $ch;
				}
				break;
		}
	}

	return $out;
}

/**
 * Encode a Unicode code point as UTF-8 (no mbstring dependency).
 *
 * @param int $code
 * @return string
 */
function cosmic_utf8_chr( int $code ): string {
	if ( $code < 0x80 ) {
		return chr( $code );
	}
	if ( $code < 0x800 ) {
		return chr( 0xC0 | ( $code >> 6 ) ) . chr( 0x80 | ( $code & 0x3F ) );
	}
	if ( $code < 0x10000 ) {
		return chr( 0xE0 | ( $code >> 12 ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
	}
	return chr( 0xF0 | ( $code >> 18 ) ) . chr( 0x80 | ( ( $code >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $code >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $code & 0x3F ) );
}

/**
 * Split a function call's argument token stream at top-level commas.
 *
 * @param array<int,mixed> $tokens
 * @param int              $open_index Index of the opening parenthesis token.
 * @return array<int,array<int,mixed>>
 */
function cosmic_parse_call_arguments( array $tokens, int $open_index ): array {
	$args    = array();
	$current = array();
	$depth   = 0;
	$count   = count( $tokens );

	for ( $i = $open_index + 1; $i < $count; $i++ ) {
		$token = $tokens[ $i ];
		$text  = is_array( $token ) ? $token[0] : $token;

		if ( '(' === $text || '[' === $text || '{' === $text || T_CURLY_OPEN === $token || T_DOLLAR_OPEN_CURLY_BRACES === $token ) {
			++$depth;
			$current[] = $token;
			continue;
		}
		if ( ')' === $text || ']' === $text || '}' === $text ) {
			if ( 0 === $depth && ')' === $text ) {
				if ( $current || $args ) {
					$args[] = $current;
				}
				break;
			}
			--$depth;
			$current[] = $token;
			continue;
		}
		if ( ',' === $text && 0 === $depth ) {
			$args[]  = $current;
			$current = array();
			continue;
		}
		$current[] = $token;
	}

	return $args;
}

/**
 * Evaluate an argument that consists only of literal strings joined by `.`.
 *
 * @param array<int,mixed> $arg_tokens
 * @return string|null Null when the argument is dynamic/non-literal.
 */
function cosmic_eval_string_argument( array $arg_tokens ): ?string {
	$out         = '';
	$expect_text = true;
	$seen        = false;

	foreach ( $arg_tokens as $token ) {
		if ( is_array( $token ) ) {
			$id = $token[0];
			if ( T_WHITESPACE === $id || T_COMMENT === $id || T_DOC_COMMENT === $id ) {
				continue;
			}
			if ( T_CONSTANT_ENCAPSED_STRING !== $id || ! $expect_text ) {
				return null;
			}
			$out        .= cosmic_decode_php_string( $token[1] );
			$expect_text = false;
			$seen        = true;
			continue;
		}
		if ( T_WHITESPACE === $token ) {
			continue;
		}
		if ( '.' === $token && ! $expect_text ) {
			$expect_text = true;
			continue;
		}
		return null;
	}

	return $seen && ! $expect_text ? $out : null;
}

/**
 * Map an i18n function to its argument positions.
 *
 * @return array<string,array{msgid:int,plural?:int,context?:int,domain:int}>
 */
function cosmic_i18n_specs(): array {
	return array(
		'__'            => array( 'msgid' => 0, 'domain' => 1 ),
		'_e'            => array( 'msgid' => 0, 'domain' => 1 ),
		'esc_html__'    => array( 'msgid' => 0, 'domain' => 1 ),
		'esc_html_e'    => array( 'msgid' => 0, 'domain' => 1 ),
		'esc_attr__'    => array( 'msgid' => 0, 'domain' => 1 ),
		'esc_attr_e'    => array( 'msgid' => 0, 'domain' => 1 ),
		'_x'            => array( 'msgid' => 0, 'context' => 1, 'domain' => 2 ),
		'_ex'           => array( 'msgid' => 0, 'context' => 1, 'domain' => 2 ),
		'esc_html_x'    => array( 'msgid' => 0, 'context' => 1, 'domain' => 2 ),
		'esc_attr_x'    => array( 'msgid' => 0, 'context' => 1, 'domain' => 2 ),
		'_n'            => array( 'msgid' => 0, 'plural' => 1, 'domain' => 3 ),
		'_n_noop'       => array( 'msgid' => 0, 'plural' => 1, 'domain' => 2 ),
		'_nx'           => array( 'msgid' => 0, 'plural' => 1, 'context' => 3, 'domain' => 4 ),
		'_nx_noop'      => array( 'msgid' => 0, 'plural' => 1, 'context' => 2, 'domain' => 3 ),
	);
}

/**
 * Extract i18n entries from a set of PHP files.
 *
 * @param string[] $files Absolute paths.
 * @param string   $root  Project root, used for POT references.
 * @return array<int,array<string,mixed>> Sorted entries with references.
 */
function cosmic_extract_entries( array $files, string $root ): array {
	$specs   = cosmic_i18n_specs();
	$entries = array();
	$root    = rtrim( str_replace( '\\', '/', $root ), '/' );

	sort( $files, SORT_STRING );
	foreach ( $files as $file ) {
		$code = @file_get_contents( $file );
		if ( false === $code ) {
			continue;
		}
		$tokens = token_get_all( $code );
		$count  = count( $tokens );
		$rel    = str_replace( '\\', '/', (string) $file );
		if ( 0 === strpos( $rel, $root . '/' ) ) {
			$rel = substr( $rel, strlen( $root ) + 1 );
		}

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( ! is_array( $token ) ) {
				continue;
			}
			if ( T_STRING !== $token[0] && T_NAME_FULLY_QUALIFIED !== $token[0] ) {
				continue;
			}

			$name = strtolower( ltrim( $token[1], '\\' ) );
			if ( ! isset( $specs[ $name ] ) || false !== strpos( $name, '\\' ) ) {
				continue;
			}

			// Must be a direct function call, not a method/static call or declaration.
			$prev = $i - 1;
			while ( $prev >= 0 && is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				--$prev;
			}
			if ( $prev >= 0 ) {
				$pt = $tokens[ $prev ];
				$ptxt = is_array( $pt ) ? $pt[0] : $pt;
				$psrc = is_array( $pt ) ? $pt[1] : $pt;
				if ( in_array( $ptxt, array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) {
					continue;
				}
				if ( T_STRING === $ptxt && 'function' === strtolower( (string) $psrc ) ) {
					continue;
				}
			}

			$next = $i + 1;
			while ( $next < $count && is_array( $tokens[ $next ] ) && in_array( $tokens[ $next ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				++$next;
			}
			if ( $next >= $count || '(' !== $tokens[ $next ] ) {
				continue;
			}

			$args = cosmic_parse_call_arguments( $tokens, $next );
			$spec = $specs[ $name ];
			if ( ! isset( $args[ $spec['domain'] ] ) || ! isset( $args[ $spec['msgid'] ] ) ) {
				continue;
			}
			$domain = cosmic_eval_string_argument( $args[ $spec['domain'] ] );
			if ( 'cosmic-cache' !== $domain ) {
				continue;
			}
			$msgid = cosmic_eval_string_argument( $args[ $spec['msgid'] ] );
			if ( null === $msgid || '' === $msgid ) {
				continue;
			}
			$plural = null;
			if ( isset( $spec['plural'] ) ) {
				if ( ! isset( $args[ $spec['plural'] ] ) ) {
					continue;
				}
				$plural = cosmic_eval_string_argument( $args[ $spec['plural'] ] );
				if ( null === $plural ) {
					continue;
				}
			}
			$context = null;
			if ( isset( $spec['context'] ) ) {
				if ( ! isset( $args[ $spec['context'] ] ) ) {
					continue;
				}
				$context = cosmic_eval_string_argument( $args[ $spec['context'] ] );
				if ( null === $context ) {
					continue;
				}
			}

			$key = implode( "\0", array( (string) $context, $msgid, (string) $plural ) );
			if ( ! isset( $entries[ $key ] ) ) {
				$entries[ $key ] = array(
					'context'    => $context,
					'msgid'      => $msgid,
					'plural'     => $plural,
					'references' => array(),
				);
			}
			$line = is_array( $token ) && isset( $token[2] ) ? (int) $token[2] : 0;
			$ref  = $rel . ( $line > 0 ? ':' . $line : '' );
			if ( ! in_array( $ref, $entries[ $key ]['references'], true ) ) {
				$entries[ $key ]['references'][] = $ref;
			}
		}
	}

	$entries = array_values( $entries );
	usort(
		$entries,
		static function ( array $a, array $b ): int {
			$ka = array( (string) $a['context'], $a['msgid'], (string) $a['plural'] );
			$kb = array( (string) $b['context'], $b['msgid'], (string) $b['plural'] );
			return $ka <=> $kb;
		}
	);

	return $entries;
}

/**
 * Escape a string for a gettext PO/POT quoted field.
 *
 * @param string $text
 * @return string
 */
function cosmic_pot_escape( string $text ): string {
	return str_replace(
		array( '\\', '"', "\n", "\r", "\t" ),
		array( '\\\\', '\\"', '\\n', '\\r', '\\t' ),
		$text
	);
}

/**
 * Render a POT document.
 *
 * @param array<int,array<string,mixed>> $entries
 * @param string                         $version
 * @param string                         $creation_date
 * @return string
 */
function cosmic_build_pot( array $entries, string $version, string $creation_date ): string {
	$pot = "msgid \"\"\nmsgstr \"\"\n"
		. '"Project-Id-Version: Cosmic Cache ' . cosmic_pot_escape( $version ) . "\\n\"\n"
		. '"POT-Creation-Date: ' . cosmic_pot_escape( $creation_date ) . "\\n\"\n"
		. "\"MIME-Version: 1.0\\n\"\n"
		. "\"Content-Type: text/plain; charset=UTF-8\\n\"\n"
		. "\"Content-Transfer-Encoding: 8bit\\n\"\n"
		. "\"Language-Team: none\\n\"\n"
		. "\"X-Generator: cosmic-cache build.sh\\n\"\n"
		. "\"X-Domain: cosmic-cache\\n\"\n\n";

	foreach ( $entries as $entry ) {
		if ( ! empty( $entry['references'] ) ) {
			$pot .= '#: ' . implode( ' ', array_map( 'strval', (array) $entry['references'] ) ) . "\n";
		}
		if ( null !== $entry['context'] ) {
			$pot .= 'msgctxt "' . cosmic_pot_escape( (string) $entry['context'] ) . "\"\n";
		}
		$pot .= 'msgid "' . cosmic_pot_escape( (string) $entry['msgid'] ) . "\"\n";
		if ( null !== $entry['plural'] ) {
			$pot .= 'msgid_plural "' . cosmic_pot_escape( (string) $entry['plural'] ) . "\"\n";
			$pot .= "msgstr[0] \"\"\nmsgstr[1] \"\"\n\n";
		} else {
			$pot .= "msgstr \"\"\n\n";
		}
	}

	return $pot;
}

/**
 * Walk a directory for PHP files.
 *
 * @param string $dir
 * @return string[]
 */
function cosmic_php_files( string $dir ): array {
	$out = array();
	if ( ! is_dir( $dir ) ) {
		return $out;
	}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS )
	);
	foreach ( $it as $file ) {
		if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
			$out[] = $file->getPathname();
		}
	}
	return $out;
}

/**
 * Read the plugin version from the bootstrap constant/header.
 *
 * @param string $root
 * @return string
 */
function cosmic_plugin_version( string $root ): string {
	$main = @file_get_contents( $root . '/cosmic-cache.php' );
	if ( is_string( $main ) ) {
		if ( preg_match( '/define\s*\(\s*[\'"]COSMIC_CACHE_VERSION[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)/', $main, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '/^\s*\*\s*Version:\s*([^\s]+)/mi', $main, $m ) ) {
			return $m[1];
		}
	}
	return '0.0.0';
}

/**
 * Normalize the volatile POT-Creation-Date header for --check comparisons.
 *
 * @param string $pot
 * @return string
 */
function cosmic_normalize_pot_date( string $pot ): string {
	return (string) preg_replace( '/^"POT-Creation-Date:.*\n/m', '"POT-Creation-Date: NORMALIZED\\n"' . "\n", $pot, 1 );
}

/**
 * CLI entry point.
 *
 * @param array<int,string> $argv
 * @return int Exit code.
 */
function cosmic_pot_main( array $argv ): int {
	$root   = dirname( __DIR__ );
	$files  = array_merge(
		cosmic_php_files( $root . '/src' ),
		cosmic_php_files( $root . '/views' ),
		array( $root . '/cosmic-cache.php', $root . '/uninstall.php' )
	);
	$files  = array_values( array_unique( $files ) );
	$msgs   = cosmic_extract_entries( $files, $root );
	$epoch  = getenv( 'SOURCE_DATE_EPOCH' );
	$date   = ( false !== $epoch && is_numeric( $epoch ) ) ? gmdate( 'Y-m-d H:iO', (int) $epoch ) : gmdate( 'Y-m-d H:iO' );
	$pot    = cosmic_build_pot( $msgs, cosmic_plugin_version( $root ), $date );
	$target = $root . '/languages/cosmic-cache.pot';
	$check  = in_array( '--check', $argv, true );

	if ( $check ) {
		$existing = @file_get_contents( $target );
		if ( ! is_string( $existing ) ) {
			fwrite( STDERR, "POT check failed: missing $target\n" );
			return 1;
		}
		if ( cosmic_normalize_pot_date( $existing ) !== cosmic_normalize_pot_date( $pot ) ) {
			fwrite( STDERR, "POT check failed: languages/cosmic-cache.pot is stale. Run php bin/extract-pot.php.\n" );
			return 1;
		}
		echo 'POT OK: ' . count( $msgs ) . " strings\n";
		return 0;
	}

	@mkdir( $root . '/languages', 0755, true );
	if ( false === @file_put_contents( $target, $pot ) ) {
		fwrite( STDERR, "POT write failed: $target\n" );
		return 1;
	}
	echo 'POT: ' . count( $msgs ) . " strings -> languages/cosmic-cache.pot\n";
	return 0;
}

if ( PHP_SAPI === 'cli' && isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( (string) $_SERVER['SCRIPT_FILENAME'] ) === realpath( __FILE__ ) ) {
	exit( cosmic_pot_main( $argv ) );
}
