<?php
/**
 * Checkout: remember who the shopper was, and fire checkout_completed on the thank-you page.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * 1. When the order is created (classic checkout AND the Checkout block, which never runs
 *    the classic hook), this runs inside the shopper's own request, so their cookies are
 *    readable. The `tt_ref` visitor cookie and the ad platform cookies are saved on the
 *    order; the order webhook sends them later from a background job.
 * 2. On the thank-you page, `checkout_completed` fires with transaction_id = order id,
 *    which is also the event id used to deduplicate it with the server-side Purchase.
 */
class TrueTracked_Checkout {

	const META_REF     = '_truetracked_ref';
	const META_CTX     = '_truetracked_ctx';
	const META_CC_SENT = '_truetracked_cc_sent';

	/** Cookies worth keeping for server-side matching. Values are short; only these names. */
	const COOKIES = array( 'tt_sid', '_fbp', '_fbc', '_ga', '_gcl_aw', '_gcl_gb', '_gcl_dc', '_ttp', 'ttclid', '_uetmsclkid', '_epik', '_scid', '__oppref', '__obref' );

	/**
	 * Order id seen by woocommerce_thankyou on this request (custom thank-you pages).
	 *
	 * @var int
	 */
	private static $thankyou_order_id = 0;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'capture_classic' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'capture' ), 10, 1 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'remember_thankyou' ), 1, 1 );
		add_action( 'wp_footer', array( __CLASS__, 'print_thankyou_event' ), 20 );
	}

	/**
	 * Classic checkout hook adapter.
	 *
	 * @param int           $order_id Order id.
	 * @param array         $posted   Posted data (unused).
	 * @param WC_Order|null $order    Order.
	 * @return void
	 */
	public static function capture_classic( $order_id, $posted = array(), $order = null ) {
		self::capture( $order instanceof WC_Order ? $order : wc_get_order( $order_id ) );
	}

	/**
	 * Save the visitor id and cookie snapshot on the order.
	 *
	 * @param WC_Order|false $order Order.
	 * @return void
	 */
	public static function capture( $order ) {
		if ( ! $order instanceof WC_Order || ! TrueTracked_Settings::is_connected() ) {
			return;
		}

		$ctx = array();
		foreach ( self::COOKIES as $name ) {
			if ( isset( $_COOKIE[ $name ] ) ) {
				$ctx[ $name ] = substr( sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ), 0, 500 );
			}
		}
		// GA4 session cookies are named _ga_<measurement id>.
		foreach ( $_COOKIE as $name => $value ) {
			if ( is_string( $name ) && 0 === strpos( $name, '_ga_' ) && strlen( $name ) < 40 ) {
				$ctx[ sanitize_key( $name ) ] = substr( sanitize_text_field( wp_unslash( $value ) ), 0, 200 );
			}
		}

		$ref = TrueTracked_Frontend::current_ref();
		if ( '' !== $ref ) {
			$order->update_meta_data( self::META_REF, $ref );
		}
		$order->update_meta_data( self::META_CTX, wp_json_encode( $ctx ) );
		$order->save_meta_data();
	}

	/**
	 * Custom thank-you pages (CartFlows, FunnelKit, Elementor) run this hook outside
	 * the order-received endpoint.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function remember_thankyou( $order_id ) {
		self::$thankyou_order_id = (int) $order_id;
	}

	/**
	 * The order shown on this thank-you page.
	 *
	 * - WooCommerce's order-received page: the id comes from the URL, so it must match the
	 *   order key in the URL (as WooCommerce's own page checks), or a guessed id would
	 *   print someone else's order.
	 * - Custom thank-you pages (CartFlows, FunnelKit, Elementor) hand the order to the
	 *   `woocommerce_thankyou` hook from server code; their URLs often carry no `key`.
	 * - Anything else: a developer can supply the id with `truetracked_thankyou_order_id`.
	 *
	 * @return WC_Order|null
	 */
	private static function current_order() {
		global $wp;
		$order_id = 0;
		$from_url = false;
		if ( is_order_received_page() && isset( $wp->query_vars['order-received'] ) ) {
			$order_id = absint( $wp->query_vars['order-received'] );
			$from_url = true;
		} elseif ( self::$thankyou_order_id ) {
			$order_id = self::$thankyou_order_id;
		}

		/**
		 * Filters the order id of the current confirmation page. Use it for a custom
		 * thank-you page that is neither WooCommerce's order-received page nor runs the
		 * woocommerce_thankyou hook. Return 0 for "not a confirmation page".
		 *
		 * @param int $order_id Detected order id (0 if none).
		 */
		$filtered = absint( apply_filters( 'truetracked_thankyou_order_id', $order_id ) );
		if ( $filtered !== $order_id ) {
			$order_id = $filtered;
			$from_url = false;
		}
		if ( ! $order_id ) {
			return null;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return null;
		}
		if ( $from_url ) {
			// The order key in WooCommerce's order-received URL is the access check, as on
			// WooCommerce's own page.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified against the order key.
			$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
			if ( ! hash_equals( $order->get_order_key(), (string) $key ) ) {
				return null;
			}
		}
		return $order;
	}

	/**
	 * Print checkout_completed once per order.
	 *
	 * @return void
	 */
	public static function print_thankyou_event() {
		if ( ! TrueTracked_Frontend::should_track() ) {
			return;
		}
		$order = self::current_order();
		// Failed and cancelled orders are skipped. Unpaid ones (bank transfer, cash on
		// delivery) still count; the order webhook waits for payment.
		if ( ! $order || $order->has_status( array( 'failed', 'cancelled' ) ) || $order->get_meta( self::META_CC_SENT ) ) {
			return;
		}

		$props = self::event_props( $order );
		$js    = '(function(){try{var p=' . wp_json_encode( $props ) . ';p.external_id=(window.__tt&&window.__tt.ref)||"";'
			. 'window.truetracked("track","checkout_completed",p);}catch(e){}})();';
		wp_print_inline_script_tag( $js, array_merge( array( 'id' => 'truetracked-purchase' ), TrueTracked_Frontend::no_optimize_attributes() ) );

		$order->update_meta_data( self::META_CC_SENT, time() );
		$order->save_meta_data();
	}

	/**
	 * Event properties, in the field names the browser pixels (Meta, GA4, TikTok, ...)
	 * read.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function event_props( $order ) {
		$items = array();
		foreach ( $order->get_items() as $line ) {
			if ( ! $line instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product_id   = (int) $line->get_product_id();
			$variation_id = (int) $line->get_variation_id();
			$quantity     = max( 1, (int) $line->get_quantity() );
			$product      = $line->get_product();
			$items[]      = array(
				'item_id'       => (string) $product_id,
				'item_variant'  => (string) ( $variation_id ? $variation_id : $product_id ),
				'item_sku'      => $product ? (string) $product->get_sku() : '',
				'item_name'     => TrueTracked_Products::clean( $line->get_name() ),
				'item_category' => TrueTracked_Products::first_category( $product_id ),
				'item_brand'    => TrueTracked_Products::brand( $product_id ),
				'price'         => round( (float) $line->get_subtotal() / $quantity, wc_get_price_decimals() ),
				'quantity'      => $quantity,
			);
		}

		$country = $order->get_billing_country() ? $order->get_billing_country() : $order->get_shipping_country();

		return array(
			'transaction_id' => (string) $order->get_id(),
			'value'          => (float) $order->get_total(),
			'sub_total'      => (float) $order->get_subtotal(),
			'tax'            => (float) $order->get_total_tax(),
			'shipping'       => (float) $order->get_shipping_total(),
			'currency'       => $order->get_currency(),
			'coupon'         => implode( ',', $order->get_coupon_codes() ),
			'items'          => $items,
			'email'          => (string) $order->get_billing_email(),
			'phone'          => (string) ( $order->get_billing_phone() ? $order->get_billing_phone() : $order->get_shipping_phone() ),
			'customer_id'    => $order->get_customer_id() ? (string) $order->get_customer_id() : '',
			'first_name'     => (string) $order->get_billing_first_name(),
			'last_name'      => (string) $order->get_billing_last_name(),
			'city'           => (string) ( $order->get_billing_city() ? $order->get_billing_city() : $order->get_shipping_city() ),
			'region'         => (string) ( $order->get_billing_state() ? $order->get_billing_state() : $order->get_shipping_state() ),
			'postal_code'    => (string) ( $order->get_billing_postcode() ? $order->get_billing_postcode() : $order->get_shipping_postcode() ),
			'country'        => (string) $country,
			'street'         => (string) $order->get_billing_address_1(),
			'new_customer'   => TrueTracked_Orders::is_new_customer( $order ),
		);
	}
}
