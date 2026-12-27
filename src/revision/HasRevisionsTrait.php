<?php

namespace skeeks\cms\revision;

/**
 * Every save of the record keeps the history of its texts (Revisions). Overridden methods and not a behavior: a behavior would be
 * made for each record of each list shown on the site, this costs nothing until a save.
 */
trait HasRevisionsTrait
{
    /** @var array|null what Revisions::former() gave for the texts about to change */
    private $_revisionFormer;

    /** The whole update — before, the query, after — one at a time for a record whose texts change (Revisions::hold()). */
    protected function updateInternal($attributes = null)
    {
        $revisions = Revisions::instance();
        $held = $revisions ? $revisions->hold($this) : null;
        try {
            return parent::updateInternal($attributes);
        } finally {
            // Not taken by afterSave(): the save has stopped before it. The UPDATE may have been made, keep() looks into the database.
            $former = $this->_revisionFormer;
            $this->_revisionFormer = null;
            if ($former && $revisions) {
                try {
                    $revisions->keep($this, $former);
                } catch (\Throwable $e) {
                    // The exception that has stopped the save goes on, not this one.
                    \Yii::error($e, self::class);
                }
            }
            if ($held) {
                $revisions->release($held);
            }
        }
    }

    public function beforeSave($insert)
    {
        // The parent first: behaviors change the values there (pasted pictures, serialized settings).
        if (!parent::beforeSave($insert)) {
            return false;
        }
        $revisions = $insert ? null : Revisions::instance();
        $this->_revisionFormer = $revisions ? $revisions->former($this) : null;

        return true;
    }

    public function afterSave($insert, $changedAttributes)
    {
        // Before the handlers: one of them may fail or save the record once more, and the text is already replaced.
        $former = $this->_revisionFormer;
        $this->_revisionFormer = null;
        if ($former && ($revisions = Revisions::instance())) {
            $revisions->keep($this, $former);
        }
        parent::afterSave($insert, $changedAttributes);
    }
}
