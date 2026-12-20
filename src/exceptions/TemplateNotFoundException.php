<?php

/**
 * 短信模板/场景未注册异常
 *
 * 当尝试发送一个未在配置中注册的业务场景时抛出。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms\exceptions;

class TemplateNotFoundException extends SmsException
{
    public function getName(): string
    {
        return 'TemplateNotFoundException';
    }
}
