<?php
/**
 * MusePay 订单状态同步模块。
 *
 * @package MusePay\WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 该类负责处理 MusePay 回调、主动查单和 WooCommerce 状态映射。
 * 支付成功不能只依赖前端 return_url，因为用户关闭浏览器或跳转丢失都很常见，所以这里同时支持 webhook 和补偿查询。
 */
class MusePay_Order_Sync {

    /** MusePay 支付成功状态。 */
    const STATUS_SUCCESS = 99;

    /** MusePay 支付失败状态。 */
    const STATUS_FAIL = 44;

    /** MusePay 支付关闭状态。 */
    const STATUS_CLOSE = 88;

    /**
     * 处理 MusePay 异步通知。
     * endpoint 由 WooCommerce 提供：/?wc-api=musepay。
     *
     * @return void
     */
    public static function handle_webhook() {
        $payload = self::read_payload();

        MusePay_Logger::info('MusePay webhook received', array('payload' => $payload));

        try {
            $settings = get_option('woocommerce_musepay_settings', array());
            self::verify_webhook($payload, $settings);

            $order = self::find_order_by_request_id(self::get_payload_value($payload, 'request_id'));
            if (!$order) {
                throw new Exception(__('MusePay webhook order not found.', 'musepay-woocommerce-plugin'));
            }

            self::assert_payload_matches_order($payload, $order, $settings);
            self::apply_status($order, $payload, 'webhook');
            self::send_json_response(array('result' => 'success'), 200);
        } catch (Exception $exception) {
            MusePay_Logger::error('MusePay webhook failed', array('message' => $exception->getMessage(), 'payload' => $payload));
            self::send_json_response(array('result' => 'fail', 'message' => $exception->getMessage()), 400);
        }
    }

    /**
     * 根据 return_url 或后台操作主动同步单笔订单。
     *
     * @param WC_Order $order WooCommerce 订单对象。
     * @param string   $source 同步来源，用于订单 note。
     * @return array|null MusePay 查询响应。
     */
    public static function sync_order($order, $source = 'query') {
        if (!$order instanceof WC_Order) {
            return null;
        }

        $request_id = (string) $order->get_meta('_musepay_request_id');
        if ('' === $request_id) {
            return null;
        }

        $settings = get_option('woocommerce_musepay_settings', array());
        $client   = new MusePay_API_Client($settings);
        $response = $client->query_order($request_id, (string) $order->get_meta('_musepay_order_no'));

        self::assert_payload_matches_order($response, $order, $settings, false);
        self::apply_status($order, $response, $source);

        return $response;
    }

    /**
     * 定时同步 pending/on-hold 的 MusePay 订单。
     * 查询范围控制在最近 2 天内，避免老订单长期占用任务资源。
     *
     * @return void
     */
    public static function sync_pending_orders() {
        if (!function_exists('wc_get_orders')) {
            return;
        }

        $orders = wc_get_orders(
            array(
                'limit'        => 20,
                'status'       => array('pending', 'on-hold'),
                'payment_method' => 'musepay',
                'date_created' => '>' . (time() - 2 * DAY_IN_SECONDS),
                'meta_query'   => array(
                    array(
                        'key'     => '_musepay_request_id',
                        'compare' => 'EXISTS',
                    ),
                ),
            )
        );

        foreach ($orders as $order) {
            try {
                self::sync_order($order, 'cron');
            } catch (Exception $exception) {
                MusePay_Logger::warning('MusePay cron sync failed', array('order_id' => $order->get_id(), 'message' => $exception->getMessage()));
            }
        }
    }

    /**
     * 从请求体读取 JSON 或表单格式回调。
     * MusePay 回调 Content-Type 还需最终文档确认，因此这里兼容两种常见格式。
     *
     * @return array
     */
    private static function read_payload() {
        $raw     = file_get_contents('php://input');
        $payload = json_decode($raw, true);

        if (is_array($payload)) {
            return $payload;
        }

        if (!empty($_POST)) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            return wc_clean(wp_unslash($_POST)); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        }

