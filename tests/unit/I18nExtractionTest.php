<?php
/**
 * POT extraction regression tests (QA-14).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests {

	use PHPUnit\Framework\TestCase;

	require_once dirname( __DIR__, 2 ) . '/bin/extract-pot.php';

	class I18nExtractionTest extends TestCase {

		/**
		 * @return array{0:string,1:array<int,array<string,mixed>>}
		 */
		private function fixture_entries(): array {
			$root = sys_get_temp_dir() . '/cosmic-pot-' . bin2hex( random_bytes( 4 ) );
			mkdir( $root . '/src', 0755, true );
			$file = $root . '/src/sample.php';
			$code = <<<'SRC'
<?php
__( 'Plain text', 'cosmic-cache' );
_e( 'Escaped \'single\' and \\ backslash', 'cosmic-cache' );
esc_html_e( "Double \"quote\"\nnewline", 'cosmic-cache' );
_x( 'Post', 'verb', 'cosmic-cache' );
_n( '%d item', '%d items', 2, 'cosmic-cache' );
_nx( '%d file', '%d files', 2, 'file type', 'cosmic-cache' );
_n_noop( 'One apple', 'Many apples', 'cosmic-cache' );
__( 'Con' . 'catenated', 'cosmic-cache' );
// __( 'comment ignored', 'cosmic-cache' );
__( $dynamic, 'cosmic-cache' );
__( 'wrong domain', 'other' );
$obj->__( 'method call', 'cosmic-cache' );
\esc_attr__( 'Fully qualified', 'cosmic-cache' );
SRC;
			file_put_contents( $file, $code );

			$entries = \cosmic_extract_entries( array( $file ), $root );
			@unlink( $file );
			@rmdir( $root . '/src' );
			@rmdir( $root );
			return array( $root, $entries );
		}

		/**
		 * @param array<int,array<string,mixed>> $entries
		 * @return array<string,array<string,mixed>>
		 */
		private function by_msgid( array $entries ): array {
			$out = array();
			foreach ( $entries as $entry ) {
				$key         = $entry['context'] . '|' . $entry['msgid'];
				$out[ $key ] = $entry;
			}
			return $out;
		}

		public function test_extracts_literals_escapes_contexts_and_plurals(): void {
			list( , $entries ) = $this->fixture_entries();
			$by                 = $this->by_msgid( $entries );

			$this->assertCount( 9, $entries );
			$this->assertArrayHasKey( '|Plain text', $by );
			$this->assertSame( "Escaped 'single' and \\ backslash", $by['|Escaped \'single\' and \\ backslash']['msgid'] );
			$this->assertArrayHasKey( "|Double \"quote\"\nnewline", $by );
			$this->assertSame( 'verb', $by['verb|Post']['context'] );
			$this->assertSame( '%d items', $by['|%d item']['plural'] );
			$this->assertSame( 'file type', $by['file type|%d file']['context'] );
			$this->assertSame( '%d files', $by['file type|%d file']['plural'] );
			$this->assertSame( 'Many apples', $by['|One apple']['plural'] );
			$this->assertArrayHasKey( '|Concatenated', $by );
			$this->assertArrayHasKey( '|Fully qualified', $by );
			$this->assertArrayNotHasKey( '|comment ignored', $by );
			$this->assertArrayNotHasKey( '|wrong domain', $by );
			$this->assertArrayNotHasKey( '|method call', $by );
			$this->assertStringContainsString( 'src/sample.php:2', $by['|Plain text']['references'][0] );
		}

		public function test_builds_escaped_pot_with_plural_and_context_forms(): void {
			list( , $entries ) = $this->fixture_entries();
			$pot                = \cosmic_build_pot( $entries, '9.9.9', '2026-01-01 00:00+0000' );

			$this->assertStringContainsString( '"Project-Id-Version: Cosmic Cache 9.9.9\\n"', $pot );
			$this->assertStringContainsString( 'msgctxt "verb"', $pot );
			$this->assertStringContainsString( 'msgid_plural "%d items"', $pot );
			$this->assertStringContainsString( "msgstr[0] \"\"\nmsgstr[1] \"\"", $pot );
			$this->assertStringContainsString( 'msgid "Double \\"quote\\"\\nnewline"', $pot );
			$this->assertStringContainsString( 'msgid "Escaped \'single\' and \\\\ backslash"', $pot );
		}
	}
}
