<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\controllers;

use skeeks\cms\components\Impersonation;
use Yii;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;

/**
 * `/cms/impersonate#<token>`: the one-time link «Войти как пользователь»
 * (components\Impersonation). GET shows a page with a button and never
 * uses the link (link previews of messengers and mail cannot spend it);
 * the token is in the fragment and comes only in the POST of that button.
 * `exit` ends an impersonated login (the bar «Вы вошли как …»).
 */
class ImpersonateController extends Controller
{
    public $layout = false;

    public function behaviors()
    {
        return [
            'verbs' => [
                'class'   => VerbFilter::class,
                'actions' => ['exit' => ['post']],
            ],
        ];
    }

    public function actionIndex()
    {
        $this->noCache();
        /** @var Impersonation $impersonation */
        $impersonation = Yii::$app->impersonation;
        $error = null;
        if (Yii::$app->request->isPost) {
            try {
                $target = $impersonation->consume((string)Yii::$app->request->post('token', ''));
                return $this->redirect($impersonation->homeUrl($target));
            } catch (ForbiddenHttpException $e) {
                $error = $e->getMessage();
                Yii::$app->response->statusCode = 403;
            }
        }

        return $this->render('index', [
            'error'   => $error,
            'current' => Yii::$app->user->isGuest ? null : Yii::$app->user->identity,
            'ready'   => $impersonation->isReady(),
        ]);
    }

    public function actionExit()
    {
        $this->noCache();
        if (!Yii::$app->user->isGuest) {
            Yii::$app->impersonation->endLogin();
        }

        return $this->render('index', ['error' => null, 'current' => null, 'ready' => true, 'exited' => true]);
    }

    private function noCache(): void
    {
        $headers = Yii::$app->response->headers;
        $headers->set('Cache-Control', 'no-store');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('X-Robots-Tag', 'noindex, nofollow');
    }
}
