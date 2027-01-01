<?php
/**
 * Preloader: background crawl to warm the cache (SPEC §7.7).
 *
 * Queue-based: discovered URLs are persisted in a transient queue and drained
 * in bounded batches per invocation (resuming on the next cron tick). A
 * transient mutex prevents overlapping runs; leases carry a stale-lock
 * timeout (E4). robots.txt is parsed by User-agent groups with prefix-match
 * rules and a short (≤10 min) cache that never stores empty results (E2).
 * Excluded URLs and bypassed user agents are honoured so preloaded URLs match
 * real visitor behaviour (E3). `stored` counts actual cache writes — a URL is
 * only counted when its file landed on disk — not mere HTTP 200s (E5). The
 * per-invocation batch respects max_execution_time and resumes via the queue
 * (E6).
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Cache;

final class Preloader {

	/** URLs drained per invocation (E1 bounded batch). */
	private const BATCH_MAX = 50;

	/** Transient mutex: blocks overlapping runs (E4). */
	private const LOCK_KEY = 'cosmic_cache_preload_lock';
	// Stale-lock timeout: a crashed run releases the lease after 5 minutes.
	private const LOCK_TTL = 300;

	/** Persistent URL queue (E1/E6 resume). */
	private const QUEUE_KEY = 'cosmic_cache_preload_queue';
	private const QUEUE_TTL = 43200;

	/** Processed set: skipped so a URL is not re-queued the same cycle. */
	private const DONE_KEY = 'cosmic_cache_preload_done';
	private const DONE_TTL = 604800;
	private const DONE_MAX = 1000;

	/** robots.txt transient (E2): short TTL, never store empty. */
	private const ROBOTS_KEY = 'cosmic_cache_robots_txt';
	private const ROBOTS_TTL = 600;

	/** Preloader user agent sent with each request. */
	private const USER_AGENT = 'Cosmic Cache Preloader/1.0';

	/**
	 * Settings snapshot for this run.
	 *
	 * @var array<string,mixed>
	 */
	private $settings;

	/**
	 * Max URLs per discovery pass (fallback crawl).
	 *
	 * @var int
	 */
	private $max_urls;

	/**
	 * URLs processed per invocation. Admin-triggered runs pass a smaller
	 * bounded batch so the AJAX request stays short and the rest drains via
	 * cron (F-17).
	 *
	 * @var int
	 */
	private $batch_max;

	/**
	 * Open handle for the advisory preload lock file.
	 *
	 * @var resource|null
	 */
	private $lock_handle = null;

	/**
	 * @param array<string,mixed> $settings
	 * @param int|null            $batch_max Optional per-invocation batch cap.
	 */
	public function __construct( array $settings, ?int $batch_max = null ) {
		$this->settings  = $settings;
		$this->max_urls  = 500;
		$this->batch_max = null !== $batch_max ? max( 1, $batch_max ) : self::BATCH_MAX;
	}

	/**
	 * Bypass user-agent patterns that also match the preloader's own UA.
	 * Such a rule prevents every preload URL from being cached (F-11).
	 *
	 * @param array<string,mixed> $settings
	 * @return array<int,string> Matching patterns (empty when safe).
	 */
	public static function bypass_user_agent_patterns( array $settings ): array {
		$matched = array();
		foreach ( (array) ( $settings['bypass_user_agents'] ?? array() ) as $pattern ) {
			if ( ! is_scalar( $pattern ) ) {
				continue;
			}
			$pattern = trim( (string) $pattern );
			if ( '' !== $pattern && Bypass::matches( $pattern, self::USER_AGENT ) ) {
				$matched[] = $pattern;
			}
		}
		return array_values( array_unique( $matched ) );
	}

	/**
	 * Run one preload batch.
	 *
	 * @return array{0:int,1:int} [requested, stored]
	 */
	public function run(): array {
		$report = $this->run_with_report();
		return array( $report['requested'], $report['stored'] );
	}

	/**
	 * Run one preload batch and report why it did or did not do work.
	 *
	 * Reason codes: disabled, locked, bypass_user_agent, no_urls,
	 * up_to_date, in_progress, completed.
	 *
	 * @return array{requested:int,stored:int,pending:int,reason:string,warnings:array<int,string>}
	 */
	public function run_with_report(): array {
		$report = array(
			'requested' => 0,
			'stored'    => 0,
			'pending'   => 0,
			'reason'    => '',
			'warnings'  => array(),
		);

		if ( empty( $this->settings['enabled'] ) ) {
			$report['reason'] = 'disabled';
			return $report;
		}

		$matched_agents = self::bypass_user_agent_patterns( $this->settings );
		if ( $matched_agents ) {
			$report['reason']   = 'bypass_user_agent';
			$report['warnings'] = $matched_agents;
			return $report;
		}

		if ( ! $this->acquire_lock() ) {
			$report['reason'] = 'locked';
			return $report;
		}

		try {
			$queue = $this->load_queue();
			if ( empty( $queue ) ) {
				$queue = $this->discover_urls();
				$queue = apply_filters( 'cosmic_cache_preload_urls', $queue, $this->settings );
				$queue = array_values( array_unique( array_map( 'strval', $queue ) ) );
				$queue = array_values( array_filter( $queue, array( $this, 'url_eligible' ) ) );
				$queue = $this->filter_queued( $queue );
			}
			if ( empty( $queue ) ) {
				$report['reason'] = 'no_urls';
				return $report;
			}

			$requested = 0;
			$stored    = 0;
			$done      = array();
			$deadline  = time() + $this->time_budget_seconds();

			foreach ( $queue as $url ) {
				if ( count( $done ) >= $this->batch_max || time() >= $deadline ) {
					break;
				}
				if ( ! $this->url_eligible( $url ) ) {
					$done[] = $url;
					continue;
				}

				$done[] = $url;

				// Already-fresh entries are not requested.
				if ( $this->is_fresh( $url ) ) {
					continue;
				}

				if ( $this->warm( $url ) ) {
					++$stored;
				}
				++$requested;
			}

			$pending = array_values( array_diff( $queue, $done ) );
			$this->save_queue( $pending );
			$this->save_done( $done );

			// Resume the remaining queue on a later invocation.
			if ( $pending ) {
				$this->schedule_next();
			}

			do_action( 'cosmic_cache_preloaded', $done );

			$report['requested'] = $requested;
			$report['stored']    = $stored;
			$report['pending']   = count( $pending );
			if ( $pending ) {
				$report['reason'] = 'in_progress';
			} elseif ( 0 === $requested ) {
				$report['reason'] = 'up_to_date';
			} else {
				$report['reason'] = 'completed';
			}

			return $report;
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Try to acquire the overlap lock (E4). Uses an exclusive, non-blocking
	 * flock() on a lock file in the cache root, so acquisition is atomic and
	 * a crashed process releases the lock automatically (PC-16). Falls back to
	 * a timestamped transient only when the cache directory is unwritable.
	 *
	 * @return bool
	 */
	private function acquire_lock(): bool {
		$root = Vary::cacheRoot();
		if ( '' !== $root && Vary::cacheRootIsSafe() ) {
			if ( ! is_dir( $root ) ) {
				@mkdir( $root, 0755, true );
			}
			if ( is_dir( $root ) ) {
				$fp = @fopen( $root . '/.preload.lock', 'c+' );
				if ( false !== $fp ) {
					if ( ! flock( $fp, LOCK_EX | LOCK_NB ) ) {
						fclose( $fp );
						return false;
					}
					ftruncate( $fp, 0 );
					fwrite( $fp, (string) time() );
					fflush( $fp );
					$this->lock_handle = $fp;
					return true;
				}
			}
		}

		// Fallback when the cache directory is not writable.
		$existing = get_transient( self::LOCK_KEY );
		if ( false !== $existing && ( time() - (int) $existing ) < self::LOCK_TTL ) {
			return false;
		}
		set_transient( self::LOCK_KEY, time(), self::LOCK_TTL );
		return true;
	}

	/**
	 * Release the overlap lock.
	 *
	 * @return void
	 */
	private function release_lock(): void {
		if ( is_resource( $this->lock_handle ) ) {
			flock( $this->lock_handle, LOCK_UN );
			fclose( $this->lock_handle );
			$this->lock_handle = null;
			return;
		}
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::LOCK_KEY );
		}
	}

	/**
	 * Per-invocation time budget (E6): half of max_execution_time, floored at 1
	 * second, with a generous default when unlimited (CLI/cron).
	 *
	 * @return int Seconds.
	 */
	private function time_budget_seconds(): int {
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit <= 0 ) {
			$limit = 30;
		}
		return max( 1, (int) floor( $limit / 2 ) );
	}

	/**
	 * Persist the remaining URL queue between invocations.
	 *
	 * @param array<int,string> $queue
	 * @return void
	 */
	private function save_queue( array $queue ): void {
		if ( empty( $queue ) ) {
			delete_transient( self::QUEUE_KEY );
			return;
		}
		set_transient( self::QUEUE_KEY, array_values( array_unique( $queue ) ), $this->queue_ttl() );
	}

	/**
	 * Queue transient TTL: long enough to survive a full preload interval
	 * even when the site interval is longer than 12h (PC-16).
	 *
	 * @return int Seconds.
	 */
	private function queue_ttl(): int {
		$interval = max( 60, (int) ( $this->settings['preload_interval'] ?? 86400 ) );
		return max( self::QUEUE_TTL, min( 7 * 86400, $interval * 2 ) );
	}

	/**
	 * Load the persisted queue.
	 *
	 * @return array<int,string>
	 */
	private function load_queue(): array {
		$queue = get_transient( self::QUEUE_KEY );
		if ( ! is_array( $queue ) ) {
			return array();
		}
		return array_values(
			array_filter(
				array_map( 'strval', $queue ),
				static fn( $url ): bool => '' !== $url
			)
		);
	}

	/**
	 * Merge newly processed URLs into the (bounded) done set.
	 *
	 * @param array<int,string> $done
	 * @return void
	 */
	private function save_done( array $done ): void {
		$previous = $this->done_set();
		$merged   = array_values( array_unique( array_merge( $previous, $done ) ) );
		set_transient( self::DONE_KEY, array_slice( $merged, -self::DONE_MAX ), self::DONE_TTL );
	}

	/**
	 * The processed set.
	 *
	 * @return array<int,string>
	 */
	private function done_set(): array {
		$done = get_transient( self::DONE_KEY );
		if ( ! is_array( $done ) ) {
			return array();
		}
		return array_values(
			array_filter(
				array_map( 'strval', $done ),
				static fn( $url ): bool => '' !== $url
			)
		);
	}

	/**
	 * Drop URLs already processed this cycle from a discovered list.
	 *
	 * @param array<int,string> $urls
	 * @return array<int,string>
	 */
	private function filter_queued( array $urls ): array {
		$done = array_flip( $this->done_set() );
		return array_values( array_filter( $urls, static function ( $url ) use ( $done ) {
			return ! isset( $done[ $url ] );
		} ) );
	}

	/**
	 * Schedule the next drain tick when work remains (E1/E6).
	 *
	 * @return void
	 */
	private function schedule_next(): void {
		if ( ! function_exists( 'wp_schedule_single_event' ) || ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$interval = max( 60, (int) ( $this->settings['preload_interval'] ?? 3600 ) );
		// A dedicated single-event hook, so the recurring preload event never
		// masks a pending queue drain (PC-16).
		if ( ! wp_next_scheduled( 'cosmic_cache_preload_drain' ) ) {
			wp_schedule_single_event( time() + min( 600, $interval ), 'cosmic_cache_preload_drain' );
		}
	}

	/**
	 * Is a discovered URL shaped like a real visitor request (E3)? Applies
	 * exclude_urls and bypass_user_agents so preloaded pages are cacheable the
	 * same way a browser's would be.
	 *
	 * @param string $url
	 * @return bool
	 */
	private function url_eligible( string $url ): bool {
		if ( ! $this->same_host( $url, home_url( '/' ) ) ) {
			return false;
		}
		$env = $this->url_to_env( $url );
		if ( ! $env ) {
			return false;
		}

		$path = (string) ( $env['path'] ?? '/' );
		foreach ( (array) ( $this->settings['exclude_urls'] ?? array() ) as $pattern ) {
			if ( Bypass::matches( (string) $pattern, $path ) ) {
				return false;
			}
		}

		// If the preloader's own UA matches a bypass pattern, that page would
		// never be cached for it → skip to mirror real visitors.
		if ( self::bypass_user_agent_patterns( $this->settings ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Warm a single URL: fetch it, let the capture path store it, then verify
	 * the cache file actually exists before counting it (E5).
	 *
	 * @param string $url
	 * @return bool
	 */
	private function warm( string $url ): bool {
		if ( ! $this->url_eligible( $url ) ) {
			return false;
		}
		if ( ! $this->robots_allowed( $url ) ) {
			return false;
		}
		if ( $this->is_fresh( $url ) ) {
			return false;
		}

		$response = $this->request(
			$url,
			array(
				'headers' => array( 'X-Cosmic-Preload' => '1' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		// Stored == the page actually landed on disk, not HTTP 200.
		return $this->is_fresh( $url );
	}

	/**
	 * Discover URLs from the sitemap or a bounded fallback crawl.
	 *
	 * @return array<int,string>
	 */
	private function discover_urls(): array {
		$sitemap = trim( (string) ( $this->settings['preload_sitemap'] ?? '' ) );

		if ( '' !== $sitemap ) {
			$urls = $this->urls_from_sitemap( $sitemap );
			if ( $urls ) {
				return $urls;
			}
		}

		return $this->fallback_crawl();
	}

	/**
	 * Parse URLs from a sitemap document (supports sitemap index nesting).
	 * Breadth-first with a per-entry depth so every child of an index is
	 * explored up to the documented nesting limit (PC-14).
	 *
	 * @param string $url
	 * @return array<int,string>
	 */
	private function urls_from_sitemap( string $url ): array {
		$found     = array();
		$visited   = array();
		$documents = 0;
		$max_depth = 3;
		$max_docs  = max( 1, (int) ( function_exists( 'apply_filters' ) ? apply_filters( 'cosmic_cache_preload_sitemap_max_documents', 200 ) : 200 ) );
		$queue     = array( array( $url, 0 ) );

		while ( $queue && count( $found ) < $this->max_urls && $documents < $max_docs ) {
			list( $current, $depth ) = array_shift( $queue );
			$key = strtolower( trim( $current ) );
			if ( isset( $visited[ $key ] ) ) {
				continue;
			}
			$visited[ $key ] = true;

			// SSRF guard: only crawl the site's own origin (sitemap, nested
			// sitemap-index <loc>, and every discovered page).
			if ( ! $this->same_host( $current, home_url( '/' ) ) ) {
				continue;
			}

			$xml = $this->fetch_document( $current );
			if ( ! $xml ) {
				continue;
			}
			++$documents;

			// Transparently handle gzipped sitemap documents.
			if ( 0 === strncmp( (string) $xml, "\x1f\x8b", 2 ) && function_exists( 'gzdecode' ) ) {
				$decoded = @gzdecode( (string) $xml );
				if ( false === $decoded ) {
					continue;
				}
				$xml = $decoded;
			}

			if ( preg_match_all( '#<loc>\s*(?:<!\[CDATA\[)?\s*([^<\]\s]+?)\s*(?:\]\]>)?\s*</loc>#i', (string) $xml, $m ) ) {
				foreach ( $m[1] as $loc ) {
					$loc = html_entity_decode( trim( $loc ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					if ( strpos( $loc, '<?xml' ) !== false ) {
						continue;
					}
					if ( 0 !== stripos( $loc, 'http' ) || ! $this->same_host( $loc, home_url( '/' ) ) ) {
						continue;
					}

					$loc_path = (string) parse_url( $loc, PHP_URL_PATH );
					if ( 1 === preg_match( '/\.xml(?:\.gz)?$/i', $loc_path ) ) {
						if ( $depth < $max_depth ) {
							$queue[] = array( $loc, $depth + 1 );
						}
					} else {
						$found[] = $loc;
					}
					if ( count( $found ) >= $this->max_urls ) {
						break;
					}
				}
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Bounded fallback crawl: homepage + linked URLs, max depth 2 (PC-28).
	 * Always fetches the homepage even when it is already fresh, deduplicates
	 * visited URLs and respects url eligibility, robots.txt and max_urls.
	 *
	 * @return array<int,string>
	 */
	private function fallback_crawl(): array {
		$home     = home_url( '/' );
		$found    = array( $home );
		$seen     = array( strtolower( $home ) => true );
		$queue    = array( array( $home, 0 ) );
		$fetched  = 0;
		$max_docs = max( 1, (int) ( function_exists( 'apply_filters' ) ? apply_filters( 'cosmic_cache_preload_fallback_max_documents', 20 ) : 20 ) );

		while ( $queue && count( $found ) < $this->max_urls && $fetched < $max_docs ) {
			list( $current, $depth ) = array_shift( $queue );
			if ( $depth >= 2 ) {
				continue;
			}

			$html = $this->fetch_document( $current );
			++$fetched;
			if ( ! $html ) {
				continue;
			}

			if ( preg_match_all( '#href=["\']([^"\']+)["\']#i', (string) $html, $m ) ) {
				foreach ( $m[1] as $href ) {
					if ( count( $found ) >= $this->max_urls ) {
						break;
					}
					$absolute = $this->absolutize( $href, $current );
					if ( ! $absolute || ! $this->same_host( $absolute, $home ) ) {
						continue;
					}
					$key = strtolower( $absolute );
					if ( isset( $seen[ $key ] ) ) {
						continue;
					}
					$seen[ $key ] = true;
					$found[]      = $absolute;

					if ( $depth + 1 < 2 ) {
						$queue[] = array( $absolute, $depth + 1 );
					}
				}
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Fetch a URL with a bounded timeout, skipping already-fresh files.
	 *
	 * @param string $url
	 * @return string|false Body.
	 */
	private function fetch( string $url ) {
		if ( ! $this->url_eligible( $url ) ) {
			return false;
		}

		// Skip if already fresh in cache.
		if ( $this->is_fresh( $url ) ) {
			return false;
		}

		return $this->fetch_document( $url );
	}

	/**
	 * Fetch a URL document regardless of cache freshness (used for sitemap
	 * discovery and the fallback crawl).
	 *
	 * @param string $url
	 * @return string|false Body.
	 */
	private function fetch_document( string $url ) {
		if ( ! $this->url_eligible( $url ) ) {
			return false;
		}
		if ( ! $this->robots_allowed( $url ) ) {
			return false;
		}

		$response = $this->request(
			$url,
			array(
				'headers' => array(
					'X-Cosmic-Preload' => '1',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Fetch several URLs concurrently.
	 *
	 * @param array<int,string> $urls
	 * @return array<int,bool> 1 = fetch attempted (and stored), 0 = skipped.
	 */
	private function fetch_many( array $urls ): array {
		$fresh = array();
		$todo  = array();
		foreach ( $urls as $i => $url ) {
			if ( $this->url_eligible( $url ) && $this->robots_allowed( $url ) && ! $this->is_fresh( $url ) ) {
				$todo[ $i ]  = $url;
				$fresh[ $i ] = true;
			} else {
				$fresh[ $i ] = false;
			}
		}

		if ( $todo ) {
			foreach ( $todo as $i => $url ) {
				$response = $this->request(
					$url,
					array(
						'headers' => array( 'X-Cosmic-Preload' => '1' ),
					)
				);
				$fresh[ $i ] = ! is_wp_error( $response );
			}
		}

		$out = array();
		foreach ( $urls as $i => $url ) {
			$out[ $i ] = (bool) ( $fresh[ $i ] ?? false );
		}
		return $out;
	}

	/**
	 * Is the URL already cached and unexpired?
	 *
	 * @param string $url
	 * @return bool
	 */
	private function is_fresh( string $url ): bool {
		$env = $this->url_to_env( $url );
		if ( ! $env ) {
			return false;
		}

		// blogId() mirrors the hot-path resolution so preload checks hit the
		// same files that Serve() would (0 on single-site → no blog segment).
		$file = Vary::resolveFile( $this->settings, $env, Vary::blogId( $this->settings, (string) $env['host'] ) );
		if ( '' === $file || ! is_file( $file ) ) {
			return false;
		}

		$ttl = (int) $this->settings['ttl'];
		return 0 === $ttl || ( time() - (int) filemtime( $file ) ) <= $ttl;
	}

	/**
	 * Honour robots.txt: parse User-agent groups, pick the best-matching group
	 * for our UA, and apply prefix-match Disallow/Allow rules (E2). The rules
	 * are cached for a short time and an empty robots.txt is never cached.
	 *
	 * @param string $url
	 * @return bool
	 */
	private function robots_allowed( string $url ): bool {
		$groups = $this->robots_groups();
		if ( empty( $groups ) ) {
			return true;
		}

		$group = $this->robots_group_for_agent( $groups );
		if ( null === $group ) {
			return true;
		}

		$path = (string) parse_url( $url, PHP_URL_PATH );
		if ( '' === $path ) {
			$path = '/';
		}

		$best_disallow = '';
		foreach ( (array) $group['disallow'] as $rule ) {
			$rule = trim( (string) $rule );
			if ( '' === $rule || ! $this->robots_rule_matches( $rule, $path ) ) {
				continue;
			}
			if ( strlen( $rule ) > strlen( $best_disallow ) ) {
				$best_disallow = $rule;
			}
		}

		$best_allow = '';
		foreach ( (array) $group['allow'] as $rule ) {
			$rule = trim( (string) $rule );
			if ( '' === $rule || ! $this->robots_rule_matches( $rule, $path ) ) {
				continue;
			}
			if ( strlen( $rule ) > strlen( $best_allow ) ) {
				$best_allow = $rule;
			}
		}

		if ( '' === $best_disallow ) {
			return true;
		}

		if ( '' === $best_allow ) {
			return false;
		}

		// Longest match wins; on equal length an explicit Allow wins.
		return strlen( $best_allow ) >= strlen( $best_disallow );
	}

	/**
	 * Fetch + parse robots.txt into User-agent groups.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function robots_groups(): array {
		$body = get_transient( self::ROBOTS_KEY );
		if ( false === $body ) {
			$response = $this->request( home_url( '/robots.txt' ), array( 'timeout' => 3 ) );
			$body     = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
			$body     = trim( $body );
			if ( '' !== $body ) {
				// E2: short TTL, never store an empty robots.txt.
				set_transient( self::ROBOTS_KEY, $body, self::ROBOTS_TTL );
			}
		} else {
			$body = trim( (string) $body );
		}

		return $this->parse_robots( $body );
	}

	/**
	 * Select the robots group that applies to our UA: the longest matching
	 * specific group wins; an empty specific group falls back to `*` (PC-15).
	 *
	 * @param array<int,array<string,mixed>> $groups
	 * @return array<string,array>|null
	 */
	private function robots_group_for_agent( array $groups ): ?array {
		$wildcard = null;
		$specific = null;
		$best     = '';

		foreach ( $groups as $group ) {
			$agents = isset( $group['agents'] ) && is_array( $group['agents'] ) ? $group['agents'] : array();
			foreach ( $agents as $agent ) {
				$agent = trim( (string) $agent );
				if ( '' === $agent ) {
					continue;
				}
				if ( '*' === $agent ) {
					if ( null === $wildcard ) {
						$wildcard = $group;
					}
					continue;
				}
				if ( 0 === stripos( self::USER_AGENT, $agent ) && strlen( $agent ) > strlen( $best ) ) {
					$specific = $group;
					$best     = $agent;
				}
			}
		}

		if ( null !== $specific && ! $this->robots_group_has_rules( $specific ) ) {
			// An empty specific group must not shadow the wildcard group.
			return $wildcard;
		}

		return $specific ?? $wildcard;
	}

	/**
	 * Does a group contain at least one non-empty rule?
	 *
	 * @param array<string,mixed> $group
	 * @return bool
	 */
	private function robots_group_has_rules( array $group ): bool {
		foreach ( array( 'allow', 'disallow' ) as $key ) {
			foreach ( (array) ( $group[ $key ] ?? array() ) as $rule ) {
				if ( '' !== trim( (string) $rule ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Match a robots path rule supporting `*` wildcards and a trailing `$`
	 * end anchor, applied as a prefix match otherwise (PC-15).
	 *
	 * @param string $rule
	 * @param string $path
	 * @return bool
	 */
	private function robots_rule_matches( string $rule, string $path ): bool {
		if ( '' === $rule ) {
			return false;
		}
		if ( 0 === strpos( $rule, '/' ) && false === strpos( $rule, '*' ) && '$' !== substr( $rule, -1 ) ) {
			return 0 === strpos( $path, $rule );
		}

		$anchored_end = '$' === substr( $rule, -1 );
		if ( $anchored_end ) {
			$rule = substr( $rule, 0, -1 );
		}
		$parts   = explode( '*', $rule );
		$pattern = '';
		foreach ( $parts as $i => $part ) {
			if ( $i > 0 ) {
				$pattern .= '.*';
			}
			$pattern .= preg_quote( $part, '#' );
		}
		return 1 === preg_match( '#^' . $pattern . ( $anchored_end ? '$' : '' ) . '#', $path );
	}

	/**
	 * Parse a robots.txt document into groups of allow/disallow rules.
	 * Consecutive User-agent lines before the first rule share one group;
	 * a User-agent after rules starts a new group (PC-15).
	 *
	 * @param string $body
	 * @return array<int,array<string,mixed>>
	 */
	private function parse_robots( string $body ): array {
		$groups     = array();
		$current    = null;
		$rules_seen = false;

		foreach ( preg_split( '/\R/', $body ) ?: array() as $raw ) {
			$line = trim( $raw );
			if ( '' === $line || 0 === strpos( $line, '#' ) ) {
				continue;
			}

			// Strip inline comments.
			$hash = strpos( $line, '#' );
			if ( false !== $hash ) {
				$line = trim( substr( $line, 0, $hash ) );
			}

			$colon = strpos( $line, ':' );
			if ( false === $colon ) {
				continue;
			}

			$field = strtolower( trim( substr( $line, 0, $colon ) ) );
			$value = trim( substr( $line, $colon + 1 ) );

			if ( 'user-agent' === $field ) {
				if ( null === $current || $rules_seen ) {
					$groups[]   = array( 'agents' => array(), 'allow' => array(), 'disallow' => array() );
					$current    = count( $groups ) - 1;
					$rules_seen = false;
				}
				if ( '' !== $value ) {
					$groups[ $current ]['agents'][] = $value;
				}
				continue;
			}

			if ( null === $current ) {
				continue;
			}

			if ( 'disallow' === $field ) {
				$rules_seen                         = true;
				$groups[ $current ]['disallow'][] = $value;
			} elseif ( 'allow' === $field ) {
				$rules_seen                      = true;
				$groups[ $current ]['allow'][] = $value;
			}
		}

		return $groups;
	}

	/**
	 * Parse a URL into a normalized env array (mirrors Purger's private helper).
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
	 * Convert a relative href into an absolute URL.
	 *
	 * @param string $href
	 * @param string $base
	 * @return string|null
	 */
	private function absolutize( string $href, string $base ): ?string {
		if ( 0 === strpos( $href, '#' ) || 0 === strpos( $href, 'mailto:' ) || 0 === strpos( $href, 'tel:' ) ) {
			return null;
		}
		return $this->resolve_url( $href, $base );
	}

	/**
	 * Resolve an absolute or relative URL against a base URL.
	 *
	 * @param string $location
	 * @param string $base
	 * @return string|null
	 */
	private function resolve_url( string $location, string $base ): ?string {
		$location = trim( $location );
		if ( '' === $location ) {
			return null;
		}
		if ( preg_match( '#^https?://#i', $location ) ) {
			return $location;
		}

		$parts = parse_url( $base );
		if ( ! $parts || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		$origin = $scheme . '://' . (string) $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );

		if ( 0 === strpos( $location, '//' ) ) {
			return $scheme . ':' . $location;
		}
		if ( 0 === strpos( $location, '/' ) ) {
			return $origin . $this->normalize_path( $location );
		}
		if ( 0 === strpos( $location, '?' ) ) {
			return $origin . ( $parts['path'] ?? '/' ) . $location;
		}

		$base_path = (string) ( $parts['path'] ?? '/' );
		$dir       = substr( $base_path, 0, (int) strrpos( $base_path, '/' ) + 1 );
		return $origin . $this->normalize_path( $dir . $location );
	}

	/**
	 * Normalize dot segments in a URL path.
	 *
	 * @param string $path
	 * @return string
	 */
	private function normalize_path( string $path ): string {
		$query = '';
		$qpos  = strpos( $path, '?' );
		if ( false !== $qpos ) {
			$query = substr( $path, $qpos );
			$path  = substr( $path, 0, $qpos );
		}
		$segments = explode( '/', $path );
		$out      = array();
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				array_pop( $out );
				continue;
			}
			$out[] = $segment;
		}
		$trailing = '' !== $path && '/' === substr( $path, -1 );
		return '/' . implode( '/', $out ) . ( $trailing && $out ? '/' : '' ) . $query;
	}

	/**
	 * Same-origin check (scheme + host + effective port, no userinfo).
	 *
	 * @param string $url
	 * @param string $base
	 * @return bool
	 */
	private function same_host( string $url, string $base ): bool {
		$a = parse_url( $url );
		$b = parse_url( $base );
		if ( ! is_array( $a ) || ! is_array( $b ) || empty( $a['host'] ) || empty( $b['host'] ) ) {
			return false;
		}
		if ( isset( $a['user'] ) || isset( $a['pass'] ) ) {
			return false;
		}
		$scheme_a = strtolower( (string) ( $a['scheme'] ?? '' ) );
		$scheme_b = strtolower( (string) ( $b['scheme'] ?? '' ) );
		if ( ! in_array( $scheme_a, array( 'http', 'https' ), true ) || $scheme_a !== $scheme_b ) {
			return false;
		}
		if ( strtolower( (string) $a['host'] ) !== strtolower( (string) $b['host'] ) ) {
			return false;
		}
		$port_a = isset( $a['port'] ) ? (int) $a['port'] : ( 'https' === $scheme_a ? 443 : 80 );
		$port_b = isset( $b['port'] ) ? (int) $b['port'] : ( 'https' === $scheme_b ? 443 : 80 );
		return $port_a === $port_b;
	}

	/**
	 * Perform a same-origin GET, validating every redirect hop and never
	 * following cross-origin/unsafe redirects.
	 *
	 * @param string              $url
	 * @param array<string,mixed> $args
	 * @return mixed Response or WP_Error.
	 */
	private function request( string $url, array $args = array() ) {
		$current = $url;
		$defaults = array(
			'timeout'     => 5,
			'redirection' => 0,
			'user-agent'  => self::USER_AGENT,
		);

		for ( $hop = 0; $hop <= 3; $hop++ ) {
			if ( ! $this->same_host( $current, home_url( '/' ) ) ) {
				return new \WP_Error( 'cosmic_unsafe_url', 'Preloader refused a non-same-origin URL.' );
			}

			$request_args                = array_merge( $defaults, $args );
			$request_args['redirection'] = 0;
			if ( function_exists( 'wp_safe_remote_get' ) ) {
				$response = wp_safe_remote_get( $current, $request_args );
			} else {
				$request_args['reject_unsafe_urls'] = true;
				$response = wp_remote_get( $current, $request_args );
			}

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = function_exists( 'wp_remote_retrieve_response_code' )
				? (int) wp_remote_retrieve_response_code( $response )
				: 0;
			if ( $code < 300 || $code >= 400 || $hop >= 3 ) {
				return $response;
			}

			$location = $this->response_header( $response, 'location' );
			if ( '' === $location ) {
				return $response;
			}
			$next = $this->resolve_url( $location, $current );
			if ( null === $next || ! $this->same_host( $next, home_url( '/' ) ) ) {
				return new \WP_Error( 'cosmic_unsafe_redirect', 'Preloader refused a cross-origin redirect.' );
			}
			$current = $next;
		}

		return new \WP_Error( 'cosmic_too_many_redirects', 'Preloader exceeded the redirect limit.' );
	}

	/**
	 * Read a response header across WP_Http array/object shapes.
	 *
	 * @param mixed  $response
	 * @param string $name
	 * @return string
	 */
	private function response_header( $response, string $name ): string {
		if ( function_exists( 'wp_remote_retrieve_header' ) ) {
			$value = wp_remote_retrieve_header( $response, $name );
			if ( is_array( $value ) ) {
				$value = end( $value );
			}
			return is_string( $value ) ? trim( $value ) : '';
		}
		$headers = array();
		if ( is_array( $response ) && isset( $response['headers'] ) ) {
			$headers = is_array( $response['headers'] ) ? $response['headers'] : array();
		} elseif ( is_object( $response ) && isset( $response->headers ) && is_object( $response->headers ) ) {
			$headers = get_object_vars( $response->headers );
		}
		$headers = array_change_key_case( (array) $headers, CASE_LOWER );
		$value   = $headers[ strtolower( $name ) ] ?? '';
		if ( is_array( $value ) ) {
			$value = end( $value );
		}
		return is_string( $value ) ? trim( $value ) : '';
	}
}
