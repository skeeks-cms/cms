<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 31.05.2015
 */

namespace skeeks\cms\controllers;

use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\backend\grid\BackendEntityLinkColumn;
use skeeks\cms\models\CmsSitePhone;
use skeeks\cms\rbac\CmsManager;
use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\NumberField;
use yii\base\Event;
use yii\bootstrap\Alert;
use yii\data\ActiveDataProvider;
use yii\db\ActiveQuery;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;

/**
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class AdminCmsSitePhoneController extends BackendModelStandartController
{
    public function init()
    {
        $this->name = \Yii::t('skeeks/cms', "Телефоны сайта");
        $this->modelShowAttribute = "value";
        $this->modelClassName = CmsSitePhone::class;

        $this->generateAccessActions = false;
        $this->permissionName = CmsManager::PERMISSION_ROLE_ADMIN_ACCESS;

        parent::init();
    }

    /**
     * @inheritdoc
     */
    public function actions()
    {
        $actions = ArrayHelper::merge(parent::actions(), [

            'index'  => [
                'on beforeRender' => function (Event $e) {
                    $e->content = Alert::widget([
                        'closeButton' => false,
                        'options'     => [
                            'class' => 'alert-default',
                        ],

                        'body' => <<<HTML
<p>Добавьте телефоны на ваш сайт. Они будут отображаться в специально отведенных местах шаблона. Где именно, будет зависеть от шаблона.</p>
<p>Так же телефоны могут использоваться в микроразметке и прочих модулях и компонентах.</p>
HTML
                        ,
                    ]);
                },

                "backendShowings" => false,
                "filters"         => false,
                'grid'            => [

                    'on init' => function (Event $e) {
                        /**
                         * @var $dataProvider ActiveDataProvider
                         * @var $query ActiveQuery
                         */
                        $query = $e->sender->dataProvider->query;

                        $query->andWhere(['cms_site_id' => \Yii::$app->skeeks->site->id]);
                    },


                    'defaultOrder' => [
                        'priority' => SORT_ASC,
                    ],

                    'visibleColumns' => [
                        'checkbox',
                        'actions',
                        'custom',
                        'priority',
                    ],
                    'columns'        => [
                        'custom' => [
                            'class'        => BackendEntityLinkColumn::class,
                            'controllerId' => '/cms/admin-cms-site-phone',
                            'attribute'    => 'value',
                            'content'      => function (CmsSitePhone $model) {
                                $content = Html::tag('span', Html::encode($model->value), [
                                    'class' => 'sx-collection-cell__primary',
                                ]);

                                if ($model->name) {
                                    $content .= Html::tag('span', '('.Html::encode($model->name).')', [
                                        'class' => 'sx-collection-cell__secondary',
                                    ]);
                                }

                                if ($model->isHiddenOnSite) {
                                    $content .= Html::tag('span', 'Не показывается на сайте', [
                                        'class' => 'sx-collection-cell__secondary',
                                    ]);
                                }

                                return $content;
                            },
                            'linkOptions' => ['class' => 'sx-collection-cell sx-collection-cell--stack'],
                        ],
                    ],
                ],
            ],
            "create" => [
                'fields' => [$this, 'updateFields'],
            ],
            "update" => [
                'fields' => [$this, 'updateFields'],
            ],
        ]);

        return $actions;
    }

    public function updateFields($action)
    {
        $model = $action->model;
        $model->load(\Yii::$app->request->get());

        $result = [
            'value'    => [
                'elementOptions'  => [
                    'placeholder' => '+7 903 722-28-73',
                ],
                'on beforeRender' => function (Event $e) {
                    /**
                     * @var $field Field
                     */
                    $field = $e->sender;
                    \skeeks\cms\admin\assets\JqueryMaskInputAsset::register(\Yii::$app->view);
                    $id = \yii\helpers\Html::getInputId($field->model, $field->attribute);
                    \Yii::$app->view->registerJs(<<<JS
                        $("#{$id}").mask("+7 999 999-99-99",{autoclear: false});
JS
                    );
                },
            ],
            'name',
            'is_active' => [
                'class'       => BoolField::class,
                'allowNull'   => false,
                'formElement' => BoolField::ELEMENT_CHECKBOX,
            ],
            'priority' => [
                'class' => NumberField::class,
            ],
        ];

        return $result;
    }

}
