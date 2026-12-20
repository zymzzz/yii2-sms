<?php

/**
 * 腾讯云 TC3-HMAC-SHA256 签名离线验证
 *
 * 红线：全程 MockTransport，绝不发起真实 HTTP 请求、绝不调用真实腾讯云 API。
 *
 * 测试向量来源：腾讯云官方文档《签名方法 v3》（现行版）
 * https://cloud.tencent.com/document/api/213/30654
 *   - 凭证（文档现行脱敏字面量）：
 *       SecretId  = 'AKID' + 32 个 '*'（共 36 字符）
 *       SecretKey = 32 个 '*'
 *     实测：HMAC('TC3'+SecretKey字面量, '2019-02-25') == 文档公布 secretDate da98fb70…，
 *     即现行文档的全部期望值就是用脱敏字面量本身重算的，可全链路端到端断言。
 *     注意：旧版明文示例 Gu5t9xGARNpq86cd98joQYCN3EXAMPLE 推不出现行期望值
 *     （其 secretDate=d1308c81… ≠ da98fb70…），不可用于本向量。
 *   - timestamp : 1551113065 / date 2019-02-25 / service cvm / action DescribeInstances
 *   - payload   : {"Limit": 1, "Filters": [{"Values": ["\u672a\u547d\u540d"], "Name": "instance-name"}]}
 *   - 官方期望值：
 *       hashedPayload            = 35e9c5b0e3ae67532d3c9f17ead6c90222632e5b1ff7f6e89887f1398934f064
 *       hashedCanonicalRequest   = 7019a55be8395899b900fb5564e4200d984910f34794a27cb3fb7d10ff6a1e84
 *       secretDate               = da98fb70dcf6b112dc21038d1eeeb3a95c74b4dcb12c1131f864f6066bd02be0
 *       secretService            = 8d70cbefb03939f929db64d32dc2ba89b1095620119fe3e050e2b18c5bd2752f
 *       secretSigning            = b596b923aad85185e2d1f6659d2a062e0a86731226e021e61bfe06f7ed05f5af
 *       signature                = 10b1a37a7301a02ca19a647ad722d5e43b4b3cff309d421d85b46093f6ab6c4f
 *
 * 验证策略：全部断言直接走真实驱动代码（buildTc3Signature/tc3SigningKey/tc3Sign），
 * 无种子注入、无旁路实现；另用 MockTransport 断言实际发送 body/Content-Type 与签名
 * 输入字节级一致（回归本 bug 的两个坑：坑1 JSON 重编码、坑2 Content-Type 被 formatter 覆盖）。
 *
 * @author 阿枢
 */

require __DIR__ . '/bootstrap.php';

use yii\httpclient\Client;
use yii\httpclient\MockTransport;
use zhangzhangzui\yii2sms\drivers\TencentSmsDriver;

$pass = 0;
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  [PASS] {$name}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? "\n         {$detail}" : '') . "\n";
    }
}

// ---------------------------------------------------------------------------
// 官方测试向量常量（文档现行脱敏字面量，见文件头说明）
// ---------------------------------------------------------------------------
const OFFICIAL_SECRET_ID        = 'AKID********************************'; // AKID + 32 '*'
const OFFICIAL_SECRET_KEY       = '********************************';     // 32 '*'
const OFFICIAL_TIMESTAMP        = 1551113065;
const OFFICIAL_DATE             = '2019-02-25';
const OFFICIAL_SERVICE          = 'cvm';
const OFFICIAL_HOST             = 'cvm.tencentcloudapi.com';
const OFFICIAL_ACTION           = 'DescribeInstances';
// 官方 payload（含 \u 转义的“未命名”，字节级照抄文档）
const OFFICIAL_PAYLOAD          = '{"Limit": 1, "Filters": [{"Values": ["\u672a\u547d\u540d"], "Name": "instance-name"}]}';
const OFFICIAL_HASHED_PAYLOAD   = '35e9c5b0e3ae67532d3c9f17ead6c90222632e5b1ff7f6e89887f1398934f064';
const OFFICIAL_HASHED_CANONICAL = '7019a55be8395899b900fb5564e4200d984910f34794a27cb3fb7d10ff6a1e84';
const OFFICIAL_SECRET_DATE_HEX  = 'da98fb70dcf6b112dc21038d1eeeb3a95c74b4dcb12c1131f864f6066bd02be0';
const OFFICIAL_SECRET_SERVICE_HEX = '8d70cbefb03939f929db64d32dc2ba89b1095620119fe3e050e2b18c5bd2752f';
const OFFICIAL_SECRET_SIGNING_HEX = 'b596b923aad85185e2d1f6659d2a062e0a86731226e021e61bfe06f7ed05f5af';
const OFFICIAL_SIGNATURE        = '10b1a37a7301a02ca19a647ad722d5e43b4b3cff309d421d85b46093f6ab6c4f';

echo "=== 腾讯云 TC3 签名离线验证（MockTransport，零真实请求） ===\n\n";

