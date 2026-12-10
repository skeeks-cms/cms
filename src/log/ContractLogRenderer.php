<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\log;

use skeeks\cms\contract\ContractFeed;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsLog;
use yii\helpers\Html;
use yii\helpers\Url;

/**
 * The marks of a contract in a feed (contract\ContractFeed): the contract as
 * a link and what happened. In a limited client feed only the entries of the
 * contracts the employee sees are shown.
 */
class ContractLogRenderer extends CmsLogEntryRenderer implements CmsLogFeedVisibilityInterface
{
    public function entry(CmsLog $log): CmsLogEntry
    {
        $data = is_array($log->data) ? $log->data : [];
        $id = (int)($data['id'] ?? $log->sub_model_id);
        [$icon, $tone] = [
            ContractFeed::TYPE_SENT => ['send', CmsLogEntry::TONE_ACCENT],
            ContractFeed::TYPE_SIGNED_OUR => ['check-circle', CmsLogEntry::TONE_ACCENT],
            // An action of the client.
            ContractFeed::TYPE_SIGNED_PARTY => ['check-circle', CmsLogEntry::TONE_SUCCESS],
            ContractFeed::TYPE_REFUSAL => ['history', CmsLogEntry::TONE_WARNING],
            ContractFeed::TYPE_TERMINATED => ['file-text', CmsLogEntry::TONE_DANGER],
            ContractFeed::TYPE_REOPENED => ['edit', CmsLogEntry::TONE_NEUTRAL],
            ContractFeed::TYPE_TERM_CHANGED => ['history', CmsLogEntry::TONE_NEUTRAL],
            ContractFeed::TYPE_PROLONGED => ['history', CmsLogEntry::TONE_SUCCESS],
            ContractFeed::TYPE_FILE => ['file-text', CmsLogEntry::TONE_NEUTRAL],
        ][$log->log_type] ?? ['file-text', CmsLogEntry::TONE_NEUTRAL];
        $name = (string)($log->sub_model_as_text ?: 'Договор');

        return new CmsLogEntry([
            'icon' => $icon,
            'tone' => $tone,
            'title' => (string)(ContractFeed::labels()[$log->log_type] ?? 'Договор'),
            // The card of the contract checks the access itself.
            'summary' => $id
                ? Html::a(Html::encode($name), Url::to(['/cms/admin-cms-contract/view', 'pk' => $id]), ['data-pjax' => 0, 'target' => '_blank'])
                : Html::encode($name),
            'details' => trim((string)$log->comment) !== '' ? [Html::encode((string)$log->comment)] : [],
        ]);
    }

    public function feedVisibleCondition($user, string $logTable): array
    {
        return [$logTable.'.sub_model_id' => CmsContract::find()->forManager($user)->select(CmsContract::tableName().'.id')];
    }
}
