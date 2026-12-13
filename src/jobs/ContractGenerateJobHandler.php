<?php
namespace skeeks\cms\jobs;

use skeeks\cms\contract\template\ContractGenerator;
use skeeks\cms\job\contracts\JobReporterInterface;
use skeeks\cms\job\handlers\AbstractJobHandler;
use skeeks\cms\job\runtime\JobContext;

/**
 * «Сформировать файл договора по шаблону» (the job type cms.contract-generate,
 * pushed by ContractGenerator::request()).
 *
 * payload: contract_id; user_id — the employee who asked (the provider of the
 * data of the kind reads by his rights). The edition is not in the payload:
 * the job reads what the contract asks for at the moment it runs, so a
 * request made while a run was waiting is not lost. A contract that is not
 * queued any more needs nothing. A refusal a person can correct is the state
 * `error` of the contract, not a failure of the job.
 */
class ContractGenerateJobHandler extends AbstractJobHandler
{
    public function run(JobContext $context, JobReporterInterface $reporter): void
    {
        $reporter->setTotal(1);
        $userId = (int)$context->get('user_id', 0);
        $result = ContractGenerator::instance()->runQueued((int)$context->get('contract_id', 0), $userId ?: null);
        if ($result === ContractGenerator::STATUS_DONE) {
            $reporter->countSuccess();
        } elseif ($result === ContractGenerator::STATUS_ERROR) {
            $reporter->countWarning();
        } else {
            $reporter->countSkipped();
        }
        $reporter->setResult(['generation' => $result]);
        $reporter->setStage('completed');
    }
}
