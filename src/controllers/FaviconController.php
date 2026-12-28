<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\controllers;

use skeeks\cms\assets\CmsAsset;
use skeeks\cms\seo\models\CmsContentElement;
use skeeks\cms\seo\models\CmsSearchPhrase;
use yii\filters\HttpCache;
use yii\helpers\ArrayHelper;
use yii\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class FaviconController extends Controller
{
    /**
     * Повторный запрос — 304, а смена значка видна сразу: браузер каждый раз спрашивает, тот ли он ещё.
     */
    public function behaviors()
    {
        return ArrayHelper::merge(parent::behaviors(), [
            'cache' => [
                'class' => HttpCache::class,
                'only' => ['on-request'],
                'enabled' => strtolower((string) \Yii::$app->request->get('extension')) === 'ico',
                'cacheControlHeader' => 'public, no-cache',
                // Веб-сервер, который сжимает ответ, делает метку слабой сам, и точная с ней уже не совпала бы.
                'weakEtag' => true,
                'etagSeed' => function () {
                    $icon = \Yii::$app->skeeks->site->faviconSource;

                    return $icon['path'] === null ? null : $icon['type'].md5_file($icon['path']);
                },
            ],
        ]);
    }

    /**
     * @return \yii\web\Response
     */
    public function actionOnRequest($extension)
    {
        $extension = strtolower($extension);
        if ($extension === 'ico') {
            return $this->icon();
        }
        if (!in_array($extension, ["png", "jpeg", "gif", "bmp"])) {
            throw new NotFoundHttpException("favicon." . $extension . " is not found!");
        }

        $data = pathinfo(\Yii::$app->skeeks->site->faviconUrl);
        $siteExtension = strtolower(ArrayHelper::getValue($data, "extension"));

        //Если на сайт загружена фавион с тем же ресширением показываем, иначе нет.
        if ($siteExtension == $extension) {
            //вывести фавикон

            \Yii::$app->response->format = \yii\web\Response::FORMAT_RAW;
            \Yii::$app->response->headers->add('content-type', \Yii::$app->skeeks->site->faviconType);
            \Yii::$app->response->data = file_get_contents(\Yii::$app->skeeks->site->faviconRootSrc);
            return \Yii::$app->response;

        }

        throw new NotFoundHttpException("favicon." . $extension . " is not found!");
    }

    /**
     * /favicon.ico: загруженный значок, какого бы формата он ни был. Файл favicon.ico в папке сайта сюда не доходит: его отдаёт сам веб-сервер.
     */
    private function icon(): Response
    {
        $icon = \Yii::$app->skeeks->site->faviconSource;
        $response = \Yii::$app->response;
        if ($icon['path'] === null) {
            if ($icon['url'] === '') {
                throw new NotFoundHttpException("favicon.ico is not found!");
            }

            return $response->redirect($icon['url'], 302);
        }
        $response->format = Response::FORMAT_RAW;
        $response->headers->set('Content-Type', $icon['type']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if ($icon['type'] === 'image/svg+xml') { // открытый по своему адресу SVG — документ сайта, а скрипты значку не нужны
            $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
        }
        $response->data = file_get_contents($icon['path']);

        return $response;
    }
}
