<?php
/**
 * AdminStorageFilesController
 *
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010-2014 SkeekS (Sx)
 * @date 25.11.2014
 * @since 1.0.0
 */

namespace skeeks\cms\controllers;

use skeeks\cms\components\storage\UnsafeUploadExtension;
use skeeks\cms\backend\BackendAction;
use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\backend\ViewBackendAction;
use skeeks\cms\backend\widgets\BackendEntityLink;
use skeeks\cms\base\DynamicModel;
use skeeks\cms\grid\DateTimeColumnData;
use skeeks\cms\grid\UserColumnData;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\models\behaviors\HasDescriptionsBehavior;
use skeeks\cms\models\CmsStorageFile;
use skeeks\cms\models\Comment;
use skeeks\cms\models\Publication;
use skeeks\cms\models\StorageFile;
use skeeks\cms\modules\admin\actions\modelEditor\AdminOneModelEditAction;
use skeeks\cms\modules\admin\controllers\helpers\rules\HasModelBehaviors;
use skeeks\cms\queryfilters\QueryFiltersEvent;
use skeeks\cms\widgets\AjaxFileUploadWidget;
use skeeks\cms\widgets\GridView;
use Yii;
use yii\base\Event;
use yii\base\WidgetEvent;
use yii\bootstrap\Alert;
use yii\db\ActiveQuery;
use yii\db\ActiveRecord;
use yii\db\Expression;
use yii\filters\VerbFilter;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\helpers\UnsetArrayValue;
use yii\web\Response;

/**
 * Class AdminStorageFilesController
 * @package skeeks\cms\controllers
 */
class AdminStorageFilesController extends BackendModelStandartController
{
    public $enableCsrfValidation = false;

    public function init()
    {
        $this->name = "Файловое хранилище";
        $this->modelClassName = StorageFile::class;

        $this->permissionName = 'cms/admin-storage-files';
        $this->generateAccessActions = true;

        parent::init();
    }

    public function behaviors()
    {
        return ArrayHelper::merge(parent::behaviors(), [
            'verbs' => [
                'class'   => VerbFilter::className(),
                'actions' => [
                    'upload' => ['post'],
                    //'remote-upload'  => ['post'],
                    /*'link-to-model'  => ['post'],
                    'link-to-models' => ['post'],*/
                ],
            ],
        ]);
    }


