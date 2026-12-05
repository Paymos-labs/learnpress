<?php
/**
 * Plugin Name: Paymos Stablecoin Payments for LearnPress
 * Plugin URI: https://github.com/Paymos-labs/learnpress
 * Description: Accept USDT, USDC, USD1, DAI stablecoins and gold-backed XAUT in LearnPress via Paymos Hosted Checkout.
 * Version: 1.0.0
 * Author: Paymos
 * Author URI: https://paymos.io
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: paymos-stablecoin-payments-for-learnpress
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: learnpress
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

if (!defined('PAYMOS_LP_PLUGIN_FILE')) {
    define('PAYMOS_LP_PLUGIN_FILE', __FILE__);
}
if (!defined('PAYMOS_LP_PLUGIN_DIR')) {
    define('PAYMOS_LP_PLUGIN_DIR', __DIR__ . '/');
}
if (!defined('PAYMOS_LP_PLUGIN_VERSION')) {
    define('PAYMOS_LP_PLUGIN_VERSION', '1.0.0');
}
if (!defined('PAYMOS_LP_SLUG')) {
    define('PAYMOS_LP_SLUG', 'paymos-stablecoin-payments-for-learnpress');
}
if (!defined('PAYMOS_LP_REST_NAMESPACE')) {
    define('PAYMOS_LP_REST_NAMESPACE', 'paymos-learnpress/v1');
}

require_once PAYMOS_LP_PLUGIN_DIR . 'includes/Autoloader.php';

PaymosLearnPress\Autoloader::register();
PaymosLearnPress\Plugin::registerHooks();

if (function_exists('register_activation_hook')) {
    register_activation_hook(PAYMOS_LP_PLUGIN_FILE, [PaymosLearnPress\Install::class, 'activate']);
}
if (function_exists('register_deactivation_hook')) {
    register_deactivation_hook(PAYMOS_LP_PLUGIN_FILE, [PaymosLearnPress\Install::class, 'deactivate']);
}