// ---------------------------------------------------------------------------
// 向量驱动：host/service 切到官方示例（cvm），签名逻辑与生产完全同一份代码
// ---------------------------------------------------------------------------
$vectorDriver = new TencentSmsDriver([
    'secretId'  => OFFICIAL_SECRET_ID,
    'secretKey' => OFFICIAL_SECRET_KEY,
    'appId'     => '1400000000',
    'host'      => OFFICIAL_HOST,
    'service'   => OFFICIAL_SERVICE,
    'region'    => 'ap-guangzhou',
]);

// buildTc3Signature/tc3SigningKey 为 protected，统一用 Reflection 调用（避免 Component::__call 拦截）
function callBuildTc3Signature(TencentSmsDriver $driver, string $action, string $payload, int $timestamp): array
{
    $m = new ReflectionMethod($driver, 'buildTc3Signature');
    $m->setAccessible(true);
    return $m->invoke($driver, $action, $payload, $timestamp);
}

$signed = callBuildTc3Signature($vectorDriver, OFFICIAL_ACTION, OFFICIAL_PAYLOAD, OFFICIAL_TIMESTAMP);

echo "[1] 步骤1：规范请求串\n";
check(
    'hashedPayload == 官方 35e9c5b0…',
    str_contains($signed['canonicalRequest'], OFFICIAL_HASHED_PAYLOAD),
    'canonicalRequest 末行: ' . substr($signed['canonicalRequest'], -64)
);
$expectedCanonical = "POST\n/\n\n"
    . "content-type:application/json; charset=utf-8\n"
    . "host:cvm.tencentcloudapi.com\n"
    . "x-tc-action:describeinstances\n"
    . "\ncontent-type;host;x-tc-action\n"
    . OFFICIAL_HASHED_PAYLOAD;
check(
    'canonicalRequest 逐字节 == 官方拼接结果',
    $signed['canonicalRequest'] === $expectedCanonical,
    var_export($signed['canonicalRequest'], true)
);
check(
    'hash(canonicalRequest) == 官方 7019a55b…',
    hash('SHA256', $signed['canonicalRequest']) === OFFICIAL_HASHED_CANONICAL
);

echo "\n[2] 步骤2：待签名字符串 + credentialScope\n";
check(
    'credentialScope == 2019-02-25/cvm/tc3_request（UTC 日期换算正确）',
    $signed['credentialScope'] === '2019-02-25/cvm/tc3_request',
    $signed['credentialScope']
);
$expectedStringToSign = "TC3-HMAC-SHA256\n1551113065\n2019-02-25/cvm/tc3_request\n" . OFFICIAL_HASHED_CANONICAL;
check(
    'stringToSign 逐字节 == 官方',
    $signed['stringToSign'] === $expectedStringToSign,
    var_export($signed['stringToSign'], true)
);

echo "\n[3] 步骤3：密钥派生链 + 最终签名（真实驱动代码，脱敏字面量凭证，零注入）\n";
$mKey = new ReflectionMethod($vectorDriver, 'tc3SigningKey');
$mKey->setAccessible(true);
$signingKey = $mKey->invoke($vectorDriver, OFFICIAL_DATE, OFFICIAL_SERVICE);
check(
    'tc3SigningKey 输出 == 官方 secretSigning b596b923…',
    bin2hex($signingKey) === OFFICIAL_SECRET_SIGNING_HEX,
    bin2hex($signingKey)
);
// 派生链中间值独立交叉核对（同式重算，验证与文档公布的 secretDate/secretService 一致）
$xdSecretDate = hash_hmac('SHA256', OFFICIAL_DATE, 'TC3' . OFFICIAL_SECRET_KEY, true);
check(
    'secretDate == 官方 da98fb70…',
    bin2hex($xdSecretDate) === OFFICIAL_SECRET_DATE_HEX,
    bin2hex($xdSecretDate)
);
$xdSecretService = hash_hmac('SHA256', OFFICIAL_SERVICE, $xdSecretDate, true);
check(
    'secretService == 官方 8d70cbef…',
    bin2hex($xdSecretService) === OFFICIAL_SECRET_SERVICE_HEX,
    bin2hex($xdSecretService)
);
check(
    'signature == 官方 10b1a37a7301a02ca19a647ad722d5e43b4b3cff309d421d85b46093f6ab6c4f',
    $signed['signature'] === OFFICIAL_SIGNATURE,
    $signed['signature']
);

echo "\n[4] 步骤4：Authorization 格式\n";
$expectedAuth = 'TC3-HMAC-SHA256 Credential=' . OFFICIAL_SECRET_ID
    . '/2019-02-25/cvm/tc3_request, SignedHeaders=content-type;host;x-tc-action, Signature='
    . OFFICIAL_SIGNATURE;
check(
    'Authorization 逐字节 == 官方',
    $signed['authorization'] === $expectedAuth,
    $signed['authorization']
);

