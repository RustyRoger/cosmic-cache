<?php
/**
 * PHPUnit bootstrap for unit tests.
 *
 * Loads the composer autoloader and defines minimal WordPress function stubs
 * so pure-logic classes can be exercised WITHOUT booting WordPress (SPEC §17).
 *
 * @package cosmic-cache
 */

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/cosmic-tests/wp-content' );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/cosmic-tests/' );
}

// Fresh CI runners start with an empty /tmp: create the shared test roots so
// tests that write directly under ABSPATH/WP_CONTENT_DIR never depend on
// leftovers from an earlier local run.
foreach ( array( rtrim( ABSPATH, '/\\' ), WP_CONTENT_DIR ) as $cosmic_test_root ) {
	if ( ! is_dir( $cosmic_test_root ) ) {
		@mkdir( $cosmic_test_root, 0777, true );
	}
}
unset( $cosmic_test_root );

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '', $scheme = null ) {
		return 'https://example.com' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'is_ssl' ) ) {
	function is_ssl() {
		return false;
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return $url;
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return $text;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return $text;
	}
}

if ( ! function_exists( 'esc_textarea' ) ) {
	function esc_textarea( $text ) {
		return $text;
	}
}

if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $text ) {
		return $text;
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return $value;
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) ?? '';
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = null ) {
		return $text;
	}
}

if ( ! function_exists( '_e' ) ) {
	function _e( $text, $domain = null ) {
		echo $text;
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = null ) {
		return $text;
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = null ) {
		echo $text;
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( $text, $domain = null ) {
		return $text;
	}
}

if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $text, $domain = null ) {
		echo $text;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $tag, $callback ) {
		$store                 = &GLOBALS_filters_store();
		$store[ $tag ][] = $callback;
	}
}

if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $tag ) {
		$store = GLOBALS_filters_store();
		return ! empty( $store[ $tag ] );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value, ...$args ) {
		$store = GLOBALS_filters_store();
		foreach ( (array) ( $store[ $tag ] ?? array() ) as $callback ) {
			$value = call_user_func_array( $callback, array_merge( array( $value ), $args ) );
		}
		return $value;
	}
}

if ( ! function_exists( 'GLOBALS_filters_store' ) ) {
	/**
	 * Filter storage in function-static state rather than $GLOBALS, so it is
	 * never serialized when PHPUnit spawns a separate-process test (closures
	 * cannot be serialized). Returns by reference so callers can mutate the
	 * static array in place.
	 *
	 * @return array<string,array>
	 */
	function &GLOBALS_filters_store() {
		static $filters = array();
		return $filters;
	}
}

if ( ! function_exists( 'GLOBALS_filters_clear' ) ) {
	/**
	 * Drop every registered filter. Called in test setUp so closures from one
	 * test never leak into the next (the static store survives within a
	 * process).
	 */
	function GLOBALS_filters_clear() {
		$store = &GLOBALS_filters_store();
		$store = array();
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		$store = &GLOBALS_actions_store();
		$store[ $tag ][] = array(
			'callback'      => $callback,
			'priority'      => (int) $priority,
			'accepted_args' => (int) $accepted_args,
		);
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $tag, ...$args ) {
		$store = GLOBALS_actions_store();
		$hooks = $store[ $tag ] ?? array();
		usort(
			$hooks,
			static function ( $a, $b ) {
				return $a['priority'] <=> $b['priority'];
			}
		);
		foreach ( $hooks as $hook ) {
			call_user_func_array( $hook['callback'], array_slice( $args, 0, max( 0, $hook['accepted_args'] ) ) );
		}
	}
}

if ( ! function_exists( 'did_action' ) ) {
	function did_action( $tag ) {
		return (int) ( $GLOBALS['cosmic_test_did_action'][ $tag ] ?? 0 );
	}
}

