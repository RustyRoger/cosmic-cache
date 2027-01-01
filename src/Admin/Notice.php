<?php
/**
 * Admin notices (SPEC §11).
 *
 * Warnings for: missing advanced-cache drop-in, unwritable cache dir,
 * PHP < 8.0, unavailable object-cache backend, non-Cosmic object-cache
 * drop-in detected, write failures.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Admin;

use CosmicCache\Config;
use CosmicCache\Optimization\CriticalCSS;

final class Notice {

	/**
	 * Bytes inspected at the top of advanced-cache.php to detect our marker.
	 * Inspecting only the header avoids reading the whole generated drop-in
	 * on every admin page load (F-19).
	 */
	public const ADVANCED_CACHE_HEADER_BYTES = 8192;

	/**
	 * Messages already rendered in this request, keyed by severity+message,
	 * so overlapping checks never print the same notice twice (UI-M8).
	 *
	 * @var array<string,bool>
	 */
	private $rendered = array();

	public function __construct() {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Render active notices.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$this->rendered = array();

		// Activation soft-fail notice.
		$notice = get_transient( 'cosmic_cache_notice' );
		if ( $notice ) {
			delete_transient( 'cosmic_cache_notice' );
			$code = (string) $notice;
			$this->echo_notice( $this->activation_type( $code ), $this->message_for( $code ) );
		}

		// One-shot admin tool notice (e.g. admin-bar purge PRG result).
		$tool_notice = get_transient( 'cosmic_cache_admin_notice' );
		if ( is_array( $tool_notice ) && ! empty( $tool_notice['message'] ) ) {
			delete_transient( 'cosmic_cache_admin_notice' );
			if ( 'error' === ( $tool_notice['type'] ?? '' ) ) {
				$this->echo_notice( 'error', (string) $tool_notice['message'], true );
			} else {
				$this->echo_notice( 'success', (string) $tool_notice['message'], true );
			}
		}

		// PHP version. Runtime check: PHPStan knows the *analysis* PHP, not the
		// WordPress host's — keep the guard for real-world installs.
		if ( version_compare( PHP_VERSION, '8.0', '<' ) ) { // @phpstan-ignore if.alwaysFalse
			$this->echo_notice( 'error', __( 'Cosmic Cache requires PHP 8.0 or newer.', 'cosmic-cache' ) );
		}

		// Multisite is single-site only for now.
		if ( ! \CosmicCache\Config::multisiteAllowed() ) {
			$this->echo_notice( 'error', __( 'Cosmic Cache does not yet support WordPress multisite. Caching is disabled on this network; define <code>COSMIC_CACHE_ALLOW_MULTISITE</code> to opt in (unsupported).', 'cosmic-cache' ) );
		}

		// Advanced-cache drop-in missing.
		$advanced = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( ! is_file( $advanced ) ) {
			$this->echo_notice( 'error', __( 'Cosmic Cache is active but the advanced-cache drop-in is missing. Deactivate and reactivate the plugin.', 'cosmic-cache' ) );
		} elseif ( ! defined( 'WP_CACHE' ) || ! WP_CACHE ) {
			$this->echo_notice( 'error', __( 'Cosmic Cache needs <code>WP_CACHE</code> defined as true in wp-config.php to serve the page cache.', 'cosmic-cache' ) );
		}

		// Cache dir writable.
		if ( ! is_dir( Config::cacheDir() ) || ! is_writable( Config::cacheDir() ) ) {
			$this->echo_notice( 'error', sprintf(
				/* translators: %s: cache directory. */
				__( 'Cosmic Cache cache directory is not writable: %s', 'cosmic-cache' ),
				'<code>' . esc_html( Config::cacheDir() ) . '</code>'
			) );
		}

		// Object-cache backend unavailable. On the Object Cache tab the inline
		// notice already explains a missing backend, so skip the duplicate.
		$settings         = Config::load();
		$object_cache_tab = isset( $_GET['page'], $_GET['tab'] )
			&& 'cosmic-cache' === $_GET['page']
			&& 'object-cache' === $_GET['tab'];
		if ( ! empty( $settings['object_cache_enabled'] ) ) {
			$backend   = (string) ( $settings['object_cache_backend'] ?? 'redis' );
			$available = \CosmicCache\ObjectCache\Status::available_backends();
			if ( ! in_array( $backend, $available, true ) && ! ( $object_cache_tab && ! $available ) ) {
				$this->echo_notice( 'error', sprintf(
					/* translators: %s: backend name. */
					__( 'Cosmic Cache object cache is enabled with backend %s, but that extension is not available or enabled.', 'cosmic-cache' ),
					'<code>' . esc_html( $backend ) . '</code>'
				) );
			}
		}

		// Non-Cosmic object-cache drop-in present.
		if ( \CosmicCache\ObjectCache\Status::dropin_exists() && ! \CosmicCache\ObjectCache\Status::dropin_is_cosmic() ) {
			$this->echo_notice( 'warning', __( 'A non-Cosmic object-cache drop-in is installed; Cosmic Cache will not overwrite it.', 'cosmic-cache' ) );
		}

		// Non-Cosmic advanced-cache drop-in present.
		$advanced_file = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( is_file( $advanced_file ) && ! self::advanced_cache_is_cosmic( $advanced_file ) ) {
			$this->echo_notice( 'warning', __( 'A non-Cosmic advanced-cache drop-in is installed; Cosmic Cache will not overwrite it.', 'cosmic-cache' ) );
		}

		// Write failures.
		$failures = (int) get_option( 'cosmic_cache_write_failures', 0 );
		if ( $failures > 0 ) {
			$formatted = number_format_i18n( $failures );
			if ( $failures >= 100 ) {
				$this->echo_notice( 'error', sprintf(
					/* translators: %s: number of failures. */
					_n(
						'Cosmic Cache had %s cache write failure — caching is effectively broken. Check disk space and permissions in the cache directory.',
						'Cosmic Cache had %s cache write failures — caching is effectively broken. Check disk space and permissions in the cache directory.',
						$failures,
						'cosmic-cache'
					),
					$formatted
				) );
			} else {
				$this->echo_notice( 'warning', sprintf(
					/* translators: 1: number of failures, 2: Tools tab URL. */
					_n(
						'Cosmic Cache had %1$s cache write failure. Check disk space and permissions. <a href="%2$s">Tools tab</a> for diagnostics.',
						'Cosmic Cache had %1$s cache write failures. Check disk space and permissions. <a href="%2$s">Tools tab</a> for diagnostics.',
						$failures,
						'cosmic-cache'
					),
					$formatted,
					esc_url( admin_url( 'options-general.php?page=cosmic-cache&tab=tools' ) )
				) );
			}
		}

		// Pasted critical CSS possibly stale (theme/plugin/customizer change).
		// Only nags when the feature is actually in use; saving a fresh
		// snippet clears the flag. Never disables anything (fail-open).
		if ( CriticalCSS::isStale()
			&& ! empty( $settings['critical_css_enabled'] )
			&& '' !== trim( (string) ( $settings['critical_css'] ?? '' ) ) ) {
			$this->echo_notice( 'warning', sprintf(
				/* translators: %s: link to the Optimization tab. */
				__( 'Your theme or plugins changed — the pasted Critical CSS may be stale (suboptimal paint, no breakage). <a href="%s">Regenerate it in the Optimization tab</a>, then save to clear this notice.', 'cosmic-cache' ),
				esc_url( admin_url( 'options-general.php?page=cosmic-cache&tab=optimization' ) )
			) );
		}
	}

	/**
	 * Does the advanced-cache drop-in carry our header marker? Reads only the
	 * bounded header chunk, never the whole inlined drop-in (F-19).
	 *
	 * @param string $path Absolute path to advanced-cache.php.
	 * @return bool
	 */
	public static function advanced_cache_is_cosmic( string $path ): bool {
		if ( '' === $path || ! is_file( $path ) ) {
			return false;
		}
		$handle = @fopen( $path, 'rb' );
		if ( false === $handle ) {
			return false;
		}
		$chunk = fread( $handle, self::ADVANCED_CACHE_HEADER_BYTES );
		fclose( $handle );
		return is_string( $chunk ) && false !== strpos( $chunk, 'Cosmic Cache — advanced-cache drop-in' );
	}

	/**
	 * Severity for an activation notice code: blocking failures are errors,
	 * compatibility warnings that leave a working choice are warnings (UI-M8).
	 *
	 * @param string $code
	 * @return string
	 */
	private function activation_type( string $code ): string {
		switch ( $code ) {
			case 'advanced_cache_foreign':
				return 'warning';
			case 'wp_content_readonly':
			case 'wp_config_readonly':
			case 'wp_cache_disabled':
			case 'wp_config_symlink':
			case 'config_write_failed':
			case 'cache_dir_unwritable':
			case 'object_cache_dropin_failed':
			case 'upgrade_regenerate_failed':
			case 'advanced_cache_write_failed':
				return 'error';
			default:
				return 'warning';
		}
	}

	/**
	 * Translate an activation notice code into a message.
	 *
	 * @param string $code
	 * @return string
	 */
	private function message_for( string $code ): string {
		switch ( $code ) {
			case 'wp_content_readonly':
				return __( 'Cosmic Cache could not write to wp-content. Cache is disabled.', 'cosmic-cache' );
			case 'wp_config_readonly':
				return __( 'Cosmic Cache could not add WP_CACHE to wp-config.php (not writable). The page cache is disabled until you add it manually.', 'cosmic-cache' );
			case 'wp_cache_disabled':
				return __( 'Cosmic Cache respects WP_CACHE defined as false in wp-config.php and did not modify it. Set it to true to enable the page cache.', 'cosmic-cache' );
			case 'wp_config_symlink':
				return __( 'Cosmic Cache will not modify a symlinked wp-config.php. Add define( \'WP_CACHE\', true ); manually to enable the page cache.', 'cosmic-cache' );
			case 'config_write_failed':
				return __( 'Cosmic Cache could not write its config file.', 'cosmic-cache' );
			case 'cache_dir_unwritable':
				return __( 'Cosmic Cache could not create its cache directory. Check permissions on wp-content/cache.', 'cosmic-cache' );
			case 'object_cache_dropin_failed':
				return __( 'Cosmic Cache could not write the object-cache drop-in. Check the backend extension and wp-content permissions, then reactivate.', 'cosmic-cache' );
			case 'upgrade_regenerate_failed':
				return __( 'Cosmic Cache could not regenerate its drop-ins after the update. Check wp-content permissions, then deactivate and reactivate.', 'cosmic-cache' );
			case 'advanced_cache_foreign':
				return __( 'Cosmic Cache found an existing advanced-cache.php it did not generate and left it untouched.', 'cosmic-cache' );
			case 'advanced_cache_write_failed':
				return __( 'Cosmic Cache could not write the advanced-cache.php drop-in (missing template or unwritable wp-content). Re-upload the complete plugin folder, then deactivate and reactivate.', 'cosmic-cache' );
			default:
				return __( 'Cosmic Cache needs attention.', 'cosmic-cache' );
		}
	}

	/**
	 * Print a WordPress admin notice with a translatable prefix and dedup
	 * identical messages within the same request (UI-M7, UI-M8).
	 *
	 * @param string $type        One of error, warning, success, info.
	 * @param string $message     Already-localized message (HTML allowed).
	 * @param bool   $dismissible Whether to show the WordPress dismiss button.
	 * @return void
	 */
	private function echo_notice( string $type, string $message, bool $dismissible = false ): void {
		$type = in_array( $type, array( 'error', 'warning', 'success', 'info' ), true ) ? $type : 'info';
		$key  = $type . '|' . $message;
		if ( isset( $this->rendered[ $key ] ) ) {
			return;
		}
		$this->rendered[ $key ] = true;
		$class                  = 'notice notice-' . $type . ( $dismissible ? ' is-dismissible' : '' );
		echo '<div class="' . esc_attr( $class ) . '"><p><strong>'
			. esc_html__( 'Cosmic Cache:', 'cosmic-cache' ) . '</strong> '
			. wp_kses_post( $message ) . '</p></div>';
	}
}
