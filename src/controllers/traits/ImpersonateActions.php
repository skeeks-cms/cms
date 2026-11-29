<?php

namespace skeeks\cms\controllers\traits;

use skeeks\cms\backend\BackendAction;
use skeeks\cms\backend\actions\BackendModelAction;
use skeeks\cms\components\Impersonation;
use yii\web\ForbiddenHttpException;

/**
 * «Войти как…» in the client and employee cards (components\Impersonation):
 * a small window that issues a one-time link and shows it once with
 * «Скопировать». Visible only to who may log in as this user.
 */
trait ImpersonateActions
{
    protected function impersonateAction(): array
    {
        return [
            'class'          => BackendModelAction::class,
            'isVisible'      => false,
            'name'           => 'Войти как пользователь',
            'generateAccess' => false,
            'size'           => BackendAction::SIZE_SMALL,
            'callback'       => [$this, 'impersonate'],
            'accessCallback' => function () {
                return $this->model && \Yii::$app->has('impersonation') && \Yii::$app->impersonation->canIssueFor($this->model);
            },
        ];
    }

    public function impersonate()
    {
        /** @var Impersonation $impersonation */
        $impersonation = \Yii::$app->impersonation;
        $url = null;
        $error = null;
        if (\Yii::$app->request->isPost) {
            try {
                [, $url] = $impersonation->issue($this->model);
            } catch (ForbiddenHttpException $e) {
                $error = $e->getMessage();
            }
        }
        // The link is shown once and must not stay in any cache.
        \Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return $this->render('@skeeks/cms/views/admin-user/impersonate', [
            'model'   => $this->model,
            'url'     => $url,
            'error'   => $error,
            'minutes' => (int)round($impersonation->linkLifetime / 60),
        ]);
    }
}
