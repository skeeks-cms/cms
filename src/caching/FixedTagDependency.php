<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\caching;

use yii\caching\TagDependency;

/**
 * Reads the tags once, when asked before the data are loaded. The ordinary dependency reads them on writing to the cache: a record saved between the
 * load and the write would leave the old data under the new tag until they expire.
 */
class FixedTagDependency extends TagDependency
{
    /**
     * {@inheritdoc}
     */
    public function evaluateDependency($cache)
    {
        if ($this->data === null) {
            parent::evaluateDependency($cache);
        }
    }
}