if ( ! function_exists( 'GLOBALS_actions_store' ) ) {
	/**
	 * Action storage in function-static state (same rationale as filters).
	 *
	 * @return array<string,array>
	 */
	function &GLOBALS_actions_store() {
		static $actions = array();
		return $actions;
	}
}

if ( ! function_exists( 'GLOBALS_actions_clear' ) ) {
	function GLOBALS_actions_clear() {
		$store = &GLOBALS_actions_store();
		$store = array();
	}
}

if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return (bool) ( $GLOBALS['cosmic_test_is_admin'] ?? false );
	}
}

if ( ! function_exists( 'wp_installing' ) ) {
	function wp_installing() {
		return (bool) ( $GLOBALS['cosmic_test_wp_installing'] ?? false );
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap ) {
		return (bool) ( $GLOBALS['cosmic_test_user_can'] ?? true );
	}
}

if ( ! function_exists( 'add_settings_error' ) ) {
	function add_settings_error( $setting, $code, $message, $type = 'error' ) {
		$GLOBALS['cosmic_test_settings_errors'][] = array(
			'setting' => (string) $setting,
			'code'    => (string) $code,
			'message' => (string) $message,
			'type'    => (string) $type,
		);
	}
}

if ( ! function_exists( 'get_settings_errors' ) ) {
	function get_settings_errors( $setting = '', $sanitize = false ) {
		$errors = isset( $GLOBALS['cosmic_test_settings_errors'] ) ? (array) $GLOBALS['cosmic_test_settings_errors'] : array();
		if ( '' === $setting ) {
			return $errors;
		}
		return array_values(
			array_filter(
				$errors,
				static function ( $error ) use ( $setting ) {
					return isset( $error['setting'] ) && $setting === $error['setting'];
				}
			)
		);
	}
}

if ( ! function_exists( 'settings_errors' ) ) {
	function settings_errors( $setting = '', $sanitize = false, $hide_on_update = false ) {
		foreach ( get_settings_errors( $setting ) as $error ) {
			echo '<div class="notice notice-' . esc_attr( (string) ( $error['type'] ?? 'error' ) ) . '"><p>'
				. (string) ( $error['message'] ?? '' ) . '</p></div>';
		}
	}
}

if ( ! function_exists( 'load_plugin_textdomain' ) ) {
	function load_plugin_textdomain( $domain, $deprecated = false, $plugin_rel_path = false ) {
		return true;
	}
}

if ( ! function_exists( 'plugin_basename' ) ) {
	function plugin_basename( $file ) {
		return basename( (string) $file );
	}
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook ) {
		return $GLOBALS['cosmic_test_cron'][ $hook ] ?? false;
	}
}

if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook ) {
		$GLOBALS['cosmic_test_cron'][ $hook ] = $timestamp;
		return true;
	}
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook ) {
		unset( $GLOBALS['cosmic_test_cron'][ $hook ] );
		return true;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default = false ) {
		$store = isset( $GLOBALS['cosmic_test_options'] ) ? $GLOBALS['cosmic_test_options'] : array();
		return isset( $store[ $option ] ) ? $store[ $option ] : $default;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $option, $value, $autoload = null ) {
		$store  = isset( $GLOBALS['cosmic_test_options'] ) ? $GLOBALS['cosmic_test_options'] : array();
		$exists = array_key_exists( $option, $store );
		$old    = $exists ? $store[ $option ] : false;
		$value  = apply_filters( "pre_update_option_{$option}", $value, $old, $option );
		if ( $exists && $old === $value ) {
			return false;
		}
		$GLOBALS['cosmic_test_options'][ $option ] = $value;
		if ( $exists ) {
			do_action( "update_option_{$option}", $old, $value, $option );
		} else {
			do_action( "add_option_{$option}", $option, $value );
			do_action( 'added_option', $option, $value );
		}
		return true;
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $option ) {
		unset( $GLOBALS['cosmic_test_options'][ $option ] );
		return true;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ) {
		$GLOBALS['cosmic_test_transients'][ $key ] = $value;
		return true;
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return isset( $GLOBALS['cosmic_test_transients'][ $key ] ) ? $GLOBALS['cosmic_test_transients'][ $key ] : false;
	}
}

