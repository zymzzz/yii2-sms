<?php
/**
 * 阿里云短信驱动
 *
 * 对接阿里云短信服务 API（dysmsapi.aliyuncs.com），零第三方 SDK。
 * 使用阿里云 AccessKey 签名算法（HMAC-SHA1）自行构造请求。
 *
 * API 文档：https://help.aliyun.com/zh/sms/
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

class AliyunSmsDriver extends AbstractSmsDriver
{
    /**
     * @var string 阿里云 AccessKey ID
     */
    public $accessKeyId;

    /**
     * @var string 阿里云 AccessKey Secret
     */
    public $accessKeySecret;

    /**
     * @var string 短信签名
     */
    public $sign;

    /**
     * @var string API 域名
     */
    public $host = 'dysmsapi.aliyuncs.com';

    /**
     * @var string API 版本
     */
    public $version = '2017-05-25';

    /**
     * @var string 驱动名称
     */
    protected $name = 'aliyun';

    /**
     * 发送单条短信
     *
     * @param SmsMessage $message
     * @return SmsResult
     */
    public function send(SmsMessage $message): SmsResult
    {
        $startTime = microtime(true);

        // 构造请求参数
        $params = [
            'PhoneNumbers' => $message->phoneNumber,
            'SignName' => $message->sign ?: $this->sign,
            'TemplateCode' => $this->extractTemplateCode($message),
        ];

        // 模板参数（阿里云要求 JSON 格式的关联数组）
        if (!empty($message->params)) {
            $params['TemplateParam'] = json_encode($message->params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        try {
            $data = $this->requestApi('SendSms', $params);

            $success = ($data['Code'] === 'OK');
            $duration = microtime(true) - $startTime;

            $result = new SmsResult([
                'success' => $success,
                'channel' => $this->name,
                'phoneNumber' => $message->phoneNumber,
                'messageId' => $message->messageId,
                'providerSerialNo' => $data['BizId'] ?? null,
                'requestId' => $data['RequestId'] ?? null,
                'sign' => $params['SignName'],
                'scene' => $message->scene,
                'params' => $message->params,
                'fullContent' => $this->buildFullContent($params['SignName'], $message),
                'duration' => $duration,
            ]);

            if (!$success) {
                $result->errorMessage = $data['Message'] ?? '未知错误';
                $result->providerErrorCode = $data['Code'] ?? null;
                $result->providerErrorMessage = $data['Message'] ?? null;
            }

            $this->log($success ? '发送成功' : '发送失败', [
                'phone' => $message->phoneNumber,
                'code' => $data['Code'] ?? '',
            ]);

            return $result;

        } catch (SendException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new SendException(
                "阿里云短信发送异常：{$e->getMessage()}",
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
        // 阿里云查询需要 BizId（运营商序列号）
        $params = [
            'PhoneNumber' => $phoneNumber,
            'BizId' => $messageId,
        ];

        // 查询当天（SendDate 格式：yyyyMMdd）
        $params['SendDate'] = date('Ymd');
        $params['PageSize'] = 1;
        $params['CurrentPage'] = 1;

        $data = $this->requestApi('QuerySendDetails', $params);

        if (!isset($data['SmsSendDetailDTOs']['SmsSendDetailDTO'][0])) {
            return ['status' => 'unknown', 'providerCode' => '', 'providerMessage' => '无查询结果'];
        }

        $detail = $data['SmsSendDetailDTOs']['SmsSendDetailDTO'][0];

        // 阿里云状态码：1=等待回执, 2=发送失败, 3=发送成功
        $statusMap = [
            1 => 'pending',
            2 => 'fail',
            3 => 'success',
        ];

        $deliveryStatus = $statusMap[$detail['SendStatus'] ?? 0] ?? 'unknown';

        return [
            'status' => $deliveryStatus,
            'providerCode' => $detail['ErrCode'] ?? '',
            'providerMessage' => $detail['ErrCode'] ?? '',
            'receiveTime' => $detail['ReceiveDate'] ?? '',
            'content' => $detail['Content'] ?? '',
        ];
    }

    /**
     * 解析回调请求
     *
     * 阿里云回调通过 MNS 消息队列推送，也可以配置 HTTP 回调。
     *
     * @param mixed $request
     * @return array
     */
    public function parseCallback($request): array
    {
        $data = $this->extractCallbackData($request);

        // 阿里云回调格式（HTTP 方式）：
        // {"phone_number": "138xxxx", "send_time": "2026-12-18", "report_time": "2026-12-18", "success": true, "err_code": "DELIVERED", "err_msg": "用户接收成功", "sms_size": 1, "biz_id": "xxx", "out_id": ""}
        $success = $data['success'] ?? false;
        if (is_string($success)) {
            $success = ($success === 'true' || $success === '1');
        }

        return [
            'messageId' => $data['biz_id'] ?? '',
            'phoneNumber' => $data['phone_number'] ?? '',
            'status' => $success ? 'success' : 'fail',
            'providerSerialNo' => $data['biz_id'] ?? '',
            'providerErrorCode' => $data['err_code'] ?? null,
            'providerErrorMessage' => $data['err_msg'] ?? '',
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
            // 尝试验证数据格式
            $data = $this->extractCallbackData($request);

            // 检查是否有阿里云回调的特征字段
            return isset($data['biz_id']) && isset($data['phone_number']);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 校验配置完整性
     */
    public function validateConfig(): void
    {
        if (empty($this->accessKeyId)) {
            throw new InvalidConfigException("阿里云驱动缺少 accessKeyId 配置");
        }
        if (empty($this->accessKeySecret)) {
            throw new InvalidConfigException("阿里云驱动缺少 accessKeySecret 配置");
        }
    }

    /**
     * 发送阿里云 API 请求
     *
     * 使用阿里云 RPC 风格签名（HMAC-SHA1）。
     *
     * @param string $action API 动作
     * @param array $bizParams 业务参数
     * @return array 响应数据
     */
    private function requestApi(string $action, array $bizParams): array
    {
        // 公共请求参数
        $params = [
            'Action' => $action,
            'Version' => $this->version,
            'Format' => 'JSON',
            'AccessKeyId' => $this->accessKeyId,
            'SignatureMethod' => 'HMAC-SHA1',
            'Timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'SignatureVersion' => '1.0',
            'SignatureNonce' => $this->generateNonce(),
        ];

        // 合并业务参数
        $params = array_merge($params, $bizParams);

        // 步骤1：构造规范化查询字符串
        ksort($params);
        $canonicalized = [];
        foreach ($params as $key => $value) {
            $canonicalized[] = $this->percentEncode($key) . '=' . $this->percentEncode((string) $value);
        }
        $queryString = implode('&', $canonicalized);

        // 步骤2：构造待签名字符串
        $stringToSign = 'GET&' . $this->percentEncode('/') . '&' . $this->percentEncode($queryString);

        // 步骤3：计算签名
        $signature = base64_encode(hash_hmac('sha1', $stringToSign, $this->accessKeySecret . '&', true));

        // 步骤4：拼接完整 URL
        $params['Signature'] = $signature;
        $url = 'https://' . $this->host . '/?' . http_build_query($params);

        // 发送 GET 请求
        $response = $this->get($url);
        $data = $this->parseJsonResponse($response);

        // 检查 API 错误
        if (isset($data['Code']) && $data['Code'] !== 'OK') {
            // 区分可重试和不可重试的错误
            $retryableCodes = ['isv.BUSINESS_LIMIT_CONTROL', 'isv.SMS_FREQUENCY_OVER_LIMIT', 'Throttling'];
            $isRetryable = in_array($data['Code'], $retryableCodes);

            throw new SendException(
                "阿里云 API 错误：{$data['Message']}",
                $this->name,
                $data['Code'],
                $data['Message'],
                $data['RequestId'] ?? null
            );
        }

        return $data;
    }

    /**
     * 生成随机数（SignatureNonce）
     *
     * @return string
     */
    private function generateNonce(): string
    {
        return md5(uniqid(mt_rand(), true));
    }

    /**
     * 阿里云要求的 URL 编码
     *
     * @param string $str
     * @return string
     */
    private function percentEncode(string $str): string
    {
        $encoded = rawurlencode($str);
        $encoded = str_replace(['+', '*', '%7E'], ['%20', '%2A', '~'], $encoded);
        return $encoded;
    }

    /**
     * 从消息中提取模板编码
     *
     * @param SmsMessage $message
     * @return string
     */
    private function extractTemplateCode(SmsMessage $message): string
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
