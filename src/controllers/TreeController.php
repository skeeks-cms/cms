<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 * @author Semenov Alexander <semenov@skeeks.com>
 */

namespace skeeks\cms\controllers;

use skeeks\cms\base\Controller;
use skeeks\cms\helpers\UrlHelper;
use skeeks\cms\models\CmsTree;
use skeeks\cms\validators\ViewNameValidator;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * @property CmsTree $model
 *
 * Class TreeController
 * @package skeeks\cms\controllers
 */
class TreeController extends Controller
{
    /**
     * @var CmsTree
     */
    public $_model = false;

    public function init()
    {
        if ($this->model && \Yii::$app->cmsToolbar) {
            $controller = \Yii::$app->createController('cms/admin-tree')[0];
            $adminControllerRoute = [
                '/cms/admin-tree/update',
                $controller->requestPkParamName => $this->model->{$controller->modelPkAttribute}
            ];

            $urlEditModel = \skeeks\cms\backend\helpers\BackendUrlHelper::createByParams($adminControllerRoute)
                ->enableEmptyLayout()
                ->url;

            \Yii::$app->cmsToolbar->editUrl = $urlEditModel;
        }

        parent::init();
    }

    /**
     * @return array|bool|null|CmsTree|\yii\db\ActiveRecord
     */
    public function getModel()
    {
        if ($this->_model !== false) {
            return $this->_model;
        }

        if (!$id = \Yii::$app->request->get('id')) {
            $this->_model = null;
            return false;
        }

        $this->_model = \Yii::$app->cms->currentTree;
        if (!$this->_model) {
            $this->_model = CmsTree::find()->where([
                'id' => $id
            ])->one();
        }


        return $this->_model;
    }

    /**
     * @return $this|string
     * @throws NotFoundHttpException
     */
    public function actionView()
    {
        if (!$this->model) {
            throw new NotFoundHttpException(\Yii::t('skeeks/cms', 'Page not found'));
        }

        \Yii::$app->cms->setCurrentTree($this->model);
        \Yii::$app->breadcrumbs->setPartsByTree($this->model);

        if ($this->model->redirect || $this->model->redirect_tree_id) {
            return \Yii::$app->response->redirect($this->model->url, $this->model->redirect_code);
        }

        if ($this->model->isCanonical) {
            \Yii::$app->seo->setCanonical($this->model->canonicalUrl);
        }

        if (!$this->model->isAllowIndex) {
            \Yii::$app->seo->setNoIndexNoFollow();
        }

        $viewFile = $this->_viewFile();

        $this->_initStandartMetaData();

        return $this->render($viewFile, [
            'model' => $this->model
        ]);
    }

    /**
     * The own view of the section, otherwise the one of its type. An own view that is no more (its package or theme was taken away) is
     * replaced by the one of the type as well: the page stays open with the text of the section. An error inside of a view stays an error.
     */
    protected function _viewFile(): string
    {
        $own = $this->model->view_file;
        // The theme and the project come first: they may have their own view of this name.
        $file = $own ? ViewNameValidator::forRender($own) : null;
        foreach ($own ? [$file, \Yii::$app->skeeks->treeViewFile($own)] : [] as $found) {
            if ($found && $this->hasView($found)) {
                return $found;
            }
        }
        $type = $this->model->treeType;
        $ofType = $type ? ($type->view_file ?: $type->code) : $this->action->id;
        $instead = ViewNameValidator::forRender($ofType);
        if (!$own) {
            return $instead;
        }
        \Yii::error('Page template «'.$own.'» of section #'.$this->model->id.' is not found'.($this->hasView($instead) ? ', «'.$ofType.'» of its type is shown instead' : ''), __METHOD__);

        return $this->hasView($instead) ? $instead : $file;
    }

    /**
     * @return $this
     */
    protected function _initStandartMetaData()
    {
        $model = $this->model;

        //Заголовок
        if (!$title = \Yii::$app->skeeks->metaText($model->meta_title)) {
            if (isset($model->seoName)) {
                $title = $model->seoName;
            }
        }

        $this->view->title = $title;
        $this->view->registerMetaTag([
            'property' => 'og:title',
            'content'  => $title,
        ], 'og:title');

        //Ключевые слова
        if ($meta_keywords = $model->meta_keywords) {
            $this->view->registerMetaTag([
                "name" => 'keywords',
                "content" => $meta_keywords
            ], 'keywords');
        }


        //Описание
        if ($meta_descripption = \Yii::$app->skeeks->metaText($model->meta_description, true)) {
            $description = $meta_descripption;
        } elseif ($model->description_short) {
            $description = $model->description_short;
        } else {
            if (isset($model->name)) {
                if ($model->name != $model->seoName) {
                    $description = $model->seoName;
                } else {
                    $description = $model->name;
                }
            }
        }

        // The text of a live block is no HTML any more: «<5 mm» is not a tag there.
        if (!$meta_descripption || $meta_descripption === (string)$model->meta_description) {
            $description = trim(strip_tags($description));
        }

        $this->view->registerMetaTag([
            "name" => 'description',
            "content" => $description
        ], 'description');

        $this->view->registerMetaTag([
            'property' => 'og:description',
            'content'  => $description,
        ], 'og:description');

        //Картика
        $imageAbsoluteSrc = null;
        if ($model->image_id) {
            $imageAbsoluteSrc = $model->image->absoluteSrc;
        } elseif ($model->image_full_id) {
            $imageAbsoluteSrc = $model->fullImage->absoluteSrc;
        }
        if ($imageAbsoluteSrc) {
            $this->view->registerMetaTag([
                'property' => 'og:image',
                'content'  => $imageAbsoluteSrc,
            ], 'og:image');
        }

        //Без своей картинки — карточка превью с заголовком и разделом (подставит view в конце страницы)
        if (\Yii::$app->has('ogImage')) {
            $parent = $model->level > 1 ? $model->parent : null;
            //Корень называется «Главная страница» — для карточки берём заголовок или название сайта
            $cardTitle = $model->level == 0 ? ($model->seo_h1 ?: ($model->meta_title ? $title : \Yii::$app->skeeks->site->name)) : $model->seoName;
            \Yii::$app->get('ogImage')->setPage($cardTitle, $parent ? $parent->name : null);
        }


        $this->view->registerMetaTag([
            'property' => 'og:url',
            'content'  => $model->getUrl(true),
        ], 'og:url');

        $this->view->registerMetaTag([
            'property' => 'og:type',
            'content'  => 'website',
        ], 'og:type');

        return $this;
    }
}