    public function actions()
    {
        return ArrayHelper::merge(parent::actions(),
            [
                'upload' => [
                    'generateAccess' => false,
                    'class'          => BackendAction::class,
                    'name'           => "Загрузить файлы",
                    'isVisible'      => false,
                    'priority'       => 10,
                    'callback'       => [$this, 'actionUpload'],
                ],

                'index' => [
                    'generateAccess'  => false,
                    'accessCallback'  => function () {
                        return (\Yii::$app->user->can("cms/admin-storage-files/index") || \Yii::$app->user->can("cms/admin-storage-files/index/own"));
                    },
                    'on beforeRender' => function (Event $event) {

                        $dm = new DynamicModel();
                        $dm->defineAttribute("files", 'safe');

                        $storeUploadedFilesUrl = \yii\helpers\Url::to(['store-uploaded-files']);
                        $event->content = $event->content . AjaxFileUploadWidget::widget([
                                'id'        => 'storage_file_uploader',
                                'model'     => $dm,
                                'attribute' => "files",
                                'multiple'  => true,
                            ])."<br />";

                        Yii::$app->view->registerJs(<<<JS
        sx.storage_file_uploader.bind('endUpload', function()
        {
            var files = $('#storage_file_uploader .sx-element').val() || [];
            if (!files.length) {
                return;
            }

            $.ajax({
                url: '{$storeUploadedFilesUrl}',
                type: 'POST',
                dataType: 'json',
                data: {files: files},
                success: function(response) {
                    if (response.success) {
                        window.location.reload();
                    } else {
                        alert(response.message || 'Не удалось сохранить загруженные файлы');
                    }
                },
                error: function() {
                    alert('Не удалось сохранить загруженные файлы');
                }
            });
        });
JS
                        );
                    },
                    'on init'         => function ($e) {
                        $action = $e->sender;

                    },
                    "filters"         => [
                        'visibleFilters' => [
                            'q',
                            //'id',
                        ],
                        'autoFilters'    => [
                            'id',
                        ],
                        'filtersModel'   => [
                            'fields' => [
                                'q' => [
                                    'label'          => 'Поиск',
                                    'elementOptions' => [
                                        'placeholder' => 'Поиск (название, описание)',
                                    ],
                                    'on apply'       => function (QueryFiltersEvent $e) {
                                        /**
                                         * @var $query ActiveQuery
                                         */
                                        $query = $e->dataProvider->query;

                                        if ($e->field->value) {
                                            $query->andWhere([
                                                'or',
                                                ['like', CmsStorageFile::tableName().'.id', $e->field->value],
                                                ['like', CmsStorageFile::tableName().'.name', $e->field->value],
                                                ['like', CmsStorageFile::tableName().'.cluster_file', $e->field->value],
                                                ['like', CmsStorageFile::tableName().'.original_name', $e->field->value],
                                                ['like', CmsStorageFile::tableName().'.name_to_save', $e->field->value],
                                                ['like', CmsStorageFile::tableName().'.description_short', $e->field->value],
                                                ['like', CmsStorageFile::tableName().'.description_full', $e->field->value],
                                            ]);
                                        }
                                    },
                                ],
                            ],
                        ],
                    ],
                    'grid'            => [
                        'on init'        => function (Event $event) {

                            if (!\Yii::$app->user->can("cms/admin-storage-files/index") && \Yii::$app->user->can("cms/admin-storage-files/index/own")) {
                                $query = $event->sender->dataProvider->query;
                                $query->andWhere(['created_by' => \Yii::$app->user->identity->id]);
                            }


                            /**
                             * @var $dataProvider ActiveDataProvider
                             * @var $query ActiveQuery
                             */
                            $query = $event->sender->dataProvider->query;

                            $query->andWhere(['cms_site_id' => \Yii::$app->skeeks->site->id]);
                            // A file of a contract the employee does not see is not listed: the list would give its
                            // address and preview, which the download of the same file refuses (Д1-11, В11).
                            $query->andWhere(\skeeks\cms\models\CmsContractFile::storageListCondition(\skeeks\cms\models\StorageFile::tableName().'.id'));

                            /*/**
                             * @var $query ActiveQuery
                            $query = $event->sender->dataProvider->query;
                            if ($this->content) {
                                $query->andWhere(['content_id' => $this->content->id]);
                            }*/
                        },
                        'defaultOrder'   => [
                            'created_at' => SORT_DESC,
                        ],
                        'visibleColumns' => [
                            'checkbox',
                            'actions',
                            //'id',

                            'name',
                            //'cluster_id',
                            //'mime_type',
                            //'extension',
                            'size',
                            'created_at',
                            'created_by',

                            /*'image_id',
                            'name',

                            'tree_id',
                            'additionalSections',
                            'published_at',
                            'priority',

                            'created_by',

                            'active',

                            'view',*/
                        ],
                        'columns'        => [
                            'created_by' => [
                                'class' => UserColumnData::class,
                            ],
                            'updated_by' => [
                                'class' => UserColumnData::class,
                            ],
                            'created_at' => [
                                'class' => DateTimeColumnData::class,
                            ],
                            'updated_at' => [
                                'class' => DateTimeColumnData::class,
                            ],

                            'cluster_id' => [
                                'value'  => function (StorageFile $model) {
                                    $model->cluster_id;
                                    $cluster = \Yii::$app->storage->getCluster($model->cluster_id);
                                    return $cluster->name;
                                },
                                'format' => 'raw',
                            ],

                            'cluster_id' => [
                                'value'  => function (StorageFile $model) {
                                    $model->cluster_id;
                                    $cluster = \Yii::$app->storage->getCluster($model->cluster_id);
                                    return $cluster->name;
                                },
                                'format' => 'raw',
                            ],


                            'name' => [
                                'value'  => function (StorageFile $model) {
                                    $names = array_values(array_unique(array_filter([
                                        $model->downloadName,
                                        $model->name,
                                    ])));
                                    $displayName = $names[0] ?? $model->extension ?: \Yii::t('skeeks/cms', 'File');
                                    $content = BackendEntityLink::widget([
                                        'controllerId' => '/cms/admin-storage-files',
                                        'modelId'      => $model->id,
                                        'label'        => $displayName,
                                        'options'      => [
                                            'class' => 'sx-preview-card__title sx-collection-cell__primary',
                                        ],
                                    ]);

                                    if (isset($names[1])) {
                                        $content .= Html::tag('div', Html::encode($names[1]), [
                                            'class' => 'sx-preview-card__meta',
                                        ]);
                                    }

                                    $statuses = [];
                                    if ($model->extension) {
                                        $statuses[] = Html::tag('span', Html::encode($model->extension), [
                                            'title' => $model->extension,
                                            'class' => 'sx-status sx-status--accent',
                                        ]);
                                    }
                                    if ($model->mime_type) {
                                        $statuses[] = Html::tag('span', Html::encode($model->mime_type), [
                                            'title' => $model->mime_type,
                                            'class' => 'sx-status',
                                        ]);
                                    }
                                    if ($statuses) {
                                        $content .= Html::tag('div', implode('', $statuses), [
                                            'class' => 'sx-preview-card__statuses',
                                        ]);
                                    }

                                    if ($model->isImage() && $model->size < 1024 * 1024 * 4) {
                                        $preview = \Yii::$app->imaging->getPreview($model, new \skeeks\cms\components\imaging\filters\Thumbnail());
                                        $mediaContent = Html::img($preview->src, [
                                            'class' => 'sx-photo sx-img-size-50',
                                            'alt' => '',
                                        ]);
                                    } else {
                                        $mediaContent = Html::tag(
                                            'span',
                                            Html::encode(strtoupper($model->extension ?: '?')),
                                            ['class' => 'sx-no-photo sx-img-size-50']
                                        );
                                    }

                                    $media = Html::tag('div', Html::a($mediaContent, $model->src, [
                                        'class' => 'sx-preview-card__media-link sx-fancybox',
                                        'target' => '_blank',
                                        'data-pjax' => 0,
                                        'title' => \Yii::t('skeeks/cms', 'Increase'),
                                    ]), ['class' => 'sx-preview-card__media']);

                                    return Html::tag(
                                        'div',
                                        $media.Html::tag('div', $content, ['class' => 'sx-preview-card__content']),
                                        ['class' => 'sx-preview-card sx-preview-card--file']
                                    );
                                },
                                'format' => 'raw',
                            ],


                            'size' => [
                                'headerOptions'  => [
                                    'style' => 'width: 110px;',
                                ],
                                'contentOptions' => [
                                    'style' => 'width: 110px;',
                                ],
                                'value'          => function (StorageFile $model) {
                                    return $model->size ? \Yii::$app->formatter->asShortSize($model->size) : "";
                                },
                                'format'         => 'raw',
                            ],


                        ],

                        'on afterRun' => function (WidgetEvent $event) {

                            /**
                             * @var $grid GridView
                             * @var $query ActiveQuery
                             */
                            $grid = $event->sender;
                            $query = clone $grid->dataProvider->query;

                            $tableName = CmsStorageFile::tableName();
                            $result = $query->select([$tableName.".id", 'total_size' => new Expression("SUM({$tableName}.size)")])
                                //->createCommand()->rawSql;
                                ->asArray()->one();

                            /*print_r($query->select([$tableName.".id", 'total_size' => new Expression("SUM({$tableName}.size)")])->createCommand()->rawSql);
                            die;*/

                            $total_size = ArrayHelper::getValue($result, 'total_size');
                            $size = \Yii::$app->formatter->asShortSize($total_size);

                            if ($total_size > 0) {
                                $event->result = Alert::widget([
                                    'closeButton' => false,
                                    'options' => [
                                        'class' => 'alert alert-default',
                                    ],
                                    'body'    => <<<HTML
    <div class="g-font-weight-300">
    <span class="g-font-size-40">Всего: <span title="" style="">{$size}</span></span>
    </div>
    HTML
                                    ,
                                ]);
                            }

                        },
                    ],
                ],


                'stat' => [
                    'generateAccess' => true,
                    'class'          => ViewBackendAction::class,
                    'name'           => 'Статистика',
                    'icon'           => 'fas fa-info-circle',
                    'priority'       => 500,
                ],

                'delete-tmp-dir' =>
                    [
                        'priority' => 200,
                        "class"    => AdminOneModelEditAction::className(),
                        "name"     => "Удалить временные файлы",
                        "icon"     => "far fa-minus-square",
                        "method"   => "post",
                        "request"  => "ajax",
                        "callback" => [$this, 'actionDeleteTmpDir'],
                    ],

                'download' =>
                    [
                        'priority' => 150,
                        "class"    => AdminOneModelEditAction::className(),
                        "name"     => "Скачать",
                        "icon"     => "fas fa-download",
                        "method"   => "post",
                        "callback" => [$this, 'actionDownload'],
                    ],

                'create' => new UnsetArrayValue(),
            ]);
    }

