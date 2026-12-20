# yii2-sms

**Yii2 Multi-Channel SMS Component** — Scene-based template mapping + Cross-provider failover + Callback status tracking

Zero third-party SDK, all provider signatures constructed manually, high performance and high controllability.

## Features

- **Multi-Channel Support** — Tencent Cloud, Aliyun, Huawei Cloud, Baidu Cloud
- **Zero Third-Party SDK** — composer.json only depends on Yii2 and yii2-httpclient
- **Scene-based Template Mapping** — One business scene maps to different template IDs across providers, with automatic parameter format adaptation
- **Cross-Provider Failover** — Send failure immediately switches to next provider, no retry
- **Smart Channel Selection** — Prioritizes providers with higher success rates based on health scores
- **Two-Phase API** — prepare → send, validate first then send
- **Delivery Status Tracking** — Active query + callback notification dual confirmation
- **Callback Signature Verification** — Prevents fake callbacks
- **SMS Signature Multi-Level Fallback** — Call parameter > Channel config > Scene config > Component default (re-resolved per target channel on failover)
- **Send Logs (Optional)** — Database records of complete send history, phone numbers masked by default (PII compliance)
- **Phone Number Validation** — Domestic 11-digit / International numbers
- **Async Failed Resend** — Exclude original provider when resending on delivery failure

## Installation

```bash
composer require zhangzhangzui/yii2-sms
```

## Quick Start

### 1. Configure Component

Add to your Yii2 app's `config/main.php` or `config/web.php`:

```php
'components' => [
    'sms' => [
        'class' => 'zhangzhangzui\yii2sms\Sms',
        'defaultChannel' => 'aliyun',
        'defaultSign' => 'YourSign',
        'tablePrefix' => 'byte',           // Log table prefix (optional)
        'enableLog' => true,               // Enable database logging (optional)
        'maskPhone' => true,               // Mask phone numbers in DB logs (default true, stored as 138****1234)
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
                // content: full SMS text template with {param} placeholders.
                // When set, SmsResult::fullContent and the full_content log column
                // return the actual message the user receives (with [sign] prefix);
                // otherwise falls back to a debug format. Scene-level = shared by all
                // channels; channel-level overrides scene-level.
                'content' => 'Your verification code is {code}. Never share it with anyone!',
                'aliyun'  => ['templateId' => 'SMS_001', 'paramMap' => ['code' => 'code']],
                'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
                'huawei'  => ['templateId' => 'hw_001', 'paramMap' => ['code']],
                'baidu'   => ['templateId' => 'bd_001', 'paramMap' => ['code' => 'code']],
            ],
            'promotion' => [
                'content' => '{product} is now {discount}% off for a limited time!',
                'aliyun'  => ['templateId' => 'SMS_002', 'paramMap' => ['product' => 'product', 'discount' => 'discount']],
                'tencent' => ['templateId' => '7654321', 'paramMap' => ['product', 'discount']],
            ],
        ],
    ],
],
```

### 2. Send SMS

```php
// Basic send (uses default channel)
$result = Yii::$app->sms->send('13800138000', 'verify_code', ['code' => '123456']);

// Specify channel
$result = Yii::$app->sms->channel('tencent')->send('13800138000', 'verify_code', ['code' => '123456']);

// Batch send
$results = Yii::$app->sms->batch(
    ['13800138000', '13900139000'],
    'promotion',
    ['product' => 'Black Friday Deal', 'discount' => '80% off']
);

// Two-phase API
$message = Yii::$app->sms->prepare('13800138000', 'verify_code', ['code' => '123456']);
$result = $message->send();
```

### 3. Handle Results

```php
if ($result->success) {
    echo "Sent successfully, Message ID: {$result->messageId}";
    echo "Full content: {$result->fullContent}";
    echo "Provider serial: {$result->providerSerialNo}";
} else {
    echo "Send failed: {$result->errorMessage}";
    echo "Attempted channels: " . json_encode($result->failoverLog);
}
```

### 4. Query Delivery Status

```php
$status = Yii::$app->sms->queryStatus($result->providerSerialNo, '13800138000');
// Returns: ['status' => 'success'|'fail'|'pending', 'providerCode' => '', ...]
```

### 5. Handle Callbacks

```php
public function actionSmsCallback()
{
    $callback = Yii::$app->sms->handleCallback(Yii::$app->request);

    if ($callback->isDelivered()) {
        Yii::info("SMS delivered: {$callback->messageId}", 'sms');
    } elseif ($callback->isFailed()) {
        // Resend excluding original provider
        Yii::$app->sms->resend($previousResult, $callback->channel);
    }
}
```

### 6. Provider Health Overview

```php
$overview = Yii::$app->sms->getHealthOverview();
// Returns success rates, average response times, and health scores for each provider
```

## Scene Template Mapping

Different providers have different template IDs and parameter formats. The `scenes` config solves this:

```php
'verify_code' => [
    // Aliyun: associative array format
    'aliyun'  => ['templateId' => 'SMS_001', 'paramMap' => ['code' => 'code']],
    // Tencent: indexed array format (sequential values)
    'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
]
```

- **`paramMap` as associative array** (Aliyun style): key is target param name, value is source param name
- **`paramMap` as indexed array** (Tencent style): values extracted sequentially from original params

