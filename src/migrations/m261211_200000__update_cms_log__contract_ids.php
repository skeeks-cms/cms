<?php

use yii\db\Migration;

/**
 * Договоры в CRM, шаг Д1-14: the journal (`cms_log`) no longer keeps the id of a contract in the entries of
 * other records — its reader may not see that contract:
 *
 * - a service (CmsDeal): the entry «Изменение данных» / «Создание» kept `cms_contract_id` — the value and the
 *   former value. It becomes a fact «Договор: указан / не указан / указан другой», as new entries are written
 *   (CmsDeal::contractChangeForLog());
 * - a contract (CmsContract): entries written before 10.12.2026 may keep `parent_id` and
 *   `replaces_contract_id`, which the feed resolves to the number of the related contract. The keys are
 *   removed (they are `no_log_fields` since then).
 *
 * Only these keys of the data of an entry change; the entry and its other fields stay. Repeatable. No
 * rollback: the ids stay in the records themselves.
 */
class m261211_200000__update_cms_log__contract_ids extends Migration
{
    public function safeUp()
    {
        $changed = 0;
        $query = (new \yii\db\Query())->from('{{%cms_log}}')->select(['id', 'data'])
            ->andWhere(['or', ['like', 'data', '"cms_contract_id"'], ['like', 'data', '"parent_id"'], ['like', 'data', '"replaces_contract_id"']])
            ->andWhere(['or',
                ['like', 'model_code', 'CmsDeal'], ['like', 'sub_model_code', 'CmsDeal'],
                ['like', 'model_code', 'CmsContract'], ['like', 'sub_model_code', 'CmsContract'],
            ])->orderBy(['id' => SORT_ASC]);
        $isOf = static fn(array $row, string $class): bool => substr((string)$row['model_code'], -strlen($class)) === $class
            || substr((string)$row['sub_model_code'], -strlen($class)) === $class;
        $word = static fn($id): string => (int)$id ? 'указан' : 'не указан';
        foreach ((clone $query)->addSelect(['model_code', 'sub_model_code'])->each(200, $this->db) as $row) {
            $data = json_decode((string)$row['data'], true);
            if (!is_array($data)) {
                continue;
            }
            $before = $data;
            if ($isOf($row, 'CmsDeal') && isset($data['cms_contract_id']) && is_array($data['cms_contract_id'])) {
                $entry = $data['cms_contract_id'];
                unset($data['cms_contract_id']);
                $isUpdate = array_key_exists('old_value', $entry);
                $new = $isUpdate && (int)$entry['old_value'] && (int)($entry['value'] ?? 0) ? 'указан другой' : $word($entry['value'] ?? null);
                $data['contract'] = ['name' => 'Договор', 'value' => $new, 'as_text' => $new]
                    + ($isUpdate ? ['old_value' => $word($entry['old_value']), 'old_as_text' => $word($entry['old_value'])] : []);
            }
            if ($isOf($row, 'CmsContract')) {
                unset($data['parent_id'], $data['replaces_contract_id']);
            }
            if ($data === $before) {
                continue;
            }
            $this->db->createCommand()->update('{{%cms_log}}', ['data' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => (int)$row['id']])->execute();
            $changed++;
        }
        if (!$this->compact) {
            echo "    > cms_log: записей без id договора теперь — ".$changed."\n";
        }
    }

    public function safeDown()
    {
        return true;
    }
}
