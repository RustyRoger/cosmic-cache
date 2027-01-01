<?php
/**
 * CssParser + CriticalGenerator unit tests.
 *
 * The generator is exercised with injected HTML/CSS fetchers (no network):
 * production passes null and uses loopback HTTP + disk.
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests;

use CosmicCache\Config;
use CosmicCache\Optimization\CriticalCSS;
use CosmicCache\Optimization\CriticalGenerator;
use CosmicCache\Optimization\CssParser;
use PHPUnit\Framework\TestCase;

class CriticalGeneratorTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cosmic_test_options'] = array();
		if ( function_exists( 'GLOBALS_filters_clear' ) ) {
			GLOBALS_filters_clear();
		}
	}

	private function html(): string {
		$fillers = str_repeat( '<p class="filler">x</p>', 400 );
		return '<!DOCTYPE html><html><head>'
			. '<link rel="stylesheet" href="https://example.com/wp-content/themes/t/style.css">'
			. '<link rel="stylesheet" href="https://fonts.example.com/css/fonts.css">'
			. '<link rel="stylesheet" href="https://example.com/wp-content/themes/t/print.css" media="print">'
			. '</head><body>'
			. '<header class="site-header"><nav id="main-nav"><a href="/">Home</a></nav></header>'
			. '<main><section class="hero"><h1>Title</h1><p class="lead">hi</p></section></main>'
			. $fillers
			. '<footer><p class="colophon">bye</p></footer>'
			. '</body></html>';
	}

	private function css(): string {
		return "/* theme */\n"
			. "body{margin:0}\n"
			. ".site-header{background:#fff}\n"
			. "#main-nav a{color:blue}\n"
			. ".hero h1{font-size:2em}\n"
			. ".lead{color:#333}\n"
			. ".colophon{color:#999}\n"
			. "a:hover{color:red}\n"
			. "@media screen and (min-width:800px){.hero{padding:2em}}\n"
			. "@media print{.hero{color:#000}}\n"
			. "@font-face{font-family:'Brand';src:url(brand.woff2)}\n"
			. "h1{font-family:'Brand',sans-serif}\n"
			. "@keyframes fade{from{opacity:0}to{opacity:1}}\n"
			. ".hero{animation:fade 1s}\n";
	}

	private function settings(): array {
		return array(
			'critical_css_exclude' => array(),
			'exclude_css'          => array(),
		);
	}

	// --- CssParser ---

	public function test_parser_rules_media_and_at_rules(): void {
		$parsed = CssParser::parse( $this->css() );

		$this->assertSame( 0, $parsed['imports'] );
		$this->assertCount( 0, array_filter( $parsed['rules'], static function ( $r ) {
			return '' !== $r['media'] && false === strpos( $r['media'], 'screen' ) && false === strpos( $r['media'], 'print' );
		} ) );

		$medias = array_unique( array_column( $parsed['rules'], 'media' ) );
		$this->assertContains( '', $medias );
		$this->assertContains( 'screen and (min-width:800px)', $medias );
		$this->assertContains( 'print', $medias );

		$this->assertSame( 'brand', $parsed['font_faces'][0]['name'] );
		$this->assertSame( 'fade', $parsed['keyframes'][0]['name'] );
	}

	public function test_parser_imports_and_stray_brace(): void {
		$parsed = CssParser::parse( "@import url(a.css);\n}\n.lead{color:#333}\n" );
		$this->assertSame( 1, $parsed['imports'] );
		$this->assertCount( 1, $parsed['rules'] );
		$this->assertSame( array( '.lead' ), $parsed['rules'][0]['selectors'] );
	}

	public function test_parser_comma_in_functional_pseudo(): void {
		$parsed = CssParser::parse( ":not(.a, .b){color:red}\n" );
		$this->assertCount( 1, $parsed['rules'] );
		$this->assertSame( array( ':not(.a, .b)' ), $parsed['rules'][0]['selectors'] );
	}

	public function test_parser_preserves_modern_at_rule_wrappers_and_reports_unknown(): void {
		$parsed = CssParser::parse(
			"@layer base{.a{color:red}} "
			. "@container (min-width:600px){.b{color:blue}} "
			. "@supports (display:grid){.c{display:grid}} "
			. "@scope (.card){.d{color:green}} "
			. "@unknown thing{.x{color:black}}"
		);

		$this->assertCount( 4, $parsed['rules'] );
		$this->assertSame( array( '@layer base' ), $parsed['rules'][0]['wrappers'] );
		$this->assertSame( array( '@container (min-width:600px)' ), $parsed['rules'][1]['wrappers'] );
		$this->assertSame( array( '@supports (display:grid)' ), $parsed['rules'][2]['wrappers'] );
		$this->assertSame( array( '@scope (.card)' ), $parsed['rules'][3]['wrappers'] );
		$this->assertSame( array( '@unknown thing' ), $parsed['unsupported'] );
	}

	public function test_generator_preserves_cascade_order_and_condition_wrappers(): void {
		$css = '.hero{color:red}'
			. '@media (min-width:600px){.hero{color:blue}}'
			. '.hero{color:green}'
			. '@supports (display:grid){.hero{display:grid}}'
			. '@layer base{.hero{margin:0}}';
		$gen    = new CriticalGenerator();
		$result = $gen->run(
			array( 'https://example.com/' ),
			$this->settings(),
			function () {
				return '<html><head><link rel="stylesheet" href="https://example.com/wp-content/themes/t/style.css"></head><body><section class="hero"><h1>Title</h1></section></body></html>';
			},
			function () use ( $css ) {
				return $css;
			}
		);

		$this->assertArrayNotHasKey( 'error', $result );
		$out = $result['css'];
		$red = strpos( $out, '.hero{color:red}' );
		$blue = strpos( $out, '@media (min-width:600px){.hero{color:blue}}' );
		$green = strpos( $out, '.hero{color:green}' );
		$supports = strpos( $out, '@supports (display:grid){.hero{display:grid}}' );
		$layer = strpos( $out, '@layer base{.hero{margin:0}}' );

		$this->assertNotFalse( $red );
		$this->assertNotFalse( $blue );
		$this->assertNotFalse( $green );
		$this->assertNotFalse( $supports );
		$this->assertNotFalse( $layer );
		$this->assertLessThan( $blue, $red );
		$this->assertLessThan( $green, $blue );
		$this->assertLessThan( $supports, $green );
		$this->assertLessThan( $layer, $supports );
	}

	public function test_generator_matches_html_body_and_multiple_compound_classes(): void {
		$css = 'html.js{color:red} body.home{color:blue} .btn.primary{color:green} .btn.missing{color:black}';
		$gen = new CriticalGenerator();
		$result = $gen->run(
			array( 'https://example.com/' ),
			$this->settings(),
			function () {
				return '<html class="js"><head><link rel="stylesheet" href="https://example.com/wp-content/themes/t/style.css"></head><body class="home"><header><button class="btn primary">Go</button></header></body></html>';
			},
			function () use ( $css ) {
				return $css;
			}
		);

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertStringContainsString( 'html.js{color:red}', $result['css'] );
		$this->assertStringContainsString( 'body.home{color:blue}', $result['css'] );
		$this->assertStringContainsString( '.btn.primary{color:green}', $result['css'] );
		$this->assertStringNotContainsString( '.btn.missing', $result['css'] );
	}

	// --- CriticalGenerator ---

	public function test_run_keeps_fold_and_drops_below_and_print(): void {
		$gen = new CriticalGenerator();
		$result = $gen->run(
			array( 'https://example.com/' ),
			$this->settings(),
			function () {
				return $this->html();
			},
			function () {
				return $this->css();
			}
		);

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertStringContainsString( 'body{margin:0}', $result['css'] );
		$this->assertStringContainsString( '.site-header{background:#fff}', $result['css'] );
		$this->assertStringContainsString( '.lead{color:#333}', $result['css'] );
		$this->assertStringContainsString( 'a:hover', $result['css'] );
		$this->assertStringContainsString( '@media screen and (min-width:800px)', $result['css'] );
		$this->assertStringContainsString( "@font-face{font-family:'Brand'", $result['css'] );
		$this->assertStringContainsString( '@keyframes fade', $result['css'] );

		// Below-the-fold-only + print-only rules are dropped.
		$this->assertStringNotContainsString( '.colophon', $result['css'] );
		$this->assertStringNotContainsString( '@media print', $result['css'] );

		$this->assertGreaterThan( 0, $result['kept'] );
		$this->assertGreaterThanOrEqual( 2, $result['dropped'] );
		$this->assertSame( array( 'https://example.com/' ), $result['urls'] );
		$this->assertFalse( $result['over_cap'] );

		// Remote stylesheet produces a warning, not a failure.
		$this->assertNotEmpty( $result['warnings'] );
	}

	public function test_run_empty_urls_errors(): void {
		$gen = new CriticalGenerator();
		$result = $gen->run( array(), $this->settings() );
		$this->assertArrayHasKey( 'error', $result );
	}

	public function test_run_unfetchable_page_errors(): void {
		$gen = new CriticalGenerator();
		$result = $gen->run(
			array( 'https://example.com/' ),
			$this->settings(),
			function () {
				return null;
			}
		);
		$this->assertArrayHasKey( 'error', $result );
	}

	public function test_run_truncates_urls_with_warning(): void {
		$gen = new CriticalGenerator();
		$urls = array();
		for ( $i = 1; $i <= 6; $i++ ) {
			$urls[] = 'https://example.com/page-' . $i . '/';
		}
		$result = $gen->run(
			$urls,
			$this->settings(),
			function () {
				return $this->html();
			},
			function () {
				return $this->css();
			}
		);

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertCount( CriticalGenerator::MAX_URLS, $result['urls'] );
		$this->assertNotEmpty( $result['warnings'] );
	}

	public function test_run_provider_filter_overrides(): void {
		add_filter(
			'cosmic_cache_critical_provider',
			static function () {
				return array( 'css' => 'a{color:red}' );
			}
		);

		$gen = new CriticalGenerator();
		$result = $gen->run( array( 'https://example.com/' ), $this->settings() );

		$this->assertSame( 'a{color:red}', $result['css'] );
		$this->assertArrayNotHasKey( 'error', $result );
	}

	public function test_url_allowed_rejects_cross_origin_schemes_and_userinfo(): void {
		$method = new \ReflectionMethod( CriticalGenerator::class, 'url_allowed' );
		$method->setAccessible( true );
		$gen = new CriticalGenerator();

		$this->assertTrue( $method->invoke( $gen, 'https://example.com/' ) );
		$this->assertTrue( $method->invoke( $gen, 'http://example.com/page/' ) );
		$this->assertFalse( $method->invoke( $gen, 'http://169.254.169.254/latest/meta-data/' ) );
		$this->assertFalse( $method->invoke( $gen, 'http://127.0.0.1:6379/' ) );
		$this->assertFalse( $method->invoke( $gen, 'https://evil.example.com/page/' ) );
		$this->assertFalse( $method->invoke( $gen, 'https://user@example.com/page/' ) );
		$this->assertFalse( $method->invoke( $gen, 'ftp://example.com/x' ) );
	}

	public function test_run_skips_disallowed_urls_without_calling_fetcher(): void {
		$called = false;
		$gen    = new CriticalGenerator();
		$result = $gen->run(
			array( 'http://127.0.0.1:6379/' ),
			$this->settings(),
			function () use ( &$called ) {
				$called = true;
				return '<html><body><p>x</p></body></html>';
			}
		);

		$this->assertFalse( $called );
		$this->assertArrayHasKey( 'error', $result );
	}

	/**
	 * @runInSeparateProcess
	 */
	public function test_cached_html_fallback_is_skipped_when_variants_enabled(): void {
		$root = WP_CONTENT_DIR . '/cache/cosmic/https/example.com';
		@mkdir( $root, 0777, true );
		$file = $root . '/' . sha1( 'https://example.com/' ) . '.html';
		file_put_contents( $file, '<html><body><p>cached</p></body></html>' );

		$method = new \ReflectionMethod( CriticalGenerator::class, 'cached_html' );
		$method->setAccessible( true );
		$gen = new CriticalGenerator();

		$GLOBALS['cosmic_test_options'] = array();
		$this->assertStringContainsString( 'cached', (string) $method->invoke( $gen, 'https://example.com/' ) );

		$GLOBALS['cosmic_test_options'][ \CosmicCache\Config::OPTION_KEY ] = array( 'cache_mobile' => true );
		$this->assertNull( $method->invoke( $gen, 'https://example.com/' ) );

		@unlink( $file );
	}

	// --- Draft / apply / revert ---

	public function test_draft_apply_revert_roundtrip(): void {
		CriticalCSS::saveDraft( array(
			'css'     => 'body{color:#333}',
			'kept'    => 3,
			'dropped' => 1,
		) );
		$draft = CriticalCSS::draft();
		$this->assertSame( 'body{color:#333}', $draft['css'] );

		$this->assertTrue( CriticalCSS::applyDraft( Config::defaults() ) );
		$this->assertSame( array(), CriticalCSS::draft() );

		$stored = get_option( Config::OPTION_KEY );
		$this->assertSame( 'body{color:#333}', $stored['critical_css'] );
		$this->assertFalse( CriticalCSS::isStale() );

		$this->assertTrue( CriticalCSS::canRevert() );
		$this->assertTrue( CriticalCSS::revert() );
		$stored = get_option( Config::OPTION_KEY );
		$this->assertSame( '', $stored['critical_css'] );

		// Revert consumes the backup: canRevert() is false and a second revert
		// cannot silently repeat.
		$this->assertFalse( CriticalCSS::canRevert() );
		$this->assertFalse( get_option( CriticalCSS::PREV_OPTION, null ) !== null );
		$this->assertFalse( CriticalCSS::revert() );
	}

	/**
	 * @runInSeparateProcess
	 */
	public function test_failed_apply_keeps_existing_backup_and_current_snippet(): void {
		$base    = sys_get_temp_dir() . '/cosmic-critical-' . bin2hex( random_bytes( 4 ) );
		$blocked = $base . '/blocked';
		mkdir( $base, 0755, true );
		file_put_contents( $blocked, 'not a directory' );
		define( 'COSMIC_CACHE_DIR', $blocked );

		$current = array( 'critical_css' => 'body{color:#111}' );
		$GLOBALS['cosmic_test_options'] = array(
			Config::OPTION_KEY               => $current,
			CriticalCSS::DRAFT_OPTION        => array( 'css' => 'body{color:#222}', 'kept' => 1 ),
			CriticalCSS::PREV_OPTION         => 'body{color:#000}',
			CriticalCSS::STALE_OPTION        => 1700000000,
		);

		try {
			$this->assertFalse( CriticalCSS::applyDraft( Config::defaults() ) );
			$this->assertSame( 'body{color:#111}', get_option( Config::OPTION_KEY )['critical_css'] );
			$this->assertSame( 'body{color:#000}', get_option( CriticalCSS::PREV_OPTION ) );
			$this->assertSame( 'body{color:#222}', CriticalCSS::draft()['css'] );
			$this->assertTrue( CriticalCSS::isStale() );
		} finally {
			@unlink( $blocked );
			@rmdir( $base );
		}
	}

	public function test_apply_empty_draft_fails(): void {
		CriticalCSS::discardDraft();
		$this->assertFalse( CriticalCSS::applyDraft( Config::defaults() ) );
		$this->assertFalse( CriticalCSS::revert() );
		$this->assertFalse( CriticalCSS::canRevert() );
	}
}
