<?php
/**
 * Cache invalidation: full / URL / prefix / regex purges + hook triggers.
 *
 * Purges requested during a request are deferred to shutdown and de-duplicated
 * (SPEC §7.6).
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Cache;

use CosmicCache\Optimization\CriticalCSS;

final class Purger {

	/**
	 * Pending purges, de-duplicated. Structure: array of [type, arg].
	 *
	 * @var array<int,array{0:string,1:mixed}>
	 */
	private static $pending = array();

	/**
	 * Register invalidation hooks (admin/cron/cli contexts).
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'transition_post_status', array( $this, 'on_transition_post_status' ), 10, 3 );
		// Scheduled posts published by WP-Cron (future → publish) never fire
		// save_post (direct DB update + transition only), so the transition
		// handler above plus these cron-safety hooks cover every publish path.
		add_action( 'future_to_publish', array( $this, 'on_future_publish' ) );
		add_action( 'publish_future_post', array( $this, 'on_future_publish' ) );
		add_action( 'save_post', array( $this, 'on_save_post' ), 10, 2 );
		add_action( 'wp_trash_post', array( $this, 'on_trash_post' ) );
		add_action( 'untrash_post', array( $this, 'on_untrash_post' ) );
		add_action( 'before_delete_post', array( $this, 'on_delete_post' ) );
		add_action( 'edit_attachment', array( $this, 'on_edit_attachment' ) );

		add_action( 'edit_term', array( $this, 'on_term_change' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'on_term_delete' ), 10, 4 );

		add_action( 'comment_post', array( $this, 'on_comment_change' ), 10, 2 );
		add_action( 'wp_set_comment_status', array( $this, 'on_comment_status' ), 10, 2 );
		add_action( 'trackback_post', array( $this, 'on_comment_change' ) );

		add_action( 'wp_update_nav_menu', array( $this, 'purge_all' ) );
		add_action( 'switch_theme', array( $this, 'purge_all' ) );

		// The pasted critical CSS snippet is tied to the theme/plugin CSS
		// sources: flag it as possibly stale when those change. Pages are
		// purged by the hooks above; the snippet itself needs a human refresh.
		add_action( 'switch_theme', array( CriticalCSS::class, 'markStale' ) );
		add_action( 'customize_save_after', array( CriticalCSS::class, 'markStale' ) );
		add_action( 'upgrader_process_complete', array( CriticalCSS::class, 'onUpgrader' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'on_upgrader_process_complete' ), 10, 2 );

		// User profiles affect author archives, bylines and listings (PC-9).
		add_action( 'profile_update', array( $this, 'on_user_change' ), 10, 2 );
		add_action( 'user_register', array( $this, 'on_user_change' ) );
		add_action( 'deleted_user', array( $this, 'on_user_change' ) );

		// Widget changes are stored in options outside the Customizer (PC-9).
		add_action( 'updated_option', array( $this, 'on_option_change' ), 10, 3 );
		add_action( 'added_option', array( $this, 'on_option_change' ), 10, 2 );
		add_action( 'deleted_option', array( $this, 'on_option_change' ) );

		// Comment edits/deletions must invalidate the post like new comments.
		add_action( 'edit_comment', array( $this, 'on_comment_change' ) );
		add_action( 'delete_comment', array( $this, 'on_comment_change' ) );

		// Capture old term archives before slug/parent updates or deletion (PC-10).
		add_action( 'edit_terms', array( $this, 'on_before_term_update' ), 10, 2 );
		add_action( 'pre_delete_term', array( $this, 'on_before_term_delete' ), 10, 2 );

		// Capture old permalink/terms before a post update (PC-10).
		add_filter( 'wp_insert_post_data', array( $this, 'on_before_post_update' ), 10, 2 );

		add_action( 'update_option_siteurl', array( $this, 'purge_all' ) );
		add_action( 'update_option_home', array( $this, 'purge_all' ) );
		add_action( 'update_option_permalink_structure', array( $this, 'purge_all' ) );
		// Reading settings move the posts page / front page: the old and new
		// listing URLs must both go (rare event, full purge is cheapest).
		add_action( 'update_option_show_on_front', array( $this, 'on_reading_change' ), 10, 2 );
		add_action( 'update_option_page_on_front', array( $this, 'on_reading_change' ), 10, 2 );
		add_action( 'update_option_page_for_posts', array( $this, 'on_reading_change' ), 10, 2 );
		// Sticky posts reorder home + the posts page.
		add_action( 'update_option_sticky_posts', array( $this, 'on_reading_change' ), 10, 2 );
		// Customizer changes visible content but (unlike switch_theme) never
		// purged: purge here, keep the critical-CSS stale flag below.
		add_action( 'customize_save_after', array( $this, 'on_customize_save' ) );

		add_action( 'shutdown', array( $this, 'flush_pending' ), 99 );
	}

	/**
	 * Admin toolbar "Clear cache" button.
	 *
	 * The button is a POST form to admin-post.php: purging via GET meant a
	 * refresh repeated the full cache wipe without feedback. The handler
	 * redirects (PRG) with a one-shot notice instead (UI-H3, F-14).
	 *
	 * @return void
	 */
	public function register_admin_bar(): void {
		if ( empty( \CosmicCache\Config::runtime()['show_admin_bar_button'] ) || ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return;
		}

		add_action( 'admin_bar_menu', array( $this, 'render_admin_bar_node' ), 80 );
		add_action( 'admin_post_cosmic_purge_all', array( $this, 'handle_admin_bar_purge' ) );
	}

	/**
	 * Add the Clear cache node to the admin bar.
	 *
	 * @param mixed $wp_admin_bar Admin bar instance provided by WordPress.
	 * @return void
	 */
	public function render_admin_bar_node( $wp_admin_bar ): void {
		if ( ! current_user_can( 'manage_options' ) || ! is_object( $wp_admin_bar ) || ! method_exists( $wp_admin_bar, 'add_node' ) ) {
			return;
		}

		$action_url = admin_url( 'admin-post.php' );
		$confirm    = __( 'Purge the entire cache? Visitors will hit a cold cache.', 'cosmic-cache' );
		$title      = '<form method="post" action="' . esc_url( $action_url ) . '" class="cosmic-cache-clear-form" onsubmit="return window.confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');">'
			. '<input type="hidden" name="action" value="cosmic_purge_all" />'
			. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'cosmic_cache_admin' ) ) . '" />'
			. '<button type="submit" class="cosmic-cache-clear-button" style="background:0 0;border:0;color:inherit;cursor:pointer;font:inherit;padding:0;">'
			. esc_html__( 'Clear cache', 'cosmic-cache' )
			. '</button></form>';

		$wp_admin_bar->add_node(
			array(
				'id'    => 'cosmic-cache-clear',
				'title' => $title,
				'href'  => false,
				'meta'  => array( 'class' => 'cosmic-cache-clear' ),
			)
		);
	}

	/**
	 * Handle the admin-bar POST purge and redirect back (PRG) with a notice.
	 *
	 * @return void
	 */
	public function handle_admin_bar_purge(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to purge the cache.', 'cosmic-cache' ),
				'',
				array( 'response' => 403 )
			);
		}

		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) {
			$this->admin_bar_purge_redirect( 'error', __( 'The cache was not purged: this action requires a POST request.', 'cosmic-cache' ) );
			return;
		}

		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'cosmic_cache_admin' ) ) {
			$this->admin_bar_purge_redirect( 'error', __( 'The cache was not purged: the security check failed. Reload the page and try again.', 'cosmic-cache' ) );
			return;
		}

		$count   = $this->purge_all();
		$message = sprintf(
			/* translators: %s: number of cache files removed. */
			_n( 'Cache purged (%s file removed).', 'Cache purged (%s files removed).', $count, 'cosmic-cache' ),
			number_format_i18n( $count )
		);
		$this->admin_bar_purge_redirect( 'success', $message );
	}

	/**
	 * Store a one-shot notice and redirect back to the referring admin page.
	 *
	 * @param string $type    success|error.
	 * @param string $message Notice message.
	 * @return void
	 */
	private function admin_bar_purge_redirect( string $type, string $message ): void {
		set_transient(
			'cosmic_cache_admin_notice',
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);

		$redirect = function_exists( 'wp_get_referer' ) ? wp_get_referer() : false;
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = admin_url();
		}
		if ( function_exists( 'wp_safe_redirect' ) ) {
			wp_safe_redirect( $redirect );
		}
		exit;
	}

	/**
	 * Queue a purge (deferred to shutdown, de-duplicated).
	 *
	 * @param string $type full|url|prefix|regex
	 * @param mixed  $arg
	 * @return void
	 */
	public static function queue( string $type, $arg ): void {
		$key = $type . ':' . ( is_string( $arg ) ? $arg : (string) wp_json_encode( $arg ) );
		if ( ! isset( self::$pending[ $key ] ) ) {
			self::$pending[ $key ] = array( $type, $arg );
		}
	}

	/**
	 * Run any queued purges now.
	 *
	 * @return void
	 */
	public function flush_pending(): void {
		if ( empty( self::$pending ) ) {
			return;
		}

		$pending = self::$pending;
		self::$pending = array();

		$settings = \CosmicCache\Config::runtime();

		foreach ( $pending as $purge ) {
			switch ( $purge[0] ) {
				case 'full':
					$this->purge_all();
					break;
				case 'url':
					$this->purge_urls( (array) $purge[1], $settings );
					break;
				case 'prefix':
					$this->purge_prefix( (string) $purge[1], $settings );
					break;
				case 'regex':
					$this->purge_regex( (string) $purge[1], $settings );
					break;
			}
		}
	}

	/**
	 * Full purge: delete all cached files under the cache root (keeps
	 * config.php and debug.log so the cache keeps serving empty until warm).
	 *
	 * @return int Files removed.
	 */
	public function purge_all(): int {
		$root = Vary::cacheRoot();
		if ( '' === $root || ! Vary::cacheRootIsSafe() ) {
			return 0;
		}

		// Invalidate in-flight renders before deleting files (PC-23).
		Storage\Disk::bumpGeneration();
		if ( ! is_dir( $root ) ) {
			return 0;
		}

		$count = 0;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$name = $file->getFilename();
			if ( 'config.php' === $name || 'debug.log' === $name ) {
				continue;
			}
			$is_entry    = 1 === preg_match( '/\.(html|gz|br)$/', $name );
			$is_combined = 1 === preg_match( '#[/\\\\]combined[/\\\\][^/\\\\]+\.(?:css|js)$#i', $file->getPathname() );
			if ( $is_entry || $is_combined ) {
				@unlink( $file->getPathname() );
				++$count;
			}
		}

		do_action( 'cosmic_cache_purged_all' );
		return $count;
	}

	/**
	 * Purge one or more URLs including all `.vary-*` variants and whitelisted
	 * query hashes (paginated archives, comment pages).
	 *
	 * @param array<int,string>    $urls
	 * @param array<string,mixed>  $settings
	 * @return int Files removed.
	 */
	public function purge_urls( array $urls, ?array $settings = null ): int {
		$report = $this->purge_urls_report( $urls, $settings );
		return $report['files'];
	}

	/**
	 * Purge URLs and report URL/file counts plus URLs with no cached files.
	 *
	 * `purge_urls()` returns removed files, which was misleading in the admin
	 * when shown as "N URLs purged": one URL can expand to many files
	 * (variants, pagination, `.gz`/`.br`) and a missing URL removes none
	 * (UI-M6, F-06).
	 *
	 * @param array<int,string>   $urls
	 * @param array<string,mixed>|null $settings
	 * @return array{urls:int,files:int,missing:array<int,string>}
	 */
	public function purge_urls_report( array $urls, ?array $settings = null ): array {
		$settings = $settings ?? \CosmicCache\Config::runtime();
		$urls     = apply_filters( 'cosmic_cache_purge_urls', $urls, $settings );

		if ( $urls && '' !== Vary::cacheRoot() && Vary::cacheRootIsSafe() ) {
			Storage\Disk::bumpGeneration();
		}

		$count   = 0;
		$missing = array();
		foreach ( $urls as $url ) {
			$removed = $this->purge_url( (string) $url, $settings );
			$count  += $removed;
			if ( 0 === $removed ) {
				$missing[] = (string) $url;
			}
		}

		if ( $count > 0 ) {
			do_action( 'cosmic_cache_purged_urls', $urls );
		}

		return array(
			'urls'    => count( $urls ),
			'files'   => $count,
			'missing' => $missing,
		);
	}

	/**
	 * Purge a single URL.
	 *
	 * @param string              $url
	 * @param array<string,mixed> $settings
	 * @return int Files removed.
	 */
	public function purge_url( string $url, array $settings ): int {
		$env = $this->url_to_env( $url );
		if ( ! $env ) {
			return 0;
		}

		$blog_id = Vary::blogId( $settings, (string) $env['host'] );

		$files = array();
		$root  = Vary::cacheRoot();
		if ( '' === $root || ! Vary::cacheRootIsSafe() ) {
			return 0;
		}

		foreach ( $this->path_candidates( $env ) as $path_env ) {
			// 1. Exact URL + base URL (no query).
			foreach ( array( $path_env, $this->strip_query( $path_env ) ) as $candidate ) {
				$file = Vary::resolveFile( $settings, $candidate, $blog_id );
				if ( '' !== $file ) {
					$files[ $file ] = true;
				}
			}

			// 2. Whitelisted-query hashes: bounded pagination / comment ranges
			// so a single event invalidates paged + cpage variants.
			$files += $this->query_variants( $settings, $path_env, $blog_id );

			// 2b. Pretty-permalink pagination siblings (/page/N/,
			// /comment-page-N/): each page is a separate file on disk.
			$files += $this->path_variants( $settings, $path_env, $blog_id );
		}

		$count = 0;
		foreach ( array_keys( $files ) as $file ) {
			$count += $this->delete_with_variants( $file );
		}

		return $count;
	}

	/**
	 * Same-env path candidates: the requested path plus its trailing-slash
	 * counterpart (except the homepage `/`), so `/foo` and `/foo/` purge the
	 * same cache entries (PC-19).
	 *
	 * @param array<string,mixed> $env
	 * @return array<int,array<string,mixed>>
	 */
	private function path_candidates( array $env ): array {
		$paths = array( (string) ( $env['path'] ?? '/' ) );
		$path  = $paths[0];
		if ( '/' !== $path && '' !== $path ) {
			$alt = '/' === substr( $path, -1 ) ? rtrim( $path, '/' ) : $path . '/';
			if ( '' !== $alt && $alt !== $path ) {
				$paths[] = $alt;
			}
		}

		$out = array();
		foreach ( $paths as $candidate_path ) {
			$candidate          = $env;
			$candidate['path']  = $candidate_path;
			$out[]              = $candidate;
		}
		return $out;
	}

	/**
	 * Delete a base cache file plus its precompressed and `.vary-*` siblings
	 * (PC-4). Works for every pagination/query variant candidate too.
	 *
	 * @param string $file Base `.html` cache path.
	 * @return int Files removed.
	 */
	private function delete_with_variants( string $file ): int {
		$removed = 0;
		$dir     = dirname( $file );

		if ( preg_match( '/^([0-9a-f]{40})\.html$/', basename( $file ), $m ) && is_dir( $dir ) ) {
			$siblings = glob( $dir . '/' . $m[1] . '.vary-*.html*' );
			if ( is_array( $siblings ) ) {
				foreach ( $siblings as $sibling ) {
					if ( is_file( $sibling ) ) {
						@unlink( $sibling );
						++$removed;
					}
				}
			}
		}

		foreach ( array( $file, $file . '.gz', $file . '.br' ) as $candidate ) {
			if ( is_file( $candidate ) ) {
				@unlink( $candidate );
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Prefix purge: delete a subtree (term archives, paged archives).
	 *
	 * @param string              $prefix Filesystem path prefix.
	 * @param array<string,mixed> $settings
	 * @return int
	 */
	public function purge_prefix( string $prefix, ?array $settings = null ): int {
		$settings = $settings ?? \CosmicCache\Config::runtime();
		$root     = Vary::cacheRoot();
		if ( '' === $root || '' === $prefix || ! Vary::cacheRootIsSafe() ) {
			return 0;
		}
		Storage\Disk::bumpGeneration();
		if ( ! is_dir( $root ) ) {
			return 0;
		}

		// Containment: a prefix must stay inside the cache root. `..` or a
		// leading `/` could otherwise delete files anywhere on disk.
		if ( 1 === preg_match( '#(^|/)\.\.(/|$)#', $prefix ) || 0 === strpos( $prefix, '/' ) ) {
			return 0;
		}

		$path = $root . '/' . ltrim( $prefix, '/' );
		if ( ! is_dir( $path ) ) {
			return 0;
		}

		$count = 0;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::LEAVES_ONLY
		);

		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 1 === preg_match( '/\.(html|gz|br)$/', $file->getFilename() ) ) {
				@unlink( $file->getPathname() );
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Regex purge: bounded iteration over matching cache file paths.
	 *
	 * @param string              $pattern
	 * @param array<string,mixed> $settings
	 * @param int                 $max
	 * @return int
	 */
	public function purge_regex( string $pattern, ?array $settings = null, int $max = 5000 ): int {
		$settings = $settings ?? \CosmicCache\Config::runtime();
		$root     = Vary::cacheRoot();
		if ( '' === $root || '' === $pattern || ! Vary::cacheRootIsSafe() ) {
			return 0;
		}
		Storage\Disk::bumpGeneration();
		if ( ! is_dir( $root ) ) {
			return 0;
		}

		// Validate the pattern compiles before iterating every file; an invalid
		// pattern would fatal on the first match.
		if ( false === @preg_match( $pattern, '' ) ) {
			return 0;
		}

		$count   = 0;
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::LEAVES_ONLY
		);

		foreach ( $iterator as $file ) {
			if ( $count >= $max ) {
				break;
			}
			if ( ! $file->isFile() || 1 !== preg_match( '/\.(html|gz|br)$/', $file->getFilename() ) ) {
				continue;
			}
			$relative = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) ) ), '/' );
			if ( preg_match( $pattern, $relative ) || preg_match( $pattern, $file->getPathname() ) ) {
				@unlink( $file->getPathname() );
				++$count;
			}
		}

		return $count;
	}

	/**
	 * post_status transition: unpublish must never leave a stale page, and
	 * any transition INTO publish (draft/future/pending → publish, including
	 * scheduled posts fired by WP-Cron which never trigger save_post) must
	 * invalidate the listings the new post now appears in.
	 *
	 * @param string $new_status
	 * @param string $old_status
	 * @param mixed  $post Post object passed by the transition hook.
	 * @return void
	 */
	public function on_transition_post_status( $new_status, $old_status, $post ): void {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_post'] ) ) {
			return;
		}
		// Defensive: the hook always passes a WP_Post, but a wrong-type value
		// must fail open (no purge) instead of fataling on property access.
		$post_id = 0;
		if ( is_object( $post ) ) {
			$as_array = (array) $post;
			$post_id  = isset( $as_array['ID'] ) ? (int) $as_array['ID'] : 0;
		}
		if ( $post_id <= 0 ) {
			return;
		}
		if ( 'publish' === $old_status && 'publish' !== $new_status ) {
			$this->queue_post_urls( $post_id );
			return;
		}
		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			if ( ! $this->is_purgeable( $post_id ) ) {
				return;
			}
			$this->queue_post_urls( $post_id );
		}
	}

	/**
	 * Cron-safety net for scheduled publishing: `publish_future_post` passes
	 * a post ID while `future_to_publish` passes the post object — both are
	 * accepted here.
	 *
	 * @param mixed $post_or_id Post ID or post object.
	 * @return void
	 */
	public function on_future_publish( $post_or_id ): void {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_post'] ) ) {
			return;
		}
		$post_id = 0;
		if ( is_object( $post_or_id ) ) {
			$as_array = (array) $post_or_id;
			$post_id  = isset( $as_array['ID'] ) ? (int) $as_array['ID'] : 0;
		} elseif ( is_numeric( $post_or_id ) ) {
			$post_id = (int) $post_or_id;
		}
		if ( $post_id <= 0 || ! $this->is_purgeable( $post_id ) ) {
			return;
		}
		$this->queue_post_urls( $post_id );
	}

	/**
	 * Whether a post ID may trigger invalidation (excludes revisions,
	 * autosaves and non-public internal types).
	 *
	 * @param int $post_id
	 * @return bool
	 */
	private function is_purgeable( int $post_id ): bool {
		if ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) {
			return false;
		}
		if ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $post_id ) ) {
			return false;
		}
		if ( function_exists( 'get_post_type' ) ) {
			$type = get_post_type( $post_id );
			if ( is_string( $type ) && in_array( $type, array( 'revision', 'autosave', 'nav_menu_item', 'customize_changeset', 'oembed_cache' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * save_post: purge permalink + home + term archives for published posts.
	 *
	 * @param int     $post_id
	 * @param \WP_Post $post
	 * @return void
	 */
	public function on_save_post( $post_id, $post ): void {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_post'] ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! $this->is_purgeable( $post_id ) ) {
			return;
		}
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return;
		}

		$this->queue_post_urls( $post_id );
	}

	/**
	 * wp_trash_post / untrash_post / before_delete_post.
	 *
	 * @param int $post_id
	 * @return void
	 */
	public function on_trash_post( $post_id ) {
		if ( ! empty( \CosmicCache\Config::runtime()['purge_on_post'] ) ) {
			$this->queue_post_urls( $post_id );
		}
	}

	public function on_untrash_post( $post_id ) {
		if ( ! empty( \CosmicCache\Config::runtime()['purge_on_post'] ) ) {
			$this->queue_post_urls( $post_id );
		}
	}

	public function on_delete_post( $post_id ) {
		if ( ! empty( \CosmicCache\Config::runtime()['purge_on_post'] ) ) {
			$this->queue_post_urls( $post_id );
		}
	}

	/**
	 * Reading-settings change (show_on_front / page_on_front / page_for_posts
	 * / sticky_posts): the listings move, so a full purge is the cheapest
	 * correct invalidation (rare event).
	 *
	 * @param mixed $old_value Previous option value (ignored).
	 * @param mixed $value New option value (ignored).
	 * @return void
	 */
	public function on_reading_change( $old_value = null, $value = null ): void {
		$this->purge_all();
	}

	/**
	 * Customizer save changes visible content (unlike switch_theme it never
	 * purged): full purge. The critical-CSS stale flag is handled by the
	 * separate CriticalCSS::markStale hook.
	 *
	 * @return void
	 */
	public function on_customize_save(): void {
		$this->purge_all();
	}

	/**
	 * Media edit (e.g. a new featured image): invalidate the parent post
	 * that displays the attachment. Attachments themselves store with the
	 * `inherit` status and never match the save_post publish check.
	 *
	 * @param int $attachment_id
	 * @return void
	 */
	public function on_edit_attachment( $attachment_id ): void {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_post'] ) ) {
			return;
		}
		$parent = function_exists( 'wp_get_post_parent_id' ) ? (int) wp_get_post_parent_id( (int) $attachment_id ) : 0;
		if ( $parent > 0 ) {
			$this->queue_post_urls( $parent );
		}
	}

	/**
	 * Term change → term archive + home.
	 *
	 * @param int    $term_id
	 * @param int    $tt_id
	 * @param string $taxonomy
	 * @return void
	 */
	public function on_term_change( $term_id, $tt_id, $taxonomy ) {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_terms'] ) ) {
			return;
		}
		$this->queue_term_urls( $term_id, $taxonomy );
	}

	public function on_term_delete( $term_id, $tt_id, $taxonomy, $deleted_term ) {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_terms'] ) ) {
			return;
		}
		if ( is_object( $deleted_term ) && function_exists( 'get_term_link' ) ) {
			$link = get_term_link( $deleted_term, (string) $taxonomy );
			if ( $link && ! is_wp_error( $link ) ) {
				$this->queue_term_link( (string) $link );
				return;
			}
		}
		$this->queue_term_urls( $term_id, $taxonomy );
	}

	/**
	 * Capture the old term archive before an update changes its slug/parent.
	 *
	 * @param int    $term_id
	 * @param string $taxonomy
	 * @return void
	 */
	public function on_before_term_update( $term_id, $taxonomy ): void {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_terms'] ) ) {
			return;
		}
		if ( ! function_exists( 'get_term' ) || ! function_exists( 'get_term_link' ) ) {
			return;
		}
		$term = get_term( (int) $term_id, (string) $taxonomy );
		if ( ! is_object( $term ) || is_wp_error( $term ) ) {
			return;
		}
		$link = get_term_link( $term, (string) $taxonomy );
		if ( $link && ! is_wp_error( $link ) ) {
			$this->queue_term_link( (string) $link );
		}
	}

	/**
	 * Capture the archive link of a term right before deletion.
	 *
	 * @param mixed  $term_or_id Term ID or object as passed by WP.
	 * @param string $taxonomy
	 * @return void
	 */
	public function on_before_term_delete( $term_or_id, $taxonomy ): void {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_terms'] ) ) {
			return;
		}
		$term_id = is_object( $term_or_id ) ? (int) ( $term_or_id->term_id ?? 0 ) : (int) $term_or_id;
		if ( $term_id <= 0 || ! function_exists( 'get_term_link' ) ) {
			return;
		}
		$link = get_term_link( $term_id, (string) $taxonomy );
		if ( $link && ! is_wp_error( $link ) ) {
			$this->queue_term_link( (string) $link );
		}
	}

	/**
	 * Capture old permalink + terms before a published post is updated so a
	 * slug/category change never leaves stale old URLs (PC-10).
	 *
	 * @param array<string,mixed> $data    Filtered post data.
	 * @param mixed               $postarr Raw post array.
	 * @return array<string,mixed>
	 */
	public function on_before_post_update( $data, $postarr = array() ) {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_post'] ) || ! is_array( $postarr ) ) {
			return $data;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return $data;
		}
		$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( $post_id <= 0 || ! $this->is_purgeable( $post_id ) ) {
			return $data;
		}
		if ( function_exists( 'get_post_status' ) && 'publish' !== get_post_status( $post_id ) ) {
			return $data;
		}
		$this->queue_post_urls( $post_id );
		return $data;
	}

	/**
	 * Full purge after plugin/theme/core updates (PC-9).
	 *
	 * @param mixed $upgrader_object
	 * @param array $options
	 * @return void
	 */
	public function on_upgrader_process_complete( $upgrader_object = null, $options = array() ): void {
		$this->purge_all();
	}

	/**
	 * User profile/account changes can alter author archives and bylines (PC-9).
	 *
	 * @param mixed ...$args Hook arguments (ignored).
	 * @return void
	 */
	public function on_user_change( ...$args ): void {
		$this->purge_all();
	}

	/**
	 * Widget option changes outside the Customizer purge all listings (PC-9).
	 *
	 * @param mixed ...$args First argument is the option name.
	 * @return void
	 */
	public function on_option_change( ...$args ): void {
		$option = isset( $args[0] ) ? $args[0] : '';
		if ( ! is_string( $option ) || '' === $option ) {
			return;
		}
		if ( 'sidebars_widgets' === $option || 0 === strpos( $option, 'widget_' ) ) {
			$this->purge_all();
		}
	}

	/**
	 * Comment change → associated post (incl. comment-paged variants).
	 *
	 * @param int $comment_id
	 * @return void
	 */
	public function on_comment_change( $comment_id ) {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_comment'] ) ) {
			return;
		}
		$comment = get_comment( $comment_id );
		if ( $comment && ! empty( $comment->comment_post_ID ) ) {
			$this->queue_post_urls( (int) $comment->comment_post_ID, true );
		}
	}

	/**
	 * @param int $comment_id
	 * @param string $status
	 * @return void
	 */
	public function on_comment_status( $comment_id, $status ) {
		if ( empty( \CosmicCache\Config::runtime()['purge_on_comment'] ) ) {
			return;
		}
		$comment = get_comment( $comment_id );
		if ( $comment && ! empty( $comment->comment_post_ID ) ) {
			$this->queue_post_urls( (int) $comment->comment_post_ID, true );
		}
	}

	/**
	 * Queue a post's cache URLs (permalink + home + term archives + feed).
	 *
	 * @param int  $post_id
	 * @param bool $with_comments Also invalidate comment pagination.
	 * @return void
	 */
	private function queue_post_urls( int $post_id, bool $with_comments = false ): void {
		$urls = $this->post_urls( $post_id, $with_comments );
		if ( $urls ) {
			self::queue( 'url', $urls );
		}
	}

	/**
	 * Build the cache URLs affected by a post event.
	 *
	 * Covers the permalink, home, the static posts page (page_for_posts),
	 * the post-type archive, every taxonomy archive, author + date archives —
	 * each with its pretty (`/page/N/`) and query (`?paged=N`) pagination
	 * variants, since each variant is a separate cache file on disk.
	 *
	 * @param int  $post_id
	 * @param bool $with_comments
	 * @return array<int,string>
	 */
	private function post_urls( int $post_id, bool $with_comments = false ): array {
		$urls = array();

		$permalink = function_exists( 'get_permalink' ) ? get_permalink( $post_id ) : '';
		if ( $permalink ) {
			$urls[] = $permalink;
			$urls[] = $permalink . 'feed/';
		}

		// Home + posts page (page_for_posts): with a static front page the
		// article listing lives on the posts page, never on home_url('/').
		if ( function_exists( 'home_url' ) ) {
			$urls = array_merge( $urls, $this->archive_variants( home_url( '/' ) ) );
		}
		if ( function_exists( 'get_option' ) && function_exists( 'get_permalink' ) ) {
			$posts_page = (int) get_option( 'page_for_posts' );
			if ( 'page' === (string) get_option( 'show_on_front' ) && $posts_page > 0 ) {
				$link = get_permalink( $posts_page );
				if ( $link ) {
					$urls = array_merge( $urls, $this->archive_variants( (string) $link ) );
				}
			}
		}

		// Post-type archive (no-op for post/page, future-proof for CPTs).
		if ( function_exists( 'get_post_type' ) && function_exists( 'get_post_type_archive_link' ) ) {
			$type = get_post_type( $post_id );
			if ( is_string( $type ) && '' !== $type && 'post' !== $type && 'page' !== $type ) {
				$link = get_post_type_archive_link( $type );
				if ( $link ) {
					$urls = array_merge( $urls, $this->archive_variants( (string) $link ) );
				}
			}
		}

		// Every public taxonomy attached to the post type (categories, tags,
		// and any custom taxonomy) — not just the hardcoded category/tag pair.
		$taxonomies_done = false;
		if ( function_exists( 'get_object_taxonomies' ) && function_exists( 'get_post_type' ) && function_exists( 'get_the_terms' ) ) {
			$post_type  = get_post_type( $post_id );
			$taxonomies = get_object_taxonomies( is_string( $post_type ) ? $post_type : 'post' );
			$taxonomies_done = true;
			foreach ( $taxonomies as $taxonomy ) {
				$terms = get_the_terms( $post_id, (string) $taxonomy );
				if ( ! is_array( $terms ) ) {
					continue;
				}
				foreach ( $terms as $term ) {
					if ( ! function_exists( 'get_term_link' ) ) {
						continue 2;
					}
					$link = get_term_link( $term );
					if ( $link && ! is_wp_error( $link ) ) {
						$urls = array_merge( $urls, $this->archive_variants( (string) $link ) );
						$urls[] = (string) $link . 'feed/';
					}
				}
			}
		}

		if ( ! $taxonomies_done && function_exists( 'get_the_terms' ) ) {
			$terms = get_the_terms( $post_id, 'category' );
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$link = get_term_link( $term );
					if ( $link && ! is_wp_error( $link ) ) {
						$urls = array_merge( $urls, $this->archive_variants( (string) $link ) );
						$urls[] = (string) $link . 'feed/';
					}
				}
			}
		}

		// Tag archives (taxonomy post_tag).
		if ( function_exists( 'get_the_tags' ) ) {
			$tags = get_the_tags( $post_id );
			if ( is_array( $tags ) ) {
				foreach ( $tags as $tag ) {
					$link = get_term_link( $tag );
					if ( $link && ! is_wp_error( $link ) ) {
						$urls[] = (string) $link;
						$urls[] = (string) $link . 'feed/';
					}
				}
			}
		}

		// Author archive (SPEC D4).
		if ( function_exists( 'get_post_field' ) && function_exists( 'get_author_posts_url' ) ) {
			$author = (int) get_post_field( 'post_author', $post_id );
			if ( $author > 0 ) {
				$link = get_author_posts_url( $author );
				if ( $link ) {
					$urls = array_merge( $urls, $this->archive_variants( (string) $link ) );
					$urls[] = (string) $link . 'feed/';
				}
			}
		}

		// Date archives for the publication date (day/month/year).
		if ( function_exists( 'get_post_field' ) && function_exists( 'get_day_link' )
			&& function_exists( 'get_month_link' ) && function_exists( 'get_year_link' ) ) {
			$date = get_post_field( 'post_date', $post_id );
			$ts   = is_string( $date ) ? strtotime( $date ) : false;
			if ( false !== $ts ) {
				$year  = (int) gmdate( 'Y', $ts );
				$month = (int) gmdate( 'm', $ts );
				$day   = (int) gmdate( 'j', $ts );
				foreach ( array( get_year_link( $year ), get_month_link( $year, $month ), get_day_link( $year, $month, $day ) ) as $link ) {
					if ( $link ) {
						$urls = array_merge( $urls, $this->archive_variants( (string) $link ) );
					}
				}
			}
		}

		if ( $with_comments ) {
			// Comment pages are reached via ?cpage= (whitelisted query hash).
			$urls[] = add_query_arg( 'cpage', '2', (string) get_permalink( $post_id ) );
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Listing variants for one archive URL: the base URL plus its bounded
	 * pagination siblings, both pretty (`/page/N/`) and query (`?paged=N`)
	 * forms, since pretty permalinks store each page as a separate file.
	 *
	 * @param string $url
	 * @return array<int,string>
	 */
	private function archive_variants( string $url ): array {
		$variants = array( $url );
		$base     = rtrim( $url, '/' );
		for ( $i = 2, $path_limit = $this->path_pagination_limit(); $i <= $path_limit; $i++ ) {
			$variants[] = $base . '/page/' . $i . '/';
		}
		for ( $i = 2, $query_limit = $this->query_pagination_limit(); $i <= $query_limit; $i++ ) {
			if ( function_exists( 'add_query_arg' ) ) {
				$variants[] = add_query_arg( 'paged', (string) $i, $url );
			} else {
				$variants[] = $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . 'paged=' . $i;
			}
		}
		return $variants;
	}

	/**
	 * Bound for pretty-permalink pagination siblings. Filterable for sites
	 * with very deep archives (PC-24).
	 *
	 * @return int
	 */
	private function path_pagination_limit(): int {
		return max( 1, (int) apply_filters( 'cosmic_cache_purge_path_limit', 10 ) );
	}

	/**
	 * Bound for query pagination/comment variants. Filterable for deep
	 * archives (PC-24).
	 *
	 * @return int
	 */
	private function query_pagination_limit(): int {
		return max( 1, (int) apply_filters( 'cosmic_cache_purge_query_limit', 100 ) );
	}

	/**
	 * Queue a term's cache URLs.
	 *
	 * @param int    $term_id
	 * @param string $taxonomy
	 * @return void
	 */
	private function queue_term_urls( $term_id, $taxonomy ) {
		$link = get_term_link( (int) $term_id, (string) $taxonomy );
		if ( ! $link || is_wp_error( $link ) ) {
			return;
		}
		$this->queue_term_link( (string) $link );
	}

	/**
	 * Queue one term archive link with its feed and the homepage.
	 *
	 * @param string $link
	 * @return void
	 */
	private function queue_term_link( string $link ): void {
		$urls = array( $link, $link . 'feed/' );
		if ( function_exists( 'home_url' ) ) {
			$urls[] = home_url( '/' );
		}
		self::queue( 'url', $urls );
	}

	/**
	 * Parse an absolute URL into a normalized env array.
	 *
	 * @param string $url
	 * @return array<string,mixed>|null
	 */
	private function url_to_env( string $url ): ?array {
		$parts = parse_url( $url );
		if ( ! $parts || empty( $parts['host'] ) ) {
			return null;
		}

		$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : 'http';
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}

		$host = (string) $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$host .= ':' . (int) $parts['port'];
		}
		$host = Vary::sanitizeHost( $host );
		if ( '' === $host ) {
			return null;
		}

		$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '/';
		$query = array();
		if ( isset( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $query );
		}

		return array(
			'scheme'  => $scheme,
			'host'    => $host,
			'path'    => '' === $path ? '/' : '/' . ltrim( $path, '/' ),
			'method'  => 'GET',
			'ua'      => '',
			'query'   => $query,
			'cookies' => array(),
		);
	}

	/**
	 * Return a copy of env with the query removed.
	 *
	 * @param array<string,mixed> $env
	 * @return array<string,mixed>
	 */
	private function strip_query( array $env ): array {
		// Drop only pagination/comment params (so ?p=42&cpage=2 falls back to
		// ?p=42) — never wipe the whole query, or purging /?p=42 would also
		// purge the homepage /.
		$query = is_array( $env['query'] ?? null ) ? $env['query'] : array();
		foreach ( array( 'paged', 'cpage', 'page' ) as $param ) {
			unset( $query[ $param ] );
		}
		$env['query'] = $query;
		return $env;
	}

	/**
	 * Pretty-permalink pagination siblings for a URL: bounded /page/N/ and
	 * /comment-page-N/ path variants (each a separate cache file on disk).
	 *
	 * @param array<string,mixed> $settings
	 * @param array<string,mixed> $env
	 * @param int                 $blog_id
	 * @return array<string,bool> File path => true.
	 */
	private function path_variants( array $settings, array $env, int $blog_id ): array {
		$files = array();
		$base  = rtrim( (string) ( $env['path'] ?? '/' ), '/' );

		// Never expand feed or embed sub-paths: they are bypassed (never
		// cached) and their siblings cannot exist on disk.
		if ( 1 === preg_match( '#/(feed|embed)/?$#', $base ) ) {
			return $files;
		}

		// Bounded range mirrors archive_variants(): deterministic and cheap,
		// covering every listing a single publish can shift (filterable, PC-24).
		for ( $i = 2, $limit = $this->path_pagination_limit(); $i <= $limit; $i++ ) {
			foreach ( array( $base . '/page/' . $i . '/', $base . '/comment-page-' . $i . '/' ) as $path ) {
				$candidate          = $env;
				$candidate['path']  = $path;
				$candidate['query'] = array();
				$file               = Vary::resolveFile( $settings, $candidate, $blog_id );
				if ( '' !== $file ) {
					$files[ $file ] = true;
				}
			}
		}

		return $files;
	}

	/**
	 * Whitelisted-query hash variants for a URL: bounded pagination/comment
	 * ranges (paged, cpage, page) so a single event invalidates every variant.
	 *
	 * @param array<string,mixed> $settings
	 * @param array<string,mixed> $env
	 * @param int                 $blog_id
	 * @return array<string,bool> File path => true.
	 */
	private function query_variants( array $settings, array $env, int $blog_id ): array {
		$files = array();
		$whitelist = (array) ( $settings['cache_whitelist_query'] ?? array() );
		$pagination = array( 'paged', 'cpage', 'page' );

		foreach ( $pagination as $param ) {
			if ( ! in_array( $param, $whitelist, true ) ) {
				continue;
			}
			// Bounded range keeps this deterministic and cheap (filterable, PC-24).
			$base_query = is_array( $env['query'] ?? null ) ? $env['query'] : array();
			for ( $i = 2, $limit = $this->query_pagination_limit(); $i <= $limit; $i++ ) {
				$candidate          = $env;
				$candidate['query'] = $base_query;
				$candidate['query'][ $param ] = (string) $i;
				$file = Vary::resolveFile( $settings, $candidate, $blog_id );
				if ( '' !== $file ) {
					$files[ $file ] = true;
				}
			}
		}

		return $files;
	}
}
