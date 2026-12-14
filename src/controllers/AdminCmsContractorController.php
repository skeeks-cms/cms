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
use skeeks\cms\backend\widgets\BackendEntityMedia;
use skeeks\cms\backend\widgets\BackendEntityLink;
use skeeks\cms\backend\widgets\ControllerActionsWidget;
use skeeks\cms\grid\BooleanColumn;
use skeeks\cms\grid\ImageColumn2;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\queries\CmsContractorQuery;
use skeeks\cms\queryfilters\QueryFiltersEvent;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\widgets\AjaxFileUploadWidget;
use skeeks\yii2\dadataClient\models\PartyModel;
use skeeks\yii2\form\fields\BoolField;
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
class AdminCmsContractorController extends BackendModelStandartController
{
    use \skeeks\cms\controllers\traits\ContractorDadataRefreshAction;

    public function init()
    {
        $this->name = \Yii::t('skeeks/cms', "Реквизиты");
        $this->modelShowAttribute = "asText";
        $this->modelClassName = CmsContractor::class;

        $this->generateAccessActions = false;
        $this->permissionName = 'cms/admin-company';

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
            // Д2-2в: the empty fields are filled from DaData — the same action as at our requisites.
            'refresh-dadata' => $this->refreshDadataAction(),
            'index'  => [

                'on beforeRender' => function (Event $e) {
                    /*$e->content = Alert::widget([
                        'closeButton' => false,
                        'options'     => [
                            'class' => 'alert-default',
                        ],

                        'body' => <<<HTML
<p>Добавьте компании на которые вы получаете деньги, на которые заключаете договора в этот раздел. То есть, ваши компании и ИП.</p>
HTML
                        ,
                    ]);*/
                },

                "filters" => [
                    'visibleFilters' => [
                        'q',
                    ],
                    "filtersModel" => [
                        'rules'            => [
                            ['q', 'safe'],
                        ],
                        'attributeDefines' => [
                            'q',
                        ],

                        'fields' => [
                            'q' => [
                                'label'          => 'Поиск',
                                'elementOptions' => [
                                    'placeholder' => 'Поиск (ФИО, название)',
                                ],
                                'on apply'       => function (QueryFiltersEvent $e) {
                                    /**
                                     * @var $query CmsContractorQuery
                                     */
                                    $query = $e->dataProvider->query;

                                    if ($e->field->value) {
                                        $query->search($e->field->value);
                                    }
                                },
                            ],
                        ],
                    ],
                ],
                'grid'    => [

                    'on init' => function (Event $e) {
                        /**
                         * @var $dataProvider ActiveDataProvider
                         * @var $query ActiveQuery
                         */
                        $query = $e->sender->dataProvider->query;

                        $query->cmsSite();

                        $query->forManager();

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
                            'label'  => 'Реквизиты',
                            'value'  => function (CmsContractor $model) {
                                $title = BackendEntityLink::widget([
                                    'controllerId' => '/cms/admin-cms-contractor',
                                    'modelId'      => $model->id,
                                    'label'        => $model->asText,
                                    'options'      => [
                                        'class' => 'sx-preview-card__title sx-collection-cell__primary',
                                    ],
                                ]);
                                $media = Html::tag(
                                    'div',
                                    BackendEntityLink::widget([
                                        'controllerId' => '/cms/admin-cms-contractor',
                                        'modelId'      => $model->id,
                                        'content'      => BackendEntityMedia::widget([
                                            'image' => $model->cmsImage,
                                            'icon'  => 'building',
                                        ]),
                                        'options'      => [
                                            'class'      => 'sx-preview-card__media-link',
                                            'aria-label' => (string)$model->asText,
                                        ],
                                    ]),
                                    ['class' => 'sx-preview-card__media']
                                );

                                return Html::tag(
                                    'div',
                                    $media.Html::tag(
                                        'div',
                                        $title,
                                        ['class' => 'sx-preview-card__content sx-collection-cell sx-collection-cell--stack']
                                    ),
                                    ['class' => 'sx-preview-card']
                                );
                            },
                        ],

                        'is_active' => [
                            'class'     => BooleanColumn::class,
                            'label'     => 'Активен',
                            'trueIcon'  => '<span class="sx-text--success">✓</span>',
                            'falseIcon' => '<span class="sx-text--danger">×</span>',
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
                "accessCallback" => fn() => $this->canEditContractor($this->model),
            ],
            "delete" => [
                "accessCallback" => fn() => $this->canEditContractor($this->model),
            ],
            'log' => [
                'class'    => BackendModelLogAction::class,
                'name'     => 'Активность',
                'priority' => 100,
            ],
        ]);
    }

