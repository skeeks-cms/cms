<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-11: a contract is replaced by one contract at most.
 * The model checks it when the link is set (CmsContract::validateReplaces()),
 * but two drafts saved at the same moment could both pass: a unique index on
 * the non-empty `cms_contract.replaces_contract_id` is the last word (MySQL
 * and MariaDB keep any number of NULLs in a unique index).
 *
 * The data is checked first: with contracts that already share a replaced
 * contract the migration is refused and names how many — a person decides
 * which link stays. Repeating changes nothing.
 */
class m261211_140000__create_index__cms_contract_replaces_uniq extends Migration
{
    use RepeatableMigrationTrait;

    private const TABLE = '{{%cms_contract}}';
    private const INDEX = 'cms_contract__replaces_uniq';

    public function safeUp()
    {
        if (!$this->hasColumn(self::TABLE, 'replaces_contract_id')) {
            throw new \yii\base\Exception('Сначала применяется миграция таблиц договоров (m261210_100000).');
        }
        if ($this->hasIndex(self::TABLE, self::INDEX)) {
            return;
        }
        $conflicts = (int)(new \yii\db\Query())->from(['pairs' => (new \yii\db\Query())->select('replaces_contract_id')->from(self::TABLE)
            ->where(['not', ['replaces_contract_id' => null]])->groupBy('replaces_contract_id')->having('COUNT(*) > 1')])->count('*', $this->db);
        if ($conflicts) {
            throw new \yii\base\Exception('Договоров, которые заменены сразу несколькими договорами: '.$conflicts
                .'. Оставьте у каждого одну замену (поле «Заменяет договор») и повторите миграцию.');
        }
        $this->createIndex(self::INDEX, self::TABLE, 'replaces_contract_id', true);
    }

    public function safeDown()
    {
        $this->dropIndexIfExists(self::INDEX, self::TABLE);
    }
}
