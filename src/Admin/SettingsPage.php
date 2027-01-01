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

final class SettingsPage {

	/**
	 * Tabs.
	 *
	 * @var array<string,string>
	 */
	private $tabs = array(
		'page-cache'   => 'Page Cache',
		'optimization' => 'Optimization',
		'cdn'          => 'CDN',
		'object-cache' => 'Object Cache',
		'tools'        => 'Tools',
	);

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
	 * Settings keys of the pasted critical CSS snippet. A change here clears
	 * the stale flag and records fresh provenance meta.
	 *
	 * @return array<int,string>
	 */
	public static function critical_keys(): array {
		return array( 'critical_css_enabled', 'critical_css', 'critical_css_exclude' );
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
			)
		);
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
		foreach ( $this->tabs as $key => $label ) {
			$class = $active === $key ? ' nav-tab-active' : '';
			echo '<a class="nav-tab' . esc_attr( $class ) . '" href="' . esc_url( add_query_arg( 'tab', $key, $url ) ) . '">'
				. esc_html__( $label, 'cosmic-cache' ) . '</a>';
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
		$raw = isset( $_GET['tab'] ) ? wp_unslash( $_GET['tab'] ) : '';
		$tab = is_string( $raw ) ? sanitize_key( $raw ) : '';
		return isset( $this->tabs[ $tab ] ) ? $tab : 'page-cache';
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
