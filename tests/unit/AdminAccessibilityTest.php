<?php
/**
 * Admin markup accessibility tests (UI-H1, UI-L1, UI-L2).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests {

	use CosmicCache\Admin\SettingsPage;
	use CosmicCache\Config;
	use PHPUnit\Framework\TestCase;

	class AdminAccessibilityTest extends TestCase {

		public static function setUpBeforeClass(): void {
			require_once dirname( __DIR__, 2 ) . '/views/field-helpers.php';
		}

		private function render_view( string $tab, array $overrides = array() ): string {
			$GLOBALS['cosmic_test_options'] = array( Config::OPTION_KEY => array_merge( Config::defaults(), $overrides ) );
			$settings = array_merge( Config::defaults(), $overrides );
			ob_start();
			include SettingsPage::view_for( $tab );
			return (string) ob_get_clean();
		}

		public function test_every_field_helper_has_unique_id_label_and_describedby(): void {
			$settings = array( 'sample_text' => 'value', 'sample_list' => array( 'a', 'b' ), 'sample_check' => true );
			$out = '';
			ob_start();
			\cosmic_field_checkbox( 'sample_check', 'Check label', 'Check description', $settings );
			\cosmic_field_text( 'sample_text', 'Text label', 'Text description', $settings );
			\cosmic_field_list( 'sample_list', 'List label', 'List description', $settings );
			\cosmic_field_textarea_list( 'sample_textarea_list', 'Textarea list label', 'List area description', $settings );
			\cosmic_field_textarea( 'sample_textarea', 'Textarea label', 'Textarea description', $settings );
			\cosmic_field_select( 'sample_select', 'Select label', 'Select description', array( 'a' => 'A' ), $settings );
			$out = (string) ob_get_clean();

			$ids = array();
			preg_match_all( '/<(?:input|textarea|select)[^>]*\bid="([^"]+)"/', $out, $matches );
			$ids = $matches[1];
			$this->assertSame( $ids, array_values( array_unique( $ids ) ), 'Control ids must be unique.' );

			foreach ( $ids as $id ) {
				$this->assertStringContainsString( '<label for="' . $id . '">', $out, "Missing label for {$id}" );
			}

			foreach ( array(
				'cosmic-cache-sample-check-description',
				'cosmic-cache-sample-text-description',
				'cosmic-cache-sample-list-description',
				'cosmic-cache-sample-textarea-list-description',
				'cosmic-cache-sample-textarea-description',
				'cosmic-cache-sample-select-description',
			) as $desc_id ) {
				$this->assertStringContainsString( 'aria-describedby="' . $desc_id . '"', $out, "Missing aria-describedby for {$desc_id}" );
				$this->assertStringContainsString( 'id="' . $desc_id . '"', $out, "Missing description paragraph {$desc_id}" );
			}

			// Checkbox accessible name is the short label, not the long description.
			$this->assertMatchesRegularExpression(
				'/<input type="checkbox" id="cosmic-cache-sample-check"[^>]*value="1"[^>]*aria-describedby="cosmic-cache-sample-check-description"/',
				$out
			);
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_all_settings_tab_controls_have_labels_and_matching_ids(): void {
			foreach ( array( 'page-cache', 'optimization', 'cdn', 'object-cache', 'tools' ) as $tab ) {
				$out = $this->render_view( $tab );
				preg_match_all( '/<(?:input|select|textarea)\b[^>]*>/', $out, $controls );
				$seen = array();
				foreach ( $controls[0] as $tag ) {
					if ( false !== strpos( $tag, 'type="hidden"' ) ) {
						continue;
					}
					$id = '';
					if ( preg_match( '/\bid="([^"]+)"/', $tag, $m ) ) {
						$id = $m[1];
					}
					$this->assertNotSame( '', $id, "Control without id in {$tab}: {$tag}" );
					$this->assertArrayNotHasKey( $id, $seen, "Duplicate id {$id} in {$tab}" );
					$seen[ $id ] = true;
					$this->assertStringContainsString( 'for="' . $id . '"', $out, "Control id={$id} has no label in {$tab}" );
				}
			}
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_settings_page_marks_active_tab_with_aria_current(): void {
			$GLOBALS['cosmic_test_user_can'] = true;
			$_GET['tab'] = 'cdn';
			$GLOBALS['cosmic_test_options'] = array( Config::OPTION_KEY => Config::defaults() );

			ob_start();
			( new SettingsPage() )->render_page();
			$out = (string) ob_get_clean();

			$this->assertMatchesRegularExpression( '/class="nav-tab nav-tab-active" href="[^"]*tab=cdn" aria-current="page"/', $out );
			$this->assertSame( 1, substr_count( $out, 'aria-current="page"' ) );
		}

		/**
		 * @runInSeparateProcess
		 */
		public function test_redis_password_field_shows_textual_state_without_fake_input(): void {
			$out = $this->render_view( 'object-cache' );

			$this->assertStringNotContainsString( 'type="password"', $out );
			$this->assertStringContainsString( 'cosmic-secret-status', $out );
			$this->assertStringContainsString( 'COSMIC_CACHE_REDIS_PASSWORD', $out );
		}

		public function test_redis_password_field_reports_configured_state(): void {
			ob_start();
			\cosmic_field_password( 'object_cache_password', 'Redis password', 'Read from wp-config.php.', true );
			$on = (string) ob_get_clean();
			$this->assertStringContainsString( 'Configured — the password is read from COSMIC_CACHE_REDIS_PASSWORD', $on );
			$this->assertStringNotContainsString( 'Not configured', $on );

			ob_start();
			\cosmic_field_password( 'object_cache_password', 'Redis password', 'Read from wp-config.php.', false );
			$off = (string) ob_get_clean();
			$this->assertStringContainsString( 'Not configured — define COSMIC_CACHE_REDIS_PASSWORD', $off );
		}
	}
}