if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		unset( $GLOBALS['cosmic_test_transients'][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return (int) ( $GLOBALS['cosmic_test_current_blog_id'] ?? 1 );
	}
}

if ( ! function_exists( 'get_sites' ) ) {
	function get_sites( $args = array() ) {
		return $GLOBALS['cosmic_test_sites'] ?? array();
	}
}

if ( ! function_exists( 'switch_to_blog' ) ) {
	function switch_to_blog( $blog_id ) {
		$GLOBALS['cosmic_test_switched_blogs'][] = (int) $blog_id;
		$GLOBALS['cosmic_test_current_blog_id']  = (int) $blog_id;
		return true;
	}
}

if ( ! function_exists( 'restore_current_blog' ) ) {
	function restore_current_blog() {
		$GLOBALS['cosmic_test_current_blog_id'] = 1;
		return true;
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['cosmic_test_multisite'] );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) ( $GLOBALS['cosmic_test_user_id'] ?? 0 );
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		return new WP_Error( 'http', 'not available in unit tests' );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return '';
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return 0;
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public function __construct( $code = '', $message = '' ) {
			$this->code = $code;
		}
	}
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

/*
 * Minimal in-memory APCu test double. Disabled by default (apcu_enabled()
 * returns false) so tests that expect APCu to be unavailable stay accurate;
 * tests that exercise the APCu path set $GLOBALS['cosmic_test_apcu_enabled'].
 *
 * When the real ext-apcu is loaded these stubs are skipped by the
 * function_exists guards below and the $GLOBALS flags have no effect; tests
 * that depend on the fake store check cosmic_test_has_apcu_stub() and skip.
 */
if ( ! defined( 'COSMIC_TEST_APCU_STUB' ) ) {
	define( 'COSMIC_TEST_APCU_STUB', ! function_exists( 'apcu_enabled' ) );
}

if ( ! function_exists( 'cosmic_test_has_apcu_stub' ) ) {
	function cosmic_test_has_apcu_stub(): bool {
		return defined( 'COSMIC_TEST_APCU_STUB' ) && COSMIC_TEST_APCU_STUB;
	}
}

if ( ! function_exists( 'cosmic_test_has_redis_stub' ) ) {
	function cosmic_test_has_redis_stub(): bool {
		return ! extension_loaded( 'redis' ) && ! class_exists( 'Redis', false );
	}
}

if ( ! function_exists( 'apcu_enabled' ) ) {
	function apcu_enabled() {
		return ! empty( $GLOBALS['cosmic_test_apcu_enabled'] );
	}
}

if ( ! function_exists( 'apcu_fetch' ) ) {
	function apcu_fetch( $key, &$success = null ) {
		$success = false;
		if ( ! apcu_enabled() ) {
			return false;
		}
		$store = isset( $GLOBALS['cosmic_test_apcu_store'] ) ? $GLOBALS['cosmic_test_apcu_store'] : array();
		if ( ! isset( $store[ $key ] ) ) {
			return false;
		}
		if ( $store[ $key ]['expire'] > 0 && time() > $store[ $key ]['expire'] ) {
			unset( $GLOBALS['cosmic_test_apcu_store'][ $key ] );
			return false;
		}
		$success = true;
		return $store[ $key ]['value'];
	}
}

