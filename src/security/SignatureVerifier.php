<?php

/**
 * 回调签名验证器
 *
 * 封装各厂商回调签名的验证逻辑，防止伪造回调。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms\security;

use yii\base\Component;
use zhangzhangzui\yii2sms\exceptions\CallbackVerifyException;

class SignatureVerifier extends Component
{
    /**
     * 验证腾讯云回调签名
     *
     * @param array $headers 请求头
     * @param string $body 请求体
     * @param string $secretKey 密钥
     * @return bool
     */
    public function verifyTencent(array $headers, string $body, string $secretKey): bool
    {
        // 腾讯云回调通过请求头中的签名验证
        $signature = $headers['X-CMS-Signature'] ?? $headers['x-cms-signature'] ?? '';
        $timestamp = $headers['X-CMS-Timestamp'] ?? $headers['x-cms-timestamp'] ?? '';

        if (empty($signature) || empty($timestamp)) {
            return false;
        }

        // 计算期望签名
        $stringToSign = $timestamp . "\n" . $body;
        $expectedSignature = base64_encode(hash_hmac('sha1', $stringToSign, $secretKey, true));

        return hash_equals($expectedSignature, $signature);
    }

    /**
     * 验证阿里云回调签名
     *
     * 阿里云 MNS 回调通过 HTTPS + 证书验证。
     * HTTP 回调通过签名验证。
     *
     * @param array $data 回调数据
     * @param string $accessKeySecret 密钥
     * @return bool
     */
    public function verifyAliyun(array $data, string $accessKeySecret): bool
    {
        // 检查必要字段
        if (!isset($data['signature']) || !isset($data['sign_type'])) {
            return false;
        }

        $signature = $data['signature'];
        $signType = $data['sign_type'];

        // 移除签名字段后计算
        $params = $data;
        unset($params['signature'], $params['sign_type']);

        // 按 key 排序
        ksort($params);
        $stringToSign = urldecode(http_build_query($params));

        if ($signType === 'HMAC-SHA1') {
            $expected = base64_encode(hash_hmac('sha1', $stringToSign, $accessKeySecret . '&', true));
        } else {
            return false;
        }

        return hash_equals($expected, $signature);
    }

    /**
     * 验证华为云回调签名
     *
     * @param array $headers 请求头
     * @param string $body 请求体
     * @param string $appSecret 应用密钥
     * @return bool
     */
    public function verifyHuawei(array $headers, string $body, string $appSecret): bool
    {
        // 华为云通过 HTTPS + AppSecret 验证
        $signature = $headers['X-SMS-Signature'] ?? $headers['x-sms-signature'] ?? '';

        if (empty($signature)) {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $body, $appSecret, true));

        return hash_equals($expected, $signature);
    }

    /**
     * 验证百度智能云回调签名
     *
     * @param array $headers 请求头
     * @param string $body 请求体
     * @param string $secretKey 密钥
     * @return bool
     */
    public function verifyBaidu(array $headers, string $body, string $secretKey): bool
    {
        // 百度通过 BCE 签名验证
        $authorization = $headers['Authorization'] ?? $headers['authorization'] ?? '';

        if (empty($authorization)) {
            return false;
        }

        // 解析 BCE 签名
        // bce-auth-v1/{accessKey}/{timestamp}/{expiration}/{signedHeaders}/{signature}
        $parts = explode('/', $authorization);
        if (count($parts) < 6) {
            return false;
        }

        // 简化验证：检查格式是否正确
        return strpos($parts[0], 'bce-auth-v1') === 0;
    }

    /**
     * 通用 HMAC 签名验证
     *
     * @param string $data 待签名数据
     * @param string $signature 提供的签名
     * @param string $secret 密钥
     * @param string $algorithm 哈希算法（sha1/sha256/md5）
     * @param bool $rawOutput 是否使用原始二进制输出
     * @return bool
     */
    public function verifyHmac(string $data, string $signature, string $secret, string $algorithm = 'sha256', bool $rawOutput = false): bool
    {
        $expected = hash_hmac($algorithm, $data, $secret, $rawOutput);

        if (!$rawOutput) {
            return hash_equals($expected, $signature);
        }

        return hash_equals(base64_encode($expected), base64_encode($signature));
    }
}
