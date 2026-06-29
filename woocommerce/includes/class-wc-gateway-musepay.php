<?php
/**
 * WooCommerce MusePay Gateway。
 *
 * @package MusePay\WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * MusePay WooCommerce 支付网关。
 * 该类对接 WooCommerce checkout 生命周期，把本地订单转换成 trade-center `/v1/order/pay` 请求。
 */
class WC_Gateway_MusePay extends WC_Payment_Gateway {

    /**
     * 构造支付网关。
     * 这里定义 WooCommerce 后台展示信息、配置项、保存配置 hook 和 thank-you 页查单逻辑。
     */
    public function __construct() {
        $this->id                 = 'musepay';
        $this->method_title       = __('MusePay', 'musepay-woocommerce-plugin');
        $this->method_description = __('Redirect customers to MusePay checkout and sync payment status through webhook/query.', 'musepay-woocommerce-plugin');
        $this->has_fields         = false;
        $this->supports           = array('products');

        $this->init_form_fields();
        $this->init_settings();

        $this->title       = $this->get_option('title', __('MusePay', 'musepay-woocommerce-plugin'));
        $this->description = $this->get_option('description', __('Pay securely with MusePay.', 'musepay-woocommerce-plugin'));
        $this->enabled     = $this->get_option('enabled', 'no');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        add_action('woocommerce_thankyou_' . $this->id, array($this, 'maybe_sync_on_return'));
    }

    /**
     * 定义后台配置字段。
     * 配置项尽量贴近 trade-center 开放接口字段，降低商户与接口文档之间的映射成本。
     *
     * @return void
     */
    public function init_form_fields() {
        $this->form_fields = array(
            'enabled' => array(
                'title'   => __('Enable/Disable', 'musepay-woocommerce-plugin'),
                'type'    => 'checkbox',
                'label'   => __('Enable MusePay payment', 'musepay-woocommerce-plugin'),
                'default' => 'no',
            ),
            'title' => array(
                'title'       => __('Title', 'musepay-woocommerce-plugin'),
                'type'        => 'text',
                'description' => __('Payment method title shown to customers.', 'musepay-woocommerce-plugin'),
                'default'     => __('MusePay', 'musepay-woocommerce-plugin'),
                'desc_tip'    => true,
            ),
            'description' => array(
                'title'       => __('Description', 'musepay-woocommerce-plugin'),
                'type'        => 'textarea',
                'default'     => __('You will be redirected to MusePay checkout to complete payment.', 'musepay-woocommerce-plugin'),
                'description' => __('Payment method description shown at checkout.', 'musepay-woocommerce-plugin'),
            ),
            'api_base_url' => array(
                'title'       => __('API Base URL', 'musepay-woocommerce-plugin'),
                'type'        => 'text',
                'description' => __('Trade-center API base URL, for example https://api.example.com.', 'musepay-woocommerce-plugin'),
                'default'     => '',
            ),
            'partner_id' => array(
                'title'       => __('Partner ID', 'musepay-woocommerce-plugin'),
                'type'        => 'text',
                'description' => __('MusePay merchant partner_id.', 'musepay-woocommerce-plugin'),
                'default'     => '',
            ),
            'sign_type' => array(
                'title'       => __('Sign Type', 'musepay-woocommerce-plugin'),
                'type'        => 'select',
                'description' => __('Must match MusePay trade-center sign configuration.', 'musepay-woocommerce-plugin'),
                'default'     => 'RSA2',
                'options'     => array(
                    'RSA2'        => 'RSA2 / SHA256withRSA',
                    'RSA'         => 'RSA / SHA1withRSA',
                    'HMAC_SHA256' => 'HMAC-SHA256',
                    'MD5'         => 'MD5',
                ),
            ),
            'private_key' => array(
                'title'       => __('Private Key', 'musepay-woocommerce-plugin'),
                'type'        => 'textarea',
                'description' => __('Private key for signing requests when sign type is RSA/RSA2. It is never printed in logs.', 'musepay-woocommerce-plugin'),
                'default'     => '',
            ),
            'webhook_public_key' => array(
                'title'       => __('Webhook Public Key', 'musepay-woocommerce-plugin'),
                'type'        => 'textarea',
                'description' => __('Public key for verifying MusePay webhook signatures. For HMAC/MD5, use HMAC Secret below.', 'musepay-woocommerce-plugin'),
                'default'     => '',
            ),
            'hmac_secret' => array(
                'title'       => __('HMAC/MD5 Secret', 'musepay-woocommerce-plugin'),
                'type'        => 'password',
                'description' => __('Shared secret for HMAC-SHA256 or MD5 signing.', 'musepay-woocommerce-plugin'),
                'default'     => '',
            ),
            'pay_currency' => array(
                'title'       => __('Pay Currency', 'musepay-woocommerce-plugin'),
                'type'        => 'text',
                'description' => __('Optional pay_currency sent to MusePay, for example USDT. Leave empty to use order currency.', 'musepay-woocommerce-plugin'),
                'default'     => '',
            ),
            'payment_method' => array(
                'title'       => __('Payment Method', 'musepay-woocommerce-plugin'),
                'type'        => 'select',
                'description' => __('MVP recommends on_line, which redirects customers to MusePay checkout.', 'musepay-woocommerce-plugin'),
                'default'     => 'on_line',
                'options'     => array(
                    'on_line'  => 'on_line',
                    'on_chain' => 'on_chain',
                    'direct'   => 'direct',
                ),
            ),
            'payment_type' => array(
                'title'       => __('Payment Type', 'musepay-woocommerce-plugin'),
                'type'        => 'text',
                'description' => __('Required only for direct mode, for example wallet, qrcode, virtual_account.', 'musepay-woocommerce-plugin'),
                'default'     => '',
            ),
            'payment_channel' => array(
                'title'       => __('Payment Channel', 'musepay-woocommerce-plugin'),
                'type'        => 'text',
                'description' => __('Required only for direct mode, for example pix, bca, dana.', 'musepay-woocommerce-plugin'),
                'default'     => '',
            ),
            'timeout' => array(
                'title'       => __('HTTP Timeout', 'musepay-woocommerce-plugin'),
                'type'        => 'number',
                'description' => __('API request timeout in seconds.', 'musepay-woocommerce-plugin'),
                'default'     => 30,
            ),
            'debug' => array(
                'title'   => __('Debug Log', 'musepay-woocommerce-plugin'),
                'type'    => 'checkbox',
                'label'   => __('Enable WooCommerce logs for MusePay', 'musepay-woocommerce-plugin'),
                'default' => 'no',
            ),
        );
    }

