<?php

/**
 * 短信驱动未找到异常
 *
 * 当配置的厂商驱动类不存在或无法实例化时抛出。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms\exceptions;

class DriverNotFoundException extends SmsException
{
    public function getName(): string
    {
        return 'DriverNotFoundException';
    }
}
