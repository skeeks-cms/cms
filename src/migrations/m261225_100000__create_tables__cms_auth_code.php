<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Protection of login codes (auth\AuthCodeGuard): allowed sendings for the limits and refusals counted by the hour.
 * Only new tables; both are a journal of 30 days, so a rollback loses nothing but that journal.
 */
class m261225_100000__create_tables__cms_auth_code extends Migration
{
    use RepeatableMigrationTrait;

    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;

        $this->createTableIfMissing('{{%cms_auth_code_send}}', [
            'id' => $this->primaryKey(),
            'created_at' => $this->integer()->notNull(),
            'cms_site_id' => $this->integer()->notNull()->defaultValue(0),
            'channel' => $this->string(16)->notNull()->comment('sms, callcheck, email'),
            'recipient' => $this->string(190)->notNull(),
            'ip' => $this->string(64)->notNull()->defaultValue(''),
            'proof_key' => $this->string(32)->null()->comment('Одноразовый ключ проверки браузера'),
            'status' => $this->string(8)->notNull()->comment('sent, error'),
            'attempts' => $this->integer()->notNull()->defaultValue(0)->comment('Попытки ввода кода'),
        ], $options);
        $this->createIndexIfMissing('cms_auth_code_send__proof', '{{%cms_auth_code_send}}', 'proof_key', true);
        $this->createIndexIfMissing('cms_auth_code_send__recipient', '{{%cms_auth_code_send}}', ['recipient', 'created_at']);
        $this->createIndexIfMissing('cms_auth_code_send__ip', '{{%cms_auth_code_send}}', ['ip', 'created_at']);
        $this->createIndexIfMissing('cms_auth_code_send__site', '{{%cms_auth_code_send}}', ['cms_site_id', 'created_at']);
        $this->createIndexIfMissing('cms_auth_code_send__created', '{{%cms_auth_code_send}}', 'created_at');

        $this->createTableIfMissing('{{%cms_auth_code_block}}', [
            'cms_site_id' => $this->integer()->notNull()->defaultValue(0),
            'hour' => $this->integer()->notNull()->comment('Начало часа'),
            'channel' => $this->string(16)->notNull(),
            'reason' => $this->string(16)->notNull(),
            'count' => $this->integer()->notNull()->defaultValue(0),
            'PRIMARY KEY ([[cms_site_id]], [[hour]], [[channel]], [[reason]])',
        ], $options);
    }

    public function safeDown()
    {
        $this->dropTableIfExists('{{%cms_auth_code_block}}');
        $this->dropTableIfExists('{{%cms_auth_code_send}}');
    }
}
