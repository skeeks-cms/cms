<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д2-3: the numbering of contracts.
 *
 * `cms_contract_type` — how a number of the kind looks:
 * - `number_format` — the format, `{prefix}-{year}-{n}` when empty;
 * - `number_prefix` — what `{prefix}` is;
 * - `number_reset` — `year` (the count starts anew every year; the default
 *   when empty) or `none` (one count for all years).
 *
 * `cms_contract_counter` — the last number given: one row per kind, our
 * requisites (0 — a contract without them) and year (0 — the count is not
 * reset). The three are the primary key: the row is what a creation locks, so
 * two contracts made at once never get one number. No surrogate id — a single
 * unique key keeps an upsert free of lock-order surprises.
 *
 * Only new columns and a table, nothing stored changes; without them the
 * numbering is off (contract\ContractNumbering::ready()) and a number is typed
 * by hand as before. The rollback is refused while a kind has its own format
 * or a counter has given a number.
 */
class m261214_100000__create_table__cms_contract_counter extends Migration
{
    use RepeatableMigrationTrait;

    /** @return array column => [type, comment] */
    private function typeColumns(): array
    {
        return [
            'number_format' => [$this->string(64), 'Формат номера договора; пусто — {prefix}-{year}-{n}'],
            'number_prefix' => [$this->string(32), 'Префикс номера: значение {prefix}'],
            'number_reset' => [$this->string(8), 'Сброс нумерации: year (по умолчанию) или none'],
        ];
    }

    public function safeUp()
    {
        foreach ($this->typeColumns() as $column => [$type, $comment]) {
            $this->addColumnIfMissing('{{%cms_contract_type}}', $column, $type->null()->comment($comment));
        }
        $options = $this->db->driverName === 'mysql'
            ? "CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB COMMENT='Счётчики номеров договоров: вид, наши реквизиты, год'" : null;
        $this->createTableIfMissing('{{%cms_contract_counter}}', [
            'cms_contract_type_id' => $this->integer()->notNull()->comment('Вид договора'),
            'our_contractor_id' => $this->integer()->notNull()->defaultValue(0)->comment('Наши реквизиты; 0 — договор без них'),
            'year' => $this->integer()->notNull()->defaultValue(0)->comment('Год нумерации; 0 — сквозная'),
            'value' => $this->integer()->notNull()->defaultValue(0)->comment('Последний выданный номер'),
            'PRIMARY KEY ([[cms_contract_type_id]], [[our_contractor_id]], [[year]])',
        ], $options);
        $this->addForeignKeyIfMissing('cms_contract_counter__type', '{{%cms_contract_counter}}', 'cms_contract_type_id', '{{%cms_contract_type}}', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown()
    {
        $checks = [];
        foreach ($this->typeColumns() as $column => [$type, $comment]) {
            if ($this->hasColumn('{{%cms_contract_type}}', $column)) {
                // «year» of the reset is the default written by the form of a kind: only a count without a reset is a setting.
                $checks[$comment.' (cms_contract_type.'.$column.')'] = (new \yii\db\Query())->from('{{%cms_contract_type}}')
                    ->where($column === 'number_reset' ? [$column => 'none'] : ['and', ['not', [$column => null]], ['<>', $column, '']]);
            }
        }
        if ($this->hasTable('{{%cms_contract_counter}}')) {
            $checks['счётчики номеров договоров (cms_contract_counter)'] = (new \yii\db\Query())->from('{{%cms_contract_counter}}')->where(['>', 'value', 0]);
        }
        $this->refuseRollbackWithData($checks);
        $this->dropForeignKeyIfExists('cms_contract_counter__type', '{{%cms_contract_counter}}');
        $this->dropTableIfExists('{{%cms_contract_counter}}');
        foreach (array_reverse(array_keys($this->typeColumns())) as $column) {
            $this->dropColumnIfExists('{{%cms_contract_type}}', $column);
        }
    }
}
