<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-9: the ЭДО operator of our requisites —
 * `cms_contractor.edo_operator`, a code of skeeks\cms\edo\EdoOperators. The
 * windows of a contract put it as the operator of a sending by default.
 *
 * Only a column: the operators typed earlier in the sendings of contracts
 * stay as they are and are matched to the codes when they are read.
 */
class m261211_100000__alter_table__cms_contractor_edo_operator extends Migration
{
    use RepeatableMigrationTrait;

    private const TABLE = '{{%cms_contractor}}';
    private const COLUMN = 'edo_operator';

    public function safeUp()
    {
        $this->addColumnIfMissing(self::TABLE, self::COLUMN,
            $this->string(64)->null()->comment('Оператор ЭДО наших реквизитов: код skeeks\\cms\\edo\\EdoOperators'));
    }

    public function safeDown()
    {
        $this->dropColumnIfExists(self::TABLE, self::COLUMN);
    }
}
