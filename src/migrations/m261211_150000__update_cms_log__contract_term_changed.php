<?php

use yii\db\Migration;
use yii\db\Query;

/**
 * Договоры в CRM, шаг Д1-11 (Б4): the feed entry «Срок договора изменён» of
 * a main contract named the number of the additional agreement in its text.
 * The feed of the contract is read by employees who may not see that
 * agreement, so the number is taken out of the stored texts: the agreement
 * stays in the data of the entry (`addendum_id`) and is shown as a link to
 * who sees it (log\ContractLogRenderer). New entries are written without the
 * number by contract\ContractService::changeParentTerm().
 *
 * Repeating changes nothing. The rollback does not put the numbers back.
 */
class m261211_150000__update_cms_log__contract_term_changed extends Migration
{
    public function safeUp()
    {
        $table = '{{%cms_log}}';
        if ($this->db->getTableSchema($table, true) === null) {
            return;
        }
        $rows = (new Query())->select(['id', 'comment'])->from($table)->where(['log_type' => 'contract_term_changed'])
            ->andWhere(['like', 'comment', 'доп. соглашением №'])->all($this->db);
        foreach ($rows as $row) {
            // «Срок изменён доп. соглашением № 7: было …» → «Срок изменён доп. соглашением: было …»
            $comment = preg_replace('~(доп\. соглашением) № .*?(: было )~su', '$1$2', (string)$row['comment'], 1);
            if ($comment !== null && $comment !== $row['comment']) {
                $this->update($table, ['comment' => $comment], ['id' => (int)$row['id']]);
            }
        }
    }

    public function safeDown()
    {
        return true;
    }
}
