<?php

use yii\db\Migration;
use yii\db\Query;
use yii\helpers\Json;

/**
 * The ready tabs of «Договоры» (AdminCmsContractController, Д1-1): «Все» —
 * the default one, «Черновики», «Отправлены, не подписаны», «Нет нашего
 * экземпляра», «Нет подписи контрагента», «Срок отказа близко», «Истекли».
 * Public tabs of every site; a site that already has named tabs of the
 * section keeps them, an unnamed default tab made by the first opening of the
 * section becomes «Все». The tabs about services come with step Д1-2.
 */
class m261210_110000__insert_backend_showing__cms_contract extends Migration
{
    private const KEY = 'cms/admin-cms-contract/index';
    private const WIDGET = 'skeeks\\cms\\backend\\widgets\\FiltersWidget';
    private const FILTERS = ['q', 'state', 'cms_contract_type_id', 'sign', 'control', 'send_method', 'company', 'client', 'worker', 'end', 'our_contractor', 'with_children'];

    /** name => [priority, filter values] */
    private const TABS = [
        'Все' => [10, []],
        'Черновики' => [20, ['state' => 'draft']],
        'Отправлены, не подписаны' => [30, ['control' => 'sent_unsigned']],
        'Нет нашего экземпляра' => [40, ['control' => 'no_our_copy']],
        'Нет подписи контрагента' => [50, ['control' => 'no_party_sign']],
        'Срок отказа близко' => [60, ['control' => 'refusal_soon']],
        'Истекли' => [70, ['state' => 'expired']],
    ];

    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%backend_showing}}', true) === null) {
            return;
        }
        $now = time();
        foreach ((new Query())->select('id')->from('{{%cms_site}}')->column($this->db) as $siteId) {
            $rows = (new Query())->from('{{%backend_showing}}')->andWhere(['key' => self::KEY, 'cms_site_id' => (int)$siteId, 'cms_user_id' => null])->all($this->db);
            if (array_filter($rows, static fn(array $row) => trim((string)$row['name']) !== '')) {
                continue;
            }
            // The unnamed default tab of the first opening becomes «Все».
            $default = null;
            foreach ($rows as $row) {
                if ((int)$row['is_default'] === 1) {
                    $default = $row;
                    break;
                }
            }
            foreach (self::TABS as $name => [$priority, $values]) {
                $columns = [
                    'updated_at' => $now,
                    'name' => $name,
                    'priority' => $priority,
                    'config_jsoned' => Json::encode([self::WIDGET => [self::KEY => [
                        'visibleFilters' => self::FILTERS,
                        'filterValues' => $values + array_fill_keys(self::FILTERS, ''),
                    ]]]),
                ];
                if ($name === 'Все' && $default) {
                    $this->update('{{%backend_showing}}', $columns, ['id' => (int)$default['id']]);
                    continue;
                }
                $this->insert('{{%backend_showing}}', $columns + [
                    'created_at' => $now,
                    'cms_user_id' => null,
                    'cms_site_id' => (int)$siteId,
                    'is_default' => $name === 'Все' ? 1 : 0,
                    'key' => self::KEY,
                ]);
            }
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%backend_showing}}', true) === null) {
            return;
        }
        // Only the tabs this migration inserted (they have no author): a public tab a person made under the same name stays.
        $this->delete('{{%backend_showing}}', ['key' => self::KEY, 'cms_user_id' => null, 'created_by' => null, 'name' => array_keys(self::TABS)]);
    }
}
