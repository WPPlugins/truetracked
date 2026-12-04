<?php
/**
 * Privacy: suggested text for Settings > Privacy > Policy Guide, and WordPress's personal data
 * exporter and eraser for what the plugin keeps on orders.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * What the plugin itself stores about a shopper, per order (WooCommerce only):
 * - `_truetracked_ref`: the TrueTracked visitor id (the `tt_ref` cookie), which ties the order to the visit.
 * - `_truetracked_ctx`: the advertising cookie ids read at checkout (`_fbp`, `_fbc`, `_ga`, `ttclid`, ...),
 *   sent with the order so the ad platforms can match it.
 * `_truetracked_sent` / `_truetracked_cc_sent` are only "already sent" flags, not personal data.
 *
 * The exporter and eraser find a person's orders the way WooCommerce's own do (billing email, plus the
 * customer account with that email). Erasing removes the two personal fields from the orders on THIS
 * site. A copy already sent to TrueTracked is not touched by WordPress's tool; the policy text and the
 * eraser's message say where to ask for that.
 */
class TrueTracked_Privacy {

	/** Orders per exporter / eraser page. WordPress calls again with the next page until done. */
	const PER_PAGE = 50;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'add_policy_content' ) );

		if ( TrueTracked_Plugin::woo_active() ) {
			add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
			add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		}
	}

	/**
	 * Suggested privacy policy text, shown in Settings > Privacy > Policy Guide.
	 *
	 * @return void
	 */
	public static function add_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$paragraphs = array(
			__( 'This site uses TrueTracked (https://truetracked.com) to measure which ads and marketing channels bring visitors and sales.', 'truetracked' ),
			__( 'When you visit, a TrueTracked script records the pages and products you view, your cart and checkout steps, your IP address, browser and device details, and the advertising cookies set by ad platforms (for example _fbp, _fbc and _ga). TrueTracked sets its own first-party cookies to recognise your visits.', 'truetracked' ),
			__( 'When you place an order, the order (items, totals, email address, phone number, name, address, IP address and browser details) is sent to TrueTracked, and again if it is refunded or cancelled. If we have turned on conversion tracking for advertising platforms such as Meta, Google or TikTok, TrueTracked sends your purchase to those platforms on our behalf so they can measure our ads.', 'truetracked' ),
			__( 'On this site, each order keeps your TrueTracked visitor id and the advertising cookie ids read at checkout. You can ask us to export or erase them. Data already sent to TrueTracked is handled under the TrueTracked privacy policy: https://truetracked.com/privacy-policy', 'truetracked' ),
		);

		$content = '';
		foreach ( $paragraphs as $paragraph ) {
			$content .= '<p class="privacy-policy-tutorial">' . esc_html( $paragraph ) . '</p>';
		}

		wp_add_privacy_policy_content( __( 'TrueTracked', 'truetracked' ), $content );
	}

	/**
	 * Add our exporter to Tools > Export Personal Data.
	 *
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['truetracked'] = array(
			'exporter_friendly_name' => __( 'TrueTracked', 'truetracked' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add our eraser to Tools > Erase Personal Data.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['truetracked'] = array(
			'eraser_friendly_name' => __( 'TrueTracked', 'truetracked' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export the TrueTracked fields of one page of a person's orders.
	 *
	 * @param string $email_address Requester's email.
	 * @param int    $page          Page, from 1.
	 * @return array{data: array, done: bool}
	 */
	public static function export( $email_address, $page = 1 ) {
		$orders = self::orders_for( $email_address, $page );
		$items  = array();

		foreach ( $orders as $order ) {
			$data = array();

			$ref = (string) $order->get_meta( TrueTracked_Checkout::META_REF );
			if ( '' !== $ref ) {
				$data[] = array(
					'name'  => __( 'TrueTracked visitor id', 'truetracked' ),
					'value' => $ref,
				);
			}

			foreach ( self::cookies_of( $order ) as $name => $value ) {
				$data[] = array(
					'name'  => 0 === strpos( $name, 'tt_' )
						/* translators: %s: cookie name, e.g. tt_sid */
						? sprintf( __( 'TrueTracked cookie %s', 'truetracked' ), $name )
						/* translators: %s: cookie name, e.g. _fbp */
						: sprintf( __( 'Advertising cookie %s', 'truetracked' ), $name ),
					'value' => $value,
				);
			}

			if ( $data ) {
				$items[] = array(
					'group_id'          => 'truetracked',
					'group_label'       => __( 'TrueTracked', 'truetracked' ),
					'group_description' => __( 'Ad attribution data kept on your orders.', 'truetracked' ),
					'item_id'           => 'truetracked-order-' . $order->get_id(),
					'data'              => array_merge(
						array(
							array(
								'name'  => __( 'Order', 'truetracked' ),
								'value' => $order->get_order_number(),
							),
						),
						$data
					),
				);
			}
		}

		return array(
			'data' => $items,
			'done' => count( $orders ) < self::PER_PAGE,
		);
	}

	/**
	 * Remove the TrueTracked fields from one page of a person's orders.
	 *
	 * @param string $email_address Requester's email.
	 * @param int    $page          Page, from 1.
	 * @return array{items_removed: bool, items_retained: bool, messages: array, done: bool}
	 */
	public static function erase( $email_address, $page = 1 ) {
		$orders  = self::orders_for( $email_address, $page );
		$removed = false;

		foreach ( $orders as $order ) {
			$had = '' !== (string) $order->get_meta( TrueTracked_Checkout::META_REF )
				|| '' !== (string) $order->get_meta( TrueTracked_Checkout::META_CTX );
			if ( ! $had ) {
				continue;
			}
			$order->delete_meta_data( TrueTracked_Checkout::META_REF );
			$order->delete_meta_data( TrueTracked_Checkout::META_CTX );
			$order->save_meta_data();
			$removed = true;
		}

		$messages = array();
		if ( 1 === (int) $page ) {
			$messages[] = __( 'TrueTracked: this removes the visitor id and advertising cookie ids kept on this site\'s orders. Data already sent to TrueTracked is not removed here; ask TrueTracked to delete it (https://truetracked.com/privacy-policy).', 'truetracked' );
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $messages,
			'done'           => count( $orders ) < self::PER_PAGE,
		);
	}

	/**
	 * A person's orders, matched like WooCommerce's own exporter: billing email, plus the customer
	 * account registered with that email.
	 *
	 * @param string $email_address Email.
	 * @param int    $page          Page, from 1.
	 * @return WC_Order[]
	 */
	private static function orders_for( $email_address, $page ) {
		$email_address = sanitize_email( (string) $email_address );
		if ( '' === $email_address || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$customers = array( $email_address );
		$user      = get_user_by( 'email', $email_address );
		if ( $user instanceof WP_User ) {
			$customers[] = (int) $user->ID;
		}

		$orders = wc_get_orders(
			array(
				'customer' => $customers,
				'limit'    => self::PER_PAGE,
				'page'     => max( 1, (int) $page ),
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'type'     => 'shop_order',
			)
		);

		return array_filter(
			is_array( $orders ) ? $orders : array(),
			static function ( $order ) {
				return $order instanceof WC_Order;
			}
		);
	}

	/**
	 * The advertising cookie ids saved on an order at checkout.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, string>
	 */
	private static function cookies_of( $order ) {
		$ctx = json_decode( (string) $order->get_meta( TrueTracked_Checkout::META_CTX ), true );
		if ( ! is_array( $ctx ) ) {
			return array();
		}
		$cookies = array();
		foreach ( $ctx as $name => $value ) {
			if ( is_string( $name ) && is_scalar( $value ) && '' !== (string) $value ) {
				$cookies[ $name ] = (string) $value;
			}
		}
		return $cookies;
	}
}
