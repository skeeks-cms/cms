<?php

use yii\db\Migration;

/**
 * «Войти как пользователь»: one-time links of an administrator
 * (only the hash of a token) and the mark of such a login in the session registry.
 */
class m261129_100000__create_table__cms_user_impersonation extends Migration
{
    public function safeUp()
    {
        $tableName = '{{%cms_user_impersonation}}';
        if ($this->db->getTableSchema($tableName, true) === null) {
            $this->createTable($tableName, [
                'id'                  => $this->primaryKey(),
                'token_hash'          => $this->char(64)->notNull(),
                'admin_user_id'       => $this->integer()->notNull(),
                'target_user_id'      => $this->integer()->notNull(),
                'created_at'          => $this->integer()->notNull(),
                'expires_at'          => $this->integer()->notNull(),
                'created_ip'          => $this->string(45),
                'used_at'             => $this->integer(),
                'used_ip'             => $this->string(45),
                'cms_user_session_id' => $this->integer(),
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);

            $this->createIndex('ux_cms_user_impersonation_token', $tableName, 'token_hash', true);
            $this->createIndex('ix_cms_user_impersonation_admin', $tableName, ['admin_user_id', 'created_at']);
            $this->createIndex('ix_cms_user_impersonation_target', $tableName, ['target_user_id', 'created_at']);
            $this->addForeignKey('fk_cms_user_impersonation_admin', $tableName, 'admin_user_id', '{{%cms_user}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey('fk_cms_user_impersonation_target', $tableName, 'target_user_id', '{{%cms_user}}', 'id', 'CASCADE', 'CASCADE');
        }

        $sessions = $this->db->getTableSchema('{{%cms_user_session}}', true);
        if ($sessions !== null && !isset($sessions->columns['impersonator_id'])) {
            $this->addColumn('{{%cms_user_session}}', 'impersonator_id', $this->integer()->null());
            $this->createIndex('ix_user_session_impersonator', '{{%cms_user_session}}', 'impersonator_id');
        }
    }

    public function safeDown()
    {
        $sessions = $this->db->getTableSchema('{{%cms_user_session}}', true);
        if ($sessions !== null && isset($sessions->columns['impersonator_id'])) {
            $this->dropIndex('ix_user_session_impersonator', '{{%cms_user_session}}');
            $this->dropColumn('{{%cms_user_session}}', 'impersonator_id');
        }
        if ($this->db->getTableSchema('{{%cms_user_impersonation}}', true) !== null) {
            $this->dropTable('{{%cms_user_impersonation}}');
        }
    }
}