    /**
     * 处理 WooCommerce 支付请求。
     * 该方法必须返回 WooCommerce 标准结构：result + redirect。
     *
     * @param int $order_id WooCommerce 订单 ID。
     * @return array
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);
        if (!$order) {
            wc_add_notice(__('Invalid WooCommerce order.', 'musepay-woocommerce-plugin'), 'error');
            return array('result' => 'failure');
        }

        try {
            $existing_request_id   = (string) $order->get_meta('_musepay_request_id');
            $existing_checkout_url = (string) $order->get_meta('_musepay_checkout_url');
            $existing_status       = absint($order->get_meta('_musepay_status'));
            $is_terminal_failure   = in_array($existing_status, array(MusePay_Order_Sync::STATUS_FAIL, MusePay_Order_Sync::STATUS_CLOSE), true);

            if (!$is_terminal_failure && '' !== $existing_checkout_url) {
                return array(
                    'result'   => 'success',
                    'redirect' => $existing_checkout_url,
                );
            }

            if (!$is_terminal_failure && '' !== $existing_request_id) {
                MusePay_Order_Sync::sync_order($order, 'retry_before_create');
                $existing_checkout_url = (string) $order->get_meta('_musepay_checkout_url');
                if ('' !== $existing_checkout_url) {
                    return array(
                        'result'   => 'success',
                        'redirect' => $existing_checkout_url,
                    );
                }

                throw new Exception(__('MusePay payment order already exists but checkout_url is unavailable. Please contact support.', 'musepay-woocommerce-plugin'));
            }

            $client      = new MusePay_API_Client($this->settings);
            $pay_request = $this->build_pay_request($order);
            $response    = $client->create_pay_order($pay_request);

            $checkout_url = isset($response['checkout_url']) ? (string) $response['checkout_url'] : '';
            if ('' === $checkout_url) {
                throw new Exception(__('MusePay did not return checkout_url.', 'musepay-woocommerce-plugin'));
            }

            if (isset($pay_request['request_id'])) {
                $response['request_id'] = $pay_request['request_id'];
            }

            $this->save_pay_response($order, $response);
            $order->update_status('pending', __('Awaiting MusePay payment.', 'musepay-woocommerce-plugin'));
            $order->save();

            return array(
                'result'   => 'success',
                'redirect' => $checkout_url,
            );
        } catch (Exception $exception) {
            MusePay_Logger::error('MusePay process payment failed', array('order_id' => $order_id, 'message' => $exception->getMessage()));
            wc_add_notice(__('MusePay payment could not be started. Please try again or choose another payment method.', 'musepay-woocommerce-plugin'), 'error');
            return array('result' => 'failure');
        }
    }

    /**
     * 构建 `/v1/order/pay` 请求业务字段。
     * 字段名保持 trade-center VO 的下划线风格，减少序列化兼容风险。
     *
     * @param WC_Order $order WooCommerce 订单。
     * @return array
     */
    private function build_pay_request($order) {
        $attempt    = absint($order->get_meta('_musepay_payment_attempt')) + 1;
        $request_id = $this->build_request_id($order, $attempt);
        $customer   = array(
            'name'  => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'email' => $order->get_billing_email(),
            'phone' => $order->get_billing_phone(),
        );

        $params = array(
            'request_id'      => $request_id,
            'currency'        => strtoupper($order->get_currency()),
            'amount'          => wc_format_decimal($order->get_total(), wc_get_price_decimals()),
            'payment_method'  => $this->get_option('payment_method', 'on_line'),
            'product_name'    => $this->build_product_name($order),
            'customer_ref_id' => $order->get_customer_id() ? 'wp_customer_' . $order->get_customer_id() : 'guest_order_' . $order->get_id(),
            'remark'          => 'WC#' . $order->get_order_number(),
            'email'           => $order->get_billing_email(),
            'customer'        => wp_json_encode($customer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'notify_url'      => WC()->api_request_url('musepay'),
            'return_url'      => $this->get_return_url($order),
        );

        $pay_currency = strtoupper(trim((string) $this->get_option('pay_currency')));
        if ('' !== $pay_currency) {
            $params['pay_currency'] = $pay_currency;
        }

        if ('direct' === $params['payment_method']) {
            $params['payment_type']    = trim((string) $this->get_option('payment_type'));
            $params['payment_channel'] = trim((string) $this->get_option('payment_channel'));
        }

        $order->update_meta_data('_musepay_request_id', $request_id);
        $order->update_meta_data('_musepay_payment_attempt', $attempt);
        $order->save();

        return $params;
    }

    /**
     * 生成商户订单号。
     * 加入站点 hash 是为了避免多 WordPress 站点共享同一 partner_id 时订单号撞车。
     *
     * @param WC_Order $order WooCommerce 订单。
     * @param int      $attempt 支付尝试次数。
     * @return string
     */
    private function build_request_id($order, $attempt) {
        $site_hash = substr(md5(home_url()), 0, 8);
        return sprintf('wc_%s_%s_%d', $site_hash, $order->get_id(), $attempt);
    }

    /**
     * 构建商品摘要。
     * trade-center 要求 product_name 非空，WooCommerce 订单可能包含多个商品，因此这里只取前几个名称摘要。
     *
     * @param WC_Order $order WooCommerce 订单。
     * @return string
     */
    private function build_product_name($order) {
        $names = array();
        foreach ($order->get_items() as $item) {
            $names[] = $item->get_name();
            if (count($names) >= 3) {
                break;
            }
        }

        $name = implode(', ', $names);
        if ('' === $name) {
            $name = 'WooCommerce Order #' . $order->get_order_number();
        }

        return mb_substr($name, 0, 128);
    }

    /**
     * 保存 MusePay 下单响应。
     * 这些 meta 是后续回调校验、主动查单和重复支付幂等的依据。
     *
     * @param WC_Order $order WooCommerce 订单。
     * @param array    $response MusePay 响应。
     * @return void
     */
    private function save_pay_response($order, array $response) {
        $meta_map = array(
            '_musepay_request_id'   => 'request_id',
            '_musepay_order_no'     => 'order_no',
            '_musepay_checkout_url' => 'checkout_url',
            '_musepay_status'       => 'status',
            '_musepay_pay_currency' => 'pay_currency',
            '_musepay_pay_amount'   => 'pay_amount',
        );

        foreach ($meta_map as $meta_key => $response_key) {
            if (isset($response[$response_key])) {
                $order->update_meta_data($meta_key, $response[$response_key]);
            }
        }

        $order->add_order_note(sprintf(__('MusePay payment order created. MusePay order: %s', 'musepay-woocommerce-plugin'), isset($response['order_no']) ? $response['order_no'] : ''));
    }

    /**
     * 用户从 MusePay 回到 thank-you 页时做一次主动查单。
     * return_url 只作为用户体验入口，不直接代表支付成功。
     *
     * @param int $order_id WooCommerce 订单 ID。
     * @return void
     */
    public function maybe_sync_on_return($order_id) {
        $order = wc_get_order($order_id);
        if (!$order || $order->is_paid()) {
            return;
        }

        try {
            MusePay_Order_Sync::sync_order($order, 'return_url');
        } catch (Exception $exception) {
            MusePay_Logger::warning('MusePay return sync failed', array('order_id' => $order_id, 'message' => $exception->getMessage()));
        }
    }
}
