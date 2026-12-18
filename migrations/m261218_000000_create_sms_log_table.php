<?php
/**
 * 短信发送日志表迁移
 *
 * 表名前缀可通过组件配置 tablePrefix 自定义。
 * 例如：tablePrefix = 'byte' → 表名 byte_sms_log
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

use yii\db\Migration;

class m261218_000000_create_sms_log_table extends Migration
{
    /**
     * 表名（不带前缀，前缀由组件配置决定）
     */
    private $tableName = 'sms_log';

    public function safeUp()
    {
        // 从组件配置获取表名前缀
        if (isset(\Yii::$app->sms) && !empty(\Yii::$app->sms->tablePrefix)) {
            $this->tableName = \Yii::$app->sms->tablePrefix . '_sms_log';
        }

        $tableOptions = null;
        if ($this->db->driverName === 'mysql') {
            $tableOptions = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB';
        }

        $this->createTable($this->tableName, [
            'id' => $this->bigPrimaryKey()->comment('主键ID'),
            'message_id' => $this->string(64)->notNull()->comment('我方消息ID'),
            'phone_number' => $this->string(20)->notNull()->comment('手机号'),
            'scene' => $this->string(50)->notNull()->comment('业务场景'),
            'sign' => $this->string(50)->comment('短信签名'),
            'channel' => $this->string(20)->comment('实际使用的厂商渠道'),
            'status' => $this->string(10)->notNull()->comment('发送状态：success/fail'),
            'provider_serial_no' => $this->string(100)->comment('运营商序列号'),
            'request_id' => $this->string(100)->comment('运营商请求ID'),
            'full_content' => $this->text()->comment('完整短信内容（签名+模板渲染）'),
            'error_message' => $this->string(500)->comment('错误消息'),
            'provider_error_code' => $this->string(50)->comment('运营商错误码'),
            'provider_error_message' => $this->string(500)->comment('运营商错误消息'),
            'duration' => $this->decimal(10, 3)->defaultValue(0)->comment('请求耗时（秒）'),
            'failover_log' => $this->text()->comment('故障转移记录（JSON）'),
            'callback_status' => $this->string(10)->comment('回调送达状态：success/fail/pending'),
            'callback_time' => $this->integer()->comment('回调接收时间戳'),
            'callback_error_code' => $this->string(50)->comment('回调错误码'),
            'callback_error_message' => $this->string(500)->comment('回调错误消息'),
            'created_at' => $this->integer()->notNull()->comment('创建时间戳'),
            'updated_at' => $this->integer()->comment('更新时间戳'),
        ], $tableOptions);

        // 索引
        $this->createIndex("idx_{$this->tableName}_message_id", $this->tableName, 'message_id');
        $this->createIndex("idx_{$this->tableName}_phone_number", $this->tableName, 'phone_number');
        $this->createIndex("idx_{$this->tableName}_scene", $this->tableName, 'scene');
        $this->createIndex("idx_{$this->tableName}_channel", $this->tableName, 'channel');
        $this->createIndex("idx_{$this->tableName}_status", $this->tableName, 'status');
        $this->createIndex("idx_{$this->tableName}_provider_serial_no", $this->tableName, 'provider_serial_no');
        $this->createIndex("idx_{$this->tableName}_created_at", $this->tableName, 'created_at');
    }

    public function safeDown()
    {
        if (isset(\Yii::$app->sms) && !empty(\Yii::$app->sms->tablePrefix)) {
            $this->tableName = \Yii::$app->sms->tablePrefix . '_sms_log';
        }

        $this->dropTable($this->tableName);
    }
}
