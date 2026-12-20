<?php

/**
 * 短信消息值对象
 *
 * 封装一条短信的完整信息：手机号、场景、参数、签名等。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms;

use yii\base\BaseObject;

class SmsMessage extends BaseObject
{
    /**
     * @var string 手机号（国内11位或国际号码 +国家码）
     */
    public $phoneNumber;

    /**
     * @var string 业务场景标识（如 verify_code、promotion）
     */
    public $scene;

    /**
     * @var array 模板参数（键值对，如 ['code' => '123456']）
     */
    public $params = [];

    /**
     * @var string|null 短信签名（可覆盖配置中的签名）
     */
    public $sign;

    /**
     * @var string 我方消息ID（自动生成，用于追踪和回调关联）
     */
    public $messageId;

    /**
     * @var string|null 指定发送渠道（如 'aliyun'，不指定则走默认）
     */
    public $channel;

    /**
     * @var array 附加上下文（日志用，不含敏感信息）
     */
    public $context = [];

    /**
     * 初始化时自动生成消息ID
     */
    public function init()
    {
        parent::init();

        if (empty($this->messageId)) {
            $this->messageId = 'msg_' . time() . '_' . bin2hex(random_bytes(4));
        }
    }
}
