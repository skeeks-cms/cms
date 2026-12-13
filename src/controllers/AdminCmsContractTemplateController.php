<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\controllers;

use skeeks\cms\backend\actions\BackendModelUpdateAction;
use skeeks\cms\backend\actions\BackendModelViewAction;
use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\backend\grid\BackendEntityLinkColumn;
use skeeks\cms\contract\template\ContractTemplateVersionForm;
use skeeks\cms\contract\template\DocxTemplate;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractTemplateVersion;
use skeeks\cms\models\CmsContractType;
use skeeks\cms\widgets\formInputs\attachments\AttachmentsInputWidget;
use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\TextareaField;
use yii\base\Event;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\helpers\Json;

/**
 * «Шаблоны договоров» (step Д2-2): DOCX templates of the kinds of contracts
 * with their editions. The whole section needs the permission «Шаблоны
 * договоров» (CmsContractTemplate::PERMISSION; an administrator has it by
 * default). The file of an edition is downloaded through the section of the
 * contracts (`admin-cms-contract/template-file`), which every employee who
 * creates contracts may open.
 */
class AdminCmsContractTemplateController extends BackendModelStandartController
{
    public function init()
    {
        $this->name = 'Шаблоны договоров';
        $this->modelShowAttribute = 'name';
        $this->modelClassName = CmsContractTemplate::class;
        $this->permissionName = CmsContractTemplate::PERMISSION;
        $this->generateAccessActions = false;

        parent::init();
    }

    public function beforeAction($action)
    {
        // The code may be installed before its migration: the section says so instead of failing on a missing table.
        if (!CmsContractTemplate::ready()) {
            throw new \yii\web\NotFoundHttpException(CmsContractTemplate::NOT_MIGRATED_ERROR);
        }

        return parent::beforeAction($action);
    }