    public function actionDownload()
    {
        \Yii::$app->response->format = Response::FORMAT_JSON;
        $success = false;

        /**
         * @var StorageFile $file
         */
        $file = $this->model;
        // A file of a contract follows the access to the contract: it has its own download in the contract card.
        if (\skeeks\cms\models\CmsContractFile::storageFileDenied((int)$file->id)) {
            throw new \yii\web\NotFoundHttpException('Файл не найден или у вас нет к нему доступа.');
        }
        $file->src;


        header('Content-type: '.$file->mime_type);
        header('Content-Disposition: attachment; filename="'.$file->downloadName.'"');
        echo file_get_contents($file->cluster->getAbsoluteUrl($file));
        die;

    }

    public function actionDeleteTmpDir()
    {
        if (\Yii::$app->request->isAjax) {
            \Yii::$app->response->format = Response::FORMAT_JSON;
            $success = false;

            /**
             * @var StorageFile $file
             */
            $file = $this->model;
            $file->deleteTmpDir();

            return [
                'message' => "Временные файлы удалены",
                'success' => true,
            ];
        }
    }


    public function actionUpload()
    {
        sleep(2);
        $response = [
            'success' => false,
        ];

        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $request = Yii::$app->getRequest();

        $dir = \skeeks\sx\Dir::runtimeTmp();

        $uploader = new \skeeks\widget\simpleajaxuploader\backend\FileUpload("imgfile");
        try {
            UnsafeUploadExtension::check($uploader->getExtension());
        } catch (UnsafeUploadExtension $e) {
            return ['success' => false, 'msg' => $e->getMessage()];
        }
        $file = $dir->newFile()->setExtension($uploader->getExtension());

        $originalName = $uploader->getFileName();

        $uploader->newFileName = $file->getBaseName();
        $result = $uploader->handleUpload($dir->getPath().DIRECTORY_SEPARATOR);

        if (!$result) {
            $response["msg"] = $uploader->getErrorMsg();
            return $result;

        } else {

            $storageFile = Yii::$app->storage->upload($file, array_merge([
                "name"          => "",
                "original_name" => $originalName,
            ]));


            $attributes = $request->get('modelData');
            if (is_array($attributes)) {
                $storageFile->applyUploadAttributes($attributes);
            }

            $storageFile->save(false);

            $response["success"] = true;
            $response["file"] = $storageFile;
            return $response;
        }

        return $response;
    }

