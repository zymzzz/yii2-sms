<?php

/**
 * Yii2 自动引导组件
 *
 * 当通过 composer 安装 yii2-sms 时，自动将组件配置合并到应用配置中。
 * 无需手动在 main.php 中添加 bootstrap 配置。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

namespace zhangzhangzui\yii2sms;

use yii\base\BootstrapInterface;

class Bootstrap implements BootstrapInterface
{
    /**
     * 引导初始化
     *
     * @param \yii\base\Application $app
     */
    public function bootstrap($app)
    {
        // 如果应用已经配置了 sms 组件，则无需额外操作
        // 此引导类主要用于未来的自动注册功能扩展
    }
}
