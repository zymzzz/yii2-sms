<?php

/**
 * 短信发送日志表迁移
 *
 * 表名解析（确定性，不依赖迁移执行时的应用组件状态）：
 * 1. 优先使用迁移自身的 public $tablePrefix 属性；
 * 2. 其次回退到应用组件 \Yii::$app->sms->tablePrefix；
 * 3. 都没有则使用 'sms_log'。
 *
 * safeUp()/safeDown() 共用同一解析逻辑，保证建表/删表目标一致。
 *
 * 列注释仅在支持的驱动（MySQL）上附加：SQLite 等驱动的 QueryBuilder
 * 不支持 addCommentOnColumn，直接附加会抛 NotSupportedException。
 *
 * @author 张张嘴 <2545866331@qq.com>
 * @since 1.0
 */

use yii\db\ColumnSchemaBuilder;
use yii\db\Migration;

class m261218_000000_create_sms_log_table extends Migration
{
    /**
     * 表名前缀（如 'byte' → 表名 byte_sms_log）。
     *
     * 留空时回退到应用组件配置 \Yii::$app->sms->tablePrefix；
     * 组件也未配置则使用无前缀的 'sms_log'。
     *
     * 为避免 up/down 解析不一致，建议在此处写死前缀，
     * 或确保执行 migrate 前 sms 组件已在应用中配置。
     */
    public $tablePrefix = '';

    /**
     * 解析目标表名（up/down 共用，保证一致性）。
     */
    private function resolveTableName(): string
    {
        $prefix = $this->tablePrefix;
        if ($prefix === '' && isset(\Yii::$app->sms) && !empty(\Yii::$app->sms->tablePrefix)) {
            $prefix = \Yii::$app->sms->tablePrefix;
        }

        return $prefix !== '' ? $prefix . '_sms_log' : 'sms_log';
    }

    /**
     * 仅在支持列注释的驱动上附加注释（MySQL）。
     *
     * @param ColumnSchemaBuilder $column 列构造器
     * @param string $comment 注释文本
     * @return ColumnSchemaBuilder
     */
    private function col(ColumnSchemaBuilder $column, string $comment): ColumnSchemaBuilder
    {
        return $this->db->driverName === 'mysql' ? $column->comment($comment) : $column;
    }

    public function safeUp()
    {
        $tableName = $this->resolveTableName();

        $tableOptions = null;
        if ($this->db->driverName === 'mysql') {
            $tableOptions = 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB';
        }

        $this->createTable($tableName, [
            'id' => $this->bigPrimaryKey(),
            'message_id' => $this->col($this->string(64)->notNull(), '我方消息ID'),
            'phone_number' => $this->col($this->string(20)->notNull(), '手机号（默认脱敏存储，见组件 maskPhone 配置）'),
            'scene' => $this->col($this->string(50)->notNull(), '业务场景'),
            'sign' => $this->col($this->string(50), '短信签名'),
            'channel' => $this->col($this->string(20), '实际使用的厂商渠道'),
            'status' => $this->col($this->string(10)->notNull(), '发送状态：success/fail'),
            'provider_serial_no' => $this->col($this->string(100), '运营商序列号'),
            'request_id' => $this->col($this->string(100), '运营商请求ID'),
            'full_content' => $this->col($this->text(), '完整短信内容（签名+模板渲染）'),
            'error_message' => $this->col($this->string(500), '错误消息'),
            'provider_error_code' => $this->col($this->string(50), '运营商错误码'),
            'provider_error_message' => $this->col($this->string(500), '运营商错误消息'),
            'duration' => $this->col($this->decimal(10, 3)->defaultValue(0), '请求耗时（秒）'),
            'failover_log' => $this->col($this->text(), '故障转移记录（JSON）'),
            'callback_status' => $this->col($this->string(10), '回调送达状态：success/fail/pending'),
            'callback_time' => $this->col($this->integer(), '回调接收时间戳'),
            'callback_error_code' => $this->col($this->string(50), '回调错误码'),
            'callback_error_message' => $this->col($this->string(500), '回调错误消息'),
            'created_at' => $this->col($this->integer()->notNull(), '创建时间戳'),
            'updated_at' => $this->col($this->integer(), '更新时间戳'),
        ], $tableOptions);

        // 索引
        $this->createIndex("idx_{$tableName}_message_id", $tableName, 'message_id');
        $this->createIndex("idx_{$tableName}_phone_number", $tableName, 'phone_number');
        $this->createIndex("idx_{$tableName}_scene", $tableName, 'scene');
        $this->createIndex("idx_{$tableName}_channel", $tableName, 'channel');
        $this->createIndex("idx_{$tableName}_status", $tableName, 'status');
        $this->createIndex("idx_{$tableName}_provider_serial_no", $tableName, 'provider_serial_no');
        $this->createIndex("idx_{$tableName}_created_at", $tableName, 'created_at');
    }

    public function safeDown()
    {
        $this->dropTable($this->resolveTableName());
    }
}
