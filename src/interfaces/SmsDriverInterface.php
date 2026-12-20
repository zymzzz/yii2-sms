<?php

/**
 * 短信驱动接口
 *
 * 所有短信厂商驱动必须实现此接口，保证统一的调用契约。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms\interfaces;

use zhangzhangzui\yii2sms\SmsMessage;
use zhangzhangzui\yii2sms\SmsResult;

interface SmsDriverInterface
{
    /**
     * 获取驱动标识名称
     *
     * @return string 如 'tencent' / 'aliyun' / 'huawei' / 'baidu'
     */
    public function getName(): string;

    /**
     * 发送单条短信
     *
     * @param SmsMessage $message 短信消息对象
     * @return SmsResult 发送结果
     */
    public function send(SmsMessage $message): SmsResult;

    /**
     * 批量发送短信（同一内容发给多个手机号）
     *
     * @param SmsMessage[] $messages 短信消息数组
     * @return SmsResult[] 发送结果数组
     */
    public function batchSend(array $messages): array;

    /**
     * 查询短信送达状态
     *
     * @param string $messageId 我方消息ID或运营商返回的序列号
     * @param string $phoneNumber 手机号（部分厂商查询时需要）
     * @return array ['status' => 'success'|'fail'|'pending', 'providerCode' => '', 'providerMessage' => '']
     */
    public function queryStatus(string $messageId, string $phoneNumber): array;

    /**
     * 解析并验证回调请求
     *
     * @param mixed $request Yii2 Request 对象或原始回调数据
     * @return array 解析后的回调信息
     */
    public function parseCallback($request): array;

    /**
     * 验证回调签名
     *
     * @param mixed $request 回调请求
     * @return bool 签名是否合法
     */
    public function verifyCallbackSignature($request): bool;

    /**
     * 校验驱动配置是否完整
     *
     * @throws \zhangzhangzui\yii2sms\exceptions\SmsException 配置不完整时抛出
     */
    public function validateConfig(): void;
}
