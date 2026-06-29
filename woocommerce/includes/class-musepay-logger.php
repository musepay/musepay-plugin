<?php
/**
 * MusePay 日志封装。
 *
 * @package MusePay\WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 该类集中处理 WooCommerce 日志，避免业务类直接散落调用 wc_get_logger。
 * 统一入口便于后续对敏感字段脱敏、开关控制和日志通道调整。
 */
class MusePay_Logger {

    /** @var string WooCommerce 日志 source，用于后台定位日志文件。 */
    const SOURCE = 'musepay';

    /**
     * 写 info 日志。
     *
     * @param string $message 日志消息。
     * @param array  $context 上下文信息。
     * @return void
     */
    public static function info($message, array $context = array()) {
        self::log('info', $message, $context);
    }

    /**
     * 写 warning 日志。
     *
     * @param string $message 日志消息。
     * @param array  $context 上下文信息。
     * @return void
     */
    public static function warning($message, array $context = array()) {
        self::log('warning', $message, $context);
    }

    /**
     * 写 error 日志。
     *
     * @param string $message 日志消息。
     * @param array  $context 上下文信息。
     * @return void
     */
    public static function error($message, array $context = array()) {
        self::log('error', $message, $context);
    }

    /**
     * 底层日志写入方法。
     * 默认只有配置开启 debug 时才写日志，错误日志仍保留，方便排查支付异常。
     *
     * @param string $level 日志级别。
     * @param string $message 日志消息。
     * @param array  $context 上下文信息。
     * @return void
     */
    private static function log($level, $message, array $context = array()) {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        $settings = get_option('woocommerce_musepay_settings', array());
        $debug    = isset($settings['debug']) && 'yes' === $settings['debug'];

        if (!$debug && 'error' !== $level) {
            return;
        }

        $logger = wc_get_logger();
        $logger->log($level, $message, array_merge(array('source' => self::SOURCE), self::mask_context($context)));
    }

    /**
     * 对日志上下文里的敏感字段做脱敏。
     * 支付日志常包含签名、密钥、nonce，直接输出会扩大泄露面，因此只保留少量定位信息。
     *
     * @param array $context 原始上下文。
     * @return array
     */
    private static function mask_context(array $context) {
        $sensitive_keys = array('sign', 'private_key', 'public_key', 'hmac_secret', 'secret', 'nonce');

        foreach ($context as $key => $value) {
            if (in_array($key, $sensitive_keys, true)) {
                $context[$key] = self::mask_value((string) $value);
            }

            if (is_array($value)) {
                $context[$key] = self::mask_context($value);
            }
        }

        return $context;
    }

    /**
     * 字符串脱敏，只保留首尾少量字符用于联调定位。
     *
     * @param string $value 原始值。
     * @return string
     */
    private static function mask_value($value) {
        if (strlen($value) <= 8) {
            return '***';
        }

        return substr($value, 0, 4) . '***' . substr($value, -4);
    }
}
