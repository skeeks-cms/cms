<?php

use yii\db\Migration;
use yii\db\Query;
use yii\helpers\Json;

/**
 * Договоры в CRM, шаг Д1-2 — the control of services without a contract in
 * the lists people already use:
 *
 * - «Услуги» (`admin-cms-deal`): the ready tabs «Действующие без договора» and
 *   «Договор истёк или расторгнут» for every site (a site that already has a
 *   public tab with that name keeps it); the column «Договор» and the filter
 *   «Договор» are added to the views already saved;
 * - «Компании»: the column «Договоры» (the number of acting ones) after
 *   «Просроченные услуги» in the saved views that show it — the ready filter
 *   «Есть услуги без договора» is an option of the existing filter;
 * - «Клиенты»: the filter «Услуги без договора» in the saved views.
 *
 * A saved view keeps its own visible columns and filters, so the code
 * defaults alone would not reach it; the other settings of a view stay.
 * Repeating the migration adds nothing twice.
 */
class m261210_130000__update_backend_showing__contract_control extends Migration
{
    private const GRID = 'skeeks\\cms\\backend\\widgets\\GridViewWidget';
    private const FILTERS = 'skeeks\\cms\\backend\\widgets\\FiltersWidget';

    private const DEAL_KEY = 'cms/admin-cms-deal/index';
    private const DEAL_FILTER = 'contract_control';
    private const DEAL_COLUMN = 'contract';
    private const DEAL_FILTERS = ['id', 'name', 'cms_deal_type_id', 'is_active', self::DEAL_FILTER];

    /** name => [priority, the value of the filter «Договор»] */
    private const DEAL_TABS = [
        'Действующие без договора' => [800, 'active_none'],
        'Договор истёк или расторгнут' => [810, 'ended'],
    ];

    private const COMPANY_KEY = 'cms/admin-cms-company/index';
    private const COMPANY_COLUMN = 'countContracts';

    private const CLIENT_KEY = 'cms/admin-user/index';
    private const CLIENT_FILTER = 'deals_no_contract';

    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%backend_showing}}', true) === null) {
            return;
        }
        $after = static function (string $column, string $anchor): callable {
            return static function (array $columns) use ($column, $anchor) {
                if (in_array($column, $columns, true) || ($at = array_search($anchor, $columns, true)) === false) {
                    return $columns;
                }
                array_splice($columns, (int)$at + 1, 0, [$column]);

                return $columns;
            };
        };
        $add = static fn(string $filter): callable => static fn(array $filters) => in_array($filter, $filters, true) ? $filters : array_merge($filters, [$filter]);

        $this->change(self::DEAL_KEY, $after(self::DEAL_COLUMN, 'client'), $add(self::DEAL_FILTER));
        $this->change(self::COMPANY_KEY, $after(self::COMPANY_COLUMN, 'countDeals'), null);
        $this->change(self::CLIENT_KEY, null, $add(self::CLIENT_FILTER));

        $now = time();
        foreach ((new Query())->select('id')->from('{{%cms_site}}')->column($this->db) as $siteId) {
            $names = (new Query())->select('name')->from('{{%backend_showing}}')
                ->andWhere(['key' => self::DEAL_KEY, 'cms_site_id' => (int)$siteId, 'cms_user_id' => null])->column($this->db);
            foreach (self::DEAL_TABS as $name => [$priority, $value]) {
                if (in_array($name, $names, true)) {
                    continue;
                }
                $this->insert('{{%backend_showing}}', [
                    'created_at' => $now,
                    'updated_at' => $now,
                    'cms_user_id' => null,
                    'cms_site_id' => (int)$siteId,
                    'is_default' => 0,
                    'key' => self::DEAL_KEY,
                    'name' => $name,
                    'priority' => $priority,
                    'config_jsoned' => Json::encode([self::FILTERS => [self::DEAL_KEY => [
                        'visibleFilters' => self::DEAL_FILTERS,
                        'filterValues' => [self::DEAL_FILTER => $value] + array_fill_keys(self::DEAL_FILTERS, ''),
                    ]]]),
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
        $this->delete('{{%backend_showing}}', ['key' => self::DEAL_KEY, 'cms_user_id' => null, 'created_by' => null, 'name' => array_keys(self::DEAL_TABS)]);

        $without = static fn(string $value): callable => static fn(array $list) => array_values(array_diff($list, [$value]));
        $this->change(self::DEAL_KEY, $without(self::DEAL_COLUMN), $without(self::DEAL_FILTER));
        $this->change(self::COMPANY_KEY, $without(self::COMPANY_COLUMN), null);
        $this->change(self::CLIENT_KEY, null, $without(self::CLIENT_FILTER));
    }

    private function change(string $key, ?callable $visibleColumns, ?callable $visibleFilters): void
    {
        foreach ((new Query())->from('{{%backend_showing}}')->andWhere(['key' => $key])->all($this->db) as $row) {
            $config = $row['config_jsoned'] ? Json::decode($row['config_jsoned']) : [];
            $before = $config;
            if ($visibleColumns && isset($config[self::GRID][$key]['visibleColumns']) && is_array($config[self::GRID][$key]['visibleColumns'])) {
                $config[self::GRID][$key]['visibleColumns'] = $visibleColumns($config[self::GRID][$key]['visibleColumns']);
            }
            if ($visibleFilters && isset($config[self::FILTERS][$key]['visibleFilters']) && is_array($config[self::FILTERS][$key]['visibleFilters'])) {
                $config[self::FILTERS][$key]['visibleFilters'] = $visibleFilters($config[self::FILTERS][$key]['visibleFilters']);
            }
            if ($config !== $before) {
                $this->update('{{%backend_showing}}', ['config_jsoned' => Json::encode($config)], ['id' => (int)$row['id']]);
            }
        }
    }
}
