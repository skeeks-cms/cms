<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д2-1 (templates of contracts need whom to name): the
 * signer of a contractor and the e-mails documents are exchanged through.
 *
 * `cms_contractor`:
 * - `signer_name`, `signer_name_genitive` — the full name of the signer in the
 *   nominative and in the genitive («в лице … Иванова Ивана Ивановича»);
 * - `signer_position`, `signer_position_genitive` — the position, both cases;
 * - `signer_basis` — what the signer acts on («Устава», «доверенности № … от …»);
 * - `doc_emails` — the e-mails for documents, one per line.
 *
 * `cms_contract` — the same six fields of both sides in the snapshot of the
 * requisites (`our_contractor_*`, `contractor_*`): fixed with the rest at the
 * first sending or signature (traits\ContractorSnapshotTrait).
 *
 * Only columns, all optional: nothing stored changes, and the code works
 * without them (CmsContractor::hasSignerColumns()). The rollback is refused
 * while a value is stored: a new `up` would not bring it back.
 */
class m261213_100000__alter_tables__cms_contractor_signer extends Migration
{
    use RepeatableMigrationTrait;

    /** @return array column => comment */
    private function fields(): array
    {
        return [
            'signer_name' => 'Подписант: ФИО в именительном падеже',
            'signer_name_genitive' => 'Подписант: ФИО в родительном падеже',
            'signer_position' => 'Подписант: должность в именительном падеже',
            'signer_position_genitive' => 'Подписант: должность в родительном падеже',
            'signer_basis' => 'Подписант действует на основании (в родительном падеже)',
            'doc_emails' => 'Почты для обмена документами, по одной в строке',
        ];
    }

    /** @return array [table, column, comment] */
    private function columns(): array
    {
        $columns = [];
        foreach ($this->fields() as $field => $comment) {
            $columns[] = ['{{%cms_contractor}}', $field, $comment];
        }
        foreach (['our_contractor' => 'Снимок наших реквизитов', 'contractor' => 'Снимок реквизитов контрагента'] as $prefix => $side) {
            foreach ($this->fields() as $field => $comment) {
                $columns[] = ['{{%cms_contract}}', $prefix.'_'.$field, $side.'. '.$comment];
            }
        }

        return $columns;
    }

    public function safeUp()
    {
        foreach ($this->columns() as [$table, $column, $comment]) {
            $type = substr($column, -10) === 'doc_emails' ? $this->text() : $this->string(255);
            $this->addColumnIfMissing($table, $column, $type->null()->comment($comment));
        }
    }

    public function safeDown()
    {
        $checks = [];
        foreach ($this->columns() as [$table, $column, $comment]) {
            if ($this->hasColumn($table, $column)) {
                $checks[$comment.' ('.trim($table, '{}%').'.'.$column.')'] = (new \yii\db\Query())->from($table)->where(['and', ['not', [$column => null]], ['<>', $column, '']]);
            }
        }
        $this->refuseRollbackWithData($checks);
        foreach (array_reverse($this->columns()) as [$table, $column]) {
            $this->dropColumnIfExists($table, $column);
        }
    }
}
