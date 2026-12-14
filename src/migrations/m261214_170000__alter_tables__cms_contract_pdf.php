<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д2-4: the PDF of a generated contract.
 *
 * - `cms_contract_file.source_storage_file_id` — the PDF was made from this
 *   file of the same contract (the generated DOCX): the pair is told by the
 *   link, never by names or order;
 * - `cms_contract.pdf_error` — why the PDF of the current generated file was
 *   not made (words for a person); empty — no refusal.
 *
 * Only new columns, nothing stored changes; without them a contract is
 * issued in DOCX as before (contract\template\ContractPdf::ready()). The
 * rollback is refused while a PDF made from a file is stored.
 */
class m261214_170000__alter_tables__cms_contract_pdf extends Migration
{
    use RepeatableMigrationTrait;

    public function safeUp()
    {
        $this->addColumnIfMissing('{{%cms_contract_file}}', 'source_storage_file_id',
            $this->integer()->null()->comment('PDF сделан из этого файла договора (сформированного DOCX)'));
        $this->createIndexIfMissing('cms_contract_file__source', '{{%cms_contract_file}}', ['cms_contract_id', 'source_storage_file_id']);
        $this->addColumnIfMissing('{{%cms_contract}}', 'pdf_error', $this->string(255)->null()->comment('Почему PDF сформированного файла не сделан; пусто — отказа нет'));
    }

    public function safeDown()
    {
        $checks = [];
        if ($this->hasColumn('{{%cms_contract_file}}', 'source_storage_file_id')) {
            $checks['PDF сформированных договоров (cms_contract_file.source_storage_file_id)'] = (new \yii\db\Query())->from('{{%cms_contract_file}}')
                ->where(['not', ['source_storage_file_id' => null]]);
        }
        $this->refuseRollbackWithData($checks);
        $this->dropColumnIfExists('{{%cms_contract}}', 'pdf_error');
        $this->dropIndexIfExists('cms_contract_file__source', '{{%cms_contract_file}}');
        $this->dropColumnIfExists('{{%cms_contract_file}}', 'source_storage_file_id');
    }
}