    public function actions()
    {
        $actions = ArrayHelper::merge(parent::actions(), [
            'index' => [
                // The library is optional: who manages templates sees that the generation is off and what to install.
                'on beforeRender' => static function (Event $event) {
                    if (!DocxTemplate::available()) {
                        $event->content = Html::tag('div',
                            '<i class="fas fa-exclamation-triangle" aria-hidden="true"></i> '.Html::encode(DocxTemplate::NO_LIBRARY_NOTICE),
                            ['class' => 'alert alert-warning', 'role' => 'status', 'data-sx-contract-no-library' => 1]);
                    }
                },
                'emptyState' => [
                    'title' => 'Шаблонов договоров пока нет',
                    'description' => 'Шаблон — документ Word с метками вида ${party.name}: по нему CRM формирует файл договора. Добавьте шаблон и загрузите его редакцию.',
                    'icon' => 'fas fa-file-word',
                    'action' => ['backendAction' => 'create', 'label' => 'Добавить шаблон'],
                ],
                'filters' => false,
                'grid' => [
                    'on init' => static function (Event $event) {
                        $event->sender->dataProvider->query->cmsSite()->with(['contractType', 'currentVersion', 'ourContractor']);
                    },
                    'defaultOrder' => ['name' => SORT_ASC],
                    'visibleColumns' => ['checkbox', 'actions', 'name', 'type', 'version', 'is_active'],
                    'columns' => [
                        'name' => [
                            'class' => BackendEntityLinkColumn::class,
                            'controllerId' => '/cms/admin-cms-contract-template',
                            'attribute' => 'name',
                        ],
                        'type' => [
                            'label' => 'Вид договора',
                            'format' => 'raw',
                            'value' => static function (CmsContractTemplate $model) {
                                $lines = [$model->kindName];
                                if ($model->ourContractor) {
                                    $lines[] = 'только для: '.$model->ourContractor->asShortText;
                                }

                                return Html::encode($model->contractType ? $model->contractType->name : '')
                                    .Html::tag('div', Html::encode(implode(' · ', $lines)), ['class' => 'sx-collection-cell__secondary']);
                            },
                        ],
                        'version' => [
                            'label' => 'Текущая редакция',
                            'format' => 'raw',
                            'value' => static function (CmsContractTemplate $model) {
                                $version = $model->currentVersion;

                                return $version
                                    ? Html::encode('№ '.(int)$version->number.' от '.\Yii::$app->formatter->asDate((int)$version->created_at, 'php:d.m.Y'))
                                    : Html::tag('span', 'Редакция не загружена', ['class' => 'sx-status sx-status--warning']);
                            },
                        ],
                        'is_active' => [
                            'label' => 'Активен',
                            'format' => 'raw',
                            'value' => static fn(CmsContractTemplate $model) => $model->is_active
                                ? Html::tag('span', 'Да', ['class' => 'sx-status sx-status--success'])
                                : Html::tag('span', 'Выключен', ['class' => 'sx-status']),
                        ],
                    ],
                ],
            ],
            'create' => ['fields' => [$this, 'updateFields']],
            'view' => [
                'class' => BackendModelViewAction::class,
                'name' => 'Шаблон',
                'icon' => 'fas fa-file-word',
                'priority' => 1,
                'defaultView' => '@skeeks/cms/views/admin-cms-contract-template/view',
            ],
            'update' => ['fields' => [$this, 'updateFields'], 'priority' => 10],
            // A template contracts were generated from is switched off, not deleted.
            'delete' => [
                'accessCallback' => function ($action) {
                    return $action->model && !$action->model->isUsed();
                },
            ],
        ]);
        ArrayHelper::remove($actions, 'delete-multi');

        // «Загрузить редакцию»: the file is checked before it is stored.
        $actions['version'] = [
            'class' => BackendModelUpdateAction::class,
            'name' => 'Загрузить редакцию',
            'isVisible' => false,
            'size' => BackendModelUpdateAction::SIZE_SMALL,
            'buttons' => ['save'],
            'successMessage' => 'Редакция загружена',
            'fields' => function ($action) {
                return $this->versionFields($action->formModels['version']);
            },
            'on initFormModels' => function (Event $event) {
                $event->sender->formModels = ['version' => new ContractTemplateVersionForm(['template' => $this->model])];
            },
            'on beforeSave' => function (Event $event) {
                $event->sender->isSaveFormModels = false;
                /** @var ContractTemplateVersionForm $form */
                $form = $event->sender->formModels['version'];
                if (!$form->apply()) {
                    throw new \yii\base\UserException(implode(' ', $form->getFirstErrors()) ?: 'Редакция не загружена.');
                }
                $event->sender->successMessage = $form->resultMessage();
            },
        ];

        // «Сделать текущей» (GET pk, version): a confirmation window without fields.
        $actions['current'] = [
            'class' => BackendModelUpdateAction::class,
            'name' => 'Сделать текущей',
            'isVisible' => false,
            'size' => BackendModelUpdateAction::SIZE_SMALL,
            'buttons' => ['save'],
            'successMessage' => 'Текущая редакция изменена',
            'fields' => function ($action) {
                $version = $this->requestedVersion();

                return [[
                    'class' => HtmlBlock::class,
                    'content' => Html::tag('div', Html::tag('p', Html::encode('Редакция '.(int)$version->number.' станет текущей: по ней будут формироваться файлы новых договоров. '
                        .'Договоры, выпущенные по другим редакциям, не изменятся.')), ['class' => 'col-12']),
                ]];
            },
            'on initFormModels' => function (Event $event) {
                $this->requestedVersion();
                $event->sender->formModels = ['current' => new \yii\base\DynamicModel(['confirm' => 1])];
            },
            'on beforeSave' => function (Event $event) {
                $event->sender->isSaveFormModels = false;
                $this->requestedVersion()->makeCurrent();
            },
        ];

        return $actions;
    }

