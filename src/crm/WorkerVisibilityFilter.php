<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\crm;

use skeeks\cms\backend\widgets\FiltersWidget;
use skeeks\cms\models\CmsUser;
use skeeks\cms\queryfilters\QueryFiltersEvent;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\widgets\admin\WorkerFiltersWidget;
use skeeks\yii2\form\fields\SelectField;
use yii\helpers\ArrayHelper;

/**
 * The filter «Доступны сотруднику» of a list (owner's decision 29.11.2026):
 * only an administrator chooses an employee and sees the records that
 * employee sees — the same visibility rule of the records
 * (`forManager($worker)` of the list query, or $scope), added to the viewer's
 * own scope, never replacing it. One implementation for every list:
 * services, hosting, payments, promotion, product bases.
 *
 *     $actions['index'] = WorkerVisibilityFilter::apply($actions['index']);
 */
class WorkerVisibilityFilter
{
    const ATTRIBUTE = 'available_for_user_id';

    const LABEL = 'Доступны сотруднику';

    /** The current user may choose an employee: an administrator. */
    public static function isAllowed(): bool
    {
        return \Yii::$app->has('user') && !\Yii::$app->user->isGuest
            && \Yii::$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS);
    }

    /** The employees who may be chosen: active ones (a deactivated employee may keep is_worker). */
    public static function workersQuery()
    {
        return CmsUser::find()->isWorker()->andWhere([CmsUser::tableName().'.is_active' => 1]);
    }

    /** An active employee by id, null for anybody else. */
    public static function worker($id): ?CmsUser
    {
        $id = (int)$id;

        return $id > 0 ? self::workersQuery()->andWhere([CmsUser::tableName().'.id' => $id])->one() : null;
    }

    /** {@see apply()} to the `index` of the actions of a controller, when it has one. */
    public static function applyToActions(array $actions, ?callable $scope = null): array
    {
        if (isset($actions['index']) && is_array($actions['index'])) {
            $actions['index'] = self::apply($actions['index'], $scope);
        }

        return $actions;
    }

    /**
     * The config of an index action with the filter; unchanged for a
     * non-administrator or a list without filters.
     *
     * @param array         $index the index action config
     * @param callable|null $scope function ($query, CmsUser $worker): the records the worker sees;
     *                             default `$query->forManager($worker)`
     */
    public static function apply(array $index, ?callable $scope = null): array
    {
        if (!self::isAllowed() || (array_key_exists('filters', $index) && $index['filters'] === false)) {
            return $index;
        }
        $class = $index['filters']['class'] ?? null;
        if ($class === null || $class === FiltersWidget::class) {
            $index['filters']['class'] = WorkerFiltersWidget::class;
        }
        $index['filters']['visibleFilters'][] = self::ATTRIBUTE;
        $model = &$index['filters']['filtersModel'];
        $model['attributeDefines'][] = self::ATTRIBUTE;
        $model['attributeLabels'][self::ATTRIBUTE] = self::LABEL;
        // Any integer passes: 0 or an unknown id must give an empty list, not drop the filter.
        $model['rules'][] = [self::ATTRIBUTE, 'integer'];
        $model['fields'][self::ATTRIBUTE] = [
            'class' => SelectField::class,
            'label' => self::LABEL,
            'items' => ArrayHelper::map(self::workersQuery()->all(), 'id', 'asText'),
            'on apply' => static function (QueryFiltersEvent $e) use ($scope) {
                $value = $e->field->value;
                // Not chosen — no filter; any other value (0, an unknown id) — an employee or nothing.
                if (!self::isAllowed() || $value === null || $value === '' || $value === []) {
                    return;
                }
                $worker = self::worker($value);
                if (!$worker) {
                    $e->dataProvider->query->andWhere('0=1');
                    return;
                }
                // Added to the viewer's scope, never replacing it.
                $scope ? $scope($e->dataProvider->query, $worker) : $e->dataProvider->query->forManager($worker);
            },
        ];

        return $index;
    }
}
