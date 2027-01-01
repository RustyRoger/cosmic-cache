<?php
/**
 * Tabbed admin settings page (SPEC §11).
 *
 * Options API integration with sanitize callbacks. Every save regenerates
 * config.php; toggling page-cache settings triggers a purge.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Admin;

use CosmicCache\Config;
use CosmicCache\Optimization\CriticalCSS;

final class SettingsPage {

	/**
	 * Tab labels as literal translatable strings so the POT extractor sees
	 * each one (UI-M5).
	 *
	 * @return array<string,string>
	 */
	private function tabs(): array {
		return array(
			'page-cache'   => __( 'Page Cache', 'cosmic-cache' ),
			'optimization' => __( 'Optimization', 'cosmic-cache' ),
			'cdn'          => __( 'CDN', 'cosmic-cache' ),
			'object-cache' => __( 'Object Cache', 'cosmic-cache' ),
			'tools'        => __( 'Tools', 'cosmic-cache' ),
		);
	}

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	public function register_menu(): void {
		add_options_page(
			__( 'Cosmic Cache', 'cosmic-cache' ),
			__( 'Cosmic Cache', 'cosmic-cache' ),
			'manage_options',
			'cosmic-cache',
			array( $this, 'render_page' )
		);
	}

	public function register_settings(): void {
		register_setting(
			'cosmic_cache',
			Config::OPTION_KEY,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => Config::defaults(),
			)
		);
	}

	/**
	 * Settings keys whose change alters stored HTML and must purge the page
	 * cache. Besides the page-cache keys this covers the whole optimization
	 * pipeline (minify/combine/defer/critical/lazyload) and the CDN
	 * rewrite: all of them change the bytes written to disk. Delivery-only
	 * (`serve_method`), scheduling (`preload_*`), display (`show_admin_bar_button`),
	 * debug and object-cache keys are intentionally excluded.
	 *
	 * @return array<int,string>
	 */
	public static function html_purge_keys(): array {
		return array(
			'enabled', 'ttl', 'cache_mobile', 'cache_logged_in', 'cache_cookies',
			'cache_whitelist_query', 'bypass_query', 'exclude_urls', 'exclude_cookies',
			'gzip', 'brotli',
			'minify_html',
			'combine_css', 'combine_js',
			'defer_js', 'defer_exclude',
			'critical_css_enabled', 'critical_css', 'critical_css_exclude',
			'exclude_css', 'exclude_js',
			'lazyload', 'lazyload_iframes',
			'remove_emoji', 'dns_prefetch', 'remove_query_strings',
			'cdn_url', 'cdn_exclude',
		);
	}

	/**
	 * Settings keys of the pasted critical CSS snippet itself. Only a content
	 * change clears the stale flag and records fresh provenance meta; toggling
	 * `critical_css_enabled` or editing excludes must not reset the stale
	 * warning for the existing snippet (F-08).
	 *
	 * @return array<int,string>
	 */
	public static function critical_keys(): array {
		return array( 'critical_css' );
	}

	/**
	 * Settings sanitize + side effects (config regen happens in after_save).
	 *
	 * The admin form renders one tab at a time, so the submitted $input only
	 * contains the keys of the active tab (checkboxes always submit their
	 * hidden "0", so they appear too). Merging over the stored settings
	 * preserves the untouched tabs instead of resetting them to defaults.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		$incoming = is_array( $input ) ? $input : array();
		$stored   = function_exists( 'get_option' ) ? (array) get_option( Config::OPTION_KEY, array() ) : array();
		$clean    = Config::sanitize( array_merge( $stored, $incoming ) );

		// Reject malformed URL fields with an explicit settings error while
		// preserving the previously stored valid value instead of silently
		// clearing it.
		$url_fields = array(
			'cdn_url'         => array( 'sanitizeCdnUrl', __( 'The CDN URL must be a valid http(s) origin (for example https://cdn.example.com) without a path, query string or fragment. The previous value was kept.', 'cosmic-cache' ) ),
			'preload_sitemap' => array( 'sanitizeSitemapUrl', __( 'The preload sitemap URL must be a valid absolute http(s) URL. The previous value was kept.', 'cosmic-cache' ) ),
		);
		foreach ( $url_fields as $key => $config ) {
			if ( ! array_key_exists( $key, $incoming ) || ! is_scalar( $incoming[ $key ] ) ) {
				continue;
			}
			$raw = trim( (string) $incoming[ $key ] );
			if ( '' === $raw || '' !== Config::{$config[0]}( $raw ) ) {
				continue;
			}
			$previous = isset( $stored[ $key ] ) && is_scalar( $stored[ $key ] ) ? (string) $stored[ $key ] : '';
			$clean[ $key ] = '' === $previous ? '' : Config::{$config[0]}( $previous );
			$this->add_error( 'cosmic_cache_invalid_' . $key, $config[1], 'error' );
		}

		// Invalid regex patterns are kept fail-open (never match) but reported
		// so the operator can fix them.
		$pattern_subset = array_intersect_key( $incoming, array_flip( array(
			'exclude_urls', 'bypass_user_agents', 'critical_css_exclude',
			'exclude_css', 'exclude_js', 'defer_exclude', 'cdn_exclude',
		) ) );
		$invalid_patterns = $pattern_subset ? Config::invalidPatterns( Config::sanitize( $pattern_subset ) ) : array();
		foreach ( $invalid_patterns as $key => $patterns ) {
			$this->add_error(
				'cosmic_cache_invalid_pattern_' . $key,
				sprintf(
					/* translators: 1: settings field key, 2: comma-separated invalid patterns. */
					__( 'Some patterns in %1$s are not valid regular expressions and will never match: %2$s', 'cosmic-cache' ),
					$key,
					implode( ', ', array_map( static function ( $pattern ) {
						return '<code>' . esc_html( $pattern ) . '</code>';
					}, $patterns ) )
				),
				'warning'
			);
		}

		return $clean;
	}

	/**
	 * Register a settings error when the Settings API is available.
	 *
	 * @param string $code
	 * @param string $message
	 * @param string $type
	 * @return void
	 */
	private function add_error( string $code, string $message, string $type ): void {
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( Config::OPTION_KEY, $code, $message, $type );
		}
	}

	/**
	 * Post-save compatibility wrapper: lifecycle side effects now live in
	 * Plugin::sync_settings() and are registered for every context.
	 *
	 * @param mixed $old_value
	 * @param mixed $value
	 * @param mixed $option
	 * @return void
	 */
	public function after_save( $old_value, $value, $option ): void {
		\CosmicCache\Plugin::instance()->sync_settings(
			is_array( $old_value ) ? $old_value : array(),
			is_array( $value ) ? $value : array()
		);
	}

	public function enqueue_assets( string $hook ): void {
		if ( 'settings_page_cosmic-cache' !== $hook ) {
			return;
		}
		// plugins_url() only honours the plugin folder when $plugin is a file
		// inside the plugin, so pass the entry file — never the bare dir.
		$entry = dirname( __DIR__, 2 ) . '/cosmic-cache.php';
		wp_enqueue_style( 'cosmic-cache-admin', plugins_url( 'assets/admin.css', $entry ), array(), \CosmicCache\Config::version() );
		wp_enqueue_script( 'cosmic-cache-admin', plugins_url( 'assets/admin.js', $entry ), array(), \CosmicCache\Config::version(), true );
		wp_localize_script(
			'cosmic-cache-admin',
			'cosmicCache',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'cosmic_cache_admin' ),
				'strings' => array(
					'generating'        => __( 'Generating — this may take several seconds…', 'cosmic-cache' ),
					'working'           => __( 'Working…', 'cosmic-cache' ),
					'requestFailed'     => __( 'Request failed.', 'cosmic-cache' ),
					'networkError'      => __( 'Network error. Check your connection and try again.', 'cosmic-cache' ),
					'httpError'         => __( 'Request failed (HTTP %d).', 'cosmic-cache' ),
					'invalidResponse'   => __( 'Unexpected server response. Reload the page and try again.', 'cosmic-cache' ),
					'confirmPurgeAll'   => __( 'Purge the entire cache? Visitors will hit a cold cache.', 'cosmic-cache' ),
					'confirmDirty'      => __( 'You have unsaved changes in this form. Continue and reload? Unsaved changes will be lost.', 'cosmic-cache' ),
					'confirmDiscard'    => __( 'Discard the generated critical CSS draft? This cannot be undone.', 'cosmic-cache' ),
					'confirmRevert'     => __( 'Revert to the previous critical CSS snippet? The current snippet will be replaced.', 'cosmic-cache' ),
					'confirmOverCap'    => __( 'Draft exceeds the inline size cap. Apply it anyway?', 'cosmic-cache' ),
				),
			)
		);
	}

	/**
	 * Shared server-side renderer for a Critical CSS draft review block.
	 *
	 * Used both by the Optimization view (page reload) and by the AJAX
	 * generate response, so the server-rendered state and the JS-updated
	 * state never diverge: draft CSS preview, metrics, warnings, over-cap
	 * state, Apply/Discard and Revert stay identical after Generate (UI-M2,
	 * UI-M3).
	 *
	 * @param array<string,mixed> $draft Draft payload (css, counts, warnings, over_cap, time).
	 * @return string Escaped HTML.
	 */
	public static function critical_review_html( array $draft ): string {
		$html = '';
		$css  = isset( $draft['css'] ) && is_string( $draft['css'] ) ? $draft['css'] : '';

		if ( '' !== trim( $css ) ) {
			$time = isset( $draft['time'] ) ? (int) $draft['time'] : 0;
			if ( $time > 0 && function_exists( 'date_i18n' ) ) {
				$when = date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
			} elseif ( $time > 0 ) {
				$when = gmdate( 'Y-m-d H:i', $time );
			} else {
				$when = __( 'just now', 'cosmic-cache' );
			}

			$html .= '<div class="cosmic-critical-draft">';
			$html .= '<p class="description">';
			$html .= esc_html(
				sprintf(
					/* translators: 1: rules kept, 2: rules dropped, 3: draft bytes, 4: date. */
					__( 'Draft waiting for review: %1$d rules kept, %2$d dropped, %3$d bytes, generated %4$s.', 'cosmic-cache' ),
					(int) ( $draft['kept'] ?? 0 ),
					(int) ( $draft['dropped'] ?? 0 ),
					strlen( $css ),
					$when
				)
			);
			$html .= '</p>';

			$warnings = array();
			if ( isset( $draft['warnings'] ) && is_array( $draft['warnings'] ) ) {
				foreach ( $draft['warnings'] as $warning ) {
					if ( is_scalar( $warning ) && '' !== trim( (string) $warning ) ) {
						$warnings[] = (string) $warning;
					}
				}
			}
			if ( $warnings ) {
				$html .= '<p class="description"><strong>' . esc_html__( 'Warnings:', 'cosmic-cache' ) . '</strong></p>';
				$html .= '<ul class="description cosmic-critical-warnings">';
				foreach ( $warnings as $warning ) {
					$html .= '<li>' . esc_html( $warning ) . '</li>';
				}
				$html .= '</ul>';
			}

			$over_cap = ! empty( $draft['over_cap'] );
			if ( $over_cap ) {
				$html .= '<p class="cosmic-critical-over-cap"><strong>'
					. esc_html__( 'Draft exceeds the inline size cap.', 'cosmic-cache' )
					. '</strong> '
					. esc_html__( 'Apply it only after verifying the page renders without a flash of unstyled content.', 'cosmic-cache' )
					. '</p>';
			}

			$html .= '<details class="cosmic-critical-preview">';
			$html .= '<summary>' . esc_html__( 'Preview draft CSS', 'cosmic-cache' ) . '</summary>';
			$html .= '<textarea class="large-text code" rows="12" readonly="readonly" aria-label="'
				. esc_attr__( 'Draft critical CSS preview', 'cosmic-cache' ) . '">'
				. esc_textarea( $css ) . '</textarea>';
			$html .= '</details>';

			$html .= '<p>';
			$html .= '<button type="button" class="button button-primary" data-cosmic-action="critical_apply"'
				. ( $over_cap ? ' data-over-cap="1"' : '' ) . '>'
				. esc_html__( 'Apply draft', 'cosmic-cache' ) . '</button> ';
			$html .= '<button type="button" class="button" data-cosmic-action="critical_discard">'
				. esc_html__( 'Discard draft', 'cosmic-cache' ) . '</button>';
			$html .= '</p>';
			$html .= '</div>';
		}

		if ( CriticalCSS::canRevert() ) {
			$html .= '<p>';
			$html .= '<button type="button" class="button" data-cosmic-action="critical_revert">'
				. esc_html__( 'Revert to previous snippet', 'cosmic-cache' ) . '</button>';
			$html .= '</p>';
		}

		return $html;
	}

	/**
	 * Render the settings page with the tab nav + current tab view.
	 *
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tab    = $this->current_tab();
		$url    = admin_url( 'options-general.php?page=cosmic-cache' );
		$active = $tab;

		echo '<div class="wrap cosmic-cache-wrap">';
		echo '<h1>' . esc_html__( 'Cosmic Cache', 'cosmic-cache' ) . '</h1>';

		if ( function_exists( 'settings_errors' ) ) {
			settings_errors();
		}

		echo '<h2 class="nav-tab-wrapper">';
		foreach ( $this->tabs() as $key => $label ) {
			$class   = $active === $key ? ' nav-tab-active' : '';
			$current = $active === $key ? ' aria-current="page"' : '';
			echo '<a class="nav-tab' . esc_attr( $class ) . '" href="' . esc_url( add_query_arg( 'tab', $key, $url ) ) . '"' . $current . '>'
				. esc_html( $label ) . '</a>';
		}
		echo '</h2>';

		echo '<form method="post" action="options.php">';
		settings_fields( 'cosmic_cache' );

		$settings = Config::loadWithoutIntegrations();
		$view     = self::view_for( $tab );
		if ( is_file( $view ) ) {
			include $view;
		}

		if ( 'tools' !== $tab ) {
			submit_button();
		}

		echo '</form>';
		echo '</div>';
	}

	/**
	 * Resolve the current tab from the query string, ignoring non-scalar
	 * values (e.g. ?tab[]=x) instead of throwing a PHP 8 TypeError.
	 *
	 * @return string
	 */
	private function current_tab(): string {
		$raw  = isset( $_GET['tab'] ) ? wp_unslash( $_GET['tab'] ) : '';
		$tab  = is_string( $raw ) ? sanitize_key( $raw ) : '';
		$tabs = $this->tabs();
		return isset( $tabs[ $tab ] ) ? $tab : 'page-cache';
	}

	/**
	 * Absolute path to a tab's view. Exposed so unit tests can assert every
	 * tab has a real view without booting the WP admin.
	 *
	 * @param string $tab
	 * @return string
	 */
	public static function view_for( string $tab ): string {
		return dirname( __DIR__, 2 ) . '/views/' . $tab . '.php';
	}
}
