<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\widgets\admin;

use skeeks\cms\backend\widgets\FiltersWidget;
use skeeks\cms\crm\WorkerVisibilityFilter;

/**
 * The filters of a list with «Доступны сотруднику» ({@see WorkerVisibilityFilter}):
 * the administrator always sees the selector, also in a representation saved
 * before it existed; anybody else never does.
 */
class WorkerFiltersWidget extends FiltersWidget
{
    public function init()
    {
        if (!isset($this->configBehaviorData['configClassName'])) {
            // Representations saved before this class keep their key (FiltersWidget or a former subclass).
            $this->configBehaviorData['configClassName'] = FiltersWidget::class;
            $behavior = $this->configBehavior;
            if (!$behavior->configStorage->fetch($behavior)) {
                $behavior->configClassName = static::class;
                if (!$behavior->configStorage->fetch($behavior)) {
                    $behavior->configClassName = FiltersWidget::class;
                }
            }
            $this->configBehaviorData['configClassName'] = $behavior->configClassName;
        }

        parent::init();
    }

    protected function _applyFilters()
    {
        $this->visibleFilters = array_values(array_diff((array)$this->visibleFilters, [WorkerVisibilityFilter::ATTRIBUTE]));
        if (WorkerVisibilityFilter::isAllowed()) {
            $this->visibleFilters[] = WorkerVisibilityFilter::ATTRIBUTE;
        }

        return parent::_applyFilters();
    }
}
