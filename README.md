# yii2-sms

**Yii2 多渠道短信组件包** — 场景化模板映射 + 跨厂商故障转移 + 回调状态追踪

零第三方 SDK，所有厂商签名自行构造，高性能、高可控。

## 特性

- **多渠道支持** — 腾讯云、阿里云、华为云、百度智能云
- **零第三方 SDK** — composer.json 只依赖 Yii2 和 yii2-httpclient，所有签名自行构造
- **场景化模板映射** — 一个业务场景对应各厂商不同的模板ID，参数格式自动适配
- **跨厂商故障转移** — 发送失败直接切换下一家，不重试
- **智能渠道选择** — 按健康度评分优先选择成功率高的厂商
- **两阶段 API** — prepare → send，先校验再发送
- **送达状态追踪** — 主动查询 + 回调通知双重确认
- **回调签名验证** — 防止伪造回调
- **短信签名多级兜底** — 调用参数 > 组件配置 > 场景配置 > 厂商配置
- **发送日志（可选）** — 数据库记录完整发送历史
- **手机号格式校验** — 国内11位 / 国际号码
- **异步失败重发** — 送达失败时排除原厂商重新发送

## 安装

```bash
composer require zhangzhangzui/yii2-sms
```

## 快速开始

### 1. 配置组件

在 Yii2 应用的 `config/main.php` 或 `config/web.php` 中添加：

```php
'components' => [
    'sms' => [
        'class' => 'zhangzhangzui\yii2sms\Sms',
        'defaultChannel' => 'aliyun',           // 默认发送渠道
        'defaultSign' => 'YourSign',              // 默认短信签名
        'tablePrefix' => 'byte',                 // 日志表前缀（可选）
        'enableLog' => true,                     // 启用数据库日志（可选）
        'channels' => [
            'aliyun' => [
                'class' => 'zhangzhangzui\yii2sms\drivers\AliyunSmsDriver',
                'accessKeyId' => 'your-access-key-id',
                'accessKeySecret' => 'your-access-key-secret',
                'sign' => 'YourSign',
                'priority' => 1,
            ],
            'tencent' => [
                'class' => 'zhangzhangzui\yii2sms\drivers\TencentSmsDriver',
                'secretId' => 'your-secret-id',
                'secretKey' => 'your-secret-key',
                'appId' => 'your-app-id',
                'sign' => 'YourSign',
                'priority' => 2,
            ],
            'huawei' => [
                'class' => 'zhangzhangzui\yii2sms\drivers\HuaweiSmsDriver',
                'appKey' => 'your-app-key',
                'appSecret' => 'your-app-secret',
                'sign' => 'YourSign',
            ],
            'baidu' => [
                'class' => 'zhangzhangzui\yii2sms\drivers\BaiduSmsDriver',
                'accessKey' => 'your-access-key',
                'secretKey' => 'your-secret-key',
                'sign' => 'YourSign',
            ],
        ],
        'scenes' => [
            'verify_code' => [
                'aliyun'  => ['templateId' => 'SMS_001', 'paramMap' => ['code' => 'code']],
                'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
                'huawei'  => ['templateId' => 'hw_001', 'paramMap' => ['code']],
                'baidu'   => ['templateId' => 'bd_001', 'paramMap' => ['code' => 'code']],
            ],
            'promotion' => [
                'aliyun'  => ['templateId' => 'SMS_002', 'paramMap' => ['product' => 'product', 'discount' => 'discount']],
                'tencent' => ['templateId' => '7654321', 'paramMap' => ['product', 'discount']],
            ],
        ],
    ],
],
```

### 2. 发送短信

```php
// 基础发送（走默认渠道）
$result = Yii::$app->sms->send('13800138000', 'verify_code', ['code' => '123456']);

// 指定渠道发送
$result = Yii::$app->sms->channel('tencent')->send('13800138000', 'verify_code', ['code' => '123456']);

// 批量群发
$results = Yii::$app->sms->batch(
    ['13800138000', '13900139000'],
    'promotion',
    ['product' => '双11特惠', 'discount' => '8折']
);

// 两阶段 API
$message = Yii::$app->sms->prepare('13800138000', 'verify_code', ['code' => '123456']);
$result = $message->send();
```

### 3. 处理发送结果

```php
if ($result->success) {
    echo "发送成功，消息ID：{$result->messageId}";
    echo "完整内容：{$result->fullContent}";
    echo "运营商序列号：{$result->providerSerialNo}";
} else {
    echo "发送失败：{$result->errorMessage}";
    echo "尝试过的渠道：" . json_encode($result->failoverLog);
}
```

### 4. 查询送达状态

```php
// 主动查询
$status = Yii::$app->sms->queryStatus($result->providerSerialNo, '13800138000');
// 返回：['status' => 'success'|'fail'|'pending', 'providerCode' => '', ...]
```

