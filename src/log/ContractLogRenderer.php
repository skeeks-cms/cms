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
            ContractFeed::TYPE_REPLACED => ['history', CmsLogEntry::TONE_WARNING],
            ContractFeed::TYPE_REPLACES => ['history', CmsLogEntry::TONE_NEUTRAL],
            ContractFeed::TYPE_UNREPLACED => ['history', CmsLogEntry::TONE_NEUTRAL],
            ContractFeed::TYPE_PROOF_RESET => ['edit', CmsLogEntry::TONE_WARNING],
            ContractFeed::TYPE_SEND_RECALLED => ['edit', CmsLogEntry::TONE_WARNING],
        ][$log->log_type] ?? ['file-text', CmsLogEntry::TONE_NEUTRAL];
        $name = (string)($log->sub_model_as_text ?: 'Договор');
        $details = trim((string)$log->comment) !== '' ? [Html::encode((string)$log->comment)] : [];
        // The other contract of a replacement is not in the text (the feed is read by employees who may not see
        // it): it is named here, as a link, only for a viewer who sees it.
        $otherId = (int)($data['other_contract_id'] ?? 0);
        if ($otherId && ($other = $this->visibleContract($otherId))) {
            $details[] = ($log->log_type === ContractFeed::TYPE_REPLACES ? 'Прежний договор: ' : 'Новый договор: ')
                .Html::a(Html::encode($other->asText()), Url::to(['/cms/admin-cms-contract/view', 'pk' => $otherId]), ['data-pjax' => 0, 'target' => '_blank']);
        }
        // The same for the agreement that changed the term of the contract (`addendum_id`).
        $addendumId = $log->log_type === ContractFeed::TYPE_TERM_CHANGED ? (int)($data['addendum_id'] ?? 0) : 0;
        if ($addendumId && ($addendum = $this->visibleContract($addendumId))) {
            $details[] = 'Соглашение: '
                .Html::a(Html::encode($addendum->asText()), Url::to(['/cms/admin-cms-contract/view', 'pk' => $addendumId]), ['data-pjax' => 0, 'target' => '_blank']);
        }

        return new CmsLogEntry([
            'icon' => $icon,
            'tone' => $tone,
            'title' => (string)(ContractFeed::labels()[$log->log_type] ?? 'Договор'),
            // The card of the contract checks the access itself.
            'summary' => $id
                ? Html::a(Html::encode($name), Url::to(['/cms/admin-cms-contract/view', 'pk' => $id]), ['data-pjax' => 0, 'target' => '_blank'])
                : Html::encode($name),
            'details' => $details,
        ]);
    }

    /** The contract when the current viewer sees it; system work has no viewer and names nothing. */
    private function visibleContract(int $id): ?CmsContract
    {
        if (!\Yii::$app->has('user') || !(\Yii::$app->user instanceof \yii\web\User) || \Yii::$app->user->isGuest) {
            return null;
        }

        return CmsContract::find()->forManager()->andWhere([CmsContract::tableName().'.id' => $id])->one();
    }

    public function feedVisibleCondition($user, string $logTable): array
    {
        return [$logTable.'.sub_model_id' => CmsContract::find()->forManager($user)->select(CmsContract::tableName().'.id')];
    }
}
