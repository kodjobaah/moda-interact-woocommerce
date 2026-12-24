<?php
/**
 * Plugin Name: Moda Interact
 * Description: Recover abandoned WooCommerce checkouts with branded WhatsApp messages and AI replies. Take over chats anytime.
 * Version: 0.1.5
 * Requires at least: 7.0
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 11.0
 * WC tested up to: 11.1
 * Text Domain: modainteract
 * Domain Path: /languages
 *
 * License: GNU General Public License v3.0
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 *
 * @package ModaInteract\WooCommerce
 */
namespace ModaInteract\WooCommerce;

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'MODA_INTERACT_MAIN_PLUGIN_FILE' ) ) {
	define( 'MODA_INTERACT_MAIN_PLUGIN_FILE', __FILE__ );
}

require_once __DIR__ . '/vendor/autoload.php';

// Woo Blocks may initialize its IntegrationRegistry before plugins_loaded.
( new Checkout\CheckoutOutreachOfferChoicePresenter() )->register();

add_action( 'before_woocommerce_init', array( Plugin::class, 'declare_hpos_compatibility' ) );

register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Plugin::class, 'deactivate' ) );
add_action( 'plugins_loaded', array( Plugin::class, 'boot' ), 20 );
add_action( 'init', array( Plugin::class, 'load_textdomain' ) );
