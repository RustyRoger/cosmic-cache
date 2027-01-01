<?php
/**
 * Admin notice severity, prefix and dedup tests (UI-M7, UI-M8).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests {

	use CosmicCache\Admin\Notice;
	use CosmicCache\Config;
	use PHPUnit\Framework\TestCase;

	class NoticeTest extends TestCase {

		/** @var mixed */
		private $get;

		protected function setUp(): void {
			$this->get                         = $_GET;
			$_GET                              = array();
			$GLOBALS['cosmic_test_options']    = array( Config::OPTION_KEY => Config::defaults() );
			$GLOBALS['cosmic_test_transients'] = array();
			$GLOBALS['cosmic_test_user_can']   = true;
		}

		protected function tearDown(): void {
			$_GET = $this->get;
		}

		private function render(): string {
			ob_start();
			( new Notice() )->render();
			return (string) ob_get_clean();
		}

		public function test_blocking_activation_failures_render_as_error_with_prefix(): void {
			$GLOBALS['cosmic_test_transients']['cosmic_cache_notice'] = 'wp_content_readonly';
			$out = $this->render();

			$this->assertStringContainsString(
				'<div class="notice notice-error"><p><strong>Cosmic Cache:</strong> Cosmic Cache could not write to wp-content. Cache is disabled.</p></div>',
				$out
			);
			$this->assertArrayNotHasKey( 'cosmic_cache_notice', $GLOBALS['cosmic_test_transients'] );
		}

		public function test_compatibility_activation_notice_is_warning(): void {
			$GLOBALS['cosmic_test_transients']['cosmic_cache_notice'] = 'advanced_cache_foreign';
			$out = $this->render();

			$this->assertStringContainsString( 'notice-warning', $out );
			$this->assertStringContainsString(
				'Cosmic Cache found an existing advanced-cache.php it did not generate and left it untouched.',
				$out
			);
		}

		public function test_write_failures_scale_from_warning_to_error(): void {
			$GLOBALS['cosmic_test_options']['cosmic_cache_write_failures'] = 5;
			$out = $this->render();
			$this->assertStringContainsString( '<div class="notice notice-warning">', $out );
			$this->assertStringContainsString( 'Cosmic Cache had 5 cache write failures.', $out );

			$GLOBALS['cosmic_test_options']['cosmic_cache_write_failures'] = 150;
			$out = $this->render();
			$this->assertStringContainsString( '<div class="notice notice-error">', $out );
			$this->assertStringContainsString( 'caching is effectively broken', $out );
		}

		public function test_admin_tool_one_shot_notice_uses_requested_severity(): void {
			$GLOBALS['cosmic_test_transients']['cosmic_cache_admin_notice'] = array( 'type' => 'error', 'message' => 'Purge failed.' );
			$out = $this->render();
			$this->assertStringContainsString( 'notice-error is-dismissible', $out );
			$this->assertStringContainsString( 'Purge failed.', $out );

			$GLOBALS['cosmic_test_transients']['cosmic_cache_admin_notice'] = array( 'type' => 'success', 'message' => 'Cache purged.' );
			$out = $this->render();
			$this->assertStringContainsString( 'notice-success is-dismissible', $out );
			$this->assertStringContainsString( 'Cache purged.', $out );
		}

		public function test_identical_messages_are_deduplicated_within_a_request(): void {
			$notice = new Notice();
			$method = new \ReflectionMethod( Notice::class, 'echo_notice' );
			$method->setAccessible( true );

			ob_start();
			$method->invoke( $notice, 'warning', 'Duplicate message.' );
			$method->invoke( $notice, 'warning', 'Duplicate message.' );
			$out = (string) ob_get_clean();

			$this->assertSame( 1, substr_count( $out, 'Duplicate message.' ) );
		}

		public function test_object_cache_notice_is_suppressed_on_its_settings_tab(): void {
			$available = \CosmicCache\ObjectCache\Status::available_backends();
			if ( in_array( 'redis', $available, true ) ) {
				$this->markTestSkipped( 'Redis extension is available in this environment.' );
			}
			$GLOBALS['cosmic_test_options'][ Config::OPTION_KEY ] = array_merge(
				Config::defaults(),
				array( 'object_cache_enabled' => true, 'object_cache_backend' => 'redis' )
			);

			$out = $this->render();
			$this->assertStringContainsString( 'Cosmic Cache object cache is enabled with backend', $out );

			$_GET = array( 'page' => 'cosmic-cache', 'tab' => 'object-cache' );
			$out  = $this->render();
			$this->assertStringNotContainsString( 'Cosmic Cache object cache is enabled with backend', $out );
		}

		public function test_notice_prefix_is_extracted_for_translation(): void {
			$pot = (string) file_get_contents( dirname( __DIR__, 2 ) . '/languages/cosmic-cache.pot' );
			$this->assertStringContainsString( 'msgid "Cosmic Cache:"', $pot );
		}

		public function test_admin_assets_use_wordpress_notice_classes_not_hex_colors(): void {
			$js  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.js' );
			$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/admin.css' );

			$this->assertStringContainsString( 'notice-success', $js );
			$this->assertStringContainsString( 'notice-error', $js );
			$this->assertStringContainsString( 'dashicons', $js );
			$this->assertDoesNotMatchRegularExpression( '/#[0-9a-fA-F]{3,6}\b/', $css );
		}
	}
}
