<?php
/**
 * MusePay 开放接口签名工具。
 *
 * @package MusePay\WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * 该类负责生成请求签名和验证回调签名。
 * trade-center 服务端当前会把请求对象转换成 Map，排除 sign 字段后拼接字符串再验签。
 * PHP 侧必须集中实现同一套规范，避免下单、查单、回调各自实现导致联调差异。
 */
class MusePay_Signer {

    /**
     * 为请求参数补充 sign。
     *
     * @param array  $params 参与请求的字段，必须已经包含业务字段和公共字段。
     * @param string $sign_type 签名类型，常见值：RSA2、RSA、HMAC_SHA256、MD5。
     * @param string $secret 私钥或 HMAC/MD5 密钥。
     * @return array
     * @throws Exception 当签名配置不可用时抛出异常，避免发送无法验签的请求。
     */
    public static function sign_params(array $params, $sign_type, $secret) {
        $content = self::canonicalize($params);
        $sign    = self::sign_content($content, $sign_type, $secret);

        $params['sign'] = $sign;
        return $params;
    }

    /**
     * 验证 MusePay 回调签名。
     *
     * @param array  $params 回调字段。
     * @param string $sign_type 签名类型。
     * @param string $public_key_or_secret RSA 公钥或 HMAC/MD5 密钥。
     * @return bool
     */
    public static function verify_params(array $params, $sign_type, $public_key_or_secret) {
        if (empty($params['sign'])) {
            return false;
        }

        $sign    = (string) $params['sign'];
        $content = self::canonicalize($params);
        $type    = strtoupper(trim((string) $sign_type));

        if (in_array($type, array('HMAC_SHA256', 'HMAC-SHA256'), true)) {
            return hash_equals($sign, hash_hmac('sha256', $content, (string) $public_key_or_secret));
        }

        if ('MD5' === $type) {
            return hash_equals(strtolower($sign), strtolower(md5($content . (string) $public_key_or_secret)));
        }

        $public_key = self::normalize_public_key($public_key_or_secret);
        if (!$public_key) {
            return false;
        }

        $algorithm = in_array($type, array('RSA', 'RSA_SHA1'), true) ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256;
        $decoded   = base64_decode($sign, true);
        if (false === $decoded) {
            return false;
        }

        return 1 === openssl_verify($content, $decoded, $public_key, $algorithm);
    }

    /**
     * 生成待签名字符串。
     * 规则：排除 sign；跳过 null 和空字符串；按字段名升序；数组/对象稳定 JSON 化；使用 key=value 通过 & 拼接。
     * 这个规则是当前插件侧的可执行约定，最终仍应以 trade-center 对外签名文档为准。
     *
     * @param array $params 原始字段。
     * @return string
     */
    public static function canonicalize(array $params) {
        unset($params['sign']);

        $filtered = array();
        foreach ($params as $key => $value) {
            if (null === $value || '' === $value) {
                continue;
            }

            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            } elseif (is_array($value) || is_object($value)) {
                $value = wp_json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            $filtered[(string) $key] = (string) $value;
        }

        ksort($filtered, SORT_STRING);

        $pairs = array();
        foreach ($filtered as $key => $value) {
            $pairs[] = $key . '=' . $value;
        }

        return implode('&', $pairs);
    }

    /**
     * 对待签名字符串执行具体算法。
     *
     * @param string $content 待签名字符串。
     * @param string $sign_type 签名类型。
     * @param string $secret 私钥或共享密钥。
     * @return string
     * @throws Exception 签名失败时抛出异常。
     */
    private static function sign_content($content, $sign_type, $secret) {
        $type = strtoupper(trim((string) $sign_type));

        if ('' === trim((string) $secret)) {
            throw new Exception(__('MusePay signing secret/private key is empty.', 'musepay-woocommerce-plugin'));
        }

        if (in_array($type, array('HMAC_SHA256', 'HMAC-SHA256'), true)) {
            return hash_hmac('sha256', $content, (string) $secret);
        }

        if ('MD5' === $type) {
            return md5($content . (string) $secret);
        }

        $private_key = self::normalize_private_key($secret);
        if (!$private_key) {
            throw new Exception(__('MusePay private key is invalid.', 'musepay-woocommerce-plugin'));
        }

        $algorithm = in_array($type, array('RSA', 'RSA_SHA1'), true) ? OPENSSL_ALGO_SHA1 : OPENSSL_ALGO_SHA256;
        $signature = '';
        $ok        = openssl_sign($content, $signature, $private_key, $algorithm);

        if (!$ok) {
            throw new Exception(__('MusePay request signing failed.', 'musepay-woocommerce-plugin'));
        }

        return base64_encode($signature);
    }

    /**
     * 规范化 RSA 私钥。
     * 商户后台复制密钥时常会丢失 PEM 头尾或换行，因此这里兼容单行 base64 形式。
     *
     * @param string $key 原始私钥。
     * @return string|false
     */
    private static function normalize_private_key($key) {
        $key = trim((string) $key);
        if (false !== strpos($key, 'BEGIN')) {
            return $key;
        }

        $body = chunk_split(str_replace(array("\r", "\n", ' '), '', $key), 64, "\n");
        return "-----BEGIN PRIVATE KEY-----\n" . $body . "-----END PRIVATE KEY-----";
    }

    /**
     * 规范化 RSA 公钥。
     *
     * @param string $key 原始公钥。
     * @return string|false
     */
    private static function normalize_public_key($key) {
        $key = trim((string) $key);
        if ('' === $key) {
            return false;
        }

        if (false !== strpos($key, 'BEGIN')) {
            return $key;
        }

        $body = chunk_split(str_replace(array("\r", "\n", ' '), '', $key), 64, "\n");
        return "-----BEGIN PUBLIC KEY-----\n" . $body . "-----END PUBLIC KEY-----";
    }
}
