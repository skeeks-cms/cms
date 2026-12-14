<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д2-3а: the additional fields of a kind of contract —
 * the standard related properties of the platform (as the elements of a form
 * of the form builder), owned by a kind and filled in a contract.
 *
 * `cms_contract_type_property` — a property of a kind: the standard columns
 * of a related property plus
 * - `cms_contract_type_id` — the kind;
 * - `child_kind` — the document of the kind the field belongs to: empty — the
 *   main contract, else `appendix`, `addendum`, `termination` (as a template);
 * - `required_mode` — empty, `warn` or `block`: what an empty value means for
 *   the generation of the file. The standard `is_required` is not used: it
 *   would refuse to save a draft.
 *
 * `cms_contract_property` — a value: the standard columns of a value of a
 * related property, `element_id` is the contract. A property that has values
 * is not removed (the key is RESTRICT): the values of contracts are never
 * lost silently; the values go only with their contract.
 *
 * Only new tables, nothing stored changes; without them a contract has no
 * additional fields (CmsContractTypeProperty::ready()) and works as before.
 * The rollback is refused while a kind has a field.
 */
class m261214_150000__create_table__cms_contract_type_property extends Migration
{
    use RepeatableMigrationTrait;

    public function safeUp()
    {
        $options = static fn(string $comment) => "CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB COMMENT='".$comment."'";
        $isMysql = $this->db->driverName === 'mysql';
        $audit = [
            'id' => $this->primaryKey(),
            'created_by' => $this->integer()->null(),
            'updated_by' => $this->integer()->null(),
            'created_at' => $this->integer()->null(),
            'updated_at' => $this->integer()->null(),
        ];

        $this->createTableIfMissing('{{%cms_contract_type_property}}', $audit + [
            'cms_contract_type_id' => $this->integer()->notNull()->comment('Вид договора'),
            'child_kind' => $this->string(16)->null()->comment('Документ вида: пусто — основной договор, иначе вид дочернего документа'),
            'name' => $this->string(255)->notNull()->comment('Название поля'),
            'code' => $this->string(64)->notNull()->comment('Код: метка шаблона field.<код>'),
            'priority' => $this->integer()->notNull()->defaultValue(500)->comment('Порядок'),
            'property_type' => $this->char(1)->notNull()->defaultValue('S'),
            'is_required' => $this->integer()->notNull()->defaultValue(0)->comment('Стандартная обязательность — не используется, см. required_mode'),
            'required_mode' => $this->string(8)->null()->comment('Пустое значение при формировании: warn — предупреждение, block — блокирует'),
            'component' => $this->string(255)->null()->comment('Элемент формы (обработчик свойства)'),
            'component_settings' => $this->text()->null(),
            'hint' => $this->string(255)->null()->comment('Подсказка под полем'),
            'is_multiple' => $this->integer()->notNull()->defaultValue(0),
            'is_active' => $this->integer()->notNull()->defaultValue(1)->comment('0 — поле скрыто, значения сохранены'),
            'cms_measure_code' => $this->string(20)->null(),
        ], $isMysql ? $options('Дополнительные поля вида договора') : null);
        $this->createIndexIfMissing('cms_contract_type_property__type_code', '{{%cms_contract_type_property}}', ['cms_contract_type_id', 'code'], true);
        $this->createIndexIfMissing('cms_contract_type_property__priority', '{{%cms_contract_type_property}}', ['cms_contract_type_id', 'priority']);
        $this->addForeignKeyIfMissing('cms_contract_type_property__type', '{{%cms_contract_type_property}}', 'cms_contract_type_id', '{{%cms_contract_type}}', 'id', 'CASCADE', 'CASCADE');

        $this->createTableIfMissing('{{%cms_contract_property}}', $audit + [
            'property_id' => $this->integer()->notNull()->comment('Поле вида'),
            'element_id' => $this->integer()->notNull()->comment('Договор'),
            'value' => $isMysql ? 'LONGTEXT NOT NULL' : $this->text()->notNull(),
            'value_enum' => $this->integer()->null(),
            'value_num' => $this->decimal(18, 4)->null(),
            'description' => $this->string(255)->null(),
            'value_bool' => $this->boolean()->null(),
            'value_num2' => $this->decimal(18, 4)->null(),
            'value_int2' => $this->integer()->null(),
            'value_string' => $this->string(255)->null(),
            'value_element_id' => $this->integer()->null(),
            'value_enum_id' => $this->integer()->null(),
        ], $isMysql ? $options('Значения дополнительных полей договора') : null);
        $this->createIndexIfMissing('cms_contract_property__element', '{{%cms_contract_property}}', ['element_id', 'property_id']);
        $this->createIndexIfMissing('cms_contract_property__property', '{{%cms_contract_property}}', ['property_id']);
        $this->addForeignKeyIfMissing('cms_contract_property__element', '{{%cms_contract_property}}', 'element_id', '{{%cms_contract}}', 'id', 'CASCADE', 'CASCADE');
        // RESTRICT: a field with values is not removed with them.
        $this->addForeignKeyIfMissing('cms_contract_property__property', '{{%cms_contract_property}}', 'property_id', '{{%cms_contract_type_property}}', 'id', 'RESTRICT', 'CASCADE');
    }

    public function safeDown()
    {
        $checks = [];
        if ($this->hasTable('{{%cms_contract_type_property}}')) {
            $checks['дополнительные поля видов договоров (cms_contract_type_property)'] = (new \yii\db\Query())->from('{{%cms_contract_type_property}}');
        }
        if ($this->hasTable('{{%cms_contract_property}}')) {
            $checks['значения дополнительных полей договоров (cms_contract_property)'] = (new \yii\db\Query())->from('{{%cms_contract_property}}');
        }
        $this->refuseRollbackWithData($checks);
        $this->dropForeignKeyIfExists('cms_contract_property__property', '{{%cms_contract_property}}');
        $this->dropForeignKeyIfExists('cms_contract_property__element', '{{%cms_contract_property}}');
        $this->dropTableIfExists('{{%cms_contract_property}}');
        $this->dropForeignKeyIfExists('cms_contract_type_property__type', '{{%cms_contract_type_property}}');
        $this->dropTableIfExists('{{%cms_contract_type_property}}');
    }
}