    /**
     * Moves files assembled by the chunked uploader from its private temporary
     * directory into the CMS storage.
     */
    public function actionStoreUploadedFiles()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        $files = (array) Yii::$app->request->post('files', []);
        $module = Yii::$app->getModule('ajaxfileupload');
        $tmpRoot = $module ? realpath(Yii::getAlias($module->private_tmp_dir)) : false;

        if (!$tmpRoot || !$files) {
            return ['success' => false, 'message' => 'Не переданы загруженные файлы'];
        }

        $tmpRoot = rtrim(str_replace('\\', '/', $tmpRoot), '/').'/';
        $storedFiles = [];

        try {
            foreach ($files as $filePath) {
                $realPath = realpath($filePath);
                $normalizedPath = $realPath ? str_replace('\\', '/', $realPath) : '';

                if (!$realPath || !is_file($realPath) || strpos($normalizedPath, $tmpRoot) !== 0) {
                    throw new \RuntimeException('Некорректный путь временного файла');
                }

                $storageFile = Yii::$app->storage->upload($realPath, [
                    'name'          => '',
                    'original_name' => basename($realPath),
                ]);
                $storageFile->save(false);
                $storedFiles[] = $storageFile->id;

                if (is_file($realPath)) {
                    @unlink($realPath);
                }
            }
        } catch (\Throwable $e) {
            Yii::error($e, static::class);
            return ['success' => false, 'message' => $e->getMessage()];
        }

