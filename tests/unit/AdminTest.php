<?php
/**
 * Admin surface unit tests (settings page wiring).
 *
 * Guards against the path-resolution regression that left the settings page
 * empty: every tab must resolve to a real view file and the admin assets must
 * exist next to the plugin root.
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests { // phpcs:ignore

	use CosmicCache\Admin\SettingsPage;
	use CosmicCache\Config;
	use PHPUnit\Framework\TestCase;

class AdminTest extends TestCase {

	public function test_every_tab_has_a_view_file(): void {
		$tabs = array( 'page-cache', 'optimization', 'cdn', 'object-cache', 'tools' );

		foreach ( $tabs as $tab ) {
			$this->assertFileExists(
				SettingsPage::view_for( $tab ),
				"View missing for tab '{$tab}' — settings page would render empty."
			);
		}
	}

	public function test_admin_assets_exist_at_plugin_root(): void {
		$root = dirname( __DIR__, 2 );

		$this->assertFileExists( $root . '/assets/admin.css' );
		$this->assertFileExists( $root . '/assets/admin.js' );
		// plugins_url() needs a plugin-internal FILE to derive the folder; a
		// missing entry file here would silently produce .../plugins/assets/...
		$this->assertFileExists( $root . '/cosmic-cache.php' );
	}

	public function test_views_and_assets_resolve_above_src(): void {
		// Regression: SettingsPage lives in src/Admin and used dirname(__DIR__)
		// once, resolving to <root>/src/ instead of <root>/. Views and assets
		// must live at the plugin root, not under src/.
		$root = dirname( __DIR__, 2 );

		$this->assertStringStartsWith( $root . '/views/', SettingsPage::view_for( 'page-cache' ) );
		$this->assertStringNotContainsString( '/src/', SettingsPage::view_for( 'page-cache' ) );
	}

	public function test_sanitize_preserves_untouched_tabs(): void {
		// Regression: the page renders one form per tab, so a save from "Page
		// Cache" only submits that tab's keys. sanitize() must merge over the
		// stored settings; otherwise the untouched "Optimization" keys fall
		// back to defaults and get wiped on every save.
		$stored = Config::sanitize( array(
			'lazyload'    => true,
			'combine_css' => true,
			'defer_js'    => true,
		) );
		$GLOBALS['cosmic_test_options'] = array();
		update_option( Config::OPTION_KEY, $stored );

		$page = new SettingsPage();
		$out  = $page->sanitize( array(
			'enabled'        => '1',
			'ttl'            => '3600',
			'gzip'           => '1',
			'cache_mobile'   => '0',
			'cache_logged_in' => '0',
		) );

		$this->assertTrue( $out['lazyload'] );
		$this->assertTrue( $out['combine_css'] );
		$this->assertTrue( $out['defer_js'] );
		$this->assertTrue( $out['enabled'] );
		$this->assertFalse( $out['cache_mobile'] );
		$this->assertFalse( $out['cache_logged_in'] );
		$this->assertSame( 3600, $out['ttl'] );
	}

	public function test_sanitize_reports_invalid_urls_and_patterns_and_keeps_previous_url(): void {
		$GLOBALS['cosmic_test_settings_errors'] = array();
		$GLOBALS['cosmic_test_options']         = array(
			Config::OPTION_KEY => array(
				'cdn_url'         => 'https://cdn.example.com',
				'preload_sitemap' => 'https://example.com/sitemap.xml',
			),
		);

		$page = new SettingsPage();
		$out  = $page->sanitize(
			array(
				'cdn_url'         => 'https://cdn.example.com/assets',
				'preload_sitemap' => 'not a url',
				'exclude_urls'    => '/^\/cart[$/',
			)
		);

		$this->assertSame( 'https://cdn.example.com', $out['cdn_url'] );
		$this->assertSame( 'https://example.com/sitemap.xml', $out['preload_sitemap'] );

		$errors = get_settings_errors();
		$codes  = array_column( $errors, 'code' );
		$this->assertContains( 'cosmic_cache_invalid_cdn_url', $codes );
		$this->assertContains( 'cosmic_cache_invalid_preload_sitemap', $codes );
		$this->assertContains( 'cosmic_cache_invalid_pattern_exclude_urls', $codes );
	}

	public function test_sanitize_does_not_persist_integration_rules(): void {
		$GLOBALS['cosmic_test_options'] = array();
		GLOBALS_filters_clear();
		add_filter( 'cosmic_cache_settings', static function ( $settings ) {
			$settings['cache_cookies'][] = 'woocommerce_items_in_cart';
			$settings['exclude_urls'][]  = '/checkout';
			return $settings;
		} );

		$page = new SettingsPage();
		$out  = $page->sanitize( array( 'enabled' => '1', 'ttl' => '3600' ) );

		$this->assertNotContains( 'woocommerce_items_in_cart', $out['cache_cookies'] );
		$this->assertNotContains( '/checkout', $out['exclude_urls'] );
		GLOBALS_filters_clear();
	}

	public function test_current_tab_ignores_non_scalar_tab_parameter(): void {
		$page = new SettingsPage();
		$ref  = new \ReflectionMethod( SettingsPage::class, 'current_tab' );
		$ref->setAccessible( true );
		$previous = $_GET;

		try {
			$_GET['tab'] = array( 'x' );
			$this->assertSame( 'page-cache', $ref->invoke( $page ) );

			$_GET['tab'] = 'cdn';
			$this->assertSame( 'cdn', $ref->invoke( $page ) );

			$_GET['tab'] = 'not-a-tab';
			$this->assertSame( 'page-cache', $ref->invoke( $page ) );
		} finally {
			$_GET = $previous;
		}
	}

	public function test_html_purge_keys_cover_pipeline_and_critical(): void {
		$keys = SettingsPage::html_purge_keys();

		// Page-cache keys that alter stored bytes.
		foreach ( array( 'enabled', 'ttl', 'gzip', 'brotli' ) as $key ) {
			$this->assertContains( $key, $keys );
		}

		// Whole optimization pipeline + CDN rewrite alter stored bytes too.
		foreach ( array(
			'minify_html',
			'combine_css', 'combine_js',
			'defer_js', 'defer_exclude',
			'critical_css_enabled', 'critical_css', 'critical_css_exclude',
			'exclude_css', 'exclude_js',
			'lazyload', 'lazyload_iframes',
			'remove_emoji', 'dns_prefetch', 'remove_query_strings',
			'cdn_url', 'cdn_exclude',
		) as $key ) {
			$this->assertContains( $key, $keys, "Pipeline key '{$key}' must purge the page cache on change." );
		}

		// Delivery-only, scheduling, display, debug and object-cache keys must
		// NOT nuke the page cache.
		foreach ( array(
			'serve_method', 'cache_headers',
			'preload_enabled', 'preload_sitemap', 'preload_interval',
			'show_admin_bar_button', 'debug',
			'object_cache_enabled', 'object_cache_backend', 'object_cache_host',
			'object_cache_port', 'object_cache_database', 'object_cache_timeout',
			'object_cache_prefix',
		) as $key ) {
			$this->assertNotContains( $key, $keys );
		}

		$this->assertSame(
			array( 'critical_css' ),
			SettingsPage::critical_keys()
		);
	}

	public function test_pot_contains_tab_labels_and_localized_js_strings(): void {
		$pot = (string) file_get_contents( dirname( __DIR__, 2 ) . '/languages/cosmic-cache.pot' );

		foreach ( array( 'Page Cache', 'Optimization', 'CDN', 'Object Cache', 'Tools' ) as $label ) {
			$this->assertStringContainsString( 'msgid "' . $label . '"', $pot, "Tab label missing from POT: {$label}" );
		}
		foreach ( array(
			'Request failed (HTTP %d).',
			'Unexpected server response. Reload the page and try again.',
			'Network error. Check your connection and try again.',
			'Purge the entire cache? Visitors will hit a cold cache.',
		) as $js_string ) {
			$this->assertStringContainsString( 'msgid "' . $js_string . '"', $pot, "JS string missing from POT: {$js_string}" );
		}
	}

	public function test_field_helpers_do_not_retranslate_view_strings(): void {
		$helpers = (string) file_get_contents( dirname( __DIR__, 2 ) . '/views/field-helpers.php' );

		$this->assertStringNotContainsString( 'esc_html__( $label', $helpers );
		$this->assertStringNotContainsString( 'esc_html__( $description', $helpers );
		$this->assertStringNotContainsString( 'esc_html__( $text', $helpers );
	}

	public function test_admin_js_has_no_unlocalized_direct_alert_or_confirm(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.js' );

		$this->assertDoesNotMatchRegularExpression( "/window\.(?:alert|confirm)\(\s*['\"]/", $js );
		$this->assertStringContainsString( "window.cosmicCache", $js );
	}

	public function test_admin_js_uses_safe_dom_and_reports_http_and_json_errors(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.js' );

		$this->assertStringContainsString( 'textContent', $js );
		$this->assertStringNotContainsString( "innerHTML = '<span", $js );
		$this->assertStringContainsString( 'res.ok', $js );
		$this->assertStringContainsString( 'JSON.parse', $js );
		$this->assertStringContainsString( 'aria-busy', $js );
		$this->assertStringContainsString( 'confirmPurgeAll', $js );
		$this->assertStringContainsString( 'httpError', $js );
		$this->assertStringContainsString( 'invalidResponse', $js );
	}

	public function test_enqueue_assets_localizes_all_admin_js_strings(): void {
		$GLOBALS['cosmic_test_localized'] = array();
		$page = new SettingsPage();
		$page->enqueue_assets( 'settings_page_cosmic-cache' );

		$data = $GLOBALS['cosmic_test_localized']['cosmic-cache-admin']['cosmicCache'] ?? array();
		$this->assertArrayHasKey( 'strings', $data );
		foreach ( array(
			'generating', 'working', 'requestFailed', 'networkError', 'httpError',
			'invalidResponse', 'confirmPurgeAll', 'confirmDirty', 'confirmDiscard',
			'confirmRevert', 'confirmOverCap',
		) as $key ) {
			$this->assertNotEmpty( $data['strings'][ $key ] ?? '', "Missing localized JS string: {$key}" );
		}
	}

	/**
	 * @runInSeparateProcess
	 */
	public function test_optimization_view_renders_complete_critical_review_with_draft_over_cap_and_revert(): void {
		$GLOBALS['cosmic_test_options'] = array(
			\CosmicCache\Optimization\CriticalCSS::DRAFT_OPTION => array(
				'css'      => 'body{color:red}',
				'kept'     => 4,
				'dropped'  => 2,
				'bytes'    => 42,
				'time'     => 1700000000,
				'warnings' => array( 'Stylesheet fetch failed.' ),
				'over_cap' => true,
			),
			\CosmicCache\Optimization\CriticalCSS::PREV_OPTION  => 'body{color:#000}',
		);
		$settings = Config::defaults();

		ob_start();
		include SettingsPage::view_for( 'optimization' );
		$out = (string) ob_get_clean();

		$this->assertStringContainsString( 'Draft waiting for review: 4 rules kept, 2 dropped, 15 bytes', $out );
		$this->assertStringContainsString( 'Stylesheet fetch failed.', $out );
		$this->assertStringContainsString( 'Draft exceeds the inline size cap.', $out );
		$this->assertStringContainsString( 'data-over-cap="1"', $out );
		$this->assertStringContainsString( '<details class="cosmic-critical-preview">', $out );
		$this->assertStringContainsString( 'readonly="readonly"', $out );
		$this->assertStringContainsString( 'body{color:red}', $out );
    	$this->assertStringContainsString( 'Draft critical CSS preview', $out );
		$this->assertStringContainsString( 'data-cosmic-action="critical_discard"', $out );
		$this->assertStringContainsString( 'data-cosmic-action="critical_revert"', $out );

		$rendered = SettingsPage::critical_review_html(
			array(
				'css'      => 'a{color:blue}',
				'kept'     => 1,
				'dropped'  => 0,
				'time'     => 1700000000,
				'warnings' => array( 'Warning A' ),
				'over_cap' => false,
			)
		);
		$this->assertStringContainsString( 'a{color:blue}', $rendered );
		$this->assertStringContainsString( 'Warning A', $rendered );
		$this->assertStringContainsString( 'data-cosmic-action="critical_revert"', $rendered );
		$this->assertStringNotContainsString( 'data-over-cap', $rendered );
	}

	/**
	 * @runInSeparateProcess
	 */
	public function test_optimization_view_renders_fields_not_source(): void {
		// Regression (Fase 2a): helper calls after an HTML block were left
		// outside the PHP tags, printing literal source instead of fields.
		// php -l and PHPCS cannot catch it — only rendering does.
		//
		// Runs isolated: including the view would otherwise pollute
		// get_included_files(), and PHPUnit re-requires every included file
		// in @runInSeparateProcess children (CombineTest/ConfigTest), where
		// the view would execute without $settings and fatal.
		$settings = Config::defaults();

		ob_start();
		include SettingsPage::view_for( 'optimization' );
		$out = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="cosmic_cache_settings[lazyload]"', $out );
		$this->assertStringContainsString( 'name="cosmic_cache_settings[critical_css]"', $out );
		$this->assertStringNotContainsString( 'cosmic_field_checkbox(', $out );
		$this->assertStringNotContainsString( 'cosmic_field_textarea(', $out );
		$this->assertStringNotContainsString( '?>', $out );
	}
}
}