<?php
namespace skeeks\cms\jobs;

use skeeks\cms\contract\ContractDaily;
use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;
use skeeks\cms\models\CmsContract;

/**
 * The daily agent «Договоры: продление и напоминания» (cms/contract/daily):
 * auto-prolongation, the end of contracts after a refusal and the reminders
 * (ContractDaily::run()). Every change is conditional on the current row and
 * every notification has its event key, so a repeated or retried run gives
 * the same result.
 */
class ContractDailyJobHandler extends AbstractJobHandler
{
    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $reporter->setTotal(null);
        if (!CmsContract::ready()) {
            $reporter->setResult(['skipped' => 'the contracts migration is not applied']);
            $reporter->setStage('completed');

            return;
        }
        $result = (new ContractDaily())->run();
        if ($changed = $result['prolonged'] + $result['terminated']) {
            $reporter->countSuccess($changed);
        }
        $reporter->setResult($result);
        $reporter->setStage('completed');
    }
}
