<?php
/**
 * Bootstrap: loads the parts that apply to this site.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * One plugin for any WordPress site. The core (connect, settings, page views, forms,
 * proxy fallback) always loads; the store parts load only when WooCommerce is active
 * and recent enough.
 */
class TrueTracked_Plugin {

	/** Daily status ping to TrueTracked. */
	const CRON_DAILY = 'truetracked_daily';

	/** Action Scheduler group for every queued job of this plugin. */
	const AS_GROUP = 'truetracked';

	/**
	 * Whether the WooCommerce parts are running.
	 *
	 * @return bool
	 */
	public static function woo_active() {
		return defined( 'WC_VERSION' ) && class_exists( 'WooCommerce' )
			&& version_compare( WC_VERSION, TRUETRACKED_MIN_WC_VERSION, '>=' );
	}

	/**
	 * WooCommerce is installed but too old for the store parts.
	 *
	 * @return bool
	 */
	public static function woo_too_old() {
		return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, TRUETRACKED_MIN_WC_VERSION, '<' );
	}

	/**
	 * Hooked on plugins_loaded.
	 *
	 * @return void
	 */
	public static function boot() {
		$includes = TRUETRACKED_PATH . 'includes/';
		require_once $includes . 'class-truetracked-connect.php';
		require_once $includes . 'class-truetracked-frontend.php';
		require_once $includes . 'class-truetracked-proxy.php';
		require_once $includes . 'class-truetracked-identity.php';
		require_once $includes . 'class-truetracked-privacy.php';

		TrueTracked_Connect::init();
		TrueTracked_Identity::init();
		TrueTracked_Frontend::init();
		TrueTracked_Proxy::init();
		TrueTracked_Privacy::init();

		if ( self::woo_active() ) {
			require_once $includes . 'woocommerce/class-truetracked-cart.php';
			require_once $includes . 'woocommerce/class-truetracked-checkout.php';
			require_once $includes . 'woocommerce/class-truetracked-orders.php';
			require_once $includes . 'woocommerce/class-truetracked-products.php';

			TrueTracked_Cart::init();
			TrueTracked_Checkout::init();
			TrueTracked_Orders::init();
			TrueTracked_Products::init();
		}

		if ( is_admin() ) {
			require_once $includes . 'class-truetracked-admin.php';
			TrueTracked_Admin::init();
		}

		add_action( self::CRON_DAILY, array( 'TrueTracked_Connect', 'send_status' ) );
	}

	/**
	 * Activation: proxy path, rewrite rules, daily ping.
	 *
	 * @return void
	 */
	public static function activate() {
		TrueTracked_Settings::proxy_slug();
		require_once TRUETRACKED_PATH . 'includes/class-truetracked-proxy.php';
		TrueTracked_Proxy::register_rewrite();
		flush_rewrite_rules();
		if ( ! wp_next_scheduled( self::CRON_DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_DAILY );
		}
		// Still connected from before: tell TrueTracked the plugin runs again.
		if ( TrueTracked_Settings::is_connected() ) {
			require_once TRUETRACKED_PATH . 'includes/class-truetracked-connect.php';
			TrueTracked_Connect::send_status();
		}
	}

	/**
	 * Deactivation: stop scheduled work, drop our rewrite rule. Settings stay.
	 *
	 * @return void
	 */
	public static function deactivate() {
		// Tell TrueTracked: the dashboard shows the plugin as
		// switched off. The connection stays, so activating again resumes without a reconnect.
		if ( TrueTracked_Settings::is_connected() ) {
			TrueTracked_Api::signed_post( TrueTracked_Api::app_endpoint( 'status' ), array( 'active' => false ), 5 );
		}
		wp_clear_scheduled_hook( self::CRON_DAILY );
		wp_clear_scheduled_hook( 'truetracked_status_now' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::AS_GROUP );
		}
		// Our rule was already added on this request's `init`, so flushing now would keep
		// it. Deleting the stored rules makes WordPress rebuild them, without ours, next time.
		delete_option( 'rewrite_rules' );
	}
}
