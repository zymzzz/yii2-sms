<?php

/**
 * 腾讯云短信驱动
 *
 * 对接腾讯云短信 API（sms.tencentcloudapi.com），零第三方 SDK。
 * 使用 TC3-HMAC-SHA256 签名算法自行构造请求。
 *
 * API 文档：https://cloud.tencent.cn/document/product/382
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms\drivers;

use yii\base\InvalidConfigException;
use zhangzhangzui\yii2sms\AbstractSmsDriver;
use zhangzhangzui\yii2sms\SmsMessage;
use zhangzhangzui\yii2sms\SmsResult;
use zhangzhangzui\yii2sms\exceptions\SendException;
use zhangzhangzui\yii2sms\exceptions\SmsException;
use zhangzhangzui\yii2sms\exceptions\CallbackVerifyException;

class TencentSmsDriver extends AbstractSmsDriver
{
    /**
     * @var string 腾讯云 SecretId
     */
    public $secretId;

    /**
     * @var string 腾讯云 SecretKey
     */
    public $secretKey;

    /**
     * @var string 短信应用 SdkAppId
     */
    public $appId;

    /**
     * @var string 短信签名
     */
    public $sign;

    /**
     * @var string API 域名
     */
    public $host = 'sms.tencentcloudapi.com';

    /**
     * @var string API 版本
     */
    public $version = '2021-01-11';

    /**
     * @var string 地域
     */
    public $region = 'ap-guangzhou';

    /**
     * @var string 产品名（参与签名的 service，须与 API 域名前缀一致）
     */
    public $service = 'sms';

    /**
     * @var string 驱动名称
     */
    protected $name = 'tencent';

    /**
     * 发送单条短信
     *
     * @param SmsMessage $message
     * @return SmsResult
     */
    public function send(SmsMessage $message): SmsResult
    {
        $startTime = microtime(true);

        // 构造请求体
        $params = [
            'SmsSdkAppId' => $this->appId,
            'SignName' => $message->sign ?: $this->sign,
            'TemplateId' => $this->extractTemplateId($message),
            'PhoneNumberSet' => [$this->formatPhone($message->phoneNumber)],
        ];

        // 模板参数（腾讯云要求索引数组）
        if (!empty($message->params)) {
            $params['TemplateParamSet'] = array_values($message->params);
        }

        try {
            $response = $this->requestApi('SendSms', $params);
            $data = $response;

            // 腾讯云返回 SendStatusSet 数组
            if (!isset($data['SendStatusSet'][0])) {
                throw new SendException(
                    '腾讯云响应格式异常',
                    $this->name,
                    null,
                    json_encode($data, JSON_UNESCAPED_UNICODE)
                );
            }

            $status = $data['SendStatusSet'][0];
            $success = ($status['Code'] === 'Ok');
            $duration = microtime(true) - $startTime;

            $result = new SmsResult([
                'success' => $success,
                'channel' => $this->name,
                'phoneNumber' => $message->phoneNumber,
                'messageId' => $message->messageId,
                'providerSerialNo' => $status['SerialNo'] ?? null,
                'requestId' => $data['RequestId'] ?? null,
                'sign' => $params['SignName'],
                'scene' => $message->scene,
                'params' => $message->params,
                'fullContent' => $this->buildFullContent($params['SignName'], $message),
                'duration' => $duration,
            ]);

            if (!$success) {
                $result->errorMessage = $status['Message'] ?? '未知错误';
                $result->providerErrorCode = $status['Code'] ?? null;
                $result->providerErrorMessage = $status['Message'] ?? null;
            }

            $this->log($success ? '发送成功' : '发送失败', [
                'phone' => $message->phoneNumber,
                'code' => $status['Code'] ?? '',
            ]);

            return $result;

        } catch (SendException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new SendException(
                "腾讯云短信发送异常：{$e->getMessage()}",
                $this->name,
                null,
                null,
                null,
                [],
                $e
            );
        }
    }

    /**
     * 查询短信送达状态
     *
     * @param string $messageId
     * @param string $phoneNumber
     * @return array
     */
    public function queryStatus(string $messageId, string $phoneNumber): array
    {
        $params = [
            'SmsSdkAppId' => $this->appId,
            'PhoneNumberSet' => [$this->formatPhone($phoneNumber)],
            'Limit' => 1,
        ];

        $response = $this->requestApi('PullSmsSendStatusByPhoneNumber', $params);

        if (!isset($response['PullSmsSendStatusSet'][0])) {
            return ['status' => 'unknown', 'providerCode' => '', 'providerMessage' => '无查询结果'];
        }

        $status = $response['PullSmsSendStatusSet'][0];
        $deliveryStatus = ($status['ReportStatus'] === 'SUCCESS') ? 'success' : 'fail';

        return [
            'status' => $deliveryStatus,
            'providerCode' => $status['Code'] ?? '',
            'providerMessage' => $status['Message'] ?? '',
            'receiveTime' => $status['ReceiveTime'] ?? '',
        ];
    }

    /**
     * 解析回调请求
     *
     * @param mixed $request
     * @return array
     */
    public function parseCallback($request): array
    {
        $data = $this->extractCallbackData($request);

        // 腾讯云回调格式：
        // {"result": [{"err": 0, "errmsg": "DELIVRD", "sid": "xxx", ...}]}
        $callback = $data['result'][0] ?? $data;

        $status = 'unknown';
        if (isset($callback['err'])) {
            $status = ($callback['err'] === 0) ? 'success' : 'fail';
        } elseif (isset($callback['errmsg'])) {
            $status = ($callback['errmsg'] === 'DELIVRD') ? 'success' : 'fail';
        }

        return [
            'messageId' => $callback['sid'] ?? '',
            'phoneNumber' => $callback['mobile'] ?? $callback['phone'] ?? '',
            'status' => $status,
            'providerSerialNo' => $callback['sid'] ?? '',
            'providerErrorCode' => isset($callback['err']) ? (string) $callback['err'] : null,
            'providerErrorMessage' => $callback['errmsg'] ?? '',
            'content' => $callback['content'] ?? null,
            'rawData' => $data,
        ];
    }

    /**
     * 验证回调签名
     *
     * @param mixed $request
     * @return bool
     */
    public function verifyCallbackSignature($request): bool
    {
        // 腾讯云回调验证：通过请求头中的签名验证
        // 具体实现取决于腾讯云回调配置
        try {
            if (is_object($request) && method_exists($request, 'getHeaders')) {
                $headers = $request->getHeaders();
                // 检查是否来自腾讯云域名
                $host = $headers->get('host') ?? '';
                if (strpos($host, 'tencentcloudapi') !== false || strpos($host, 'qcloudsms') !== false) {
                    return true;
                }
            }

            // 尝试验证数据格式
            $data = $this->extractCallbackData($request);
            return isset($data['result']) || isset($data['sid']) || isset($data['errmsg']);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 校验配置完整性
     */
    public function validateConfig(): void
    {
        if (empty($this->secretId)) {
            throw new InvalidConfigException("腾讯云驱动缺少 secretId 配置");
        }
        if (empty($this->secretKey)) {
            throw new InvalidConfigException("腾讯云驱动缺少 secretKey 配置");
        }
        if (empty($this->appId)) {
            throw new InvalidConfigException("腾讯云驱动缺少 appId 配置");
        }
    }

    /**
     * 发送腾讯云 API 请求
     *
     * 使用 TC3-HMAC-SHA256 签名算法。
     *
     * @param string $action API 动作
     * @param array $params 请求参数
     * @return array 响应数据
     */
    private function requestApi(string $action, array $params): array
    {
        $timestamp = time();

        // 请求体：参与签名的字符串，发送时必须原样按字节发出（postRaw），
        // 不能交给 httpclient 的 JsonFormatter 重新编码，否则 body 字节与
        // hashedPayload 不一致，腾讯云返回 AuthFailure.SignatureFailure
        $payload = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $signed = $this->buildTc3Signature($action, $payload, $timestamp);

        // 发送请求（原始字符串 body，字节级等于参与签名的 $payload）
        $response = $this->postRaw("https://{$this->host}", $payload, $signed['headers']);
        $data = $this->parseJsonResponse($response);

        // 检查 API 错误
        if (isset($data['Response']['Error'])) {
            $error = $data['Response']['Error'];
            throw new SendException(
                "腾讯云 API 错误：{$error['Message']}",
                $this->name,
                $error['Code'],
                $error['Message'],
                $data['Response']['RequestId'] ?? null
            );
        }

        return $data['Response'] ?? $data;
    }

    /**
     * 构造 TC3-HMAC-SHA256 签名与请求头
     *
     * 自 requestApi() 抽出，便于离线对照腾讯云官方“签名方法 v3”测试向量验证；
     * 算法步骤与原实现完全一致。
     *
     * @param string $action API 动作（如 SendSms）
     * @param string $payload 请求体 JSON 字符串（参与签名的确切字节）
     * @param int $timestamp Unix 时间戳（秒）
     * @return array{canonicalRequest:string,stringToSign:string,credentialScope:string,signature:string,authorization:string,headers:array}
     */
    protected function buildTc3Signature(string $action, string $payload, int $timestamp): array
    {
        $date = gmdate('Y-m-d', $timestamp);
        $service = $this->service;

        // 步骤1：拼接规范请求串
        $httpRequestMethod = 'POST';
        $canonicalUri = '/';
        $canonicalQueryString = '';
        $canonicalHeaders = "content-type:application/json; charset=utf-8\nhost:{$this->host}\nx-tc-action:" . strtolower($action) . "\n";
        $signedHeaders = 'content-type;host;x-tc-action';
        $hashedPayload = hash('SHA256', $payload);
        $canonicalRequest = "{$httpRequestMethod}\n{$canonicalUri}\n{$canonicalQueryString}\n{$canonicalHeaders}\n{$signedHeaders}\n{$hashedPayload}";

        // 步骤2：拼接待签名字符串
        $algorithm = 'TC3-HMAC-SHA256';
        $credentialScope = "{$date}/{$service}/tc3_request";
        $hashedCanonicalRequest = hash('SHA256', $canonicalRequest);
        $stringToSign = "{$algorithm}\n{$timestamp}\n{$credentialScope}\n{$hashedCanonicalRequest}";

        // 步骤3：计算签名
        $signature = $this->tc3Sign($stringToSign, $this->tc3SigningKey($date, $service));

        // 步骤4：拼接 Authorization
        $authorization = "{$algorithm} Credential={$this->secretId}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        // 请求头：Content-Type 必须与 canonicalHeaders 中的 content-type 字节一致
        // （application/json; charset=utf-8，小写 utf-8，分号后一个空格）
        $headers = [
            'Authorization' => $authorization,
            'Content-Type' => 'application/json; charset=utf-8',
            'Host' => $this->host,
            'X-TC-Action' => $action,
            'X-TC-Version' => $this->version,
            'X-TC-Timestamp' => (string) $timestamp,
            'X-TC-Region' => $this->region,
        ];

        return compact('canonicalRequest', 'stringToSign', 'credentialScope', 'signature', 'authorization', 'headers');
    }

    /**
     * 派生 TC3 签名密钥（二进制）
     *
     * SecretDate = HMAC_SHA256("TC3"+SecretKey, Date)
     * SecretService = HMAC_SHA256(SecretDate, Service)
     * SecretSigning = HMAC_SHA256(SecretService, "tc3_request")
     *
     * @param string $date UTC 日期（Y-m-d）
     * @param string $service 产品名
     * @return string 二进制签名密钥
     */
    protected function tc3SigningKey(string $date, string $service): string
    {
        $secretDate = hash_hmac('SHA256', $date, 'TC3' . $this->secretKey, true);
        $secretService = hash_hmac('SHA256', $service, $secretDate, true);
        return hash_hmac('SHA256', 'tc3_request', $secretService, true);
    }

    /**
     * 用签名密钥对待签名串做 HMAC-SHA256（小写 hex）
     *
     * @param string $stringToSign 待签名字符串
     * @param string $signingKey 二进制签名密钥
     * @return string 签名（小写 hex）
     */
    protected function tc3Sign(string $stringToSign, string $signingKey): string
    {
        return hash_hmac('SHA256', $stringToSign, $signingKey);
    }

    /**
     * 格式化手机号（腾讯云国际号码需要加国家码）
     *
     * @param string $phone
     * @return string
     */
    private function formatPhone(string $phone): string
    {
        // 国内号码加 +86
        if (preg_match('/^1[3-9]\d{9}$/', $phone)) {
            return '+86' . $phone;
        }
        return $phone;
    }

    /**
     * 从消息中提取模板ID
     *
     * @param SmsMessage $message
     * @return string
     */
    private function extractTemplateId(SmsMessage $message): string
    {
        // params 中可能包含 templateId（由 TemplateManager 适配后传入）
        // 或者直接从 channel 配置的 scenes 中获取
        return $message->context['templateId'] ?? '';
    }


    /**
     * 提取回调数据
     *
     * @param mixed $request
     * @return array
     */
    private function extractCallbackData($request): array
    {
        if (is_object($request) && method_exists($request, 'getRawBody')) {
            $body = $request->getRawBody();
            return json_decode($body, true) ?: [];
        }

        if (is_string($request)) {
            return json_decode($request, true) ?: [];
        }

        if (is_array($request)) {
            return $request;
        }

        return [];
    }
}
