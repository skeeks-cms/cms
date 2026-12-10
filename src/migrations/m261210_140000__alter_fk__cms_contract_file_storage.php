<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-5: a file of the storage that is attached to a
 * contract is not removed with a cascade — the link row is the confirmation
 * of the signatures (CmsContract::hasSignProof()). The key
 * `cms_contract_file.storage_file_id` becomes RESTRICT; the model removes the
 * link first and then the file, so its own removals pass.
 *
 * m261210_100000 creates the key as RESTRICT on a new installation; this
 * migration corrects a database where it was created as CASCADE. Repeating it
 * changes nothing. The rollback leaves the key as it is: RESTRICT is the rule
 * of the code installed with the tables.
 */
class m261210_140000__alter_fk__cms_contract_file_storage extends Migration
{
    use RepeatableMigrationTrait;

    private const TABLE = '{{%cms_contract_file}}';
    private const KEY = 'cms_contract_file__storage_file_id';

    public function safeUp()
    {
        if (!$this->hasTable(self::TABLE)) {
            throw new \yii\base\Exception('Сначала применяется миграция таблиц договоров (m261210_100000).');
        }
        if ($this->db->driverName === 'mysql') {
            $rule = $this->db->createCommand(
                'SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :table AND CONSTRAINT_NAME = :name',
                [':table' => $this->db->schema->getRawTableName(self::TABLE), ':name' => self::KEY]
            )->queryScalar();
            // InnoDB refuses the removal at once with both; MariaDB reports a RESTRICT key made with the
            // foreign key checks switched off as NO ACTION.
            if (in_array($rule, ['RESTRICT', 'NO ACTION'], true)) {
                return true;
            }
        }
        $this->dropForeignKeyIfExists(self::KEY, self::TABLE);
        $this->addForeignKeyIfMissing(self::KEY, self::TABLE, 'storage_file_id', '{{%cms_storage_file}}', 'id', 'RESTRICT', 'CASCADE');

        return true;
    }

    public function safeDown()
    {
        return true;
    }
}
