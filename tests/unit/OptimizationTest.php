<?php
/**
 * Minify + Cleanup + DeferJS + LazyLoad unit tests.
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests;

use CosmicCache\Optimization\Cleanup;
use CosmicCache\Optimization\Combine;
use CosmicCache\Optimization\CriticalCSS;
use CosmicCache\Optimization\DeferJS;
use CosmicCache\Optimization\LazyLoad;
use CosmicCache\Optimization\Minify;
use PHPUnit\Framework\TestCase;

class OptimizationTest extends TestCase {

	private function settings( array $overrides = array() ): array {
		return array_merge(
			array(
				'minify_html'         => false,
				'remove_emoji'         => false,
				'dns_prefetch'         => array(),
				'remove_query_strings' => false,
				'defer_js'             => false,
				'defer_exclude'        => array(),
				'critical_css_enabled' => false,
				'critical_css'         => '',
				'critical_css_exclude' => array(),
				'lazyload'             => false,
				'lazyload_iframes'     => false,
			),
			$overrides
		);
	}

	private function minify_settings(): array {
		return $this->settings( array( 'minify_html' => true ) );
	}

	// --- Minify ---

	public function test_minify_is_off_by_default(): void {
		$html = "<!-- c --><p>Contact <a href=\"/x\">us</a> today.</p>";
		$min  = ( new Minify() )->process( $html, $this->settings() );
		$this->assertSame( $html, $min );
	}

	public function test_minify_preserves_pre_and_textarea(): void {
		$html  = "<p>   a   </p>\n<pre>  keep   me   </pre>\n<textarea> line\n  break </textarea>\n<p>  b </p>";
		$min   = ( new Minify() )->process( $html, $this->minify_settings() );

		$this->assertStringContainsString( '<pre>  keep   me   </pre>', $min );
		$this->assertStringContainsString( '<textarea> line', $min );
		// Text-node whitespace is preserved verbatim (OP-5).
		$this->assertStringContainsString( '<p>   a   </p>', $min );
		$this->assertStringContainsString( '<p>  b </p>', $min );
	}

	public function test_minify_never_merges_visible_words(): void {
		$html = "<p>Contact <a href=\"/x\">us</a> today. Total: 5.</p>";
		$min  = ( new Minify() )->process( $html, $this->minify_settings() );
		$this->assertStringContainsString( 'Contact <a href="/x">us</a> today. Total: 5.</p>', $min );
		$this->assertStringNotContainsString( 'Contact<a', $min );
		$this->assertStringNotContainsString( 'us</a>today', $min );
	}

	public function test_minify_keeps_inline_separation_between_tags(): void {
		$html = '<p><a href="/a">foo</a> <a href="/b">bar</a></p>'
			. "<div>\n  <span>x</span>\n  <span>y</span>\n</div>";
		$min  = ( new Minify() )->process( $html, $this->minify_settings() );

		$this->assertStringContainsString( '<a href="/a">foo</a> <a href="/b">bar</a>', $min );
		$this->assertStringNotContainsString( '</a><a', $min );
		$this->assertStringContainsString( '<span>x</span> <span>y</span>', $min );
	}

	public function test_minify_preserves_attribute_and_preformatted_text_whitespace(): void {
		$html = '<div title="a  b" style="white-space:pre">a   b</div>'
			. '<p data-x="1   2">keep&nbsp;  me</p>';
		$min  = ( new Minify() )->process( $html, $this->minify_settings() );

		$this->assertSame( $html, $min );
	}

	public function test_minify_leaves_style_and_script_verbatim(): void {
		// OP-1/OP-6: CSS/JS minification is removed; legacy setting keys must
		// not risk corrupting valid styles or scripts.
		$html = '<style>.parent :hover{color:red/*! license */}</style>'
			. '<script>// don\'t do this' . "\n" . 'var r = /[/*]/; var x = 1; /* c */</script>';
		$min  = ( new Minify() )->process(
			$html,
			$this->settings( array( 'minify_html' => true, 'minify_css' => true, 'minify_js' => true ) )
		);

		$this->assertStringContainsString( '.parent :hover{color:red/*! license */}', $min );
		$this->assertStringContainsString( '// don\'t do this', $min );
		$this->assertStringContainsString( '/[/*]/', $min );
	}

	public function test_minify_preserves_meaningful_comments(): void {
		$html = "<!--#include virtual=\"/ad.html\" -->"
			. "<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->"
			. "<!--more--><!--nextpage-->"
			. "<!-- plain --><p>hi</p>";
		$min  = ( new Minify() )->process( $html, $this->minify_settings() );

		$this->assertStringContainsString( '<!--#include virtual="/ad.html" -->', $min );
		$this->assertStringContainsString( '<!-- wp:paragraph -->', $min );
		$this->assertStringContainsString( '<!-- /wp:paragraph -->', $min );
		$this->assertStringContainsString( '<!--more-->', $min );
		$this->assertStringContainsString( '<!--nextpage-->', $min );
		$this->assertStringNotContainsString( 'plain', $min );
	}

	public function test_minify_strips_html_comments_when_enabled(): void {
		$html = "<!-- regular --><p>hi</p><!-- another -->";
		$min  = ( new Minify() )->process( $html, $this->minify_settings() );
		$this->assertStringNotContainsString( 'regular', $min );
		$this->assertStringContainsString( '<p>hi</p>', $min );
	}

	public function test_minify_preserves_ie_conditionals(): void {
		$html = "<!--[if IE]><p>IE</p><![endif]--><p>ok</p>";
		$min  = ( new Minify() )->process( $html, $this->minify_settings() );
		$this->assertStringContainsString( '<!--[if IE]><p>IE</p><![endif]-->', $min );
	}

	// --- Cleanup ---

	public function test_cleanup_removes_emoji(): void {
		$html = '<script src="http://example.com/wp-includes/js/wp-emoji-release.min.js?ver=1.0"></script>'
			. '<link rel="stylesheet" id="wp-emoji-styles-css" href="http://example.com/wp-includes/css/emoji.css?ver=1.0">'
			. '<style id="wp-emoji-styles">img.emoji{}</style><p>ok</p>';

		$out = ( new Cleanup() )->process( $html, $this->settings( array( 'remove_emoji' => true ) ) );
		$this->assertStringNotContainsString( 'wp-emoji', $out );
		$this->assertStringContainsString( '<p>ok</p>', $out );
	}

	public function test_cleanup_injects_dns_prefetch(): void {
		$html = '<html><head><title>t</title></head><body>x</body></html>';
		$out  = ( new Cleanup() )->process( $html, $this->settings( array( 'dns_prefetch' => array( 'https://cdn.example.com' ) ) ) );
		$this->assertStringContainsString( '<link rel="dns-prefetch" href="https://cdn.example.com">', $out );
		$this->assertStringContainsString( '<link rel="preconnect" href="https://cdn.example.com">', $out );
	}

	public function test_cleanup_strips_query_strings(): void {
		$html = '<script src="http://example.com/theme.js?ver=5.2.1"></script>';
		$out  = ( new Cleanup() )->process( $html, $this->settings( array( 'remove_query_strings' => true ) ) );
		$this->assertStringContainsString( 'theme.js"', $out );
		$this->assertStringNotContainsString( 'ver=', $out );
	}

	public function test_cleanup_query_strings_keep_trailing_params_and_single_quotes(): void {
		$html = '<link rel="stylesheet" href="https://example.com/a.css?ver=1.2&x=2">'
			. "<script src='https://example.com/b.js?x=1&ver=9&y=2'></script>"
			. '<script src="https://example.com/c.js?ver=1"></script>'
			. '<script src="https://example.com/d.js?x=5"></script>';
		$out  = ( new Cleanup() )->process( $html, $this->settings( array( 'remove_query_strings' => true ) ) );

		// Trailing params survive a leading ?ver=; the separator is restored.
		$this->assertStringContainsString( 'https://example.com/a.css?x=2"', $out );
		// Single-quoted values work; params around the ver= stay intact.
		$this->assertStringContainsString( "'https://example.com/b.js?x=1&y=2'", $out );
		// Last param removed entirely.
		$this->assertStringContainsString( 'https://example.com/c.js"></script>', $out );
		// No ver → untouched.
		$this->assertStringContainsString( 'https://example.com/d.js?x=5"', $out );
		$this->assertStringNotContainsString( 'ver=', $out );
	}

	public function test_cleanup_query_strings_preserve_html_entities_and_page_links(): void {
		$html = '<link rel="stylesheet" href="https://example.com/a.css?ver=1&amp;foo=2">'
			. '<link rel="stylesheet" href="https://example.com/b.css?ver=1&#038;bar=3">'
			. '<link rel="canonical" href="https://example.com/page/?ver=2">'
			. '<link rel="alternate" href="https://example.com/feed/?ver=3">'
			. '<script src="https://cdn.other.test/x.js?ver=4"></script>';
		$out  = ( new Cleanup() )->process( $html, $this->settings( array( 'remove_query_strings' => true ) ) );

		// Entities in the remaining query string must stay valid.
		$this->assertStringContainsString( 'https://example.com/a.css?foo=2"', $out );
		$this->assertStringContainsString( 'https://example.com/b.css?bar=3"', $out );
		$this->assertStringNotContainsString( '?amp;', $out );
		$this->assertStringNotContainsString( '?#038;', $out );
		// Page-level links and external scripts are untouched.
		$this->assertStringContainsString( 'rel="canonical" href="https://example.com/page/?ver=2"', $out );
		$this->assertStringContainsString( 'rel="alternate" href="https://example.com/feed/?ver=3"', $out );
		$this->assertStringContainsString( 'https://cdn.other.test/x.js?ver=4', $out );
	}

	// --- DeferJS ---

	public function test_defer_adds_defer_to_external_scripts(): void {
		$html = '<script src="http://example.com/app.js"></script><p>x</p>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );
		$this->assertStringContainsString( '<script src="http://example.com/app.js" defer>', $out );
	}

	public function test_defer_skips_excluded_and_async(): void {
		$html = '<script src="http://example.com/a.js"></script><script async src="http://example.com/b.js"></script>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );
		$this->assertStringContainsString( 'async', $out );
		$this->assertSame( 1, substr_count( $out, 'defer' ) );
	}

	public function test_defer_wraps_inline_script(): void {
		$html = '<script>alert(1);</script>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );
		$this->assertStringContainsString( "DOMContentLoaded", $out );
		$this->assertStringContainsString( 'alert(1);', $out );
	}

	public function test_defer_wraps_inline_body_with_safe_newline_terminator(): void {
		$html = '<script>foo(); // trailing comment</script>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );

		// The line comment must be terminated before the closing wrapper,
		// otherwise `/*]]>*/});` is swallowed and the script is invalid (OP-2).
		$this->assertStringContainsString( "foo(); // trailing comment\n/*]]>*/});", $out );
	}

	public function test_defer_preserves_order_for_inline_before_external(): void {
		$html = '<script>window.cfg={x:1};</script>' . "\n"
			. '<script src="/wp-content/app.js"></script>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );

		// Inline stays immediate (never moved after deferred scripts).
		$this->assertStringContainsString( '<script>window.cfg={x:1};</script>', $out );
		$this->assertStringNotContainsString( 'DOMContentLoaded', $out );
		$this->assertStringContainsString( '<script src="/wp-content/app.js" defer></script>', $out );
	}

	public function test_defer_does_not_defer_external_followed_by_inline_script(): void {
		$html = '<script src="/wp-content/lib.js"></script>' . "\n"
			. '<script>lib.init();</script>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );

		// Deferring lib.js would make the inline call run first: leave intact.
		$this->assertSame( $html, $out );
	}

	public function test_defer_ignores_data_src_and_data_type_attributes(): void {
		$html = '<script data-src="/x.js">console.log(1)</script>'
			. '<script type="application/json" data-type="text/javascript">{"a":1}</script>'
			. '<script data-type="application/json">console.log(2)</script>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );

		// data-src is NOT a real external src: no defer is added and the body
		// is preserved (wrapped only because the page has no external scripts).
		$this->assertStringNotContainsString( 'data-src="/x.js" defer', $out );
		$this->assertStringContainsString( 'console.log(1)', $out );
		$this->assertStringContainsString( 'console.log(2)', $out );
		// A real non-JS type is never wrapped or touched.
		$this->assertStringContainsString( '<script type="application/json" data-type="text/javascript">{"a":1}</script>', $out );
	}

	public function test_defer_preserves_body_on_true_src_tag(): void {
		$html = '<script src="/app.js"></script><script src="/with-body.js">fallback();</script>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );

		// The tag with a non-empty body is left completely untouched.
		$this->assertStringContainsString( '<script src="/with-body.js">fallback();</script>', $out );
		// The earlier script stays blocking because a non-deferred script
		// follows it.
		$this->assertStringNotContainsString( 'defer', $out );
	}

	public function test_defer_skips_module_pages(): void {
		$html = '<script type="module" src="/app.mjs"></script><script src="/b.js"></script>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );
		$this->assertSame( $html, $out );
	}

	public function test_defer_data_attributes_do_not_count_as_defer_or_async(): void {
		$html = '<script src="/a.js" data-defer="1"></script><script src="/b.js" data-async="1"></script>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );

		$this->assertStringContainsString( '<script src="/a.js" data-defer="1" defer></script>', $out );
		$this->assertStringContainsString( '<script src="/b.js" data-async="1" defer></script>', $out );
	}

	public function test_defer_does_not_wrap_inline_jquery_dollar_function(): void {
		// `$(function` must be recognized as already-deferred; the fixed needle
		// (previously the literal `\$(function`) is the regression under test.
		$html = '<script>$(function() { init(); });</script><p>ok</p>';
		$out  = ( new DeferJS() )->process( $html, $this->settings( array( 'defer_js' => true ) ) );
		$this->assertStringNotContainsString( 'DOMContentLoaded', $out );
		$this->assertStringContainsString( '$(function() { init(); });', $out );
	}

	// --- LazyLoad ---

	public function test_lazyload_swaps_image_and_noscript(): void {
		$html = '<img src="http://example.com/wp-content/uploads/a.png" class="wp-image-1" alt="a">';
		$out  = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload' => true ) ) );

		$this->assertStringContainsString( 'data-cosmic-src="http://example.com/wp-content/uploads/a.png"', $out );
		$this->assertStringContainsString( 'loading="lazy"', $out );
		$this->assertStringContainsString( '<noscript>', $out );
	}

	public function test_lazyload_skips_eager_and_skips_observer_when_no_swaps(): void {
		$html = '<img src="http://example.com/a.png" loading="eager">';
		$out  = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload' => true ) ) );
		$this->assertStringNotContainsString( 'data-cosmic-src', $out );
		$this->assertStringNotContainsString( 'IntersectionObserver', $out );
	}

	public function test_lazyload_injects_observer(): void {
		$html = '<body><img src="http://example.com/a.png" class="x"></body>';
		$out  = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload' => true ) ) );
		$this->assertStringContainsString( 'IntersectionObserver', $out );
	}

	public function test_lazyload_never_rewrites_bare_or_srcless_images(): void {
		// Dead guard under audit-C4: only images with BOTH src and class are
		// touched. Previously the guard block was a no-op, so the tracker and
		// the srcless image were rewritten too.
		$html = '<img src="https://example.com/tracker.gif">'
			. '<img class="wp-image-1" alt="no-src">'
			. '<img src="https://example.com/photo.png" class="wp-image-2">';
		$out  = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload' => true ) ) );

		$this->assertSame( 1, substr_count( $out, 'data-cosmic-src=' ) );
		$this->assertSame( 1, substr_count( $out, '<noscript>' ) );
		$this->assertStringContainsString( 'data-cosmic-src="https://example.com/photo.png"', $out );
		// The two ineligible images are byte-identical to their input.
		$this->assertStringContainsString( '<img src="https://example.com/tracker.gif">', $out );
		$this->assertStringContainsString( '<img class="wp-image-1" alt="no-src">', $out );
	}

	public function test_lazyload_handles_srcset_and_keeps_sizes(): void {
		$html = '<img src="https://example.com/a.png" srcset="https://example.com/a.png 1x, https://example.com/b.png 2x" sizes="(max-width: 600px) 100vw, 50vw" class="wp-image-1">';
		$out  = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload' => true ) ) );

		$this->assertStringContainsString( 'data-cosmic-srcset="https://example.com/a.png 1x, https://example.com/b.png 2x"', $out );
		$this->assertStringContainsString( 'sizes="(max-width: 600px) 100vw, 50vw"', $out );
		$this->assertStringContainsString( 'data-cosmic-src="https://example.com/a.png"', $out );
		// Only the <noscript> fallback keeps a live srcset (the main <img> moved
		// it into data-cosmic-srcset).
		$this->assertSame( 1, substr_count( $out, ' srcset="' ) );
	}

	public function test_lazyload_preserves_entities_in_swapped_src(): void {
		$html = '<img class="x" src="/a.jpg?x=1&amp;y=2" alt="a">';
		$out  = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload' => true ) ) );

		$this->assertStringContainsString( 'data-cosmic-src="/a.jpg?x=1&amp;y=2"', $out );
		$this->assertStringContainsString( '<noscript><img class="x" src="/a.jpg?x=1&amp;y=2" alt="a"></noscript>', $out );
		$this->assertSame( 1, substr_count( $out, '<noscript>' ) );
	}

	public function test_lazyload_ignores_data_src_when_swapping_real_src(): void {
		$html = '<img class="x" data-src="/real.jpg" src="/placeholder.jpg" alt="a">';
		$out  = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload' => true ) ) );

		$this->assertStringContainsString( 'data-src="/real.jpg"', $out );
		$this->assertStringContainsString( 'data-cosmic-src="/placeholder.jpg"', $out );
		$this->assertStringNotContainsString( 'data-cosmic-src="/real.jpg"', $out );
	}

	public function test_lazyload_does_not_duplicate_loading_attribute(): void {
		$html = '<img class="x" src="/a.jpg" loading="lazy">';
		$out  = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload' => true ) ) );

		// One in the live img and one in the noscript fallback, never two on
		// the same tag.
		$this->assertSame( 2, substr_count( $out, 'loading="lazy"' ) );
		$this->assertStringNotContainsString( 'loading="lazy" loading="lazy"', $out );
	}

	public function test_lazyload_leaves_picture_blocks_untouched(): void {
		$html = '<picture><source srcset="/a.jpg 1x"><img class="x" src="/b.jpg" alt="b"></picture>';
		$out  = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload' => true ) ) );

		$this->assertSame( $html, $out );
	}

	public function test_lazyload_iframes_use_native_loading_without_duplicate_fallback(): void {
		$html  = '<iframe class="v" src="/video"></iframe><iframe src="/x" loading="eager"></iframe><iframe src="/y" loading="lazy"></iframe>';
		$out   = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload_iframes' => true ) ) );

		$this->assertStringContainsString( '<iframe class="v" src="/video" loading="lazy"></iframe>', $out );
		$this->assertStringContainsString( '<iframe src="/x" loading="eager"></iframe>', $out );
		$this->assertStringContainsString( '<iframe src="/y" loading="lazy"></iframe>', $out );
		$this->assertStringNotContainsString( 'about:blank', $out );
		$this->assertStringNotContainsString( '<noscript>', $out );
		$this->assertSame( 2, substr_count( $out, 'loading="lazy"' ) );
	}

	public function test_lazyload_ignores_img_markup_inside_inline_scripts(): void {
		$html = '<script>var h = \'<img class="x" src="/a.jpg">\';</script>';
		$out  = ( new LazyLoad() )->process( $html, $this->settings( array( 'lazyload' => true ) ) );
		$this->assertSame( $html, $out );
	}

	// --- CriticalCSS ---

	public function test_criticalcss_off_leaves_html_untouched(): void {
		$html = '<head><link rel="stylesheet" href="http://example.com/style.css"></head><p>x</p>';
		$out  = ( new CriticalCSS() )->process( $html, $this->settings() );
		$this->assertSame( $html, $out );
	}

	public function test_criticalcss_empty_snippet_is_a_noop(): void {
		$html = '<head><link rel="stylesheet" href="http://example.com/style.css"></head>';
		$out  = ( new CriticalCSS() )->process( $html, $this->settings( array( 'critical_css_enabled' => true ) ) );
		$this->assertSame( $html, $out );
	}

	public function test_criticalcss_inlines_snippet_and_asyncs_stylesheets(): void {
		$html = '<head><link rel="stylesheet" href="http://example.com/a.css">'
			. '<link rel="stylesheet" href="http://example.com/b.css" media="all"></head><body>x</body>';
		$out  = ( new CriticalCSS() )->process(
			$html,
			$this->settings( array(
				'critical_css_enabled' => true,
				'critical_css'         => 'body{color:#333}',
			) )
		);

		$this->assertStringContainsString( '<style id="cosmic-critical-css">body{color:#333}</style>', $out );
		$this->assertSame( 2, substr_count( $out, 'rel="preload" as="style"' ) );
		$this->assertSame( 2, substr_count( $out, 'data-cosmic-preload="1"' ) );
		// CSP-safe: no inline event handler; a single loader script swaps rel.
		$this->assertStringNotContainsString( 'onload=', $out );
		$this->assertSame( 1, substr_count( $out, "addEventListener('load',a)" ) );
		// Every async'd sheet keeps a <noscript> fallback with the original tag.
		$this->assertSame( 2, substr_count( $out, '<noscript><link rel="stylesheet" href="http://example.com/' ) );
		// No live render-blocking stylesheet remains outside noscript.
		$this->assertSame( 2, substr_count( $out, '</noscript>' ) );
	}

	public function test_criticalcss_never_activates_alternate_stylesheet(): void {
		$html = '<html><head><link rel="alternate stylesheet" href="http://example.com/alt.css">'
			. '<link rel="stylesheet" href="http://example.com/main.css"></head></html>';
		$out  = ( new CriticalCSS() )->process(
			$html,
			$this->settings( array(
				'critical_css_enabled' => true,
				'critical_css'         => 'body{color:#333}',
			) )
		);

		$this->assertStringContainsString( '<link rel="alternate stylesheet" href="http://example.com/alt.css">', $out );
		$this->assertStringNotContainsString( 'rel="preload" as="style" data-cosmic-preload="1" href="http://example.com/alt.css"', $out );
		$this->assertSame( 1, substr_count( $out, 'data-cosmic-preload="1"' ) );
	}

	public function test_criticalcss_escapes_style_closing_sequence_and_propagates_nonce(): void {
		$html = '<html><head><script nonce="abc123">var x=1;</script>'
			. '<link rel="stylesheet" href="http://example.com/a.css"></head><body></body></html>';
		$out  = ( new CriticalCSS() )->process(
			$html,
			$this->settings( array(
				'critical_css_enabled' => true,
				'critical_css'         => '.a{content:"</style><script>alert(1)</script>"}',
			) )
		);

		// The snippet cannot close the style element early.
		$this->assertStringContainsString( '.a{content:"<\\/style><script>alert(1)</script>"}', $out );
		$this->assertStringNotContainsString( '<style id="cosmic-critical-css">.a{content:"</style>', $out );
		// The loader reuses the page CSP nonce.
		$this->assertStringContainsString( '<script nonce="abc123">(function(){var l=document.querySelectorAll', $out );
	}

	public function test_criticalcss_injects_loader_without_head(): void {
		$html = '<html><body><link rel="stylesheet" href="http://example.com/a.css"><p>x</p></body></html>';
		$out  = ( new CriticalCSS() )->process(
			$html,
			$this->settings( array(
				'critical_css_enabled' => true,
				'critical_css'         => 'body{color:#333}',
			) )
		);
		$this->assertStringContainsString( 'data-cosmic-preload="1"', $out );
		$this->assertStringContainsString( "addEventListener('load',a)", $out );
	}

	public function test_criticalcss_keeps_excluded_and_non_all_media_links(): void {
		$html = '<head>'
			. '<link rel="stylesheet" href="http://example.com/keep.css" id="vital-css">'
			. '<link rel="stylesheet" href="http://example.com/print.css" media="print">'
			. '</head>';
		$out  = ( new CriticalCSS() )->process(
			$html,
			$this->settings( array(
				'critical_css_enabled' => true,
				'critical_css'         => 'body{color:#333}',
				'critical_css_exclude' => array( 'vital' ),
			) )
		);

		// Excluded + print stays a live render-blocking/enabled stylesheet.
		$this->assertSame( 2, substr_count( $out, '<link rel="stylesheet"' ) );
		$this->assertStringContainsString( 'href="http://example.com/keep.css" id="vital-css"', $out );
		$this->assertStringContainsString( 'media="print"', $out );
		$this->assertStringNotContainsString( 'rel="preload" as="style"', $out );
	}

	public function test_criticalcss_merges_exclude_css_handles(): void {
		$html = '<head><link rel="stylesheet" href="http://example.com/ga.css"></head>';
		$out  = ( new CriticalCSS() )->process(
			$html,
			$this->settings( array(
				'critical_css_enabled' => true,
				'critical_css'         => 'body{color:#333}',
				'exclude_css'          => array( 'ga.css' ),
			) )
		);
		$this->assertSame( 1, substr_count( $out, '<link rel="stylesheet"' ) );
		$this->assertStringNotContainsString( 'preload', $out );
	}

	// --- CriticalCSS stale flag + provenance meta ---

	public function test_criticalcss_stale_flag_roundtrip(): void {
		$GLOBALS['cosmic_test_options'] = array();

		$this->assertFalse( CriticalCSS::isStale() );

		CriticalCSS::markStale();
		$this->assertTrue( CriticalCSS::isStale() );

		CriticalCSS::clearStale();
		$this->assertFalse( CriticalCSS::isStale() );
	}

	public function test_criticalcss_onupgrader_flags_plugin_and_theme_only(): void {
		$GLOBALS['cosmic_test_options'] = array();

		CriticalCSS::onUpgrader( null, array( 'type' => 'plugin', 'action' => 'update' ) );
		$this->assertTrue( CriticalCSS::isStale() );

		CriticalCSS::clearStale();
		CriticalCSS::onUpgrader( null, array( 'type' => 'theme', 'action' => 'update' ) );
		$this->assertTrue( CriticalCSS::isStale() );

		CriticalCSS::clearStale();
		CriticalCSS::onUpgrader( null, array( 'type' => 'core', 'action' => 'update' ) );
		$this->assertFalse( CriticalCSS::isStale() );

		CriticalCSS::onUpgrader( null, 'not-an-array' );
		$this->assertFalse( CriticalCSS::isStale() );
	}

	public function test_criticalcss_record_meta_stores_hash_and_provenance(): void {
		$GLOBALS['cosmic_test_options'] = array();

		$this->assertSame( array(), CriticalCSS::meta() );

		CriticalCSS::recordMeta( 'body{color:#333}' );
		$meta = CriticalCSS::meta();

		$this->assertSame( sha1( 'body{color:#333}' ), $meta['hash'] );
		$this->assertSame( strlen( 'body{color:#333}' ), $meta['length'] );
		$this->assertArrayHasKey( 'time', $meta );
		$this->assertArrayHasKey( 'theme', $meta );
		$this->assertArrayHasKey( 'version', $meta );
	}

	public function test_criticalcss_record_meta_empty_snippet_clears_meta(): void {
		$GLOBALS['cosmic_test_options'] = array();

		CriticalCSS::recordMeta( 'body{color:#333}' );
		$this->assertNotSame( array(), CriticalCSS::meta() );

		CriticalCSS::recordMeta( '' );
		$this->assertSame( array(), CriticalCSS::meta() );

		CriticalCSS::recordMeta( "  \n\t " );
		$this->assertSame( array(), CriticalCSS::meta() );
	}
}
