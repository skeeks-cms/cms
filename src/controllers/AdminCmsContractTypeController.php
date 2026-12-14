<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\controllers;

use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\backend\grid\BackendEntityLinkColumn;
use skeeks\cms\models\CmsContract;
use skeeks\cms\contract\template\ContractDataProviders;
use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractType;
use skeeks\cms\rbac\CmsManager;
use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\NumberField;
use skeeks\yii2\form\fields\SelectField;
use yii\base\Event;
use yii\db\Expression;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;

/**
 * «Виды договоров»: the site list of contract kinds with the defaults a new
 * contract of the kind starts with. Administrators only.
 */
class AdminCmsContractTypeController extends BackendModelStandartController
{
    public function init()
    {
        $this->name = 'Виды договоров';
        $this->modelShowAttribute = 'name';
        $this->modelClassName = CmsContractType::class;
        $this->permissionName = CmsManager::PERMISSION_ROLE_ADMIN_ACCESS;
        $this->generateAccessActions = false;

        parent::init();
    }

    public function actions()
    {
        $actions = ArrayHelper::merge(parent::actions(), [
            'index' => [
                'emptyState' => [
                    'title' => 'Видов договоров пока нет',
                    'description' => 'Вид задаёт срок, автопродление и напоминания, с которых начинается новый договор: «Договор оказания услуг», «Договор поставки».',
                    'icon' => 'fas fa-file-signature',
                    'action' => ['backendAction' => 'create', 'label' => 'Добавить вид'],
                ],
                'filters' => false,
                'grid' => [
                    'on init' => static function (Event $event) {
                        $query = $event->sender->dataProvider->query;
                        $query->cmsSite();
                        $query->addSelect([
                            CmsContractType::tableName().'.*',
                            'countContracts' => CmsContract::find()
                                ->select([new Expression('count(1)')])
                                ->andWhere(['cms_contract_type_id' => new Expression(CmsContractType::tableName().'.id'), 'parent_id' => null]),
                        ]);
                    },
                    'defaultOrder' => ['sort' => SORT_ASC],
                    'visibleColumns' => ['checkbox', 'actions', 'name', 'is_active', 'term', 'sort', 'countContracts'],
                    'columns' => [
                        'name' => [
                            'class' => BackendEntityLinkColumn::class,
                            'controllerId' => '/cms/admin-cms-contract-type',
                            'attribute' => 'name',
                        ],
                        'is_active' => [
                            'label' => 'Активен',
                            'format' => 'raw',
                            'value' => static fn(CmsContractType $model) => $model->is_active
                                ? Html::tag('span', 'Да', ['class' => 'sx-status sx-status--success'])
                                : Html::tag('span', 'Выключен', ['class' => 'sx-status']),
                        ],
                        'term' => [
                            'label' => 'Срок и продление',
                            'format' => 'raw',
                            'value' => static function (CmsContractType $model) {
                                $lines = [$model->term_months ? 'Срок: '.(int)$model->term_months.' мес.' : 'Бессрочный'];
                                if ($model->is_auto_prolong) {
                                    $lines[] = 'Автопродление'.($model->prolong_months ? ' на '.(int)$model->prolong_months.' мес.' : '');
                                }
                                if ($model->notice_days !== null) {
                                    $lines[] = 'Отказ — за '.(int)$model->notice_days.' дн.';
                                }

                                return Html::tag('span', Html::encode(implode(' · ', $lines)), ['class' => 'sx-collection-cell__secondary']);
                            },
                        ],
                        'sort' => [
                            'value' => static fn(CmsContractType $model) => \Yii::$app->formatter->asInteger($model->sort),
                        ],
                        'countContracts' => [
                            'label' => 'Договоров',
                            'format' => 'raw',
                            'value' => static fn(CmsContractType $model) => Html::tag('span',
                                Html::tag('strong', \Yii::$app->formatter->asInteger((int)$model->raw_row['countContracts'])),
                                ['class' => 'sx-collection-cell--metric']
                            ),
                        ],
                    ],
                ],
            ],
            'create' => ['fields' => [$this, 'updateFields']],
            'update' => ['fields' => [$this, 'updateFields']],
            // Д2-3а: the additional fields of the kind — the standard list of related properties as a tab.
            'properties' => [
                'class' => \skeeks\cms\backend\actions\BackendGridModelRelatedAction::class,
                'accessCallback' => static fn() => \skeeks\cms\models\CmsContractTypeProperty::ready(),
                'name' => 'Дополнительные поля',
                'icon' => 'fa fa-list',
                'controllerRoute' => '/cms/admin-cms-contract-type-property',
                'relation' => ['cms_contract_type_id' => 'id'],
                'priority' => 150,
                'on gridInit' => static function ($e) {
                    $index = $e->sender->relatedIndexAction;
                    $index->backendShowings = false;
                    $visible = $index->grid['visibleColumns'];
                    ArrayHelper::removeValue($visible, 'cms_contract_type_id');
                    $index->grid['visibleColumns'] = $visible;
                },
            ],
            // A kind with contracts is switched off, not deleted.
            'delete' => [
                'accessCallback' => function ($action) {
                    return $action->model && !$action->model->getContracts()->exists();
                },
            ],
        ]);
        ArrayHelper::remove($actions, 'delete-multi');

        return $actions;
    }

