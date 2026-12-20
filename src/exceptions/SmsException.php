<?php

/**
 * 短信组件基础异常类
 *
 * 所有短信相关的异常都继承自此基类，便于统一捕获和处理。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms\exceptions;

use yii\base\Exception;

class SmsException extends Exception
{
    /**
     * @var string 厂商渠道标识（如 tencent / aliyun / huawei / baidu）
     */
    public $channel;

    /**
     * @var array 附加上下文信息（手机号后四位、场景名等，不含敏感信息）
     */
    public $context = [];

    /**
     * @param string $message 异常消息
     * @param string|null $channel 厂商渠道
     * @param array $context 附加上下文
     * @param int $code 错误码
     * @param \Throwable|null $previous 上一个异常
     */
    public function __construct(string $message = '', ?string $channel = null, array $context = [], int $code = 0, ?\Throwable $previous = null)
    {
        $this->channel = $channel;
        $this->context = $context;
        parent::__construct($message, $code, $previous);
    }

    /**
     * 获取异常名称（用于日志）
     */
    public function getName(): string
    {
        return 'SmsException';
    }
}
