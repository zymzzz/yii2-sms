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
- **短信签名多级兜底** — 调用参数 > 渠道配置 > 场景配置 > 组件默认（故障转移时按目标渠道重新解析）
- **发送日志（可选）** — 数据库记录完整发送历史，手机号默认脱敏入库（PII 合规）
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
        'maskPhone' => true,                     // 入库手机号脱敏（默认 true，存为 138****1234）
        'channels' => [
            'aliyun' => [
                'class' => 'zhangzhangzui\yii2sms\drivers\AliyunSmsDriver',
                'accessKeyId' => 'your-access-key-id',
                'accessKeySecret' => 'your-access-key-secret',
                'sign' => 'YourSign',
            ],
            'tencent' => [
                'class' => 'zhangzhangzui\yii2sms\drivers\TencentSmsDriver',
                'secretId' => 'your-secret-id',
                'secretKey' => 'your-secret-key',
                'appId' => 'your-app-id',
                'sign' => 'YourSign',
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
                // content：完整短信文案模板，{参数名} 占位符自动替换。
                // 配置后 SmsResult::fullContent 与日志表 full_content 字段
                // 返回用户真实收到的内容（含【签名】前缀）；不配则回退调试拼接格式。
                // 写在场景级 = 各渠道共享；写在渠道级 = 覆盖场景级。
                'content' => '您的动态验证码为：{code}，为了保障您的账户安全，请勿向他人泄漏验证码信息！',
                'aliyun'  => ['templateId' => 'SMS_001', 'paramMap' => ['code' => 'code']],
                'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
                'huawei'  => ['templateId' => 'hw_001', 'paramMap' => ['code']],
                'baidu'   => ['templateId' => 'bd_001', 'paramMap' => ['code' => 'code']],
            ],
            'promotion' => [
                'content' => '您关注的{product}限时{discount}折优惠，详情进店咨询！',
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
2. **渠道级配置** — `channels['aliyun']['sign']`（内联写法）或 `channelSigns['aliyun']`（专用配置，两者同配时后者优先）
3. **场景级配置** — `sceneSigns['verify_code']`
4. **组件默认** — `defaultSign`（全局兜底）

> 签名必须在**实际发送的厂商**处审核备案，因此渠道级优先于全局默认：
> 故障转移到哪个渠道，就自动改用那个渠道的签名（按目标渠道重新解析），
> 不会带着主渠道的签名去发备用渠道。`SmsResult::sign` 与 `fullContent` 的【签名】前缀
> 返回的都是实际使用的签名。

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
| phone_number | 手机号（默认脱敏存储 `138****1234`，`maskPhone=false` 时明文） |
| scene | 业务场景 |
| channel | 实际使用的厂商 |
| status | success / fail |
| provider_serial_no | 运营商序列号 |
| full_content | 完整短信内容（配置 content 模板时为用户真实收到的文案，否则为调试拼接格式） |
| error_message | 错误消息 |
| failover_log | 故障转移记录（JSON） |
| duration | 请求耗时（秒） |

运行迁移：

```bash
php yii migrate
```

> 迁移的表名解析是确定性的：迁移自身 `$tablePrefix` 属性优先，其次回退应用组件 `\Yii::$app->sms->tablePrefix`，最后回退 `sms_log`。`safeUp()`/`safeDown()` 共用同一解析逻辑，up/down 目标永远一致，不依赖迁移执行时的组件配置状态。
>
> **手机号脱敏**：日志入库时手机号默认脱敏（`maskPhone=true`，存为 `138****1234`），驱动层应用日志同步脱敏；关联排查请使用 `message_id`。仅在有明确合规前提（如库级加密）时才设 `maskPhone=false`。静态方法 `Sms::maskPhoneNumber()` 可在业务层复用（导出/对外日志场景）。

## 短信内容渲染（fullContent）

厂商模板内容存在云端，组件默认拿不到真实文案。在场景（或渠道）配置 `content` 模板后，组件会用原始命名参数替换 `{参数名}` 占位符并前置【签名】，`SmsResult::fullContent` 与日志表 `full_content` 字段即为用户实际收到的内容：

```php
'scenes' => [
    'verify_code' => [
        'content' => '您的动态验证码为：{code}，为了保障您的账户安全，请勿向他人泄漏验证码信息！',
        'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
        'aliyun'  => ['templateId' => 'SMS_001', 'paramMap' => ['code' => 'code']],
    ],
],
```

`content` 也可以配在**渠道级**（tencent/aliyun 等键内），用于某厂商审核通过的文案与共享文案不一致时覆盖：

```php
'scenes' => [
    'verify_code' => [
        // 场景级：各渠道共享文案
        'content' => '您的动态验证码为：{code}，为了保障您的账户安全，请勿向他人泄漏验证码信息！',
        'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
        'aliyun'  => [
            'templateId' => 'SMS_001',
            'paramMap' => ['code' => 'code'],
            // 渠道级：仅阿里云使用此文案（优先级高于场景级）
            'content' => '验证码{code}，您正在进行身份验证，5分钟内有效，请勿泄露给他人！',
        ],
    ],
],
```

```php
$result = Yii::$app->sms->send('13800138000', 'verify_code', ['code' => '123456']);
echo $result->fullContent;
// 【YourSign】您的动态验证码为：123456，为了保障您的账户安全，请勿向他人泄漏验证码信息！
```

- **优先级**：渠道级 `content`（配在 `tencent`/`aliyun` 等键内）> 场景级 `content`（与渠道键平级）> 未配置（回退旧版调试拼接格式，向后兼容）
- **占位符**：`{code}`、`{product}` 等，与 `paramMap` 的源参数名对应；未替换的占位符原样保留（便于发现配置遗漏）
- **注意**：`content` 应与厂商控制台审核通过的模板文案保持一致，组件不做内容校验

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

BSD 3-Clause License. See [LICENSE](LICENSE).
