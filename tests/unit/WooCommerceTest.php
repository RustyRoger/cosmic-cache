<?php
/**
 * WooCommerce integration regression tests (LC-7).
 *
 * @package cosmic-cache
 */

namespace CosmicCache\Tests {

	use PHPUnit\Framework\TestCase;

	class WooCommerceTest extends TestCase {

		/**
		 * Run a scenario in a fresh PHP process so fake WooCommerce/WC_Product
		 * classes do not leak into the rest of the unit suite.
		 *
		 * @param string $scenario
		 * @return string
		 */
		private function run_scenario( string $scenario ): string {
			$root = dirname( __DIR__, 2 );
			$code = <<<'PHP'
namespace CosmicCache {
	class Plugin {
		public static $purged = array();
		public static function instance() { return new self(); }
		public function purger() {
			return new class {
				public function purge_urls( $urls ) {
					Plugin::$purged[] = array_values( (array) $urls );
					return count( (array) $urls );
				}
			};
		}
	}
}
namespace {
	class WooCommerce {}
	class WC_Product {
		private $id;
		public function __construct( $id = 0 ) { $this->id = (int) $id; }
		public function get_id() { return $this->id; }
	}
	class WC_Product_Variation extends WC_Product {
		private $parent;
		public function __construct( $id = 0, $parent = 0 ) { parent::__construct( $id ); $this->parent = (int) $parent; }
		public function get_parent_id() { return $this->parent; }
	}

	$GLOBALS['hooks']    = array();
	$GLOBALS['settings'] = array();
	function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['hooks'][ $tag ] = array( 'callback' => $callback, 'args' => $accepted_args );
	}
	function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['hooks'][ $tag ] = array( 'callback' => $callback, 'args' => $accepted_args );
	}
	function apply_filters( $tag, $value ) {
		if ( isset( $GLOBALS['hooks'][ $tag ] ) ) {
			return call_user_func( $GLOBALS['hooks'][ $tag ]['callback'], $value );
		}
		return $value;
	}
	function wc_get_page_id( $page ) { return 'shop' === $page ? 9 : 0; }
	function get_permalink( $id ) {
		$map = array(
			9   => 'https://example.com/shop/',
			123 => 'https://example.com/product/parent/',
			456 => 'https://example.com/product/variation/',
		);
		return $map[ (int) $id ] ?? 'https://example.com/?p=' . (int) $id;
	}
	function get_post_status( $id ) { return 'publish'; }
	function get_post_type( $id ) { return 123 === (int) $id ? 'product' : 'product_variation'; }
	function wp_get_post_parent_id( $id ) { return 456 === (int) $id ? 123 : 0; }

	require ROOT . '/vendor/autoload.php';

	$wc = new \CosmicCache\Integration\WooCommerce();
	SCENARIO
}
PHP;
			$code = str_replace( 'ROOT', var_export( $root, true ), $code );
			$code = str_replace( 'SCENARIO', $scenario, $code );

			exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' 2>&1', $out, $status );
			$this->assertSame( 0, (int) $status, implode( "\n", (array) $out ) );
			return implode( "\n", (array) $out );
		}

		public function test_crud_stock_and_variation_hooks_purge_product_and_shop(): void {
			$out = $this->run_scenario(
				'$expected = array(
					"woocommerce_new_product",
					"woocommerce_update_product",
					"woocommerce_product_set_stock",
					"woocommerce_product_set_stock_status",
					"woocommerce_variation_set_stock",
					"woocommerce_variation_set_stock_status",
					"woocommerce_save_product_variation",
					"save_post_product",
					"wp_trash_post",
				);
				$missing = array();
				foreach ( $expected as $hook ) {
					if ( ! isset( $GLOBALS["hooks"][ $hook ] ) ) {
						$missing[] = $hook;
					}
				}
				// CRUD update callback receives a product ID.
				call_user_func( $GLOBALS["hooks"]["woocommerce_update_product"]["callback"], 123, new WC_Product( 123 ) );
				// Variation callback purges the variation and resolves its parent.
				call_user_func( $GLOBALS["hooks"]["woocommerce_save_product_variation"]["callback"], 456 );
				$urls = array();
				foreach ( \CosmicCache\Plugin::$purged as $batch ) {
					$urls = array_merge( $urls, $batch );
				}
				$urls = array_values( array_unique( $urls ) );
				sort( $urls );
				$missing = array_values( array_unique( $missing ) );
				echo "__MISSING__" . json_encode( $missing ) . "__URLS__" . json_encode( $urls );'
			);

			$this->assertStringContainsString( '__MISSING__[]', $out );
			$json = substr( $out, strpos( $out, '__URLS__' ) + 8 );
			$urls = json_decode( $json, true );
			$this->assertIsArray( $urls );
			$this->assertContains( 'https://example.com/product/parent/', $urls );
			$this->assertContains( 'https://example.com/product/variation/', $urls );
			$this->assertContains( 'https://example.com/shop/', $urls );
		}

		public function test_settings_add_cart_cookie_and_excluded_paths(): void {
			$out = $this->run_scenario(
				'$filtered = apply_filters( "cosmic_cache_settings", array( "cache_cookies" => array(), "exclude_urls" => array( "/cart" ) ) );
				echo "__COOKIES__" . json_encode( $filtered["cache_cookies"] ) . "__URLS__" . json_encode( $filtered["exclude_urls"] );'
			);

			$this->assertStringContainsString( '__COOKIES__["woocommerce_items_in_cart"]', $out );
			$json = substr( $out, strpos( $out, '__URLS__' ) + 8 );
			$urls = json_decode( $json, true );
			$this->assertIsArray( $urls );
			$this->assertContains( '/cart', $urls );
			$this->assertContains( '/checkout', $urls );
			$this->assertContains( '/my-account', $urls );
		}
	}
}
