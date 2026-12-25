<?php
/**
 * «Настройки → Защита входа».
 *
 * @var $this yii\web\View
 * @var $component skeeks\cms\auth\AuthCodeSettings
 * @var $guard skeeks\cms\auth\AuthCodeGuard
 */

use skeeks\cms\auth\AuthCodeGuard;
use skeeks\cms\backend\widgets\BackendSurfaceWidget;
use yii\helpers\Html;

$labels = AuthCodeGuard::reasonLabels();
$days = $guard->daily();
?>
<?php BackendSurfaceWidget::begin([
    'title' => 'Коды входа за 30 дней',
    'hint' => 'SMS, звонки и письма с кодом, которые сайт отправил или остановил.',
    'titleTag' => 'h2',
    'raised' => true,
    'responsive' => true,
]); ?>
    <?php if (!$guard->isReady()) : ?>
        <p class="sx-text--warning">Лимиты начнут работать после обновления базы данных сайта.</p>
    <?php elseif (!$days) : ?>
        <p class="sx-text--muted">Кодов пока не запрашивали.</p>
    <?php else : ?>
        <div style="overflow-x: auto; max-height: 24rem;">
            <table class="table">
                <thead>
                <tr>
                    <th>День</th>
                    <th>Отправлено</th>
                    <th>Ошибки отправки</th>
                    <th>Остановлено</th>
                    <th>Почему остановлено</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($days as $day => $row) : ?>
                    <?php
                    arsort($row['reasons']);
                    $reasons = [];
                    foreach ($row['reasons'] as $reason => $count) {
                        $reasons[] = Html::encode($labels[$reason] ?? $reason).' — '.\Yii::$app->formatter->asInteger($count);
                    }
                    ?>
                    <tr>
                        <td><?= \Yii::$app->formatter->asDate($day, 'long') ?></td>
                        <td><?= \Yii::$app->formatter->asInteger($row['sent']) ?></td>
                        <td><?= \Yii::$app->formatter->asInteger($row['error']) ?></td>
                        <td><?= \Yii::$app->formatter->asInteger($row['blocked']) ?></td>
                        <td><?= implode('<br>', $reasons) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
<?php BackendSurfaceWidget::end(); ?>

<?php BackendSurfaceWidget::begin([
    'title' => 'Лимиты',
    'hint' => 'Действуют для входа и регистрации по коду на этом сайте.',
    'titleTag' => 'h2',
    'raised' => true,
    'responsive' => true,
]); ?>
    <?php $form = $component->beginConfigForm(); ?>
    <?= $component->renderConfigFormFields($form) ?>
    <?= $form->buttonsStandart($component) ?>
    <?php $form::end(); ?>
<?php BackendSurfaceWidget::end(); ?>