echo "\n[5] 发送链路字节级一致性（回归两个坑：JSON 重编码 + Content-Type 覆盖）\n";
$params = [
    'SmsSdkAppId'    => '1400000000',
    'SignName'       => '未命名科技',
    'TemplateId'     => '1234567',
    'PhoneNumberSet' => ['+8613800138000'],
    'TemplateParamSet' => ['张三', '5678'],
];
$payload = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

// 坑1病理复现：旧链路把数组交给 FORMAT_JSON，JsonFormatter 以 encodeOptions=0 重编码
// （中文 → \uXXXX），body 字节 ≠ 签名 payload
$oldBody = yii\helpers\Json::encode(json_decode($payload, true), 0);
check(
    '（坑1病理复现）旧链路重编码 body ≠ 签名 payload → hashedPayload 必然不匹配',
    $oldBody !== $payload && hash('SHA256', $oldBody) !== hash('SHA256', $payload),
    "old=" . $oldBody . "\n         sign=" . $payload
);

// 坑2病理复现：旧链路 JsonFormatter::format() 首行 set('Content-Type', 'application/json; charset=UTF-8')
// 覆盖式改写驱动手动传的小写 charset=utf-8，与 canonicalHeaders 签名值不一致
$fmtClient = new Client(['requestConfig' => ['format' => Client::FORMAT_JSON]]);
$fmtReq = $fmtClient->post(
    'https://example.invalid',
    json_decode($payload, true),
    ['Content-Type' => 'application/json; charset=utf-8']
);
$fmtReq->prepare();
$fmtCt = (string) $fmtReq->getHeaders()->get('content-type');
check(
    '（坑2病理复现）JsonFormatter 覆盖 Content-Type 为 charset=UTF-8 ≠ canonical 小写 utf-8',
    $fmtCt === 'application/json; charset=UTF-8' && $fmtCt !== 'application/json; charset=utf-8',
    $fmtCt
);

// 修复后链路：postRaw + MockTransport，捕获实际发出的请求
$transport = new MockTransport();
$mockDriver = new class ([
    'secretId'  => OFFICIAL_SECRET_ID,
    'secretKey' => 'FAKE_OFFLINE_KEY',
    'appId'     => '1400000000',
]) extends TencentSmsDriver {
    public MockTransport $mockTransport;
    protected function getHttpClient(): Client
    {
        return new Client([
            'transport' => $this->mockTransport,
            'requestConfig' => [
                'format' => Client::FORMAT_JSON,
                'options' => ['timeout' => 1, 'connectTimeout' => 1],
            ],
        ]);
    }
};
$mockDriver->mockTransport = $transport;
$transport->appendResponse(
    (new Client())->createResponse(
        json_encode(['Response' => ['SendStatusSet' => [['Code' => 'Ok', 'SerialNo' => 'mock-1']], 'RequestId' => 'mock-req-1']]),
        ['HTTP/1.1 200 OK', 'Content-Type: application/json']
    )
);

$rm = new ReflectionMethod(TencentSmsDriver::class, 'requestApi');
$rm->setAccessible(true);
$response = $rm->invoke($mockDriver, 'SendSms', $params);

$captured = $transport->flushRequests();
check('MockTransport 捕获到 1 个请求（未走真实网络）', count($captured) === 1);
if (count($captured) === 1) {
    $req = $captured[0];
    $req->prepare(); // 真实 transport 发送前同样会调 prepare()
    $sentBody = $req->getContent();
    check(
        '修复后：实际发送 body 与签名 payload 字节级一致（坑1已堵）',
        $sentBody === $payload,
        "sent={$sentBody}\n         sign={$payload}"
    );
    check(
        'hash(实际发送 body) == 签名 hashedPayload（服务端重算必然通过）',
        hash('SHA256', (string) $sentBody) === hash('SHA256', $payload)
    );
    $ctLines = array_values(array_filter(
        $req->composeHeaderLines(),
        fn($l) => stripos($l, 'content-type:') === 0
    ));
    check(
        '修复后：Content-Type 实际发出值唯一且逐字节 == canonical 小写 utf-8（坑2已堵）',
        $ctLines === ['Content-Type: application/json; charset=utf-8'],
        implode(' | ', $ctLines)
    );
    // 全链路回验：用捕获的 body+timestamp 重算签名，应与实际发出的 Authorization 逐字节一致
    $ts = (int) $req->getHeaders()->get('x-tc-timestamp');
    $resigned = callBuildTc3Signature($mockDriver, 'SendSms', (string) $sentBody, $ts);
    $sentAuth = (string) $req->getHeaders()->get('authorization');
    check(
        '端到端回验：对捕获的 body+timestamp 重算 Authorization 与实际发出值一致',
        $resigned['authorization'] === $sentAuth,
        "recomputed={$resigned['authorization']}\n         sent={$sentAuth}"
    );
    check('响应解析正常（SendStatusSet Code=Ok）', ($response['SendStatusSet'][0]['Code'] ?? '') === 'Ok');
}

echo "\n=== 结果：{$pass} passed, {$fail} failed ===\n";
exit($fail === 0 ? 0 : 1);
