<?php
/**
 * 模板管理器
 *
 * 负责场景化模板映射、参数格式适配、签名多级兜底、模板缓存。
 *
 * 核心职责：
 * 1. 根据业务场景获取各厂商的模板ID
 * 2. 自动适配参数格式（阿里云关联数组 / 腾讯云索引数组）
 * 3. 签名多级兜底：调用参数 > 组件配置 > 场景配置 > 厂商配置
 * 4. 模板映射结果缓存，避免重复查配置
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms;

use yii\base\Component;
use zhangzhangzui\yii2sms\exceptions\TemplateNotFoundException;
use zhangzhangzui\yii2sms\exceptions\SmsException;

class TemplateManager extends Component
{
    /**
     * @var array 场景模板映射配置
     *
     * 格式：
     * [
     *     'verify_code' => [
     *         'tencent' => ['templateId' => '1234567', 'paramMap' => ['code']],
     *         'aliyun'  => ['templateId' => 'SMS_001', 'paramMap' => ['code' => 'code']],
     *     ],
     * ]
     */
    public $scenes = [];

    /**
     * @var string 组件级默认签名
     */
    public $defaultSign = '';

    /**
     * @var array 各厂商级签名配置
     *
     * 格式：['tencent' => 'YourSign', 'aliyun' => 'YourSign']
     */
    public $channelSigns = [];

    /**
     * @var array 场景级签名配置
     *
     * 格式：['verify_code' => 'YourSign']
     */
    public $sceneSigns = [];

    /**
     * @var array 模板缓存（场景+渠道 → 模板配置）
     */
    private $_cache = [];

    /**
     * 获取指定场景在指定渠道的模板配置
     *
     * @param string $scene 业务场景
     * @param string $channel 渠道
     * @return array ['templateId' => '', 'paramMap' => []]
     * @throws TemplateNotFoundException 场景未注册
     * @throws SmsException 该渠道未配置此场景
     */
    public function getTemplate(string $scene, string $channel): array
    {
        $cacheKey = "{$scene}_{$channel}";

        // 先查缓存
        if (isset($this->_cache[$cacheKey])) {
            return $this->_cache[$cacheKey];
        }

        // 检查场景是否注册
        if (!isset($this->scenes[$scene])) {
            throw new TemplateNotFoundException(
                "业务场景 [{$scene}] 未注册，请先在配置中注册",
                null,
                ['scene' => $scene, 'availableScenes' => array_keys($this->scenes)]
            );
        }

        $sceneConfig = $this->scenes[$scene];

        // 检查该渠道是否配置了此场景
        if (!isset($sceneConfig[$channel])) {
            throw new SmsException(
                "渠道 [{$channel}] 未配置业务场景 [{$scene}] 的模板",
                $channel,
                ['scene' => $scene, 'availableChannels' => array_keys($sceneConfig)]
            );
        }

        $templateConfig = $sceneConfig[$channel];

        // 校验必要字段
        if (empty($templateConfig['templateId'])) {
            throw new SmsException(
                "渠道 [{$channel}] 场景 [{$scene}] 的模板ID为空",
                $channel
            );
        }

        // 缓存结果
        $this->_cache[$cacheKey] = [
            'templateId' => $templateConfig['templateId'],
            'paramMap' => $templateConfig['paramMap'] ?? [],
        ];

        return $this->_cache[$cacheKey];
    }

    /**
     * 适配参数格式
     *
     * 不同厂商对参数格式要求不同：
     * - 阿里云：关联数组 ['code' => '123456']
     * - 腾讯云：索引数组 ['123456']
     *
     * 通过 paramMap 配置自动转换。
     *
     * @param string $channel 渠道
     * @param array $params 原始参数（业务层传入的键值对）
     * @param string $scene 场景
     * @return array 适配后的参数
     */
    public function adaptParams(string $channel, array $params, string $scene): array
    {
        $template = $this->getTemplate($scene, $channel);
        $paramMap = $template['paramMap'];

        // 没有 paramMap 配置，直接返回原始参数
        if (empty($paramMap)) {
            return $params;
        }

        // 检查 paramMap 是索引数组（腾讯云风格）还是关联数组（阿里云风格）
        if ($this->isIndexedArray($paramMap)) {
            // 索引数组：按顺序从 params 中取值
            $adapted = [];
            foreach ($paramMap as $key) {
                if (!isset($params[$key])) {
                    throw new SmsException(
                        "模板参数缺失：场景 [{$scene}] 需要参数 [{$key}]",
                        $channel,
                        ['scene' => $scene, 'requiredParams' => $paramMap, 'providedParams' => array_keys($params)]
                    );
                }
                $adapted[] = (string) $params[$key];
            }
            return $adapted;
        }

        // 关联数组：按键映射
        $adapted = [];
        foreach ($paramMap as $targetKey => $sourceKey) {
            if (!isset($params[$sourceKey])) {
                throw new SmsException(
                    "模板参数缺失：场景 [{$scene}] 需要参数 [{$sourceKey}]",
                    $channel,
                    ['scene' => $scene, 'requiredParams' => array_values($paramMap), 'providedParams' => array_keys($params)]
                );
            }
            $adapted[$targetKey] = (string) $params[$sourceKey];
        }
        return $adapted;
    }

    /**
     * 获取短信签名（多级兜底）
     *
     * 优先级：调用参数 > 组件配置 > 场景配置 > 厂商配置
     *
     * @param string|null $callSign 调用时传入的签名
     * @param string $channel 渠道
     * @param string|null $scene 场景
     * @return string
     */
    public function resolveSign(?string $callSign, string $channel, ?string $scene = null): string
    {
        // 1. 调用参数传入的签名
        if (!empty($callSign)) {
            return $callSign;
        }

        // 2. 组件级默认签名
        if (!empty($this->defaultSign)) {
            return $this->defaultSign;
        }

        // 3. 场景级签名
        if ($scene && isset($this->sceneSigns[$scene])) {
            return $this->sceneSigns[$scene];
        }

        // 4. 厂商级签名
        if (isset($this->channelSigns[$channel])) {
            return $this->channelSigns[$channel];
        }

        return '';
    }

    /**
     * 获取所有已注册的场景列表
     *
     * @return array
     */
    public function getRegisteredScenes(): array
    {
        return array_keys($this->scenes);
    }

    /**
     * 检查场景是否已注册
     *
     * @param string $scene
     * @return bool
     */
    public function hasScene(string $scene): bool
    {
        return isset($this->scenes[$scene]);
    }

    /**
     * 检查指定渠道是否支持指定场景
     *
     * @param string $scene
     * @param string $channel
     * @return bool
     */
    public function isChannelSupported(string $scene, string $channel): bool
    {
        return isset($this->scenes[$scene][$channel]);
    }

    /**
     * 获取指定场景支持的所有渠道
     *
     * @param string $scene
     * @return array
     */
    public function getSupportedChannels(string $scene): array
    {
        if (!isset($this->scenes[$scene])) {
            return [];
        }
        return array_keys($this->scenes[$scene]);
    }

    /**
     * 清空模板缓存
     */
    public function clearCache(): void
    {
        $this->_cache = [];
    }

    /**
     * 判断是否为索引数组（连续数字键从0开始）
     *
     * @param array $arr
     * @return bool
     */
    private function isIndexedArray(array $arr): bool
    {
        if (empty($arr)) {
            return false;
        }
        return array_keys($arr) === range(0, count($arr) - 1);
    }
}
