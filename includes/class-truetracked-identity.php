<?php
/**
 * Login and sign-up: link the customer's email to the visit.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * When someone logs in or creates an account, WordPress knows their email on the server
 * but the page they land on may be served from a cache, so the email cannot go into the
 * HTML. Instead:
 * 1. the login / sign-up request sets a short-lived flag cookie `tt_ident` ("login" or
 *    "register"), with no personal data in it;
 * 2. on the next page the head script (TrueTracked_Frontend) sees the flag, asks
 *    admin-ajax `truetracked_whoami` (logged-in users only, never cached) for the email,
 *    fires `email_captured` (a standard event identity stitching already reads), and
 *    clears the flag.
 * So a visit on one device and an order on another connect before the checkout email does.
 */
class TrueTracked_Identity {

	const COOKIE = 'tt_ident';
	const ACTION = 'truetracked_whoami';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 0 );
		add_action( 'user_register', array( __CLASS__, 'on_register' ), 10, 0 );
		add_action( 'woocommerce_created_customer', array( __CLASS__, 'on_register' ), 10, 0 );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'whoami' ) );
	}

	/**
	 * Login hook.
	 *
	 * @return void
	 */
	public static function on_login() {
		self::flag( 'login' );
	}

	/**
	 * Registration hooks (WordPress and WooCommerce).
	 *
	 * @return void
	 */
	public static function on_register() {
		self::flag( 'register' );
	}

	/**
	 * Set the flag cookie for the next page.
	 *
	 * @param string $source login|register.
	 * @return void
	 */
	private static function flag( $source ) {
		if ( headers_sent() || ! TrueTracked_Settings::is_connected() ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$source,
			array(
				'expires'  => time() + 10 * MINUTE_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'secure'   => is_ssl(),
				'httponly' => false, // The head script reads and clears it.
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * GET admin-ajax.php?action=truetracked_whoami → the logged-in user's own email and id.
	 * Logged-in users only (wp_ajax_), with a nonce from the page. Excluded roles get nothing.
	 *
	 * @return void
	 */
	public static function whoami() {
		nocache_headers();
		if ( ! check_ajax_referer( self::ACTION, '_wpnonce', false ) ) {
			wp_send_json( array(), 403 );
		}
		$user = wp_get_current_user();
		if ( ! $user->exists() || ! TrueTracked_Frontend::should_track_user( $user ) ) {
			wp_send_json( array() );
		}
		wp_send_json(
			array(
				'email'       => (string) $user->user_email,
				'customer_id' => (string) $user->ID,
			)
		);
	}
}
