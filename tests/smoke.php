<?php

/**
 * yii2-sms 组件冒烟测试（T1-T7 + Bug 探针 P1/P2/P4）
 *
 * - 全程 mock 驱动：SuccessDriver / FailDriver / SlowFailDriver(内联)
 * - 零网络调用、零真实厂商 API、零真实短信
 * - 运行方式：php tests/smoke.php
 * - 退出码：0=全绿；1=存在失败项
 *
 * 注意：composer.json 无 autoload-dev，tests\mock 命名空间需手动 require。
 * Bug 探针说明：P1/P2/P4 在修复前应 FAIL（复现 bug），修复后应 PASS。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 2026-12-19
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/mock/SuccessDriver.php';
require __DIR__ . '/mock/FailDriver.php';
require_once __DIR__ . '/../migrations/m261218_000000_create_sms_log_table.php';

use zhangzhangzui\yii2sms\AbstractSmsDriver;
use zhangzhangzui\yii2sms\HealthTracker;
use zhangzhangzui\yii2sms\Sms;
use zhangzhangzui\yii2sms\SmsMessage;
use zhangzhangzui\yii2sms\SmsResult;
use zhangzhangzui\yii2sms\TemplateManager;
use zhangzhangzui\yii2sms\exceptions\SendException;
use zhangzhangzui\yii2sms\exceptions\SmsException;
use zhangzhangzui\yii2sms\exceptions\TemplateNotFoundException;
use zhangzhangzui\yii2sms\tests\mock\FailDriver;
use zhangzhangzui\yii2sms\tests\mock\SuccessDriver;

/* ========== 内联探针驱动：必失败 + ~3ms 延迟（P1 用于 duration 断言） ========== */

class SlowFailDriver extends AbstractSmsDriver
{
    protected $name = 'mock_slowfail';

    public function send(SmsMessage $message): SmsResult
    {
        usleep(3000);
        throw new SendException('Mock: 慢速失败探针', $this->name, 'SERVICE_UNAVAILABLE', 'probe');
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

/* ========== 内存日志目标：验证 Yii 日志管道（T4） ========== */

class MemoryLogTarget extends \yii\log\Target
{
    public array $exported = [];

    public function export(): void
    {
        $this->exported = array_merge($this->exported, $this->messages);
    }
}

/* ========== 极简断言/测试框架 ========== */

$GLOBALS['SMOKE_RESULTS'] = [];

function smoke_check(string $id, string $name, callable $fn): void
{
    $start = microtime(true);
    try {
        $fn();
        $GLOBALS['SMOKE_RESULTS'][] = ['id' => $id, 'name' => $name, 'status' => 'PASS', 'detail' => '', 'cost' => microtime(true) - $start];
        echo "✅ PASS  {$id}  {$name}\n";
    } catch (\Throwable $e) {
        $detail = get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
        $GLOBALS['SMOKE_RESULTS'][] = ['id' => $id, 'name' => $name, 'status' => 'FAIL', 'detail' => $detail, 'cost' => microtime(true) - $start];
        echo "❌ FAIL  {$id}  {$name}\n         → {$detail}\n";
    }
}

function smoke_true($cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException("断言失败: {$msg}");
    }
}

function smoke_same($expected, $actual, string $msg): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            '断言失败: %s (期望 %s, 实际 %s)',
            $msg,
            var_export($expected, true),
            var_export($actual, true)
        ));
    }
}

/**
 * 构造一个最小可用的 Sms 组件（默认单 mock 渠道）
 */
function make_sms(array $overrides = []): Sms
{
    return new Sms(array_merge([
        'defaultChannel' => 'mock',
        'defaultSign' => '测试签名',
        'channels' => [
            'mock' => ['class' => SuccessDriver::class],
        ],
        'scenes' => [
            'verify_code' => [
                'mock' => ['templateId' => 'TMPL_MOCK_1', 'paramMap' => ['code']],
            ],
        ],
    ], $overrides));
}

/**
 * 递归删除目录（清理 tests/runtime，保证缓存/日志状态确定性）
 */
function smoke_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        is_dir($path) ? smoke_rrmdir($path) : unlink($path);
    }
    rmdir($dir);
}

/* ========== 准备：清理 runtime、初始化日志管道 ========== */

