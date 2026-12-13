<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д2-2а (owner's decisions 13.12.2026 on the questions of
 * Д2-2).
 *
 * - `cms_contractor.signer_gender` — the gender of the signer (`male`,
 *   `female`, empty — not told): the phrase of the preamble says «действующего»
 *   or «действующей». The same field of both sides in the snapshot of the
 *   requisites of a contract (`our_contractor_signer_gender`,
 *   `contractor_signer_gender`).
 * - `cms_contract_send.recalled_at` — the sending was recalled: the contract
 *   was returned to work before anybody signed it. The row stays in the
 *   history, it is no longer a sending of the contract as it is.
 *
 * Only columns, all optional: nothing stored changes, and the code works
 * without them (CmsContractor::hasSignerGenderColumn(),
 * CmsContract::contractorSnapshotHasSignerGender(),
 * CmsContractSend::hasRecallColumn()). The rollback is refused while a value
 * is stored: a new `up` would not bring it back.
 */
class m261213_160000__alter_tables__cms_contract_signer_gender_send_recall extends Migration
{
    use RepeatableMigrationTrait;

    /** @return array [table, column, comment] */
    private function genderColumns(): array
    {
        return [
            ['{{%cms_contractor}}', 'signer_gender', 'Подписант: род (male, female; пусто — не указан)'],
            ['{{%cms_contract}}', 'our_contractor_signer_gender', 'Снимок наших реквизитов. Подписант: род'],
            ['{{%cms_contract}}', 'contractor_signer_gender', 'Снимок реквизитов контрагента. Подписант: род'],
        ];
    }

    public function safeUp()
    {
        foreach ($this->genderColumns() as [$table, $column, $comment]) {
            $this->addColumnIfMissing($table, $column, $this->string(8)->null()->comment($comment));
        }
        $this->addColumnIfMissing('{{%cms_contract_send}}', 'recalled_at',
            $this->integer()->null()->comment('Отправка отозвана: договор возвращён в работу до подписей'));
    }

    public function safeDown()
    {
        $checks = [];
        foreach ($this->genderColumns() as [$table, $column, $comment]) {
            if ($this->hasColumn($table, $column)) {
                $checks[$comment.' ('.trim($table, '{}%').'.'.$column.')'] = (new \yii\db\Query())->from($table)->where(['and', ['not', [$column => null]], ['<>', $column, '']]);
            }
        }
        if ($this->hasColumn('{{%cms_contract_send}}', 'recalled_at')) {
            $checks['Отозванные отправки договоров (cms_contract_send.recalled_at)'] = (new \yii\db\Query())->from('{{%cms_contract_send}}')->where(['not', ['recalled_at' => null]]);
        }
        $this->refuseRollbackWithData($checks);
        $this->dropColumnIfExists('{{%cms_contract_send}}', 'recalled_at');
        foreach (array_reverse($this->genderColumns()) as [$table, $column]) {
            $this->dropColumnIfExists($table, $column);
        }
    }
}
