<?php
/**
 * Plugin Name:          TrueTracked: Ad Attribution & Server-Side Tracking
 * Plugin URI:           https://truetracked.com/integrations/woocommerce
 * Description:          First-party ad attribution and server-side conversion tracking for WordPress and WooCommerce. Tracks page views, forms, carts, checkouts and orders, and sends conversions to your ad platforms through TrueTracked.
 * Version:              0.3.3
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Author:               TrueTracked
 * Author URI:           https://truetracked.com/
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          truetracked
 * Domain Path:          /languages
 * WC requires at least: 8.2
 * WC tested up to:      11.2
 *
 * @package TrueTracked
 */

defined( 'ABSPATH' ) || exit;

define( 'TRUETRACKED_VERSION', '0.3.3' );
define( 'TRUETRACKED_FILE', __FILE__ );
define( 'TRUETRACKED_PATH', plugin_dir_path( __FILE__ ) );
define( 'TRUETRACKED_URL', plugin_dir_url( __FILE__ ) );
/** Lowest WooCommerce version the store features run on. Below it, only page views. */
define( 'TRUETRACKED_MIN_WC_VERSION', '8.2' );

// The TrueTracked app. Overridable in wp-config.php for testing against another environment.
if ( ! defined( 'TRUETRACKED_APP_URL' ) ) {
	define( 'TRUETRACKED_APP_URL', 'https://app.truetracked.com' );
}

require_once TRUETRACKED_PATH . 'includes/class-truetracked-settings.php';
require_once TRUETRACKED_PATH . 'includes/class-truetracked-api.php';
require_once TRUETRACKED_PATH . 'includes/class-truetracked-plugin.php';

register_activation_hook( __FILE__, array( 'TrueTracked_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'TrueTracked_Plugin', 'deactivate' ) );

// WooCommerce feature compatibility: order storage (HPOS) and the block Cart / Checkout.
// The plugin reads orders only through the WC_Order API and listens to both checkout paths.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TRUETRACKED_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TRUETRACKED_FILE, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'TrueTracked_Plugin', 'boot' ) );