smoke_rrmdir(__DIR__ . '/runtime');

// 强制创建 log 组件与 Logger，并挂内存目标（否则 Logger 未实例化时 Yii::info 会被静默丢弃）
$memTarget = new MemoryLogTarget();
Yii::$app->log->targets['memory'] = $memTarget;

echo "==== yii2-sms 冒烟测试 (PHP " . PHP_VERSION . " / yii2 " . Yii::getVersion() . ") ====\n";
echo "模式: 全 mock，零网络，零真实短信\n\n";

/* ========== T1 基础发送 ========== */

smoke_check('T1', '基础发送: SuccessDriver 单发，SmsResult 字段完整', function () {
    $sms = make_sms();
    $r = $sms->send('13800138000', 'verify_code', ['code' => '654321']);

    smoke_same(true, $r->success, 'success=true');
    smoke_same('mock', $r->channel, 'channel=mock');
    smoke_same('13800138000', $r->phoneNumber, 'phoneNumber');
    smoke_same('verify_code', $r->scene, 'scene');
    smoke_same('测试签名', $r->sign, 'sign');
    smoke_true(!empty($r->messageId), 'messageId 非空');
    smoke_true(str_starts_with((string) $r->providerSerialNo, 'MOCK_'), 'providerSerialNo 前缀 MOCK_');
    smoke_true(str_starts_with((string) $r->requestId, 'REQ_'), 'requestId 前缀 REQ_');
    smoke_true(is_float($r->duration) || is_int($r->duration), 'duration 数值类型');
    smoke_true($r->duration >= 0, 'duration >= 0');
    smoke_true(str_contains((string) $r->fullContent, '【测试签名】'), 'fullContent 含签名');
    smoke_same([], $r->failoverLog, '无故障转移记录');
});

/* ========== T2 签名必填校验 ========== */

smoke_check('T2', '签名必填: 四级(调用参数/defaultSign/sceneSigns/channelSigns)全空抛 SmsException', function () {
    $sms = make_sms(['defaultSign' => '', 'sceneSigns' => [], 'channelSigns' => []]);
    try {
        $sms->send('13800138000', 'verify_code', ['code' => '1']);
        throw new RuntimeException('四级签名全空但未抛异常');
    } catch (SmsException $e) {
        smoke_true(str_contains($e->getMessage(), '签名未配置'), '异常消息含「签名未配置」，实际: ' . $e->getMessage());
    }
});

/* ========== T3 签名四级回退优先级 ========== */

smoke_check('T3', '签名回退: 调用参数 > 渠道级 > 场景级 > defaultSign 兜底', function () {
    // 四级全配置 → 调用参数最优先
    $sms = make_sms([
        'defaultSign' => 'A默认',
        'sceneSigns' => ['verify_code' => 'B场景'],
        'channelSigns' => ['mock' => 'C渠道'],
    ]);
    smoke_same('D调用', $sms->getTemplateManager()->resolveSign('D调用', 'mock', 'verify_code'), 'L1 调用参数最优先');
    // L2 渠道级次之（签名必须在实际发送厂商处备案，defaultSign 仅兜底）
    smoke_same('C渠道', $sms->getTemplateManager()->resolveSign(null, 'mock', 'verify_code'), 'L2 渠道级签名次之（不再被 defaultSign 压制）');
    // L3 场景级再次（该渠道未配渠道级）
    $sms2 = make_sms(['defaultSign' => 'A默认', 'sceneSigns' => ['verify_code' => 'B场景'], 'channelSigns' => []]);
    smoke_same('B场景', $sms2->getTemplateManager()->resolveSign(null, 'mock', 'verify_code'), 'L3 场景级再次');
    // L4 defaultSign 兜底（前三级全空）
    $sms3 = make_sms(['defaultSign' => 'A默认', 'sceneSigns' => [], 'channelSigns' => []]);
    smoke_same('A默认', $sms3->getTemplateManager()->resolveSign(null, 'mock', 'verify_code'), 'L4 defaultSign 兜底');
    // 端到端验证：显式签名与渠道级签名落到 SmsResult.sign
    $r1 = $sms->send('13800138000', 'verify_code', ['code' => '1'], 'D调用');
    smoke_same('D调用', $r1->sign, '端到端: 显式签名生效');
    $r2 = $sms->send('13800138000', 'verify_code', ['code' => '1']);
    smoke_same('C渠道', $r2->sign, '端到端: 渠道级签名生效（渠道 sign 变更后必须生效）');
});

