<?php
/**
 * Plugin Name:       Sold and Synced
 * Plugin URI:        https://soldandsynced.com
 * Description:       One sells. Sync the rest. Keeps stock straight across your WooCommerce store, Etsy shop and eBay store, matched by SKU.
 * Version:           1.0.0
 * Requires at least: 6.8
 * Requires PHP:      8.1
 * Author:            Sold and Synced
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       soldandsynced
 * WC requires at least: 10.4
 * WC tested up to:   11.3
 * Requires Plugins:  woocommerce
 *
 * The term 'Etsy' is a trademark of Etsy, Inc. This Application uses Etsy's API, but is not endorsed or certified by Etsy.
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

const SOLDANDSYNCED_VERSION = '1.0.0';
const SOLDANDSYNCED_MIN_PHP = '8.1';
const SOLDANDSYNCED_MIN_WC = '10.4';
define('SOLDANDSYNCED_FILE', __FILE__);
define('SOLDANDSYNCED_DIR', __DIR__);

if (!defined('SOLDANDSYNCED_BRIDGE_URL')) {
    define('SOLDANDSYNCED_BRIDGE_URL', 'https://api.soldandsynced.com');
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'SoldAndSynced\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/includes/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', SOLDANDSYNCED_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', SOLDANDSYNCED_FILE, true);
    }
});

register_activation_hook(__FILE__, [\SoldAndSynced\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [\SoldAndSynced\Plugin::class, 'deactivate']);

add_action('plugins_loaded', [\SoldAndSynced\Plugin::class, 'boot'], 20);
