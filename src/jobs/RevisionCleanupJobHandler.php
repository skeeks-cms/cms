<?php
namespace skeeks\cms\jobs;

use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;
use skeeks\cms\revision\Revisions;

/**
 * Removes the history of texts of deleted records and what is over the limits of siteRevisions.
 */
class RevisionCleanupJobHandler extends AbstractJobHandler
{
    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $reporter->setTotal(null);
        $revisions = Revisions::instance();
        $removed = $revisions ? $revisions->cleanup() : 0;
        if ($removed) {
            $reporter->countSuccess($removed);
        }
        $reporter->setResult(['removed' => $removed]);
        $reporter->setStage('completed');
    }
}
