<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 31.05.2015
 */

namespace skeeks\cms\controllers;

use skeeks\cms\backend\actions\BackendGridModelAction;
use skeeks\cms\backend\actions\BackendModelAction;
use skeeks\cms\backend\actions\BackendModelCreateAction;
use skeeks\cms\backend\actions\BackendModelLogAction;
use skeeks\cms\backend\BackendController;
use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\backend\widgets\BackendEntityLink;
use skeeks\cms\backend\widgets\ControllerActionsWidget;
use skeeks\cms\grid\BooleanColumn;
use skeeks\cms\grid\ImageColumn2;
use skeeks\cms\helpers\Image;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\widgets\AjaxFileUploadWidget;
use skeeks\yii2\dadataClient\models\PartyModel;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\NumberField;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\TextareaField;
use skeeks\yii2\form\fields\TextField;
use skeeks\yii2\form\fields\WidgetField;
use yii\base\Event;
use yii\base\Exception;
use yii\bootstrap\Alert;
use yii\data\ActiveDataProvider;
use yii\db\ActiveQuery;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\helpers\Url;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class AdminCmsContractorOurController extends BackendModelStandartController
{
    public function init()
    {
        $this->name = \Yii::t('skeeks/cms', "Юр. Лица");
        $this->modelShowAttribute = "asText";
        $this->modelClassName = CmsContractor::class;

        $this->generateAccessActions = false;
        $this->permissionName = CmsManager::PERMISSION_ROLE_ADMIN_ACCESS;

        $this->modelHeader = function () {
            return $this->renderPartial("@skeeks/cms/views/admin-cms-contractor/_model_header", [
                'model' => $this->model,
            ]);
        };

        parent::init();
    }

    /**
     * @inheritdoc
     */
    public function actions()
    {
        return ArrayHelper::merge(parent::actions(), [
            'view' => [
                'class'       => BackendModelAction::class,
                'name'        => 'Реквизиты',
                'icon'        => 'fa fa-id-card',
                'priority'    => 1,
                'defaultView' => '@skeeks/cms/views/admin-cms-contractor/view',
            ],
            'refresh-dadata' => [
                'class'     => BackendModelAction::class,
                'name'      => 'Актуализировать данные',
                'icon'      => 'fa fa-sync-alt',
                'priority'  => 15,
                'callback'  => [$this, 'refreshDadata'],
                'confirm'   => 'Получить актуальные данные по ИНН из DaData и обновить реквизиты?',
                'method'    => 'post',
                'request'   => 'ajax',
                'isVisible' => false,
            ],
            'index'  => [

                'on beforeRender' => function (Event $e) {
                    $e->content = Alert::widget([
                        'closeButton' => false,
                        'options'     => [
                            'class' => 'alert-default',
                        ],

                        'body' => <<<HTML
<p>Добавьте компании на которые вы получаете деньги, на которые заключаете договора в этот раздел. То есть, ваши компании и ИП.</p>
HTML
                        ,
                    ]);
                },

                "filters" => [
                    'visibleFilters' => [
                        'id',
                        'name',
                    ],
                ],
                'grid'    => [

                    'on init' => function (Event $e) {
                        /**
                         * @var $dataProvider ActiveDataProvider
                         * @var $query ActiveQuery
                         */
                        $query = $e->sender->dataProvider->query;

                        $query->our()->cmsSite();
                        /*$paymentsQuery = CrmPayment::find()->select(['count(*)'])->where([
                            'or',
                            ['sender_crm_contractor_id' => new Expression(CmsContractor::tableName().".id")],
                            ['receiver_crm_contractor_id' => new Expression(CmsContractor::tableName().".id")],
                        ]);

                        $contactsQuery = CmsContractorMap::find()->select(['count(*)'])->where([
                            'crm_company_id' => new Expression(CmsContractor::tableName().".id"),
                        ]);

                        $senderQuery = CrmPayment::find()->select(['sum(amount) as amount'])->where([
                            'sender_crm_contractor_id' => new Expression(CmsContractor::tableName().".id"),
                        ]);

                        $receiverQuery = CrmPayment::find()->select(['sum(amount) as amount'])->where([
                            'receiver_crm_contractor_id' => new Expression(CmsContractor::tableName().".id"),
                        ]);

                        $query->select([
                            CmsContractor::tableName().'.*',
                            'count_payemnts'      => $paymentsQuery,
                            'count_contacts'      => $contactsQuery,
                            'sum_send_amount'     => $senderQuery,
                            'sum_receiver_amount' => $receiverQuery,
                        ]);*/
                    },

                    'defaultOrder' => [
                        'id' => SORT_DESC,
                    ],

                    'visibleColumns' => [
                        'checkbox',
                        'actions',
                        'custom',
                        //'code',
                        'is_active',
                        'priority',
                    ],

                    'columns' => [
                        'custom' => [
                            'format' => 'raw',
                            'value'  => function (CmsContractor $model) {
                                $media = BackendEntityLink::widget([
                                    'controllerId' => '/cms/admin-cms-contractor-our',
                                    'modelId'      => $model->id,
                                    'content'      => Html::img($model->cmsImage ? $model->cmsImage->src : Image::getCapSrc(), [
                                        'class' => 'sx-photo sx-img-size-50',
                                        'alt'   => '',
                                    ]),
                                    'options'      => [
                                        'class'      => 'sx-preview-card__media-link',
                                        'aria-label' => (string)$model->asText,
                                    ],
                                ]);
                                $title = BackendEntityLink::widget([
                                    'controllerId' => '/cms/admin-cms-contractor-our',
                                    'modelId'      => $model->id,
                                    'label'        => $model->asText,
                                    'options'      => ['class' => 'sx-preview-card__title sx-collection-cell__primary'],
                                ]);

                                return Html::tag('div',
                                    Html::tag('div', $media, ['class' => 'sx-preview-card__media']).
                                    Html::tag('div', $title, [
                                        'class' => 'sx-preview-card__content sx-collection-cell sx-collection-cell--stack',
                                    ]),
                                    ['class' => 'sx-preview-card']
                                );
                            },
                        ],

                        'is_active' => [
                            'class' => BooleanColumn::class,
                        ],

                        'image_id' => [
                            'class' => ImageColumn2::class,
                        ],
                    ],
                ],
            ],

            'bankData' => [
                'class'    => BackendModelAction::class,
                'name'     => 'Банковские реквизиты',
                'priority' => 20,
                'callback' => [$this, 'bankData'],
                'icon'     => 'far fa-file-alt',

                /*'accessCallback' => function ($action) {
                    $model = $action->model;
                    if ($model) {
                        return (bool)(in_array($model->type, [CrmContractor::TYPE_LEGAL, CrmContractor::TYPE_IP]));
                    }
                    return false;
                },*/
            ],

            "create" => [
                'fields' => [$this, 'updateFields'],
            ],
            "update" => [
                'fields'   => [$this, 'updateFields'],
                'priority' => 10,
            ],
            'log' => [
                'class'    => BackendModelLogAction::class,
                'name'     => 'Активность',
                'priority' => 100,
            ],
        ]);
    }

    public function updateFields($action)
    {
        /**
         * @var $model CmsContractor
         */
        $model = $action->model;
        $model->load(\Yii::$app->request->get());


        $mainFieldSet = [];
        if ($model->isNewRecord) {

            $model->is_our = 1;

            $mainFieldSet = [

                [
                    'class'   => HtmlBlock::class,
                    'content' => <<<HTML
<div class="col-12" style="margin-top: 15px;margin-bottom: 15px;">
    <div class="d-flex">
        <input type="text" id="sx-inn" style="max-width: 350px;" class="form-control" placeholder="Укажите ИНН" />
        <button class="btn btn-default sx-btn-auto-inn">Найти и заполнить</button>
    </div>
</div>
HTML
                    ,

                ],

                'contractor_type' => [
                    'class' => SelectField::class,
                    'items' => CmsContractor::optionsForType(),

                    /*'elementOptions' => [
                        'data' => [
                            'form-reload' => 'true',
                        ],
                    ],*/
                ],
            ];
        } else {
            $mainFieldSet = [
                [
                    'class'   => HtmlBlock::class,
                    'content' => '<div style="display: none;">',
                ],
                'contractor_type' => [
                    'class' => SelectField::class,
                    'items' => CmsContractor::optionsForType(),

                    /*'elementOptions' => [
                        'data' => [
                            'form-reload' => 'true',
                        ],
                    ],*/
                ],
                [
                    'class'   => HtmlBlock::class,
                    'content' => '</div>',
                ],


            ];

        }

        \Yii::$app->view->registerCss(<<<CSS
.sx-fiz-block, .sx-name-block {
    display: none;
}
CSS
        );

        $ip = CmsContractor::TYPE_INDIVIDUAL;
        $legal = CmsContractor::TYPE_LEGAL;
        $innSearchData = Url::to(['dadata-inn']);
        \skeeks\cms\admin\assets\JqueryMaskInputAsset::register(\Yii::$app->view);

        // Д2-1: the signer found by DaData goes into empty fields; the block has its own script.
        $signerDadataJs = \skeeks\cms\contractor\SignerFields::dadataJs();
        \Yii::$app->view->registerJs(\skeeks\cms\contractor\SignerFields::js());
        // A link «Исправить» opens the form at the input to correct (`#cmscontractor-doc_emails`).
        \skeeks\cms\helpers\FormFieldAnchor::register(\Yii::$app->view);
        \Yii::$app->view->registerJs(<<<JS
$("#cmscontractor-phone").mask("+7 999 999-99-99");
function updateFields() {
    $(".sx-fiz-block").hide();
    $(".sx-name-block").hide();
    
    var contType = $("#cmscontractor-contractor_type").val();
    if (contType == '{$ip}') {
        $(".sx-fiz-block").show();
    }
    if (contType == '{$legal}') {
        $(".sx-name-block").show();
    }
}

$("#cmscontractor-contractor_type").on("change", function() {
    updateFields();
});

$(".sx-btn-auto-inn").on("click", function() {
    
    var inn = $("#sx-inn").val();
    var ajaxQuery = sx.ajax.preparePostQuery('{$innSearchData}');
    ajaxQuery.setData({
        'inn' : inn
    });
    
    var ajaxHandler = new sx.classes.AjaxHandlerStandartRespose(ajaxQuery);
    ajaxHandler.on("success", function(e, response) {
        var companyData = response.data;
        
        $("#cmscontractor-address").val(companyData.data.address.unrestricted_value);
        $("#cmscontractor-mailing_address").val(companyData.data.address.unrestricted_value);
        $("#cmscontractor-mailing_postcode").val(companyData.data.address.data.postal_code);
        $("#cmscontractor-inn").val(companyData.data.inn);
        $("#cmscontractor-kpp").val(companyData.data.kpp);
        $("#cmscontractor-okpo").val(companyData.data.okpo);
        $("#cmscontractor-ogrn").val(companyData.data.ogrn);
        
        
        if (companyData.data.type == 'LEGAL') {
            $("#cmscontractor-contractor_type").val("legal");
            $("#cmscontractor-name").val(companyData.unrestricted_value);
            $("#cmscontractor-full_name").val(companyData.unrestricted_value);
            
        } else if (companyData.data.type == 'INDIVIDUAL') {
            $("#cmscontractor-contractor_type").val("individual");
            
            $("#cmscontractor-name").val(companyData.unrestricted_value);
            $("#cmscontractor-first_name").val(companyData.data.fio.name);
            $("#cmscontractor-last_name").val(companyData.data.fio.surname);
            $("#cmscontractor-patronymic").val(companyData.data.fio.patronymic);
        }
        
{$signerDadataJs}
        $("#cmscontractor-contractor_type").trigger("change");
        
    });
    ajaxHandler.on("error", function() {
        
    });
    
    ajaxQuery.execute();
    return false;
});

updateFields();
JS
        );


        $mainFieldSet = ArrayHelper::merge($mainFieldSet, [


            [
                'class'   => HtmlBlock::class,
                'content' => '<div style="display: none;">',
            ],
            'is_our',
            [
                'class'   => HtmlBlock::class,
                'content' => '</div><div class="sx-fiz-block">',
            ],
            'last_name',
            'first_name',
            'patronymic',

            [
                'class'   => HtmlBlock::class,
                'content' => '</div><div class="sx-name-block">',
            ],

            'name',
            'international_name',
            'full_name',

            [
                'class'   => HtmlBlock::class,
                'content' => '</div>',
            ],

            'cms_image_id' => [
                'class'        => WidgetField::class,
                'widgetClass'  => AjaxFileUploadWidget::class,
                'widgetConfig' => [
                    'accept'   => 'image/*',
                    'multiple' => false,
                ],
            ],


        ]);

        $fieldSet2 = [


            'address' => [
                'class' => TextareaField::class,
            ],

            'mailing_address'  => [
                'class' => TextareaField::class,
            ],
            'mailing_postcode' => [
                'class' => NumberField::class,
            ],
            'phone',
            'email',

            'description' => [
                'class' => TextareaField::class,
            ],


        ];

        $fieldSet3 = [


            'stamp_id'                => [
                'class'        => WidgetField::class,
                'widgetClass'  => AjaxFileUploadWidget::class,
                'widgetConfig' => [
                    'accept'   => 'image/*',
                    'multiple' => false,
                ],
            ],
            'director_signature_id'   => [
                'class'        => WidgetField::class,
                'widgetClass'  => AjaxFileUploadWidget::class,
                'widgetConfig' => [
                    'accept'   => 'image/*',
                    'multiple' => false,
                ],
            ],
            'signature_accountant_id' => [
                'class'        => WidgetField::class,
                'widgetClass'  => AjaxFileUploadWidget::class,
                'widgetConfig' => [
                    'accept'   => 'image/*',
                    'multiple' => false,
                ],
            ],

        ];

        /*if (!in_array($model->contractor_type, [CmsContractor::TYPE_INDIVIDUAL])) {
            $fieldSetLegal = [
                'inn',
                'kpp',
                'ogrn',
                'registration_date',
                'okpo',
            ];
        } else {
            $fieldSetLegal = [
                'inn',
            ];
        }*/

        if ($model->isNewRecord) {
            $fieldSetLegal = [
                'inn',
                'kpp',
                'ogrn',
                'registration_date',
                'okpo',
            ];
        } else {
            $fieldSetLegal = [
                'inn' => [
                    'class' => TextField::class,
                    'elementOptions' => [
                        'disabled' => 'disabled'
                    ]
                ],
                'kpp',
                'ogrn',
                'registration_date',
                'okpo',
            ];
        }


        /*if ($model->isNewRecord) {
            unset($mainFieldSet['contractor_type']);
        }*/

        $result = [
            'main' => [
                'class'  => FieldSet::class,
                'name'   => 'Основное',
                'fields' => $mainFieldSet,
            ],

            'legal'      => [
                'class'  => FieldSet::class,
                'name'   => 'Юридические данные',
                'fields' => $fieldSetLegal,
            ],
            'address' => [
                'class'  => FieldSet::class,
                'name'   => 'Адрес и контакты',
                'fields' => $fieldSet2,
            ],
        ] + \skeeks\cms\contractor\SignerFields::fieldSet($model) + [
            'additional' => [
                'class'  => FieldSet::class,
                'name'   => 'Дополнительные данные',
                'fields' => $fieldSet3,
            ],
        ];


        return $result;
    }

    public function actionDadataInn()
    {
        $rr = new RequestResponse();

        try {

            if ($inn = \Yii::$app->request->post("inn")) {

                $dadata = \Yii::$app->dadataClient->suggest->findByIdParty($inn);
                if (isset($dadata[0]) && $dadata[0]) {
                    //Создать компанию
                    $party = new PartyModel($dadata[0]);

                    $rr->success = true;
                    $rr->message = "Данные заполнены";
                    $rr->data = $party->toArray() + ['signer' => CmsContractor::signerFromDadata($party)];
                } else {
                    throw new Exception("По этом ИНН ничего не надйено!");
                }
            }

        } catch (\Exception $e) {
            $rr->success = false;
            $rr->message = $e->getMessage();
        }


        return $rr;
    }

    /**
     * Updates the current contractor with fresh DaData values by INN.
     * Empty values returned by the service do not overwrite stored details.
     *
     * @param BackendModelAction $action
     * @return RequestResponse
     */
    public function refreshDadata(BackendModelAction $action)
    {
        $rr = new RequestResponse();

        try {
            if (!\Yii::$app->request->isPost) {
                throw new Exception('Актуализация данных доступна только после подтверждения.');
            }

            /** @var CmsContractor $model */
            $model = $action->model;
            $inn = trim((string)$model->inn);
            if ($inn === '') {
                throw new Exception('Нельзя актуализировать данные: у контрагента не указан ИНН.');
            }

            $dadata = \Yii::$app->dadataClient->suggest->findByIdParty($inn);
            if (!isset($dadata[0]) || !$dadata[0]) {
                throw new Exception('По указанному ИНН DaData не нашла организацию или ИП.');
            }

            $model->setAttributesFromDadata(new PartyModel($dadata[0]), true);
            $changedAttributes = array_keys($model->getDirtyAttributes());

            if (!$model->save()) {
                $errors = [];
                foreach ($model->getFirstErrors() as $attribute => $error) {
                    $errors[] = $model->getAttributeLabel($attribute).': '.$error;
                }
                throw new Exception(implode('; ', $errors));
            }

            $changedLabels = [];
            foreach ($changedAttributes as $attribute) {
                $changedLabels[] = $model->getAttributeLabel($attribute);
            }

            $rr->success = true;
            $rr->message = $changedLabels
                ? 'Данные актуализированы: '.implode(', ', $changedLabels)
                : 'Данные уже актуальны';
        } catch (\Throwable $e) {
            $rr->success = false;
            $rr->message = $e->getMessage();
        }

        return $rr;
    }

    public function bankData()
    {
        if ($controller = \Yii::$app->createController('/cms/admin-cms-contractor-bank')) {
            /**
             * @var $controller BackendController
             * @var $indexAction BackendGridModelAction
             */
            $controller = $controller[0];
            $controller->actionsMap = [
                'index' => [
                    'configKey' => $this->action->uniqueId,
                ],
            ];

            if ($indexAction = ArrayHelper::getValue($controller->actions, 'index')) {
                $indexAction->url = $this->action->urlData;
                $indexAction->filters = false;
                $visibleColumns = $indexAction->grid['visibleColumns'];
                ArrayHelper::removeValue($visibleColumns, 'cms_contractor_id');
                $indexAction->backendShowings = false;
                $indexAction->grid['visibleColumns'] = $visibleColumns;
                $indexAction->grid['columns']['actions']['isOpenNewWindow'] = true;
                $indexAction->grid['on init'] = function (Event $e) {
                    $dataProvider = $e->sender->dataProvider;
                    $dataProvider->query->andWhere(['cms_contractor_id' => $this->model->id]);
                };


                $indexAction->on('beforeRender', function (Event $event) use ($controller) {
                    if ($createAction = ArrayHelper::getValue($controller->actions, 'create')) {
                        /**
                         * @var $createAction BackendModelCreateAction
                         */
                        $createAction->name = "Добавить реквизиты";
                        $createAction->url = ArrayHelper::merge($createAction->urlData, ['cms_contractor_id' => $this->model->id]);
                        $createAction->isVisible = true;

                        $event->content = ControllerActionsWidget::widget([
                                'actions'         => [$createAction],
                                'isOpenNewWindow' => true,
                                /*'button'          => [
                                    'class' => 'btn btn-primary',
                                    //'style' => 'font-size: 11px; cursor: pointer;',
                                    'tag'   => 'button',
                                    'label' => 'Добавить реквизиты',
                                ],*/
                                'minViewCount'    => 1,
                                'itemTag'         => 'button',
                                'itemOptions'     => ['class' => 'btn btn-primary'],
                            ])."<br>";
                    }

                });


                return $indexAction->run();
            }
        }

        return '1';
    }
}
