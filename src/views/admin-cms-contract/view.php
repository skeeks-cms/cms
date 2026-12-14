<?php
/**
 * The card of a contract: tiles (state, signatures, sending, term), the steps
 * of a draft, actions, the sides, files by roles, child documents, the history of sendings, the feed.
 *
 * @var yii\web\View $this
 * @var \skeeks\cms\models\CmsContract $model
 */

use skeeks\cms\backend\helpers\BackendIcon;
use skeeks\cms\backend\helpers\BackendUrlHelper;
use skeeks\cms\backend\widgets\BackendEntityLink;
use skeeks\cms\backend\widgets\BackendSurfaceWidget;
use skeeks\cms\contract\ContractService;
use skeeks\cms\contract\template\ContractGenerator;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\widgets\admin\CmsLogListWidget;
use yii\helpers\Html;
use yii\helpers\Json;
use yii\helpers\Url;

$service = ContractService::instance();
$date = static fn($time) => CmsContract::formatDay($time ? (int)$time : null);
$muted = static fn(string $text) => Html::tag('span', Html::encode($text), ['class' => 'sx-contract-muted']);
$window = static function (array $route, ?string $size = null): array {
    $url = (string)BackendUrlHelper::createByParams($route)->enableEmptyLayout()->enableNoActions()->enableNoModelActions()->url;

    return [$url, 'new sx.classes.backend.widgets.Action('.Json::encode(array_filter(['isOpenNewWindow' => true, 'url' => $url, 'size' => $size])).').go(); return false;'];
};
$button = static function (string $label, array $route, string $variant = 'secondary', ?string $size = 'small', string $icon = '') use ($window): string {
    [$url, $onclick] = $window($route, $size);

    return Html::a(($icon !== '' ? '<i class="'.$icon.'" aria-hidden="true"></i> ' : '').Html::encode($label), $url, [
        'class' => 'sx-button sx-button--'.$variant.' sx-button--sm',
        'onclick' => $onclick,
        'data-pjax' => 0,
    ]);
};

$state = $model->state;
$stateTone = CmsContract::stateTone($state);
$isChild = (bool)$model->parent_id;
// Related contracts (the parent, child documents, replacements) are named only when the employee sees them.
$parent = $isChild ? $model->visibleParent() : null;
$word = $isChild ? 'Документ' : 'Договор';

// Tiles.
$signLines = [
    ($model->signed_our_at ? 'Нами: '.$date($model->signed_our_at) : 'Нами: нет'),
    ($model->signed_party_at ? 'Контрагентом: '.$date($model->signed_party_at) : 'Контрагентом: нет'),
];
$sentLine = $model->sent_at
    ? $date($model->sent_at).', '.(CmsContractSend::methodShortNames()[$model->send_method] ?? $model->send_method)
    : 'Не отправлен';
$lastDay = $model->lastDay;
// The last day because another contract replaced this one (ContractService::applyReplacement()).
$replacedDay = $model->replacedLastDay;
$staleMark = Html::tag('span', 'до смены сторон', ['class' => 'sx-status sx-status--warning',
    'title' => 'Сделано до того, как у договора изменили стороны: подпись не подтверждает. Нужен новый экземпляр или новый документ в ЭДО', 'data-toggle' => 'tooltip']);
if ($isChild) {
    $termLine = $model->contract_date ? 'от '.date('d.m.Y', strtotime($model->contract_date)) : 'Дата не указана';
    $termHint = '';
} else {
    $termLine = ($model->start_at ? 'с '.$date($model->start_at) : 'Начало не указано').($lastDay ? ' по '.$date($lastDay) : ', бессрочно');
    $termHint = '';
    if ($model->status === CmsContract::STATUS_REFUSAL && $model->refusal_at) {
        $termHint = 'Отказ заявлен '.$date($model->refusal_at).' ('.($model->refusal_side === CmsContract::SIDE_OUR ? 'нами' : 'контрагентом').')';
    } elseif ($model->status === CmsContract::STATUS_TERMINATED && $model->terminated_at) {
        $termHint = 'Расторгнут '.$date($model->terminated_at);
    } elseif ($replacedDay !== null && $replacedDay === $lastDay) {
        // The replacer itself is named below, in «Замена договора», and only to who sees it.
        $termHint = ($state === CmsContract::STATE_REPLACED ? 'Заменён' : 'Заменяется').' другим договором с '.$date(CmsContract::dayEnd($replacedDay));
    } elseif ($model->is_auto_prolong && $model->end_at) {
        $termHint = 'Автопродление'.($model->prolong_months ? ' на '.(int)$model->prolong_months.' мес.' : '')
            .($model->notice_days !== null ? ', отказ — за '.(int)$model->notice_days.' дн.' : '');
    }
}

// The actions of the record, by ContractService::can().
$actions = [];
$pk = (int)$model->id;
foreach ([
    // A mark, not a sending: the CRM sends nothing here, so no «paper plane».
    // Without the file of the contract the first thing to do is to attach it (Д1-15): the mark is not the main button.
    ContractService::ACTION_SENT => ['Отметить отправку', 'fas fa-clipboard-check', $model->sent_at || !$model->hasContractFile() ? 'secondary' : 'primary'],
    ContractService::ACTION_SIGN_OUR => ['Подписан нами', 'fas fa-signature', 'secondary'],
    ContractService::ACTION_SIGN_PARTY => ['Подписан контрагентом', 'fas fa-signature', 'secondary'],
    ContractService::ACTION_REFUSE => ['Заявлен отказ', 'fas fa-hourglass-half', 'secondary'],
    ContractService::ACTION_TERMINATE => ['Расторгнуть', 'fas fa-ban', 'secondary'],
    ContractService::ACTION_REOPEN => ['Вернуть в работу', 'fas fa-undo', 'secondary'],
    ContractService::ACTION_UNREPLACE => ['Отменить замену', 'fas fa-history', 'secondary'],
] as $id => [$label, $icon, $variant]) {
    if ($service->can($id, $model)) {
        $actions[] = $button($label, ['/cms/admin-cms-contract/'.$id, 'pk' => $pk], $variant, 'small', $icon);
    }
}

