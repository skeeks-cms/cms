<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;
use yii\db\Query;

/**
 * Договоры в CRM, шаг Д1-2: the contract of a service — `cms_deal.cms_contract_id`
 * (a main contract of the same company or person; CmsDeal::validateContract()).
 * A deleted contract leaves the service without one (SET NULL).
 *
 * Rollback is refused while services are linked to contracts: the site
 * restores its backup instead.
 */
class m261210_120000__alter_table__cms_deal_contract extends Migration
{
    use RepeatableMigrationTrait;

    private const TABLE = '{{%cms_deal}}';
    private const COLUMN = 'cms_contract_id';
    private const INDEX = 'cms_deal__cms_contract_id';

    public function safeUp()
    {
        if (!$this->hasTable(self::TABLE) || !$this->hasTable('{{%cms_contract}}')) {
            throw new \yii\base\Exception('Сначала применяется миграция таблиц договоров (m261210_100000).');
        }
        $this->addColumnIfMissing(self::TABLE, self::COLUMN, $this->integer()->null()->comment('Договор, по которому оказывается услуга'));
        $this->createIndexIfMissing(self::INDEX, self::TABLE, self::COLUMN);
        $this->addForeignKeyIfMissing(self::INDEX, self::TABLE, self::COLUMN, '{{%cms_contract}}', 'id', 'SET NULL', 'CASCADE');
    }

    public function safeDown()
    {
        $this->refuseRollbackWithData([
            'услуги с договором' => $this->hasTable(self::TABLE) && $this->hasColumn(self::TABLE, self::COLUMN)
                ? (new Query())->from(self::TABLE)->where(['not', [self::COLUMN => null]])
                : null,
        ]);

        $this->dropForeignKeyIfExists(self::INDEX, self::TABLE);
        $this->dropIndexIfExists(self::INDEX, self::TABLE);
        $this->dropColumnIfExists(self::TABLE, self::COLUMN);

        return true;
    }
}