/* ========== T4 故障转移 ========== */

smoke_check('T4', '故障转移: FailDriver 打头必失败 → 自动切 SuccessDriver + 记录', function () {
    global $memTarget;
    $sms = make_sms([
        'defaultChannel' => 'fail',
        'channels' => [
            'fail' => ['class' => FailDriver::class],
            'mock' => ['class' => SuccessDriver::class],
        ],
        'scenes' => [
            'verify_code' => [
                'fail' => ['templateId' => 'TMPL_F'],
                'mock' => ['templateId' => 'TMPL_M', 'paramMap' => ['code']],
            ],
        ],
    ]);

    // 排空历史日志，精确验证本次发送的日志
    Yii::$app->log->logger->flush(true);
    $memTarget->exported = [];

    $r = $sms->send('13800138000', 'verify_code', ['code' => '123456']);

    smoke_same(true, $r->success, '最终发送成功');
    smoke_same('mock', $r->channel, '实际渠道切换到 mock');
    smoke_same(1, count($r->failoverLog), 'failoverLog 记录 1 条');
    smoke_same('fail', $r->failoverLog[0]['channel'], '失败渠道记录为 fail');
    smoke_same('SERVICE_UNAVAILABLE', $r->failoverLog[0]['errorCode'], '错误码已记录');
    smoke_true(str_contains((string) $r->failoverLog[0]['reason'], '服务不可用'), '失败原因已记录');

    // 健康度同步记录：fail 一次失败、mock 成功 → mock 分数更高
    $ht = $sms->getHealthTracker();
    smoke_true($ht->getScore('mock') > $ht->getScore('fail'), 'mock 健康分高于 fail');

    // Yii 日志管道：成功日志(category=yii2-sms)可被 Target 导出
    Yii::$app->log->logger->flush(true);
    $logged = false;
    foreach ($memTarget->exported as $m) {
        if (($m[2] ?? '') === 'yii2-sms' && str_contains((string) ($m[0] ?? ''), '发送成功')) {
            $logged = true;
            break;
        }
    }
    smoke_true($logged, 'Yii 日志(category=yii2-sms)记录了发送成功');
});

/* ========== T5 健康度评分 ========== */

smoke_check('T5', '健康度: record/getScore/sortByHealth 成功率高分排前', function () {
    $t = new HealthTracker(['cacheComponent' => 'cache']);
    $t->reset('t5_good');
    $t->reset('t5_bad');
    $t->reset('t5_none');

    // t5_good: 10 次全成功；t5_bad: 5 成 5 败
    for ($i = 0; $i < 10; $i++) {
        $t->record('t5_good', true, 0.1);
    }
    for ($i = 0; $i < 5; $i++) {
        $t->record('t5_bad', true, 0.1);
        $t->record('t5_bad', false, 0.1);
    }

    // 公式: 0.7×成功率 + 0.3×时延分(≤2s 满分)
    smoke_same(100.0, $t->getScore('t5_good'), '全成功=100分');
    smoke_same(65.0, $t->getScore('t5_bad'), '50%成功=65分');
    smoke_same(100.0, $t->getScore('t5_none'), '无数据=100分(新渠道优先尝试)');

    // 排序：健康度高者在前
    smoke_same(['t5_good', 't5_bad'], array_values($t->sortByHealth(['t5_bad', 't5_good'])), 'sortByHealth 高分排前');

    // 明细字段
    $h = $t->getHealth('t5_bad');
    smoke_same(10, $h['total'], 'total=10');
    smoke_same(5, $h['success'], 'success=5');
    smoke_same(5, $h['fail'], 'fail=5');
    smoke_same(50.0, $h['successRate'], 'successRate=50');

    // reset 后回到初始满分
    $t->reset('t5_good');
    smoke_same(100.0, $t->getScore('t5_good'), 'reset 后回到 100 分');
});

/* ========== T6 模板管理 ========== */

