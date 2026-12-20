<?php

/**
 * 短信回调值对象
 *
 * 封装运营商回调通知的解析结果：消息ID、送达状态、运营商错误码等。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms;

use yii\base\BaseObject;

class SmsCallback extends BaseObject
{
    /**
     * @var string 来源渠道（tencent / aliyun / huawei / baidu）
     */
    public $channel;

    /**
     * @var string 我方消息ID
     */
    public $messageId;

    /**
     * @var string 手机号（从回调中解析）
     */
    public $phoneNumber;

    /**
     * @var string 送达状态：success（送达成功）/ fail（送达失败）/ unknown（未知）
     */
    public $status;

    /**
     * @var string|null 运营商序列号（用于关联查询）
     */
    public $providerSerialNo;

    /**
     * @var string|null 运营商返回的错误码（送达失败时）
     */
    public $providerErrorCode;

    /**
     * @var string|null 运营商返回的错误消息（送达失败时）
     */
    public $providerErrorMessage;

    /**
     * @var string|null 短信内容（部分运营商回调会返回）
     */
    public $content;

    /**
     * @var int 回调接收时间戳
     */
    public $receiveTime;

    /**
     * @var array 原始回调数据（用于日志记录）
     */
    public $rawData = [];

    /**
     * 初始化时设置接收时间
     */
    public function init()
    {
        parent::init();

        if (empty($this->receiveTime)) {
            $this->receiveTime = time();
        }
    }

    /**
     * 是否送达成功
     */
    public function isDelivered(): bool
    {
        return $this->status === 'success';
    }

    /**
     * 是否送达失败
     */
    public function isFailed(): bool
    {
        return $this->status === 'fail';
    }

    /**
     * 转为数组（用于日志记录）
     */
    public function toArray(): array
    {
        return [
            'channel' => $this->channel,
            'messageId' => $this->messageId,
            'phoneNumber' => $this->phoneNumber,
            'status' => $this->status,
            'providerSerialNo' => $this->providerSerialNo,
            'providerErrorCode' => $this->providerErrorCode,
            'providerErrorMessage' => $this->providerErrorMessage,
            'receiveTime' => date('Y-m-d H:i:s', $this->receiveTime),
        ];
    }
}
