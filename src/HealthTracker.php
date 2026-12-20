<?php

/**
 * 厂商健康度统计
 *
 * 记录每个短信厂商的成功率、平均响应时间、总发送量等指标。
 * 故障转移时优先选择健康度高的厂商，而非固定顺序。
 *
 * 基于 Yii 缓存组件存储，不依赖数据库。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms;

use yii\base\Component;
use yii\caching\CacheInterface;

class HealthTracker extends Component
{
    /**
     * @var string 缓存组件ID（默认为 Yii::$app->cache）
     */
    public $cacheComponent = 'cache';

    /**
     * @var int 健康度数据过期时间（秒），默认24小时
     */
    public $ttl = 86400;

    /**
     * @var int 滑动窗口大小（最近N次发送作为统计样本）
     */
    public $windowSize = 100;

    /**
     * @var string 缓存键前缀
     */
    private $_keyPrefix = 'yii2_sms_health_';

    /**
     * 记录一次发送结果
     *
     * @param string $channel 厂商渠道
     * @param bool $success 是否成功
     * @param float $duration 耗时（秒）
     */
    public function record(string $channel, bool $success, float $duration): void
    {
        $data = $this->getHealthData($channel);

        // 更新总计数
        $data['total']++;
        if ($success) {
            $data['success']++;
        } else {
            $data['fail']++;
        }

        // 更新滑动窗口（用于计算近期成功率）
        $data['window'][] = [
            'success' => $success,
            'duration' => $duration,
            'time' => time(),
        ];

        // 窗口大小限制
        if (count($data['window']) > $this->windowSize) {
            $data['window'] = array_slice($data['window'], -$this->windowSize);
        }

        // 更新平均响应时间
        $durations = array_column($data['window'], 'duration');
        $data['avgDuration'] = count($durations) > 0 ? array_sum($durations) / count($durations) : 0;

        // 更新最后活动时间
        $data['lastActivity'] = time();

        $this->saveHealthData($channel, $data);
    }

    /**
     * 获取厂商健康度评分
     *
     * 综合考量：近期成功率（权重70%）+ 平均响应时间（权重30%）
     * 评分范围：0-100
     *
     * @param string $channel 厂商渠道
     * @return float 健康度评分
     */
    public function getScore(string $channel): float
    {
        $data = $this->getHealthData($channel);

        // 没有数据时返回满分（新厂商优先尝试）
        if ($data['total'] === 0) {
            return 100.0;
        }

        // 近期成功率（基于滑动窗口）
        $windowSuccess = 0;
        $windowTotal = count($data['window']);
        foreach ($data['window'] as $record) {
            if ($record['success']) {
                $windowSuccess++;
            }
        }
        $successRate = $windowTotal > 0 ? ($windowSuccess / $windowTotal) * 100 : 0;

        // 响应时间评分（2秒以内满分，每多1秒扣10分）
        $durationScore = max(0, 100 - max(0, ($data['avgDuration'] - 2)) * 10);

        // 综合评分
        return round($successRate * 0.7 + $durationScore * 0.3, 2);
    }

    /**
     * 按健康度排序渠道列表
     *
     * @param array $channels 渠道标识数组
     * @return array 排序后的渠道数组（健康度高的在前）
     */
    public function sortByHealth(array $channels): array
    {
        $scores = [];
        foreach ($channels as $channel) {
            $scores[$channel] = $this->getScore($channel);
        }

        // 按评分降序排列
        arsort($scores);

        return array_keys($scores);
    }

    /**
     * 获取厂商健康度详情
     *
     * @param string $channel
     * @return array
     */
    public function getHealth(string $channel): array
    {
        $data = $this->getHealthData($channel);

        $windowTotal = count($data['window']);
        $windowSuccess = 0;
        foreach ($data['window'] as $record) {
            if ($record['success']) {
                $windowSuccess++;
            }
        }

        return [
            'channel' => $channel,
            'score' => $this->getScore($channel),
            'total' => $data['total'],
            'success' => $data['success'],
            'fail' => $data['fail'],
            'successRate' => $data['total'] > 0 ? round($data['success'] / $data['total'] * 100, 2) : 0,
            'recentSuccessRate' => $windowTotal > 0 ? round($windowSuccess / $windowTotal * 100, 2) : 0,
            'avgDuration' => round($data['avgDuration'], 3),
            'windowSize' => $windowTotal,
            'lastActivity' => $data['lastActivity'] ? date('Y-m-d H:i:s', $data['lastActivity']) : null,
        ];
    }

    /**
     * 获取所有厂商健康度概览
     *
     * @param array $channels 所有已配置的渠道
     * @return array
     */
    public function getOverview(array $channels): array
    {
        $overview = [];
        foreach ($channels as $channel) {
            $overview[$channel] = $this->getHealth($channel);
        }

        // 按评分降序排列
        uasort($overview, function ($a, $b) {
            return $b['score'] <=> $a['score'];
        });

        return $overview;
    }

    /**
     * 重置指定厂商的健康度数据
     *
     * @param string $channel
     */
    public function reset(string $channel): void
    {
        $cache = $this->getCache();
        if ($cache) {
            $cache->delete($this->_keyPrefix . $channel);
        }
    }

    /**
     * 重置所有厂商的健康度数据
     *
     * @param array $channels
     */
    public function resetAll(array $channels): void
    {
        foreach ($channels as $channel) {
            $this->reset($channel);
        }
    }

    /**
     * 获取健康度数据
     *
     * @param string $channel
     * @return array
     */
    private function getHealthData(string $channel): array
    {
        $default = [
            'total' => 0,
            'success' => 0,
            'fail' => 0,
            'avgDuration' => 0,
            'window' => [],
            'lastActivity' => null,
        ];

        $cache = $this->getCache();
        if (!$cache) {
            return $default;
        }

        $data = $cache->get($this->_keyPrefix . $channel);

        if ($data === false) {
            return $default;
        }

        return array_merge($default, $data);
    }

    /**
     * 保存健康度数据
     *
     * @param string $channel
     * @param array $data
     */
    private function saveHealthData(string $channel, array $data): void
    {
        $cache = $this->getCache();
        if ($cache) {
            $cache->set($this->_keyPrefix . $channel, $data, $this->ttl);
        }
    }

    /**
     * 获取缓存组件
     *
     * @return CacheInterface|null
     */
    private function getCache(): ?CacheInterface
    {
        if (empty($this->cacheComponent)) {
            return null;
        }

        try {
            $component = \Yii::$app->get($this->cacheComponent);
            return ($component instanceof CacheInterface) ? $component : null;
        } catch (\Exception $e) {
            // 缓存组件不可用时静默降级
            return null;
        }
    }
}
