<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;
use yii\db\Query;

/**
 * Phones, emails, addresses and social links of a site can be hidden from its visitors (`is_active`), and an address may have no point on
 * the map (`latitude`, `longitude`). Every existing record stays shown and keeps its point.
 */
class m261228_200000__alter_tables__cms_site_contacts_visibility extends Migration
{
    use RepeatableMigrationTrait;

    private const TABLES = ['{{%cms_site_phone}}', '{{%cms_site_email}}', '{{%cms_site_address}}', '{{%cms_site_social}}'];
    private const ADDRESS = '{{%cms_site_address}}';
    private const POINT = ['latitude' => 'Широта', 'longitude' => 'Долгота'];

    public function safeUp()
    {
        foreach (self::TABLES as $table) {
            $this->addColumnIfMissing($table, 'is_active', $this->tinyInteger(1)->notNull()->defaultValue(1)->comment('Показывать на сайте'));
        }
        foreach (self::POINT as $column => $comment) {
            if (!$this->db->getTableSchema(self::ADDRESS, true)->getColumn($column)->allowNull) {
                $this->alterColumn(self::ADDRESS, $column, $this->double()->null()->comment($comment));
            }
        }
    }

    public function safeDown()
    {
        $kept = [];
        foreach (self::TABLES as $table) {
            $kept['скрытые контакты, '.$this->db->getSchema()->getRawTableName($table)] = $this->hasColumn($table, 'is_active') ? (new Query())->from($table)->where(['is_active' => 0]) : null;
        }
        $kept['адреса без координат'] = (new Query())->from(self::ADDRESS)->where(['or', ['latitude' => null], ['longitude' => null]]);
        $this->refuseRollbackWithData($kept);
        foreach (self::POINT as $column => $comment) {
            if ($this->db->getTableSchema(self::ADDRESS, true)->getColumn($column)->allowNull) {
                $this->alterColumn(self::ADDRESS, $column, $this->double()->notNull()->comment($comment));
            }
        }
        foreach (self::TABLES as $table) {
            $this->dropColumnIfExists($table, 'is_active');
        }
    }
}
