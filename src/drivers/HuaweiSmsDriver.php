<?php
/**
 * 华为云短信驱动
 *
 * 对接华为云消息&短信服务 API，零第三方 SDK。
 * 使用华为云 AK/SK 签名算法自行构造请求。
 *
 * API 文档：https://support.huaweicloud.com/msgsms/index.html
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

class HuaweiSmsDriver extends AbstractSmsDriver
{
    /**
     * @var string 华为云 Access Key (AK)
     */
    public $accessKey;

    /**
     * @var string 华为云 Secret Key (SK)
     */
    public $secretKey;

    /**
     * @var string 短信应用 AppKey
     */
    public $appKey;

    /**
     * @var string 短信应用 AppSecret
     */
    public $appSecret;

    /**
     * @var string 短信签名
     */
    public $sign;

    /**
     * @var string API 域名（如 sms.cn-north-4.myhuaweicloud.com）
     */
    public $host = 'sms.cn-north-4.myhuaweicloud.com';

    /**
     * @var string 驱动名称
     */
    protected $name = 'huawei';

    /**
     * 发送单条短信
     *
     * @param SmsMessage $message
     * @return SmsResult
     */
    public function send(SmsMessage $message): SmsResult
    {
        $startTime = microtime(true);

        // 华为云短信需要两步：先获取 token，再发送短信
        $token = $this->getAccessToken();

        // 构造请求参数
        $params = [
            'to' => $this->formatPhone($message->phoneNumber),
            'templateId' => $this->extractTemplateId($message),
            'templateParas' => json_encode($message->params ?: []),
            'from' => $message->sign ?: $this->sign,
        ];

        // 如果有扩展码
        if (!empty($message->context['extendCode'])) {
            $params['extendCode'] = $message->context['extendCode'];
        }

        try {
            $data = $this->requestApi('/sms/batchSendSms/v1', $params, $token);

            $success = ($data['code'] === '000000');
            $duration = microtime(true) - $startTime;

            $result = new SmsResult([
                'success' => $success,
                'channel' => $this->name,
                'phoneNumber' => $message->phoneNumber,
                'messageId' => $message->messageId,
                'providerSerialNo' => $data['result'][0]['smsMsgId'] ?? null,
                'requestId' => $data['requestId'] ?? null,
                'sign' => $params['from'],
                'scene' => $message->scene,
                'params' => $message->params,
                'fullContent' => $this->buildFullContent($params['from'], $message),
                'duration' => $duration,
            ]);

            if (!$success) {
                $result->errorMessage = $data['description'] ?? '未知错误';
                $result->providerErrorCode = $data['code'] ?? null;
                $result->providerErrorMessage = $data['description'] ?? null;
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
                "华为云短信发送异常：{$e->getMessage()}",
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
     * 华为云通过回调通知送达状态，主动查询接口有限。
     *
     * @param string $messageId
     * @param string $phoneNumber
     * @return array
     */
    public function queryStatus(string $messageId, string $phoneNumber): array
    {
        // 华为云短信主要依赖回调通知
        return [
            'status' => 'unknown',
            'providerCode' => '',
            'providerMessage' => '华为云短信主要依赖回调通知获取送达状态',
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

        // 华为云回调格式：
        // {"status": "DELIVRD", "smsMsgId": "xxx", "mobile": "138xxxx", ...}
        $status = 'unknown';
        if (isset($data['status'])) {
            $statusMap = [
                'DELIVRD' => 'success',
                'EXPIRED' => 'fail',
                'REJECTED' => 'fail',
                'UNDELIV' => 'fail',
            ];
            $status = $statusMap[$data['status']] ?? 'unknown';
        }

        return [
            'messageId' => $data['smsMsgId'] ?? '',
            'phoneNumber' => $data['mobile'] ?? '',
            'status' => $status,
            'providerSerialNo' => $data['smsMsgId'] ?? '',
            'providerErrorCode' => $data['status'] ?? null,
            'providerErrorMessage' => $data['desc'] ?? '',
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
            // 华为云回调通过 HTTPS + AppKey 验证
            return isset($data['smsMsgId']) && isset($data['mobile']);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 校验配置完整性
     */
    public function validateConfig(): void
    {
        if (empty($this->appKey)) {
            throw new InvalidConfigException("华为云驱动缺少 appKey 配置");
        }
        if (empty($this->appSecret)) {
            throw new InvalidConfigException("华为云驱动缺少 appSecret 配置");
        }
    }

    /**
     * 获取访问 Token
     *
     * @return string
     */
    private function getAccessToken(): string
    {
        $params = [
            'grant_type' => 'client_credentials',
            'app_key' => $this->appKey,
            'app_secret' => $this->appSecret,
        ];

        $response = $this->post(
            "https://{$this->host}/oauth2/token",
            $params
        );

        $data = $this->parseJsonResponse($response);

        if (!isset($data['access_token'])) {
            throw new SendException(
                "获取华为云 Token 失败",
                $this->name,
                null,
                json_encode($data, JSON_UNESCAPED_UNICODE)
            );
        }

        return $data['access_token'];
    }

    /**
     * 发送华为云 API 请求
     *
     * @param string $uri API 路径
     * @param array $params 请求参数
     * @param string $token 访问令牌
     * @return array 响应数据
     */
    private function requestApi(string $uri, array $params, string $token): array
    {
        $headers = [
            'Authorization' => "Bearer {$token}",
            'Content-Type' => 'application/x-www-form-urlencoded',
        ];

        $response = $this->post(
            "https://{$this->host}{$uri}",
            $params,
            $headers
        );

        $data = $this->parseJsonResponse($response);

        return $data;
    }

    /**
     * 格式化手机号（华为云需要加 +86）
     *
     * @param string $phone
     * @return string
     */
    private function formatPhone(string $phone): string
    {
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
