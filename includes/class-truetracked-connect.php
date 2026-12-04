<?php
/**
 * Connect, disconnect and status ping.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connect flow:
 * 1. "Connect to TrueTracked" posts to admin-post.php?action=truetracked_connect, which
 *    stores a random `state` and redirects to the app's /start URL.
 * 2. The user signs in and picks a workspace in the app.
 * 3. The app redirects back to the settings page with ?tt_code=…&state=… (the return
 *    URL carries a nonce created in step 1).
 * 4. The settings page checks the capability, nonce and `state`, then exchanges the code
 *    for the site secret, server to server.
 */
class TrueTracked_Connect {

	const STATE_TRANSIENT = 'truetracked_connect_state_';

	/** Nonce action of the return link (step 3). */
	const FINISH_NONCE = 'truetracked_finish_connect';

	/** One-off status ping after something the dashboard shows changed (see maybe_report_changes). */
	const CRON_STATUS = 'truetracked_status_now';

	/** Wait between those pings while TrueTracked does not answer. */
	const STATUS_WAIT = 'truetracked_status_wait';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_post_truetracked_connect', array( __CLASS__, 'start' ) );
		add_action( 'admin_post_truetracked_disconnect', array( __CLASS__, 'disconnect' ) );
		add_action( 'load-settings_page_truetracked', array( __CLASS__, 'maybe_finish' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_report_changes' ) );
		add_action( self::CRON_STATUS, array( __CLASS__, 'send_status' ) );
	}

	/**
	 * Settings page URL.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function settings_url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'options-general.php?page=truetracked' ) );
	}

	/**
	 * Step 1: send the admin to TrueTracked.
	 *
	 * @return void
	 */
	public static function start() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'truetracked' ) );
		}
		check_admin_referer( 'truetracked_connect' );

		$home = home_url( '/' );
		if ( 'https' !== wp_parse_url( $home, PHP_URL_SCHEME ) ) {
			TrueTracked_Admin::redirect_with_notice( 'https' );
		}

		$state = wp_generate_password( 32, false, false );
		set_transient( self::STATE_TRANSIENT . get_current_user_id(), $state, 30 * MINUTE_IN_SECONDS );

		$url = add_query_arg(
			array(
				'site'   => rawurlencode( untrailingslashit( $home ) ),
				'return' => rawurlencode( self::settings_url( array( '_wpnonce' => wp_create_nonce( self::FINISH_NONCE ) ) ) ),
				'state'  => rawurlencode( $state ),
			),
			TrueTracked_Settings::app_url() . '/api/v1/connect/wordpress/start'
		);

		// TrueTracked's sign-in page is on another host: allow only that host, for this redirect.
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_app_host' ) );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Add the TrueTracked app host to the allowed redirect hosts.
	 *
	 * @param array $hosts Allowed hosts.
	 * @return array
	 */
	public static function allow_app_host( $hosts ) {
		$host = wp_parse_url( TrueTracked_Settings::app_url(), PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}

	/**
	 * Step 4: back from TrueTracked with a one-time code.
	 *
	 * @return void
	 */
	public static function maybe_finish() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; the nonce is verified below.
		if ( ! isset( $_GET['tt_code'] ) ) {
			return;
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::FINISH_NONCE ) ) {
			TrueTracked_Admin::redirect_with_notice( 'state' );
		}

		$code  = isset( $_GET['tt_code'] ) ? sanitize_text_field( wp_unslash( $_GET['tt_code'] ) ) : '';
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		if ( ! preg_match( '/^[A-Za-z0-9_-]{16,200}$/', $code ) || ! preg_match( '/^[A-Za-z0-9]{32}$/', $state ) ) {
			TrueTracked_Admin::redirect_with_notice( 'state' );
		}

		// One-time state stored for this user in step 1.
		$key      = self::STATE_TRANSIENT . get_current_user_id();
		$expected = get_transient( $key );
		delete_transient( $key );
		if ( ! $expected || ! hash_equals( (string) $expected, $state ) ) {
			TrueTracked_Admin::redirect_with_notice( 'state' );
		}

		$result = TrueTracked_Api::post(
			TrueTracked_Api::app_endpoint( 'exchange' ),
			array(
				'site' => untrailingslashit( home_url( '/' ) ),
				'code' => $code,
			)
		);

		$body = $result['body'];
		if ( '' !== $result['error'] || empty( $body['workspace_id'] ) || empty( $body['site_secret'] ) ) {
			set_transient( 'truetracked_connect_error', $result['error'] ? $result['error'] : 'Unexpected response', 5 * MINUTE_IN_SECONDS );
			TrueTracked_Admin::redirect_with_notice( 'exchange' );
		}

		TrueTracked_Settings::save_connection( $body );
		TrueTracked_Settings::proxy_slug();
		self::send_status();

		/**
		 * Fires right after the site is connected (the product sync starts here).
		 */
		do_action( 'truetracked_connected' );

		TrueTracked_Admin::redirect_with_notice( 'connected' );
	}

	/**
	 * Disconnect: tell TrueTracked, then forget the connection whatever the answer.
	 *
	 * @return void
	 */
	public static function disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'truetracked' ) );
		}
		check_admin_referer( 'truetracked_disconnect' );

		if ( TrueTracked_Settings::is_connected() ) {
			TrueTracked_Api::signed_post( TrueTracked_Api::app_endpoint( 'disconnect' ), array() );
		}
		TrueTracked_Settings::clear_connection();
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), TrueTracked_Plugin::AS_GROUP );
		}

		TrueTracked_Admin::redirect_with_notice( 'disconnected' );
	}

	/**
	 * What the status ping reports, as one string.
	 *
	 * @return string
	 */
	public static function state_key() {
		return implode(
			'|',
			array(
				TRUETRACKED_VERSION,
				get_bloginfo( 'version' ),
				defined( 'WC_VERSION' ) ? WC_VERSION : '',
				TrueTracked_Plugin::woo_active() ? '1' : '0',
			)
		);
	}

	/**
	 * Plugin updates do not run the activation hook, and WooCommerce can be switched off at
	 * any time. When the reported state has changed, send one status ping in the background
	 * (WP-Cron) instead of waiting for the daily one.
	 *
	 * @return void
	 */
	public static function maybe_report_changes() {
		if ( ! TrueTracked_Settings::is_connected() || TrueTracked_Settings::get( 'reported_state' ) === self::state_key() ) {
			return;
		}
		if ( get_transient( self::STATUS_WAIT ) || wp_next_scheduled( self::CRON_STATUS ) ) {
			return;
		}
		set_transient( self::STATUS_WAIT, 1, 10 * MINUTE_IN_SECONDS );
		wp_schedule_single_event( time(), self::CRON_STATUS );
	}

	/**
	 * Signed status ping: versions and whether WooCommerce is active. The reply carries
	 * the current tracker URL, so a custom tracking domain added later reaches the site.
	 *
	 * @return void
	 */
	public static function send_status() {
		if ( ! TrueTracked_Settings::is_connected() ) {
			return;
		}
		$result = TrueTracked_Api::signed_post(
			TrueTracked_Api::app_endpoint( 'status' ),
			array(
				'plugin_version' => TRUETRACKED_VERSION,
				'wp_version'     => get_bloginfo( 'version' ),
				'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : '',
				'woo_active'     => TrueTracked_Plugin::woo_active(),
			)
		);

		if ( 200 === $result['code'] && ! empty( $result['body']['tracker_url'] ) ) {
			TrueTracked_Settings::update(
				array(
					'tracker_url'         => esc_url_raw( untrailingslashit( $result['body']['tracker_url'] ) ),
					'org_name'            => sanitize_text_field( isset( $result['body']['org_name'] ) ? $result['body']['org_name'] : '' ),
					'last_status_at'      => time(),
					'remote_disconnected' => false,
					'reported_state'      => self::state_key(),
				)
			);
		} elseif ( 403 === $result['code'] ) {
			// Disconnected from the TrueTracked dashboard. Keep the settings (a reconnect
			// re-uses them) but show it on the settings page.
			TrueTracked_Settings::update( array( 'remote_disconnected' => true ) );
		}
	}
}
