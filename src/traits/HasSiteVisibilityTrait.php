<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\traits;

use yii\db\ActiveQuery;

/**
 * A contact of the site that can be hidden from its visitors instead of being deleted: a phone, an email, an address, a social link.
 *
 * Relations of the site (CmsSite::$cmsSitePhones and the like) give only the shown ones, so a theme or a project does not have to ask. Whoever
 * needs all of them (the administration, the API) reads the model itself.
 *
 * @property int $is_active
 */
trait HasSiteVisibilityTrait
{
    /** Between the update of the code and the migration there is no column yet: everything is shown, as before. */
    public static function hasSiteVisibility(): bool
    {
        return static::getTableSchema()->getColumn('is_active') !== null;
    }

    /** Only those the visitors of the site may see. */
    public static function onlyVisible(ActiveQuery $query): ActiveQuery
    {
        return static::hasSiteVisibility() ? $query->andWhere([static::tableName().'.is_active' => 1]) : $query;
    }

    public function getIsHiddenOnSite(): bool
    {
        return static::hasSiteVisibility() && !$this->is_active;
    }

    protected function siteVisibilityRules(): array
    {
        return static::hasSiteVisibility() ? [
            [['is_active'], 'default', 'value' => 1],
            [['is_active'], 'boolean'],
        ] : [];
    }

    protected function siteVisibilityLabels(): array
    {
        return ['is_active' => 'Показывать на сайте'];
    }

    protected function siteVisibilityHints(): array
    {
        return ['is_active' => 'Если выключить, посетители не увидят эту запись нигде на сайте, а здесь она останется, и её можно будет вернуть.'];
    }
}