smoke_check('T6', '模板管理: 场景映射 + 参数适配(索引/关联) + 缺参异常 + 缓存', function () {
    $tm = new TemplateManager([
        'scenes' => [
            'verify_code' => [
                'tencent' => ['templateId' => '1234567', 'paramMap' => ['code', 'minute']],
                'aliyun' => ['templateId' => 'SMS_001', 'paramMap' => ['code' => 'verifyCode']],
            ],
            'empty_tmpl' => ['mock' => ['templateId' => '']],
        ],
    ]);

    // 场景映射
    smoke_true($tm->hasScene('verify_code'), 'hasScene 已注册');
    smoke_true(!$tm->hasScene('nope'), 'hasScene 未注册返回 false');
    smoke_same(['verify_code', 'empty_tmpl'], $tm->getRegisteredScenes(), 'getRegisteredScenes');
    smoke_same(['tencent', 'aliyun'], $tm->getSupportedChannels('verify_code'), 'getSupportedChannels');
    smoke_true($tm->isChannelSupported('verify_code', 'tencent'), 'isChannelSupported');
    $tpl = $tm->getTemplate('verify_code', 'tencent');
    smoke_same('1234567', $tpl['templateId'], 'templateId 映射正确');
    smoke_same(['code', 'minute'], $tpl['paramMap'], 'paramMap 映射正确');

    // 参数适配：索引数组（腾讯风格，按顺序取值转字符串）
    smoke_same(['888', '5'], $tm->adaptParams('tencent', ['code' => 888, 'minute' => 5], 'verify_code'), '索引数组适配');
    // 参数适配：关联数组（阿里风格，targetKey => sourceKey）
    smoke_same(['code' => '888'], $tm->adaptParams('aliyun', ['verifyCode' => 888], 'verify_code'), '关联数组适配');

    // 缺参抛 SmsException
    try {
        $tm->adaptParams('tencent', ['code' => '888'], 'verify_code');
        throw new RuntimeException('缺参未抛异常');
    } catch (SmsException $e) {
        smoke_true(str_contains($e->getMessage(), '模板参数缺失'), '缺参异常消息正确');
    }

    // 场景未注册抛 TemplateNotFoundException
    try {
        $tm->getTemplate('nope', 'tencent');
        throw new RuntimeException('未注册场景未抛异常');
    } catch (TemplateNotFoundException $e) {
        smoke_true(str_contains($e->getMessage(), '未注册'), 'TemplateNotFoundException 消息正确');
    }

    // 渠道未配置该场景抛 SmsException
    try {
        $tm->getTemplate('verify_code', 'huawei');
        throw new RuntimeException('渠道未配置未抛异常');
    } catch (SmsException $e) {
        smoke_true(str_contains($e->getMessage(), '未配置业务场景'), '渠道未配置消息正确');
    }

    // 模板 ID 为空抛 SmsException
    try {
        $tm->getTemplate('empty_tmpl', 'mock');
        throw new RuntimeException('空模板ID未抛异常');
    } catch (SmsException $e) {
        smoke_true(str_contains($e->getMessage(), '模板ID为空'), '空模板ID消息正确');
    }

    // 缓存：首次 getTemplate 写入私有缓存；二次命中返回旧值；clearCache 后读新配置
    $ref = new ReflectionProperty(TemplateManager::class, '_cache');
    $ref->setAccessible(true);
    smoke_true(isset($ref->getValue($tm)['verify_code_tencent']), '缓存已写入 verify_code_tencent');
    $tm->scenes['verify_code']['tencent']['templateId'] = 'CHANGED';
    smoke_same('1234567', $tm->getTemplate('verify_code', 'tencent')['templateId'], '二次调用命中缓存(仍返回旧值)');
    $tm->clearCache();
    smoke_same('CHANGED', $tm->getTemplate('verify_code', 'tencent')['templateId'], 'clearCache 后读取新配置');
});

/* ========== T7 批量群发 ========== */

