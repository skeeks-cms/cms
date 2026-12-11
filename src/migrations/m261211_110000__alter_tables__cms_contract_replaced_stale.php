<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-10 (owner's decisions 11.12.2026):
 *
 * - `cms_contract.replaced_end_at` — the last day a contract acts because
 *   another contract replaced it (the day before that one starts); written by
 *   contract\ContractService when the replacing contract becomes active;
 * - `cms_contract_file.stale_at`, `cms_contract_send.stale_at` — a signed
 *   copy, a scan or a sending through ЭДО made before the sides of the
 *   contract were changed: it stays in the card with a mark and no longer
 *   confirms the signatures (CmsContract::hasSignProof()).
 *
 * Only columns: nothing of the stored contracts changes. The rollback is
 * refused while a mark is stored: without the columns a replaced contract
 * would act again and a copy signed with other sides would confirm the
 * signatures again — and a new `up` would not bring the marks back.
 */
class m261211_110000__alter_tables__cms_contract_replaced_stale extends Migration
{
    use RepeatableMigrationTrait;

    public function safeUp()
    {
        $this->addColumnIfMissing('{{%cms_contract}}', 'replaced_end_at',
            $this->integer()->null()->comment('Последний день действия из-за замены другим договором'));
        $this->addColumnIfMissing('{{%cms_contract_file}}', 'stale_at',
            $this->integer()->null()->comment('Приложен до смены сторон: подпись не подтверждает'));
        $this->addColumnIfMissing('{{%cms_contract_send}}', 'stale_at',
            $this->integer()->null()->comment('Отправка до смены сторон: подпись не подтверждает'));
    }

    public function safeDown()
    {
        $marked = fn(string $table, string $column) => $this->hasColumn($table, $column)
            ? (new \yii\db\Query())->from($table)->where(['not', [$column => null]]) : null;
        $this->refuseRollbackWithData([
            'договоры, заменённые другими' => $marked('{{%cms_contract}}', 'replaced_end_at'),
            'файлы договоров с пометкой «до смены сторон»' => $marked('{{%cms_contract_file}}', 'stale_at'),
            'отправки договоров с пометкой «до смены сторон»' => $marked('{{%cms_contract_send}}', 'stale_at'),
        ]);
        $this->dropColumnIfExists('{{%cms_contract_send}}', 'stale_at');
        $this->dropColumnIfExists('{{%cms_contract_file}}', 'stale_at');
        $this->dropColumnIfExists('{{%cms_contract}}', 'replaced_end_at');
    }
}