if ( ! function_exists( 'apcu_store' ) ) {
	function apcu_store( $key, $var, $ttl = 0 ) {
		if ( ! apcu_enabled() ) {
			return false;
		}
		if ( ! isset( $GLOBALS['cosmic_test_apcu_store'] ) || ! is_array( $GLOBALS['cosmic_test_apcu_store'] ) ) {
			$GLOBALS['cosmic_test_apcu_store'] = array();
		}
		$GLOBALS['cosmic_test_apcu_store'][ $key ] = array(
			'value'  => $var,
			'expire' => $ttl > 0 ? time() + (int) $ttl : 0,
		);
		if ( ! isset( $GLOBALS['cosmic_test_apcu_ttls'] ) || ! is_array( $GLOBALS['cosmic_test_apcu_ttls'] ) ) {
			$GLOBALS['cosmic_test_apcu_ttls'] = array();
		}
		$GLOBALS['cosmic_test_apcu_ttls'][ $key ] = (int) $ttl;
		return true;
	}
}

if ( ! function_exists( 'apcu_add' ) ) {
	function apcu_add( $key, $var, $ttl = 0 ) {
		if ( ! apcu_enabled() ) {
			return false;
		}
		if ( apcu_exists( $key ) ) {
			return false;
		}
		return apcu_store( $key, $var, $ttl );
	}
}

if ( ! function_exists( 'apcu_exists' ) ) {
	function apcu_exists( $key ) {
		if ( ! apcu_enabled() ) {
			return false;
		}
		$store = isset( $GLOBALS['cosmic_test_apcu_store'] ) ? $GLOBALS['cosmic_test_apcu_store'] : array();
		if ( ! isset( $store[ $key ] ) ) {
			return false;
		}
		if ( $store[ $key ]['expire'] > 0 && time() > $store[ $key ]['expire'] ) {
			unset( $GLOBALS['cosmic_test_apcu_store'][ $key ] );
			return false;
		}
		return true;
	}
}

if ( ! function_exists( 'apcu_delete' ) ) {
	function apcu_delete( $key ) {
		if ( ! apcu_enabled() || ! apcu_exists( $key ) ) {
			return false;
		}
		unset( $GLOBALS['cosmic_test_apcu_store'][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'apcu_cache_info' ) ) {
	function apcu_cache_info( $limited = false ) {
		$list = array();
		if ( apcu_enabled() && isset( $GLOBALS['cosmic_test_apcu_store'] ) && is_array( $GLOBALS['cosmic_test_apcu_store'] ) ) {
			foreach ( array_keys( $GLOBALS['cosmic_test_apcu_store'] ) as $key ) {
				if ( apcu_exists( $key ) ) {
					$list[] = array( 'info' => $key );
				}
			}
		}
		return array( 'cache_list' => $list );
	}
}

if ( ! function_exists( 'apcu_key_info' ) ) {
	function apcu_key_info( $key ) {
		if ( ! apcu_exists( $key ) ) {
			return false;
		}
		$entry = $GLOBALS['cosmic_test_apcu_store'][ $key ];
		return array( 'ttl' => $entry['expire'] > 0 ? max( 0, $entry['expire'] - time() ) : 0 );
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.com/wp-admin/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() {
		return (bool) ( $GLOBALS['cosmic_test_user_logged_in'] ?? false );
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) {
		$action = (string) $action;
		if ( isset( $GLOBALS['cosmic_test_nonces'][ $action ] ) ) {
			return (string) $GLOBALS['cosmic_test_nonces'][ $action ];
		}
		return 'nonce-' . sanitize_key( $action );
	}
}

if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( $nonce, $action = -1 ) {
		$action = (string) $action;
		if ( isset( $GLOBALS['cosmic_test_nonces'][ $action ] ) ) {
			return hash_equals( (string) $GLOBALS['cosmic_test_nonces'][ $action ], (string) $nonce ) ? 1 : false;
		}
		return hash_equals( wp_create_nonce( $action ), (string) $nonce ) ? 1 : false;
	}
}

if ( ! class_exists( 'CosmicRedirectException' ) ) {
	class CosmicRedirectException extends \Exception {
		/** @var string */
		public $location;
		/** @var int */
		public $status;
		public function __construct( string $location, int $status = 302 ) {
			parent::__construct( $location );
			$this->location = $location;
			$this->status   = $status;
		}
	}
}

if ( ! function_exists( 'wp_safe_redirect' ) ) {
	function wp_safe_redirect( $location, $status = 302, $x_redirect_by = 'WordPress' ) {
		throw new CosmicRedirectException( (string) $location, (int) $status );
	}
}

if ( ! function_exists( 'wp_get_referer' ) ) {
	function wp_get_referer() {
		return $GLOBALS['cosmic_test_referer'] ?? false;
	}
}

if ( ! class_exists( 'CosmicWpDieException' ) ) {
	class CosmicWpDieException extends \Exception {
		/** @var string */
		public $message_text;
		/** @var array<string,mixed> */
		public $args;
		public function __construct( string $message_text, array $args = array() ) {
			parent::__construct( $message_text );
			$this->message_text = $message_text;
			$this->args         = $args;
		}
	}
}

if ( ! function_exists( 'wp_die' ) ) {
	function wp_die( $message = '', $title = '', $args = array() ) {
		throw new CosmicWpDieException( (string) $message, is_array( $args ) ? $args : array() );
	}
}

if ( ! class_exists( 'CosmicJsonResponseException' ) ) {
	class CosmicJsonResponseException extends \Exception {
		/** @var bool */
		public $success;
		/** @var mixed */
		public $data;
		/** @var int */
		public $status;
		public function __construct( bool $success, $data, int $status ) {
			parent::__construct( 'json response' );
			$this->success = $success;
			$this->data    = $data;
			$this->status  = $status;
		}
	}
}

if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success( $data = null, $status_code = 200 ) {
		throw new CosmicJsonResponseException( true, $data, (int) $status_code );
	}
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error( $data = null, $status_code = 200 ) {
		throw new CosmicJsonResponseException( false, $data, (int) $status_code );
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data ) {
		return (string) json_encode( $data );
	}
}

if ( ! function_exists( 'esc_js' ) ) {
	function esc_js( $text ) {
		return $text;
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, (int) $decimals );
	}
}

