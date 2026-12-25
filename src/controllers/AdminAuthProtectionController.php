<?php

namespace skeeks\cms\controllers;

use skeeks\cms\auth\AuthCodeSettings;
use skeeks\cms\backend\BackendAction;
use skeeks\cms\backend\BackendController;
use skeeks\cms\base\Component;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\rbac\CmsManager;
use yii\helpers\ArrayHelper;
use yii\widgets\ActiveForm;

/**
 * «Настройки → Защита входа»: limits of login codes of the site and what they stopped. Administrators only.
 */
class AdminAuthProtectionController extends BackendController
{
    public function init()
    {
        $this->name = 'Защита входа';
        $this->generateAccessActions = false;
        $this->permissionName = CmsManager::PERMISSION_ROLE_ADMIN_ACCESS;
        $this->defaultAction = 'index';

        parent::init();
    }

    public function actions()
    {
        return [
            'index' => [
                'class' => BackendAction::class,
                'name' => 'Защита входа',
                'icon' => 'fas fa-shield-alt',
                'priority' => 10,
                'callback' => [$this, 'settings'],
            ],
        ];
    }

    public function settings()
    {
        $site = \Yii::$app->skeeks->site;
        $component = new AuthCodeSettings();
        if ($site->is_default) {
            $component->overridePath = [Component::OVERRIDE_DEFAULT];
        } else {
            $component->overridePath = [Component::OVERRIDE_DEFAULT, Component::OVERRIDE_SITE];
            $component->cmsSite = $site;
        }
        $component->refresh();

        $request = \Yii::$app->request;
        if ($request->isAjax && $request->isPost && !$request->isPjax) {
            $component->load($request->post());
            \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

            return ActiveForm::validateMultiple(ArrayHelper::merge([$component], $component->getConfigFormModels()));
        }
        if ($request->isPost && !$request->post(RequestResponse::DYNAMIC_RELOAD_NOT_SUBMIT)) {
            if ($component->load($request->post()) && $component->validate()) {
                if ($site->is_default) {
                    $component->override = Component::OVERRIDE_DEFAULT;
                } else {
                    $component->override = Component::OVERRIDE_SITE;
                    $component->cmsSite = $site;
                }
                $saved = $component->save();
                AuthCodeSettings::reset();
                \Yii::$app->getSession()->setFlash($saved ? 'success' : 'error', $saved ? 'Сохранено' : 'Не удалось сохранить');
            } else {
                \Yii::$app->getSession()->setFlash('error', 'Проверьте значения лимитов');
            }
        }

        return $this->render('@skeeks/cms/views/admin-auth-protection/index', [
            'component' => $component,
            'guard' => \Yii::$app->authCodeGuard,
        ]);
    }
}
