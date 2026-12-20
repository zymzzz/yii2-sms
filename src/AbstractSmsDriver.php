<?php

/**
 * 短信驱动抽象基类
 *
 * 封装所有厂商驱动的公共逻辑：HTTP 请求、日志记录、错误处理。
 * 各厂商驱动只需实现签名构造和响应解析。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms;

use yii\base\Component;
use yii\httpclient\Client;
use yii\httpclient\Request;
use yii\httpclient\Response;
use zhangzhangzui\yii2sms\exceptions\SendException;
use zhangzhangzui\yii2sms\exceptions\SmsException;
use zhangzhangzui\yii2sms\interfaces\SmsDriverInterface;

abstract class AbstractSmsDriver extends Component implements SmsDriverInterface
{
    /**
     * @var string 厂商渠道标识（子类必须设置）
     */
    protected $name;

    /**
     * @var int HTTP 请求超时时间（秒）
     */
    public $timeout = 10;

    /**
     * @var int HTTP 连接超时时间（秒）
     */
    public $connectTimeout = 5;

    /**
     * @var \yii\httpclient\Client HTTP 客户端实例
     */
    private $_httpClient;

    /**
     * 获取驱动名称
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * 获取 HTTP 客户端
     *
     * 懒加载，首次调用时创建。子类可覆盖此方法自定义配置。
     *
     * @return Client
     */
    protected function getHttpClient(): Client
    {
        if ($this->_httpClient === null) {
            $this->_httpClient = new Client([
                'requestConfig' => [
                    'format' => Client::FORMAT_JSON,
                    'options' => [
                        'timeout' => $this->timeout,
                        'connectTimeout' => $this->connectTimeout,
                    ],
                ],
            ]);
        }

        return $this->_httpClient;
    }

    /**
     * 发送 HTTP POST 请求
     *
     * @param string $url 请求地址
     * @param array $data 请求体数据
     * @param array $headers 请求头
     * @return Response
     * @throws SendException 网络错误或请求失败
     */
    protected function post(string $url, array $data = [], array $headers = []): Response
    {
        try {
            $request = $this->getHttpClient()
                ->post($url, $data)
                ->addHeaders($headers);

            $response = $request->send();

            if (!$response->isOk) {
                throw new SendException(
                    "HTTP 请求失败，状态码：{$response->statusCode}",
                    $this->name,
                    (string) $response->statusCode,
                    $response->content
                );
            }

            return $response;
        } catch (SendException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new SendException(
                "网络请求异常：{$e->getMessage()}",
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
     * 发送 HTTP POST 请求（原始字符串 body）
     *
     * 与 post() 不同：本方法直接把 $rawBody 作为请求内容发送，不经过 httpclient
     * 的 formatter（formatter 会用 Json::encode 对数组重新编码，导致实际发送字节与
     * 调用方持有的字符串不一致）。用于腾讯云 TC3 等“请求体必须参与签名、签名后
     * 须原样发送”的场景，确保发送字节与签名时的 payload 完全一致。
     *
     * @param string $url 请求地址
     * @param string $rawBody 原始请求体（按字节原样发送）
     * @param array $headers 请求头
     * @return Response
     * @throws SendException 网络错误或请求失败
     */
    protected function postRaw(string $url, string $rawBody, array $headers = []): Response
    {
        try {
            $request = $this->getHttpClient()
                ->createRequest()
                ->setMethod('POST')
                ->setUrl($url)
                // content 已是字符串：Request::prepare() 检测到 content!==null 即跳过 formatter，
                // 因此不会重新编码，也不会改写我们显式设置的 Content-Type。
                ->setContent($rawBody)
                ->addHeaders($headers);

            $response = $request->send();

            if (!$response->isOk) {
                throw new SendException(
                    "HTTP 请求失败，状态码：{$response->statusCode}" . $this->formatErrorDetail($response->content),
                    $this->name,
                    (string) $response->statusCode,
                    $response->content
                );
            }

            return $response;
        } catch (SendException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new SendException(
                "网络请求异常：{$e->getMessage()}",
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
     * 发送 HTTP GET 请求
     *
     * @param string $url 请求地址
     * @param array $params 查询参数
     * @param array $headers 请求头
     * @return Response
     * @throws SendException
     */
    protected function get(string $url, array $params = [], array $headers = []): Response
    {
        try {
            $request = $this->getHttpClient()
                ->createRequest()
                ->setMethod('GET')
                ->setUrl($url)
                ->setData($params)
                ->addHeaders($headers);

            $response = $request->send();

            if (!$response->isOk) {
                throw new SendException(
                    "HTTP 请求失败，状态码：{$response->statusCode}" . $this->formatErrorDetail($response->content),
                    $this->name,
                    (string) $response->statusCode,
                    $response->content
                );
            }

            return $response;
        } catch (SendException $e) {
            throw $e;
        } catch (\Exception $e) {
            throw new SendException(
                "网络请求异常：{$e->getMessage()}",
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
     * 记录发送日志
     *
     * 上下文中的 phone 字段自动脱敏（手机号是个人敏感信息，
     * 不应明文进入应用日志；关联排查用 messageId 即可）。
     *
     * @param string $message 日志消息
     * @param array $context 上下文信息
     * @param string $level 日志级别（info/error/warning）
     */
    protected function log(string $message, array $context = [], string $level = 'info'): void
    {
        $logMessage = "[{$this->name}] {$message}";

        if (isset($context['phone']) && is_string($context['phone']) && $context['phone'] !== '') {
            $context['phone'] = Sms::maskPhoneNumber($context['phone']);
        }

        if (!empty($context)) {
            $logMessage .= ' | ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        switch ($level) {
            case 'error':
                \Yii::error($logMessage, 'yii2-sms');
                break;
            case 'warning':
                \Yii::warning($logMessage, 'yii2-sms');
                break;
            default:
                \Yii::info($logMessage, 'yii2-sms');
                break;
        }
    }

    /**
     * 批量发送短信（默认实现：循环调用单发）
     *
     * 各厂商如果有原生批量接口可以覆盖此方法。
     *
     * @param SmsMessage[] $messages
     * @return SmsResult[]
     */
    public function batchSend(array $messages): array
    {
        $results = [];

        foreach ($messages as $message) {
            try {
                $results[] = $this->send($message);
            } catch (SmsException $e) {
                // 单条失败记录错误但继续发送其余
                $this->log("批量发送中单条失败：{$e->getMessage()}", [
                    'phone' => $message->phoneNumber,
                ], 'error');

                $results[] = new SmsResult([
                    'success' => false,
                    'channel' => $this->name,
                    'phoneNumber' => $message->phoneNumber,
                    'messageId' => $message->messageId,
                    'errorMessage' => $e->getMessage(),
                    'providerErrorCode' => $e instanceof SendException ? $e->providerErrorCode : null,
                    'providerErrorMessage' => $e instanceof SendException ? $e->providerErrorMessage : null,
                ]);
            }
        }

        return $results;
    }



    /**
     * 解析 JSON 响应
     *
     * @param Response $response HTTP 响应
     * @return array
     * @throws SmsException 解析失败
     */
    protected function parseJsonResponse(Response $response): array
    {
        $content = $response->content;

        if (empty($content)) {
            throw new SmsException("响应内容为空", $this->name);
        }

        $data = json_decode($content, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new SmsException(
                "响应 JSON 解析失败：" . json_last_error_msg(),
                $this->name,
                ['rawContent' => mb_substr($content, 0, 500)]
            );
        }

        return $data;
    }

    /**
     * 从错误响应体中提取厂商错误详情（附加到异常消息）。
     *
     * 修复可观测性问题：阿里云等厂商的业务错误（如 isv.SMS_TEMPLATE_ILLEGAL）
     * 通过 HTTP 400 + JSON body 返回，旧实现只显示「状态码：400」，
     * 真实原因被吞。优先解析 JSON 的 Code/Message 字段，否则截取原始响应。
     *
     * @param string|null $body 响应体
     * @return string 以「，」开头的详情片段，无内容时返回空串
     */
    protected function formatErrorDetail($body): string
    {
        if (!is_string($body) || trim($body) === '') {
            return '';
        }

        $data = json_decode($body, true);
        if (is_array($data)) {
            $code = $data['Code'] ?? $data['code'] ?? '';
            $msg = $data['Message'] ?? $data['message'] ?? '';
            if ($code !== '' || $msg !== '') {
                return "，厂商错误：[{$code}] {$msg}";
            }
        }

        return '，响应：' . mb_substr(strip_tags($body), 0, 200);
    }

    /**
     * 构建完整短信内容（签名 + 文案）。
     *
     * 场景/渠道配置了 content 模板时，Sms::sendWithFailover() 已将渲染结果
     * 写入 $message->context['fullContent']（用户真实收到的文案，含【签名】前缀），
     * 此处优先使用；未配置 content 时回退到调试拼接格式（场景+参数）。
     *
     * 四个厂商驱动共用本实现（原各自 private 副本已删除，消除重复）。
     *
     * @param string $sign 已解析的短信签名
     * @param SmsMessage $message 消息对象
     * @return string 完整短信内容
     */
    protected function buildFullContent(string $sign, SmsMessage $message): string
    {
        $rendered = $message->context['fullContent'] ?? '';
        if (is_string($rendered) && $rendered !== '') {
            return $rendered;
        }

        $paramStr = '';
        if (!empty($message->params)) {
            $paramStr = implode(', ', array_map(function ($k, $v) {
                return "{$k}={$v}";
            }, array_keys($message->params), array_values($message->params)));
        }

        return "【{$sign}】模板场景:{$message->scene}" . ($paramStr ? " 参数:{$paramStr}" : '');
    }

    /**
     * 生成唯一消息ID
     *
     * 格式：{渠道}_{时间戳}_{随机串}
     *
     * @return string
     */
    protected function generateMessageId(): string
    {
        return $this->name . '_' . time() . '_' . bin2hex(random_bytes(4));
    }

    /**
     * 校验配置完整性（子类可覆盖增加额外校验）
     *
     * @throws SmsException
     */
    public function validateConfig(): void
    {
        // 基类默认无校验，子类按需实现
    }
}
