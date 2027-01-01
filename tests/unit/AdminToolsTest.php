<?php
/**
 * Admin Tools/debug/notice helpers and settings feedback tests (F-04, F-12,
 * F-13, F-18, F-19).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests {

	use CosmicCache\Admin\Notice;
	use CosmicCache\Admin\SettingsPage;
	use CosmicCache\Config;
	use PHPUnit\Framework\TestCase;

	class AdminToolsTest extends TestCase {

		private function debug_file(): string {
			return Config::cacheDir() . '/' . Config::DEBUG_FILE;
		}

		private function remove_debug_file(): void {
			$file = $this->debug_file();
			if ( is_file( $file ) ) {
				@unlink( $file );
			}
		}

		public function test_debug_log_tail_reads_only_the_last_lines_of_a_large_file(): void {
			$file = $this->debug_file();
			@mkdir( dirname( $file ), 0755, true );
			$lines = array();
			for ( $i = 1; $i <= 5000; $i++ ) {
				$lines[] = 'line ' . $i . ' ' . str_repeat( 'x', 50 );
			}
			file_put_contents( $file, implode( "\n", $lines ) . "\n" );

			try {
				$tail = Config::debugLogTail( 100 );
				$rows = explode( "\n", rtrim( $tail, "\n" ) );
				$this->assertCount( 100, $rows );
				$this->assertStringStartsWith( 'line 4901 ', $rows[0] );
				$this->assertStringStartsWith( 'line 5000 ', $rows[99] );
				$this->assertStringNotContainsString( 'line 1 ', $tail );

				$small = Config::debugLogTail( 10, 130 );
				foreach ( explode( "\n", rtrim( $small, "\n" ) ) as $row ) {
					$this->assertMatchesRegularExpression( '/^line \d+ x+$/', $row );
				}
			} finally {
				$this->remove_debug_file();
			}
		}

		public function test_advanced_cache_marker_check_reads_only_the_header(): void {
			$dir  = sys_get_temp_dir() . '/cosmic-notice-' . bin2hex( random_bytes( 4 ) );
			@mkdir( $dir, 0755, true );
			$file = $dir . '/advanced-cache.php';

			try {
				file_put_contents( $file, "<?php\n/**\n * Cosmic Cache — advanced-cache drop-in.\n */\n" );
				$this->assertTrue( Notice::advanced_cache_is_cosmic( $file ) );

				file_put_contents( $file, "<?php\n/** another drop-in */\n" );
				$this->assertFalse( Notice::advanced_cache_is_cosmic( $file ) );

				file_put_contents( $file, str_repeat( 'x', Notice::ADVANCED_CACHE_HEADER_BYTES + 100 ) . 'Cosmic Cache — advanced-cache drop-in' );
				$this->assertFalse( Notice::advanced_cache_is_cosmic( $file ) );

				$this->assertFalse( Notice::advanced_cache_is_cosmic( $dir . '/missing.php' ) );
			} finally {
				@unlink( $file );
				@rmdir( $dir );
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_tools_view_has_noscript_disabled_preload_and_debug_instructions(): void {
			$settings = array_merge(
				Config::defaults(),
				array(
					'enabled'            => false,
					'bypass_user_agents' => array( '*Preloader*' ),
					'debug'              => false,
				)
			);

			ob_start();
			include SettingsPage::view_for( 'tools' );
			$out = (string) ob_get_clean();

			$this->assertStringContainsString( 'role="status" aria-live="polite" aria-atomic="true"', $out );
			$this->assertStringContainsString( '<noscript>', $out );
			$this->assertStringContainsString( 'wp cosmic purge', $out );
			$this->assertStringContainsString( 'data-cosmic-action="preload" disabled="disabled"', $out );
			$this->assertStringContainsString( 'Enable the page cache to use Preload.', $out );
			$this->assertStringContainsString( 'Preload cannot cache pages while these bypass user-agent patterns', $out );
			$this->assertStringContainsString( 'Debug logging is off. Enable it with "wp cosmic debug on" or by defining COSMIC_CACHE_DEBUG as true in wp-config.php.', $out );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_tools_view_renders_bounded_debug_tail_and_active_hint(): void {
			$file = $this->debug_file();
			@mkdir( dirname( $file ), 0755, true );
			$lines = array();
			for ( $i = 1; $i <= 150; $i++ ) {
				$lines[] = 'log-line-' . $i;
			}
			file_put_contents( $file, implode( "\n", $lines ) . "\n" );
			$settings = array_merge( Config::defaults(), array( 'debug' => true ) );

			try {
				ob_start();
				include SettingsPage::view_for( 'tools' );
				$out = (string) ob_get_clean();

				$this->assertStringContainsString( '<label for="cosmic-debug-log" class="screen-reader-text">Debug log</label>', $out );
				$this->assertStringContainsString( 'id="cosmic-debug-log"', $out );
				$this->assertStringContainsString( 'log-line-150', $out );
				$this->assertStringNotContainsString( 'log-line-1\n', $out );
				$this->assertStringContainsString( 'Debug logging is on. Disable it with "wp cosmic debug off"', $out );
			} finally {
				$this->remove_debug_file();
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_settings_page_renders_settings_saved_and_error_notices(): void {
			$GLOBALS['cosmic_test_user_can']         = true;
			$GLOBALS['cosmic_test_user_logged_in'] = false;
			$GLOBALS['cosmic_test_settings_errors'] = array(
				array( 'setting' => Config::OPTION_KEY, 'code' => 'settings_updated', 'message' => 'Settings saved.', 'type' => 'success' ),
				array( 'setting' => Config::OPTION_KEY, 'code' => 'cosmic_cache_invalid_cdn_url', 'message' => 'The CDN URL must be a valid http(s) origin.', 'type' => 'error' ),
			);
			$_GET['tab'] = 'page-cache';
			$GLOBALS['cosmic_test_options'] = array( Config::OPTION_KEY => Config::defaults() );

			ob_start();
			( new SettingsPage() )->render_page();
			$out = (string) ob_get_clean();

			$this->assertStringContainsString( 'notice-success', $out );
			$this->assertStringContainsString( 'Settings saved.', $out );
			$this->assertStringContainsString( 'notice-error', $out );
			$this->assertStringContainsString( 'The CDN URL must be a valid http(s) origin.', $out );
		}
	}
}
