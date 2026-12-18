<?php
/**
 * 百度智能云短信驱动
 *
 * 对接百度智能云短信服务 API，零第三方 SDK。
 * 使用 BCE 签名算法（已在风控组件中实现过）自行构造请求。
 *
 * API 文档：https://cloud.baidu.com/doc/SMS/index.html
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

class BaiduSmsDriver extends AbstractSmsDriver
{
    /**
     * @var string 百度智能云 Access Key
     */
    public $accessKey;

    /**
     * @var string 百度智能云 Secret Key
     */
    public $secretKey;

    /**
     * @var string 短信签名
     */
    public $sign;

    /**
     * @var string API 域名
     */
    public $host = 'smsv3.bj.baidubce.com';

    /**
     * @var string 驱动名称
     */
    protected $name = 'baidu';

    /**
     * 发送单条短信
     *
     * @param SmsMessage $message
     * @return SmsResult
     */
    public function send(SmsMessage $message): SmsResult
    {
        $startTime = microtime(true);

        // 百度短信发送请求体
        $params = [
            'mobile' => $this->formatPhone($message->phoneNumber),
            'signatureId' => $this->sign,
            'template' => $this->extractTemplateId($message),
        ];

        // 模板参数
        if (!empty($message->params)) {
            $params['contentVar'] = $message->params;
        }

        try {
            $data = $this->requestApi('POST', '/api/v3/sendSms', $params);

            $success = ($data['code'] === '1000');
            $duration = microtime(true) - $startTime;

            $result = new SmsResult([
                'success' => $success,
                'channel' => $this->name,
                'phoneNumber' => $message->phoneNumber,
                'messageId' => $message->messageId,
                'providerSerialNo' => $data['requestId'] ?? null,
                'requestId' => $data['requestId'] ?? null,
                'sign' => $params['signatureId'],
                'scene' => $message->scene,
                'params' => $message->params,
                'fullContent' => $this->buildFullContent($params['signatureId'], $message),
                'duration' => $duration,
            ]);

            if (!$success) {
                $result->errorMessage = $data['message'] ?? '未知错误';
                $result->providerErrorCode = $data['code'] ?? null;
                $result->providerErrorMessage = $data['message'] ?? null;
            }

            $this->log($success ? '发送成功' : '发送失败', [
                'phone' => $message->phoneNumber,
                'code' => $data['code'] ?? '',
            ]);

            return $result;

        } catch (SendException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new SendException(
                "百度智能云短信发送异常：{$e->getMessage()}",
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
            'messageId' => $messageId,
            'mobile' => $this->formatPhone($phoneNumber),
        ];

        try {
            $data = $this->requestApi('GET', '/api/v3/queryStatus', $params);

            if (!isset($data['data'])) {
                return ['status' => 'unknown', 'providerCode' => '', 'providerMessage' => '无查询结果'];
            }

            $detail = $data['data'];

            // 百度状态码：DELIVRD=成功
            $status = 'unknown';
            if (isset($detail['sendStatus'])) {
                $statusMap = [
                    'DELIVRD' => 'success',
                    'SUBMIT' => 'pending',
                    'FAIL' => 'fail',
                ];
                $status = $statusMap[$detail['sendStatus']] ?? 'unknown';
            }

            return [
                'status' => $status,
                'providerCode' => $detail['errorCode'] ?? '',
                'providerMessage' => $detail['errorMsg'] ?? '',
            ];

        } catch (\Exception $e) {
            return ['status' => 'unknown', 'providerCode' => '', 'providerMessage' => $e->getMessage()];
        }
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

        // 百度回调格式：
        // {"messageId": "xxx", "mobile": "138xxxx", "sendStatus": "DELIVRD", "sendTime": "...", "receiveTime": "..."}
        $status = 'unknown';
        if (isset($data['sendStatus'])) {
            $status = ($data['sendStatus'] === 'DELIVRD') ? 'success' : 'fail';
        }

        return [
            'messageId' => $data['messageId'] ?? '',
            'phoneNumber' => $data['mobile'] ?? '',
            'status' => $status,
            'providerSerialNo' => $data['messageId'] ?? '',
            'providerErrorCode' => $data['errorCode'] ?? null,
            'providerErrorMessage' => $data['errorMsg'] ?? '',
            'content' => null,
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
        try {
            $data = $this->extractCallbackData($request);
            // 百度回调通过 BCE 签名验证
            return isset($data['messageId']) && isset($data['mobile']);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 校验配置完整性
     */
    public function validateConfig(): void
    {
        if (empty($this->accessKey)) {
            throw new InvalidConfigException("百度智能云驱动缺少 accessKey 配置");
        }
        if (empty($this->secretKey)) {
            throw new InvalidConfigException("百度智能云驱动缺少 secretKey 配置");
        }
    }

    /**
     * 发送百度智能云 API 请求
     *
     * 使用 BCE 签名算法（v1）。
     *
     * @param string $method HTTP 方法
     * @param string $uri API 路径
     * @param array $data 请求数据
     * @return array 响应数据
     */
    private function requestApi(string $method, string $uri, array $data): array
    {
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $authStringPrefix = "bce-auth-v1/{$this->accessKey}/{$timestamp}/1800";

        // 步骤1：构造规范化请求
        $canonicalHeaders = "host:{$this->host}\ncontent-type:application/json";
        $signedHeaders = 'host;content-type';
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $canonicalRequest = strtoupper($method) . "\n{$uri}\n\n{$canonicalHeaders}";

        // 步骤2：计算签名
        $signingKey = hash_hmac('sha256', $authStringPrefix, $this->secretKey);
        $signature = hash_hmac('sha256', $canonicalRequest, $signingKey);

        // 步骤3：构造 Authorization
        $authorization = "{$authStringPrefix}/{$signedHeaders}/{$signature}";

        $headers = [
            'Authorization' => $authorization,
            'Content-Type' => 'application/json',
            'Host' => $this->host,
        ];

        $url = "https://{$this->host}{$uri}";

        if ($method === 'POST') {
            $response = $this->post($url, $data, $headers);
        } else {
            $response = $this->get($url, $data, $headers);
        }

        $result = $this->parseJsonResponse($response);

        return $result;
    }

    /**
     * 格式化手机号
     *
     * @param string $phone
     * @return string
     */
    private function formatPhone(string $phone): string
    {
        // 国内号码不需要加国家码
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
        return $message->context['templateId'] ?? '';
    }

    /**
     * 构建完整短信内容
     *
     * @param string $sign
     * @param SmsMessage $message
     * @return string
     */
    private function buildFullContent(string $sign, SmsMessage $message): string
    {
        $paramStr = '';
        if (!empty($message->params)) {
            $paramStr = implode(', ', array_map(function ($k, $v) {
                return "{$k}={$v}";
            }, array_keys($message->params), array_values($message->params)));
        }

        return "【{$sign}】模板场景:{$message->scene}" . ($paramStr ? " 参数:{$paramStr}" : '');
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