// «Присвоить номер» (Д2-3): a draft without a number gets the next one of its counter in one click — the standard
// ajax request of an action, the card is read again after it.
if ($service->can(ContractService::ACTION_ASSIGN_NUMBER, $model)) {
    $assignUrl = Url::to(['/cms/admin-cms-contract/'.ContractService::ACTION_ASSIGN_NUMBER, 'pk' => $pk]);
    $nextNumber = $model->nextNumber();
    array_unshift($actions, Html::a('<i class="fas fa-hashtag" aria-hidden="true"></i> Присвоить номер'.($nextNumber !== null ? ' '.Html::encode($nextNumber) : ''), $assignUrl, [
        'class' => 'sx-button sx-button--secondary sx-button--sm',
        'data-sx-contract-assign-number' => 1,
        'data-pjax' => 0,
        'onclick' => 'new sx.classes.backend.widgets.Action('.Json::encode(['url' => $assignUrl, 'request' => 'ajax', 'method' => 'post']).').go(); return false;',
    ]));
}

// The file from a template (Д2-2): offered while the contract is a draft without marks and its kind has a template.
$generator = ContractGenerator::instance();
$templatesReady = \skeeks\cms\models\CmsContractTemplate::ready();
// Without the library (it is optional) neither the button nor the step is shown.
$canGenerate = $templatesReady && $generator->isOffered($model);
$hasTemplates = $canGenerate && (bool)\skeeks\cms\models\CmsContractTemplate::forContract($model);
$generation = $templatesReady ? $generator->state($model) : ['status' => ContractGenerator::STATUS_NONE, 'at' => null, 'error' => null, 'version' => null, 'stale' => false];
$generatedFiles = $templatesReady ? $generator->generatedFiles($model) : [];
$generateLabel = $generatedFiles ? 'Сформировать заново' : 'Сформировать по шаблону';
$generateRoute = ['/cms/admin-cms-contract/generate', 'pk' => (int)$model->id];

// The steps of a draft: what is done is seen from the contract itself.
$steps = [];
if ($model->status === CmsContract::STATUS_DRAFT) {
    $signed = (int)(bool)$model->signed_our_at + (int)(bool)$model->signed_party_at;
    $noun = $isChild ? 'документа' : 'договора';
    // The contract itself comes first (owner's remark 12.12.2026, Д1-15): without its file nothing is sent or
    // signed, through ЭДО too — so the next steps are not shown as done while the file is missing.
    $hasFile = $model->hasContractFile();
    $steps = [
        // A kind with a template (Д2-2): the file is made by the CRM; a ready file may still be attached by hand.
        $hasTemplates
            ? ['Сформируйте файл '.$noun, $hasFile, 'Кнопка «Сформировать по шаблону»: CRM подставит стороны и реквизиты. Готовый файл можно прикрепить и вручную'
                .' — без файла '.$noun.' отправка и подписи не отмечаются']
            : ['Прикрепите текст '.$noun, $hasFile, 'Без файла '.$noun.' отправка и подписи не отмечаются'],
        // The two ways differ: through ЭДО the signature is put when the document is sent (no stamp, no scan).
        ['Подпишите, отправьте клиенту и отметьте отправку', $hasFile && $model->sent_at,
            'Через ЭДО: подпишите и отправьте у оператора, затем отметьте здесь — печать и скан не нужны. '
            .'Почтой или на бумаге: подпишите, приложите скан, отправьте и отметьте. CRM письмо не отправляет'],
        $model->send_method === CmsContractSend::METHOD_EDO && $model->signed_our_at && !$model->signed_party_at
            ? ['Дождитесь подписи контрагента в ЭДО и отметьте её: '.($isChild ? 'документ' : 'договор').' станет действующим', false, '']
            : ['Отметьте подписи: после второй '.($isChild ? 'документ' : 'договор').' станет действующим', $hasFile && $signed >= 2, $signed === 1 ? 'Отмечена одна из двух' : ''],
    ];
}
$canAttach = $service->can(ContractService::ACTION_ATTACH, $model);
// Marked as sent or signed before the rule, without the contract itself: nothing is repaired, the card warns.
$lacksFile = $model->lacksContractFile();