    /** The edition of `version` of the opened template, otherwise 404. */
    protected function requestedVersion(): CmsContractTemplateVersion
    {
        $version = $this->model ? CmsContractTemplateVersion::findOne([
            'id' => (int)\Yii::$app->request->get('version'),
            'cms_contract_template_id' => (int)$this->model->id,
        ]) : null;
        if (!$version) {
            throw new \yii\web\NotFoundHttpException('Редакция не найдена.');
        }

        return $version;
    }

    public function updateFields($action)
    {
        /** @var CmsContractTemplate $model */
        $model = $action->model;
        $types = ArrayHelper::map(CmsContractType::find()->cmsSite()->orderBy(['sort' => SORT_ASC, 'name' => SORT_ASC])->all(), 'id', 'name');
        $ours = ArrayHelper::map(CmsContractor::find()->our()->cmsSite()->orderBy(['name' => SORT_ASC])->all(), 'id', 'asShortText');

        return [
            'name' => ['elementOptions' => ['placeholder' => 'Например: Договор оказания услуг, типовой']],
            'cms_contract_type_id' => ['class' => SelectField::class, 'items' => $types, 'allowNull' => false],
            'child_kind' => ['class' => SelectField::class, 'items' => CmsContract::childKinds(), 'elementOptions' => ['prompt' => 'Основной договор']],
            'our_contractor_id' => ['class' => SelectField::class, 'items' => $ours],
            'is_active' => ['class' => BoolField::class, 'allowNull' => false],
            [
                'class' => HtmlBlock::class,
                'content' => Html::tag('div', Html::tag('p', Html::encode($model && !$model->isNewRecord
                    ? 'Файл шаблона загружается редакциями в карточке шаблона.'
                    : 'После сохранения откройте карточку шаблона и загрузите редакцию — документ Word с метками.'),
                    ['class' => 'sx-collection-cell__secondary']), ['class' => 'col-12']),
            ],
        ];
    }

    protected function versionFields(ContractTemplateVersionForm $form): array
    {
        $fieldId = 'sx-contract-template-file';
        $errorKey = Json::encode(Html::getInputId($form, 'files'));
        // The files field is not an ActiveField: the error of a refused save is put under it.
        $this->view->registerJs(<<<JS
$(document).off('ajaxComplete.sxContractTemplateFile').on('ajaxComplete.sxContractTemplateFile', function (e, xhr) {
    var validation = ((xhr.responseJSON || {}).data || {}).validation;
    if (!validation || $.isArray(validation)) {
        validation = {};
    }
    var errors = [].concat(validation[{$errorKey}] || []);
    $('.sx-contract-template-file-error').text(errors.join(' ')).prop('hidden', !errors.length);
});
JS
        );

        return [
            'files' => [
                'class' => HtmlBlock::class,
                'content' => Html::tag('div',
                    Html::tag('label', Html::encode($form->getAttributeLabel('files')), ['class' => 'control-label'])
                    .Html::tag('div',
                        AttachmentsInputWidget::widget(['id' => $fieldId, 'name' => Html::getInputName($form, 'files')])
                        .AttachmentsInputWidget::button(['for' => $fieldId]),
                        ['style' => 'display: flex; flex-wrap: wrap; align-items: center; gap: 8px;'])
                    .Html::tag('div', '', ['class' => 'sx-contract-template-file-error', 'role' => 'alert', 'hidden' => true,
                        'style' => 'margin-top: 4px; font-size: 13px; color: var(--sx-color-danger-on-surface, var(--sx-color-danger));'])
                    .Html::tag('div', 'Документ Word (*.docx) с метками вида ${party.name}. При загрузке CRM покажет, какие метки распознаны. '
                        .'Загруженная редакция не правится: исправление — новая редакция.', ['class' => 'hint-block']),
                    ['class' => 'col-12 form-group']),
            ],
            'version.comment' => ['class' => TextareaField::class],
            'version.is_current' => ['class' => BoolField::class, 'formElement' => BoolField::ELEMENT_CHECKBOX, 'allowNull' => false],
        ];
    }
}
