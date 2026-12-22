<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 31.05.2015
 */

namespace skeeks\cms\controllers;

use kartik\datecontrol\DateControl;
use skeeks\cms\actions\backend\BackendModelMultiActivateAction;
use skeeks\cms\actions\backend\BackendModelMultiDeactivateAction;
use skeeks\cms\backend\actions\BackendGridModelAction;
use skeeks\cms\backend\actions\BackendModelAction;
use skeeks\cms\backend\actions\BackendModelLogAction;
use skeeks\cms\backend\actions\BackendModelMultiDialogEditAction;
use skeeks\cms\backend\BackendController;
use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\backend\widgets\BackendEntityMedia;
use skeeks\cms\backend\widgets\BackendEntityLink;
use skeeks\cms\backend\widgets\ContextMenuControllerActionsWidget;
use skeeks\cms\backend\widgets\ControllerActionsWidget;
use skeeks\cms\grid\BooleanColumn;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\helpers\StringHelper;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsDealType;
use skeeks\cms\models\CmsUser;
use skeeks\cms\money\models\MoneyCurrency;
use skeeks\cms\shop\models\ShopDocument;
use skeeks\cms\widgets\AjaxSelectModel;
use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\NumberField;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\TextareaField;
use skeeks\yii2\form\fields\WidgetField;
use yii\base\Event;
use yii\data\ActiveDataProvider;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\web\ForbiddenHttpException;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class AdminCmsDealController extends BackendModelStandartController
{
    // A card opens only a record the employee sees (forManager()), otherwise 404.
    use \skeeks\cms\controllers\traits\ManagerScopedModel;

    /**
     * За сколько до окончания сделка подсвечивается как истекающая.
     */
    const EXPIRING_SOON_SECONDS = 7 * 24 * 3600;

    public function init()
    {
        $this->name = \Yii::t('skeeks/cms', "Услуги");
        $this->modelShowAttribute = "asText";
        $this->modelClassName = CmsDeal::class;

        $this->permissionName = 'cms/admin-company';

        $this->generateAccessActions = false;

        parent::init();
    }

    public function actions()
    {

        $actions = ArrayHelper::merge(parent::actions(), [

            'view' => [
                'class'    => BackendModelAction::class,
                'name'     => "Просмотр",
                'icon'     => 'fa fa-eye',
                'callback' => [$this, 'view'],
                'priority' => 50,
            ],

            'create'   => [
                'fields' => [$this, 'updateFields'],
            ],
            'update'   => [
                'fields' => [$this, 'updateFields'],
            ],
            'payments' => [
                'class'    => BackendModelAction::class,
                'name'     => 'Платежи',
                'priority' => 400,
                'callback' => [$this, 'payments'],
                'icon'     => 'fas fa-credit-card',
            ],
            'bills'    => [
                'class'    => BackendModelAction::class,
                'name'     => 'Счета',
                'priority' => 450,
                'callback' => [$this, 'bills'],
                'icon'     => 'fas fa-credit-card',
            ],
            'documents' => [
                'class'    => BackendModelAction::class,
                'name'     => 'Документы',
                'priority' => 500,
                'callback' => [$this, 'documents'],
                'icon'     => 'fas fa-file-signature',
            ],
            //"Сделка как услуга": tasks of the service.
            'tasks' => [
                'class'           => \skeeks\cms\backend\actions\BackendGridModelRelatedAction::class,
                'name'            => 'Задачи',
                'priority'        => 300,
                'icon'            => 'fas fa-list',
                'controllerRoute' => "/cms/admin-cms-task",
                'relation'        => ['cms_deal_id' => 'id'],
                'accessCallback'  => function () {
                    return \skeeks\cms\models\queries\CmsTaskQuery::hasDealColumn();
                },
                'on gridInit'     => function ($e) {
                    $e->sender->relatedIndexAction->backendShowings = false;
                },
            ],
            //"Сделка как услуга": what the deal opens to the client (only narrows what its type allows).
            'client-open' => [
                'class'          => \skeeks\cms\backend\actions\BackendModelUpdateAction::class,
                'name'           => 'Что открыто клиенту',
                'isVisible'      => false,
                'size'           => \skeeks\cms\backend\actions\BackendModelUpdateAction::SIZE_SMALL,
                'buttons'        => ['save'],
                'successMessage' => 'Сохранено',
                'fields'         => [$this, 'clientOpenFields'],
                'accessCallback' => function () {
                    return $this->canManageDealAccess();
                },
                'on initFormModels' => function (Event $event) {
                    $form = new \yii\base\DynamicModel(['levels' => []]);
                    $form->addRule(['levels'], 'safe');
                    $event->sender->formModels = ['open' => $form];
                },
                'on beforeSave' => function (Event $event) {
                    $event->sender->isSaveFormModels = false;
                    \Yii::$app->get('dealAccess')->saveDealOpenLevels($this->model, (array)$event->sender->formModels['open']->levels);
                },
            ],
            //A resource of the deal moves to another deal of the same client; its history stays here.
            'move-resource' => [
                'class'          => \skeeks\cms\backend\actions\BackendModelUpdateAction::class,
                'name'           => 'Перенести в другую услугу',
                'isVisible'      => false,
                'size'           => \skeeks\cms\backend\actions\BackendModelUpdateAction::SIZE_SMALL,
                'buttons'        => ['save'],
                'successMessage' => 'Ресурс перенесён',
                'fields'         => [$this, 'moveResourceFields'],
                'accessCallback' => function () {
                    return $this->canManageDealAccess() && $this->movedResource();
                },
                'on initFormModels' => function (Event $event) {
                    $targets = array_keys($this->moveTargets());
                    $form = new \yii\base\DynamicModel(['to_deal_id' => null]);
                    $form->setAttributeLabels(['to_deal_id' => 'В услугу']);
                    $form->addRule(['to_deal_id'], 'required', ['message' => 'Выберите услугу']);
                    $form->addRule(['to_deal_id'], 'in', ['range' => array_map('strval', $targets), 'message' => 'В эту услугу перенести нельзя']);
                    $event->sender->formModels = ['move' => $form];
                },
                'on beforeSave' => function (Event $event) {
                    $event->sender->isSaveFormModels = false;
                    $resource = $this->movedResource();
                    \Yii::$app->get('dealAccess')->moveResource($resource->type, (int)$resource->id, CmsDeal::findOne((int)$event->sender->formModels['move']->to_deal_id));
                },
            ],
            // The contract of the service chosen from the card (Д1-2): only this field is validated and saved.
            'contract' => [
                'class'          => \skeeks\cms\backend\actions\BackendModelUpdateAction::class,
                'name'           => 'Договор услуги',
                'isVisible'      => false,
                'size'           => \skeeks\cms\backend\actions\BackendModelUpdateAction::SIZE_SMALL,
                'buttons'        => ['save'],
                'successMessage' => 'Договор услуги сохранён',
                'fields'         => [$this, 'contractFields'],
                'accessCallback' => function () {
                    return $this->model && CmsDeal::hasContractColumn();
                },
                'on initFormModels' => function (Event $event) {
                    // A linked contract the employee does not see is «оставить текущий» in the page — never its id (Б5).
                    $hidden = $this->hasHiddenContract($this->model);
                    $form = new \yii\base\DynamicModel(['cms_contract_id' => $hidden ? self::CONTRACT_KEEP : ($this->model->cms_contract_id ?: '')]);
                    $form->setAttributeLabels(['cms_contract_id' => 'Договор']);
                    $form->addRule(['cms_contract_id'], 'match', ['pattern' => '/^(\d+|'.preg_quote(self::CONTRACT_KEEP, '/').')?$/', 'message' => 'Выберите договор из списка.']);
                    // The rule of the service itself: the same client, a main contract, one the employee may choose.
                    // Yii binds an inline rule to the form model (so it cannot be static): the service comes through `use`.
                    $deal = $this->model;
                    $form->addRule(['cms_contract_id'], function ($attribute) use ($form, $deal, $hidden) {
                        if ($form->{$attribute} === self::CONTRACT_KEEP) {
                            // Resolved on the server: only a service that has a hidden contract keeps it.
                            if (!$hidden) {
                                $form->addError($attribute, 'Выберите договор из списка.');
                            }

                            return;
                        }
                        $deal->cms_contract_id = (int)$form->{$attribute} ?: null;
                        if (!$deal->validate(['cms_contract_id'])) {
                            $form->addError($attribute, (string)$deal->getFirstError('cms_contract_id'));
                        }
                    }, ['skipOnEmpty' => false]);
                    $event->sender->formModels = ['link' => $form];
                },
                'on beforeSave' => function (Event $event) {
                    $event->sender->isSaveFormModels = false;
                    $deal = $this->model;
                    if ($event->sender->formModels['link']->cms_contract_id === self::CONTRACT_KEEP) {
                        return;
                    }
                    $deal->cms_contract_id = (int)$event->sender->formModels['link']->cms_contract_id ?: null;
                    if (!$deal->save(false, ['cms_contract_id'])) {
                        throw new \yii\base\UserException('Договор услуги не сохранён.');
                    }
                },
            ],
            'log' => [
                'class' => BackendModelLogAction::class,
            ],
            /*'acts'     => [
                'class'    => BackendModelAction::class,
                'name'     => 'Акты',
                'priority' => 500,
                'callback' => [$this, 'acts'],
                'icon'     => 'fas fa-file-signature',
            ],*/

            /*'attachments' => [
                'class'    => BackendModelAction::class,
                'name'     => 'Приложения и ДС',
                'priority' => 600,
                'callback' => [$this, 'attachments'],
                'icon'     => 'fas fa-paperclip',
            ],*/

            'index' => [
                'filters' => [
                    'visibleFilters' => [
                        'id',
                        'name',
                        'cms_deal_type_id',
                        'is_active',
                        'contract_control',
                    ],

                    'filtersModel' => [
                        'rules' => [
                            [['contract_control'], 'safe'],
                        ],
                        'attributeDefines' => ['contract_control'],
                        'fields' => [
                            'is_active' => [
                                'field' => [
                                    'class' => BoolField::class,
                                ],
                            ],
                            // The control of contracts (Д1-2): «Без договора» and the ready tabs of the section.
                            'contract_control' => [
                                'class' => SelectField::class,
                                'label' => 'Договор',
                                'items' => \skeeks\cms\models\queries\CmsDealQuery::contractControls(),
                                'on apply' => static function (\skeeks\cms\queryfilters\QueryFiltersEvent $e) {
                                    if ((string)$e->field->value !== '') {
                                        $e->dataProvider->query->contractControl((string)$e->field->value);
                                    }
                                },
                            ],
                        ],
                    ],
                ],
                'grid'    => [
                    'rowOptions' => function (CmsDeal $cmsDeal) {
                        $isExpired = $cmsDeal->end_at && $cmsDeal->end_at < time();
                        $isExpiringSoon = $cmsDeal->end_at && !$isExpired
                            && $cmsDeal->end_at < time() + self::EXPIRING_SOON_SECONDS;
                        if (!$cmsDeal->is_active) {
                            return [
                                'class' => 'sx-cms-deal-row--inactive',
                                'style' => 'opacity: 0.5;',
                            ];
                        }

                        if ($isExpired) {
                            return [
                                'class' => 'sx-collection-item--danger',
                            ];
                        }

                        if ($isExpiringSoon) {
                            return [
                                'class' => 'sx-collection-item--warning',
                            ];
                        }

                        return [];
                    },
                    'on init' => function (Event $e) {
                        /**
                         * @var $dataProvider ActiveDataProvider
                         * @var $query ActiveQuery
                         */
                        $query = $e->sender->dataProvider->query;

                        $query->select([
                            CmsDeal::tableName().'.*',
                            'end_at_sort' => new Expression("IF (end_at IS NULL, '0', '1')"),
                        ]);

                        $query->forManager();
                        if (CmsDeal::hasContractColumn()) {
                            $query->with('contract');
                        }

                    },

                    'sortAttributes' => [
                        'end_at_sort' => [
                            'asc'  => ['end_at_sort' => SORT_ASC],
                            'desc' => ['end_at_sort' => SORT_DESC],
                            'name' => 'Количество платежей',
                        ],
                    ],
                    'defaultOrder'   => [
                        'is_active'   => SORT_DESC,
                        'end_at_sort' => SORT_DESC,
                        'end_at'      => SORT_ASC,
                    ],
                    'visibleColumns' => [
                        'checkbox',
                        'actions',
                        //'crm_service_id',

                        //'id',
                        //'name',

                        'customName',

                        //'serial_number',

                        //'start_at',
                        //'end_at',

                        'amount',

                        'client',

                        'contract',

                        //'is_periodic',
                        //'is_active',
                        //'is_auto',

                        //'period',
                        //'description',
                    ],
                    'columns'        => [

                        // The contract of the service (Д1-2): its number and state; a contract the employee does not see is not opened.
                        'contract' => [
                            'format' => 'raw',
                            'label'  => 'Договор',
                            'attribute' => 'cms_contract_id',
                            'value'  => function (CmsDeal $cmsDeal, $key = null, $index = null, $column = null) {
                                $muted = static fn(string $text) => Html::tag('span', Html::encode($text), ['class' => 'sx-collection-cell__secondary']);
                                if (!CmsDeal::hasContractColumn() || !$cmsDeal->cms_contract_id) {
                                    return $muted('Без договора');
                                }
                                // The contracts of the whole page in two queries, not two per row.
                                if ($column && $column->grid && $column->grid->dataProvider) {
                                    $this->primeContracts($column->grid->dataProvider->getModels());
                                }
                                $contract = $cmsDeal->contract;
                                if (!$contract) {
                                    return $muted('Без договора');
                                }
                                if (!$this->seesContract($contract)) {
                                    // A contract the employee does not see is not named.
                                    return $muted('Указан, вам недоступен');
                                }
                                $number = trim((string)$contract->number) !== '' ? '№ '.trim((string)$contract->number) : 'без номера';
                                $state = $contract->state;
                                $tone = \skeeks\cms\models\CmsContract::stateTone($state);
                                $link = BackendEntityLink::widget([
                                    'controllerId' => '/cms/admin-cms-contract',
                                    'modelId'      => $contract->id,
                                    'label'        => $number,
                                    'options'      => ['aria-label' => (string)$contract->asText],
                                ]);

                                return Html::tag('div',
                                    Html::tag('span', $link)
                                    .Html::tag('span', Html::encode(\skeeks\cms\models\CmsContract::stateName($state)), ['class' => trim('sx-status '.($tone ? 'sx-status--'.$tone : ''))]),
                                    ['class' => 'sx-collection-cell sx-collection-cell--stack']);
                            },
                        ],

                        'client' => [
                            'format' => 'raw',
                            'label'  => 'Клиент',
                            'headerOptions' => [
                                'style' => 'min-width: 200px; padding-left: 24px;',
                            ],
                            'contentOptions' => [
                                'style' => 'min-width: 200px; padding-left: 24px;',
                            ],
                            'value'  => function (CmsDeal $cmsDeal) {
                                $result = [];

                                if ($cmsDeal->company) {
                                    $result[] = BackendEntityLink::widget([
                                        'controllerId' => '/cms/admin-cms-company',
                                        'modelId'      => $cmsDeal->company->id,
                                        'content'      => '<i class="fas fa-users"></i> '.Html::encode($cmsDeal->company->asText),
                                        'options'      => [
                                            'class' => 'sx-preview-card__related',
                                        ],
                                    ]);
                                } elseif ($cmsDeal->user) {
                                    $result[] = BackendEntityLink::widget([
                                        'controllerId' => '/cms/admin-user',
                                        'modelId'      => $cmsDeal->user->id,
                                        'content'      => '<i class="fas fa-user"></i> '.Html::encode($cmsDeal->user->asText),
                                        'options'      => [
                                            'class' => 'sx-preview-card__related',
                                        ],
                                    ]);
                                }

                                return implode(', ', $result);
                            },
                        ],


                        'cms_company_id' => [
                            'headerOptions'  => [
                                'style' => 'max-width: 150px;',
                            ],
                            'contentOptions' => [
                                'style' => 'max-width: 150px;',
                            ],

                            'value' => function (CmsDeal $cmsDeal) {

                                if ($cmsDeal->company) {
                                    return BackendEntityLink::widget([
                                        'controllerId' => '/cms/admin-cms-company',
                                        'modelId'      => $cmsDeal->company->id,
                                        'content'      => '<i class="far fa-user"></i> '.Html::encode($cmsDeal->company->asText),
                                        'options'      => [
                                            'class' => 'sx-preview-card__related',
                                        ],
                                    ]);
                                } else {
                                    return '';
                                }


                            },
                        ],
                        'cms_user_id'    => [
                            'headerOptions'  => [
                                'style' => 'max-width: 150px;',
                            ],
                            'contentOptions' => [
                                'style' => 'max-width: 150px;',
                            ],

                            'value' => function (CmsDeal $cmsDeal) {

                                if ($cmsDeal->user) {
                                    return BackendEntityLink::widget([
                                        'controllerId' => '/cms/admin-user',
                                        'modelId'      => $cmsDeal->user->id,
                                        'content'      => '<i class="far fa-user"></i> '.Html::encode($cmsDeal->user->asText),
                                        'options'      => [
                                            'class' => 'sx-preview-card__related',
                                        ],
                                    ]);
                                } else {
                                    return '';
                                }
                            },
                        ],

                        'end_at_sort' => [
                            'format'    => 'raw',
                            'label'     => 'Количество платежей',
                            'attribute' => 'end_at_sort',
                            'value'     => function (CmsDeal $cmsDeal) {
                                return \Yii::$app->formatter->asInteger($cmsDeal->raw_row['end_at_sort']);
                            },
                        ],

                        'is_active' => [
                            'class' => BooleanColumn::class,
                        ],

                        'is_auto' => [
                            'class' => BooleanColumn::class,
                        ],

                        'start_at' => [
                            'class' => DateColumn::class,
                        ],
                        'end_at'   => [
                            //'class' => DateColumn::class,
                            'value' => function (CmsDeal $cmsDeal, $key, $index) {

                                $reuslt = "<div>";
                                if ($cmsDeal->end_at < time() && $cmsDeal->end_at && $cmsDeal->is_active) {
                                    $reuslt = "<div class='sx-text--danger'>";
                                }

                                $reuslt .= \Yii::$app->formatter->asDate($cmsDeal->end_at)."<br /><small>".\Yii::$app->formatter->asRelativeTime($cmsDeal->end_at)."</small>";
                                $reuslt .= "</div>";
                                return $reuslt;
                            },
                        ],

                        'customName' => [
                            'format' => 'raw',
                            'label'  => 'Услуга',
                            'value'  => function (CmsDeal $cmsDeal, $key, $index) {
                                $reuslt = "<div class='sx-collection-cell sx-collection-cell--stack'>";
                                $dateName = "Закончится";
                                if ($cmsDeal->end_at < time() && $cmsDeal->end_at && $cmsDeal->is_active) {
                                    $dateName = "Закончилась";
                                    $reuslt = "<div class='sx-collection-cell sx-collection-cell--stack'>";
                                } elseif (!$cmsDeal->is_active) {
                                    $dateName = "Закончилась";
                                }
                                $reuslt .= Html::tag(
                                    'small',
                                    Html::encode($cmsDeal->dealType->name),
                                    ['class' => 'sx-collection-cell__subtle']
                                );
                                $reuslt .= BackendEntityLink::widget([
                                    'controllerId' => '/cms/admin-cms-deal',
                                    'modelId'      => $cmsDeal->id,
                                    'label'        => $cmsDeal->asShortText,
                                    'options'      => [
                                        'class' => 'sx-collection-cell__primary',
                                    ],
                                ]);

                                if ($cmsDeal->end_at) {
                                    $dateClass = $cmsDeal->end_at < time() && $cmsDeal->is_active
                                        ? 'sx-collection-cell__secondary sx-text--danger'
                                        : 'sx-collection-cell__secondary';
                                    $reuslt .= Html::tag(
                                        'div',
                                        Html::encode($dateName.': '.\Yii::$app->formatter->asDate($cmsDeal->end_at)),
                                        [
                                            'class' => $dateClass,
                                            'title' => \Yii::$app->formatter->asRelativeTime($cmsDeal->end_at),
                                        ]
                                    );
                                }

                                if ($cmsDeal->description) {
                                    $reuslt .= Html::tag(
                                        'small',
                                        Html::encode($cmsDeal->description),
                                        ['class' => 'sx-collection-cell__secondary']
                                    );
                                }


                                $reuslt .= "</div>";
                                $media = BackendEntityLink::widget([
                                    'controllerId' => '/cms/admin-cms-deal',
                                    'modelId'      => $cmsDeal->id,
                                    'content'      => BackendEntityMedia::widget([
                                        'image' => $cmsDeal->company ? $cmsDeal->company->cmsImage : null,
                                        'icon'  => 'handshake',
                                    ]),
                                    'options'      => [
                                        'class'      => 'sx-preview-card__media-link',
                                        'aria-label' => (string)$cmsDeal->asShortText,
                                    ],
                                ]);

                                return Html::tag('div',
                                    Html::tag('div', $media, ['class' => 'sx-preview-card__media']).
                                    Html::tag('div', $reuslt, ['class' => 'sx-preview-card__content']),
                                    ['class' => 'sx-preview-card']
                                );
                            },
                        ],

                        'amount' => [
                            'format' => 'raw',
                            'headerOptions'  => [
                                'style' => 'max-width: 80px;',
                            ],
                            'contentOptions' => [
                                'style' => 'max-width: 80px;',
                            ],

                            'value' => function (CmsDeal $cmsDeal) {

                                if ($cmsDeal->money->amount > 0) {
                                    $money = (string)$cmsDeal->money;
                                    if ($cmsDeal->period) {
                                        $money .= "/".StringHelper::strtolower($cmsDeal->periodAsText);

                                        if ($cmsDeal->is_auto) {
                                            $money .= '&nbsp;<i class="fas fa-check sx-text--success" title="Включено автопродление/автоотключение услуги"></i>';
                                        }
                                    }
                                    return Html::tag('span', $money, ['class' => 'sx-collection-cell__amount']);
                                } else {
                                    return ' — ';
                                }

                            },
                        ],

                        'is_periodic' => [
                            'class' => BooleanColumn::class,
                        ],
                        'period'      => [
                            'value' => function (CmsDeal $cmsDeal) {
                                return $cmsDeal->periodAsText;
                            },
                        ],
                    ],
                ],
            ],

            /*"properties" => [
                'class'        => BackendModelMultiDialogEditAction::class,
                "name"         => "Свойства услуги",
                "viewDialog"   => null,
                "eachCallback" => [$this, 'eachPactProperty'],
                "eachAccessCallback" => function ($model) {
                    return \Yii::$app->user->can($this->permissionName."/update", ['model' => $model]);
                },
                "accessCallback"     => function () {
                    return (\Yii::$app->user->can($this->permissionName."/update"));
                },
            ],*/

            'activate-multi'   => [
                'class'     => BackendModelMultiActivateAction::class,
                'attribute' => "is_active",
                'value'     => true,
            ],
            'deactivate-multi' => [
                'class'     => BackendModelMultiDeactivateAction::class,
                'attribute' => "is_active",
                'value'     => false,
            ],

            'delete' => [
                'accessCallback' => function (BackendModelAction $action) {

                    /**
                     * @var $model CmsDeal
                     */
                    $model = $action->model;

                    if (!$model) {
                        return false;
                    }

                    if ($model->bills || $model->payments
                        /*|| $model->external_id*/
                    ) {
                        return false;
                    }

                    return true;
                },
            ]
        ]);

        //ArrayHelper::remove($actions, 'delete');
        ArrayHelper::remove($actions, 'delete-multi');

        // «Доступны сотруднику»: the services the chosen employee sees (administrator only).
        $actions['index'] = \skeeks\cms\crm\WorkerVisibilityFilter::apply($actions['index']);

        return $actions;
    }


    public function view()
    {
        return $this->render($this->action->id);
    }

    /**
     * Access settings and the composition of the deal change only for a deal the
     * employee sees, after the tables of "Сделка как услуга" exist.
     */
    public function canManageDealAccess(): bool
    {
        $model = $this->model;
        return $model
            && \skeeks\cms\models\queries\CmsDealQuery::dealAccessReady()
            && CmsDeal::find()->forManager()->andWhere([CmsDeal::tableName().'.id' => (int)$model->id])->exists();
    }

    /**
     * The resource of this deal named by ?type=&id= (move-resource); null for one that does not move.
     */
    public function movedResource(): ?\skeeks\cms\deal\DealResource
    {
        $type = (string)\Yii::$app->request->get('type');
        $id = (int)\Yii::$app->request->get('id');
        if (!$this->model || $type === '' || !$id || !\Yii::$app->has('dealAccess')) {
            return null;
        }
        $resource = \Yii::$app->get('dealAccess')->resource($type, $id);
        return $resource && $resource->isMovable && (int)$resource->dealId === (int)$this->model->id ? $resource : null;
    }

    /**
     * Deals of the same client (company, or the person of a personal deal) a resource may move to.
     *
     * @return array deal id => label, active deals first
     */
    public function moveTargets(): array
    {
        $model = $this->model;
        $query = CmsDeal::find()->forManager()->with('dealType')
            ->andWhere(['!=', CmsDeal::tableName().'.id', (int)$model->id])
            ->orderBy([CmsDeal::tableName().'.is_active' => SORT_DESC, CmsDeal::tableName().'.id' => SORT_DESC]);
        if ($model->cms_company_id) {
            $query->andWhere([CmsDeal::tableName().'.cms_company_id' => (int)$model->cms_company_id]);
        } elseif ($model->cms_user_id) {
            $query->andWhere([CmsDeal::tableName().'.cms_company_id' => null, CmsDeal::tableName().'.cms_user_id' => (int)$model->cms_user_id]);
        } else {
            return [];
        }
        $result = [];
        foreach ($query->all() as $deal) {
            $result[(int)$deal->id] = $deal->name.($deal->dealType ? ' — '.$deal->dealType->name : '').($deal->is_active ? '' : ' (не активна)');
        }
        return $result;
    }

    /** @var bool[] contract id => the employee sees it */
    private $_seenContracts = [];

    /** The contract is opened only by an employee who sees it (CmsContractQuery::forManager()); memoized per request. */
    public function seesContract(\skeeks\cms\models\CmsContract $contract): bool
    {
        $id = (int)$contract->id;
        if (!isset($this->_seenContracts[$id])) {
            $this->_seenContracts[$id] = \skeeks\cms\models\CmsContract::find()->forManager()
                ->andWhere([\skeeks\cms\models\CmsContract::tableName().'.id' => $id])->exists();
        }

        return $this->_seenContracts[$id];
    }

    /**
     * The contracts of a page of services at once: the records for the rows
     * and what the employee sees of them — for the list column.
     *
     * @param CmsDeal[] $deals
     */
    public function primeContracts(array $deals): void
    {
        $missing = [];
        foreach ($deals as $deal) {
            if ($deal instanceof CmsDeal && $deal->cms_contract_id && !$deal->isRelationPopulated('contract')) {
                $missing[(int)$deal->cms_contract_id][] = $deal;
            }
        }
        if (!$missing) {
            return;
        }
        $class = \skeeks\cms\models\CmsContract::class;
        $contracts = $class::find()->andWhere([$class::tableName().'.id' => array_keys($missing)])->indexBy('id')->all();
        $seen = array_flip(array_map('intval', $class::find()->forManager()->andWhere([$class::tableName().'.id' => array_keys($missing)])
            ->select($class::tableName().'.id')->column()));
        foreach ($missing as $id => $rows) {
            $this->_seenContracts[$id] = isset($seen[$id]);
            foreach ($rows as $deal) {
                $deal->populateRelation('contract', $contracts[$id] ?? null);
            }
        }
    }

    /** The value of the window «Договор услуги» for a linked contract the employee does not see: «оставить текущий». */
    const CONTRACT_KEEP = 'keep';

    /** The service is under a contract the acting employee does not see. */
    public function hasHiddenContract(CmsDeal $model): bool
    {
        // The stored link: the window may have put another value into the object while validating.
        $id = (int)($model->getOldAttribute('cms_contract_id') ?: 0);
        $contract = $id ? \skeeks\cms\models\CmsContract::findOne($id) : null;

        return $contract !== null && !$this->seesContract($contract);
    }

    /** \return array contract id => «Договор № 12 от 10.12.2026 — действует» of the client of the service */
    public function contractOptions(CmsDeal $model): array
    {
        $result = [];
        // The linked contract the employee does not see stays the chosen value, unnamed and without its id:
        // saving the window must not unlink it, and the page must not carry the id of a hidden contract.
        if ($this->hasHiddenContract($model)) {
            $result[self::CONTRACT_KEEP] = 'Текущий договор (вам недоступен)';
        }
        foreach ($model->availableContracts()->orderBy([\skeeks\cms\models\CmsContract::tableName().'.id' => SORT_DESC])->all() as $contract) {
            $result[(int)$contract->id] = $contract->asText.' — '.mb_strtolower($contract->stateName);
        }

        return $result;
    }

    public function contractFields($action)
    {
        $model = $this->model;
        $options = $this->contractOptions($model);
        $create = (string)\skeeks\cms\backend\helpers\BackendUrlHelper::createByParams([
            '/cms/admin-cms-contract/create',
            'CmsContract' => array_filter(['cms_company_id' => $model->cms_company_id, 'cms_user_id' => $model->cms_company_id ? null : $model->cms_user_id]),
        ])->enableEmptyLayout()->url;
        $createLink = Html::a('Создать договор', $create, ['target' => '_blank', 'data-pjax' => 0]);

        return [
            'link.cms_contract_id' => [
                'class' => SelectField::class,
                'items' => $options,
                'hint'  => $options
                    ? 'Основные договоры этого клиента. Пусто — услуга без договора. '.$createLink
                    : 'У клиента нет договоров, которые можно выбрать. '.$createLink,
            ],
        ];
    }

    public function clientOpenFields($action)
    {
        /** @var \skeeks\cms\deal\DealAccess $dealAccess */
        $dealAccess = \Yii::$app->get('dealAccess');
        $info = $dealAccess->openInfo($this->model);
        $type = $this->model->dealType;

        return [
            [
                'class'   => HtmlBlock::class,
                'content' => Html::tag('div', Html::tag('p',
                    'Тип услуги «'.Html::encode($type ? $type->name : '—').'» задаёт, что можно открыть клиенту. Здесь это можно только сузить для этой услуги; итог для человека — его права, но не больше открытого.'
                ), ['class' => 'col-12']),
            ],
            [
                'class'   => HtmlBlock::class,
                'content' => \skeeks\cms\widgets\admin\DealAccessLevelsWidget::widget([
                    'name'      => Html::getInputName($action->formModels['open'], 'levels'),
                    'levels'    => array_map(static function ($area) { return $area['open']; }, $info),
                    'maxLevels' => array_map(static function ($area) { return $area['type']; }, $info),
                    'noneLabel' => 'Закрыто',
                ]),
            ],
        ];
    }

    public function moveResourceFields($action)
    {
        $resource = $this->movedResource();
        $provider = \Yii::$app->get('dealAccess')->getProvider($resource->type);
        $targets = $this->moveTargets();
        $create = (string)\skeeks\cms\backend\helpers\BackendUrlHelper::createByParams([
            '/cms/admin-cms-deal/create',
            'CmsDeal' => array_filter(['cms_company_id' => $this->model->cms_company_id, 'cms_user_id' => $this->model->cms_company_id ? null : $this->model->cms_user_id]),
        ])->enableEmptyLayout()->url;

        return [
            [
                'class'   => HtmlBlock::class,
                'content' => Html::tag('div',
                    Html::tag('p', Html::encode(($provider ? $provider->label() : $resource->type).' «'.$resource->title.'»'), ['style' => 'font-weight: 600;'])
                    .Html::tag('p', 'Задачи этого ресурса останутся в текущей услуге как её история. Права людей клиента и уведомления будут считаться по новой услуге.'),
                    ['class' => 'col-12']
                ),
            ],
            'move.to_deal_id' => [
                'class' => SelectField::class,
                'items' => $targets,
                'hint'  => $targets
                    ? 'Услуги этого же клиента. '.Html::a('Создать услугу', $create, ['target' => '_blank', 'data-pjax' => 0])
                    : 'У клиента нет других услуг. '.Html::a('Создать услугу', $create, ['target' => '_blank', 'data-pjax' => 0]),
            ],
        ];
    }

    protected function registerClientSwitcher($model, $modelId)
    {
        $this->view->registerCSS(<<<CSS
.field-{$modelId}-cms_company_id {
    display: none;
}
.field-{$modelId}-cms_user_id {
    display: none;
}
.btn.sx-active {
    background: #6c757d !important;
    color: white;
}
CSS
        );

        $cms_company_id = (int) $model->cms_company_id;
        $cms_user_id = (int) $model->cms_user_id;

        $this->view->registerJs(<<<JS
var {$modelId}_cms_company_id = {$cms_company_id};
var {$modelId}_cms_user_id = {$cms_user_id};

$("body").on("click", ".sx-choose-paymenter .btn", function(e, data) {
    $(".field-{$modelId}-cms_company_id").slideUp();
    $(".field-{$modelId}-cms_user_id").slideUp();

    var is_first = false;

    if (data) {
        if (data.is_first) {
            is_first = true;
        }
    }

    if (is_first === false) {
        $("#{$modelId}-cms_company_id").val("");
        $("#{$modelId}-cms_user_id").val("");
    }

    $(".sx-choose-paymenter .btn").removeClass("sx-active");
    $(this).addClass("sx-active");
    $($(this).data("view")).slideDown();
    return false;
});

function reload{$modelId}ClientView() {
    var cms_company_id = $("#{$modelId}-cms_company_id").val();
    var cms_user_id = $("#{$modelId}-cms_user_id").val();

    if (cms_company_id) {
        $(".cms_company_id-btn").trigger("click", {
            'is_first' : true
        });
    } else if(cms_user_id) {
        $(".cms_user_id-btn").trigger("click", {
            'is_first' : true
        });
    }

    return false;
}

reload{$modelId}ClientView();

$(document).on('pjax:complete', function (e) {
    setTimeout(function() {
        reload{$modelId}ClientView();
    }, 200);
});
JS
        );
    }

    public function updateFields($action)
    {

        /**
         * @var $model CmsDeal
         */
        $model = $action->model;
        $model->load(\Yii::$app->request->get());
        // Opened from a deal: the client of the deal.
        \skeeks\cms\crm\LeadLinkField::applyLeadClient($model);
        $this->registerClientSwitcher($model, 'cmsdeal');

        if (!$model->name && $model->dealType && \Yii::$app->request->post(RequestResponse::DYNAMIC_RELOAD_NOT_SUBMIT)) {
            $model->name = $model->dealType->name;
            $model->is_periodic = $model->dealType->is_periodic;
            $model->period = $model->dealType->period;
        }


        $result = [

            'doc' => [
                'class'  => FieldSet::class,
                'name'   => 'Услуга',
                'fields' => [


                    'cms_deal_type_id' => [
                        'class'          => SelectField::class,
                        'items'          => ArrayHelper::map(
                            CmsDealType::find()->all(),
                            'id',
                            'asText'
                        ),
                        'elementOptions' => [
                            'data' => [
                                'form-reload' => 'true',
                            ],
                        ],
                    ],

                    'name',
                    'description'      => [
                        'class'          => TextareaField::class,
                        'elementOptions' => [
                            'placeholder' => 'Данные из этого поля видят клиенты',
                        ],
                    ],


                ],
            ],

            'client' => [
                'class'  => FieldSet::class,
                'name'   => 'Клиент',
                'fields' => [
                    'div' => [
                        'class' => HtmlBlock::class,
                        'content' => '<div class="col-12 sx-choose-paymenter form-group"><div class="btn-group btn-block" role="group" aria-label="Basic example">
                              <button type="button" class="btn btn-default cms_company_id-btn" data-view=".field-cmsdeal-cms_company_id">&#1050;&#1086;&#1084;&#1087;&#1072;&#1085;&#1080;&#1103;</button>
                              <button type="button" class="btn btn-default cms_user_id-btn" data-view=".field-cmsdeal-cms_user_id">&#1050;&#1083;&#1080;&#1077;&#1085;&#1090;</button>
                            </div></div>',
                    ],

                    'cms_company_id' => [
                        'class'        => WidgetField::class,
                        'widgetClass'  => AjaxSelectModel::class,
                        'widgetConfig' => [
                            'modelClass'  => CmsCompany::class,
                            'searchQuery' => function ($word = '') {
                                $query = CmsCompany::find()->forManager();
                                if ($word) {
                                    $query->search($word);
                                }
                                return $query;
                            },
                        ],
                    ],
                    'cms_user_id'    => [
                        'class'        => WidgetField::class,
                        'widgetClass'  => AjaxSelectModel::class,
                        'widgetConfig' => [
                            'modelClass'  => CmsUser::class,
                            'searchQuery' => function ($word = '') {
                                $query = CmsUser::find()->forManager();
                                if ($word) {
                                    $query->search($word);
                                }
                                return $query;
                            },
                        ],
                    ],

                    // The deal of the service (owner's decision 29.10.2026).
                    'cms_lead_id' => $model->hasAttribute('cms_lead_id') ? \skeeks\cms\crm\LeadLinkField::config($model) : null,

                    // The contract of the service (Д1-2): main contracts of the chosen client (CmsDeal::availableContracts()).
                    // A linked contract the employee does not see is neither named nor offered for a change here.
                    'cms_contract_id' => !CmsDeal::hasContractColumn() ? null
                        : ($model->cms_contract_id && $model->contract && !$this->seesContract($model->contract)
                            ? [
                                'class'   => HtmlBlock::class,
                                'content' => Html::tag('div', Html::tag('p', 'Договор услуги указан, но вам недоступен: его видит сотрудник с полным доступом к клиенту.',
                                    ['class' => 'sx-collection-cell__secondary']), ['class' => 'col-12']),
                            ]
                            : $this->contractField($model)),
                ],
            ],

        ];
        if (!$model->hasAttribute('cms_lead_id')) {
            unset($result['client']['fields']['cms_lead_id']);
        }
        if (!CmsDeal::hasContractColumn()) {
            unset($result['client']['fields']['cms_contract_id']);
        }


        $result['is_periodic'] = [
            'class'          => BoolField::class,
            'elementOptions' => [
                'data' => [
                    'form-reload' => 'true',
                ],
            ],
        ];

        if ($model->is_periodic) {
            $result['period'] = [
                'class' => SelectField::class,
                'items' => CmsDealType::optionsForPeriod(),
            ];
        }

        $result['amount'] = [
            'class' => NumberField::class,
            'step'  => 0.01,
        ];
        $result['currency_code'] = [
            'class' => SelectField::class,
            'items' => ArrayHelper::map(
                MoneyCurrency::find()->where(['is_active' => 1])->all(),
                'code',
                'asText'
            ),
        ];


        $result[] = [
            'class'   => HtmlBlock::class,
            'content' => '<div class="row"><div class="col-6">',
        ];
        $result['start_at'] = [
            'class'        => WidgetField::class,
            'widgetClass'  => DateControl::class,
            'widgetConfig' => [
                'type' => DateControl::FORMAT_DATETIME,
            ],
        ];
        $result[] = [
            'class'   => HtmlBlock::class,
            'content' => '</div><div class="col-6">',
        ];
        $result['end_at'] = [
            'class'        => WidgetField::class,
            'widgetClass'  => DateControl::class,
            'widgetConfig' => [

                'type' => DateControl::FORMAT_DATETIME,
                //                    'displayFormat' => 'php: d/m/Y',

                //'type' => DateControl::FORMAT_DATE,
            ],
        ];
        $result[] = [
            'class'   => HtmlBlock::class,
            'content' => '</div></div>',
        ];


        $result['is_active'] = [
            'class' => BoolField::class,
        ];

        $result['is_auto'] = [
            'class' => BoolField::class,
        ];

        if ($model->isNewRecord) {
            $result['isCreateNotify'] = [
                'class' => BoolField::class,
            ];
        }


        return $result;
    }


    /**
     * The field «Договор» of the form: the client inputs of the form narrow the
     * contracts while the client is being chosen (as LeadLinkField does for the
     * deal); the server rule is CmsDeal::validateContract().
     */
    protected function contractField(CmsDeal $model): array
    {
        $companyInput = Html::getInputId($model, 'cms_company_id');
        $userInput = Html::getInputId($model, 'cms_user_id');

        return [
            'class'        => WidgetField::class,
            'widgetClass'  => AjaxSelectModel::class,
            'hint'         => 'Договор, по которому оказывается услуга: основной договор этого клиента. Можно оставить пустым.',
            'widgetConfig' => [
                'modelClass'  => \skeeks\cms\models\CmsContract::class,
                'searchQuery' => function ($word = '') use ($model) {
                    $request = \Yii::$app->request;
                    $companyId = (int)($request->get('cms_company_id') ?: ($request->get('cms_user_id') ? 0 : $model->cms_company_id));
                    $userId = (int)($request->get('cms_user_id') ?: $model->cms_user_id);
                    // A service with the chosen client: its own rule gives the contracts.
                    $probe = new CmsDeal(['cms_company_id' => $companyId ?: null, 'cms_user_id' => $companyId ? null : ($userId ?: null)]);
                    $probe->setOldAttribute('cms_contract_id', $model->getOldAttribute('cms_contract_id'));
                    $query = $probe->availableContracts();
                    if ($word) {
                        $query->search($word);
                    }

                    return $query->orderBy([\skeeks\cms\models\CmsContract::tableName().'.id' => SORT_DESC]);
                },
                'pluginOptions' => [
                    'ajax' => [
                        // The visible client input wins: the switcher «Компания / Клиент» hides the other one.
                        'data' => new \yii\web\JsExpression('function(params) {
                            var c = $("#'.$companyInput.'"), u = $("#'.$userInput.'");
                            var company = c.length && c.closest(".form-group").is(":visible") ? c.val() : "";
                            var user = !company && u.length && u.closest(".form-group").is(":visible") ? u.val() : "";
                            return {q: params.term, cms_company_id: company || "", cms_user_id: user || ""};
                        }'),
                    ],
                ],
            ],
        ];
    }

    public function bills()
    {
        if ($controller = \Yii::$app->createController('/cms/admin-cms-bill')) {
            /**
             * @var $controller BackendController
             * @var $indexAction BackendGridModelAction
             */
            $controller = $controller[0];
            $controller->actionsMap = [
                'index' => [
                    'configKey'         => $this->action->uniqueId,
                    'backendShowingKey' => $this->action->uniqueId,
                    'url'               => $this->action->urlData,
                ],
            ];

            if ($indexAction = ArrayHelper::getValue($controller->actions, 'index')) {
                $indexAction->url = $this->action->urlData;
                //$indexAction->filters = false;
                $visibleColumns = $indexAction->grid['visibleColumns'];

                //ArrayHelper::removeValue($visibleColumns, 'sender_crm_contractor_id');
                //ArrayHelper::removeValue($visibleColumns, 'receiver_crm_contractor_id');

                $indexAction->backendShowings = false;
                $indexAction->grid['visibleColumns'] = $visibleColumns;
                $indexAction->grid['columns']['actions']['isOpenNewWindow'] = true;
                $indexAction->grid['on init'] = function (Event $e) {

                    $dataProvider = $e->sender->dataProvider;

                    //$dataProvider->query->joinWith("crmBill2pacts as crmBill2pacts");
                    $dataProvider->query->forManager();
                    $dataProvider->query->joinWith("deals as deals");

                    $dataProvider->query->andWhere([
                        'or',
                        ['deals.id' => $this->model->id],
                    ]);
                };


                $indexAction->on('beforeRender', function (Event $event) use ($controller) {
                    if ($createAction = ArrayHelper::getValue($controller->actions, 'create')) {

                        $actions = [];
                        $createAction->isVisible = true;

                        /**
                         * @var $model CmsDeal
                         */
                        $model = $this->model;
                        /**
                         * @var $createAction BackendModelCreateAction
                         */
                        $createAction->url = ArrayHelper::merge($createAction->urlData, [
                            "ShopBill" => [
                                "deals"          => [$this->model->id],
                                "cms_company_id" => $model->cms_company_id ? $model->cms_company_id : "",
                                "cms_user_id"    => $model->cms_user_id ? $model->cms_user_id : "",
                            ],
                        ]);
                        $createAction->name = "Выставить счёт";

                        /**
                         * @var $contractor CrmContractor
                         */

                        $actions[] = $createAction;


                        $event->content = ControllerActionsWidget::widget([
                                'actions'         => $actions,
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

                        /*$event->content = ContextMenuControllerActionsWidget::widget([
                                'actions'         => $actions,
                                'isOpenNewWindow' => true,
                                'button'          => [
                                    'class' => 'btn btn-primary',
                                    //'style' => 'font-size: 11px; cursor: pointer;',
                                    'tag'   => 'button',
                                    'label' => 'Выставить счет',
                                ],
                            ])."<br><br>";*/

                    }

                });


                return $indexAction->run();
            }
        }

        throw new ForbiddenHttpException("Нет доступа к разделу");
    }


    public function documents()
    {
        if ($controller = \Yii::$app->createController('/cms/admin-cms-document')) {
            /**
             * @var $controller BackendController
             * @var $indexAction BackendGridModelAction
             */
            $controller = $controller[0];
            $controller->actionsMap = [
                'index' => [
                    'configKey'         => $this->action->uniqueId,
                    'backendShowingKey' => $this->action->uniqueId,
                    'url'               => $this->action->urlData,
                ],
            ];

            if ($indexAction = ArrayHelper::getValue($controller->actions, 'index')) {
                $indexAction->url = $this->action->urlData;
                $indexAction->backendShowings = false;
                $indexAction->grid['columns']['actions']['isOpenNewWindow'] = true;
                $indexAction->grid['on init'] = function (Event $e) {
                    $dataProvider = $e->sender->dataProvider;
                    $dataProvider->query->forManager();
                    $dataProvider->query->joinWith('deals as deals');
                    $dataProvider->query->andWhere(['deals.id' => $this->model->id]);
                    $dataProvider->query->groupBy(ShopDocument::tableName().'.id');
                };

                $indexAction->on('beforeRender', function (Event $event) use ($controller) {
                    if ($createAction = ArrayHelper::getValue($controller->actions, 'create')) {
                        /** @var CmsDeal $model */
                        $model = $this->model;
                        $createAction = clone $createAction;
                        $createAction->url = ArrayHelper::merge($createAction->urlData, [
                            'ShopDocument' => [
                                'deals'          => [$model->id],
                                'cms_company_id' => $model->cms_company_id ?: '',
                                'cms_user_id'    => $model->cms_user_id ?: '',
                            ],
                        ]);
                        $createAction->name = 'Создать документ';

                        $event->content = ControllerActionsWidget::widget([
                            'actions'      => [$createAction],
                            'minViewCount' => 1,
                            'itemTag'      => 'button',
                            'itemOptions'  => ['class' => 'btn btn-primary'],
                        ]).'<br>';
                    }
                });

                return $indexAction->run();
            }
        }

        throw new ForbiddenHttpException("Нет доступа к разделу");
    }


    public function payments()
    {
        if ($controller = \Yii::$app->createController('/shop/admin-payment')) {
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
                //$indexAction->filters = false;
                $indexAction->backendShowings = false;

                $visibleColumns = $indexAction->grid['visibleColumns'];

                ArrayHelper::removeValue($visibleColumns, 'client');
                /*ArrayHelper::removeValue($visibleColumns, 'sender_crm_contractor_id');*/
                /*ArrayHelper::removeValue($visibleColumns, 'receiver_crm_contractor_id');*/

                $indexAction->grid['visibleColumns'] = $visibleColumns;
                $indexAction->grid['columns']['actions']['isOpenNewWindow'] = true;
                $indexAction->grid['on init'] = function (Event $e) {

                    $dataProvider = $e->sender->dataProvider;
                    $dataProvider->query->forManager();
                    $dataProvider->query->joinWith("deals as deals");

                    $dataProvider->query->andWhere([
                        'or',
                        ['deals.id' => $this->model->id],
                    ]);
                };


                $indexAction->on('beforeRender', function (Event $event) use ($controller) {
                    if ($createAction = ArrayHelper::getValue($controller->actions, 'create')) {


                        $model = $this->model;
                        $actions = [];
                        $createAction->isVisible = true;
                        $createAction2 = clone $createAction;

                        /**
                         * @var $createAction BackendModelCreateAction
                         */
                        $createAction->url = ArrayHelper::merge($createAction->urlData, [
                            "ShopPayment" => [
                                "deals"          => [$this->model->id],
                                "cms_company_id" => $model->cms_company_id ? $model->cms_company_id : "",
                                "cms_user_id"    => $model->cms_user_id ? $model->cms_user_id : "",
                                'is_debit'       => 1,
                            ],
                        ]);


                        $createAction->name = "Заплатили нам";


                        $createAction2->url = ArrayHelper::merge($createAction2->urlData, [
                            "ShopPayment" => [
                                "deals"          => [$this->model->id],
                                "cms_company_id" => $model->cms_company_id ? $model->cms_company_id : "",
                                "cms_user_id"    => $model->cms_user_id ? $model->cms_user_id : "",
                                'is_debit'       => 0,
                            ],
                        ]);
                        $createAction2->name = "Мы заплатили";


                        $actions[] = $createAction;
                        $actions[] = $createAction2;

                        $event->content = ContextMenuControllerActionsWidget::widget([
                                'actions'         => $actions,
                                'isOpenNewWindow' => true,
                                'button'          => [
                                    'class' => 'btn btn-primary',
                                    //'style' => 'font-size: 11px; cursor: pointer;',
                                    'tag'   => 'button',
                                    'label' => 'Добавить платеж',
                                ],
                            ])."<br><br>";
                    }

                });


                return $indexAction->run();
            }
        }

        throw new ForbiddenHttpException("Нет доступа к разделу");
    }
}