if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $number, $domain = null ) {
		return 1 === (int) $number ? $single : $plural;
	}
}

if ( ! function_exists( 'plugins_url' ) ) {
	function plugins_url( $path = '', $plugin = '' ) {
		return 'https://example.com/wp-content/plugins/cosmic-cache/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false ) {
		$GLOBALS['cosmic_test_enqueued_style'][ $handle ] = $src;
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $footer = false ) {
		$GLOBALS['cosmic_test_enqueued_script'][ $handle ] = $src;
	}
}

if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( $handle, $object_name, $l10n ) {
		$GLOBALS['cosmic_test_localized'][ $handle ][ $object_name ] = $l10n;
	}
}

if ( ! function_exists( 'settings_fields' ) ) {
	function settings_fields( $group ) {
		echo '<input type="hidden" name="option_page" value="' . esc_attr( (string) $group ) . '" />';
	}
}

if ( ! function_exists( 'submit_button' ) ) {
	function submit_button( $text = null ) {
		echo '<button type="submit" class="button button-primary">Save Changes</button>';
	}
}

if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $args, $value = null, $url = null ) {
		if ( is_array( $args ) ) {
			$params = $args;
			$url    = (string) $value;
		} else {
			$params = array( $args => $value );
			$url    = (string) $url;
		}
		$fragment = '';
		$hash     = strpos( $url, '#' );
		if ( false !== $hash ) {
			$fragment = substr( $url, $hash );
			$url      = substr( $url, 0, $hash );
		}
		$sep   = false === strpos( $url, '?' ) ? '?' : '&';
		$parts = array();
		foreach ( $params as $key => $val ) {
			if ( null === $val || false === $val ) {
				continue;
			}
			$parts[] = rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $val );
		}
		return $url . ( $parts ? $sep . implode( '&', $parts ) : '' ) . $fragment;
	}
}