smoke_check('T7', '批量群发: batch 多手机号返回结果数组，单条失败不中断', function () {
    $sms = make_sms();
    $phones = ['13800138000', '13900139000', '13700137000'];
    $rs = $sms->batch($phones, 'verify_code', ['code' => '1']);

    smoke_same(3, count($rs), '返回 3 条结果');
    foreach ($rs as $i => $r) {
        smoke_true($r instanceof SmsResult, "第{$i}条为 SmsResult");
        smoke_same(true, $r->success, "第{$i}条发送成功");
        smoke_same($phones[$i], $r->phoneNumber, "第{$i}条手机号对应");
    }

    // 混入非法手机号：单条失败记录，不影响其余
    $rs2 = $sms->batch(['13800138000', '123', '13900139000'], 'verify_code', ['code' => '1']);
    smoke_same(3, count($rs2), '含非法号仍返回 3 条');
    smoke_same(true, $rs2[0]->success, '第1条成功');
    smoke_same(false, $rs2[1]->success, '非法号单条失败');
    smoke_true(str_contains((string) $rs2[1]->errorMessage, '手机号格式不正确'), '失败原因正确');
    smoke_same(true, $rs2[2]->success, '第3条不受影响');
});

/* ========== P1: Bug-1 探针（失败路径 duration 恒 0） ========== */

smoke_check('P1', 'Bug-1探针: 全渠道失败时 duration 应汇总各次尝试耗时(修复前恒0→FAIL)', function () {
    $sms = make_sms([
        'defaultChannel' => 'slowfail',
        'channels' => ['slowfail' => ['class' => 'SlowFailDriver']],
        'scenes' => ['probe_scene' => ['slowfail' => ['templateId' => 'TMPL_P']]],
    ]);

    $r = $sms->send('13800138000', 'probe_scene');

    smoke_same(false, $r->success, '发送失败');
    smoke_same(1, count($r->failoverLog), 'failoverLog 1 条');
    smoke_true(!empty($r->errorMessage), 'errorMessage 非空');
    smoke_true($r->duration > 0, 'duration 汇总 > 0 (实际 ' . var_export($r->duration, true) . '; 修复前恒为 0)');
    smoke_true(isset($r->failoverLog[0]['duration']) && $r->failoverLog[0]['duration'] > 0, 'failoverLog[0].duration > 0');
});

/* ========== P2: Bug-2 探针（_pendingChannel 泄漏） ========== */

smoke_check('P2', 'Bug-2探针: 链式 channel() 后 prepare 异常不得泄漏污染下次发送(修复前→FAIL)', function () {
    $sms = make_sms([
        'channels' => [
            'mock' => ['class' => SuccessDriver::class],
            'failch' => ['class' => FailDriver::class],
        ],
        'scenes' => [
            'verify_code' => [
                'mock' => ['templateId' => 'TMPL_M', 'paramMap' => ['code']],
                'failch' => ['templateId' => 'TMPL_F'],
            ],
        ],
    ]);

    // 链式指定 failch + 非法手机号 → prepare 抛异常，pendingChannel 应已被消费清空
    $threw = false;
    try {
        $sms->channel('failch')->send('123', 'verify_code');
    } catch (SmsException $e) {
        $threw = true;
    }
    smoke_true($threw, '非法手机号抛出 SmsException');

    // 下一次普通发送（未链式）应直接走 defaultChannel=mock，不应被残留的 failch 污染
    $r = $sms->send('13800138000', 'verify_code', ['code' => '1']);
    smoke_same(true, $r->success, '发送成功');
    smoke_same('mock', $r->channel, '走默认渠道 mock');
    smoke_same([], $r->failoverLog, '无故障转移记录(修复前会被残留 failch 污染出 1 条)');
});

/* ========== P4: Bug-4 探针（batch 捕获面过窄） ========== */

smoke_check('P4', 'Bug-4探针: batch 遇非 SmsException(渠道缺 class)不得炸断整批(修复前→FAIL)', function () {
    $sms = make_sms([
        'defaultChannel' => 'broken',
        'channels' => ['broken' => ['sign' => 'x']], // 故意缺 class → getDriver 抛 InvalidConfigException
        'scenes' => ['verify_code' => ['broken' => ['templateId' => 'TMPL_B']]],
    ]);

    $rs = $sms->batch(['13800138000', '13900139000'], 'verify_code', ['code' => '1']);

    smoke_same(2, count($rs), '返回 2 条失败结果而非抛异常炸批');
    foreach ($rs as $i => $r) {
        smoke_same(false, $r->success, "第{$i}条标记失败");
        smoke_true(!empty($r->errorMessage), "第{$i}条 errorMessage 非空");
    }
});

