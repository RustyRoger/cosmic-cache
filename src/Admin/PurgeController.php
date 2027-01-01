<?php
/**
 * Authenticated AJAX purge handlers (SPEC §11).
 *
 * Actions: cosmic_purge_all, cosmic_purge_urls, cosmic_preload.
 * Guarded by capability manage_options + nonce cosmic_cache_admin.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Admin;

final class PurgeController {

	public function __construct() {
		add_action( 'wp_ajax_cosmic_purge_all', array( $this, 'purge_all' ) );
		add_action( 'wp_ajax_cosmic_purge_urls', array( $this, 'purge_urls' ) );
		add_action( 'wp_ajax_cosmic_preload', array( $this, 'preload' ) );
		add_action( 'wp_ajax_cosmic_critical_generate', array( $this, 'critical_generate' ) );
		add_action( 'wp_ajax_cosmic_critical_apply', array( $this, 'critical_apply' ) );
		add_action( 'wp_ajax_cosmic_critical_discard', array( $this, 'critical_discard' ) );
		add_action( 'wp_ajax_cosmic_critical_revert', array( $this, 'critical_revert' ) );
	}

	/**
	 * Verify capability + nonce; wp_send_json on failure.
	 *
	 * @return void
	 */
	private function authorize(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'cosmic-cache' ) ), 403 );
		}
		$nonce = isset( $_POST['nonce'] ) ? sanitize_key( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'cosmic_cache_admin' ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid nonce.', 'cosmic-cache' ) ), 403 );
		}
	}

	public function purge_all(): void {
		$this->authorize();
		$count   = \CosmicCache\Plugin::instance()->purger()->purge_all();
		$message = sprintf(
			/* translators: %s: number of cache files removed. */
			_n( 'Cache purged (%s file removed).', 'Cache purged (%s files removed).', $count, 'cosmic-cache' ),
			number_format_i18n( $count )
		);
		wp_send_json_success(
			array(
				'message' => $message,
				'files'   => (int) $count,
			)
		);
	}

	public function purge_urls(): void {
		$this->authorize();

		$raw = isset( $_POST['urls'] ) ? (string) wp_unslash( $_POST['urls'] ) : '';
		$urls = array_values( array_filter( array_map( 'trim', preg_split( '/\R|,/', $raw ) ?: array() ) ) );

		if ( ! $urls ) {
			wp_send_json_error( array( 'message' => __( 'No URLs provided.', 'cosmic-cache' ) ), 400 );
		}

		$report  = \CosmicCache\Plugin::instance()->purger()->purge_urls_report( $urls );
		$total   = (int) $report['urls'];
		$files   = (int) $report['files'];
		$missing = array_values( array_map( 'strval', (array) $report['missing'] ) );

		$message = sprintf(
			/* translators: %s: number of URLs processed. */
			_n( 'Processed %s URL.', 'Processed %s URLs.', $total, 'cosmic-cache' ),
			number_format_i18n( $total )
		) . ' ' . sprintf(
			/* translators: %s: number of cache files removed. */
			_n( '%s cache file removed.', '%s cache files removed.', $files, 'cosmic-cache' ),
			number_format_i18n( $files )
		);
		if ( $missing ) {
			$message .= ' ' . sprintf(
				/* translators: %s: number of URLs that had no cached files. */
				_n( '%s URL had no cached files.', '%s URLs had no cached files.', count( $missing ), 'cosmic-cache' ),
				number_format_i18n( count( $missing ) )
			);
		}

		wp_send_json_success(
			array(
				'message' => $message,
				'urls'    => $total,
				'files'   => $files,
				'missing' => $missing,
			)
		);
	}

	public function preload(): void {
		$this->authorize();

		$settings = \CosmicCache\Config::runtime();
		if ( empty( $settings['enabled'] ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Preload skipped: the page cache is disabled.', 'cosmic-cache' ),
					'reason'  => 'disabled',
				),
				409
			);
		}

		// A smaller admin batch keeps the AJAX request short; remaining URLs
		// stay in the durable queue and drain via the scheduled event (F-17).
		$preloader = new \CosmicCache\Cache\Preloader( $settings, 10 );
		$report    = $preloader->run_with_report();
		$reason    = (string) $report['reason'];

		if ( 'locked' === $reason ) {
			wp_send_json_error(
				array(
					'message' => __( 'Preload skipped: another preload run is already in progress. Try again once it finishes.', 'cosmic-cache' ),
					'reason'  => 'locked',
				),
				409
			);
		}

		if ( 'bypass_user_agent' === $reason ) {
			wp_send_json_error(
				array(
					'message'  => sprintf(
						/* translators: %s: comma-separated bypass user-agent patterns matching the preloader. */
						__( 'Preload skipped: these bypass user-agent patterns also match the preloader user agent (Cosmic Cache Preloader/1.0): %s. Adjust or remove them to let preload cache pages.', 'cosmic-cache' ),
						implode( ', ', array_map( 'strval', $report['warnings'] ) )
					),
					'reason'   => 'bypass_user_agent',
					'warnings' => $report['warnings'],
				),
				409
			);
		}

		if ( 'disabled' === $reason ) {
			wp_send_json_error(
				array(
					'message' => __( 'Preload skipped: the page cache is disabled.', 'cosmic-cache' ),
					'reason'  => 'disabled',
				),
				409
			);
		}

		$requested = (int) $report['requested'];
		$stored    = (int) $report['stored'];
		$pending   = (int) $report['pending'];

		if ( 'no_urls' === $reason ) {
			$message = __( 'Preload found no eligible URLs to crawl.', 'cosmic-cache' );
		} elseif ( 'up_to_date' === $reason ) {
			$message = __( 'Preload finished: all discovered URLs are already cached and fresh.', 'cosmic-cache' );
		} elseif ( 'in_progress' === $reason ) {
			$message = sprintf(
				/* translators: 1: requested count, 2: cached count, 3: queued URLs. */
				__( 'Preload batch finished: %1$s requested, %2$s cached. %3$s URLs queued for background processing.', 'cosmic-cache' ),
				number_format_i18n( $requested ),
				number_format_i18n( $stored ),
				number_format_i18n( $pending )
			);
		} else {
			$message = sprintf(
				/* translators: 1: requested count, 2: cached count. */
				__( 'Preload finished: %1$s requested, %2$s cached.', 'cosmic-cache' ),
				number_format_i18n( $requested ),
				number_format_i18n( $stored )
			);
		}

		wp_send_json_success(
			array(
				'message'   => $message,
				'reason'    => $reason,
				'requested' => $requested,
				'stored'    => $stored,
				'pending'   => $pending,
				'warnings'  => $report['warnings'],
			)
		);
	}

	/**
	 * Generate a critical-CSS draft for review (never applies it).
	 *
	 * v1 analyzes the homepage only; the generator supports more URLs via
	 * WP-CLI. May take several seconds — admin/CLI context only.
	 *
	 * @return void
	 */
	public function critical_generate(): void {
		$this->authorize();

		if ( ! class_exists( 'DOMDocument' ) ) {
			wp_send_json_error( array( 'message' => __( 'Critical CSS generation needs the PHP DOM extension (ext-dom), which is not available on this server.', 'cosmic-cache' ) ), 500 );
		}

		$urls = function_exists( 'home_url' ) ? array( home_url( '/' ) ) : array();
		$generator = new \CosmicCache\Optimization\CriticalGenerator();
		$result    = $generator->run( $urls, \CosmicCache\Config::runtime() );

		if ( isset( $result['error'] ) ) {
			wp_send_json_error( array( 'message' => (string) $result['error'] ), 500 );
		}

		\CosmicCache\Optimization\CriticalCSS::saveDraft( $result );
		$saved = \CosmicCache\Optimization\CriticalCSS::draft();

		wp_send_json_success( $this->draft_payload( $saved ?: $result ) );
	}

	/**
	 * Apply the reviewed draft as the live snippet (backs up for revert).
	 *
	 * @return void
	 */
	public function critical_apply(): void {
		$this->authorize();

		$draft = \CosmicCache\Optimization\CriticalCSS::draft();
		if ( ! $draft ) {
			wp_send_json_error( array( 'message' => __( 'No generated draft to apply.', 'cosmic-cache' ) ), 400 );
		}

		$force = ! empty( $_POST['force'] );
		if ( ! empty( $draft['over_cap'] ) && ! $force ) {
			wp_send_json_error(
				array(
					'message'  => __( 'Draft exceeds the inline size cap. Confirm to apply it anyway.', 'cosmic-cache' ),
					'over_cap' => true,
				),
				409
			);
		}

		if ( \CosmicCache\Optimization\CriticalCSS::applyDraft( \CosmicCache\Config::loadWithoutIntegrations() ) ) {
			wp_send_json_success( array( 'message' => __( 'Critical CSS applied (previous snippet kept for revert).', 'cosmic-cache' ) ) );
		}

		wp_send_json_error( array( 'message' => __( 'Could not apply the draft.', 'cosmic-cache' ) ), 500 );
	}

	/**
	 * Discard the draft without applying it.
	 *
	 * @return void
	 */
	public function critical_discard(): void {
		$this->authorize();

		\CosmicCache\Optimization\CriticalCSS::discardDraft();
		wp_send_json_success( array( 'message' => __( 'Draft discarded.', 'cosmic-cache' ) ) );
	}

	/**
	 * Restore the pre-apply snippet.
	 *
	 * @return void
	 */
	public function critical_revert(): void {
		$this->authorize();

		if ( \CosmicCache\Optimization\CriticalCSS::revert() ) {
			wp_send_json_success( array( 'message' => __( 'Critical CSS reverted to the previous snippet.', 'cosmic-cache' ) ) );
		}

		wp_send_json_error( array( 'message' => __( 'No previous snippet to revert to.', 'cosmic-cache' ) ), 400 );
	}

	/**
	 * Review payload shared by generate (fresh draft) responses.
	 *
	 * @param array<string,mixed> $result Generator result array.
	 * @return array<string,mixed>
	 */
	private function draft_payload( array $result ): array {
		return array(
			'message'     => sprintf(
				/* translators: 1: rules kept, 2: rules dropped, 3: draft bytes. */
				__( 'Draft ready: %1$d rules kept, %2$d dropped, %3$d bytes. Review it below, then Apply or Discard.', 'cosmic-cache' ),
				(int) ( $result['kept'] ?? 0 ),
				(int) ( $result['dropped'] ?? 0 ),
				(int) ( $result['bytes'] ?? 0 )
			),
			'kept'        => (int) ( $result['kept'] ?? 0 ),
			'dropped'     => (int) ( $result['dropped'] ?? 0 ),
			'bytes'       => (int) ( $result['bytes'] ?? 0 ),
			'total_bytes' => (int) ( $result['total_bytes'] ?? 0 ),
			'urls'        => array_values( (array) ( $result['urls'] ?? array() ) ),
			'warnings'    => array_values( (array) ( $result['warnings'] ?? array() ) ),
			'over_cap'    => ! empty( $result['over_cap'] ),
			'review_html' => \CosmicCache\Admin\SettingsPage::critical_review_html( $result ),
		);
	}
}