    public function updateFields($action)
    {
        /** @var CmsContractType $model */
        $model = $action->model;
        $templates = [];
        // The default template of the kind (Д2-2): chosen by who manages templates, among the templates of the
        // main contract of this kind.
        if (CmsContractTemplate::ready() && CmsContractTemplate::canManage() && $model && !$model->isNewRecord) {
            $options = ArrayHelper::map(CmsContractTemplate::find()
                ->andWhere(['cms_contract_type_id' => (int)$model->id])->andWhere(['or', ['child_kind' => null], ['child_kind' => '']])
                ->andWhere($model->default_template_id ? ['or', ['is_active' => 1], ['id' => (int)$model->default_template_id]] : ['is_active' => 1])
                ->orderBy(['name' => SORT_ASC])->all(), 'id', 'name');
            $templates['default_template_id'] = $options
                ? ['class' => SelectField::class, 'items' => $options]
                : ['class' => HtmlBlock::class, 'content' => Html::tag('div', Html::tag('p',
                    'Шаблонов этого вида пока нет: добавьте шаблон в разделе «Шаблоны договоров».', ['class' => 'sx-collection-cell__secondary']), ['class' => 'col-12'])];
        }
        $providers = CmsContractTemplate::ready() ? ContractDataProviders::options() : [];
        if ($providers) {
            $templates['data_provider'] = ['class' => SelectField::class, 'items' => $providers];
        }

        // The numbering of the kind (Д2-3): the format, the prefix and the reset, with a sample of the next numbers.
        $numbering = null;
        if (\skeeks\cms\contract\ContractNumbering::ready() && CmsContractTemplate::canManage() && $model) {
            // The select shows the default («каждый год с начала») for a kind that has not chosen yet.
            if (!$model->number_reset && !\Yii::$app->request->isPost) {
                $model->number_reset = \skeeks\cms\contract\ContractNumbering::RESET_YEAR;
            }
            $memo = '';
            foreach (\skeeks\cms\contract\ContractNumbering::placeholders() as $placeholder => $what) {
                $memo .= Html::tag('li', Html::tag('code', Html::encode($placeholder)).' — '.Html::encode($what));
            }
            $sample = \skeeks\cms\contract\ContractNumbering::formatError($model->number_format) === null
                ? Html::tag('strong', Html::encode($model->numberSample(1).', '.$model->numberSample(2).', '.$model->numberSample(3)), ['data-sx-contract-number-sample' => 1])
                : Html::tag('span', 'формат записан с ошибкой', ['class' => 'sx-text--danger']);
            $numbering = [
                'class' => FieldSet::class,
                'name' => 'Нумерация',
                'fields' => [
                    ['class' => HtmlBlock::class, 'content' => Html::tag('div',
                        Html::tag('p', 'Номер получает договор, созданный по шаблону этого вида; у договора без шаблона форма подсказывает следующий номер. '
                            .'Счётчик свой у каждых наших реквизитов. Сейчас номера выглядят так: '.$sample.'. Пример обновится после сохранения.',
                            ['class' => 'sx-collection-cell__secondary']), ['class' => 'col-12'])],
                    'number_prefix' => ['elementOptions' => ['placeholder' => 'ДГ']],
                    'number_format' => ['elementOptions' => ['placeholder' => \skeeks\cms\contract\ContractNumbering::FORMAT_DEFAULT]],
                    'number_reset' => ['class' => SelectField::class, 'allowNull' => false, 'items' => \skeeks\cms\contract\ContractNumbering::resets()],
                    ['class' => HtmlBlock::class, 'content' => Html::tag('div',
                        Html::tag('p', 'Что можно писать в формате (пустой формат — '.Html::tag('code', \skeeks\cms\contract\ContractNumbering::FORMAT_DEFAULT).'):',
                            ['class' => 'sx-collection-cell__secondary']).Html::tag('ul', $memo, ['class' => 'sx-collection-cell__secondary']),
                        ['class' => 'col-12'])],
                ],
            ];
        }

        return array_filter([
            'name',
            'is_active' => ['class' => BoolField::class, 'allowNull' => false],
            'sort' => ['class' => NumberField::class],
            'defaults' => [
                'class' => FieldSet::class,
                'name' => 'Что подставляется в новый договор',
                'fields' => [
                    'term_months' => ['class' => NumberField::class],
                    'is_auto_prolong' => ['class' => BoolField::class, 'allowNull' => false],
                    'prolong_months' => ['class' => NumberField::class],
                    'notice_days' => ['class' => NumberField::class],
                    'remind_days' => ['class' => NumberField::class],
                ],
            ],
            'numbering' => $numbering,
            'templates' => $templates ? [
                'class' => FieldSet::class,
                'name' => 'Файл договора по шаблону',
                'fields' => $templates,
            ] : null,
        ]);
    }
}
