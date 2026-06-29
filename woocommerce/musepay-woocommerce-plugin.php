<?php
/**
 * Plugin Name: MusePay for WooCommerce
 * Plugin URI: https://musepay.com/
 * Description: 通过 MusePay trade-center 开放接口为 WooCommerce 提供收银台跳转支付能力。
 * Version: 0.1.0
 * Author: MusePay
 * Text Domain: musepay-woocommerce-plugin
 * Requires Plugins: woocommerce
 * Requires PHP: 7.4
 * WC requires at least: 6.0
 * WC tested up to: 9.0
 *
 * @package MusePay\WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 插件根文件负责做最小化引导：定义常量、加载启动类、注册激活/停用钩子。
 * 业务逻辑不放在入口文件里，是为了避免 WooCommerce 尚未加载时访问其类导致 fatal error。
 */
define('MUSEPAY_WC_PLUGIN_VERSION', '0.1.0');
define('MUSEPAY_WC_PLUGIN_FILE', __FILE__);
define('MUSEPAY_WC_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('MUSEPAY_WC_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once MUSEPAY_WC_PLUGIN_DIR . 'includes/class-musepay-plugin.php';

register_activation_hook(__FILE__, array('MusePay_WooCommerce_Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('MusePay_WooCommerce_Plugin', 'deactivate'));

MusePay_WooCommerce_Plugin::instance();
