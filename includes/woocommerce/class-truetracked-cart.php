<?php
/**
 * Cart events: add / remove to cart, cart viewed, checkout started.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * Instead of hooking every add-to-cart button style (classic AJAX, blocks, mini-cart,
 * theme-specific, page-reload adds, "?add-to-cart=" links), the script watches
 * WooCommerce's own `woocommerce_cart_hash` cookie. When it changes, it reads the cart
 * once from `?wc-ajax=truetracked_cart` and diffs it against the last copy it saw:
 * the difference is the add / remove. Every way of changing the cart changes that
 * cookie, and nothing is requested while the cart stays the same.
 *
 * The endpoint is read-only: it returns the current visitor's own cart and is never
 * cached. Logic: assets/js/truetracked-wc.js.
 */
class TrueTracked_Cart {

	const AJAX_ACTION = 'truetracked_cart';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wc_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_cart' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
	}

	/**
	 * Enqueue the cart watcher.
	 *
	 * @return void
	 */
	public static function enqueue() {
		if ( ! TrueTracked_Frontend::should_track() ) {
			return;
		}
		wp_enqueue_script(
			'truetracked-wc',
			TRUETRACKED_URL . 'assets/js/truetracked-wc.js',
			array(),
			TRUETRACKED_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		$config = array(
			'cartUrl'         => WC_AJAX::get_endpoint( self::AJAX_ACTION ),
			'currency'        => get_woocommerce_currency(),
			// Some themes / plugins make the checkout page report as the cart page too; it is the checkout.
			'isCart'          => is_cart() && ! is_checkout(),
			'isCheckout'      => is_checkout() && ! is_order_received_page(),
			// The cart empties after an order: not a removal (see the script header).
			'isOrderReceived' => is_order_received_page(),
		);
		wp_add_inline_script( 'truetracked-wc', 'window.__ttWc=' . wp_json_encode( $config ) . ';', 'before' );
	}

	/**
	 * GET ?wc-ajax=truetracked_cart → the current cart, in event item shape.
	 *
	 * @return void
	 */
	public static function ajax_cart() {
		nocache_headers();
		$items = array();
		$value = 0.0;
		$hash  = '';

		if ( function_exists( 'WC' ) && WC()->cart ) {
			$hash = (string) WC()->cart->get_cart_hash();
			foreach ( WC()->cart->get_cart() as $line ) {
				$product = isset( $line['data'] ) ? $line['data'] : null;
				if ( ! $product instanceof WC_Product ) {
					continue;
				}
				$product_id   = (int) $line['product_id'];
				$variation_id = (int) $line['variation_id'];
				$quantity     = (int) $line['quantity'];
				$price        = (float) wc_get_price_to_display( $product );
				$items[]      = array(
					'item_id'       => (string) $product_id,
					'item_variant'  => (string) ( $variation_id ? $variation_id : $product_id ),
					'item_sku'      => (string) $product->get_sku(),
					'item_name'     => TrueTracked_Products::clean( $product->get_name() ),
					'item_category' => TrueTracked_Products::first_category( $product_id ),
					'item_brand'    => TrueTracked_Products::brand( $product_id ),
					'price'         => $price,
					'quantity'      => $quantity,
				);
				$value       += $price * $quantity;
			}
		}

		wp_send_json(
			array(
				'hash'     => $hash,
				'currency' => get_woocommerce_currency(),
				'items'    => $items,
				'value'    => round( $value, wc_get_price_decimals() ),
			)
		);
	}
}
