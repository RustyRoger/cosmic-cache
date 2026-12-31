<?php
/**
 * WooCommerce integration (SPEC §13).
 *
 * - Never caches cart/checkout/account pages (rely on the standard
 *   exclude_urls mechanism).
 * - Varies pages on cart contents via the `woocommerce_items_in_cart` cookie.
 * - Purges product + shop page on product save.
 *
 * @package cosmic-cache
 */

declare( strict_types=1 );

namespace CosmicCache\Integration;

final class WooCommerce {

	public function __construct() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_filter( 'cosmic_cache_settings', array( $this, 'settings' ) );

		// WooCommerce CRUD writes bypass save_post: cover create/update,
		// stock quantity/status changes and variation saves (LC-7).
		add_action( 'woocommerce_new_product', array( $this, 'purge_product' ), 10, 2 );
		add_action( 'woocommerce_update_product', array( $this, 'purge_product' ), 10, 2 );
		add_action( 'woocommerce_product_set_stock', array( $this, 'purge_product' ) );
		add_action( 'woocommerce_product_set_stock_status', array( $this, 'purge_product' ) );
		add_action( 'woocommerce_variation_set_stock', array( $this, 'purge_variation' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( $this, 'purge_variation' ) );
		add_action( 'woocommerce_save_product_variation', array( $this, 'purge_variation' ), 10, 2 );
		add_action( 'save_post_product', array( $this, 'purge_product_save' ), 10, 2 );
		add_action( 'wp_trash_post', array( $this, 'purge_product_trash' ) );
	}

	/**
	 * Add the cart cookie to the vary key + exclude checkout/account URLs.
	 *
	 * @param array<string,mixed> $settings
	 * @return array<string,mixed>
	 */
	public function settings( array $settings ): array {
		if ( ! in_array( 'woocommerce_items_in_cart', (array) $settings['cache_cookies'], true ) ) {
			$settings['cache_cookies'][] = 'woocommerce_items_in_cart';
		}

		$wc_paths = array( '/cart', '/checkout', '/my-account' );
		foreach ( $wc_paths as $path ) {
			$found = false;
			foreach ( (array) $settings['exclude_urls'] as $pattern ) {
				if ( false !== strpos( $pattern, $path ) ) {
					$found = true;
					break;
				}
			}
			if ( ! $found ) {
				$settings['exclude_urls'][] = $path;
			}
		}

		return $settings;
	}

	/**
	 * Purge product + shop page.
	 *
	 * @param mixed $product_id Product ID, WC_Product or WP_Post.
	 * @param mixed $product    Optional WC_Product or WP_Post object.
	 * @return void
	 */
	public function purge_product( $product_id, $product = null ): void {
		$id = $this->resolve_product_id( $product_id, $product );
		if ( $id <= 0 ) {
			return;
		}

		$urls = array();
		if ( function_exists( 'get_permalink' ) ) {
			$link = get_permalink( $id );
			if ( is_string( $link ) && '' !== $link ) {
				$urls[] = $link;
			}
		}

		$shop = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
		if ( $shop > 0 && function_exists( 'get_permalink' ) ) {
			$shop_link = get_permalink( $shop );
			if ( is_string( $shop_link ) && '' !== $shop_link ) {
				$urls[] = $shop_link;
			}
		}

		if ( $urls ) {
			\CosmicCache\Plugin::instance()->purger()->purge_urls( array_values( array_unique( $urls ) ) );
		}
	}

	/**
	 * Resolve the product ID from a CRUD hook payload (ID, WP_Post or
	 * WC_Product object).
	 *
	 * @param mixed $product_id   First hook argument.
	 * @param mixed $product      Optional product object.
	 * @return int
	 */
	private function resolve_product_id( $product_id, $product = null ): int {
		if ( $product_id instanceof \WC_Product ) {
			return (int) $product_id->get_id();
		}
		if ( is_object( $product_id ) ) {
			if ( method_exists( $product_id, 'get_id' ) ) {
				return (int) $product_id->get_id();
			}
			$vars = get_object_vars( $product_id );
			return isset( $vars['ID'] ) ? (int) $vars['ID'] : 0;
		}
		if ( $product instanceof \WC_Product ) {
			return (int) $product->get_id();
		}
		return is_numeric( $product_id ) ? (int) $product_id : 0;
	}

	/**
	 * Purge a variation and its parent product + shop page (LC-7).
	 *
	 * @param mixed $variation_id     Variation ID or WC_Product_Variation.
	 * @param mixed $index_or_product Optional variation index/product arg.
	 * @return void
	 */
	public function purge_variation( $variation_id, $index_or_product = null ): void {
		$id = $this->resolve_product_id( $variation_id, $index_or_product );
		if ( $id <= 0 ) {
			return;
		}

		$this->purge_product( $id );

		$parent = 0;
		if ( is_object( $variation_id ) && method_exists( $variation_id, 'get_parent_id' ) ) {
			$parent = (int) $variation_id->get_parent_id();
		} elseif ( function_exists( 'wp_get_post_parent_id' ) ) {
			$parent = (int) wp_get_post_parent_id( $id );
		}
		if ( $parent > 0 && $parent !== $id ) {
			$this->purge_product( $parent );
		}
	}

	/**
	 * Purge a product after a save_post_product event when published.
	 *
	 * @param int      $post_id
	 * @param \WP_Post $post
	 * @return void
	 */
	public function purge_product_save( $post_id, $post ): void {
		if ( 'publish' === get_post_status( $post_id ) ) {
			$this->purge_product( $post_id, $post );
		}
	}

	/**
	 * Purge product, variation and parent when trashed.
	 *
	 * @param int $post_id
	 * @return void
	 */
	public function purge_product_trash( $post_id ): void {
		$type = function_exists( 'get_post_type' ) ? get_post_type( $post_id ) : '';
		if ( 'product' === $type ) {
			$this->purge_product( $post_id );
		} elseif ( 'product_variation' === $type ) {
			$this->purge_variation( $post_id );
		}
	}
}
