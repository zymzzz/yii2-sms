<?php

/**
 * 回调签名验证失败异常
 *
 * 当运营商回调请求的签名验证不通过时抛出，防止伪造回调。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms\exceptions;

class CallbackVerifyException extends SmsException
{
    public function getName(): string
    {
        return 'CallbackVerifyException';
    }
}
