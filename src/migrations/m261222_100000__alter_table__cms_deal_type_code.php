<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;
use yii\db\Query;

/**
 * The code of a service type (`cms_deal_type.code`): optional, unique. A package that brings a service of its own finds
 * its type by the code, whatever name the type has in the CRM (CmsDealType::findByCode()). Existing types stay without
 * a code: the package that owns a type sets it.
 *
 * safeDown() refuses while a type has a code: it could not be restored by name after a rename.
 */
class m261222_100000__alter_table__cms_deal_type_code extends Migration
{
    use RepeatableMigrationTrait;

    private const TABLE = '{{%cms_deal_type}}';

    public function safeUp()
    {
        $this->addColumnIfMissing(self::TABLE, 'code', $this->string(64)->null()->comment('Код для модулей'));
        $this->createIndexIfMissing('cms_deal_type__code', self::TABLE, ['code'], true);
    }

    public function safeDown()
    {
        $this->refuseRollbackWithData([
            'коды типов услуг' => $this->hasColumn(self::TABLE, 'code') ? (new Query())->from(self::TABLE)->where(['not', ['code' => null]]) : null,
        ]);
        $this->dropIndexIfExists('cms_deal_type__code', self::TABLE);
        $this->dropColumnIfExists(self::TABLE, 'code');
    }
}