Pass unified business params `['code' => '123456']`, the component auto-adapts to each provider's format.

## SMS Signature Fallback

Priority (highest to lowest):

1. **Passed at call time** — 4th parameter of `send()`
2. **Channel config** — `channels['aliyun']['sign']` (inline) or `channelSigns['aliyun']` (dedicated; dedicated wins if both set)
3. **Scene config** — `sceneSigns['verify_code']`
4. **Component default** — `defaultSign` (global fallback)

> A signature must be approved at the provider that actually sends the message, so channel-level beats global default: on failover the component re-resolves the sign for the target channel instead of sending with the primary channel's sign. `SmsResult::sign` and the 【sign】 prefix in `fullContent` always reflect the sign actually used.

## Failover Strategy

- Send failures **do not retry**, immediately switch to next provider
- Only retryable exceptions (network errors / service unavailable) trigger switching
- Business errors (phone off / invalid number) do not trigger switching
- Sorted by health score, prioritizing providers with higher success rates

## Log Table Structure

When `enableLog` is enabled, the component writes to `{tablePrefix}_sms_log`:

| Field | Description |
|-------|-------------|
| message_id | Our message ID |
| phone_number | Phone number (masked by default `138****1234`; plaintext when `maskPhone=false`) |
| scene | Business scene |
| channel | Actual provider used |
| status | success / fail |
| provider_serial_no | Provider serial number |
| full_content | Complete SMS content (actual user-facing text when a `content` template is configured; debug format otherwise) |
| error_message | Error message |
| failover_log | Failover records (JSON) |
| duration | Request duration (seconds) |

Run migration:

```bash
php yii migrate
```

## Content Rendering (fullContent)

Provider-side template texts live in the cloud, so the component cannot fetch them. Configure a `content` template per scene (or per channel) and the component will substitute `{param}` placeholders with the original named params and prepend the signature — `SmsResult::fullContent` and the `full_content` log column then contain the actual message the user receives:

```php
'scenes' => [
    'verify_code' => [
        'content' => 'Your verification code is {code}. Never share it with anyone!',
        'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
        'aliyun'  => ['templateId' => 'SMS_001', 'paramMap' => ['code' => 'code']],
    ],
],
```

`content` can also be configured at the **channel level** (inside the `tencent`/`aliyun` keys) to override the shared scene-level text when a provider's approved template differs:

```php
'scenes' => [
    'verify_code' => [
        // Scene level: shared by all channels
        'content' => 'Your verification code is {code}. Never share it with anyone!',
        'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
        'aliyun'  => [
            'templateId' => 'SMS_001',
            'paramMap' => ['code' => 'code'],
            // Channel level: Aliyun only (takes precedence over scene level)
            'content' => 'Code {code}, valid for 5 minutes. Do not share!',
        ],
    ],
],
```

```php
$result = Yii::$app->sms->send('13800138000', 'verify_code', ['code' => '123456']);
echo $result->fullContent;
// [YourSign] Your verification code is 123456. Never share it with anyone!
```

- **Priority**: channel-level `content` (inside `tencent`/`aliyun` keys) > scene-level `content` (sibling of channel keys) > not configured (falls back to the legacy debug format, fully backward compatible)
- **Placeholders**: `{code}`, `{product}`, etc., matching the source param names in `paramMap`; unreplaced placeholders are kept as-is so config omissions stay visible
- **Note**: keep `content` in sync with the provider-approved template text; the component does not validate it

## International Numbers

Domestic numbers use 11-digit format directly. International numbers need country code prefix:

```php
Yii::$app->sms->send('+14155552671', 'verify_code', ['code' => '123456']);
```

## File Structure

```
yii2-sms/
├── composer.json
├── LICENSE
├── README.md / README.en.md
├── src/
│   ├── Sms.php                         # Core manager
│   ├── Bootstrap.php                   # Yii2 auto-bootstrap
│   ├── SmsMessage.php                  # Message value object
│   ├── SmsResult.php                   # Result value object
│   ├── SmsCallback.php                 # Callback value object
│   ├── TemplateManager.php             # Template management
│   ├── HealthTracker.php               # Health statistics
│   ├── AbstractSmsDriver.php           # Driver abstract base
│   ├── interfaces/SmsDriverInterface.php
│   ├── drivers/
│   │   ├── TencentSmsDriver.php        # Tencent Cloud
│   │   ├── AliyunSmsDriver.php         # Aliyun
│   │   ├── HuaweiSmsDriver.php         # Huawei Cloud
│   │   └── BaiduSmsDriver.php          # Baidu Cloud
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

## Exception Handling

```php
use zhangzhangzui\yii2sms\exceptions\SendException;
use zhangzhangzui\yii2sms\exceptions\TemplateNotFoundException;
use zhangzhangzui\yii2sms\exceptions\SmsException;

try {
    $result = Yii::$app->sms->send('13800138000', 'verify_code', ['code' => '123456']);
} catch (TemplateNotFoundException $e) {
    // Scene not registered
} catch (SendException $e) {
    // Send failed (includes provider error code)
    echo "Provider: {$e->channel}, Error code: {$e->providerErrorCode}";
} catch (SmsException $e) {
    // Other SMS-related exceptions
}
```

## License

BSD 3-Clause License. See [LICENSE](LICENSE).