$sideCard = static function (string $title, array $requisites, $link = '') use ($muted): string {
    if (!$requisites) {
        return Html::tag('div',
            Html::tag('div', Html::encode($title), ['class' => 'sx-contract-label']).$muted('Не указан').$link,
            ['class' => 'sx-surface sx-contract-side-card']);
    }
    $rows = [];
    foreach (['inn' => 'ИНН', 'kpp' => 'КПП', 'ogrn' => 'ОГРН'] as $key => $label) {
        if (trim((string)($requisites[$key] ?? '')) !== '') {
            $rows[] = $label.' '.$requisites[$key];
        }
    }
    // The address often starts with the postcode already.
    $address = trim((string)($requisites['address'] ?? ''));
    $postcode = trim((string)($requisites['mailing_postcode'] ?? ''));
    if ($postcode !== '' && mb_strpos($address, $postcode) === false) {
        $address = trim($postcode.', '.$address, ', ');
    }

    return Html::tag('div',
        Html::tag('div', Html::encode($title).(!empty($requisites['is_snapshot'])
            ? ' '.Html::tag('span', 'зафиксировано', ['class' => 'sx-status', 'title' => 'Реквизиты на момент отправки или подписания: правка контрагента их не меняет', 'data-toggle' => 'tooltip'])
            : ''), ['class' => 'sx-contract-label'])
        .Html::tag('div', Html::encode((string)($requisites['full_name'] ?: $requisites['name'])), ['class' => 'sx-contract-side-card__name'])
        .($rows ? Html::tag('div', Html::encode(implode(' · ', $rows)), ['class' => 'sx-contract-muted']) : '')
        .($address !== '' ? Html::tag('div', Html::encode($address), ['class' => 'sx-contract-muted']) : '')
        .$link,
        ['class' => 'sx-surface sx-contract-side-card']);
};
$clientLink = '';
if ($model->company) {
    $clientLink = BackendEntityLink::widget([
        'controllerId' => '/cms/admin-cms-company',
        'modelId' => $model->company->id,
        'content' => '<i class="fas fa-users" aria-hidden="true"></i> '.Html::encode($model->company->asText),
        'options' => ['class' => 'sx-contract-side-card__link'],
    ]);
} elseif ($model->user) {
    $clientLink = BackendEntityLink::widget([
        'controllerId' => '/cms/admin-user',
        'modelId' => $model->user->id,
        'content' => '<i class="fas fa-user" aria-hidden="true"></i> '.Html::encode($model->user->asText),
        'options' => ['class' => 'sx-contract-side-card__link'],
    ]);
}

$contractLink = static fn(CmsContract $contract): string => BackendEntityLink::widget([
    'controllerId' => '/cms/admin-cms-contract',
    'modelId' => $contract->id,
    'label' => $contract->asText,
]);
$stateBadge = static function (CmsContract $contract): string {
    $state = $contract->state;
    $tone = CmsContract::stateTone($state);

    return Html::tag('span', Html::encode(CmsContract::stateName($state)), ['class' => trim('sx-status '.($tone ? 'sx-status--'.$tone : ''))]);
};
$fileLink = static function ($storageFile) use ($model): string {
    return Html::a(
        BackendIcon::render('file', ['size' => 14])
        .Html::tag('span', Html::encode((string)($storageFile->original_name ?: $storageFile->fileName)), ['class' => 'sx-contract-file__name'])
        .Html::tag('span', Html::encode(Yii::$app->formatter->asShortSize($storageFile->size)), ['class' => 'sx-contract-muted']),
        // The download of the contract: it checks the access to the contract, the storage address is not shown.
        \skeeks\cms\controllers\AdminCmsContractController::fileUrl($model, (int)$storageFile->id),
        ['class' => 'sx-contract-file', 'target' => '_blank', 'data-pjax' => 0, 'title' => 'Скачать']
    );
};

