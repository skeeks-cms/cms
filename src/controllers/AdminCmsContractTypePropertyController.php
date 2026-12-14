<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\controllers;

use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\grid\BooleanColumn;
use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractType;
use skeeks\cms\models\CmsContractTypeProperty;
use skeeks\cms\rbac\CmsManager;
use skeeks\yii2\form\Element;
use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\NumberField;
use skeeks\yii2\form\fields\SelectField;
use yii\base\Event;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;

/**
 * «Дополнительные поля» of a kind of contract (step Д2-3а): the standard
 * administration of related properties — as the elements of a form of the
 * form builder — shown as a tab of the card of a kind
 * (AdminCmsContractTypeController, the action `properties`).
 *
 * The section is the one of the kinds (administrators); a field is created,
 * changed and removed by who manages the templates of contracts.
 */
class AdminCmsContractTypePropertyController extends BackendModelStandartController
{
    public function init()
    {
        $this->name = 'Дополнительные поля вида договора';
        $this->modelShowAttribute = 'name';
        $this->modelClassName = CmsContractTypeProperty::class;
        $this->permissionName = CmsManager::PERMISSION_ROLE_ADMIN_ACCESS;
        $this->generateAccessActions = false;

        parent::init();
    }

    public function actions()
    {
        $canManage = static fn() => CmsContractTypeProperty::ready() && CmsContractTemplate::canManage();
        // The settings of the form element are a part of the property: stored as the handler gives them.
        $settings = static function (Event $e) {
            $model = $e->sender->model;
            if ($handler = $model->handler) {
                if ($post = \Yii::$app->request->post()) {
                    $handler->load($post);
                }
                $model->component_settings = $handler->toArray();
            }
        };
        $actions = ArrayHelper::merge(parent::actions(), [
            'index' => [
                'accessCallback' => static fn() => CmsContractTypeProperty::ready(),
                'filters' => false,
                'emptyState' => [
                    'title' => 'Дополнительных полей пока нет',
                    'description' => 'Поле вида заполняется в договоре и подставляется в шаблон меткой ${field.код}: условия поставки, срок отсрочки, особые условия.',
                    'icon' => 'fas fa-list',
                ],
                'grid' => [
                    'on init' => static function (Event $event) {
                        $query = $event->sender->dataProvider->query;
                        $query->andWhere(['cms_contract_type_id' => CmsContractType::find()->cmsSite()->select('id')]);
                    },
                    'defaultOrder' => ['priority' => SORT_ASC],
                    'visibleColumns' => ['checkbox', 'actions', 'name', 'tag', 'cms_contract_type_id', 'child_kind', 'required_mode', 'is_active', 'priority'],
                    'columns' => [
                        'name' => [
                            'attribute' => 'name',
                            'format' => 'raw',
                            'value' => static fn(CmsContractTypeProperty $model) => Html::a(Html::encode((string)$model->name), '#', ['class' => 'sx-trigger-action'])
                                .'<br>'.Html::tag('small', Html::encode((string)(CmsContractTypeProperty::handlers()[$model->component] ?? ($model->handler ? $model->handler->name : ''))),
                                    ['class' => 'sx-collection-cell__secondary']),
                        ],
                        'tag' => [
                            'label' => 'Метка шаблона',
                            'format' => 'raw',
                            'value' => static fn(CmsContractTypeProperty $model) => Html::tag('code', Html::encode('${'.$model->tag.'}'), ['style' => 'white-space: nowrap;']),
                        ],
                        'cms_contract_type_id' => [
                            'value' => static fn(CmsContractTypeProperty $model) => $model->contractType ? (string)$model->contractType->name : '',
                        ],
                        'child_kind' => [
                            'value' => static fn(CmsContractTypeProperty $model) => $model->documentName,
                        ],
                        'required_mode' => [
                            'value' => static fn(CmsContractTypeProperty $model) => $model->requiredName,
                        ],
                        'is_active' => ['class' => BooleanColumn::class],
                    ],
                ],
            ],
            'create' => ['fields' => [$this, 'updateFields'], 'accessCallback' => $canManage, 'on beforeSave' => $settings],
            'update' => ['fields' => [$this, 'updateFields'], 'accessCallback' => $canManage, 'on beforeSave' => $settings],
            // A field with values is switched off, not deleted (the model refuses the deletion too).
            'delete' => [
                'accessCallback' => static fn($action) => $canManage() && $action->model && !$action->model->hasValues(),
            ],
        ]);
        ArrayHelper::remove($actions, 'delete-multi');

        return $actions;
    }

    public function updateFields($action)
    {
        /** @var CmsContractTypeProperty $model */
        $model = $action->model;
        $model->load(\Yii::$app->request->get());
        if ($model->isNewRecord && !$model->component) {
            $model->component = array_key_first(CmsContractTypeProperty::handlers());
        }
        // A select shows a chosen option only with a value: the «empty» choices have their own.
        if (!\Yii::$app->request->isPost) {
            $model->required_mode = $model->required_mode ?: CmsContractTypeProperty::REQUIRED_NONE;
            $model->child_kind = $model->child_kind ?: CmsContractTypeProperty::DOCUMENT_MAIN;
        }
        $types = ArrayHelper::map(CmsContractType::find()->cmsSite()->orderBy(['sort' => SORT_ASC, 'name' => SORT_ASC])->all(), 'id', 'name');
        $moved = !$model->isNewRecord && $model->hasValues();

        return [
            'main' => [
                'class' => FieldSet::class,
                'name' => 'Поле',
                'fields' => [
                    'name',
                    'code',
                    'component' => [
                        'class' => SelectField::class,
                        'allowNull' => false,
                        'items' => CmsContractTypeProperty::handlers(),
                        'elementOptions' => ['data' => ['form-reload' => 'true']],
                    ],
                    [
                        'class' => HtmlBlock::class,
                        'on beforeRender' => static function (Event $e) use ($model) {
                            /** @var Element $formElement */
                            $formElement = $e->sender;
                            if ($handler = $model->handler) {
                                if ($post = \Yii::$app->request->post()) {
                                    $handler->load($post);
                                }
                                $formElement->content = (string)$handler->renderConfigFormFields($formElement->activeForm);
                            }
                        },
                    ],
                    'required_mode' => ['class' => SelectField::class, 'allowNull' => false, 'items' => CmsContractTypeProperty::requiredModes()],
                    'hint',
                ],
            ],
            'place' => [
                'class' => FieldSet::class,
                'name' => 'Где заполняется',
                'fields' => [
                    // A field that has values stays with its kind and document: the values belong to those contracts.
                    'cms_contract_type_id' => ['class' => SelectField::class, 'allowNull' => false, 'items' => $types, 'elementOptions' => $moved ? ['disabled' => true] : []],
                    'child_kind' => ['class' => SelectField::class, 'allowNull' => false, 'items' => CmsContractTypeProperty::documents(), 'elementOptions' => $moved ? ['disabled' => true] : []],
                    'priority' => ['class' => NumberField::class],
                    'is_active' => ['class' => BoolField::class, 'allowNull' => false],
                ],
            ],
        ];
    }
}
