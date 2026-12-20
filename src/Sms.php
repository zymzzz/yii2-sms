<?php

/**
 * 短信组件核心管理器
 *
 * 对外统一入口，负责：
 * 1. 驱动管理和故障转移
 * 2. 模板管理和参数适配
 * 3. 健康度统计
 * 4. 发送日志记录（可选）
 * 5. 回调处理
 *
 * 使用方式：Yii::$app->sms->send(...)
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms;

use yii\base\Component;
use yii\base\InvalidConfigException;
use zhangzhangzui\yii2sms\exceptions\DriverNotFoundException;
use zhangzhangzui\yii2sms\exceptions\SendException;
use zhangzhangzui\yii2sms\exceptions\SmsException;
use zhangzhangzui\yii2sms\interfaces\SmsDriverInterface;

class Sms extends Component
{
    /**
     * @var string 默认发送渠道
     */
    public $defaultChannel;

    /**
     * @var string 表名前缀（如 'byte'，拼出 byte_sms_log）
     */
    public $tablePrefix = '';

    /**
     * @var bool 是否启用数据库日志
     */
    public $enableLog = false;

    /**
     * @var bool 入库手机号是否脱敏（默认 true，存为 138****1234）
     *
     * 手机号是个人敏感信息（PII），日志表明文存储会带来合规风险。
     * 仅在有明确合规前提（已加密存储/审计要求完整号码）时才设为 false。
     */
    public $maskPhone = true;

    /**
     * @var array 驱动配置
     *
     * 格式：
     * [
     *     'tencent' => [
     *         'class' => 'zhangzhangzui\yii2sms\drivers\TencentSmsDriver',
     *         'secretId' => '...',
     *         'secretKey' => '...',
     *     ],
     * ]
     */
    public $channels = [];

    /**
     * @var array 场景模板映射配置（传递给 TemplateManager）
     */
    public $scenes = [];

    /**
     * @var string 组件级默认签名
     */
    public $defaultSign = '';

    /**
     * @var array 各厂商级签名配置
     */
    public $channelSigns = [];

    /**
     * @var array 场景级签名配置
     */
    public $sceneSigns = [];

    /**
     * @var string 缓存组件ID（用于健康度统计）
     */
    public $cacheComponent = 'cache';

    /**
     * @var int 健康度数据过期时间（秒）
     */
    public $healthTtl = 86400;

    /**
     * @var array 已实例化的驱动
     */
    private $_drivers = [];

    /**
     * @var TemplateManager 模板管理器
     */
    private $_templateManager;

    /**
     * @var HealthTracker 健康度统计
     */
    private $_healthTracker;

    /**
     * @var string|null 链式调用时指定的渠道
     */
    private $_pendingChannel;

    /**
     * 初始化
     */
    public function init()
    {
        parent::init();

        // 渠道级签名合并：channels['aliyun']['sign']（驱动配置内联写法）
        // 并入 channelSigns，使签名解析真正读取到它（旧版是死配置，README 却如此文档化）。
        // 专用 channelSigns['aliyun'] 优先于 channels['aliyun']['sign']。
        $channelSigns = $this->channelSigns;
        foreach ($this->channels as $name => $config) {
            if (is_array($config) && !empty($config['sign'])
                && (!isset($channelSigns[$name]) || $channelSigns[$name] === '')) {
                $channelSigns[$name] = $config['sign'];
            }
        }

        // 初始化模板管理器
        $this->_templateManager = new TemplateManager([
            'scenes' => $this->scenes,
            'defaultSign' => $this->defaultSign,
            'channelSigns' => $channelSigns,
            'sceneSigns' => $this->sceneSigns,
        ]);

        // 初始化健康度统计
        $this->_healthTracker = new HealthTracker([
            'cacheComponent' => $this->cacheComponent,
            'ttl' => $this->healthTtl,
        ]);

        // 校验配置
        $this->validateConfig();
    }

    /**
     * 链式指定发送渠道
     *
     * @param string $channel 渠道标识
     * @return $this
     */
    public function channel(string $channel): self
    {
        $this->_pendingChannel = $channel;
        return $this;
    }

    /**
     * 发送短信（单发）
     *
     * @param string $phoneNumber 手机号
     * @param string $scene 业务场景
     * @param array $params 模板参数
     * @param string|null $sign 短信签名（可选，覆盖配置）
     * @return SmsResult
     */
    public function send(string $phoneNumber, string $scene, array $params = [], ?string $sign = null): SmsResult
    {
        $message = $this->prepare($phoneNumber, $scene, $params, $sign);
        return $this->doSend($message);
    }

    /**
     * 两阶段 API：准备阶段
     *
     * 校验模板、手机号、参数，返回 SmsMessage 对象。
     *
     * @param string $phoneNumber
     * @param string $scene
     * @param array $params
     * @param string|null $sign
     * @return SmsMessage
     */
    public function prepare(string $phoneNumber, string $scene, array $params = [], ?string $sign = null): SmsMessage
    {
        // 获取实际使用的渠道，并立即清空链式调用的临时渠道
        // （Bug-2 修复：提前消费，防止后续校验抛异常时残留渠道泄漏污染下一次发送）
        $channel = $this->_pendingChannel ?? $this->defaultChannel;
        $this->_pendingChannel = null;

        // 校验手机号格式
        $this->validatePhoneNumber($phoneNumber);

        // 校验场景是否注册
        if (!$this->_templateManager->hasScene($scene)) {
            throw new \zhangzhangzui\yii2sms\exceptions\TemplateNotFoundException(
                "业务场景 [{$scene}] 未注册",
                null,
                ['scene' => $scene]
            );
        }

        // 获取签名（按当前渠道解析；故障转移时 sendWithFailover 会按目标渠道重新解析）
        $resolvedSign = $this->_templateManager->resolveSign($sign, $channel, $scene);

        // 签名必填校验：四个层级都没有签名时报错
        if (empty($resolvedSign)) {
            throw new SmsException(
                "短信签名未配置，请在以下任一层级设置：调用参数 > 渠道 channels[{$channel}][sign]/channelSigns > 场景 sceneSigns > 组件 defaultSign",
                $channel,
                ['scene' => $scene]
            );
        }

        return new SmsMessage([
            'phoneNumber' => $phoneNumber,
            'scene' => $scene,
            'params' => $params,
            'sign' => $resolvedSign,
            'channel' => $channel,
            // 记录调用级显式签名：故障转移时区分「显式指定（不重解析）」与「配置解析（按渠道重解析）」
            'context' => $sign !== null && $sign !== '' ? ['callSign' => $sign] : [],
        ]);
    }

    /**
     * 批量发送短信
     *
     * @param array $phoneNumbers 手机号数组
     * @param string $scene 业务场景
     * @param array $params 模板参数（所有手机号共用）
     * @param string|null $sign 短信签名（可选）
     * @return SmsResult[]
     */
    public function batch(array $phoneNumbers, string $scene, array $params = [], ?string $sign = null): array
    {
        $results = [];

        foreach ($phoneNumbers as $phone) {
            try {
                $result = $this->send($phone, $scene, $params, $sign);
                $results[] = $result;
            } catch (\Throwable $e) {
                // 单条失败记录但继续发送其余
                // （Bug-4 修复：捕获面放宽到 \Throwable，防止 InvalidConfigException 等
                //   非 SmsException 体系错误炸断整批）
                $results[] = new SmsResult([
                    'success' => false,
                    'phoneNumber' => $phone,
                    'scene' => $scene,
                    'errorMessage' => $e->getMessage(),
                ]);
            }
        }

        return $results;
    }

    /**
     * 查询短信送达状态
     *
     * @param string $messageId 消息ID
     * @param string $phoneNumber 手机号（部分厂商查询需要）
     * @param string|null $channel 指定渠道（不指定则自动查找）
     * @return array
     */
    public function queryStatus(string $messageId, string $phoneNumber, ?string $channel = null): array
    {
        $channel = $channel ?? $this->defaultChannel;
        $driver = $this->getDriver($channel);

        return $driver->queryStatus($messageId, $phoneNumber);
    }

    /**
     * 处理回调通知
     *
     * @param mixed $request Yii2 Request 对象或原始数据
     * @param string|null $channel 指定渠道（不指定则尝试所有）
     * @return SmsCallback
     */
    public function handleCallback($request, ?string $channel = null): SmsCallback
    {
        // 如果指定了渠道，直接用该渠道处理
        if ($channel) {
            $driver = $this->getDriver($channel);
            return $this->parseCallbackFromDriver($driver, $request);
        }

        // 未指定渠道，尝试所有已配置的渠道
        foreach ($this->channels as $channelName => $config) {
            try {
                $driver = $this->getDriver($channelName);

                // 验证签名
                if ($driver->verifyCallbackSignature($request)) {
                    return $this->parseCallbackFromDriver($driver, $request);
                }
            } catch (\Exception $e) {
                // 继续尝试下一个渠道
                continue;
            }
        }

        throw new SmsException("无法识别回调来源，所有渠道签名验证均失败");
    }

    /**
     * 异步失败重发（排除原厂商）
     *
     * @param SmsResult $previousResult 上一次发送结果
     * @param string|null $excludeChannel 排除的渠道
     * @return SmsResult
     */
    public function resend(SmsResult $previousResult, ?string $excludeChannel = null): SmsResult
    {
        // 构造新的消息对象
        $message = new SmsMessage([
            'phoneNumber' => $previousResult->phoneNumber,
            'scene' => $previousResult->scene,
            'params' => $previousResult->params,
            'sign' => $previousResult->sign,
        ]);

        // 获取可用渠道（排除指定的）
        $availableChannels = $this->getAvailableChannels($message->scene);

        if ($excludeChannel) {
            $availableChannels = array_filter($availableChannels, function ($ch) use ($excludeChannel) {
                return $ch !== $excludeChannel;
            });
        }

        if (empty($availableChannels)) {
            throw new SmsException("没有可用的渠道进行重发");
        }

        // 按健康度排序
        $sortedChannels = $this->_healthTracker->sortByHealth(array_values($availableChannels));

        // 依次尝试
        return $this->sendWithFailover($message, $sortedChannels);
    }

    /**
     * 获取厂商健康度概览
     *
     * @return array
     */
    public function getHealthOverview(): array
    {
        return $this->_healthTracker->getOverview(array_keys($this->channels));
    }

    /**
     * 获取模板管理器
     *
     * @return TemplateManager
     */
    public function getTemplateManager(): TemplateManager
    {
        return $this->_templateManager;
    }

    /**
     * 获取健康度统计器
     *
     * @return HealthTracker
     */
    public function getHealthTracker(): HealthTracker
    {
        return $this->_healthTracker;
    }

    /**
     * 实际发送逻辑（带故障转移）
     *
     * @param SmsMessage $message
     * @return SmsResult
     */
    private function doSend(SmsMessage $message): SmsResult
    {
        // 获取可用渠道
        $availableChannels = $this->getAvailableChannels($message->scene);

        // 如果指定了渠道，优先使用
        if ($message->channel && in_array($message->channel, $availableChannels)) {
            $channels = [$message->channel];
            // 其他渠道作为备选
            $otherChannels = array_diff($availableChannels, [$message->channel]);
            $channels = array_merge($channels, $otherChannels);
        } else {
            // 按健康度排序
            $channels = $this->_healthTracker->sortByHealth($availableChannels);
        }

        return $this->sendWithFailover($message, $channels);
    }

    /**
     * 带故障转移的发送
     *
     * @param SmsMessage $message
     * @param array $channels 渠道列表（按优先级排序）
     * @return SmsResult
     */
    private function sendWithFailover(SmsMessage $message, array $channels): SmsResult
    {
        $lastException = null;
        $result = new SmsResult([
            'success' => false,
            'phoneNumber' => $message->phoneNumber,
            'messageId' => $message->messageId,
            'scene' => $message->scene,
            'params' => $message->params,
            'sign' => $message->sign,
        ]);

        foreach ($channels as $channel) {
            $startTime = microtime(true);

            try {
                $driver = $this->getDriver($channel);

                // 适配参数格式
                $adaptedParams = $this->_templateManager->adaptParams($channel, $message->params, $message->scene);

                // 查询该渠道的模板配置（getTemplate 内部有缓存，且校验 templateId 非空）
                $templateConfig = $this->_templateManager->getTemplate($message->scene, $channel);

                // 构造驱动需要的消息对象
                // context['templateId'] 是四个厂商驱动取模板ID的唯一来源，
                // 漏传会导致实际发出的 TemplateId/TemplateCode 为空串
                //（腾讯报 FailedOperation.TemplateUnapprovedOrNotExist、阿里报 400）
                $driverMessage = clone $message;
                $driverMessage->params = $adaptedParams;
                $driverMessage->channel = $channel;
                $driverMessage->context['templateId'] = (string) $templateConfig['templateId'];

                // 签名按目标渠道重新解析：签名必须在实际发送的厂商处审核备案，
                // 故障转移到哪个渠道就用哪个渠道的签名（调用级显式签名除外）。
                // 旧版在 prepare() 只按主渠道解析一次，备用渠道拿主渠道签名发送必被拒。
                $channelSign = $this->_templateManager->resolveSign(
                    $message->context['callSign'] ?? null,
                    $channel,
                    $message->scene
                );
                if ($channelSign !== '') {
                    $driverMessage->sign = $channelSign;
                }

                // 渲染真实短信文案（场景配置了 content 模板时）：
                // 驱动 buildFullContent() 优先使用，SmsResult::fullContent 与入库日志
                // full_content 字段即为用户实际收到的内容（含【签名】前缀）。
                // 注意用原始命名参数（$message->params）而非厂商适配后的索引参数。
                $renderedContent = $this->_templateManager->renderContent(
                    $message->scene,
                    $channel,
                    $message->params,
                    (string) ($driverMessage->sign ?: '')
                );
                if ($renderedContent !== '') {
                    $driverMessage->context['fullContent'] = $renderedContent;
                }

                // 发送
                $sendResult = $driver->send($driverMessage);
                $duration = microtime(true) - $startTime;

                // 记录健康度
                $this->_healthTracker->record($channel, $sendResult->success, $duration);

                if ($sendResult->success) {
                    // 成功，合并结果
                    $result->success = true;
                    $result->channel = $channel;
                    $result->sign = $sendResult->sign; // 实际发送渠道解析出的签名
                    $result->providerSerialNo = $sendResult->providerSerialNo;
                    $result->requestId = $sendResult->requestId;
                    $result->fullContent = $sendResult->fullContent;
                    $result->duration = $duration;

                    // 记录日志
                    $this->logSuccess($result);

                    return $result;
                }

                // 提交失败但非致命错误，记录并继续
                $result->addFailoverRecord($channel, $sendResult->errorMessage, $sendResult->providerErrorCode, $duration);
                $lastException = new SendException(
                    $sendResult->errorMessage,
                    $channel,
                    $sendResult->providerErrorCode,
                    $sendResult->providerErrorMessage
                );

            } catch (SendException $e) {
                $duration = microtime(true) - $startTime;
                $this->_healthTracker->record($channel, false, $duration);

                $result->addFailoverRecord($channel, $e->getMessage(), $e->providerErrorCode, $duration);
                $lastException = $e;

                // 判断是否可重试
                if (!$this->isRetryable($e)) {
                    break; // 不可重试，停止故障转移
                }

            } catch (SmsException $e) {
                $duration = microtime(true) - $startTime;
                $this->_healthTracker->record($channel, false, $duration);

                $result->addFailoverRecord($channel, $e->getMessage(), null, $duration);
                $lastException = $e;

                break; // 配置错误等，停止故障转移
            }
        }

        // 所有渠道都失败
        $result->errorMessage = $lastException ? $lastException->getMessage() : '所有渠道均发送失败';
        $result->duration = array_sum(array_column($result->failoverLog, 'duration') ?? []);

        // 记录失败日志
        $this->logFailure($result);

        return $result;
    }

    /**
     * 获取驱动实例（懒加载）
     *
     * @param string $channel
     * @return SmsDriverInterface
     * @throws DriverNotFoundException
     */
    private function getDriver(string $channel): SmsDriverInterface
    {
        if (isset($this->_drivers[$channel])) {
            return $this->_drivers[$channel];
        }

        if (!isset($this->channels[$channel])) {
            throw new DriverNotFoundException(
                "渠道 [{$channel}] 未配置",
                $channel
            );
        }

        $config = $this->channels[$channel];

        if (!isset($config['class'])) {
            throw new InvalidConfigException("渠道 [{$channel}] 缺少 class 配置");
        }

        $driverClass = $config['class'];

        if (!class_exists($driverClass)) {
            throw new DriverNotFoundException(
                "驱动类 [{$driverClass}] 不存在",
                $channel
            );
        }

        // 实例化驱动（剔除 Sms 层专用字段，避免驱动报 UnknownProperty）
        unset($config['class']);
        unset($config['sign']);
        $driver = new $driverClass($config);

        if (!$driver instanceof SmsDriverInterface) {
            throw new InvalidConfigException(
                "驱动类 [{$driverClass}] 未实现 SmsDriverInterface 接口"
            );
        }

        // 校验配置
        $driver->validateConfig();

        $this->_drivers[$channel] = $driver;

        return $driver;
    }

    /**
     * 获取指定场景可用的渠道
     *
     * @param string $scene
     * @return array
     */
    private function getAvailableChannels(string $scene): array
    {
        $channels = $this->_templateManager->getSupportedChannels($scene);

        if (empty($channels)) {
            throw new \zhangzhangzui\yii2sms\exceptions\TemplateNotFoundException(
                "业务场景 [{$scene}] 没有配置任何渠道",
                null,
                ['scene' => $scene]
            );
        }

        return $channels;
    }

    /**
     * 校验手机号格式
     *
     * @param string $phone
     * @throws SmsException
     */
    private function validatePhoneNumber(string $phone): void
    {
        // 国内手机号：11位数字
        if (preg_match('/^1[3-9]\d{9}$/', $phone)) {
            return;
        }

        // 国际号码：+国家码 + 手机号
        if (preg_match('/^\+[1-9]\d{1,14}$/', $phone)) {
            return;
        }

        throw new SmsException(
            "手机号格式不正确：{$phone}",
            null,
            ['phone' => $phone]
        );
    }

    /**
     * 判断异常是否可重试
     *
     * @param SendException $e
     * @return bool
     */
    private function isRetryable(SendException $e): bool
    {
        // 渠道自身问题：网络错误、认证失败、服务不可用等 → 可切换到其他渠道
        $retryableCodes = [
            'NETWORK_ERROR',
            'TIMEOUT',
            'SERVICE_UNAVAILABLE',
            'INTERNAL_ERROR',
            // 认证/鉴权类错误（密钥错误、签名失败等）
            'AuthFailure',
            'AuthFailure.SignatureFailure',
            'AuthFailure.SecretIdNotFound',
            'AuthFailure.UnauthorizedAccess',
            // 阿里云鉴权错误
            'isv.ACCESS_KEY_NOT_FOUND',
            'isv.INVALID_ACCESS_KEY',
        ];

        if (in_array($e->providerErrorCode, $retryableCodes)) {
            return true;
        }

        // 未知错误也尝试切换渠道
        if (empty($e->providerErrorCode)) {
            return true;
        }

        // 运营商业务错误（停机、空号、关机、内容违规）→ 所有渠道都会失败，不切换
        return false;
    }

    /**
     * 从驱动解析回调
     *
     * @param SmsDriverInterface $driver
     * @param mixed $request
     * @return SmsCallback
     */
    private function parseCallbackFromDriver(SmsDriverInterface $driver, $request): SmsCallback
    {
        $data = $driver->parseCallback($request);

        return new SmsCallback([
            'channel' => $driver->getName(),
            'messageId' => $data['messageId'] ?? '',
            'phoneNumber' => $data['phoneNumber'] ?? '',
            'status' => $data['status'] ?? 'unknown',
            'providerSerialNo' => $data['providerSerialNo'] ?? null,
            'providerErrorCode' => $data['providerErrorCode'] ?? null,
            'providerErrorMessage' => $data['providerErrorMessage'] ?? null,
            'content' => $data['content'] ?? null,
            'rawData' => $data['rawData'] ?? [],
        ]);
    }

    /**
     * 记录成功日志
     *
     * @param SmsResult $result
     */
    private function logSuccess(SmsResult $result): void
    {
        \Yii::info(
            "[yii2-sms] 发送成功 | 渠道: {$result->channel} | 手机: {$result->phoneNumber} | 场景: {$result->scene} | 耗时: {$result->duration}s",
            'yii2-sms'
        );

        if ($this->enableLog) {
            $this->writeLog($result, 'success');
        }
    }

    /**
     * 记录失败日志
     *
     * @param SmsResult $result
     */
    private function logFailure(SmsResult $result): void
    {
        \Yii::error(
            "[yii2-sms] 发送失败 | 手机: {$result->phoneNumber} | 场景: {$result->scene} | 错误: {$result->errorMessage} | 故障转移: " . json_encode($result->failoverLog),
            'yii2-sms'
        );

        if ($this->enableLog) {
            $this->writeLog($result, 'fail');
        }
    }

    /**
     * 写入数据库日志
     *
     * @param SmsResult $result
     * @param string $status
     */
    private function writeLog(SmsResult $result, string $status): void
    {
        try {
            $tableName = $this->tablePrefix ? "{$this->tablePrefix}_sms_log" : 'sms_log';

            \Yii::$app->db->createCommand()->insert($tableName, [
                'message_id' => $result->messageId,
                'phone_number' => $this->maskPhone
                    ? self::maskPhoneNumber((string)$result->phoneNumber)
                    : $result->phoneNumber,
                'scene' => $result->scene,
                'sign' => $result->sign,
                'channel' => $result->channel,
                'status' => $status,
                'provider_serial_no' => $result->providerSerialNo,
                'full_content' => $result->fullContent,
                'error_message' => $result->errorMessage,
                'provider_error_code' => $result->providerErrorCode,
                'duration' => $result->duration,
                'failover_log' => json_encode($result->failoverLog, JSON_UNESCAPED_UNICODE),
                'created_at' => time(),
            ])->execute();
        } catch (\Exception $e) {
            // 日志写入失败不影响主流程
            \Yii::warning("[yii2-sms] 日志写入失败：{$e->getMessage()}", 'yii2-sms');
        }
    }

    /**
     * 手机号脱敏：保留前 3 位和后 4 位，中间以 * 代替（138****1234）。
     *
     * - 带 + 号的国际号码保留前 5 位（含国家码），长度不变；
     * - 长度 ≤ 7 的号码无法安全脱敏，全部以 * 代替，避免泄漏完整号码；
     * - 静态方法，业务层也可复用（如对外日志/导出场景）。
     *
     * @param string $phone 原始手机号
     * @return string 脱敏后的号码（与输入等长）
     */
    public static function maskPhoneNumber(string $phone): string
    {
        $len = strlen($phone);

        if ($len === 0) {
            return '';
        }

        if ($len <= 7) {
            return str_repeat('*', $len);
        }

        // 带 + 号的国际号码多保留国家码（+8613 → 前 5 位）
        $keepHead = $phone[0] === '+' ? 5 : 3;
        if ($keepHead + 4 >= $len) {
            $keepHead = 3;
        }

        return substr($phone, 0, $keepHead)
            . str_repeat('*', $len - $keepHead - 4)
            . substr($phone, -4);
    }

    /**
     * 校验配置完整性
     *
     * @throws InvalidConfigException
     */
    private function validateConfig(): void
    {
        if (empty($this->channels)) {
            throw new InvalidConfigException("至少需要配置一个短信渠道");
        }

        if (empty($this->defaultChannel)) {
            throw new InvalidConfigException("必须指定 defaultChannel");
        }

        if (!isset($this->channels[$this->defaultChannel])) {
            throw new InvalidConfigException("defaultChannel [{$this->defaultChannel}] 未在 channels 中配置");
        }

        if (empty($this->scenes)) {
            throw new InvalidConfigException("至少需要配置一个业务场景");
        }
    }
}