$this->registerCss(<<<CSS
.sx-contract-section { padding: var(--sx-surface-padding); border-bottom: 1px solid var(--sx-color-border); }
.sx-contract-section:last-child { border-bottom: 0; }
.sx-contract-section__title { margin: 0 0 12px; font-size: 16px; font-weight: 600; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }
.sx-contract-section__title > span:first-child { margin-right: auto; }
.sx-contract-tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; }
.sx-contract-tile { min-height: 82px; padding: 14px; }
.sx-contract-label { color: var(--sx-color-text-subtle); font-size: 12px; margin-bottom: 4px; }
.sx-contract-tile__value { color: var(--sx-color-text); font-weight: 600; overflow-wrap: anywhere; }
.sx-contract-muted { color: var(--sx-color-text-muted); font-size: 13px; }
.sx-contract-tile .sx-contract-muted { display: block; margin-top: 4px; }
.sx-contract-actions { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
.sx-contract-steps { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px 20px; margin: 14px 0 0; padding: 10px 14px; list-style: none; border-radius: var(--sx-radius-md, 8px); background: var(--sx-color-surface-muted); }
.sx-contract-step { display: flex; align-items: flex-start; gap: 8px; min-width: 0; color: var(--sx-color-text); font-size: 13px; }
.sx-contract-step__mark { flex: 0 0 20px; width: 20px; height: 20px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 600; line-height: 1; border: 1px solid var(--sx-color-border-strong); color: var(--sx-color-text-muted); background: var(--sx-color-surface); }
.sx-contract-step--done { color: var(--sx-color-text-muted); }
.sx-contract-step--done .sx-contract-step__mark { border-color: transparent; background: var(--sx-color-success-soft); color: var(--sx-color-success-on-soft); }
.sx-contract-step .sx-contract-muted { display: block; font-size: 12px; }
.sx-contract-sides { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.sx-contract-side-card { padding: 14px; display: flex; flex-direction: column; gap: 4px; }
.sx-contract-side-card__name { font-weight: 600; overflow-wrap: anywhere; }
.sx-contract-side-card__link { margin-top: 6px; }
.sx-contract-warning { margin-top: 12px; padding: 10px 14px; border-radius: var(--sx-radius-md, 8px); background: var(--sx-color-warning-soft); color: var(--sx-color-warning-on-soft); }
.sx-contract-warning a { color: inherit; text-decoration: underline; margin-left: 4px; }
.sx-contract-files { display: grid; gap: 10px; }
.sx-contract-files__role { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 12px; }
.sx-contract-files__role > .sx-contract-label { flex: 0 0 200px; margin: 0; }
.sx-contract-file { display: inline-flex; align-items: center; gap: 6px; max-width: 100%; color: var(--sx-color-text); }
.sx-contract-file__name { overflow-wrap: anywhere; }
.sx-contract-rows { display: grid; gap: 8px; }
.sx-contract-row { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; }
.sx-contract-row > :first-child { margin-right: auto; }
.sx-contract-text { margin: 0; white-space: pre-wrap; overflow-wrap: anywhere; }
.sx-contract-feed { margin-top: 12px; }
.sx-contract-generation { margin: 0 0 12px; padding: 10px 14px; border-radius: var(--sx-radius-md, 8px); background: var(--sx-color-surface-muted); display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }
@media (max-width: 1100px) { .sx-contract-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 700px) {
    .sx-contract-tiles, .sx-contract-sides, .sx-contract-steps { grid-template-columns: 1fr; }
    .sx-contract-files__role > .sx-contract-label { flex-basis: 100%; }
}
CSS
);
?>

<?php BackendSurfaceWidget::begin(['raised' => true, 'clip' => true, 'bodyFlush' => true, 'options' => ['class' => 'sx-contract-card']]); ?>
    <section class="sx-contract-section">
        <?php if ($parent) : ?>
            <p class="sx-contract-muted">К договору: <?= $contractLink($parent); ?></p>
        <?php elseif ($isChild) : ?>
            <p class="sx-contract-muted">К основному договору, который вам недоступен.</p>
        <?php endif; ?>
        <div class="sx-contract-tiles">
            <div class="sx-surface sx-contract-tile">
                <div class="sx-contract-label">Состояние</div>
                <div class="sx-contract-tile__value">
                    <?= Html::tag('span', Html::encode(CmsContract::stateName($state)), ['class' => trim('sx-status '.($stateTone ? 'sx-status--'.$stateTone : ''))]); ?>
                </div>
                <?php if ($state === CmsContract::STATE_DRAFT) : ?>
                    <?= $muted($word.' станет действующим после двух подписей'); ?>
                <?php elseif ($state === CmsContract::STATE_REPLACED) : ?>
                    <?= $muted('Вместо него с '.$date(CmsContract::dayEnd($replacedDay)).' действует другой договор'); ?>
                <?php elseif ($state === CmsContract::STATE_REFUSAL && $lastDay) : ?>
                    <?= $muted('Действует по '.$date($lastDay).' включительно: до этого дня остаётся основанием счетов и документов'); ?>
                <?php endif; ?>
            </div>
            <div class="sx-surface sx-contract-tile">
                <div class="sx-contract-label">Подпись</div>
                <div class="sx-contract-tile__value"><?= Html::encode(CmsContract::signStates()[$model->signState]); ?></div>
                <?= $muted(implode(' · ', $signLines)); ?>
            </div>
            <div class="sx-surface sx-contract-tile">
                <div class="sx-contract-label">Отправка</div>
                <div class="sx-contract-tile__value"><?= Html::encode($sentLine); ?></div>
            </div>
            <div class="sx-surface sx-contract-tile">
                <div class="sx-contract-label"><?= $isChild ? 'Дата' : 'Срок'; ?></div>
                <div class="sx-contract-tile__value"><?= Html::encode($termLine); ?></div>
                <?= $termHint !== '' ? $muted($termHint) : ''; ?>
            </div>
        </div>
        <?php if ($steps) : ?>
            <ol class="sx-contract-steps" aria-label="Шаги до действующего <?= $isChild ? 'документа' : 'договора'; ?>">
                <?php foreach ($steps as $n => [$stepText, $stepDone, $stepHint]) : ?>
                    <li class="sx-contract-step<?= $stepDone ? ' sx-contract-step--done' : ''; ?>">
                        <span class="sx-contract-step__mark" aria-hidden="true"><?= $stepDone ? '<i class="fas fa-check"></i>' : $n + 1; ?></span>
                        <span>
                            <?= Html::encode($stepText); ?><?= $stepDone ? '<span class="sr-only"> — сделано</span>' : ''; ?>
                            <?= $stepHint !== '' && !$stepDone ? $muted($stepHint) : ''; ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
        <?php if ($lacksFile) : ?>
            <div class="sx-contract-warning" role="status" data-sx-contract-no-file>
                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                У <?= $isChild ? 'документа' : 'договора'; ?> нет файла: он отмечен отправленным или подписанным, а самого <?= $isChild ? 'документа' : 'договора'; ?> в CRM нет.
                <?php if ($canAttach) : ?>
                    <?= Html::a('Прикрепить текст '.($isChild ? 'документа' : 'договора'), Url::to(['/cms/admin-cms-contract/'.ContractService::ACTION_ATTACH, 'pk' => $pk]),
                        ['data-pjax' => 0, 'class' => 'sx-contract-no-file-link']); ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($hasTemplates && !$model->hasContractFile() && $generation['status'] !== ContractGenerator::STATUS_QUEUED) : ?>
            <?php array_unshift($actions, $button($generateLabel, $generateRoute, 'primary', 'small', 'fas fa-file-word')); ?>
        <?php endif; ?>
        <?php if ($actions) : ?>
            <div class="sx-contract-actions"><?= implode('', $actions); ?></div>
        <?php endif; ?>
    </section>

    <section class="sx-contract-section">
        <h3 class="sx-contract-section__title"><span>Стороны</span></h3>
        <div class="sx-contract-sides">
            <?= $sideCard('Мы', $model->ourRequisites); ?>
            <?= $sideCard('Контрагент', $model->partyRequisites, $clientLink); ?>
        </div>
        <?php if ($requisitesError = $model->requisitesError()) : ?>
            <?php $sideHasRequisites = (bool)$model->partyContractorIds(); ?>
            <div class="sx-contract-warning" role="status">
                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                <?= Html::encode($requisitesError); ?>
                <?php if ($requisitesError === CmsContract::REQUISITES_PARTY_ERROR && !$sideHasRequisites) : ?>
                    У стороны реквизитов пока нет: добавьте их в карточке <?= $model->company ? 'компании' : 'клиента'; ?>, затем выберите в договоре.
                <?php elseif ($service->can(ContractService::ACTION_UPDATE, $model)) : ?>
                    <?= Html::a('Указать в договоре', Url::to(['/cms/admin-cms-contract/update', 'pk' => $pk]), ['data-pjax' => 0]); ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </section>

    <?php if (trim((string)$model->subject) !== '') : ?>
        <section class="sx-contract-section">
            <h3 class="sx-contract-section__title"><span>Предмет</span></h3>
            <p class="sx-contract-text"><?= Html::encode($model->subject); ?></p>
        </section>
    <?php endif; ?>

    <?php // Д2-3а: the additional fields of the kind — the filled ones, as the text a template gets. ?>
    <?php if ($typePropertyTexts = array_filter($model->getTypePropertyTexts(), static fn($text) => $text !== '')) : ?>
        <?php $typeProperties = $model->getTypeProperties(); ?>
        <section class="sx-contract-section" data-sx-contract-type-properties>
            <h3 class="sx-contract-section__title"><span>Дополнительные поля</span></h3>
            <?php foreach ($typePropertyTexts as $code => $text) : ?>
                <p class="sx-contract-muted" style="margin: 0 0 4px;"><?= Html::encode((string)$typeProperties[$code]->name); ?></p>
                <p class="sx-contract-text" style="margin: 0 0 12px;"><?= Html::encode($text); ?></p>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <section class="sx-contract-section">
        <h3 class="sx-contract-section__title">
            <span>Файлы</span>
            <?php if ($hasTemplates && $generation['status'] !== ContractGenerator::STATUS_QUEUED) : ?>
                <?= $button($generateLabel, $generateRoute, 'secondary', 'small', 'fas fa-file-word'); ?>
            <?php endif; ?>
            <?php if ($service->can(ContractService::ACTION_ATTACH_SIGNED, $model)) : ?>
                <?= $button('Подписанный экземпляр', ['/cms/admin-cms-contract/'.ContractService::ACTION_ATTACH_SIGNED, 'pk' => $pk], 'secondary', 'small', 'fas fa-file-signature'); ?>
            <?php endif; ?>
            <?php if ($canAttach) : ?>
                <?= $button('Прикрепить файл', ['/cms/admin-cms-contract/'.ContractService::ACTION_ATTACH, 'pk' => $pk], 'secondary', 'small', 'fas fa-paperclip'); ?>
            <?php endif; ?>
        </h3>
        <?php if ($generation['status'] === ContractGenerator::STATUS_QUEUED) : ?>
            <div class="sx-contract-generation" role="status" data-sx-contract-generation="queued"
                 data-url="<?= Html::encode(Url::to(['/cms/admin-cms-contract/generation-state', 'pk' => $pk])); ?>">
                <i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Файл формируется…
                <?php if ($generation['stale']) : ?>
                    <?= $muted('Задание ждёт дольше обычного: похоже, фоновые задачи на сайте не запущены. Нажмите «'.$generateLabel.'» ещё раз — файл сформируется сразу.'); ?>
                    <?= $canGenerate ? $button($generateLabel, $generateRoute, 'secondary', 'small', 'fas fa-file-word') : ''; ?>
                <?php endif; ?>
            </div>
        <?php elseif ($generation['status'] === ContractGenerator::STATUS_ERROR) : ?>
            <div class="sx-contract-warning" role="alert" data-sx-contract-generation="error" style="margin: 0 0 12px;">
                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                Файл по шаблону не сформирован: <?= Html::encode((string)$generation['error']); ?>
            </div>
        <?php elseif ($canGenerate && $generatedFiles && $generator->isOutdated($model)) : ?>
            <div class="sx-contract-warning" role="status" data-sx-contract-generation="outdated" style="margin: 0 0 12px;">
                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                Данные <?= $isChild ? 'документа' : 'договора'; ?> или сторон изменились после того, как файл был сформирован: в файле прежние значения. Нажмите «Сформировать заново».
            </div>
        <?php endif; ?>
        <?php
        // Д2-4: the PDF of the generated file — the preview and the downloads, or one line why there is none.
        $pdfService = \skeeks\cms\contract\template\ContractPdf::instance();
        $pdfState = $templatesReady && $generation['status'] !== ContractGenerator::STATUS_QUEUED ? $pdfService->state($model)
            : ['docx' => null, 'pdf' => null, 'available' => false, 'error' => null];
        $pdfFileUrl = static fn($file, bool $inline = false) => \skeeks\cms\controllers\AdminCmsContractController::fileUrl($model, (int)$file->storage_file_id).($inline ? '&inline=1' : '');
        $pdfMakeUrl = Url::to(['/cms/admin-cms-contract/pdf', 'pk' => $pk]);
        $pdfMakeButton = static fn(string $label) => Html::a('<i class="fas fa-file-pdf" aria-hidden="true"></i> '.$label, $pdfMakeUrl, [
            'class' => 'sx-button sx-button--secondary sx-button--sm', 'data-sx-contract-pdf-make' => 1, 'data-pjax' => 0,
            'onclick' => 'new sx.classes.backend.widgets.Action('.Json::encode(['url' => $pdfMakeUrl, 'request' => 'ajax', 'method' => 'post']).').go(); return false;',
        ]);
        ?>
        <?php if ($pdfState['docx'] && $pdfState['pdf'] && $pdfState['pdf']->storageFile) : ?>
            <div class="sx-contract-pdf" data-sx-contract-pdf="ready" style="margin: 0 0 12px;">
                <div style="display: flex; flex-wrap: wrap; gap: 8px; margin: 0 0 8px;">
                    <?= Html::a('<i class="fas fa-file-pdf" aria-hidden="true"></i> Скачать PDF', $pdfFileUrl($pdfState['pdf']),
                        ['class' => 'sx-button sx-button--secondary sx-button--sm', 'data-pjax' => 0, 'data-sx-contract-pdf-download' => 'pdf']); ?>
                    <?= Html::a('<i class="fas fa-file-word" aria-hidden="true"></i> Скачать DOCX', $pdfFileUrl($pdfState['docx']),
                        ['class' => 'sx-button sx-button--secondary sx-button--sm', 'data-pjax' => 0, 'data-sx-contract-pdf-download' => 'docx']); ?>
                    <?= Html::a('<i class="fas fa-external-link-alt" aria-hidden="true"></i> Открыть PDF', $pdfFileUrl($pdfState['pdf'], true),
                        ['class' => 'sx-button sx-button--secondary sx-button--sm', 'target' => '_blank', 'rel' => 'noopener', 'data-pjax' => 0, 'data-sx-contract-pdf-open' => 1]); ?>
                </div>
                <?php // The browser's own viewer; where a PDF cannot be embedded the buttons above remain. ?>
                <iframe src="<?= Html::encode($pdfFileUrl($pdfState['pdf'], true)); ?>" title="Предпросмотр договора (PDF)" loading="lazy" data-sx-contract-pdf-preview
                        style="width: 100%; height: 70vh; min-height: 420px; border: 1px solid var(--sx-color-border); border-radius: var(--sx-radius-md, 8px); background: var(--sx-color-surface);"></iframe>
            </div>
        <?php elseif ($pdfState['docx'] && $pdfState['error'] !== null && $pdfState['available']) : ?>
            <div class="sx-contract-warning" role="status" data-sx-contract-pdf="error" style="margin: 0 0 12px;">
                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                PDF не сформирован: <?= Html::encode($pdfState['error']); ?>. Договор сформирован в DOCX.
                <?= $pdfService->can($model) ? $pdfMakeButton('Сформировать PDF') : ''; ?>
            </div>
        <?php elseif ($pdfState['docx'] && $pdfState['available'] && $pdfService->can($model)) : ?>
            <p class="sx-contract-muted" data-sx-contract-pdf="none" style="margin: 0 0 12px;">
                PDF этого файла ещё не сформирован. <?= $pdfMakeButton('Сформировать PDF'); ?>
            </p>
        <?php elseif ($pdfState['docx'] && !$pdfState['available']) : ?>
            <p class="sx-contract-muted" data-sx-contract-pdf="off" style="margin: 0 0 12px;"><?= Html::encode(\skeeks\cms\contract\template\PdfConverter::NOT_CONFIGURED); ?></p>
        <?php endif; ?>
        <?php if ($filesByKind = $model->filesByKind) : ?>
            <div class="sx-contract-files">
                <?php foreach ($filesByKind as $kindCaption => $files) : ?>
                    <div class="sx-contract-files__role">
                        <div class="sx-contract-label"><?= Html::encode($kindCaption); ?></div>
                        <?php foreach ($files as $file) : ?>
                            <?= $file->storageFile ? $fileLink($file->storageFile).($file->isStale ? ' '.$staleMark : '') : ''; ?>
                            <?php if ($file->storageFile && $file->isGenerated) : ?>
                                <?php $fileVersion = $file->templateVersion; ?>
                                <?= Html::tag('span', 'по шаблону'.($fileVersion ? ', редакция '.(int)$fileVersion->number : ''), ['class' => 'sx-status',
                                    'title' => 'Файл сформирован CRM по шаблону'.($fileVersion && $fileVersion->template ? ' «'.$fileVersion->template->name.'»' : '')
                                        .($generation['at'] ? ' '.Yii::$app->formatter->asDatetime((int)$generation['at'], 'php:d.m.Y H:i') : ''),
                                    'data-toggle' => 'tooltip', 'data-sx-contract-generated' => (int)$file->storage_file_id]); ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else : ?>
            <?= $muted($canAttach
                ? ($hasTemplates
                    ? 'Файлов нет. Сформируйте файл '.($isChild ? 'документа' : 'договора').' по шаблону или прикрепите готовый кнопкой «Прикрепить файл»; подписанный экземпляр добавляется при отметке подписи.'
                    : 'Файлов нет. Прикрепите текст '.($isChild ? 'документа' : 'договора').' кнопкой «Прикрепить файл»; подписанный экземпляр добавляется при отметке подписи.')
                : 'Файлов нет.'); ?>
        <?php endif; ?>
    </section>

    <?php if (!$isChild) : ?>
        <section class="sx-contract-section">
            <h3 class="sx-contract-section__title">
                <span>Приложения и соглашения</span>
                <?php if ($model->status !== CmsContract::STATUS_TERMINATED) : ?>
                    <?php foreach ([CmsContract::CHILD_APPENDIX => 'Приложение', CmsContract::CHILD_ADDENDUM => 'Доп. соглашение', CmsContract::CHILD_TERMINATION => 'Соглашение о расторжении'] as $kind => $label) : ?>
                        <?= $button($label, ['/cms/admin-cms-contract/create', 'CmsContract' => ['parent_id' => $pk, 'child_kind' => $kind]], 'secondary', null, 'fa fa-plus'); ?>
                    <?php endforeach; ?>
                <?php endif; ?>
            </h3>
            <?php
            $children = $model->visibleChildren()->all();
            $childrenHidden = (int)$model->getChildren()->count() - count($children);
            ?>
            <?php if ($children) : ?>
                <div class="sx-contract-rows">
                    <?php foreach ($children as $child) : ?>
                        <div class="sx-contract-row">
                            <?= $contractLink($child); ?>
                            <?= $muted(CmsContract::signStates()[$child->signState]); ?>
                            <?= $stateBadge($child); ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($childrenHidden > 0) : ?>
                <?= $muted(($children ? 'И ещё документов, недоступных вам: ' : 'Приложений и соглашений, недоступных вам: ').$childrenHidden.'.'); ?>
            <?php elseif (!$children) : ?>
                <?= $muted('Приложений и соглашений нет.'); ?>
            <?php endif; ?>
        </section>

        <?php if (\skeeks\cms\models\CmsDeal::hasContractColumn()) : ?>
            <?php
            // The services of the contract the employee sees; the rest are only counted.
            $dealsTotal = (int)$model->getDeals()->count();
            $deals = $dealsTotal ? $model->getDeals()->forManager()->with('dealType')
                ->orderBy(['is_active' => SORT_DESC, 'id' => SORT_DESC])->all() : [];
            $dealsHidden = $dealsTotal - count($deals);
            ?>
            <section class="sx-contract-section">
                <h3 class="sx-contract-section__title">
                    <span>Услуги по договору</span>
                    <?php if ($model->status !== CmsContract::STATUS_TERMINATED) : ?>
                        <?= $button('Услуга', ['/cms/admin-cms-deal/create', 'CmsDeal' => array_filter([
                            'cms_company_id' => $model->cms_company_id,
                            'cms_user_id' => $model->cms_company_id ? null : $model->cms_user_id,
                            'cms_contract_id' => $pk,
                        ])], 'secondary', null, 'fa fa-plus'); ?>
                    <?php endif; ?>
                </h3>
                <?php if ($deals) : ?>
                    <div class="sx-contract-rows">
                        <?php foreach ($deals as $deal) : ?>
                            <?php $dealOver = $deal->is_active && $deal->end_at && time() > $deal->end_at; ?>
                            <div class="sx-contract-row">
                                <?= BackendEntityLink::widget(['controllerId' => '/cms/admin-cms-deal', 'modelId' => $deal->id, 'label' => $deal->asShortText]); ?>
                                <?= $muted(trim(($deal->dealType ? $deal->dealType->name : '').($deal->moneyAsText && $deal->money->amount > 0 ? ' · '.$deal->moneyAsText : ''), ' ·')); ?>
                                <?= Html::tag('span', !$deal->is_active ? 'Не активна' : ($dealOver ? 'Просрочена' : 'Активна'),
                                    ['class' => 'sx-status'.(!$deal->is_active ? '' : ($dealOver ? ' sx-status--danger' : ' sx-status--success'))]); ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if ($dealsHidden > 0) : ?>
                    <?= $muted(($deals ? 'И ещё услуг, недоступных вам: ' : 'Услуг по договору, недоступных вам: ').$dealsHidden.'.'); ?>
                <?php elseif (!$deals) : ?>
                    <?= $muted('Услуг по этому договору нет. Договор выбирается в услуге, в блоке «Клиент».'); ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php
        $replaces = $model->visibleReplaces();
        $replacedBy = $model->visibleReplacedBy()->all();
        $replacedByHidden = (int)$model->getReplacedBy()->count() - count($replacedBy);
        ?>
        <?php if ($model->replaces_contract_id || $replacedBy || $replacedByHidden > 0 || $replacedDay !== null) : ?>
            <section class="sx-contract-section">
                <h3 class="sx-contract-section__title"><span>Замена договора</span></h3>
                <div class="sx-contract-rows">
                    <?php if ($replaces) : ?>
                        <div class="sx-contract-row"><span>Заменяет: <?= $contractLink($replaces); ?></span><?= $stateBadge($replaces); ?></div>
                    <?php elseif ($model->replaces_contract_id) : ?>
                        <div class="sx-contract-row"><?= $muted('Заменяет договор, который вам недоступен.'); ?></div>
                    <?php endif; ?>
                    <?php foreach ($replacedBy as $newer) : ?>
                        <div class="sx-contract-row"><span>Заменён: <?= $contractLink($newer); ?></span><?= $stateBadge($newer); ?></div>
                    <?php endforeach; ?>
                    <?php if ($replacedByHidden > 0) : ?>
                        <div class="sx-contract-row"><?= $muted('Заменён договором, который вам недоступен.'); ?></div>
                    <?php endif; ?>
                    <?php if ($replacedDay !== null) : ?>
                        <div class="sx-contract-row">
                            <?= $muted(($state === CmsContract::STATE_REPLACED ? 'Заменён' : 'Заменяется').' с '.$date(CmsContract::dayEnd($replacedDay))
                                .($replacedDay === $lastDay ? ': этот договор действует по '.$date($replacedDay).' включительно.' : ': срок этого договора заканчивается раньше, '.$date($lastDay).'.')
                                .($model->actingReplacer() ? '' : ' Заменивший договор сейчас не действует: чтобы этот договор действовал по своему сроку, нажмите «Отменить замену».')); ?>
                        </div>
                    <?php elseif ($replacedBy || $replacedByHidden > 0) : ?>
                        <div class="sx-contract-row"><?= $muted($model->status === CmsContract::STATUS_DRAFT
                                ? ($model->actingReplacer()
                                    ? 'Новый договор уже действует: когда этот договор станет действующим, он сразу будет отмечен заменённым — по день перед началом нового.'
                                    : 'Когда оба договора станут действующими, этот прекратится днём раньше начала нового.')
                                : 'Этот договор действует как прежде: он прекратится, когда новый договор станет действующим, — днём раньше начала нового.'); ?></div>
                    <?php endif; ?>
                </div>
            </section>
        <?php endif; ?>
    <?php endif; ?>

    <section class="sx-contract-section">
        <h3 class="sx-contract-section__title"><span>История отправок</span></h3>
        <?php if ($sends = $model->sends) : ?>
            <div class="sx-data-table-wrapper">
                <table class="table sx-data-table">
                    <thead>
                    <tr><th>Дата</th><th>Способ</th><th>Кому</th><th>Файл</th><th>Отметил</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($sends as $send) : ?>
                        <tr>
                            <td><?= Html::encode($date($send->sent_at)); ?><?= $send->isStale ? '<div>'.$staleMark.'</div>' : ''; ?><?= $send->isRecalled
                                    ? '<div>'.Html::tag('span', 'отозвана', ['class' => 'sx-status sx-status--warning', 'data-sx-contract-send-recalled' => (int)$send->id, 'data-toggle' => 'tooltip',
                                        'title' => 'Договор возвращён в работу до подписей '.Yii::$app->formatter->asDate((int)$send->recalled_at, 'php:d.m.Y').': эта отправка не считается']).'</div>'
                                    : ''; ?></td>
                            <td>
                                <?= Html::encode($send->methodName); ?>
                                <?php if ($send->method === CmsContractSend::METHOD_EDO && ($send->edo_operator || $send->edo_external_id)) : ?>
                                    <?php // A link to the document at the operator is shown as a link; a number — as a text. ?>
                                    <div class="sx-contract-muted" style="overflow-wrap: anywhere;">
                                        <?php if ($edoUrl = $send->edoDocumentUrl) : ?>
                                            <?= Html::encode($send->edoOperatorName); ?>
                                            <?= Html::a(Html::encode($edoUrl), $edoUrl, ['target' => '_blank', 'rel' => 'noopener noreferrer', 'data-pjax' => 0]); ?>
                                        <?php else : ?>
                                            <?= Html::encode($send->edoDocumentText); ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($send->comment) : ?>
                                    <div class="sx-contract-muted"><?= Html::encode($send->comment); ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= Html::encode((string)$send->recipient); ?></td>
                            <td><?= $send->storageFile ? $fileLink($send->storageFile) : ''; ?></td>
                            <td><?= $send->createdBy ? Html::encode($send->createdBy->shortDisplayName) : ''; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else : ?>
            <?= $muted($word.' ещё не отправлялся.'); ?>
        <?php endif; ?>
    </section>

    <?php if ($model->status === CmsContract::STATUS_TERMINATED && trim((string)$model->termination_reason) !== '') : ?>
        <section class="sx-contract-section">
            <h3 class="sx-contract-section__title"><span>Причина расторжения</span></h3>
            <p class="sx-contract-text"><?= Html::encode($model->termination_reason); ?></p>
        </section>
    <?php endif; ?>

    <?php if (trim((string)$model->comment) !== '') : ?>
        <section class="sx-contract-section">
            <h3 class="sx-contract-section__title"><span>Комментарий</span></h3>
            <p class="sx-contract-text"><?= Html::encode($model->comment); ?></p>
        </section>
    <?php endif; ?>
<?php BackendSurfaceWidget::end(); ?>

<?php if ($generation['status'] === ContractGenerator::STATUS_QUEUED) : ?>
    <?php
    // The card asks for the state while the file is being made and reloads itself when it is ready (or failed).
    $this->registerJs(<<<JS
(function () {
    var box = $('[data-sx-contract-generation="queued"]'), tries = 0;
    if (!box.length) { return; }
    var ask = function () {
        if (!document.body.contains(box[0]) || ++tries > 150) { return; }
        $.getJSON(box.data('url')).done(function (data) {
            if (data && data.status && data.status !== 'queued') { window.location.reload(); return; }
            setTimeout(ask, tries < 10 ? 2000 : 6000);
        }).fail(function () { setTimeout(ask, 6000); });
    };
    setTimeout(ask, 1500);
})();
JS
    ); ?>
<?php endif; ?>

<?php if (Yii::$app->request->get('sx-generate') && $hasTemplates && !$model->hasContractFile() && $generation['status'] !== ContractGenerator::STATUS_QUEUED) : ?>
    <?php
    // The card opened by the short form «Новый договор» whose file was not made at once (Д2-3): the window of the
    // generation opens by itself — it says what is missing and where to correct it.
    [$autoUrl] = $window($generateRoute, 'small');
    $autoOptions = Json::encode(['isOpenNewWindow' => true, 'url' => $autoUrl, 'size' => 'small']);
    $this->registerJs(<<<JS
setTimeout(function () {
    if (typeof sx.classes.backend.widgets.Action === 'function') {
        new sx.classes.backend.widgets.Action({$autoOptions}).go();
    }
}, 300);
JS
    ); ?>
    <span hidden data-sx-contract-generate-auto="1"></span>
<?php endif; ?>

<div class="sx-contract-feed">
    <?= CmsLogListWidget::widget([
        'query' => $model->getLogs(),
        'is_show_model' => false,
    ]); ?>
</div>
