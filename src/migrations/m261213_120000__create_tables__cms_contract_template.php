<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д2-2: templates of contracts with their editions and
 * the generation of the file of a contract from a template.
 *
 * - `cms_contract_template` — a DOCX template of a kind of contracts: the
 *   site, the kind, the name, `child_kind` (empty — the main contract; else a
 *   template of an appendix or an agreement), optional our requisites the
 *   template is for, the activity.
 * - `cms_contract_template_version` — an edition: the number, the DOCX file,
 *   «что изменилось», the mark of the current one, the marks found in the file
 *   when it was uploaded. An uploaded edition is never changed.
 * - `cms_contract_type.default_template_id` — the template a new contract of
 *   the kind is generated from; `data_provider` — the code of the registered
 *   provider of the data of the kind (contract\template\ContractDataProviders).
 * - `cms_contract`: `template_version_id` (the edition the file is generated
 *   from), `template_data` (JSON: the values of the marks at the generation),
 *   `generated_at`, `generation_status` (`none` / `queued` / `done` / `error`),
 *   `generation_error`.
 * - `cms_contract_file.template_version_id` — «сформирован по редакции»: a
 *   regeneration replaces only such files and never one uploaded by a person.
 *
 * Nothing stored changes; the code works without the tables and the columns
 * (CmsContractTemplate::ready()). The rollback is refused while templates,
 * editions or generated files exist.
 */
class m261213_120000__create_tables__cms_contract_template extends Migration
{
    use RepeatableMigrationTrait;

    const TEMPLATE = '{{%cms_contract_template}}';
    const VERSION = '{{%cms_contract_template_version}}';
    const TYPE = '{{%cms_contract_type}}';
    const CONTRACT = '{{%cms_contract}}';
    const FILE = '{{%cms_contract_file}}';

    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;

        $this->createTableIfMissing(self::TEMPLATE, [
            'id' => $this->primaryKey(),
            'created_by' => $this->integer()->null(),
            'updated_by' => $this->integer()->null(),
            'created_at' => $this->integer()->null(),
            'updated_at' => $this->integer()->null(),
            'cms_site_id' => $this->integer()->notNull(),
            'cms_contract_type_id' => $this->integer()->notNull()->comment('Вид договора'),
            'name' => $this->string(255)->notNull()->comment('Название'),
            'child_kind' => $this->string(32)->null()->comment('Пусто — основной договор; иначе шаблон приложения или соглашения'),
            'our_contractor_id' => $this->integer()->null()->comment('Шаблон только для этих наших реквизитов'),
            'is_active' => $this->boolean()->notNull()->defaultValue(1),
        ], $options);
        $this->createIndexIfMissing('cms_contract_template__site_type', self::TEMPLATE, ['cms_site_id', 'cms_contract_type_id', 'is_active']);
        $this->createIndexIfMissing('cms_contract_template__our_contractor', self::TEMPLATE, 'our_contractor_id');
        $this->createIndexIfMissing('cms_contract_template__type', self::TEMPLATE, 'cms_contract_type_id');
        $this->addForeignKeyIfMissing('cms_contract_template__site', self::TEMPLATE, 'cms_site_id', '{{%cms_site}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKeyIfMissing('cms_contract_template__type', self::TEMPLATE, 'cms_contract_type_id', self::TYPE, 'id', 'RESTRICT', 'CASCADE');
        $this->addForeignKeyIfMissing('cms_contract_template__our_contractor', self::TEMPLATE, 'our_contractor_id', '{{%cms_contractor}}', 'id', 'SET NULL', 'CASCADE');

        $this->createTableIfMissing(self::VERSION, [
            'id' => $this->primaryKey(),
            'created_by' => $this->integer()->null(),
            'created_at' => $this->integer()->null(),
            'cms_contract_template_id' => $this->integer()->notNull(),
            'number' => $this->integer()->notNull()->comment('Номер редакции'),
            'storage_file_id' => $this->integer()->notNull()->comment('Файл DOCX'),
            'comment' => $this->text()->null()->comment('Что изменилось'),
            'is_current' => $this->boolean()->notNull()->defaultValue(0),
            'tags' => $this->text()->null()->comment('Метки, найденные в файле при загрузке (JSON)'),
        ], $options);
        $this->createIndexIfMissing('cms_contract_template_version__number', self::VERSION, ['cms_contract_template_id', 'number'], true);
        $this->createIndexIfMissing('cms_contract_template_version__file', self::VERSION, 'storage_file_id');
        $this->addForeignKeyIfMissing('cms_contract_template_version__template', self::VERSION, 'cms_contract_template_id', self::TEMPLATE, 'id', 'CASCADE', 'CASCADE');
        // The file of an edition leaves the storage only with the edition (as a file of a contract, m261210_140000).
        $this->addForeignKeyIfMissing('cms_contract_template_version__file', self::VERSION, 'storage_file_id', '{{%cms_storage_file}}', 'id', 'RESTRICT', 'CASCADE');

        $this->addColumnIfMissing(self::TYPE, 'default_template_id', $this->integer()->null()->comment('Шаблон по умолчанию'));
        $this->addColumnIfMissing(self::TYPE, 'data_provider', $this->string(64)->null()->comment('Поставщик данных вида (код)'));
        $this->createIndexIfMissing('cms_contract_type__default_template', self::TYPE, 'default_template_id');
        $this->addForeignKeyIfMissing('cms_contract_type__default_template', self::TYPE, 'default_template_id', self::TEMPLATE, 'id', 'SET NULL', 'CASCADE');

        $this->addColumnIfMissing(self::CONTRACT, 'template_version_id', $this->integer()->null()->comment('Редакция шаблона, по которой сформирован файл'));
        $this->addColumnIfMissing(self::CONTRACT, 'template_data', 'LONGTEXT NULL COMMENT '.$this->db->quoteValue('Значения меток на момент генерации (JSON)'));
        $this->addColumnIfMissing(self::CONTRACT, 'generated_at', $this->integer()->null()->comment('Когда сформирован файл'));
        $this->addColumnIfMissing(self::CONTRACT, 'generation_status', $this->string(16)->notNull()->defaultValue('none')->comment('none / queued / done / error'));
        $this->addColumnIfMissing(self::CONTRACT, 'generation_error', $this->text()->null()->comment('Почему файл не сформирован'));
        $this->createIndexIfMissing('cms_contract__template_version', self::CONTRACT, 'template_version_id');
        // An edition a contract is issued by is kept: «выпущенные договоры новой редакцией не меняются».
        $this->addForeignKeyIfMissing('cms_contract__template_version', self::CONTRACT, 'template_version_id', self::VERSION, 'id', 'RESTRICT', 'CASCADE');

        $this->addColumnIfMissing(self::FILE, 'template_version_id', $this->integer()->null()->comment('Сформирован по редакции шаблона'));
        $this->createIndexIfMissing('cms_contract_file__template_version', self::FILE, 'template_version_id');
        $this->addForeignKeyIfMissing('cms_contract_file__template_version', self::FILE, 'template_version_id', self::VERSION, 'id', 'RESTRICT', 'CASCADE');
    }

