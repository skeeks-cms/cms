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
use skeeks\cms\models\CmsContractType;
use skeeks\cms\rbac\CmsManager;
use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\NumberField;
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
        return [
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
        ];
    }
}