/* ========== T8 手机号脱敏（PII 合规） ========== */

smoke_check('T8', '手机号脱敏: maskPhoneNumber 各形态输出正确且长度不变', function () {
    smoke_same('138****1234', Sms::maskPhoneNumber('13812341234'), '国内 11 位');
    smoke_same('+8613*****1234', Sms::maskPhoneNumber('+8613812341234'), '国际 +86 保留国家码');
    smoke_same('123*5678', Sms::maskPhoneNumber('12345678'), '8 位边界');
    smoke_same('*******', Sms::maskPhoneNumber('1234567'), '≤7 位全掩码不泄漏');
    smoke_same('', Sms::maskPhoneNumber(''), '空串安全');
    smoke_same(11, strlen(Sms::maskPhoneNumber('13812341234')), '长度与输入一致（兼容 string(20) 列）');
});

/* ========== T9 入库脱敏（sqlite 真实 DB 验证） ========== */

smoke_check('T9', '入库脱敏: enableLog+maskPhone 时 DB 落库为脱敏号，关闭时明文', function () {
    $dbFile = __DIR__ . '/runtime/sms_mask.sqlite';
    @unlink($dbFile);
    $db = new yii\db\Connection(['dsn' => 'sqlite:' . $dbFile]);
    $db->open();
    Yii::$app->set('db', $db);

    // 跑真实 migration 建表（带前缀）
    $migration = new m261218_000000_create_sms_log_table(['db' => $db, 'tablePrefix' => 'byte']);
    $migration->safeUp();

    // 默认 maskPhone=true → 脱敏入库
    $sms = make_sms(['enableLog' => true, 'tablePrefix' => 'byte']);
    $result = $sms->send('13812341234', 'verify_code', ['code' => '8888']);
    smoke_true($result->success, '发送成功');

    $row = $db->createCommand('SELECT phone_number FROM byte_sms_log WHERE message_id = :mid')
        ->bindValue(':mid', $result->messageId)->queryOne();
    smoke_true($row !== false, '日志已写入 byte_sms_log');
    smoke_same('138****1234', $row['phone_number'], 'DB 中手机号已脱敏');

    // 显式 maskPhone=false → 明文（业务自担合规责任）
    $sms2 = make_sms(['enableLog' => true, 'tablePrefix' => 'byte', 'maskPhone' => false]);
    $r2 = $sms2->send('13912345678', 'verify_code', ['code' => '9999']);
    $row2 = $db->createCommand('SELECT phone_number FROM byte_sms_log WHERE message_id = :mid')
        ->bindValue(':mid', $r2->messageId)->queryOne();
    smoke_same('13912345678', $row2['phone_number'], 'maskPhone=false 时明文入库');

    $db->close();
    Yii::$app->set('db', null);
    @unlink($dbFile);
});

/* ========== T10 migration 表名确定性解析 ========== */

smoke_check('T10', 'migration 表名: 不依赖运行时组件，up/down 目标一致，属性前缀优先', function () {
    $dbFile = __DIR__ . '/runtime/sms_mig.sqlite';
    @unlink($dbFile);
    $db = new yii\db\Connection(['dsn' => 'sqlite:' . $dbFile]);
    $db->open();

    // 场景1：迁移自身属性前缀生效（即使 sms 组件未配置/未实例化）
    $m1 = new m261218_000000_create_sms_log_table(['db' => $db, 'tablePrefix' => 'app1']);
    $m1->safeUp();
    smoke_true($db->getTableSchema('app1_sms_log') !== null, '属性前缀建表 app1_sms_log');
    $m1->safeDown();
    smoke_true($db->getTableSchema('app1_sms_log', true) === null, 'safeDown 删除同一张表（up/down 一致）');

    // 场景2：无前缀回退 sms_log
    $m2 = new m261218_000000_create_sms_log_table(['db' => $db]);
    $m2->safeUp();
    smoke_true($db->getTableSchema('sms_log') !== null, '无前缀回退 sms_log');
    $m2->safeDown();

    // 场景3：组件已配置时，迁移属性前缀仍优先（确定性：不随运行环境漂移）
    Yii::$app->set('sms', make_sms(['tablePrefix' => 'comp']));
    $m3 = new m261218_000000_create_sms_log_table(['db' => $db, 'tablePrefix' => 'prop']);
    $m3->safeUp();
    smoke_true($db->getTableSchema('prop_sms_log') !== null, '迁移属性前缀优先于组件配置');
    $m3->safeDown();
    Yii::$app->set('sms', null);

    $db->close();
    @unlink($dbFile);
});

