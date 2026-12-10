<?php
/**
 * @var yii\web\View $this
 * @var \skeeks\cms\models\CmsContract $model
 */

use skeeks\cms\backend\helpers\BackendIcon;
use skeeks\cms\backend\widgets\BackendModelHeader;
use skeeks\cms\contract\ContractService;
use skeeks\cms\models\CmsContract;
use yii\helpers\Html;

$metaItems = [];
$metaItems[] = Html::tag('span',
    BackendIcon::render('key', ['size' => 13]).' '.Html::encode($model->id),
    ['title' => Yii::t('skeeks/backend', 'Record ID'), 'data-toggle' => 'tooltip']
);
if ($model->contractType && !$model->parent_id) {
    $metaItems[] = Html::tag('span',
        BackendIcon::render('file', ['size' => 13]).' '.Html::encode($model->contractType->name),
        ['title' => 'Вид договора', 'data-toggle' => 'tooltip']
    );
}
if ($model->worker) {
    $metaItems[] = Html::tag('span',
        BackendIcon::render('user', ['size' => 13]).' '.Html::encode($model->worker->shortDisplayName),
        ['title' => 'Ответственный', 'data-toggle' => 'tooltip']
    );
}

$state = $model->state;
$tone = CmsContract::stateTone($state);
$status = Html::tag('span', Html::encode(CmsContract::stateName($state)), ['class' => trim('sx-status '.($tone ? 'sx-status--'.$tone : ''))]);

echo BackendModelHeader::widget([
    'model'              => $model,
    'title'              => $model->asText,
    'renderDefaultMeta'  => false,
    'metaItems'          => $metaItems,
    'status'             => $status,
    'renderDeleteAction' => ContractService::instance()->can(ContractService::ACTION_DELETE, $model),
    'showBackLink'       => false,
]);
