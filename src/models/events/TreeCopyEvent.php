<?php

namespace skeeks\cms\models\events;

use skeeks\cms\models\Tree;
use yii\base\Event;

/** Tree::EVENT_COPY: sender is the section that is copied. An exception of a handler undoes the copy. */
class TreeCopyEvent extends Event
{
    /** @var Tree the new section, already saved */
    public $copy;
}