/* ========== T11 templateId 传递（P5 防回归：空模板ID bug） ========== */

smoke_check('T11', 'templateId 传递: 驱动收到的 context[templateId] 必须是配置值而非空串', function () {
    // 背景：旧版 sendWithFailover() 从不写入 context['templateId']，
    // 四个厂商驱动 extractTemplateId() 取到空串 → 腾讯报 TemplateUnapprovedOrNotExist、
    // 阿里报 400/isv.SMS_TEMPLATE_ILLEGAL（真实生产问题复盘）
    $sms = make_sms([
        'defaultChannel' => 'mock',
        'scenes' => [
            'verify_code' => [
                'mock' => ['templateId' => 'TMPL_MOCK_1', 'paramMap' => ['code']],
            ],
        ],
    ]);

    SuccessDriver::$lastContext = [];
    $r = $sms->send('13800138000', 'verify_code', ['code' => '654321']);

    smoke_true($r->success, '发送成功');
    smoke_same('TMPL_MOCK_1', SuccessDriver::$lastContext['templateId'] ?? '(未传递)', '驱动收到配置的 templateId');
});

smoke_check('T11b', 'templateId 传递: 故障转移后备用渠道也拿到自己的 templateId', function () {
    $sms = make_sms([
        'defaultChannel' => 'fail',
        'channels' => [
            'fail' => ['class' => FailDriver::class],
            'mock' => ['class' => SuccessDriver::class],
        ],
        'scenes' => [
            'verify_code' => [
                'fail' => ['templateId' => 'TMPL_FAIL_9'],
                'mock' => ['templateId' => 'TMPL_MOCK_2', 'paramMap' => ['code']],
            ],
        ],
    ]);

    SuccessDriver::$lastContext = [];
    $r = $sms->send('13800138000', 'verify_code', ['code' => '111111']);

    smoke_true($r->success, '故障转移后发送成功');
    smoke_same('mock', $r->channel, '实际渠道为 mock');
    smoke_same('TMPL_MOCK_2', SuccessDriver::$lastContext['templateId'] ?? '(未传递)', '备用渠道拿到自己的 templateId 而非 fail 渠道的');
});

/* ========== T12 fullContent 真实文案渲染 ========== */

smoke_check('T12', 'fullContent 渲染: 场景配置 content 模板 → 真实文案 + 参数替换 + 签名前缀', function () {
    $sms = make_sms([
        'defaultChannel' => 'mock',
        'scenes' => [
            'verify_code' => [
                'content' => '您的动态验证码为：{code}，为了保障您的账户安全，请勿向他人泄漏验证码信息！',
                'mock' => ['templateId' => 'TMPL_MOCK_1', 'paramMap' => ['code']],
            ],
        ],
    ]);

    $r = $sms->send('13800138000', 'verify_code', ['code' => '123456']);
    smoke_true($r->success, '发送成功');
    smoke_same(
        '【测试签名】您的动态验证码为：123456，为了保障您的账户安全，请勿向他人泄漏验证码信息！',
        $r->fullContent,
        'fullContent 为渲染后的完整短信文案（真实文案用例）'
    );
});

smoke_check('T12b', 'fullContent 渲染: 渠道级 content 覆盖场景级；未配置时回退调试拼接', function () {
    $sms = make_sms([
        'defaultChannel' => 'mock',
        'scenes' => [
            'verify_code' => [
                'content' => '场景级共享文案 {code}',
                'mock' => ['templateId' => 'TMPL_M', 'paramMap' => ['code'], 'content' => '渠道级专属文案 {code}'],
            ],
            'notice' => [
                'mock' => ['templateId' => 'TMPL_N'],
            ],
        ],
    ]);

    $r1 = $sms->send('13800138000', 'verify_code', ['code' => '9999']);
    smoke_same('【测试签名】渠道级专属文案 9999', $r1->fullContent, '渠道级 content 优先于场景级');

    $r2 = $sms->send('13800138000', 'notice');
    smoke_true(strpos($r2->fullContent, '模板场景:notice') !== false, '未配置 content 时回退调试拼接格式（向后兼容）');
});

