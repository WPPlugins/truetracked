<?php
/**
 * Settings → TrueTracked.
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

/**
 * One page: connection, what is running, health checks, and who is not tracked.
 * Notices appear only on this page.
 */
class TrueTracked_Admin {

	/** One-time notice for the next view of the settings page, per user. */
	const NOTICE_TRANSIENT = 'truetracked_notice_';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_truetracked_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( TRUETRACKED_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu entry.
	 *
	 * @return void
	 */
	public static function menu() {
		add_options_page(
			__( 'TrueTracked', 'truetracked' ),
			__( 'TrueTracked', 'truetracked' ),
			'manage_options',
			'truetracked',
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * "Settings" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( TrueTracked_Connect::settings_url() ) . '">' . esc_html__( 'Settings', 'truetracked' ) . '</a>' );
		return $links;
	}

	/**
	 * Page CSS.
	 *
	 * @param string $hook Screen hook.
	 * @return void
	 */
	public static function assets( $hook ) {
		if ( 'settings_page_truetracked' === $hook ) {
			wp_enqueue_style( 'truetracked-admin', TRUETRACKED_URL . 'assets/css/admin.css', array(), TRUETRACKED_VERSION );
		}
	}

	/**
	 * Common guard for the admin-post handlers.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'truetracked' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Save preferences.
	 *
	 * @return void
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'truetracked' ) );
		}
		check_admin_referer( 'truetracked_save' );
		$roles = isset( $_POST['excluded_roles'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['excluded_roles'] ) ) : array();
		$valid = array_keys( wp_roles()->get_names() );
		TrueTracked_Settings::update( array( 'excluded_roles' => array_values( array_intersect( $roles, $valid ) ) ) );
		TrueTracked_Connect::send_status();
		self::redirect_with_notice( 'saved' );
	}

	/**
	 * Redirect to the settings page and show one notice there (stored per user).
	 *
	 * @param string $code connected, disconnected, saved, https, state or exchange.
	 * @return void
	 */
	public static function redirect_with_notice( $code ) {
		set_transient( self::NOTICE_TRANSIENT . get_current_user_id(), sanitize_key( $code ), 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( TrueTracked_Connect::settings_url() );
		exit;
	}

	/**
	 * A form that posts to admin-post.php with a nonce.
	 *
	 * @param string $action Action name.
	 * @param string $label  Button label.
	 * @param string $css_class Button class.
	 * @return void
	 */
	private static function action_button( $action, $label, $css_class = 'button' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="truetracked-inline-form">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( $action ); ?>
			<button type="submit" class="<?php echo esc_attr( $css_class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Date for display, or "never".
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	private static function when( $timestamp ) {
		return $timestamp ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp ) : __( 'never', 'truetracked' );
	}

	/**
	 * Notices for this page.
	 *
	 * @return void
	 */
	private static function notices() {
		$notices = array();
		$key     = self::NOTICE_TRANSIENT . get_current_user_id();
		$code    = (string) get_transient( $key );
		if ( '' !== $code ) {
			delete_transient( $key );
		}
		if ( 'connected' === $code ) {
			$notices[] = array( 'success', __( 'Connected. Page views start now; products are being sent in the background.', 'truetracked' ) );
		} elseif ( 'disconnected' === $code ) {
			$notices[] = array( 'success', __( 'Disconnected. Nothing is sent to TrueTracked anymore.', 'truetracked' ) );
		} elseif ( 'saved' === $code ) {
			$notices[] = array( 'success', __( 'Settings saved.', 'truetracked' ) );
		} elseif ( in_array( $code, array( 'https', 'state', 'exchange' ), true ) ) {
			if ( 'https' === $code ) {
				$notices[] = array( 'error', __( 'Your site must use https before it can connect. Switch the WordPress and Site Address to https in Settings > General.', 'truetracked' ) );
			} elseif ( 'state' === $code ) {
				$notices[] = array( 'error', __( 'The connect link expired or was opened in another browser. Click Connect again.', 'truetracked' ) );
			} else {
				$detail    = (string) get_transient( 'truetracked_connect_error' );
				$notices[] = array(
					'error',
					/* translators: %s: error from TrueTracked. */
					sprintf( __( 'Connecting failed: %s. Click Connect again.', 'truetracked' ), $detail ? $detail : __( 'no answer from TrueTracked', 'truetracked' ) ),
				);
			}
		}
		if ( TrueTracked_Settings::get( 'remote_disconnected' ) ) {
			$notices[] = array( 'warning', __( 'This site was disconnected from the TrueTracked dashboard. Click Connect to start tracking again.', 'truetracked' ) );
		}
		if ( TrueTracked_Plugin::woo_too_old() ) {
			$notices[] = array(
				'warning',
				/* translators: %s: minimum WooCommerce version. */
				sprintf( __( 'WooCommerce %s or newer is needed for store tracking. Until you update, only page views are tracked.', 'truetracked' ), TRUETRACKED_MIN_WC_VERSION ),
			);
		}
		// Order and product sync errors.
		if ( TrueTracked_Settings::is_connected() && TrueTracked_Plugin::woo_active() ) {
			$logs_hint = __( 'Details: WooCommerce > Status > Logs, source "truetracked".', 'truetracked' );
			if ( TrueTracked_Settings::get( 'last_webhook_error' ) ) {
				$notices[] = array( 'error', TrueTracked_Settings::get( 'last_webhook_error' ) . ' ' . $logs_hint );
			}
			if ( TrueTracked_Settings::get( 'products_error' ) ) {
				/* translators: %s: error from TrueTracked. */
				$notices[] = array( 'error', sprintf( __( 'Products could not be sent: %s.', 'truetracked' ), TrueTracked_Settings::get( 'products_error' ) ) . ' ' . $logs_hint );
			}
		}

		foreach ( $notices as $notice ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
		}
	}

	/**
	 * The page.
	 *
	 * @return void
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s         = TrueTracked_Settings::all();
		$connected = TrueTracked_Settings::is_connected();
		?>
		<div class="wrap truetracked-admin">
			<h1><?php esc_html_e( 'TrueTracked', 'truetracked' ); ?></h1>
			<?php self::notices(); ?>

			<div class="truetracked-card">
				<h2><?php esc_html_e( 'Connection', 'truetracked' ); ?></h2>
				<?php if ( $connected ) : ?>
					<p>
						<?php
						/* translators: %s: TrueTracked workspace name. */
						printf( esc_html__( 'Connected to the TrueTracked workspace %s.', 'truetracked' ), '<strong>' . esc_html( $s['org_name'] ? $s['org_name'] : $s['workspace_id'] ) . '</strong>' );
						?>
					</p>
					<table class="truetracked-facts">
						<tr><th><?php esc_html_e( 'Workspace ID', 'truetracked' ); ?></th><td><code><?php echo esc_html( $s['workspace_id'] ); ?></code></td></tr>
						<tr><th><?php esc_html_e( 'Tracking host', 'truetracked' ); ?></th><td><code><?php echo esc_html( TrueTracked_Settings::tracker_url() ); ?></code></td></tr>
						<tr><th><?php esc_html_e( 'Connected', 'truetracked' ); ?></th><td><?php echo esc_html( self::when( $s['connected_at'] ) ); ?></td></tr>
					</table>
					<div class="truetracked-actions">
						<?php if ( $s['org_slug'] ) : ?>
							<a class="button button-primary" href="<?php echo esc_url( TrueTracked_Settings::app_url() . '/dashboard/' . $s['org_slug'] . '/summary' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open TrueTracked', 'truetracked' ); ?></a>
						<?php endif; ?>
						<?php self::action_button( 'truetracked_disconnect', __( 'Disconnect', 'truetracked' ) ); ?>
					</div>
				<?php else : ?>
					<p><?php esc_html_e( 'Connect this site to your TrueTracked workspace. You sign in to TrueTracked, pick the workspace, and come straight back here. No account yet? You can create one on the way.', 'truetracked' ); ?></p>
					<div class="truetracked-actions">
						<?php self::action_button( 'truetracked_connect', __( 'Connect to TrueTracked', 'truetracked' ), 'button button-primary button-hero' ); ?>
					</div>
				<?php endif; ?>
			</div>

			<div class="truetracked-card">
				<h2><?php esc_html_e( 'Do not track', 'truetracked' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="truetracked_save">
					<?php wp_nonce_field( 'truetracked_save' ); ?>
					<p><?php esc_html_e( 'Visits from logged-in users with these roles are not tracked, so your own team does not show up in your reports.', 'truetracked' ); ?></p>
					<fieldset>
						<?php foreach ( wp_roles()->get_names() as $role => $name ) : ?>
							<label class="truetracked-role">
								<input type="checkbox" name="excluded_roles[]" value="<?php echo esc_attr( $role ); ?>" <?php checked( in_array( $role, (array) $s['excluded_roles'], true ) ); ?>>
								<?php echo esc_html( translate_user_role( $name ) ); ?>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<?php submit_button( __( 'Save', 'truetracked' ) ); ?>
				</form>
			</div>
		</div>
		<?php
	}
}