        return ['success' => true, 'files' => $storedFiles];
    }

    public function _actionRemoteUpload()
    {
        $response =
            [
                'success' => false,
            ];

        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;

        $post = Yii::$app->request->post();
        $get = Yii::$app->getRequest();

        $request = Yii::$app->getRequest();

        if (\Yii::$app->request->post('link')) {
            try {
                $storageFile = Yii::$app->storage->upload(\Yii::$app->request->post('link'), array_merge(
                    [
                        "name"          => isset($model->name) ? $model->name : "",
                        "original_name" => basename($post['link']),
                    ]
                ));
            } catch (UnsafeUploadExtension $e) {
                return ['success' => false, 'msg' => $e->getMessage()];
            }

            $attributes = $request->post('modelData');
            if (is_array($attributes)) {
                $storageFile->applyUploadAttributes($attributes);
            }

            $storageFile->save(false);
            $response["success"] = true;
            $response["file"] = $storageFile;
            return $response;
        }

        return $response;
    }


    /**
     * Прикрепить к моделе другой файл
     * @return RequestResponse
     * @see skeeks\cms\widgets\formInputs\StorageImage
     */
    public function _actionLinkToModel()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            try {
                if (!\Yii::$app->request->post('file_id') || !\Yii::$app->request->post('modelId') || !\Yii::$app->request->post('modelClassName') || !\Yii::$app->request->post('modelAttribute')) {
                    throw new \yii\base\Exception("Не достаточно входных данных");
                }

                $file = CmsStorageFile::findOne(\Yii::$app->request->post('file_id'));
                if (!$file) {
                    throw new \yii\base\Exception("Возможно файл уже удален или не загрузился");
                }

                if (!is_subclass_of(\Yii::$app->request->post('modelClassName'), ActiveRecord::className())) {
                    throw new \yii\base\Exception("Невозможно привязать файл к этой моделе");
                }

                $className = \Yii::$app->request->post('modelClassName');
                /**
                 * @var $model ActiveRecord
                 */
                $model = $className::findOne(\Yii::$app->request->post('modelId'));
                if (!$model) {
                    throw new \yii\base\Exception("Модель к которой необходимо привязать файл не найдена");
                }

                if (!$model->hasAttribute(\Yii::$app->request->post('modelAttribute'))) {
                    throw new \yii\base\Exception("У модели не найден атрибут привязки файла: ".\Yii::$app->request->post('modelAttribute'));
                }

                //Удаление старого файла
                if ($oldFileId = $model->{\Yii::$app->request->post('modelAttribute')}) {
                    /**
                     * @var $oldFile CmsStorageFile
                     * @var $file CmsStorageFile
                     */
                    $oldFile = CmsStorageFile::findOne($oldFileId);
                    $oldFile->delete();
                }

                $model->{\Yii::$app->request->post('modelAttribute')} = $file->id;
                if (!$model->save(false)) {
                    throw new \yii\base\Exception("Не удалось сохранить модель");
                }

                $file->name = $model->name;
                $file->save(false);

                $rr->success = true;
                $rr->message = "";

            } catch (\Exception $e) {
                $rr->success = false;
                $rr->message = $e->getMessage();
            }

        }

        return $rr;
    }

    /**
     * Прикрепить к моделе другой файл
     * @return RequestResponse
     * @see skeeks\cms\widgets\formInputs\StorageImage
     */
    public function _actionLinkToModels()
    {
        $rr = new RequestResponse();

        if ($rr->isRequestAjaxPost()) {
            try {
                if (!\Yii::$app->request->post('file_id') || !\Yii::$app->request->post('modelId') || !\Yii::$app->request->post('modelClassName') || !\Yii::$app->request->post('modelRelation')) {
                    throw new \yii\base\Exception("Не достаточно входных данных");
                }

                $file = CmsStorageFile::findOne(\Yii::$app->request->post('file_id'));
                if (!$file) {
                    throw new \yii\base\Exception("Возможно файл уже удален или не загрузился");
                }

                if (!is_subclass_of(\Yii::$app->request->post('modelClassName'), ActiveRecord::className())) {
                    throw new \yii\base\Exception("Невозможно привязать файл к этой моделе");
                }

                $className = \Yii::$app->request->post('modelClassName');
                /**
                 * @var $model ActiveRecord
                 */
                $model = $className::findOne(\Yii::$app->request->post('modelId'));
                if (!$model) {
                    throw new \yii\base\Exception("Модель к которой необходимо привязать файл не найдена");
                }

                if (!$model->hasProperty(\Yii::$app->request->post('modelRelation'))) {
                    throw new \yii\base\Exception("У модели не найден атрибут привязки к файлам modelRelation: ".\Yii::$app->request->post('modelRelation'));
                }

                try {
                    $model->link(\Yii::$app->request->post('modelRelation'), $file);

                    if (!$file->name) {
                        $file->name = $model->name;
                        $file->save(false);
                    }

                    $rr->success = true;
                    $rr->message = "";
                } catch (\Exception $e) {
                    $rr->success = false;
                    $rr->message = $e->getMessage();
                }


            } catch (\Exception $e) {
                $rr->success = false;
                $rr->message = $e->getMessage();
            }

        }

        return $rr;
    }

}
