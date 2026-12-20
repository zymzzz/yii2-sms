<?php

/**
 * 测试引导文件
 *
 * 设置 Yii 应用实例和基础配置，供单元测试和集成测试使用。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

// 定义常量
defined('YII_DEBUG') or define('YII_DEBUG', true);
defined('YII_ENV') or define('YII_ENV', 'test');

// 加载 Yii
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

// 创建控制台应用
new yii\console\Application([
    'id' => 'yii2-sms-test',
    'basePath' => __DIR__,
    'components' => [
        'cache' => [
            'class' => yii\caching\FileCache::class,
        ],
    ],
]);
