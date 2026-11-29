<?php

use yii\db\Migration;

/**
 * «Войти как пользователь»: the administrator behind an entry written in a
 * login on behalf of a user — its own column, the data of an entry stays as it is.
 */
class m261129_110000__alter_table__cms_log_impersonated_by extends Migration
{
    public function safeUp()
    {
        $table = $this->db->getTableSchema('{{%cms_log}}', true);
        if ($table !== null && !isset($table->columns['impersonated_by'])) {
            $this->addColumn('{{%cms_log}}', 'impersonated_by', $this->integer()->null());
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%cms_log}}', true);
        if ($table !== null && isset($table->columns['impersonated_by'])) {
            $this->dropColumn('{{%cms_log}}', 'impersonated_by');
        }
    }
}