        return array();
    }

    /**
     * 验证回调签名和商户号。
     * 没有配置回调验签密钥时默认拒绝，避免误把伪造请求当支付成功。
     *
     * @param array $payload 回调字段。
     * @param array $settings 插件配置。
     * @return void
     * @throws Exception 验证失败。
     */
    private static function verify_webhook(array $payload, array $settings) {
        $partner_id = self::get_payload_value($payload, 'partner_id');
        if ('' === $partner_id || $partner_id !== (string) self::setting($settings, 'partner_id')) {
            throw new Exception(__('MusePay webhook partner_id mismatch.', 'musepay-woocommerce-plugin'));
        }

        $verify_key = (string) self::setting($settings, 'webhook_public_key');
        if ('' === $verify_key) {
            $verify_key = (string) self::setting($settings, 'hmac_secret');
        }

        if ('' === $verify_key) {
            throw new Exception(__('MusePay webhook verify key is empty.', 'musepay-woocommerce-plugin'));
        }

        $sign_type = self::get_payload_value($payload, 'sign_type');
        if ('' === $sign_type) {
            $sign_type = (string) self::setting($settings, 'sign_type', 'RSA2');
        }

        if (!MusePay_Signer::verify_params($payload, $sign_type, $verify_key)) {
            throw new Exception(__('MusePay webhook signature invalid.', 'musepay-woocommerce-plugin'));
        }
    }

    /**
     * 校验 MusePay 数据和本地订单是否一致。
     * 金额、币种、订单号任一不匹配都不能标记支付成功，这是支付回调的核心安全边界。
     *
     * @param array    $payload MusePay 回调或查询响应。
     * @param WC_Order $order WooCommerce 订单。
     * @param array    $settings 插件配置。
     * @param bool     $strict_order_no 是否严格校验 order_no。
     * @return void
     * @throws Exception 数据不一致。
     */
    private static function assert_payload_matches_order(array $payload, $order, array $settings, $strict_order_no = true) {
        $request_id = self::get_payload_value($payload, 'request_id');
        if ($request_id !== (string) $order->get_meta('_musepay_request_id')) {
            throw new Exception(__('MusePay request_id mismatch.', 'musepay-woocommerce-plugin'));
        }

        $payload_order_no = self::get_payload_value($payload, 'order_no');
        $local_order_no   = (string) $order->get_meta('_musepay_order_no');
        if ($strict_order_no && '' !== $local_order_no && '' !== $payload_order_no && $payload_order_no !== $local_order_no) {
            throw new Exception(__('MusePay order_no mismatch.', 'musepay-woocommerce-plugin'));
        }

        $payload_currency = self::get_payload_value($payload, 'currency');
        if ('' !== $payload_currency && strtoupper($payload_currency) !== strtoupper($order->get_currency())) {
            $configured_pay_currency = strtoupper((string) self::setting($settings, 'pay_currency'));
            if ('' === $configured_pay_currency || strtoupper($payload_currency) !== $configured_pay_currency) {
                throw new Exception(__('MusePay currency mismatch.', 'musepay-woocommerce-plugin'));
            }
        }

        $payload_amount = self::get_payload_value($payload, 'order_amount');
        if ('' !== $payload_amount && function_exists('wc_format_decimal')) {
            $expected = wc_format_decimal($order->get_total(), wc_get_price_decimals());
            $actual   = wc_format_decimal($payload_amount, wc_get_price_decimals());
            if ($expected !== $actual) {
                throw new Exception(__('MusePay order amount mismatch.', 'musepay-woocommerce-plugin'));
            }
        }
    }

    /**
     * 应用 MusePay 状态到 WooCommerce 订单。
     * 成功订单不被失败回调降级，这是为了避免乱序通知导致已付款订单被错误关闭。
     *
     * @param WC_Order $order WooCommerce 订单。
     * @param array    $payload MusePay 回调或查询响应。
     * @param string   $source 状态来源。
     * @return void
     */
    private static function apply_status($order, array $payload, $source) {
        $status   = absint(self::get_payload_value($payload, 'status'));
        $order_no = self::get_payload_value($payload, 'order_no');

        if ('' !== $order_no && '' === (string) $order->get_meta('_musepay_order_no')) {
            $order->update_meta_data('_musepay_order_no', $order_no);
        }

        $order->update_meta_data('_musepay_status', $status);
        $order->update_meta_data('_musepay_last_sync_source', $source);
        $order->update_meta_data('_musepay_last_sync_time', current_time('mysql'));

        if (self::STATUS_SUCCESS === $status) {
            if (!$order->is_paid()) {
                $order->payment_complete('' !== $order_no ? $order_no : self::get_payload_value($payload, 'request_id'));
                $order->add_order_note(sprintf(__('MusePay payment confirmed by %1$s. MusePay order: %2$s', 'musepay-woocommerce-plugin'), $source, $order_no));
            }
        } elseif (self::STATUS_FAIL === $status) {
            if (!$order->is_paid()) {
                $order->update_status('failed', __('MusePay payment failed.', 'musepay-woocommerce-plugin'));
            } else {
                $order->add_order_note(__('MusePay reported failure after WooCommerce order was already paid. Status was not downgraded.', 'musepay-woocommerce-plugin'));
            }
        } elseif (self::STATUS_CLOSE === $status) {
            if (!$order->is_paid()) {
                $order->update_status('cancelled', __('MusePay payment closed.', 'musepay-woocommerce-plugin'));
            } else {
                $order->add_order_note(__('MusePay reported close after WooCommerce order was already paid. Status was not downgraded.', 'musepay-woocommerce-plugin'));
            }
        }

        $order->save();
    }

    /**
     * 根据 MusePay request_id 查找 WooCommerce 订单。
     *
     * @param string $request_id MusePay 商户订单号。
     * @return WC_Order|null
     */
    private static function find_order_by_request_id($request_id) {
        if ('' === (string) $request_id || !function_exists('wc_get_orders')) {
            return null;
        }

        $orders = wc_get_orders(
            array(
                'limit'      => 1,
                'meta_key'   => '_musepay_request_id',
                'meta_value' => $request_id,
            )
        );

        return !empty($orders) ? $orders[0] : null;
    }

    /**
     * 从 payload 中安全读取字段。
     *
     * @param array  $payload 数据源。
     * @param string $key 字段名。
     * @return string
     */
    private static function get_payload_value(array $payload, $key) {
        return isset($payload[$key]) ? (string) $payload[$key] : '';
    }

    /**
     * 读取配置。
     *
     * @param array  $settings 配置数组。
     * @param string $key 配置 key。
     * @param mixed  $default 默认值。
     * @return mixed
     */
    private static function setting(array $settings, $key, $default = '') {
        return isset($settings[$key]) ? $settings[$key] : $default;
    }

    /**
     * 输出 JSON 响应并结束请求。
     * 回调 ACK 格式最终应以 MusePay notify 文档为准，目前先返回 JSON success/fail。
     *
     * @param array $data 响应内容。
     * @param int   $status HTTP 状态码。
     * @return void
     */
    private static function send_json_response(array $data, $status) {
        status_header($status);
        wp_send_json($data);
    }
}
