<?php
/**
 * Stored settings and connection state.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * Two options:
 * - `truetracked_settings` (autoloaded): everything the storefront needs on every page.
 * - `truetracked_secret` (not autoloaded): the site secret from Connect. It signs every
 *   call to TrueTracked and must never reach the browser.
 */
class TrueTracked_Settings {

	const OPTION = 'truetracked_settings';
	const SECRET = 'truetracked_secret';

	/**
	 * Request-level cache.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Defaults for every key.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'workspace_id'        => '',
			'tracker_url'         => '',
			'org_name'            => '',
			'org_slug'            => '',
			'app_url'             => '',
			'connected_at'        => 0,
			'remote_disconnected' => false,
			'proxy_slug'          => '',
			'excluded_roles'      => array( 'administrator', 'shop_manager' ),
			'last_status_at'      => 0,
			'reported_state'      => '',
			'products_synced_at'  => 0,
			'products_error'      => '',
			'last_webhook_ok_at'  => 0,
			'last_webhook_error'  => '',
		);
	}

	/**
	 * All settings merged over the defaults.
	 *
	 * @return array
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = wp_parse_args( is_array( $stored ) ? $stored : array(), self::defaults() );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Merge and save.
	 *
	 * @param array $values Keys to change.
	 * @return void
	 */
	public static function update( array $values ) {
		$merged = array_merge( self::all(), $values );
		update_option( self::OPTION, $merged, true );
		self::$cache = $merged;
	}

	/**
	 * The site secret, or ''.
	 *
	 * @return string
	 */
	public static function secret() {
		return (string) get_option( self::SECRET, '' );
	}

	/**
	 * Whether this site is connected to a TrueTracked workspace.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return '' !== self::get( 'workspace_id' ) && '' !== self::secret();
	}

	/**
	 * Save a fresh connection from the exchange call.
	 *
	 * @param array $data workspace_id, site_secret, tracker_url, org_name, org_slug, app_url.
	 * @return void
	 */
	public static function save_connection( array $data ) {
		update_option( self::SECRET, (string) $data['site_secret'], false );
		self::update(
			array(
				'workspace_id'        => sanitize_text_field( $data['workspace_id'] ),
				'tracker_url'         => esc_url_raw( untrailingslashit( $data['tracker_url'] ) ),
				'org_name'            => sanitize_text_field( isset( $data['org_name'] ) ? $data['org_name'] : '' ),
				'org_slug'            => sanitize_title( isset( $data['org_slug'] ) ? $data['org_slug'] : '' ),
				'app_url'             => esc_url_raw( isset( $data['app_url'] ) ? $data['app_url'] : '' ),
				'connected_at'        => time(),
				'remote_disconnected' => false,
				'products_synced_at'  => 0,
				'products_error'      => '',
				'last_webhook_error'  => '',
			)
		);
	}

	/**
	 * Forget the connection (keeps local preferences such as excluded roles).
	 *
	 * @return void
	 */
	public static function clear_connection() {
		delete_option( self::SECRET );
		self::update(
			array(
				'workspace_id'        => '',
				'tracker_url'         => '',
				'org_name'            => '',
				'org_slug'            => '',
				'connected_at'        => 0,
				'remote_disconnected' => false,
			)
		);
	}

	/**
	 * The per-site proxy path segment, created once. Random so filter lists cannot
	 * target one path for every store.
	 *
	 * @return string e.g. "ttk4p9xq2m"
	 */
	public static function proxy_slug() {
		$slug = (string) self::get( 'proxy_slug' );
		if ( ! preg_match( '/^[a-z0-9]{6,20}$/', $slug ) ) {
			$slug = 'tt' . strtolower( wp_generate_password( 8, false, false ) );
			self::update( array( 'proxy_slug' => $slug ) );
		}
		return $slug;
	}

	/**
	 * Tracker base URL (no trailing slash).
	 *
	 * @return string
	 */
	public static function tracker_url() {
		$url = (string) self::get( 'tracker_url' );
		return '' !== $url ? untrailingslashit( $url ) : 'https://t.ttrkd.com';
	}

	/**
	 * TrueTracked app base URL (no trailing slash).
	 *
	 * @return string
	 */
	public static function app_url() {
		return untrailingslashit( TRUETRACKED_APP_URL );
	}
}
