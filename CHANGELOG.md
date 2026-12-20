# Changelog

遵循 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.0.0/) 与 [语义化版本](https://semver.org/lang/zh-CN/)。

## [2.0.0] - 2026-12-18

- 初始版本：多渠道（腾讯/阿里/华为/百度）+ 场景化模板映射 + 健康度故障转移 + 回调追踪 + 数据库日志。

## [2.1.0] - 2026-12-20

### Added
- **手机号脱敏（PII 合规）**：新增组件配置 `maskPhone`（默认 `true`），入库手机号默认脱敏为 `138****1234`；
  新增静态方法 `Sms::maskPhoneNumber()` 供业务层复用（导出/对外日志场景）。
  支持国内 11 位、国际 `+86` 号码；长度 ≤7 的号码全掩码；输出与输入等长（兼容 `string(20)` 列）。
- 驱动层应用日志同步脱敏：`AbstractSmsDriver::log()` 自动对 context 中的 `phone` 字段脱敏，
  四个厂商驱动（阿里/腾讯/百度/华为）的发送日志不再泄漏明文手机号。
- 冒烟测试新增 T8（脱敏函数各形态）、T9（sqlite 真实入库脱敏/明文开关）、T10（migration 表名确定性解析）。

### Fixed
- **migration 不再依赖迁移执行时的应用组件状态**：表名解析改为确定性三级回退
  （迁移自身 `$tablePrefix` 属性 → `\Yii::$app->sms->tablePrefix` → `sms_log`），
  `safeUp()`/`safeDown()` 共用同一解析逻辑，修复 up/down 目标可能不一致的问题
  （原实现仅在 `Yii::$app->sms` 恰好已初始化时才能拿到前缀，CLI 单独跑 migrate 时表名漂移）。
- **migration 跨驱动兼容**：列注释仅在 MySQL 附加（SQLite 等驱动的 QueryBuilder 不支持
  `addCommentOnColumn`，原写法在非 MySQL 环境直接抛 `NotSupportedException`）。

## [2.1.1] - 2026-12-20

### Fixed
- **【严重】templateId 从未传递给厂商驱动**（生产事故级 bug）：
  `sendWithFailover()` 构造驱动消息时从不写入 `context['templateId']`，而四个厂商驱动
  （腾讯/阿里/华为/百度）的 `extractTemplateId()` 都从 `$message->context['templateId'] ?? ''` 取值——
  导致实际发出的 `TemplateId`/`TemplateCode` 恒为**空字符串**。
  症状：腾讯报 `FailedOperation.TemplateUnapprovedOrNotExist`、阿里报 HTTP 400
  （`isv.SMS_TEMPLATE_ILLEGAL`），即使所有配置正确有效。
  修复：发送前调用 `TemplateManager::getTemplate()`（有缓存）取模板配置并注入
  `context['templateId']`；故障转移时每个渠道注入各自的 templateId。
  mock 驱动测试无法暴露此 bug（mock 不读 templateId），已补 T11/T11b 防回归用例。
- **HTTP 4xx/5xx 错误详情被吞**：阿里云等厂商业务错误以 HTTP 400 + JSON body 返回，
  旧实现异常消息只显示「状态码：400」，真实原因（Code/Message）丢失。
  新增 `AbstractSmsDriver::formatErrorDetail()`：优先解析 JSON 的 Code/Message 附加到异常消息，
  无 JSON 时截取原始响应前 200 字符。postRaw()/get() 两个入口同步生效。
- 清理 AliyunSmsDriver::requestApi() 中的死代码（$retryableCodes/$isRetryable 计算后未使用）。

### Added
- 冒烟测试新增 T11/T11b（templateId 传递 + 故障转移各渠道注入各自模板 ID），13→15 项全绿。

## [2.2.0] - 2026-12-20

### Added
- **fullContent 真实文案渲染**：场景/渠道配置新增 `content` 模板字段，
  支持 `{参数名}` 占位符替换，`SmsResult::fullContent` 与日志表 `full_content` 字段
  返回用户真实收到的短信内容（自动前置【签名】）。
  - 优先级：渠道级 content > 场景级 content > 未配置（回退旧调试拼接格式，向后兼容）
  - 占位符用原始命名参数替换（与厂商模板变量对应），未替换的占位符原样保留便于发现配置遗漏
  - 新增 `TemplateManager::renderContent()` 公开方法
- 冒烟测试新增 T12/T12b（真实文案渲染/渠道级覆盖/向后兼容回退），15→17 项全绿。

### Changed
- **buildFullContent() 上提到 AbstractSmsDriver**：四个厂商驱动各自的 private 重复实现
  删除，统一走基类 protected 方法（优先使用 context['fullContent'] 渲染结果）。
- getTemplate() 场景渠道校验加 is_array()：防止场景级 content 字符串键被误判为渠道配置。

### 配置示例
```php
'scenes' => [
    'verify_code' => [
        'content' => '您的动态验证码为：{code}，为了保障您的账户安全，请勿向他人泄漏验证码信息！',
        'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
        'aliyun'  => ['templateId' => 'SMS_001', 'paramMap' => ['code' => 'code']],
    ],
],
```

## [2.2.1] - 2026-12-20

### Fixed
- **【严重】渠道级签名是死配置**（生产实测发现）：`channels['aliyun']['sign']` 内联写法
  从未参与签名解析（resolveSign 只读顶层 `channelSigns`），而 README 文档化的正是这种写法。
  修复：`Sms::init()` 将 `channels[x]['sign']` 并入 channelSigns（专用 channelSigns 同配时优先）。
- **签名优先级倒置**：旧顺序 调用参数 > defaultSign > 场景 > 渠道，配置了 defaultSign 后
  渠道级签名永远轮不上（"默认"变"强制"）。新顺序：**调用参数 > 渠道级 > 场景级 > defaultSign 兜底**。
  理由：签名必须在实际发送的厂商处审核备案，渠道级理应优先于全局默认。
- **故障转移不重解析签名**：签名在 prepare() 只按主渠道解析一次，备用渠道拿主渠道签名发送必被拒。
  现 sendWithFailover() 按目标渠道重新解析（调用级显式签名除外，通过 context['callSign'] 保留）；
  SmsResult::sign 与 fullContent 的【签名】前缀返回实际使用的签名。
- **【v2.2.0 回归】场景级 content 键被当成"幽灵渠道"**：getSupportedChannels() 直接返回场景配置
  全部键名，含 content 字符串键 → 故障转移尝试实例化名为 content 的驱动 → DriverNotFoundException
  → break 中断整条转移链。配置了场景级 content 的项目会静默失去故障转移能力。
  修复：getSupportedChannels()/isChannelSupported() 仅认数组值键。

### Tests
- T3 重写为新优先级断言；新增 T13（内联 sign 生效 + 幽灵渠道防护 + 故障转移按目标渠道重解析签名，
  端到端验证 sign 与 fullContent 前缀同步切换）。冒烟 17→18 项全绿。

## [2.2.2] - 2026-12-20

### Fixed
- **SmsResult::toArray() 丢失字段**（实测发现）：返回数组缺 `params`（模板参数）、
  `requestId`（厂商请求ID，提工单排查必需）、`providerErrorMessage`（厂商原始错误消息）
  三个字段，业务层 print_r/入库拿不到完整结果。已补齐，toArray 与对象属性完整对应。

### Tests
- 新增 T14（toArray 字段完整性 + params 为原始命名参数），18→19 项全绿。

## [2.2.3] - 2026-12-20

### Changed
- **许可证切换 MIT → BSD-3-Clause**：与 Yii2 框架（BSD-3-Clause）保持一致。
  LICENSE 全文替换，composer.json `license` 字段与 README/README.en 许可证章节同步。
  代码与 API 零改动，对使用方无影响（两者均为宽松型许可证，允许商用/修改/闭源集成）。
