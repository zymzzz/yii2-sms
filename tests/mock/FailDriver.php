<?php

/**
 * 测试用必失败驱动（Mock）
 *
 * send() 始终抛出可重试的 SendException（SERVICE_UNAVAILABLE），
 * 用于验证故障转移逻辑。零网络调用。
 */

namespace zhangzhangzui\yii2sms\tests\mock;

use zhangzhangzui\yii2sms\AbstractSmsDriver;
use zhangzhangzui\yii2sms\SmsMessage;
use zhangzhangzui\yii2sms\SmsResult;
use zhangzhangzui\yii2sms\exceptions\SendException;

class FailDriver extends AbstractSmsDriver
{
    protected $name = 'mock_fail';

    public function send(SmsMessage $message): SmsResult
    {
        throw new SendException(
            'Mock: 模拟厂商服务不可用',
            $this->name,
            'SERVICE_UNAVAILABLE',
            'mock provider down'
        );
    }

    public function queryStatus(string $messageId, string $phoneNumber): array
    {
        return ['status' => 'unknown'];
    }

    public function parseCallback($request): array
    {
        return ['messageId' => '', 'phoneNumber' => '', 'status' => 'unknown', 'rawData' => []];
    }

    public function verifyCallbackSignature($request): bool
    {
        return false;
    }

    public function validateConfig(): void
    {
        // Mock 驱动无需校验
    }
}
