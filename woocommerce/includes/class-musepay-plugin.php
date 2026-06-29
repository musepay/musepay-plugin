<?php
/**
 * MusePay WooCommerce 插件启动类。
 *
 * @package MusePay\WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 该类位于插件启动层，职责是等 WordPress/WooCommerce 环境就绪后再加载支付网关。
 * 这样设计可以避免 WooCommerce 未启用时直接引用 WC_Payment_Gateway 造成站点不可用。
 */
class MusePay_WooCommerce_Plugin {

    /** @var MusePay_WooCommerce_Plugin|null 单例实例，避免重复注册 hook。 */
    private static $instance = null;

    /**
     * 获取插件单例。
     *
     * @return MusePay_WooCommerce_Plugin
     */
    public static function instance() {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * 构造函数只注册 WordPress hook，不直接执行业务逻辑。
     * 这种写法可以让插件加载过程保持轻量，并把依赖 WooCommerce 的逻辑延迟到 plugins_loaded。
     */
    private function __construct() {
        add_action('plugins_loaded', array($this, 'init'), 11);
        add_filter('cron_schedules', array($this, 'register_cron_schedules'));
    }

    /**
     * 插件激活时注册补偿查询任务。
     * 任务用于处理回调丢失、用户未返回商户站等边界情况，不参与实时支付主链路。
     *
     * @return void
     */
    public static function activate() {
        if (!wp_next_scheduled('musepay_wc_sync_pending_orders')) {
            wp_schedule_event(time() + 300, 'musepay_five_minutes', 'musepay_wc_sync_pending_orders');
        }
    }

    /**
     * 插件停用时清理定时任务，避免站点继续执行无效查询。
     *
     * @return void
     */
    public static function deactivate() {
        $timestamp = wp_next_scheduled('musepay_wc_sync_pending_orders');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'musepay_wc_sync_pending_orders');
        }
    }

    /**
     * 注册 5 分钟补偿查询间隔。
     * WooCommerce 支付回调通常实时到达，5 分钟只是兜底频率，避免对 trade-center 造成过高查询压力。
     *
     * @param array $schedules WordPress 已有 cron 间隔。
     * @return array
     */
    public function register_cron_schedules($schedules) {
        if (!isset($schedules['musepay_five_minutes'])) {
            $schedules['musepay_five_minutes'] = array(
                'interval' => 300,
                'display'  => __('Every 5 minutes for MusePay pending order sync', 'musepay-woocommerce-plugin'),
            );
        }

        return $schedules;
    }

    /**
     * 初始化插件业务模块。
     * 只有检测到 WooCommerce 支付网关基类存在时才加载 gateway，保证普通 WordPress 站点不会因缺依赖崩溃。
     *
     * @return void
     */
    public function init() {
        if (!class_exists('WooCommerce') || !class_exists('WC_Payment_Gateway')) {
            add_action('admin_notices', array($this, 'woocommerce_missing_notice'));
            return;
        }

        $this->load_dependencies();

        add_filter('woocommerce_payment_gateways', array($this, 'register_gateway'));
        add_action('woocommerce_api_musepay', array('MusePay_Order_Sync', 'handle_webhook'));
        add_action('musepay_wc_sync_pending_orders', array('MusePay_Order_Sync', 'sync_pending_orders'));
    }

    /**
     * 加载插件依赖类。
     * 文件按依赖顺序加载：日志和签名最底层，API Client 依赖签名，订单同步和 Gateway 依赖 API Client。
     *
     * @return void
     */
    private function load_dependencies() {
        require_once MUSEPAY_WC_PLUGIN_DIR . 'includes/class-musepay-logger.php';
        require_once MUSEPAY_WC_PLUGIN_DIR . 'includes/class-musepay-signer.php';
        require_once MUSEPAY_WC_PLUGIN_DIR . 'includes/class-musepay-api-client.php';
        require_once MUSEPAY_WC_PLUGIN_DIR . 'includes/class-musepay-order-sync.php';
        require_once MUSEPAY_WC_PLUGIN_DIR . 'includes/class-wc-gateway-musepay.php';
    }

    /**
     * 注册 WooCommerce 支付网关类。
     *
     * @param array $gateways WooCommerce 已注册的支付方式类名列表。
     * @return array
     */
    public function register_gateway($gateways) {
        $gateways[] = 'WC_Gateway_MusePay';
        return $gateways;
    }

    /**
     * WooCommerce 缺失时在后台提示管理员。
     * 只提示具备插件管理权限的用户，避免普通运营用户看到无关技术信息。
     *
     * @return void
     */
    public function woocommerce_missing_notice() {
        if (!current_user_can('activate_plugins')) {
            return;
        }

        echo '<div class="notice notice-error"><p>' . esc_html__('MusePay for WooCommerce requires WooCommerce to be installed and active.', 'musepay-woocommerce-plugin') . '</p></div>';
    }
}