    /**
     * П2а+: requisites are changed only with the right to edit every client and
     * deal they belong to — one rule with the API (CrmAccess::canEditContractor()).
     */
    protected function canEditContractor($contractor): bool
    {
        return !$contractor || \skeeks\cms\crm\CrmAccess::instance()->canEditContractor((int)\Yii::$app->user->id, $contractor);
    }

    /** «Актуализировать данные» — to who may edit these requisites (the right of the section is asked by the action). */
    protected function canRefreshContractor(CmsContractor $contractor): bool
    {
        return $this->canEditContractor($contractor);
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


            $mainFieldSet = [

                [
                    'class'   => HtmlBlock::class,
                    'content' => <<<HTML
<div class="col-12" style="margin-top: 15px;margin-bottom: 15px;">
    <div class="d-flex">
        <input type="text" id="sx-inn" style="max-width: 350px;" class="form-control" placeholder="Укажите ИНН" />
        <button class="btn btn-default sx-btn-auto-inn">Заполнить по ИНН</button>
    </div>
    <small class="form-text text-muted">Поля заполнятся из нашей базы или из открытых данных о компаниях. Можно заполнить и вручную.</small>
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
            // Д2-2в: «Актуализировать данные» is in the form too — it is opened without the card header as well.
            $mainFieldSet = $this->refreshDadataFormBlock($model) + [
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
        $self = CmsContractor::TYPE_SELFEMPLOYED;
        $human = CmsContractor::TYPE_HUMAN;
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
    if (contType == '{$self}') {
        $(".sx-fiz-block").show();
    }
    if (contType == '{$human}') {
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

        // Requisites already in our base: their attributes as is.
        if (companyData.local) {
            $.each(companyData.local, function(attribute, value) {
                $("#cmscontractor-" + attribute).val(value === null ? '' : value);
            });
            $("#cmscontractor-contractor_type").trigger("change");
            return;
        }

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
                'content' => '<div style="display: block;">',
            ],
            /*'is_our' => [
                'class' => BoolField::class,
                'allowNull' => false,
            ],*/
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

        // The ЭДО operator of our requisites: the windows of a contract offer it by default.
        if ($model->hasAttribute('edo_operator') && $model->is_our) {
            $fieldSet2['edo_operator'] = ['class' => SelectField::class, 'items' => \skeeks\cms\edo\EdoOperators::names()];
        }

        if ($model->hasAttribute('delivery_address')) {
            //Адрес грузополучателя в документах — сразу после почтового индекса
            $position = array_search('mailing_postcode', array_keys($fieldSet2), true) + 1;
            $fieldSet2 = array_slice($fieldSet2, 0, $position, true)
                + ['delivery_address' => ['class' => TextareaField::class]]
                + array_slice($fieldSet2, $position, null, true);
        }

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
            /*'additional' => [
                'class'  => FieldSet::class,
                'name'   => 'Дополнительные данные',
                'fields' => $fieldSet3,
            ],*/
            'is_our' => [
                'class' => BoolField::class,
                'allowNull' => false,
            ],
        ];


        return $result;
    }

    public function actionDadataInn()
    {
        $rr = new RequestResponse();

        try {
            $inn = preg_replace('/\D+/', '', (string)\Yii::$app->request->post("inn"));
            if ($inn === '') {
                throw new Exception("Укажите ИНН.");
            }

            // Our base first: it works without external services, and a saved
            // contractor with this INN is linked instead of being duplicated.
            if ($local = CmsContractor::find()->andWhere(['inn' => $inn])->one()) {
                $rr->success = true;
                $rr->message = "Реквизиты с этим ИНН уже есть в базе — поля заполнены, при сохранении они будут привязаны.";
                // Legal data only: contacts and notes of another record stay private.
                $rr->data = ['local' => $local->toArray([
                    'contractor_type', 'name', 'full_name', 'international_name',
                    'first_name', 'last_name', 'patronymic',
                    'inn', 'kpp', 'ogrn', 'okpo', 'address', 'mailing_address', 'mailing_postcode',
                ])];
                return $rr;
            }

            if (!\Yii::$app->has('dadataClient')) {
                throw new Exception("Автозаполнение недоступно: сервис данных о компаниях не подключён. Заполните поля вручную.");
            }
            try {
                $dadata = \Yii::$app->dadataClient->suggest->findByIdParty($inn);
            } catch (\Throwable $e) {
                \Yii::warning("DaData: ".$e->getMessage(), self::class);
                throw new Exception("Сервис данных о компаниях сейчас недоступен. Заполните поля вручную.");
            }
            if (isset($dadata[0]) && $dadata[0]) {
                $party = new PartyModel($dadata[0]);

                $rr->success = true;
                $rr->message = "Данные заполнены";
                $rr->data = $party->toArray() + ['signer' => CmsContractor::signerFromDadata($party)];
            } else {
                throw new Exception("По этому ИНН ничего не найдено. Заполните поля вручную.");
            }

        } catch (\Exception $e) {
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
