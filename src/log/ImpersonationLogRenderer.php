<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\log;

use skeeks\cms\components\Impersonation;
use skeeks\cms\models\CmsLog;
use yii\helpers\Html;

/**
 * A record of the journal «Вход под пользователем» (components\Impersonation,
 * log type `impersonation`): issue of a link, login, logout, refusal.
 */
class ImpersonationLogRenderer extends CmsLogEntryRenderer
{
    public function entry(CmsLog $log): CmsLogEntry
    {
        $data = is_array($log->data) ? $log->data : [];
        $event = (string)($data['event'] ?? '');
        $titles = [
            Impersonation::EVENT_ISSUE  => 'Вход под пользователем: выпущена ссылка',
            Impersonation::EVENT_LOGIN  => 'Вход под пользователем',
            Impersonation::EVENT_LOGOUT => 'Вход под пользователем: выход',
            Impersonation::EVENT_DENY   => 'Вход под пользователем: отказ',
        ];
        $details = [];
        if (!empty($data['admin_name'])) {
            $details[] = 'Администратор: '.Html::encode($data['admin_name']);
        }
        if (!empty($data['target_name'])) {
            $details[] = 'Пользователь: '.Html::encode($data['target_name']);
        }
        if (!empty($data['route'])) {
            $details[] = 'Действие: '.Html::encode($data['route']);
        }
        // The entry is in the client card feed: the address is shown only to who may log in as users.
        if (!empty($data['ip']) && \Yii::$app->has('user') && \Yii::$app->user->can(Impersonation::PERMISSION)) {
            $details[] = 'IP: '.Html::encode($data['ip']);
        }

        return new CmsLogEntry([
            'icon'    => $event === Impersonation::EVENT_DENY ? 'alert-circle' : 'key',
            'tone'    => $event === Impersonation::EVENT_DENY ? CmsLogEntry::TONE_DANGER
                : ($event === Impersonation::EVENT_LOGIN ? CmsLogEntry::TONE_WARNING : CmsLogEntry::TONE_NEUTRAL),
            'title'   => $titles[$event] ?? 'Вход под пользователем',
            'summary' => Html::encode((string)$log->comment),
            'details' => $details,
        ]);
    }
}
