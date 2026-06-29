<?php
/**
 * MusePay OpenAPI Client。
 *
 * @package MusePay\WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 该类封装 trade-center 开放接口调用。
 * Gateway 和订单同步模块只关心“创建支付单/查询订单”两个业务动作，不直接拼 URL、签名或解析 HTTP 错误。
 */
class MusePay_API_Client {

    /** @var array 插件后台配置。 */
    private $settings;

    /**
     * 构造 API Client。
     *
     * @param array $settings WooCommerce gateway settings。
     */
    public function __construct(array $settings) {
        $this->settings = $settings;
    }

    /**
     * 调用 trade-center 创建支付单。
     *
     * @param array $business_params PayOrderRequest 业务字段。
     * @return array PayOrderResponse 字段。
     * @throws Exception 网络、签名或业务响应异常。
     */
    public function create_pay_order(array $business_params) {
        return $this->post('/v1/order/pay', $business_params);
    }

    /**
     * 调用 trade-center 查询订单。
     *
     * @param string $request_id 商户订单号。
     * @param string $order_no MusePay 订单号，可为空。
     * @return array QueryOrderResponse 字段。
     * @throws Exception 网络、签名或业务响应异常。
     */
    public function query_order($request_id, $order_no = '') {
        $params = array(
            'request_id' => $request_id,
        );

        if ('' !== (string) $order_no) {
            $params['order_no'] = $order_no;
        }

        return $this->post('/v1/order/query', $params);
    }

    /**
     * 发送 POST JSON 请求。
     * 每次请求都生成新的 timestamp 和 nonce，避免触发 trade-center 的 60 秒 nonce 去重。
     *
     * @param string $path API path。
     * @param array  $business_params 业务字段。
     * @return array 响应数组。
     * @throws Exception 请求失败或响应异常。
     */
    private function post($path, array $business_params) {
        $params = array_merge($business_params, $this->build_common_params());
        $params = MusePay_Signer::sign_params($params, $this->get_sign_type(), $this->get_signing_secret());
        $url    = $this->build_url($path);

        MusePay_Logger::info('MusePay request', array('url' => $url, 'params' => $params));

        $response = wp_remote_post(
            $url,
            array(
                'timeout' => $this->get_timeout(),
                'headers' => array(
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Accept'       => 'application/json',
                ),
                'body'    => wp_json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            )
        );

        if (is_wp_error($response)) {
            throw new Exception($response->get_error_message());
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);

        MusePay_Logger::info('MusePay response', array('http_code' => $code, 'body' => $body));

        if ($code < 200 || $code >= 300) {
            throw new Exception(sprintf('MusePay HTTP error: %d %s', $code, $body));
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new Exception(__('MusePay returned non-JSON response.', 'musepay-woocommerce-plugin'));
        }

        return $this->normalize_response($decoded);
    }

    /**
     * 生成开放接口公共字段。
     * timestamp 使用毫秒，兼容 Java 侧当前对 10/13 位时间戳的判断逻辑。
     *
     * @return array
     */
    private function build_common_params() {
        return array(
            'partner_id' => (string) $this->get_setting('partner_id'),
            'sign_type'  => $this->get_sign_type(),
            'timestamp'  => (string) round(microtime(true) * 1000),
            'nonce'      => wp_generate_uuid4(),
        );
    }

    /**
     * 构造完整 API URL。
     *
     * @param string $path API path。
     * @return string
     */
    private function build_url($path) {
        return rtrim((string) $this->get_setting('api_base_url'), '/') . '/' . ltrim($path, '/');
    }

    /**
     * 兼容直接对象响应和 Result 包装响应。
     * trade-center 当前 controller 直接返回 VO；如果网关层后续统一包装 data，这里也能兼容。
     *
     * @param array $decoded JSON 解码结果。
     * @return array
     * @throws Exception 明确业务失败时抛异常。
     */
    private function normalize_response(array $decoded) {
        if (isset($decoded['success']) && false === $decoded['success']) {
            $message = isset($decoded['message']) ? $decoded['message'] : wp_json_encode($decoded);
            throw new Exception($message);
        }

        if (isset($decoded['code']) && !in_array((string) $decoded['code'], array('0', '200', 'SUCCESS'), true)) {
            $message = isset($decoded['message']) ? $decoded['message'] : wp_json_encode($decoded);
            throw new Exception($message);
        }

        if (isset($decoded['data']) && is_array($decoded['data']) && !isset($decoded['order_no']) && !isset($decoded['request_id'])) {
            return $decoded['data'];
        }

        return $decoded;
    }

    /**
     * 获取签名类型。
     *
     * @return string
     */
    private function get_sign_type() {
        $sign_type = (string) $this->get_setting('sign_type', 'RSA2');
        return '' === $sign_type ? 'RSA2' : $sign_type;
    }

    /**
     * 获取请求签名密钥。
     * RSA/RSA2 使用 private_key，HMAC/MD5 使用 hmac_secret。
     *
     * @return string
     */
    private function get_signing_secret() {
        $sign_type = strtoupper($this->get_sign_type());
        if (in_array($sign_type, array('HMAC_SHA256', 'HMAC-SHA256', 'MD5'), true)) {
            return (string) $this->get_setting('hmac_secret');
        }

        return (string) $this->get_setting('private_key');
    }

    /**
     * HTTP 超时时间。
     *
     * @return int
     */
    private function get_timeout() {
        $timeout = absint($this->get_setting('timeout', 30));
        return $timeout > 0 ? $timeout : 30;
    }

    /**
     * 读取配置值。
     *
     * @param string $key 配置 key。
     * @param mixed  $default 默认值。
     * @return mixed
     */
    private function get_setting($key, $default = '') {
        return isset($this->settings[$key]) ? $this->settings[$key] : $default;
    }
}
