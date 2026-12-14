<?php
/**
 * Plugin Name: Joryio - Marketing Automation for WooCommerce
 * Plugin URI: https://docs.joryio.com/user-guide/ecommerce/woocommerce-integration
 * Description: Connect your WordPress site or WooCommerce store to Joryio for marketing automation, website forms (Contact Form 7, Elementor), abandoned cart recovery, and customer engagement.
 * Version: 1.6.50
 * Author: Joryio
 * Author URI: https://www.joryio.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: joryio
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 5.0
 * WC tested up to: 11.2
 *
 * @package Joryio
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// A second copy of the plugin (an older upload in another folder) would
// redeclare joryio() and stop WordPress with a fatal error on activation.
// Stand down instead and say which copy to remove - on the Plugins screen
// only, to users who can deactivate plugins (WordPress.org guideline 11).
if (class_exists('Joryio') || function_exists('joryio')) {
    add_action('admin_notices', function () {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!current_user_can('activate_plugins') || !$screen || !in_array($screen->id, array('plugins', 'plugins-network'), true)) {
            return;
        }
        echo '<div class="notice notice-error"><p>' . esc_html__('Another copy of the Joryio plugin is already installed and active. Deactivate and delete the older copy under Plugins, then activate this one.', 'joryio') . '</p></div>';
    });
    return;
}

// Plugin constants
define('JORYIO_VERSION', '1.6.50');
define('JORYIO_PLUGIN_FILE', __FILE__);
define('JORYIO_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('JORYIO_PLUGIN_URL', plugin_dir_url(__FILE__));
define('JORYIO_PLUGIN_BASENAME', plugin_basename(__FILE__));

// The plugin (the class, the accessor and the boot call).
require_once JORYIO_PLUGIN_DIR . 'includes/class-joryio.php';
