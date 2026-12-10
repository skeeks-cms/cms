<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\console\controllers;

use skeeks\cms\contract\ContractDaily;
use skeeks\cms\models\CmsContract;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Contracts of the CRM.
 *
 *   php yii cms/contract/daily   # the daily agent: auto-prolongation, the end after a refusal, reminders
 */
class ContractController extends Controller
{
    /**
     * Продление договоров, прекращение по заявленному отказу и напоминания ответственным.
     */
    public function actionDaily()
    {
        if (!CmsContract::ready()) {
            $this->stdout("Миграция договоров ещё не применена.\n");

            return ExitCode::OK;
        }
        $result = (new ContractDaily())->run();
        $this->stdout("Договоры: продлено — {$result['prolonged']}, прекращено по отказу — {$result['terminated']}, уведомлений — {$result['notified']}.\n");

        return ExitCode::OK;
    }
}
