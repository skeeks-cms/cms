<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-10 (owner's decision 11.12.2026): the field of an
 * ЭДО document is «Номер или ссылка на документ» — `cms_contract_send.
 * edo_external_id` must hold a link, so it grows from 255 to 2000 characters.
 * Stored values do not change. Repeating changes nothing; the rollback is
 * refused while a value longer than 255 characters is stored.
 */
class m261211_130000__alter_table__cms_contract_send_edo_document extends Migration
{
    use RepeatableMigrationTrait;

    private const TABLE = '{{%cms_contract_send}}';
    private const COLUMN = 'edo_external_id';

    public function safeUp()
    {
        if (!$this->hasColumn(self::TABLE, self::COLUMN)) {
            throw new \yii\base\Exception('Сначала применяется миграция таблиц договоров (m261210_100000).');
        }
        if ((int)$this->db->getTableSchema(self::TABLE, true)->getColumn(self::COLUMN)->size >= 2000) {
            return;
        }
        $this->alterColumn(self::TABLE, self::COLUMN, $this->string(2000)->null()->comment('Номер документа у оператора ЭДО или ссылка на него'));
    }

    public function safeDown()
    {
        if (!$this->hasColumn(self::TABLE, self::COLUMN)) {
            return;
        }
        $long = (int)(new \yii\db\Query())->from(self::TABLE)->where(['>', new \yii\db\Expression('CHAR_LENGTH('.$this->db->quoteColumnName(self::COLUMN).')'), 255])->count('*', $this->db);
        if ($long) {
            throw new \yii\base\Exception('Откат невозможен: у отправок договоров есть ссылки на документ длиннее 255 символов ('.$long.').');
        }
        $this->alterColumn(self::TABLE, self::COLUMN, $this->string(255)->null()->comment('Номер документа у оператора ЭДО'));
    }
}