    public function safeDown()
    {
        $checks = [];
        if ($this->hasTable(self::TEMPLATE)) {
            $checks['шаблоны договоров'] = (new \yii\db\Query())->from(self::TEMPLATE);
        }
        if ($this->hasTable(self::VERSION)) {
            $checks['редакции шаблонов'] = (new \yii\db\Query())->from(self::VERSION);
        }
        if ($this->hasColumn(self::FILE, 'template_version_id')) {
            $checks['сформированные файлы договоров'] = (new \yii\db\Query())->from(self::FILE)->where(['not', ['template_version_id' => null]]);
        }
        if ($this->hasColumn(self::CONTRACT, 'template_data')) {
            $checks['значения меток в договорах'] = (new \yii\db\Query())->from(self::CONTRACT)->where(['not', ['template_data' => null]]);
        }
        if ($this->hasColumn(self::TYPE, 'data_provider')) {
            $checks['поставщик данных у видов договоров'] = (new \yii\db\Query())->from(self::TYPE)->where(['and', ['not', ['data_provider' => null]], ['<>', 'data_provider', '']]);
        }
        $this->refuseRollbackWithData($checks);

        $this->dropForeignKeyIfExists('cms_contract_file__template_version', self::FILE);
        $this->dropIndexIfExists('cms_contract_file__template_version', self::FILE);
        $this->dropColumnIfExists(self::FILE, 'template_version_id');

        $this->dropForeignKeyIfExists('cms_contract__template_version', self::CONTRACT);
        $this->dropIndexIfExists('cms_contract__template_version', self::CONTRACT);
        foreach (['generation_error', 'generation_status', 'generated_at', 'template_data', 'template_version_id'] as $column) {
            $this->dropColumnIfExists(self::CONTRACT, $column);
        }

        $this->dropForeignKeyIfExists('cms_contract_type__default_template', self::TYPE);
        $this->dropIndexIfExists('cms_contract_type__default_template', self::TYPE);
        $this->dropColumnIfExists(self::TYPE, 'data_provider');
        $this->dropColumnIfExists(self::TYPE, 'default_template_id');

        $this->dropTableIfExists(self::VERSION);
        $this->dropTableIfExists(self::TEMPLATE);
    }
}
