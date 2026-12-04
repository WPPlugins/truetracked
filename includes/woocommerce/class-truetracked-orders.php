<?php
/**
 * Order webhook: sends each order to TrueTracked once it counts as a sale.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * Two events, both to {tracker}/webhook/woocommerce:
 *
 * - `order.paid`: the first time an order becomes processing, completed or on-hold.
 *   on-hold covers bank transfer / cheque, real sales still waiting for money.
 *   pending, failed and the block checkout's draft never send. Goes to the ad platforms.
 * - `order.updated`: any later change of an order already sent (status, refund, edit), one
 *   per order per minute however many saves happen. The tracker rewrites the order's money /
 *   status and never sends it to an ad platform again.
 * Past orders are not imported: without visits from before the install they cannot be
 * attributed.
 *
 * Everything runs from Action Scheduler (ships with WooCommerce) so checkout never waits on
 * TrueTracked; network errors and 5xx retry with backoff. Retries are safe: the tracker
 * answers a repeated order as a duplicate.
 */
class TrueTracked_Orders {

	const HOOK        = 'truetracked_send_order';
	const HOOK_UPDATE = 'truetracked_send_order_update';
	const META_SENT   = '_truetracked_sent';
	const COUNTS      = array( 'processing', 'completed', 'on-hold' );

	/** Wait after a change before sending it, so a burst of saves sends one update. */
	const UPDATE_DELAY = 60;

