<?php
/**
 * Plugin Name:       TotalShop Migrator
 * Description:       Moves your WooCommerce categories, products, customers and orders to your TotalShop store, in order, and checks that everything arrived.
 * Version:           1.0.1
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            TotalShop
 * License:           GPL-2.0-or-later
 * Text Domain:       totalshop-migrator
 * WC requires at least: 5.0
 */

if (! defined('ABSPATH')) {
    exit;
}

define('TSM_VERSION', '1.0.1');
define('TSM_FILE', __FILE__);
define('TSM_DIR', plugin_dir_path(__FILE__));
define('TSM_URL', plugin_dir_url(__FILE__));

require_once TSM_DIR.'includes/class-tsm-log.php';
require_once TSM_DIR.'includes/class-tsm-api.php';
require_once TSM_DIR.'includes/class-tsm-export.php';
require_once TSM_DIR.'includes/class-tsm-runner.php';
require_once TSM_DIR.'includes/class-tsm-admin.php';

register_activation_hook(__FILE__, ['TSM_Log', 'install']);

// Works with WooCommerce's newer order storage (HPOS) as well as the classic one.
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', TSM_FILE, true);
    }
});

add_action('plugins_loaded', function () {
    TSM_Log::maybe_upgrade();
    if (is_admin()) {
        (new TSM_Admin())->register();
    }
});