### 5. 处理回调通知

```php
// 在控制器中处理运营商回调
public function actionSmsCallback()
{
    $callback = Yii::$app->sms->handleCallback(Yii::$app->request);

    if ($callback->isDelivered()) {
        // 送达成功
        Yii::info("短信送达成功：{$callback->messageId}", 'sms');
    } elseif ($callback->isFailed()) {
        // 送达失败，排除原厂商重发
        Yii::$app->sms->resend($previousResult, $callback->channel);
    }
}
```

### 6. 查看厂商健康度

```php
$overview = Yii::$app->sms->getHealthOverview();
// 返回各厂商的成功率、平均响应时间、健康度评分
```

## 场景模板映射说明

不同厂商的短信模板ID和参数格式不同，`scenes` 配置解决这个差异：

```php
'verify_code' => [
    // 阿里云：关联数组格式
    'aliyun'  => ['templateId' => 'SMS_001', 'paramMap' => ['code' => 'code']],
    // 腾讯云：索引数组格式（按顺序取值）
    'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
]
```

- **`paramMap` 为关联数组**（阿里云风格）：键是目标参数名，值是源参数名
- **`paramMap` 为索引数组**（腾讯云风格）：按顺序从原始参数中取值

发送时统一传入业务参数 `['code' => '123456']`，组件自动适配各厂商格式。

## 签名多级兜底

短信签名的优先级（从高到低）：

1. **调用时传入** — `send()` 第四个参数
2. **组件配置** — `defaultSign`
3. **场景配置** — `sceneSigns['verify_code']`
4. **厂商配置** — `channels['aliyun']['sign']`

## 故障转移策略

- 发送失败**不重试**，直接切换下一家厂商
- 只有可重试异常（网络错误/服务不可用）才切换
- 停机、空号、关机等业务错误不切换
- 按健康度评分排序，优先选择成功率高的厂商

## 日志表结构

启用 `enableLog` 后，组件会自动写入 `{tablePrefix}_sms_log` 表：

| 字段 | 说明 |
|------|------|
| message_id | 我方消息ID |
| phone_number | 手机号 |
| scene | 业务场景 |
| channel | 实际使用的厂商 |
| status | success / fail |
| provider_serial_no | 运营商序列号 |
| full_content | 完整短信内容 |
| error_message | 错误消息 |
| failover_log | 故障转移记录（JSON） |
| duration | 请求耗时（秒） |

运行迁移：

```bash
php yii migrate
```

## 支持的国际号码

国内号码直接传11位手机号，国际号码需要加国家码前缀：

```php
Yii::$app->sms->send('+14155552671', 'verify_code', ['code' => '123456']);
```

## 文件结构

```
yii2-sms/
├── composer.json
├── LICENSE
├── README.md / README.en.md
├── src/
│   ├── Sms.php                         # 核心管理器
│   ├── Bootstrap.php                   # Yii2 自动引导
│   ├── SmsMessage.php                  # 消息值对象
│   ├── SmsResult.php                   # 结果值对象
│   ├── SmsCallback.php                 # 回调值对象
│   ├── TemplateManager.php             # 模板管理
│   ├── HealthTracker.php               # 健康度统计
│   ├── AbstractSmsDriver.php           # 驱动抽象基类
│   ├── interfaces/SmsDriverInterface.php
│   ├── drivers/
│   │   ├── TencentSmsDriver.php        # 腾讯云
│   │   ├── AliyunSmsDriver.php         # 阿里云
│   │   ├── HuaweiSmsDriver.php         # 华为云
│   │   └── BaiduSmsDriver.php          # 百度智能云
│   ├── exceptions/
│   │   ├── SmsException.php
│   │   ├── SendException.php
│   │   ├── DriverNotFoundException.php
│   │   ├── TemplateNotFoundException.php
│   │   └── CallbackVerifyException.php
│   └── security/
│       └── SignatureVerifier.php
├── migrations/
│   └── m261218_000000_create_sms_log_table.php
└── tests/
    ├── bootstrap.php
    └── mock/SuccessDriver.php
```

## 异常处理

```php
use zhangzhangzui\yii2sms\exceptions\SendException;
use zhangzhangzui\yii2sms\exceptions\TemplateNotFoundException;
use zhangzhangzui\yii2sms\exceptions\SmsException;

try {
    $result = Yii::$app->sms->send('13800138000', 'verify_code', ['code' => '123456']);
} catch (TemplateNotFoundException $e) {
    // 场景未注册
} catch (SendException $e) {
    // 发送失败（包含运营商错误码）
    echo "厂商：{$e->channel}，错误码：{$e->providerErrorCode}";
} catch (SmsException $e) {
    // 其他短信相关异常
}
```

## License

MIT License. See [LICENSE](LICENSE).
