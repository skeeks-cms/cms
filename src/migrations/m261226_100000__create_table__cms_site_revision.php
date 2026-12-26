<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;
use yii\db\Query;

/**
 * History of the texts a site is made of (revision\Revisions): the text of a section and of a record, the own header,
 * footer and CSS of a theme. A row is one former or present value of one text; it is written once and never changed.
 * Only a new table: nothing is filled, the history of a text begins with its first change after the update.
 */
class m261226_100000__create_table__cms_site_revision extends Migration
{
    use RepeatableMigrationTrait;

    public function safeUp()
    {
        $table = '{{%cms_site_revision}}';
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        $ascii = $this->db->driverName === 'mysql' ? ' CHARACTER SET ascii COLLATE ascii_bin' : '';

        $this->createTableIfMissing($table, [
            'id' => $this->primaryKey(),
            'created_at' => $this->integer()->notNull(),
            'created_by' => $this->integer()->null()->comment('Кто изменил'),
            'impersonated_by' => $this->integer()->null()->comment('Администратор, вошедший под этим пользователем'),
            'cms_site_id' => $this->integer()->null(),
            'object_type' => "varchar(32)$ascii NOT NULL COMMENT 'Таблица записи: cms_tree, cms_content_element, cms_theme'",
            'object_id' => $this->integer()->notNull(),
            'field' => "varchar(64)$ascii NOT NULL",
            'kind' => "varchar(16)$ascii NOT NULL COMMENT 'initial, outside, change, restore'",
            'source' => "varchar(16)$ascii NOT NULL COMMENT 'admin, site, api, console'",
            'client' => $this->string(128)->notNull()->defaultValue('')->comment('Программа, приславшая правку через API'),
            'restored_id' => $this->integer()->null()->comment('Редакция, текст которой возвращён'),
            'size' => $this->integer()->notNull()->defaultValue(0)->comment('Байт в тексте'),
            'hash' => "varchar(16)$ascii NOT NULL",
            'content' => $this->db->driverName === 'mysql' ? "longblob NULL COMMENT 'Сжатый текст; NULL — значение не задано'" : $this->binary(),
        ], $options);
        $this->createIndexIfMissing('cms_site_revision__object', $table, ['object_type', 'object_id', 'field', 'id']);
        $this->createIndexIfMissing('cms_site_revision__cms_site_id', $table, 'cms_site_id');
        $this->createIndexIfMissing('cms_site_revision__created_by', $table, 'created_by');
        $this->addForeignKeyIfMissing('cms_site_revision__cms_site_id', $table, 'cms_site_id', '{{%cms_site}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKeyIfMissing('cms_site_revision__created_by', $table, 'created_by', '{{%cms_user}}', 'id', 'SET NULL', 'SET NULL');
    }

    public function safeDown()
    {
        $table = '{{%cms_site_revision}}';
        $this->refuseRollbackWithData(['редакции текстов сайта' => $this->hasTable($table) ? (new Query())->from($table) : null]);
        $this->dropTableIfExists($table);
    }
}
