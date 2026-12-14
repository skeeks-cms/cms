<?php
/**
 * The card of a contract template: what it is for, its editions (upload,
 * download, the current one, the marks found in each file) and the memo of
 * the marks for who prepares the document.
 *
 * @var yii\web\View $this
 * @var \skeeks\cms\models\CmsContractTemplate $model
 */

use skeeks\cms\backend\helpers\BackendUrlHelper;
use skeeks\cms\backend\widgets\BackendSurfaceWidget;
use skeeks\cms\contract\template\ContractDataProviders;
use skeeks\cms\contract\template\ContractTags;
use skeeks\cms\contract\template\DocxTemplate;
use skeeks\cms\controllers\AdminCmsContractController;
use skeeks\cms\models\CmsContractTypeProperty;
use yii\helpers\Html;
use yii\helpers\Json;

$window = static function (array $route): array {
    $url = (string)BackendUrlHelper::createByParams($route)->enableEmptyLayout()->enableNoActions()->enableNoModelActions()->url;

    return [$url, 'new sx.classes.backend.widgets.Action('.Json::encode(['isOpenNewWindow' => true, 'url' => $url, 'size' => 'small']).').go(); return false;'];
};
$button = static function (string $label, array $route, string $variant = 'secondary', string $icon = '') use ($window): string {
    [$url, $onclick] = $window($route);

    return Html::a(($icon !== '' ? '<i class="'.$icon.'" aria-hidden="true"></i> ' : '').Html::encode($label), $url, [
        'class' => 'sx-button sx-button--'.$variant.' sx-button--sm',
        'onclick' => $onclick,
        'data-pjax' => 0,
    ]);
};
$muted = static fn(string $text) => Html::tag('span', Html::encode($text), ['class' => 'sx-contract-muted']);
$tag = static fn(string $name, bool $unknown = false) => Html::tag('code', Html::encode('${'.$name.'}'),
    ['class' => 'sx-contract-tag'.($unknown ? ' sx-contract-tag--unknown' : ''), 'title' => $unknown ? 'Эту метку нечем заполнить: она останется в тексте как есть' : null]);

$provider = ContractDataProviders::ofType($model->contractType);
// Д2-3а: the additional fields of the kind for the document of this template — their marks are known too.
$typeProperties = CmsContractTypeProperty::forTemplate($model);
$known = array_flip(ContractTags::names($provider, $typeProperties));
$versions = $model->versions;
$pk = (int)$model->id;

$this->registerCss(<<<CSS
.sx-contract-section { padding: var(--sx-surface-padding); border-bottom: 1px solid var(--sx-color-border); }
.sx-contract-section:last-child { border-bottom: 0; }
.sx-contract-section__title { margin: 0 0 12px; font-size: 16px; font-weight: 600; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }
.sx-contract-section__title > span:first-child { margin-right: auto; }
.sx-contract-muted { color: var(--sx-color-text-muted); font-size: 13px; }
.sx-contract-warning { margin-top: 12px; padding: 10px 14px; border-radius: var(--sx-radius-md, 8px); background: var(--sx-color-warning-soft); color: var(--sx-color-warning-on-soft); }
.sx-contract-tag { display: inline-block; margin: 0 4px 4px 0; padding: 1px 6px; border-radius: 4px; background: var(--sx-color-surface-muted); color: var(--sx-color-text); font-size: 12px; white-space: nowrap; }
.sx-contract-tag--unknown { background: var(--sx-color-warning-soft); color: var(--sx-color-warning-on-soft); }
.sx-contract-template-facts { display: flex; flex-wrap: wrap; gap: 6px 24px; margin: 0; }
.sx-contract-template-facts dt { color: var(--sx-color-text-subtle); font-size: 12px; font-weight: 400; }
.sx-contract-template-facts dd { margin: 0; font-weight: 600; }
.sx-contract-memo { display: grid; gap: 4px 16px; grid-template-columns: minmax(180px, max-content) 1fr; margin: 0 0 14px; }
.sx-contract-memo dt { font-weight: 400; }
.sx-contract-memo dd { margin: 0; color: var(--sx-color-text-muted); font-size: 13px; }
@media (max-width: 700px) { .sx-contract-memo { grid-template-columns: 1fr; } }
CSS
);
?>

