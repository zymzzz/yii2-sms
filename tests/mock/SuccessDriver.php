<?php

/**
 * 测试用成功驱动（Mock）
 *
 * 所有发送请求都返回成功，用于单元测试和集成测试。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms\tests\mock;

use zhangzhangzui\yii2sms\AbstractSmsDriver;
use zhangzhangzui\yii2sms\SmsMessage;
use zhangzhangzui\yii2sms\SmsResult;

class SuccessDriver extends AbstractSmsDriver
{
    /**
     * @var array 最近一次 send() 收到的 message->context（供测试断言 templateId 传递）
     */
    public static $lastContext = [];

    /**
     * @var string 驱动名称
     */
    protected $name = 'mock_success';

    /**
     * 发送单条短信（始终成功）
     *
     * @param SmsMessage $message
     * @return SmsResult
     */
    public function send(SmsMessage $message): SmsResult
    {
        $startTime = microtime(true);
        self::$lastContext = $message->context;

        return new SmsResult([
            'success' => true,
            'channel' => $this->name,
            'phoneNumber' => $message->phoneNumber,
            'messageId' => $message->messageId,
            'providerSerialNo' => 'MOCK_' . time() . '_' . bin2hex(random_bytes(4)),
            'requestId' => 'REQ_' . time(),
            'sign' => $message->sign ?: '测试签名',
            'scene' => $message->scene,
            'params' => $message->params,
            'fullContent' => $this->buildFullContent((string) ($message->sign ?: '测试签名'), $message),
            'duration' => microtime(true) - $startTime,
        ]);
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
        return [
            'status' => 'success',
            'providerCode' => '0',
            'providerMessage' => 'Mock: 送达成功',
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
        return [
            'messageId' => 'mock_msg_id',
            'phoneNumber' => '13800000000',
            'status' => 'success',
            'providerSerialNo' => 'MOCK_SERIAL',
            'providerErrorCode' => null,
            'providerErrorMessage' => null,
            'rawData' => [],
        ];
    }

    /**
     * 验证回调签名（始终通过）
     *
     * @param mixed $request
     * @return bool
     */
    public function verifyCallbackSignature($request): bool
    {
        return true;
    }

    /**
     * 校验配置（无需校验）
     */
    public function validateConfig(): void
    {
        // Mock 驱动无需校验
    }
}