	/** Seconds to wait before retry 1, 2, 3, 4, 5. */
	const BACKOFF = array( 60, 300, 1800, 7200, 43200 );

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 10, 3 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'maybe_queue' ), 10, 1 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'maybe_queue_update' ), 10, 1 );
		add_action( 'woocommerce_update_order', array( __CLASS__, 'maybe_queue_update' ), 10, 1 );
		add_action( self::HOOK, array( __CLASS__, 'send' ), 10, 2 );
		add_action( self::HOOK_UPDATE, array( __CLASS__, 'send_update' ), 10, 2 );
	}

	/**
	 * Log to WooCommerce > Status > Logs, source "truetracked".
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @return void
	 */
	public static function log( $level, $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => 'truetracked' ) );
		}
	}

	/**
	 * Status change hook adapter.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Old status.
	 * @param string   $to       New status.
	 * @return void
	 */
	public static function on_status_changed( $order_id, $from, $to ) {
		if ( in_array( $to, self::COUNTS, true ) ) {
			self::maybe_queue( $order_id );
		}
		// An order already sent: any status change (paid, refunded, cancelled) is an update.
		self::maybe_queue_update( $order_id );
	}

	/**
	 * Queue one update for an order already sent. Saves often come in bursts (status,
	 * refund, notes), so a pending update absorbs the rest; it is built when it runs, from
	 * the order as it is then.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function maybe_queue_update( $order_id ) {
		$order_id = (int) $order_id;
		if ( ! $order_id || ! TrueTracked_Settings::is_connected() ) {
			return;
		}
		if ( false !== as_has_scheduled_action( self::HOOK_UPDATE, array( $order_id, 0 ), TrueTracked_Plugin::AS_GROUP ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! $order->get_meta( self::META_SENT ) ) {
			return;
		}
		as_schedule_single_action( time() + self::UPDATE_DELAY, self::HOOK_UPDATE, array( $order_id, 0 ), TrueTracked_Plugin::AS_GROUP );
	}

	/**
	 * Queue the order once.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function maybe_queue( $order_id ) {
		$order_id = (int) $order_id;
		if ( ! $order_id || ! TrueTracked_Settings::is_connected() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return;
		}
		if ( ! $order->has_status( self::COUNTS ) || $order->get_meta( self::META_SENT ) ) {
			return;
		}
		if ( false !== as_has_scheduled_action( self::HOOK, array( $order_id, 0 ), TrueTracked_Plugin::AS_GROUP ) ) {
			return;
		}
		as_enqueue_async_action( self::HOOK, array( $order_id, 0 ), TrueTracked_Plugin::AS_GROUP );
	}

	/**
	 * New vs returning: any earlier order from the same customer (account, else billing
	 * email) that counted as a sale.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function is_new_customer( $order ) {
		$customer = $order->get_customer_id() ? $order->get_customer_id() : $order->get_billing_email();
		if ( ! $customer ) {
			return true;
		}
		$query   = array(
			'customer' => $customer,
			'status'   => array_map(
				static function ( $s ) {
					return 'wc-' . $s;
				},
				self::COUNTS
			),
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- one id, with limit 1: no measurable cost.
			'exclude'  => array( $order->get_id() ),
			'limit'    => 1,
			'return'   => 'ids',
		);
		$created = $order->get_date_created();
		if ( $created ) {
			$query['date_created'] = '<' . $created->getTimestamp();
		}
		return empty( wc_get_orders( $query ) );
	}

	/**
	 * Address in the shape the tracker maps (plus readable country / state names).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $type  billing|shipping.
	 * @return array
	 */
	private static function address( $order, $type ) {
		$get     = static function ( $field ) use ( $order, $type ) {
			$method = 'get_' . $type . '_' . $field;
			return method_exists( $order, $method ) ? (string) $order->$method() : '';
		};
		$country = $get( 'country' );
		$state   = $get( 'state' );
		$names   = WC()->countries ? WC()->countries->get_countries() : array();
		$states  = ( WC()->countries && $country ) ? WC()->countries->get_states( $country ) : array();

		return array(
			'first_name'   => $get( 'first_name' ),
			'last_name'    => $get( 'last_name' ),
			'company'      => $get( 'company' ),
			'address_1'    => $get( 'address_1' ),
			'city'         => $get( 'city' ),
			'state'        => $state,
			'state_name'   => ( is_array( $states ) && isset( $states[ $state ] ) ) ? TrueTracked_Products::clean( $states[ $state ] ) : '',
			'postcode'     => $get( 'postcode' ),
			'country'      => $country,
			'country_name' => isset( $names[ $country ] ) ? TrueTracked_Products::clean( $names[ $country ] ) : '',
			'email'        => 'billing' === $type ? $get( 'email' ) : '',
			'phone'        => $get( 'phone' ),
		);
	}

	/**
	 * The webhook body.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $event order.paid | order.updated.
	 * @return array
	 */
	public static function payload( $order, $event = 'order.paid' ) {
		$lines = array();
		foreach ( $order->get_items() as $line ) {
			if ( ! $line instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $line->get_product();
			$lines[] = array(
				'product_id'   => (int) $line->get_product_id(),
				'variation_id' => (int) $line->get_variation_id(),
				'sku'          => $product ? (string) $product->get_sku() : '',
				'name'         => TrueTracked_Products::clean( $line->get_name() ),
				'quantity'     => (int) $line->get_quantity(),
				'subtotal'     => (float) $line->get_subtotal(),
				'total'        => (float) $line->get_total(),
			);
		}

		$coupons = array();
		foreach ( $order->get_items( 'coupon' ) as $coupon ) {
			$coupons[] = array(
				'code'   => (string) $coupon->get_code(),
				'amount' => (float) $coupon->get_discount(),
			);
		}

		$created  = $order->get_date_created();
		$modified = $order->get_date_modified();
		$paid     = $order->get_date_paid();
		$ctx      = json_decode( (string) $order->get_meta( TrueTracked_Checkout::META_CTX ), true );

		return array(
			'event' => $event,
			'site'  => TrueTracked_Api::site_host(),
			'order' => array(
				'id'                  => $order->get_id(),
				'number'              => (string) $order->get_order_number(),
				'status'              => $order->get_status(),
				'created_at_gmt'      => $created ? $created->format( DATE_ATOM ) : '',
				'modified_at_gmt'     => $modified ? $modified->format( DATE_ATOM ) : '',
				'paid_at_gmt'         => $paid ? $paid->format( DATE_ATOM ) : '',
				'currency'            => $order->get_currency(),
				'prices_include_tax'  => (bool) $order->get_prices_include_tax(),
				'total'               => (float) $order->get_total(),
				'subtotal'            => (float) $order->get_subtotal(),
				'discount_total'      => (float) $order->get_discount_total(),
				'total_tax'           => (float) $order->get_total_tax(),
				'shipping_total'      => (float) $order->get_shipping_total(),
				// Refunds so far: the tracker turns these into the order's current amounts.
				'total_refunded'      => (float) $order->get_total_refunded(),
				'tax_refunded'        => (float) $order->get_total_tax_refunded(),
				'shipping_refunded'   => (float) $order->get_total_shipping_refunded(),
				'coupons'             => $coupons,
				'line_items'          => $lines,
				'billing'             => self::address( $order, 'billing' ),
				'shipping'            => self::address( $order, 'shipping' ),
				'customer_id'         => (int) $order->get_customer_id(),
				'customer_note'       => (string) $order->get_customer_note(),
				'payment_method'      => (string) $order->get_payment_method(),
				'created_via'         => (string) $order->get_created_via(),
				'customer_ip'         => (string) $order->get_customer_ip_address(),
				'customer_user_agent' => (string) $order->get_customer_user_agent(),
				'order_received_url'  => (string) $order->get_checkout_order_received_url(),
				'is_new_customer'     => self::is_new_customer( $order ),
				// WooCommerce's own Order Attribution (8.5+): the session's landing URL and referrer.
				'attribution'         => array(
					'session_entry' => (string) $order->get_meta( '_wc_order_attribution_session_entry' ),
					'referrer'      => (string) $order->get_meta( '_wc_order_attribution_referrer' ),
					'source_type'   => (string) $order->get_meta( '_wc_order_attribution_source_type' ),
				),
			),
			'tt'    => array(
				'ref'     => (string) $order->get_meta( TrueTracked_Checkout::META_REF ),
				'cookies' => is_array( $ctx ) ? $ctx : new stdClass(),
			),
		);
	}

	/**
	 * POST one order event, signed. Filterable body.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $event Event name.
	 * @return array{code:int, body:array, error:string}
	 */
	private static function post( $order, $event ) {
		/**
		 * Filters the order data sent to TrueTracked (e.g. to fill a field a custom
		 * checkout stores elsewhere). Keep the shape; the tracker maps known keys only.
		 *
		 * @param array    $payload Webhook body.
		 * @param WC_Order $order   Order.
		 */
		$payload = apply_filters( 'truetracked_order_payload', self::payload( $order, $event ), $order );
		$url     = TrueTracked_Settings::tracker_url() . '/webhook/woocommerce?workspace_id=' . rawurlencode( (string) TrueTracked_Settings::get( 'workspace_id' ) );
		return TrueTracked_Api::signed_post( $url, (array) $payload, 10 );
	}

	/**
	 * Whether a reply means "accepted". A 2xx with dropped=no_integration means the site was
	 * disconnected on the TrueTracked side: recorded for the settings page.
	 *
	 * @param array $result Reply.
	 * @param int   $order_id Order id (for the log).
	 * @return bool|null True accepted, false refused for good, null worth retrying.
	 */
	private static function outcome( array $result, $order_id ) {
		$code = $result['code'];
		if ( $code >= 200 && $code < 300 ) {
			if ( isset( $result['body']['dropped'] ) && 'no_integration' === $result['body']['dropped'] ) {
				TrueTracked_Settings::update( array( 'last_webhook_error' => __( 'TrueTracked says this site is not connected. Reconnect it.', 'truetracked' ) ) );
				self::log( 'error', sprintf( 'Order %d dropped: site not connected on TrueTracked.', $order_id ) );
				return false;
			}
			return true;
		}
		// 4xx other than rate limits will not get better by retrying.
		return ( 0 === $code || $code >= 500 || 429 === $code ) ? null : false;
	}

	/**
	 * Retry later, or give up and record the error.
	 *
	 * @param string $hook     Action hook.
	 * @param int    $order_id Order id.
	 * @param int    $attempt  Attempt that failed.
	 * @param array  $result   Reply.
	 * @param bool   $retry    Whether retrying can help.
	 * @return void
	 */
	private static function retry_or_fail( $hook, $order_id, $attempt, array $result, $retry ) {
		if ( $retry && $attempt < count( self::BACKOFF ) ) {
			as_schedule_single_action( time() + self::BACKOFF[ $attempt ], $hook, array( $order_id, $attempt + 1 ), TrueTracked_Plugin::AS_GROUP );
			self::log( 'warning', sprintf( 'Order %d not sent (%s), retry %d scheduled.', $order_id, $result['error'], $attempt + 1 ) );
			return;
		}
		/* translators: 1: order id, 2: error. */
		$message = sprintf( __( 'Order %1$d could not be sent: %2$s', 'truetracked' ), $order_id, $result['error'] );
		TrueTracked_Settings::update( array( 'last_webhook_error' => $message ) );
		self::log( 'error', $message );
	}

	/**
	 * Mark an order as sent.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private static function mark_sent( $order ) {
		$order->update_meta_data( self::META_SENT, time() );
		$order->save_meta_data();
	}

	/**
	 * Action Scheduler job: send a new order (order.paid).
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt  0 for the first try.
	 * @return void
	 */
	public static function send( $order_id, $attempt = 0 ) {
		$order_id = (int) $order_id;
		$attempt  = (int) $attempt;
		if ( ! TrueTracked_Settings::is_connected() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order->get_meta( self::META_SENT ) ) {
			return;
		}

		$result = self::post( $order, 'order.paid' );
		$ok     = self::outcome( $result, $order_id );
		if ( true === $ok ) {
			self::mark_sent( $order );
			TrueTracked_Settings::update(
				array(
					'last_webhook_ok_at' => time(),
					'last_webhook_error' => '',
				)
			);
			return;
		}
		if ( false === $ok && $result['code'] >= 200 && $result['code'] < 300 ) {
			return; // Not connected on TrueTracked: already recorded.
		}
		self::retry_or_fail( self::HOOK, $order_id, $attempt, $result, null === $ok );
	}

	/**
	 * Action Scheduler job: send the current state of an order already sent (order.updated).
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt  0 for the first try.
	 * @return void
	 */
	public static function send_update( $order_id, $attempt = 0 ) {
		$order_id = (int) $order_id;
		$attempt  = (int) $attempt;
		if ( ! TrueTracked_Settings::is_connected() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! $order->get_meta( self::META_SENT ) ) {
			return;
		}

		$result = self::post( $order, 'order.updated' );
		$ok     = self::outcome( $result, $order_id );
		if ( true === $ok ) {
			TrueTracked_Settings::update( array( 'last_webhook_ok_at' => time() ) );
			return;
		}
		if ( false === $ok && $result['code'] >= 200 && $result['code'] < 300 ) {
			return;
		}
		self::retry_or_fail( self::HOOK_UPDATE, $order_id, $attempt, $result, null === $ok );
	}
}
