<?php
/**
 * Container: wiring, activation/deactivation, drop-in generation.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache;

final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Plugin directory (absolute, no trailing slash).
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Cache\PageCache
	 *
	 * @var Cache\PageCache|null
	 */
	private $page_cache;

	/**
	 * Cache\Purger
	 *
	 * @var Cache\Purger|null
	 */
	private $purger;

	/**
	 * Reentrancy guard for option-save side effects.
	 *
	 * @var bool
	 */
	private $syncing_settings = false;

	/**
	 * Get the singleton.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->dir = dirname( __DIR__ );
	}

	/**
	 * Run on activation (SPEC §7.1 step 1).
	 *
	 * @return void
	 */
	public function activate(): void {
		if ( ! is_dir( WP_CONTENT_DIR ) || ! is_writable( WP_CONTENT_DIR ) ) {
			set_transient( 'cosmic_cache_notice', 'wp_content_readonly', 300 );
			return;
		}

		if ( ! Config::ensureCacheDir() ) {
			set_transient( 'cosmic_cache_notice', 'cache_dir_unwritable', 300 );
			return;
		}

		$config_file   = Config::configFile();
		$config_before = is_file( $config_file ) ? @file_get_contents( $config_file ) : null;

		if ( ! Config::compile() ) {
			set_transient( 'cosmic_cache_notice', 'config_write_failed', 300 );
			return;
		}

		if ( ! $this->write_advanced_cache() ) {
			$this->rollback_activation( $config_file, $config_before, false, false );
			return;
		}

		// Browser caching for static assets (versioned ?ver= URLs keep a long
		// TTL safe). Writes the block straight into the root .htaccess.
		Config::installBrowserCache();

		$settings = Config::load();
		$object_dropin_written = false;
		if ( ! empty( $settings['object_cache_enabled'] ) ) {
			if ( ! ObjectCache\DropInGenerator::generate( $settings ) ) {
				set_transient( 'cosmic_cache_notice', 'object_cache_dropin_failed', 300 );
				$this->rollback_activation( $config_file, $config_before, true, false );
				ObjectCache\DropInGenerator::remove_if_cosmic();
				return;
			}
			$object_dropin_written = true;
		}

		$wp_cache_state = $this->wp_cache_state();
		$added          = false;
		if ( 'absent' === $wp_cache_state ) {
			$config_path = $this->find_wp_config();
			if ( null !== $config_path && is_link( $config_path ) ) {
				set_transient( 'cosmic_cache_notice', 'wp_config_symlink', 300 );
				$this->rollback_activation( $config_file, $config_before, true, $object_dropin_written );
				return;
			}
			if ( ! $this->enable_wp_cache() ) {
				set_transient( 'cosmic_cache_notice', 'wp_config_readonly', 300 );
				$this->rollback_activation( $config_file, $config_before, true, $object_dropin_written );
				return;
			}
			$added = true;
		} elseif ( 'false' === $wp_cache_state ) {
			// Operator explicitly disabled WP_CACHE: never override it.
			set_transient( 'cosmic_cache_notice', 'wp_cache_disabled', 300 );
		}

		update_option( 'cosmic_cache_owns_wp_cache', $added ? 1 : 0, false );

		if ( ! wp_next_scheduled( 'cosmic_cache_cleanup' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'cosmic_cache_cleanup' );
		}

		// Set schema/version only after every artifact was created successfully.
		Config::updateSchemaVersion( Config::SCHEMA_VERSION );
		Config::updatePluginVersion( Config::version() );
	}

	/**
	 * Undo the artifacts written during a failed activation.
	 *
	 * @param string       $config_file      Compiled config path.
	 * @param string|false|null $config_before Previous compiled config contents (null when absent).
	 * @param bool         $browser_cache    Whether installBrowserCache() ran.
	 * @param bool         $object_dropin    Whether an object-cache drop-in was generated.
	 * @return void
	 */
	private function rollback_activation( string $config_file, $config_before, bool $browser_cache, bool $object_dropin ): void {
		$advanced = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( is_file( $advanced ) && ! is_link( $advanced ) && $this->advanced_dropin_is_cosmic() ) {
			@unlink( $advanced );
		}
		if ( $object_dropin ) {
			ObjectCache\DropInGenerator::remove_if_cosmic();
		}
		if ( $browser_cache ) {
			Config::removeBrowserCache();
		}
		if ( null === $config_before ) {
			@unlink( $config_file );
		} elseif ( is_string( $config_before ) ) {
			@file_put_contents( $config_file, $config_before, LOCK_EX );
		}
	}

	/**
	 * Run on deactivation: restore drop-ins and remove own cache files.
	 *
	 * @return void
	 */
	public function deactivate(): void {
		$advanced = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( is_file( $advanced ) && ! is_link( $advanced ) && $this->advanced_dropin_is_cosmic() ) {
			@unlink( $advanced );
		}

		$object = WP_CONTENT_DIR . '/object-cache.php';
		if ( ! is_link( $object ) ) {
			// Drop the persistent object-cache namespace before removing the
			// drop-in so no orphaned keys survive deactivation (OC-7).
			\CosmicCache\ObjectCache\DropInGenerator::flush_active( Config::load() );
		}
		if ( is_file( $object ) && ! is_link( $object ) && \CosmicCache\ObjectCache\Status::dropin_is_cosmic() ) {
			@unlink( $object );
		}

		if ( get_option( 'cosmic_cache_owns_wp_cache' ) ) {
			$this->disable_wp_cache();
		}

		// Strip the browser-caching block we may have added to the root
		// .htaccess so deactivation leaves the site as it was found.
		\CosmicCache\Config::removeBrowserCache();

		if ( wp_next_scheduled( 'cosmic_cache_cleanup' ) ) {
			wp_clear_scheduled_hook( 'cosmic_cache_cleanup' );
		}
		if ( wp_next_scheduled( 'cosmic_cache_preload' ) ) {
			wp_clear_scheduled_hook( 'cosmic_cache_preload' );
		}
		if ( wp_next_scheduled( 'cosmic_cache_preload_drain' ) ) {
			wp_clear_scheduled_hook( 'cosmic_cache_preload_drain' );
		}

		// Remove only our own cache files.
		$dir = Config::cacheDir();
		if ( is_dir( $dir ) ) {
			$this->delete_tree( $dir );
		}
	}

	/**
	 * Wire up hooks (runs on plugins_loaded).
	 *
	 * @return void
	 */
	public function boot(): void {
		load_plugin_textdomain( 'cosmic-cache', false, dirname( plugin_basename( $this->dir . '/cosmic-cache.php' ) ) . '/languages' );

		// Run schema/plugin upgrades in admin, WP-CLI and cron contexts, so a
		// plugin update rebuilds stale advanced-cache/config/object drop-ins.
		if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
			Config::upgrade();
		}

		$this->page_cache = new Cache\PageCache();
		$this->purger     = new Cache\Purger();

		// Settings lifecycle must run in every context (admin, WP-CLI, cron,
		// REST, scripts), not only when the admin page happens to be loaded.
		add_action( 'add_option_' . Config::OPTION_KEY, array( $this, 'on_option_added' ), 10, 2 );
		add_action( 'update_option_' . Config::OPTION_KEY, array( $this, 'on_option_updated' ), 10, 3 );
		add_filter( 'pre_update_option_' . Config::OPTION_KEY, array( $this, 'strip_default_settings' ), 10, 3 );

		// Invalidation hooks must reach every save path: admin, cron, CLI,
		// REST (block editor), XML-RPC and the front end (e.g. comment posts).
		// The hooks only fire on the underlying events and are no-ops on an
		// ordinary front-end GET, so registering them unconditionally is safe.
		$this->purger->register_hooks();
		$this->purger->register_admin_bar();

		// Front end: capture the rendered page.
		add_action( 'template_redirect', array( $this->page_cache, 'maybe_start_buffer' ), 0 );

		// Cron: TTL cleanup + preloader.
		add_action( 'cosmic_cache_cleanup', array( $this, 'run_cleanup' ) );
		add_action( 'cosmic_cache_preload', array( $this, 'run_preload' ) );
		add_action( 'cosmic_cache_preload_drain', array( $this, 'run_preload' ) );
		$this->schedule_cron();

		$this->register_optimization();
		$this->register_integrations();

		if ( is_admin() ) {
			new Admin\SettingsPage();
			new Admin\PurgeController();
			new Admin\Notice();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'cosmic', Cli\Command::class );
		}
	}

	/**
	 * Persist only user overrides in the option: defaults are resolved at
	 * load/compile time, so future plugin default changes are not masked by a
	 * stored full defaults snapshot.
	 *
	 * Before allowing a changed value through, compile the candidate runtime
	 * config. If that fails (unwritable cache root, symlinked cache root),
	 * keep the previous stored value so the option never diverges from
	 * `config.php`; the admin save flow surfaces the error via settings errors
	 * instead of claiming "Settings saved" (F-01).
	 *
	 * List defaults are extended by the stored overlay (Config::merge()).
	 *
	 * @param mixed $value     New full sanitized settings.
	 * @param mixed $old_value Previous stored value.
	 * @param mixed $option    Option name.
	 * @return mixed Stripped overrides on success, previous value on failure.
	 */
	public function strip_default_settings( $value, $old_value = array(), $option = '' ) {
		if ( ! is_array( $value ) ) {
			return $old_value;
		}

		$defaults = Config::defaults();
		$stored   = array();
		foreach ( $defaults as $key => $default ) {
			if ( ! array_key_exists( $key, $value ) ) {
				continue;
			}
			$current = $value[ $key ];
			if ( is_array( $default ) && is_array( $current ) ) {
				$extra = array_values( array_diff( $current, $default ) );
				if ( $extra ) {
					$stored[ $key ] = $extra;
				}
			} elseif ( $current !== $default ) {
				$stored[ $key ] = $current;
			}
		}

		if ( $stored === $old_value ) {
			return $stored;
		}

		$candidate = array_merge( Config::loadWithoutIntegrations(), $value );
		if ( ! Config::compile( $candidate ) ) {
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error(
					Config::OPTION_KEY,
					'cosmic_cache_config_write_failed',
					__( 'Cosmic Cache could not write its runtime config file, so the settings were not saved. Check the cache directory permissions and try again.', 'cosmic-cache' ),
					'error'
				);
			}
			if ( function_exists( 'set_transient' ) ) {
				set_transient( 'cosmic_cache_notice', 'config_write_failed', 300 );
			}
			return $old_value;
		}

		return $stored;
	}

	/**
	 * Settings option first created (add_option_*): run the same lifecycle as
	 * an update, with defaults as the previous value.
	 *
	 * @param string $option
	 * @param mixed  $value
	 * @return void
	 */
	public function on_option_added( $option, $value ): void {
		$this->sync_settings( Config::defaults(), is_array( $value ) ? $value : array() );
	}

	/**
	 * Settings option updated (update_option_*): compile + synchronize every
	 * derived artifact and invalidate what changed.
	 *
	 * @param mixed  $old_value
	 * @param mixed  $value
	 * @param string $option
	 * @return void
	 */
	public function on_option_updated( $old_value, $value, $option ): void {
		$this->sync_settings(
			is_array( $old_value ) ? $old_value : array(),
			is_array( $value ) ? $value : array()
		);
	}

	/**
	 * Compile + synchronize all settings side effects. Safe to call in
	 * non-admin contexts (WP-CLI, cron, scripts) and reentrancy-guarded.
	 *
	 * @param array<string,mixed> $old Previous raw option value.
	 * @param array<string,mixed> $new New raw option value.
	 * @return bool Whether the runtime config was written.
	 */
	public function sync_settings( array $old, array $new ): bool {
		if ( $this->syncing_settings ) {
			return false;
		}
		$this->syncing_settings = true;

		try {
			$settings = Config::load();
			$compiled = Config::compile();
			if ( ! $compiled ) {
				set_transient( 'cosmic_cache_notice', 'config_write_failed', 300 );
			}

			// Browser-caching block follows the effective enabled flag.
			if ( ! empty( $settings['enabled'] ) ) {
				Config::installBrowserCache();
			} else {
				Config::removeBrowserCache();
			}

			$changed = false;
			foreach ( Admin\SettingsPage::html_purge_keys() as $key ) {
				if ( $this->setting_changed( $key, $old, $new ) ) {
					$changed = true;
					break;
				}
			}
			if ( $changed && self::booted() ) {
				$this->purger->purge_all();
			}

			// Fresh critical CSS pasted: clear stale flag and record provenance.
			$critical_changed = false;
			foreach ( Admin\SettingsPage::critical_keys() as $key ) {
				if ( $this->setting_changed( $key, $old, $new ) ) {
					$critical_changed = true;
					break;
				}
			}
			if ( $critical_changed ) {
				Optimization\CriticalCSS::clearStale();
				Optimization\CriticalCSS::recordMeta( (string) ( $settings['critical_css'] ?? '' ) );
			}

			// Object-cache drop-in lifecycle.
			if ( ! ObjectCache\DropInGenerator::generate( $settings ) && ! empty( $settings['object_cache_enabled'] ) ) {
				set_transient( 'cosmic_cache_notice', 'object_cache_dropin_failed', 300 );
			}

			// Preload cron (reschedule when its interval changes).
			$interval_changed = $this->setting_changed( 'preload_interval', $old, $new );
			$this->sync_preload_cron( $settings, $interval_changed );

			return $compiled;
		} finally {
			$this->syncing_settings = false;
		}
	}

	/**
	 * Compare a setting key, falling back to its default when absent.
	 *
	 * @param string              $key
	 * @param array<string,mixed> $old
	 * @param array<string,mixed> $new
	 * @return bool
	 */
	private function setting_changed( string $key, array $old, array $new ): bool {
		$defaults = Config::defaults();
		$old_val  = array_key_exists( $key, $old ) ? $old[ $key ] : ( $defaults[ $key ] ?? null );
		$new_val  = array_key_exists( $key, $new ) ? $new[ $key ] : ( $defaults[ $key ] ?? null );
		return $old_val !== $new_val;
	}

	/**
	 * Keep the preload cron event aligned with the settings.
	 *
	 * @param array<string,mixed> $settings
	 * @param bool                $reschedule Force a new timestamp/interval.
	 * @return void
	 */
	private function sync_preload_cron( array $settings, bool $reschedule = false ): void {
		$interval = max( 60, (int) ( $settings['preload_interval'] ?? 86400 ) );

		if ( ! empty( $settings['preload_enabled'] ) ) {
			if ( ! wp_next_scheduled( 'cosmic_cache_preload' ) || $reschedule ) {
				if ( wp_next_scheduled( 'cosmic_cache_preload' ) ) {
					wp_clear_scheduled_hook( 'cosmic_cache_preload' );
				}
				wp_schedule_event( time() + $interval, 'cosmic_preload_cron', 'cosmic_cache_preload' );
			}
		} else {
			if ( wp_next_scheduled( 'cosmic_cache_preload' ) ) {
				wp_clear_scheduled_hook( 'cosmic_cache_preload' );
			}
			if ( wp_next_scheduled( 'cosmic_cache_preload_drain' ) ) {
				wp_clear_scheduled_hook( 'cosmic_cache_preload_drain' );
			}
		}
	}

	/**
	 * Schedule preload cron when enabled.
	 *
	 * @return void
	 */
	private function schedule_cron(): void {
		// Register the custom interval before scheduling, and resolve it
		// dynamically so a changed setting takes effect without a reload.
		add_filter(
			'cron_schedules',
			static function ( $schedules ) {
				$current = Config::runtime();
				$interval = max( 60, (int) $current['preload_interval'] );
				$schedules['cosmic_preload_cron'] = array(
					'interval' => $interval,
					'display'  => __( 'Cosmic Cache preload', 'cosmic-cache' ),
				);
				return $schedules;
			}
		);

		$this->sync_preload_cron( Config::runtime() );
	}

	/**
	 * GC callback.
	 *
	 * @return void
	 */
	public function run_cleanup(): void {
		$settings = Config::runtime();
		Cache\Storage\Disk::gc( $settings );
	}

	/**
	 * Preload callback.
	 *
	 * @return void
	 */
	public function run_preload(): void {
		$settings  = Config::runtime();
		$preloader = new Cache\Preloader( $settings );
		$preloader->run();
	}

	/**
	 * Register the optimization pipeline stages (SPEC §9).
	 *
	 * @return void
	 */
	private function register_optimization(): void {
		$cleanup   = new Optimization\Cleanup();
		$combine   = new Optimization\Combine();
		$critical  = new Optimization\CriticalCSS();
		$minify    = new Optimization\Minify();
		$defer     = new Optimization\DeferJS();
		$lazyload  = new Optimization\LazyLoad();
		$cdn       = new Cdn\Cdn();

		add_filter( 'cosmic_cache_html_stage_cleanup', array( $cleanup, 'process' ), 10, 2 );
		add_filter( 'cosmic_cache_html_stage_combine', array( $combine, 'process' ), 10, 2 );
		add_filter( 'cosmic_cache_html_stage_criticalcss', array( $critical, 'process' ), 10, 2 );
		add_filter( 'cosmic_cache_html_stage_minify', array( $minify, 'process' ), 10, 2 );
		add_filter( 'cosmic_cache_html_stage_defer', array( $defer, 'process' ), 10, 2 );
		add_filter( 'cosmic_cache_html_stage_lazyload', array( $lazyload, 'process' ), 10, 2 );
		add_filter( 'cosmic_cache_html_stage_cdn', array( $cdn, 'process' ), 10, 2 );
	}

	/**
	 * Register integrations through the pluggable filter.
	 *
	 * @return void
	 */
	private function register_integrations(): void {
		$integrations = apply_filters(
			'cosmic_cache_integrations',
			array(
				'woocommerce' => Integration\WooCommerce::class,
				'elementor'   => Integration\Elementor::class,
				'wpml'        => Integration\WPML::class,
			)
		);

		foreach ( (array) $integrations as $integration ) {
			if ( is_string( $integration ) && class_exists( $integration ) ) {
				new $integration();
			}
		}
	}

	/**
	 * Whether the plugin booted (wiring + services ready). Lets settings-time
	 * helpers (e.g. CriticalCSS::applyDraft) purge safely in contexts where
	 * boot() never ran, such as unit tests.
	 *
	 * @return bool
	 */
	public static function booted(): bool {
		return null !== self::$instance && null !== self::$instance->purger;
	}

	/**
	 * Accessors for tests and CLI.
	 *
	 * @return Cache\PageCache
	 */
	public function page_cache(): Cache\PageCache {
		return $this->page_cache;
	}

	/**
	 * Accessors for tests and CLI.
	 *
	 * @return Cache\Purger
	 */
	public function purger(): Cache\Purger {
		return $this->purger;
	}

	/**
	 * Generate wp-content/advanced-cache.php by inlining the hot-path sources
	 * (Vary, Bypass, Serve) into the drop-in template. The drop-in is then
	 * fully self-contained.
	 *
	 * @return bool
	 */
	public function write_advanced_cache(): bool {
		// Suppressed reads: a missing template (e.g. incomplete upload) must
		// fail cleanly with an admin notice, never with "unexpected output"
		// warnings during activation.
		$template = @file_get_contents( $this->dir . '/dropins/advanced-cache.php' );
		if ( false === $template ) {
			if ( function_exists( 'set_transient' ) ) {
				set_transient( 'cosmic_cache_notice', 'advanced_cache_write_failed', 300 );
			}
			return false;
		}

		$replacements = array(
			'/* COSMIC_SRC_VARY */'   => $this->source( $this->dir . '/src/Cache/Vary.php' ),
			'/* COSMIC_SRC_BYPASS */' => $this->source( $this->dir . '/src/Cache/Bypass.php' ),
			'/* COSMIC_SRC_SERVE */'  => $this->source( $this->dir . '/src/Cache/Serve.php' ),
		);

		$dropin = str_replace( array_keys( $replacements ), array_values( $replacements ), $template );

		$target = WP_CONTENT_DIR . '/advanced-cache.php';

		// Never clobber a drop-in that is not generated by Cosmic Cache
		// (SPEC §15.5). The deactivate() path uses the same marker.
		if ( is_file( $target ) && ! $this->advanced_dropin_is_cosmic() ) {
			if ( function_exists( 'set_transient' ) ) {
				set_transient( 'cosmic_cache_notice', 'advanced_cache_foreign', 300 );
			}
			return false;
		}

		// Atomic write (temp + rename): a truncated advanced-cache.php is a
		// PHP ParseError on every request including wp-admin.
		$ok = Config::atomicWrite( $target, $dropin );

		if ( $ok ) {
			@chmod( $target, 0644 );
		}

		return $ok;
	}

	/**
	 * Was wp-content/advanced-cache.php generated by Cosmic Cache?
	 *
	 * @return bool
	 */
	private function advanced_dropin_is_cosmic(): bool {
		$target = WP_CONTENT_DIR . '/advanced-cache.php';
		if ( ! is_file( $target ) ) {
			return false;
		}
		$contents = (string) @file_get_contents( $target );
		return false !== strpos( $contents, 'Cosmic Cache — advanced-cache drop-in' );
	}

	/**
	 * Read a source file, stripped of its opening tag, strict_types and own
	 * namespace (the template provides a bracketed namespace block).
	 *
	 * @param string $file
	 * @return string
	 */
	private function source( string $file ): string {
		$src = @file_get_contents( $file );
		if ( false === $src ) {
			return '';
		}
		$src = preg_replace( '/^<\?php\s*/', '', $src ) ?? $src;
		$src = preg_replace( '/^declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;\s*/m', '', $src ) ?? $src;
		$src = preg_replace( '/^namespace\s+[\w\\\\]+\s*;\s*/m', '', $src ) ?? $src;
		return trim( $src ) . "\n";
	}

	/**
	 * Locate wp-config.php, supporting the standard WordPress layout where it
	 * can live one level above ABSPATH.
	 *
	 * @return string|null
	 */
	private function find_wp_config(): ?string {
		if ( ! defined( 'ABSPATH' ) ) {
			return null;
		}
		$base       = rtrim( ABSPATH, '/\\' );
		$candidates = array(
			$base . '/wp-config.php',
			dirname( $base ) . '/wp-config.php',
		);
		foreach ( $candidates as $path ) {
			if ( is_file( $path ) ) {
				return $path;
			}
		}
		return null;
	}

	/**
	 * Parse the active WP_CACHE define using PHP's tokenizer so comments and
	 * strings can never be mistaken for a real define.
	 *
	 * @param string $contents wp-config.php contents.
	 * @return string 'true'|'false'|'defined'|'absent'
	 */
	private function parse_wp_cache_state( string $contents ): string {
		$tokens = @token_get_all( $contents );

		$significant = array();
		foreach ( $tokens as $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$significant[] = $token;
		}

		$count = count( $significant );
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $significant[ $i ];
			if ( ! is_array( $token ) || T_STRING !== $token[0] || 'define' !== strtolower( $token[1] ) ) {
				continue;
			}
			if ( ! isset( $significant[ $i + 1 ] ) || '(' !== $significant[ $i + 1 ] ) {
				continue;
			}
			$name_token = $significant[ $i + 2 ] ?? null;
			if ( ! is_array( $name_token ) || T_CONSTANT_ENCAPSED_STRING !== $name_token[0] ) {
				continue;
			}
			if ( 'WP_CACHE' !== trim( $name_token[1], "'\"" ) ) {
				continue;
			}
			if ( ! isset( $significant[ $i + 3 ] ) || ',' !== $significant[ $i + 3 ] ) {
				continue;
			}
			$value = $significant[ $i + 4 ] ?? null;
			if ( is_array( $value ) && T_STRING === $value[0] ) {
				$literal = strtolower( $value[1] );
				if ( 'true' === $literal ) {
					return 'true';
				}
				if ( 'false' === $literal ) {
					return 'false';
				}
			}
			return 'defined';
		}

		return 'absent';
	}

	/**
	 * Active WP_CACHE state in wp-config.php.
	 *
	 * @return string 'true'|'false'|'defined'|'absent'
	 */
	private function wp_cache_state(): string {
		$config = $this->find_wp_config();
		if ( null === $config ) {
			return 'absent';
		}
		$contents = @file_get_contents( $config );
		return false === $contents ? 'absent' : $this->parse_wp_cache_state( $contents );
	}

	/**
	 * Write wp-config.php atomically, preserving permissions/ownership and
	 * keeping an inert backup inside the guarded cache directory.
	 *
	 * @param string $path     wp-config.php path.
	 * @param string $original Original contents.
	 * @param string $updated  New contents.
	 * @return bool
	 */
	private function write_wp_config( string $path, string $original, string $updated ): bool {
		if ( $original === $updated ) {
			return true;
		}

		if ( Config::ensureCacheDir() ) {
			$backup = Config::cacheDir() . '/wp-config.php.cosmic.bak';
			if ( false !== @file_put_contents( $backup, "<?php exit; ?>\n" . $original, LOCK_EX ) ) {
				@chmod( $backup, 0600 );
			}
		}

		$perms = @fileperms( $path );
		$owner = @fileowner( $path );
		$group = @filegroup( $path );

		if ( ! Config::atomicWrite( $path, $updated ) ) {
			return false;
		}

		if ( false !== $perms ) {
			@chmod( $path, $perms & 0777 );
		}
		if ( false !== $owner ) {
			@chown( $path, $owner );
		}
		if ( false !== $group ) {
			@chgrp( $path, $group );
		}

		return true;
	}

	/**
	 * Add WP_CACHE to wp-config.php only if no active define exists. Respects
	 * an operator-provided WP_CACHE=false and refuses symlinked configs.
	 *
	 * @return bool Whether Cosmic added it.
	 */
	private function enable_wp_cache(): bool {
		$config = $this->find_wp_config();
		if ( null === $config || is_link( $config ) || ! is_writable( $config ) ) {
			return false;
		}

		$contents = @file_get_contents( $config );
		if ( false === $contents ) {
			return false;
		}
		if ( 'absent' !== $this->parse_wp_cache_state( $contents ) ) {
			return false;
		}

		$insert = "define( 'WP_CACHE', true ); // Added by Cosmic Cache\n";

		if ( preg_match( "/\/\*\s*That's all, stop editing!/i", $contents, $match, PREG_OFFSET_CAPTURE ) ) {
			$offset  = (int) $match[0][1];
			$updated = substr( $contents, 0, $offset ) . $insert . substr( $contents, $offset );
		} elseif ( preg_match( '/<\?php\s*(declare\s*\([^;]*\)\s*;)?/i', $contents, $match, PREG_OFFSET_CAPTURE ) ) {
			$offset  = (int) $match[0][1] + strlen( $match[0][0] );
			$updated = substr( $contents, 0, $offset ) . "\n" . $insert . substr( $contents, $offset );
		} else {
			$updated = "<?php\n" . $insert . $contents;
		}

		return $this->write_wp_config( $config, $contents, $updated );
	}

	/**
	 * Remove the WP_CACHE define added by Cosmic.
	 *
	 * @return bool Whether the config was changed.
	 */
	private function disable_wp_cache(): bool {
		$config = $this->find_wp_config();
		if ( null === $config || is_link( $config ) || ! is_writable( $config ) ) {
			return false;
		}

		$contents = @file_get_contents( $config );
		if ( false === $contents ) {
			return false;
		}

		$updated = preg_replace(
			'/^[ \t]*define\s*\(\s*[\'"]WP_CACHE[\'"]\s*,\s*true\s*\)\s*;\s*\/\/\s*Added by Cosmic Cache[ \t]*\r?\n?/m',
			'',
			$contents
		);
		if ( ! is_string( $updated ) || $updated === $contents ) {
			return false;
		}

		return $this->write_wp_config( $config, $contents, $updated );
	}

	/**
	 * Recursively delete a directory tree.
	 *
	 * Symlink-safe: a symlink pointing to a directory is unlinked (not
	 * followed), so a malicious link inside the cache root can never make the
	 * deletion escape the root (audit D6).
	 *
	 * @param string $dir
	 * @return void
	 */
	private function delete_tree( string $dir ): void {
		if ( is_link( $dir ) || ! is_dir( $dir ) ) {
			return;
		}
		clearstatcache( true, $dir );
		if ( is_link( $dir ) ) {
			return;
		}
		$items = scandir( $dir );
		foreach ( $items ?: array() as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_link( $path ) || ! is_dir( $path ) ) {
				@unlink( $path );
			} else {
				$this->delete_tree( $path );
			}
		}
		@rmdir( $dir );
	}
}