/* ========== T13 渠道级签名内联配置 + 故障转移重解析 ========== */

smoke_check('T13', '渠道级签名: channels[x][sign] 内联配置生效 + 故障转移按目标渠道重解析签名', function () {
    // 生产场景复现：channels 内联 sign（README 文档化写法）必须参与签名解析，
    // 且故障转移到备用渠道时用备用渠道自己的签名（不是主渠道的）
    $sms = make_sms([
        'defaultSign' => '全局默认签名',
        'defaultChannel' => 'fail',
        'channels' => [
            'fail' => ['class' => FailDriver::class, 'sign' => '失败渠道签名'],
            'mock' => ['class' => SuccessDriver::class, 'sign' => '成功渠道签名'],
        ],
        'scenes' => [
            'verify_code' => [
                'content' => '验证码{code}',
                'fail' => ['templateId' => 'TMPL_F'],
                'mock' => ['templateId' => 'TMPL_M'],
            ],
        ],
    ]);

    // 内联 sign 已并入签名解析（旧版是死配置）
    smoke_same('成功渠道签名', $sms->getTemplateManager()->resolveSign(null, 'mock', 'verify_code'), 'channels[mock][sign] 内联配置生效');

    // 场景级 content 不得被当成渠道（v1.2.0 回归：误当渠道会中断故障转移链）
    $supported = $sms->getTemplateManager()->getSupportedChannels('verify_code');
    smoke_true(!in_array('content', $supported, true), 'getSupportedChannels 不含 content 幽灵渠道');
    smoke_same(['fail', 'mock'], array_values($supported), '可用渠道仅为真实渠道配置');

    // 故障转移：fail 必失败 → mock 成功，签名/文案都用 mock 渠道自己的
    $r = $sms->send('13800138000', 'verify_code', ['code' => '8888']);
    smoke_true($r->success, '故障转移后发送成功');
    smoke_same('mock', $r->channel, '实际渠道为 mock');
    smoke_same('成功渠道签名', $r->sign, '结果签名 = 目标渠道签名（非主渠道/非 defaultSign）');
    smoke_same('【成功渠道签名】验证码8888', $r->fullContent, '文案【签名】前缀同步为目标渠道签名');
});

/* ========== T14 toArray 字段完整性 ========== */

smoke_check('T14', 'toArray 完整性: params/requestId/providerErrorMessage 不丢（实测发现缺失）', function () {
    $sms = make_sms();
    $r = $sms->send('13800138000', 'verify_code', ['code' => '123456', 'duration' => '5']);
    smoke_true($r->success, '发送成功');

    $arr = $r->toArray();
    smoke_true(array_key_exists('params', $arr), 'toArray 含 params 字段');
    smoke_same(['code' => '123456', 'duration' => '5'], $arr['params'], 'params 为原始命名参数（非厂商适配后的格式）');
    smoke_true(array_key_exists('requestId', $arr), 'toArray 含 requestId（厂商工单排查用）');
    smoke_true(array_key_exists('providerErrorMessage', $arr), 'toArray 含 providerErrorMessage');
});

/* ========== 汇总 ========== */

echo "\n==== 汇总 ====\n";
$pass = 0;
$fail = 0;
foreach ($GLOBALS['SMOKE_RESULTS'] as $row) {
    if ($row['status'] === 'PASS') {
        $pass++;
    } else {
        $fail++;
        echo "  FAIL {$row['id']} {$row['name']}\n       {$row['detail']}\n";
    }
}
echo '合计: ' . count($GLOBALS['SMOKE_RESULTS']) . " 项 | PASS: {$pass} | FAIL: {$fail}\n";

// 刷盘日志（P1 全失败会触发 Yii::error → FileTarget 落盘 runtime/logs/app.log）
Yii::$app->log->logger->flush(true);
$logFile = __DIR__ . '/runtime/logs/app.log';
if (is_file($logFile)) {
    echo "日志落盘: {$logFile} (" . filesize($logFile) . " bytes)\n";
}

exit($fail > 0 ? 1 : 0);
