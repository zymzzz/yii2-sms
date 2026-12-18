<?php
/**
 * 短信发送结果值对象
 *
 * 封装一次短信发送的完整结果信息。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms;

use yii\base\BaseObject;

class SmsResult extends BaseObject
{
    /**
     * @var bool 是否发送成功（提交到运营商成功）
     */
    public $success = false;

    /**
     * @var string 实际使用的厂商渠道
     */
    public $channel;

    /**
     * @var string 手机号
     */
    public $phoneNumber;

    /**
     * @var string 我方消息ID
     */
    public $messageId;

    /**
     * @var string|null 运营商返回的序列号（用于后续查询送达状态）
     */
    public $providerSerialNo;

    /**
     * @var string|null 运营商返回的请求ID
     */
    public $requestId;

    /**
     * @var string|null 完整短信内容（签名 + 模板渲染后的文本）
     */
    public $fullContent;

    /**
     * @var string|null 短信签名
     */
    public $sign;

    /**
     * @var string|null 业务场景
     */
    public $scene;

    /**
     * @var array 模板参数
     */
    public $params = [];

    /**
     * @var string|null 失败时的错误消息
     */
    public $errorMessage;

    /**
     * @var string|null 运营商返回的错误码
     */
    public $providerErrorCode;

    /**
     * @var string|null 运营商返回的错误消息
     */
    public $providerErrorMessage;

    /**
     * @var float 请求耗时（秒）
     */
    public $duration = 0.0;

    /**
     * @var array 故障转移记录（记录尝试过的渠道和失败原因）
     */
    public $failoverLog = [];

    /**
     * 是否发送成功
     */
    public function isSuccess(): bool
    {
        return $this->success;
    }

    /**
     * 记录一次故障转移
     *
     * @param string $channel 渠道
     * @param string $reason 失败原因
     * @param string|null $errorCode 运营商错误码
     */
    public function addFailoverRecord(string $channel, string $reason, ?string $errorCode = null): void
    {
        $this->failoverLog[] = [
            'channel' => $channel,
            'reason' => $reason,
            'errorCode' => $errorCode,
            'time' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * 转为数组（用于日志记录）
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'channel' => $this->channel,
            'phoneNumber' => $this->phoneNumber,
            'messageId' => $this->messageId,
            'providerSerialNo' => $this->providerSerialNo,
            'sign' => $this->sign,
            'scene' => $this->scene,
            'fullContent' => $this->fullContent,
            'errorMessage' => $this->errorMessage,
            'providerErrorCode' => $this->providerErrorCode,
            'duration' => round($this->duration, 3),
            'failoverLog' => $this->failoverLog,
        ];
    }
}
