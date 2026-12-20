<?php

/**
 * 短信发送失败异常
 *
 * 当短信提交到运营商失败时抛出。包含运营商返回的错误码和错误信息。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms\exceptions;

class SendException extends SmsException
{
    /**
     * @var string 运营商返回的原始错误码
     */
    public $providerErrorCode;

    /**
     * @var string 运营商返回的原始错误消息
     */
    public $providerErrorMessage;

    /**
     * @var string 请求ID（运营商返回的唯一标识，用于排查）
     */
    public $requestId;

    /**
     * @param string $message 异常消息
     * @param string|null $channel 厂商渠道
     * @param string|null $providerErrorCode 运营商错误码
     * @param string|null $providerErrorMessage 运营商错误消息
     * @param string|null $requestId 请求ID
     * @param array $context 附加上下文
     * @param \Throwable|null $previous 上一个异常
     */
    public function __construct(
        string $message = '',
        ?string $channel = null,
        ?string $providerErrorCode = null,
        ?string $providerErrorMessage = null,
        ?string $requestId = null,
        array $context = [],
        ?\Throwable $previous = null
    ) {
        $this->providerErrorCode = $providerErrorCode;
        $this->providerErrorMessage = $providerErrorMessage;
        $this->requestId = $requestId;
        parent::__construct($message, $channel, $context, 0, $previous);
    }

    public function getName(): string
    {
        return 'SendException';
    }
}