<?php BackendSurfaceWidget::begin(['raised' => true, 'clip' => true, 'bodyFlush' => true, 'options' => ['class' => 'sx-contract-card', 'data-sx-contract-template' => $pk]]); ?>
    <section class="sx-contract-section">
        <dl class="sx-contract-template-facts">
            <div><dt>Вид договора</dt><dd><?= Html::encode($model->contractType ? $model->contractType->name : ''); ?></dd></div>
            <div><dt>Документ</dt><dd><?= Html::encode($model->kindName); ?></dd></div>
            <div><dt>Наши реквизиты</dt><dd><?= Html::encode($model->ourContractor ? $model->ourContractor->asShortText : 'Любые'); ?></dd></div>
            <div><dt>Состояние</dt><dd><?= $model->is_active
                    ? Html::tag('span', 'Активен', ['class' => 'sx-status sx-status--success'])
                    : Html::tag('span', 'Выключен', ['class' => 'sx-status']); ?></dd></div>
        </dl>
        <?php if (!DocxTemplate::available()) : ?>
            <div class="sx-contract-warning" role="status" data-sx-contract-no-library>
                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                <?= Html::encode(DocxTemplate::NO_LIBRARY_NOTICE); ?>
            </div>
        <?php endif; ?>
    </section>

    <section class="sx-contract-section" data-sx-contract-template-versions>
        <h3 class="sx-contract-section__title">
            <span>Редакции</span>
            <?= $button('Загрузить редакцию', ['/cms/admin-cms-contract-template/version', 'pk' => $pk], 'primary', 'fas fa-upload'); ?>
        </h3>
        <?php if ($versions) : ?>
            <div class="sx-data-table-wrapper">
                <table class="table sx-data-table">
                    <thead>
                    <tr><th>Редакция</th><th>Загружена</th><th>Что изменилось</th><th>Метки в файле</th><th></th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($versions as $version) : ?>
                        <?php $tags = $version->tagList; ?>
                        <tr data-sx-contract-template-version="<?= (int)$version->id; ?>">
                            <td>
                                № <?= (int)$version->number; ?>
                                <?= $version->is_current ? ' '.Html::tag('span', 'текущая', ['class' => 'sx-status sx-status--success']) : ''; ?>
                            </td>
                            <td>
                                <?= Html::encode(Yii::$app->formatter->asDatetime((int)$version->created_at, 'php:d.m.Y H:i')); ?>
                                <?php $author = $version->created_by ? \skeeks\cms\models\CmsUser::findOne((int)$version->created_by) : null; ?>
                                <?= $author ? '<div>'.$muted((string)$author->shortDisplayName).'</div>' : ''; ?>
                            </td>
                            <td><?= trim((string)$version->comment) !== '' ? nl2br(Html::encode((string)$version->comment)) : $muted('—'); ?></td>
                            <td>
                                <?php if ($tags) : ?>
                                    <?php foreach ($tags as $name) : ?><?= $tag($name, !isset($known[$name])); ?><?php endforeach; ?>
                                <?php else : ?>
                                    <?= $muted('Меток нет: файл будет выдан как есть'); ?>
                                <?php endif; ?>
                            </td>
                            <td style="white-space: nowrap;">
                                <?= Html::a('<i class="fas fa-download" aria-hidden="true"></i> Скачать', AdminCmsContractController::templateFileUrl($version),
                                    ['class' => 'sx-button sx-button--secondary sx-button--sm', 'data-pjax' => 0, 'target' => '_blank']); ?>
                                <?= !$version->is_current ? $button('Сделать текущей', ['/cms/admin-cms-contract-template/current', 'pk' => $pk, 'version' => (int)$version->id]) : ''; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else : ?>
            <?= $muted('Редакций нет. Подготовьте документ Word с метками из памятки ниже и загрузите его кнопкой «Загрузить редакцию».'); ?>
        <?php endif; ?>
    </section>

    <section class="sx-contract-section" data-sx-contract-template-memo>
        <h3 class="sx-contract-section__title"><span>Памятка: метки шаблона</span></h3>
        <p class="sx-contract-muted">
            Метка пишется в тексте документа как <?= $tag('party.name'); ?> — целиком, одним шрифтом, без пробелов внутри. При формировании файла CRM заменит её значением
            из договора; пустое значение — пустое место. Склонений CRM не делает: родительный падеж ФИО и должности подписанта берётся из реквизитов, как его вписал менеджер.
        </p>
        <?php foreach (ContractTags::catalog($provider, $typeProperties) as $group => $tags) : ?>
            <h4 style="font-size: 14px; font-weight: 600; margin: 12px 0 8px;"><?= Html::encode($group); ?></h4>
            <dl class="sx-contract-memo">
                <?php foreach ($tags as $name => $description) : ?>
                    <dt><?= $tag((string)$name); ?></dt>
                    <dd><?= Html::encode((string)$description); ?></dd>
                <?php endforeach; ?>
            </dl>
        <?php endforeach; ?>
    </section>
<?php BackendSurfaceWidget::end(); ?>
