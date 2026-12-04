<?php
/**
 * Removes everything the plugin stored. Order meta stays: it belongs to the orders.
 *
 * @package TrueTracked
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Deleting the plugin disconnects the site on TrueTracked too (the dashboard stops
// expecting it). Best effort: the options below go either way.
if ( ! defined( 'TRUETRACKED_VERSION' ) ) {
	define( 'TRUETRACKED_VERSION', 'uninstall' );
}
if ( ! defined( 'TRUETRACKED_APP_URL' ) ) {
	define( 'TRUETRACKED_APP_URL', 'https://app.truetracked.com' );
}
require_once __DIR__ . '/includes/class-truetracked-settings.php';
require_once __DIR__ . '/includes/class-truetracked-api.php';
if ( TrueTracked_Settings::is_connected() ) {
	TrueTracked_Api::signed_post( TrueTracked_Api::app_endpoint( 'disconnect' ), array(), 5 );
}

delete_option( 'truetracked_settings' );
delete_option( 'truetracked_secret' );
delete_transient( 'truetracked_proxy_test' );
delete_transient( 'truetracked_connect_error' );
delete_transient( 'truetracked_status_wait' );
wp_clear_scheduled_hook( 'truetracked_daily' );
wp_clear_scheduled_hook( 'truetracked_status_now' );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'truetracked' );
}
