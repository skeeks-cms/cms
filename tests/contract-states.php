<?php
/**
 * Договоры (Д1-1): the shown state of a contract is one function of its status and dates —
 * CmsContract::getState() — and the list filter CmsContractQuery::state() gives the same answer
 * in SQL; the transitions of contract\ContractService: a mark of sending (a history row, the
 * summary, the snapshot), the two signatures (both → a draft becomes active), a refusal, a
 * termination with the draft children, «Вернуть в работу», the term of the parent changed by an
 * additional agreement. The stand database, rolled back.
 *
 * Not here: the daily job (auto-prolongation, a refusal that reached its date → terminated) —
 * step Д1-2.
 *
 * CONTRACT_STATES_TEST=local php tests/contract-states.php
 */
if (getenv('CONTRACT_STATES_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_STATES_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';

use skeeks\cms\contract\ContractException;
use skeeks\cms\contract\ContractService;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\models\CmsLog;

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
try {
    $stand->actAs($stand->admin);
    $service = ContractService::instance();
    $company = $stand->company('состояния');
    $our = $stand->contractor(['is_our' => 1, 'name' => 'ООО «Наша сторона»']);
    $party = $stand->contractor(['name' => 'ООО «Контрагент»'], $company);
    $day = 86400;
    $now = strtotime('2026-12-10 12:00:00');
    $today = strtotime('2026-12-10 00:00:00');

    // 1. The shown state by the status and the dates; the SQL filter agrees with the function.
    $base = ['cms_company_id' => $company->id, 'our_contractor_id' => $our->id, 'contractor_id' => $party->id];
    $cases = [
        'черновик' => [['status' => CmsContract::STATUS_DRAFT], CmsContract::STATE_DRAFT],
        'действует, начало в будущем' => [['status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today + 5 * $day], CmsContract::STATE_PENDING],
        'действует, бессрочный' => [['status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day], CmsContract::STATE_ACTIVE],
        'действует, без дат' => [['status' => CmsContract::STATUS_ACTIVE], CmsContract::STATE_ACTIVE],
        'действует, последний день срока' => [['status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day, 'end_at' => $today], CmsContract::STATE_ACTIVE],
        'действует, срок прошёл' => [['status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day, 'end_at' => $today - $day], CmsContract::STATE_EXPIRED],
        'заявлен отказ, дата впереди' => [['status' => CmsContract::STATUS_REFUSAL, 'start_at' => $today - 30 * $day, 'end_at' => $today + 60 * $day,
            'refusal_at' => $today, 'refusal_side' => CmsContract::SIDE_PARTY, 'ends_at_planned' => $today + 20 * $day], CmsContract::STATE_REFUSAL],
        'заявлен отказ, дата прекращения прошла' => [['status' => CmsContract::STATUS_REFUSAL, 'start_at' => $today - 90 * $day, 'end_at' => $today + 60 * $day,
            'refusal_at' => $today - 40 * $day, 'refusal_side' => CmsContract::SIDE_OUR, 'ends_at_planned' => $today - $day], CmsContract::STATE_EXPIRED],
        'заявлен отказ, срок договора прошёл' => [['status' => CmsContract::STATUS_REFUSAL, 'start_at' => $today - 90 * $day, 'end_at' => $today - 2 * $day,
            'refusal_at' => $today - 40 * $day, 'refusal_side' => CmsContract::SIDE_OUR], CmsContract::STATE_EXPIRED],
        'расторгнут' => [['status' => CmsContract::STATUS_TERMINATED, 'terminated_at' => $today - $day], CmsContract::STATE_TERMINATED],
        // Step Д1-10: a contract replaced by another one ends the day before that one starts.
        'заменён, день замены прошёл' => [['status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day, 'replaced_end_at' => $today - $day], CmsContract::STATE_REPLACED],
        'заменяется, сегодня последний день' => [['status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day, 'replaced_end_at' => $today], CmsContract::STATE_ACTIVE],
        'заменён в последний день своего срока' => [['status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day, 'end_at' => $today - $day,
            'replaced_end_at' => $today - $day], CmsContract::STATE_REPLACED],
        'срок закончился раньше замены' => [['status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day, 'end_at' => $today - 2 * $day,
            'replaced_end_at' => $today - $day], CmsContract::STATE_EXPIRED],
        'заявлен отказ, заменён раньше даты прекращения' => [['status' => CmsContract::STATUS_REFUSAL, 'start_at' => $today - 90 * $day,
            'refusal_at' => $today - 5 * $day, 'refusal_side' => CmsContract::SIDE_OUR, 'ends_at_planned' => $today + 20 * $day,
            'replaced_end_at' => $today - $day], CmsContract::STATE_REPLACED],
    ];
    $ids = [];
    foreach ($cases as $label => [$attributes, $expected]) {
        // Statuses other than draft and active are not set through a form: the fixture writes them directly.
        $formStatus = in_array($attributes['status'], [CmsContract::STATUS_DRAFT, CmsContract::STATUS_ACTIVE], true);
        $contract = $stand->contract(['number' => 'С-'.count($ids)] + ($formStatus ? [] : ['status' => CmsContract::STATUS_ACTIVE]) + $base + $attributes);
        if (!$formStatus) {
            $db->createCommand()->update(CmsContract::tableName(), $attributes, ['id' => $contract->id])->execute();
            $contract = CmsContract::findOne($contract->id);
        }
        $ids[$label] = (int)$contract->id;
        $stand->check($contract->getState($now) === $expected, "состояние: $label → ".CmsContract::stateName($expected).' ('.$contract->getState($now).')');
    }
    foreach (array_keys(CmsContract::states()) as $state) {
        $expected = array_values(array_map(static fn($label) => $ids[$label], array_keys(array_filter($cases, static fn($case) => $case[1] === $state))));
        $found = array_map('intval', CmsContract::find()->state($state, $now)->andWhere([CmsContract::tableName().'.id' => array_values($ids)])
            ->select(CmsContract::tableName().'.id')->orderBy([CmsContract::tableName().'.id' => SORT_ASC])->column());
        sort($expected);
        $stand->check($found === $expected, 'фильтр списка «'.CmsContract::stateName($state).'» совпадает с функцией модели ('.implode(',', $found).')');
    }

    // The days are midnights of the formatter's time zone (the date field), whatever PHP's default zone is.
    $zone = CmsContract::dayTimeZone();
    $phpZone = date_default_timezone_get();
    date_default_timezone_set($zone->getName() === 'UTC' ? 'Asia/Vladivostok' : 'UTC');
    $day = (new DateTimeImmutable('2026-12-10 00:00:00', $zone))->getTimestamp();
    $stand->check(CmsContract::formatDay($day) === '10.12.2026' && CmsContract::formatDay(CmsContract::today()) === (new DateTimeImmutable('now', $zone))->format('d.m.Y'),
        'день показывается в часовом поясе поля даты, а не PHP');
    $stand->check(CmsContract::formatDay(CmsContract::termEnd($day, 12)) === '09.12.2027' && CmsContract::formatDay(CmsContract::termEnd($day, 1)) === '09.01.2027',
        'срок вида: год с 10.12.2026 — по 09.12.2027');
    date_default_timezone_set($phpZone);
    $day = 86400;

    // 2. A new contract is a draft or active at once; other statuses only through the service.
    $bad = new CmsContract($base + ['cms_contract_type_id' => $stand->type()->id, 'status' => CmsContract::STATUS_TERMINATED]);
    $stand->check(!$bad->validate() && $bad->hasErrors('status'), 'новый договор: «расторгнут» в форме создания не принимается');
    $draft = $stand->contract($base + ['number' => 'Д-1']);
    $stand->check($draft->status === CmsContract::STATUS_DRAFT, 'новый договор по умолчанию — черновик');
    $draft->status = CmsContract::STATUS_ACTIVE;
    $stand->check(!$draft->validate() && $draft->hasErrors('status'), 'правкой формы статус не меняется: только действиями');
    $draft->refresh();

    // 3. «Отметить отправку»: a history row per sending, the summary of the last one, the snapshot once.
    $logsBefore = (int)CmsLog::find()->andWhere(['log_type' => \skeeks\cms\contract\ContractFeed::TYPE_SENT, 'sub_model_id' => $draft->id])->count();
    $service->markSent($draft, ['sent_at' => $today - 3 * $day, 'method' => CmsContractSend::METHOD_EMAIL, 'recipient' => 'buh@example.test',
        'files' => [$stand->token('sent.pdf')]]);
    $draft->refresh();
    $stand->check((int)$draft->getSends()->count() === 1 && (int)$draft->sent_at === $today - 3 * $day && $draft->send_method === CmsContractSend::METHOD_EMAIL,
        'отправка: строка истории и сводка в договоре');
    $stand->check($draft->snapshot_at && $draft->contractor_name === 'ООО «Контрагент»' && $draft->our_contractor_name === 'ООО «Наша сторона»',
        'первая отправка фиксирует снимок реквизитов обеих сторон');
    $snapshotAt = (int)$draft->snapshot_at;
    $service->markSent($draft, ['sent_at' => $today - $day, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'abc-1']);
    $draft->refresh();
    $stand->check((int)$draft->getSends()->count() === 2 && $draft->send_method === CmsContractSend::METHOD_EDO && (int)$draft->sent_at === $today - $day
        && (int)$draft->snapshot_at === $snapshotAt, 'повторная отправка: вторая строка, сводка — последняя, снимок прежний');
    $stand->check((int)CmsLog::find()->andWhere(['log_type' => \skeeks\cms\contract\ContractFeed::TYPE_SENT, 'sub_model_id' => $draft->id])->count() === $logsBefore + 2,
        'каждая отправка — запись ленты «Отправлен»');
    $stand->check($draft->status === CmsContract::STATUS_DRAFT, 'отправка не меняет статус');

    // 4. Signatures: one — still a draft; both — active, the start is the day of the second one.
    // The second one of $draft is confirmed by its sending through ЭДО with a number (section 3).
    $token = static fn(string $name): string => $stand->token($name);
    $service->signOur($draft, $today - $day);
    $draft->refresh();
    $stand->check($draft->status === CmsContract::STATUS_DRAFT && (int)$draft->signed_our_at === $today - $day && $draft->signState === CmsContract::SIGN_OUR,
        'подписан нами: остаётся черновиком');
    $refused = null;
    try {
        $service->signOur($draft, $today);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $stand->check($refused !== null, 'повторная отметка «Подписан нами» отклоняется ('.$refused.')');
    $service->signParty($draft, $today);
    $draft->refresh();
    $stand->check($draft->status === CmsContract::STATUS_ACTIVE && (int)$draft->start_at === $today && $draft->signState === CmsContract::SIGN_BOTH,
        'обе подписи: черновик стал действующим, начало — дата второй подписи');
    $stand->check($draft->getState($now) === CmsContract::STATE_ACTIVE, 'после двух подписей состояние «Действует»');

    $withStart = $stand->contract($base + ['number' => 'Д-2', 'start_at' => $today + 10 * $day, 'end_at' => $today + 375 * $day]);
    $service->signParty($withStart, $today);
    $service->signOur($withStart, $today, [$token('signed.pdf')]);
    $withStart->refresh();
    $stand->check($withStart->status === CmsContract::STATUS_ACTIVE && (int)$withStart->start_at === $today + 10 * $day
        && $withStart->getState($now) === CmsContract::STATE_PENDING, 'заданное начало не переписывается: «Ожидает вступления в силу»');

    // 5. A refusal: by default it ends with the current term; a termination closes the draft children.
    $service->refuse($withStart, $today, CmsContract::SIDE_PARTY);
    $withStart->refresh();
    $stand->check($withStart->status === CmsContract::STATUS_REFUSAL && (int)$withStart->ends_at_planned === $today + 375 * $day
        && $withStart->refusal_side === CmsContract::SIDE_PARTY, 'заявлен отказ: дата прекращения по умолчанию — конец текущего срока');
    $refused = null;
    try {
        $service->refuse($draft, $today, CmsContract::SIDE_OUR);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $stand->check($refused !== null, 'отказ по бессрочному договору без даты прекращения отклоняется ('.$refused.')');

    $appendix = $stand->contract(['parent_id' => $draft->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => '1']);
    $stand->check((int)$appendix->cms_company_id === (int)$company->id && (int)$appendix->contractor_id === (int)$party->id
        && (int)$appendix->our_contractor_id === (int)$our->id, 'приложение: сторона и контрагенты скопированы с основного договора');
    $nested = new CmsContract(['parent_id' => $appendix->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'cms_contract_type_id' => $stand->type()->id]);
    $stand->check(!$nested->validate() && $nested->hasErrors('parent_id'), 'вложенность — один уровень: документ к приложению не создаётся');
    $signedChild = $stand->contract(['parent_id' => $draft->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'number' => '2', 'status' => CmsContract::STATUS_ACTIVE]);

    // 6. The term of the parent changed by an additional agreement.
    $service->changeParentTerm($signedChild, null, $today + 400 * $day);
    $draft->refresh();
    $stand->check((int)$draft->end_at === $today + 400 * $day && (int)$draft->start_at === $today, 'доп. соглашение меняет срок основного договора');
    $stand->check(CmsLog::find()->andWhere(['log_type' => \skeeks\cms\contract\ContractFeed::TYPE_TERM_CHANGED, 'sub_model_id' => $draft->id])->exists(),
        'в ленте основного договора — «срок изменён доп. соглашением»');
    $refused = null;
    try {
        $service->changeParentTerm($appendix, null, $today + 500 * $day);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $stand->check($refused !== null, 'срок основного договора меняет только доп. соглашение ('.$refused.')');

    $service->terminate($draft, $today, 'По соглашению сторон');
    $draft->refresh();
    $appendix->refresh();
    $signedChild->refresh();
    $stand->check($draft->status === CmsContract::STATUS_TERMINATED && (int)$draft->terminated_at === $today && $draft->termination_reason === 'По соглашению сторон',
        'расторгнут: дата и причина');
    $stand->check($appendix->status === CmsContract::STATUS_TERMINATED && $signedChild->status === CmsContract::STATUS_ACTIVE,
        'расторжение закрывает дочерние черновики, подписанные документы не трогает');
    $refused = null;
    try {
        $service->signOur($appendix, $today);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $stand->check($refused !== null, 'расторгнутый документ не подписывается ('.$refused.')');

    // 7. «Вернуть в работу» — an administrator only.
    $stand->actAs($stand->worker);
    $stand->check(!$service->can(ContractService::ACTION_REOPEN, $draft), 'вернуть в работу: обычному сотруднику нельзя');
    $stand->actAs($stand->admin);
    $stand->check($service->can(ContractService::ACTION_REOPEN, $draft), 'вернуть в работу: администратору можно');
    $service->reopen($draft);
    $draft->refresh();
    $stand->check($draft->status === CmsContract::STATUS_DRAFT && !$draft->signed_our_at && !$draft->signed_party_at && !$draft->terminated_at
        && !$draft->snapshot_at && (int)$draft->getSends()->count() === 2, 'возвращён в работу: черновик без подписей и снимка, история отправок остаётся');

    // 7a. The selections of the ready tabs (CmsContractQuery::control()).
    $in = static function (string $control, CmsContract $model) use ($now): bool {
        return CmsContract::find()->control($control, $now)->andWhere([CmsContract::tableName().'.id' => (int)$model->id])->exists();
    };
    $q = \skeeks\cms\models\queries\CmsContractQuery::class;
    $sent = $stand->contract($base + ['number' => 'К-1']);
    $stand->check(!$in($q::CONTROL_SENT_UNSIGNED, $sent) && !$in($q::CONTROL_NO_PARTY_SIGN, $sent) && !$in($q::CONTROL_NO_OUR_COPY, $sent), 'новый черновик не попадает в выборки контроля');
    $service->markSent($sent, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_PAPER, 'files' => [$stand->token('sent.pdf')]]);
    $stand->check($in($q::CONTROL_SENT_UNSIGNED, $sent), '«Отправлены, не подписаны»: отправлен без подписей');
    $service->signOur($sent, $today);
    $stand->check($in($q::CONTROL_SENT_UNSIGNED, $sent) && $in($q::CONTROL_NO_PARTY_SIGN, $sent), '«Нет подписи контрагента»: подписан только нами');
    // Signed by both with the number of the ЭДО document as the confirmation: no signed copy in the files.
    $service->markSent($sent, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'doc-1']);
    $service->signParty($sent, $today);
    $stand->check(!$in($q::CONTROL_SENT_UNSIGNED, $sent) && !$in($q::CONTROL_NO_PARTY_SIGN, $sent) && $in($q::CONTROL_NO_OUR_COPY, $sent),
        '«Нет нашего экземпляра»: подписан обеими, файла с обеими подписями нет');
    $storageFileId = (int)$sent->attachFiles([$stand->token('both.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)[0]->storage_file_id;
    $stand->check(!$in($q::CONTROL_NO_OUR_COPY, $sent), 'с файлом «Подписан обеими сторонами» договор уходит из выборки');
    // The deadline to refuse the prolongation is `notice_days` before the end; the reminder starts `remind_days` before it.
    $prolonged = static fn(int $endInDays, array $more = []) => $stand->contract($more + $base + ['number' => 'К-П'.$endInDays.count($more), 'status' => CmsContract::STATUS_ACTIVE,
        'start_at' => $today - 300 * $day, 'end_at' => $today + $endInDays * $day, 'is_auto_prolong' => 1, 'prolong_months' => 12, 'notice_days' => 30, 'remind_days' => 10]);
    $stand->check($in($q::CONTROL_REFUSAL_SOON, $prolonged(35)), '«Срок отказа близко»: до крайнего срока отказа меньше remind_days');
    // Step Д1-11 (В8): the same condition as the daily job — without a positive period nothing is prolonged, nothing to refuse.
    $stand->check(!$in($q::CONTROL_REFUSAL_SOON, $prolonged(35, ['prolong_months' => null])) && !$in($q::CONTROL_REFUSAL_SOON, $prolonged(35, ['prolong_months' => null, 'comment' => 'x'])),
        '«Срок отказа близко»: автопродление без числа месяцев в выборку не попадает');
    $stand->check(!$in($q::CONTROL_REFUSAL_SOON, $prolonged(60)), 'срок отказа ещё далеко: не в выборке');
    $stand->check(!$in($q::CONTROL_REFUSAL_SOON, $prolonged(20)), 'срок отказа уже прошёл: не в выборке');
    $stand->check(!$in($q::CONTROL_REFUSAL_SOON, $prolonged(35, ['is_auto_prolong' => 0])), 'без автопродления отказываться не от чего: не в выборке');
    $stand->check(!$in('unknown', $sent), 'неизвестная выборка ничего не показывает');

    // 7b. The window of an action always posts an empty files field: it is a list, not a 500. A sending
    // needs a file (step Д1-6), the first signature does not.
    $noFile = $stand->contract($base + ['number' => 'К-Ф', 'text_file' => false]);
    $window = static function (CmsContract $contract, string $actionId, array $input = []) use ($today) {
        $form = new \skeeks\cms\contract\ContractActionForm(['contract' => $contract, 'action' => $actionId]);
        $form->load(['ContractAction' => $input + ['date' => (string)$today, 'method' => CmsContractSend::METHOD_PAPER, 'files' => '']]);

        return $form;
    };
    $form = $window($noFile, ContractService::ACTION_SENT);
    $stand->check($form->apply() === false && $form->files === [] && $form->getFirstError('files') === CmsContract::SENT_FILE_ERROR,
        'окно «Отметить отправку» без файла: ошибка у поля файла');
    // By mail and on paper a file is needed; through ЭДО — the operator (the number or a link is optional), or a file.
    foreach ([
        'почта' => [['method' => CmsContractSend::METHOD_EMAIL, 'edo_operator' => 'Диадок', 'edo_external_id' => 'doc-0'], CmsContract::SENT_FILE_ERROR],
        'бумага' => [['method' => CmsContractSend::METHOD_PAPER], CmsContract::SENT_FILE_ERROR],
        'ЭДО без оператора и номера' => [['method' => CmsContractSend::METHOD_EDO], CmsContract::SENT_EDO_ERROR],
        'ЭДО, «Другой» без названия' => [['method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'other', 'edo_external_id' => 'doc-0'], CmsContract::SENT_EDO_ERROR],
        'ЭДО без оператора' => [['method' => CmsContractSend::METHOD_EDO, 'edo_external_id' => 'doc-0'], CmsContract::SENT_EDO_ERROR],
    ] as $label => [$input, $expected]) {
        $refused = null;
        try {
            $service->markSent($noFile, ['sent_at' => $today] + $input);
        } catch (ContractException $e) {
            $refused = $e->getMessage();
        }
        $stand->check($refused === $expected, 'служба отклоняет отметку отправки без файла: '.$label);
    }
    $form = $window($noFile, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EDO, 'edo_external_id' => 'doc-0']);
    $stand->check($form->apply() === false && $form->getFirstError('edo_operator') === CmsContract::SENT_EDO_ERROR && !$form->hasErrors('files')
        && !$form->hasErrors('edo_external_id') && CmsContract::SENT_EDO_ERROR === 'Укажите оператора ЭДО.',
        'окно: ЭДО без оператора и без файла — одна ошибка у оператора');
    $form = $window($noFile, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'other', 'edo_operator_name' => '']);
    $stand->check($form->apply() === false && $form->getFirstError('edo_operator_name') === CmsContract::SENT_EDO_ERROR, 'окно: «Другой» без названия — ошибка у названия оператора');
    $stand->check($form->getAttributeLabel('edo_external_id') === 'Номер или ссылка на документ'
        && (new CmsContractSend())->getAttributeLabel('edo_external_id') === 'Номер или ссылка на документ', 'поле документа ЭДО называется «Номер или ссылка на документ»');
    // Step Д1-10, the addition: the number is optional — a sending through ЭДО with the operator alone is accepted.
    $edoBare = $stand->contract($base + ['number' => 'К-ЭДО-БЕЗ-НОМЕРА']);
    $form = $window($edoBare, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc']);
    $stand->check($form->apply() === true && $edoBare->getSends()->one()->edo_external_id === null && $edoBare->getSends()->one()->edo_operator === 'diadoc'
        && $edoBare->edoDocument() !== null && $edoBare->getSends()->one()->edoDocumentText === 'Контур.Диадок',
        'отправка через ЭДО с оператором без номера принимается: у договора есть его текст, подписанный экземпляр не нужен (Д1-15)');
    // A link is kept whole and is told apart from a number.
    $link = 'https://diadoc.kontur.ru/'.str_repeat('a', 700).'/Document/Show?letterId=1&documentId=2';
    $edoLink = $stand->contract($base + ['number' => 'К-ЭДО-ССЫЛКА']);
    $form = $window($edoLink, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'edo_external_id' => $link]);
    $ok = $form->apply();
    $linkSend = $edoLink->getSends()->one();
    $stand->check($ok === true && $linkSend->edo_external_id === $link && $linkSend->edoDocumentUrl === $link && $linkSend->edoDocumentText === 'Контур.Диадок, '.$link,
        'ссылка на документ сохраняется целиком ('.mb_strlen($link).' символов) и распознаётся как ссылка ('.json_encode($form->errors, JSON_UNESCAPED_UNICODE).')');
    $plain = new CmsContractSend(['edo_operator' => 'sbis', 'edo_external_id' => 'ABC-1']);
    $script = new CmsContractSend(['edo_operator' => 'sbis', 'edo_external_id' => 'javascript:alert(1)']);
    $stand->check($plain->edoDocumentUrl === null && $plain->edoDocumentText === 'СБИС (Saby) № ABC-1' || $plain->edoDocumentUrl === null && mb_strpos($plain->edoDocumentText, '№ ABC-1') !== false,
        'номер документа — текст, не ссылка');
    $stand->check($script->edoDocumentUrl === null, 'ссылкой считается только http и https');
    // Д1-15: the contract itself is in the CRM (its text); the signed copy lies at the operator and is not asked.
    $edoOnly = $stand->contract($base + ['number' => 'К-ЭДО']);
    $textId = (int)$edoOnly->defaultSentFileId();
    $form = $window($edoOnly, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'doc-5']);
    $stand->check($textId > 0 && $form->apply() === true, 'окно: отправка через ЭДО с оператором и номером принята — у договора есть его текст, новый файл не нужен');
    $edoOnly->refresh();
    $edoSend = $edoOnly->getSends()->one();
    $stand->check($edoOnly->sent_at && $edoOnly->snapshot_at && (int)$edoSend->storage_file_id === $textId
        && !$edoOnly->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH) && !$edoOnly->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SCAN)
        && $edoOnly->edoDocument() && $edoOnly->edoDocument()->edo_external_id === 'doc-5', 'отправка через ЭДО записана без подписанного экземпляра: сводка, снимок, документ у оператора, отправлен текст договора');
    $send = $service->markSent($edoOnly, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'СБИС', 'edo_external_id' => 'doc-6']);
    $stand->check((int)$send->storage_file_id === $textId, 'служба: ЭДО с номером принята, названным считается единственный файл договора');
    $send = $service->markSent($edoOnly, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL]);
    $stand->check((int)$send->storage_file_id === $textId, 'после отправки через ЭДО почта берёт тот же единственный файл договора');
    $noFile->refresh();
    $stand->check(!$noFile->sent_at && !$noFile->snapshot_at && !$noFile->getSends()->exists(), 'отказ ничего не записал: ни отправки, ни сводки, ни снимка');
    $form = $window($noFile, ContractService::ACTION_SENT, ['files' => [$token('sent.pdf')]]);
    $stand->check($form->apply() === true, 'окно «Отметить отправку» с файлом в окне: отметка принята');
    $noFile->refresh();
    $sentFileId = (int)$noFile->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SENT)[0];
    $stand->check((int)$noFile->getSends()->one()->storage_file_id === $sentFileId, 'файл окна записан с ролью «Отправленный» и назван в отправке');
    // With the only file of the contract nothing is chosen: the window and the service take it.
    $form = $window($noFile, ContractService::ACTION_SENT);
    $stand->check((int)$form->storage_file_id === $sentFileId && $form->apply() === true, 'с уже приложенным файлом отметка принята: единственный файл выбран сам');
    $send = $service->markSent($noFile, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_PAPER]);
    $stand->check((int)$send->storage_file_id === $sentFileId && (int)$noFile->getSends()->count() === 3, 'служба без названного файла берёт единственный файл договора');
    $form = $window($noFile, ContractService::ACTION_SIGN_OUR);
    $stand->check($form->apply() === true && $form->files === [], 'окно первой подписи без файла: отметка сохраняется');
    $noFile->refresh();
    $stand->check($noFile->status === CmsContract::STATUS_DRAFT && $noFile->sent_at && $noFile->signed_our_at && !$noFile->hasSignProof(),
        'первая подпись файла не требует; отправленный файл подписи не подтверждает');

    // Several files: the sent one is chosen, never guessed.
    $several = $stand->contract($base + ['number' => 'К-Н']);
    $severalIds = array_map(static fn($file) => (int)$file->storage_file_id, $several->attachFiles([$token('v1.docx'), $token('v2.docx')], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT));
    $form = $window($several, ContractService::ACTION_SENT);
    $stand->check($form->storage_file_id === null && $form->apply() === false && $form->getFirstError('files') === CmsContract::SENT_FILE_CHOOSE_ERROR,
        'несколько файлов и ни один не выбран: окно просит выбрать');
    $refused = null;
    try {
        $service->markSent($several, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL]);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $stand->check($refused === CmsContract::SENT_FILE_CHOOSE_ERROR && !$several->getSends()->exists(), 'служба при нескольких файлах без выбора отказывает');
    $form = $window($several, ContractService::ACTION_SENT, ['storage_file_id' => (string)$severalIds[1]]);
    $stand->check($form->apply() === true && (int)$several->getSends()->one()->storage_file_id === $severalIds[1], 'выбранный файл из нескольких: отметка принята');

    // 7b-2. «Прикрепить файл» of the card (step Д1-6): the right of editing, the role, a feed entry.
    $attachTo = $stand->contract($base + ['number' => 'К-Пр', 'text_file' => false]);
    $attach = static function (CmsContract $contract, array $input) {
        $form = new \skeeks\cms\contract\ContractActionForm(['contract' => $contract, 'action' => ContractService::ACTION_ATTACH]);
        $form->load(['ContractAction' => $input]);

        return $form;
    };
    $form = $attach($attachTo, ['files' => '']);
    $stand->check($form->apply() === false && $form->hasErrors('files'), 'прикрепление без файла: ошибка у поля файла');
    $form = $attach($attachTo, ['files' => [$token('project.docx')]]);
    $stand->check($form->apply() === true && count($attachTo->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT)) === 1, 'прикрепление из карточки: роль по умолчанию — «Проект»');
    // Step Д1-11 (Б3): a role never comes from a request — a file attached as «scan» would confirm the signatures.
    $form = $attach($attachTo, ['files' => [$token('scan.pdf')], 'role' => \skeeks\cms\models\CmsContractFile::ROLE_SCAN]);
    $stand->check($form->apply() === true && !$attachTo->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SCAN)
        && count($attachTo->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT)) === 2 && !CmsContract::findOne((int)$attachTo->id)->hasSignProof(),
        'окно «Прикрепить файл» с ролью «Скан» в запросе: роль не принята, файл — текст договора, подтверждением не стал');
    $refusedRole = [];
    foreach ([\skeeks\cms\models\CmsContractFile::ROLE_SCAN, \skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH, \skeeks\cms\models\CmsContractFile::ROLE_SIGNED_OUR, 'made-up'] as $role) {
        try {
            $service->attach($attachTo, [$token('x.pdf')], $role);
            $refusedRole[] = $role;
        } catch (ContractException $e) {
        }
    }
    $stand->check($refusedRole === [] && count($attachTo->getContractFiles()->all()) === 2, 'служба: «Прикрепить файл» не даёт роли подписанного экземпляра и неизвестной роли');
    $stand->check((int)CmsLog::find()->andWhere(['log_type' => \skeeks\cms\contract\ContractFeed::TYPE_FILE, 'sub_model_id' => $attachTo->id])->count() === 2,
        'каждое прикрепление — запись ленты «К договору прикреплён файл»');
    $stand->check($service->can(ContractService::ACTION_ATTACH, $attachTo) === $service->can(ContractService::ACTION_UPDATE, $attachTo), 'право прикрепления — как на правку договора');
    $closed = $stand->contract($base + ['number' => 'К-Р', 'text_file' => false]);
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_TERMINATED, 'terminated_at' => $today], ['id' => $closed->id])->execute();
    $closed = CmsContract::findOne($closed->id);
    $refused = null;
    try {
        $service->attach($closed, [$token('late.pdf')]);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $stand->check($refused !== null && !$service->can(ContractService::ACTION_ATTACH, $closed) && !$closed->getContractFiles()->exists(), 'к расторгнутому договору файл из карточки не прикрепляется');

    // 4b. Both signatures only with a confirmation (owner's decision 10.12.2026): a file «Подписан
    // обеими» or «Скан», or a sending through ЭДО with the number of the document.
    $proofError = CmsContract::SIGN_PROOF_ERROR;
    $form = $window($noFile, ContractService::ACTION_SIGN_PARTY);
    $stand->check($form->apply() === false && $form->getFirstError('files') === CmsContract::SIGN_PROOF_WINDOW_ERROR && count($form->getErrors()) === 1
        && $form->needsProof(), 'окно второй подписи без подтверждения: одна короткая ошибка у поля файлов');
    $form = $window($noFile, ContractService::ACTION_SIGN_PARTY, ['proof' => 'edo', 'edo_external_id' => 'doc-1']);
    $stand->check($form->apply() === false && $form->getFirstError('edo_operator') === CmsContract::SIGN_PROOF_EDO_ERROR && count($form->getErrors()) === 1
        && CmsContract::SIGN_PROOF_EDO_ERROR === 'Укажите оператора ЭДО.',
        'окно второй подписи, подтверждение ЭДО без оператора: одна ошибка у оператора — «Укажите оператора ЭДО.»');
    $form = $window($noFile, ContractService::ACTION_SIGN_PARTY, ['proof' => 'edo', 'edo_operator' => 'other', 'edo_operator_name' => '']);
    $stand->check($form->apply() === false && $form->getFirstError('edo_operator_name') === CmsContract::SIGN_PROOF_EDO_ERROR && count($form->getErrors()) === 1,
        'окно второй подписи, «Другой» без названия: отказ, ошибка у названия оператора');
    $refused = null;
    try {
        $service->signParty($noFile, $today, [], ['edo_operator' => '', 'edo_external_id' => 'doc-1']);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $noFile->refresh();
    $stand->check($refused === CmsContract::SIGN_PROOF_EDO_ERROR && !$noFile->signed_party_at && !$noFile->edoDocument(), 'служба: подтверждение ЭДО без оператора отклоняется, отправка не записана');

    // The confirmation by ЭДО given in the window of the second signature: the sending and the signature in one transaction.
    foreach ([[ContractService::ACTION_SIGN_OUR, ContractService::ACTION_SIGN_PARTY], [ContractService::ACTION_SIGN_PARTY, ContractService::ACTION_SIGN_OUR]] as $n => [$first, $second]) {
        $byWindow = $stand->contract($base + ['number' => 'К-ЭП'.$n]);
        $window($byWindow, $first)->apply();
        $byWindow->refresh();
        $sendsBefore = (int)$byWindow->getSends()->count();
        $form = $window($byWindow, $second, ['proof' => 'edo', 'edo_operator' => 'Контур', 'edo_external_id' => 'sign-'.$n]);
        $ok = $form->apply();
        $byWindow->refresh();
        $edoSend = $byWindow->edoDocument();
        $stand->check($ok === true && $byWindow->status === CmsContract::STATUS_ACTIVE && $sendsBefore === 0 && (int)$byWindow->getSends()->count() === 1
            && $edoSend && $edoSend->edo_operator === \skeeks\cms\edo\EdoOperators::DIADOC && $edoSend->edoOperatorName === 'Контур.Диадок'
            && $edoSend->edo_external_id === 'sign-'.$n && (int)$edoSend->sent_at === $today
            && (int)$byWindow->sent_at === $today && $byWindow->send_method === CmsContractSend::METHOD_EDO && $byWindow->snapshot_at
            && $byWindow->hasSignProof() && !$byWindow->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH) && !$byWindow->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SCAN),
            'вторая подпись «'.$second.'» с ЭДО в окне: договор действует, отправка через ЭДО записана, подписанного экземпляра нет (у договора — его текст)');
        $stand->check((int)CmsLog::find()->andWhere(['log_type' => \skeeks\cms\contract\ContractFeed::TYPE_SENT, 'sub_model_id' => $byWindow->id])->count() === 1,
            'и в ленте есть запись «Отправлен»');
    }
    // The ЭДО fields of the window are not used when no confirmation is asked (the first signature).
    $firstOnly = $stand->contract($base + ['number' => 'К-ЭП-1']);
    $form = $window($firstOnly, ContractService::ACTION_SIGN_OUR, ['proof' => 'edo', 'edo_operator' => 'Контур', 'edo_external_id' => 'x']);
    $stand->check($form->apply() === true && !$firstOnly->getSends()->exists(), 'первая подпись: поля ЭДО окна отправку не записывают');
    $form = $window($noFile, ContractService::ACTION_SIGN_PARTY);
    $refused = null;
    try {
        $service->signParty($noFile, $today);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $noFile->refresh();
    $stand->check($refused === $proofError && !$noFile->signed_party_at && $noFile->status === CmsContract::STATUS_DRAFT,
        'служба отклоняет вторую подпись без подтверждения тем же текстом, договор не изменён');
    $direct = CmsContract::findOne((int)$noFile->id);
    $direct->signed_party_at = $today;
    $stand->check(!$direct->validate() && $direct->getFirstError('newFiles') === $proofError, 'модель: вторая отметка подписи без подтверждения не проходит проверку');

    // An ЭДО sending that names the operator is the confirmation; the number or a link is optional (owner's decision 11.12.2026).
    $service->markSent($noFile, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок']);
    $stand->check(CmsContract::findOne((int)$noFile->id)->hasSignProof() && $window($noFile, ContractService::ACTION_SIGN_PARTY)->needsProof() === false,
        'отправка через ЭДО с оператором без номера документа — подтверждение');
    $stand->check($window($noFile, ContractService::ACTION_SIGN_PARTY)->apply() === true, 'вторая подпись без файла при отправке через ЭДО с оператором, без номера');
    $noFile->refresh();
    $stand->check($noFile->status === CmsContract::STATUS_ACTIVE && !$noFile->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)
        && !$noFile->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SCAN), 'договор подписан обеими по отправке через ЭДО, подписанного экземпляра и скана нет');

    // The file of the window itself is the confirmation, whichever signature is the second.
    foreach ([[ContractService::ACTION_SIGN_OUR, ContractService::ACTION_SIGN_PARTY], [ContractService::ACTION_SIGN_PARTY, ContractService::ACTION_SIGN_OUR]] as $n => [$first, $second]) {
        $both = $stand->contract($base + ['number' => 'К-П'.$n]);
        $window($both, $first)->apply();
        $both->refresh();
        $ok = $window($both, $second, ['files' => [$token('both.pdf')]])->apply();
        $both->refresh();
        $stand->check($ok === true && $both->status === CmsContract::STATUS_ACTIVE && $both->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH),
            'вторая подпись «'.$second.'» с файлом окна: договор действует, файл «Подписан обеими»');
    }
    // A scan attached with the first signature of the other side confirms ours.
    $scanFirst = $stand->contract($base + ['number' => 'К-С']);
    $service->signParty($scanFirst, $today, [$token('scan.pdf')]);
    $scanFirst->refresh();
    $service->signOur($scanFirst, $today);
    $scanFirst->refresh();
    $stand->check($scanFirst->status === CmsContract::STATUS_ACTIVE && $scanFirst->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SCAN), 'скан, приложенный к первой подписи контрагента, подтверждает вторую');
    // A project or our copy is not a confirmation.
    $draftOnly = $stand->contract($base + ['number' => 'К-Ч']);
    $draftOnly->load(['CmsContract' => ['newFiles' => [$token('project.docx')]]]);
    $draftOnly->save();
    $service->signOur($draftOnly, $today, [$token('our.pdf')]);
    $draftOnly->refresh();
    $stand->check($window($draftOnly, ContractService::ACTION_SIGN_PARTY)->validate() === false, 'проект и экземпляр, подписанный только нами, подтверждением не считаются');

    // The form: an old contract entered as active at once, a child document too — one request with the file.
    $typeId = (int)$stand->type()->id;
    $enter = static function (array $input) use ($base, $typeId): CmsContract {
        $model = new CmsContract();
        $model->load(['CmsContract' => $input + ['cms_contract_type_id' => $typeId, 'cms_company_id' => $base['cms_company_id'], 'status' => CmsContract::STATUS_ACTIVE]]);

        return $model;
    };
    $old = $enter(['number' => 'СТ-1', 'newFiles' => '']);
    $stand->check(!$old->save() && $old->getFirstError('newFiles') === $proofError, 'форма: сразу действующий договор без файла не сохраняется, текст тот же');
    // The kind of a file is set by what is being done (step Д1-7): a file of a contract entered as active is its signed copy.
    $old = $enter(['number' => 'СТ-2', 'newFiles' => [$token('other.pdf')], 'newFilesOther' => '1']);
    $stand->check(!$old->save() && $old->getFirstError('newFiles') === $proofError, 'форма: файл с галочкой «Это не текст договора» подтверждением не считается');
    $old = $enter(['number' => 'СТ-2', 'newFiles' => [$token('signed.pdf')]]);
    $stand->check($old->save() && $old->status === CmsContract::STATUS_ACTIVE && count($old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)) === 1,
        'форма: файл договора, внесённого сразу действующим, сохраняется подписанным экземпляром без выбора вида');
    $old->load(['CmsContract' => ['newFiles' => [$token('text.docx')]]]);
    $stand->check($old->save() && count($old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT)) === 1 && count($old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)) === 1,
        'обычная загрузка формой у действующего договора — текст договора');
    $old = $enter(['number' => 'СТ-3', 'newFiles' => [$token('scan.pdf')], 'newFilesRole' => \skeeks\cms\models\CmsContractFile::ROLE_SCAN]);
    $stand->check($old->save() && $old->status === CmsContract::STATUS_ACTIVE && !$old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SCAN)
        && count($old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)) === 1,
        'форма: действующий договор с файлом сохраняется одним запросом; роль из запроса не принята — файл подписанный экземпляр ('.json_encode($old->errors, JSON_UNESCAPED_UNICODE).')');
    foreach (array_keys(CmsContract::childKinds()) as $kind) {
        $child = $enter(['number' => 'СТ-'.$kind, 'parent_id' => $old->id, 'child_kind' => $kind, 'newFiles' => '']);
        $refusedChild = !$child->save() && $child->getFirstError('newFiles') === $proofError;
        $child = $enter(['number' => 'СТ-'.$kind, 'parent_id' => $old->id, 'child_kind' => $kind, 'newFiles' => [$token('child.pdf')],
            'newFilesRole' => \skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH]);
        $stand->check($refusedChild && $child->save(), 'дочерний документ «'.$kind.'»: то же правило ('.json_encode($child->errors, JSON_UNESCAPED_UNICODE).')');
    }
    // The last confirming file of a signed contract stays: not removed; a form never gives a file another role (Б3).
    $scanId = $old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)[0];
    $keepError = CmsContract::SIGN_PROOF_KEEP_ERROR;
    $old->load(['CmsContract' => ['newFiles' => '', 'fileRoles' => [$scanId => CmsContract::FILE_DELETE]]]);
    $stand->check(!$old->save() && $old->getFirstError('newFiles') === $keepError && $old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH) === [$scanId],
        'последний подтверждающий файл действующего договора нельзя удалить');
    foreach ([\skeeks\cms\models\CmsContractFile::ROLE_OTHER, \skeeks\cms\models\CmsContractFile::ROLE_SCAN, \skeeks\cms\models\CmsContractFile::ROLE_DRAFT] as $role) {
        $old->load(['CmsContract' => ['newFiles' => '', 'fileRoles' => [$scanId => $role]]]);
        $stand->check($old->save() && $old->fileRoles === null && $old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH) === [$scanId],
            'форма не меняет роль прикреплённого файла (в запросе «'.$role.'»)');
    }
    // A new copy sent by the form with a role is the text of the contract: it does not let the old copy go.
    $old->load(['CmsContract' => ['newFiles' => [$token('new-scan.pdf')], 'newFilesRole' => \skeeks\cms\models\CmsContractFile::ROLE_SCAN, 'fileRoles' => [$scanId => CmsContract::FILE_DELETE]]]);
    $stand->check(!$old->save() && $old->getFirstError('newFiles') === $keepError && $old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH) === [$scanId],
        'форма: новый файл с ролью «Скан» в запросе подтверждением не считается — прежний экземпляр не удаляется');
    $old = CmsContract::findOne((int)$old->id);
    // The lawful way: «Подписанный экземпляр» of the card, then the old copy is removed.
    $service->attachSigned($old, [$token('new-signed.pdf')]);
    $old->load(['CmsContract' => ['newFiles' => '', 'fileRoles' => [$scanId => CmsContract::FILE_DELETE]]]);
    $stand->check($old->save() && count($old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)) === 1 && $old->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH) !== [$scanId]
        && $old->hasSignProof(), 'замена экземпляра: новый — кнопкой «Подписанный экземпляр», прежний после этого удаляется формой');
    // The whole attack of Б3: a project turned into a confirmation by the form, then both signatures without a copy.
    $attack = $stand->contract($base + ['number' => 'К-РОЛЬ', 'text_file' => false]);
    $projectId = (int)$attack->attachFiles([$token('project.docx')], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
    $attack->load(['CmsContract' => ['newFiles' => [$token('more.docx')], 'newFilesRole' => \skeeks\cms\models\CmsContractFile::ROLE_SCAN,
        'fileRoles' => [$projectId => \skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH]]]);
    $stand->check($attack->save() && $attack->newFilesRole === \skeeks\cms\models\CmsContractFile::ROLE_DRAFT
        && count($attack->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT)) === 2 && !$attack->hasSignProof(),
        'форма с ролями в запросе: проект остался проектом, новый файл — текст договора, подтверждения нет');
    $service->signOur($attack, $today);
    $refused = null;
    try {
        $service->signParty(CmsContract::findOne((int)$attack->id), $today);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $stand->check($refused === CmsContract::SIGN_PROOF_ERROR && CmsContract::findOne((int)$attack->id)->status === CmsContract::STATUS_DRAFT,
        'после такой формы вторая подпись без экземпляра и ЭДО отклоняется: договор остаётся черновиком');
    // With an ЭДО number the files are free; a contract without any confirmation (entered before the rule) is edited freely.
    $byEdo = CmsContract::findOne((int)$noFile->id);
    $edoScan = $byEdo->attachFiles([$token('edo-scan.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_SCAN)[0];
    $byEdo->load(['CmsContract' => ['newFiles' => '', 'fileRoles' => [(int)$edoScan->storage_file_id => CmsContract::FILE_DELETE]]]);
    $stand->check($byEdo->save() && !$byEdo->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SCAN), 'при отправке через ЭДО с номером скан можно удалить');
    $legacy = $stand->contract($base + ['number' => 'СТ-Л', 'status' => CmsContract::STATUS_ACTIVE]);
    $other = $legacy->attachFiles([$token('other.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_OTHER)[0];
    $legacy->load(['CmsContract' => ['newFiles' => '', 'fileRoles' => [(int)$other->storage_file_id => CmsContract::FILE_DELETE]]]);
    $stand->check($legacy->save(), 'договор без подтверждения (внесён до правила): прочие файлы удаляются свободно');

    $plain = $enter(['number' => 'СТ-4', 'status' => CmsContract::STATUS_DRAFT, 'newFiles' => '']);
    $stand->check($plain->save(), 'черновик файла не требует');
    $plain->load(['CmsContract' => ['subject' => 'правка без подписей', 'newFiles' => '']]);
    $stand->check($plain->save() && $old->load(['CmsContract' => ['subject' => 'правка действующего', 'newFiles' => '']]) && $old->save(),
        'обычная правка договора подтверждения не спрашивает');

    // 7c. Files of the form: an attached file is removed, its role is never changed (Б3); foreign files are not touched.
    $db->createCommand()->insert('{{%cms_contract_file}}', ['cms_contract_id' => $noFile->id, 'storage_file_id' => $storageFileId, 'role' => \skeeks\cms\models\CmsContractFile::ROLE_OTHER])->execute();
    $noFile->load(['CmsContract' => ['newFiles' => '', 'fileRoles' => [$storageFileId => \skeeks\cms\models\CmsContractFile::ROLE_SCAN]]]);
    $stand->check($noFile->save() && !$noFile->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SCAN) && in_array($storageFileId, $noFile->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_OTHER), true),
        'форма не превращает файл «Другое» в скан: роль из запроса отброшена');
    $noFile->load(['CmsContract' => ['fileRoles' => [$storageFileId => 'нет такой роли']]]);
    $stand->check($noFile->save() && in_array($storageFileId, $noFile->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_OTHER), true), 'неизвестная роль не применяется');
    $stand->check(!in_array('newFilesRole', $noFile->safeAttributes(), true) && CmsContract::fileRemovals([5 => 'scan', 6 => CmsContract::FILE_DELETE, 'x' => CmsContract::FILE_DELETE, 7 => '']) === [6 => CmsContract::FILE_DELETE],
        'newFilesRole из запроса не заполняется; из команд по файлам принимается только удаление');
    $foreignRows = (int)(new yii\db\Query())->from('{{%cms_contract_file}}')->where(['cms_contract_id' => $sent->id])->count('*', $db);
    $lonelyFile = $stand->contract($base + ['number' => 'К-Ф2', 'text_file' => false]);
    $lonelyFile->load(['CmsContract' => ['fileRoles' => [$storageFileId => CmsContract::FILE_DELETE]]]);
    $stand->check($lonelyFile->save() && (int)(new yii\db\Query())->from('{{%cms_contract_file}}')->where(['cms_contract_id' => $sent->id])->count('*', $db) === $foreignRows
        && (new yii\db\Query())->from('{{%cms_storage_file}}')->where(['id' => $storageFileId])->exists($db), 'файл другого договора формой не удалить');

    // 7d. Files without a chosen kind (step Д1-7): the action sets the role, a person sees the kind.
    foreach ([\skeeks\cms\models\CmsContractFile::ROLE_DRAFT => 'Договор', \skeeks\cms\models\CmsContractFile::ROLE_SENT => 'Договор', \skeeks\cms\models\CmsContractFile::ROLE_SIGNED_OUR => 'Подписанный экземпляр (только нами)',
                 \skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH => 'Подписанный экземпляр', \skeeks\cms\models\CmsContractFile::ROLE_SCAN => 'Подписанный экземпляр', \skeeks\cms\models\CmsContractFile::ROLE_OTHER => 'Другое', 'made-up' => 'Другое'] as $role => $caption) {
        $stand->check(\skeeks\cms\models\CmsContractFile::kindName($role) === $caption, 'подпись файла для роли «'.$role.'» — «'.$caption.'»');
    }
    $kinds = $stand->contract($base + ['number' => 'К-В', 'text_file' => false]);
    $kinds->load(['CmsContract' => ['newFiles' => [$token('text.docx')]]]);
    $stand->check($kinds->save() && count($kinds->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT)) === 1, 'загрузка формой без роли — текст договора');
    $kinds->load(['CmsContract' => ['newFiles' => [$token('letter.pdf')], 'newFilesOther' => '1']]);
    $stand->check($kinds->save() && count($kinds->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_OTHER)) === 1 && count($kinds->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT)) === 1, 'галочка «Это не текст договора» — «Другое»');
    $kinds->load(['CmsContract' => ['newFiles' => [$token('text2.docx')]]]);
    $stand->check($kinds->save() && count($kinds->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT)) === 2 && count($kinds->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_OTHER)) === 1, 'галочка не остаётся на следующую загрузку того же объекта');
    $stand->check(array_keys($kinds->filesByKind) === ['Договор', 'Другое'] && count($kinds->filesByKind['Договор']) === 2, 'карточка группирует файлы по виду: «Договор», «Другое»');
    // «Другое» is not what is sent: it is neither taken by default nor counted as «несколько файлов».
    $otherOnly = $stand->contract($base + ['number' => 'К-Д', 'text_file' => false]);
    $form = $attach($otherOnly, ['files' => [$token('power.pdf')], 'other' => '1']);
    $stand->check($form->apply() === true && count($otherOnly->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_OTHER)) === 1, 'окно «Прикрепить файл» с галочкой — «Другое»');
    $form = $window($otherOnly, ContractService::ACTION_SENT);
    $stand->check($otherOnly->defaultSentFileId() === null && $form->contractFileOptions() === [] && $form->apply() === false
        && $form->getFirstError('files') === CmsContract::SENT_FILE_ERROR, 'файл «Другое» при отметке отправки не подставляется: нужен текст договора');
    $form = $attach($otherOnly, ['files' => [$token('text.docx')]]);
    $form->apply();
    $stand->check($otherOnly->defaultSentFileId() === $otherOnly->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT)[0] && $window($otherOnly, ContractService::ACTION_SENT)->apply() === true,
        'с текстом договора рядом с «Другим» отправка берёт текст договора');
    // A signed copy comes from an action: the windows of the signatures, and «Подписанный экземпляр» once both have signed.
    $stand->check(!$service->can(ContractService::ACTION_ATTACH_SIGNED, $otherOnly), 'у черновика кнопки «Подписанный экземпляр» нет: экземпляр прикладывается при отметке подписи');
    $window($otherOnly, ContractService::ACTION_SIGN_OUR, ['files' => [$token('our.pdf')]])->apply();
    $stand->check(\skeeks\cms\models\CmsContractFile::kindOf($otherOnly->getContractFiles()->andWhere(['role' => \skeeks\cms\models\CmsContractFile::ROLE_SIGNED_OUR])->one()->role) === \skeeks\cms\models\CmsContractFile::KIND_SIGNED, 'файл окна подписи — подписанный экземпляр');
    $signedActive = $stand->contract($base + ['number' => 'К-ПЭ', 'status' => CmsContract::STATUS_ACTIVE]);
    $form = new \skeeks\cms\contract\ContractActionForm(['contract' => $signedActive, 'action' => ContractService::ACTION_ATTACH_SIGNED]);
    $form->load(['ContractAction' => ['files' => [$token('both.pdf')]]]);
    $stand->check($service->can(ContractService::ACTION_ATTACH_SIGNED, $signedActive) && $form->apply() === true && count($signedActive->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)) === 1
        && $signedActive->hasSignProof(), 'кнопка «Подписанный экземпляр» действующего договора: файл — подписанный обеими, подтверждение есть');
    $refused = null;
    try {
        $service->attachSigned($otherOnly, [$token('x.pdf')]);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $stand->check($refused !== null, 'служба: подписанный экземпляр черновику отдельной кнопкой не прикладывается ('.$refused.')');
    // The removal button of the form writes the mark FILE_DELETE; the rule of the last confirmation still answers.
    $signedId = $signedActive->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)[0];
    $signedActive->load(['CmsContract' => ['newFiles' => '', 'fileRoles' => [$signedId => CmsContract::FILE_DELETE]]]);
    $stand->check(!$signedActive->save() && $signedActive->getFirstError('newFiles') === CmsContract::SIGN_PROOF_KEEP_ERROR, 'удаление кнопкой: последний подписанный экземпляр действующего договора не удаляется');
    $textId = $kinds->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_OTHER)[0];
    $kinds->load(['CmsContract' => ['newFiles' => '', 'fileRoles' => [$textId => CmsContract::FILE_DELETE, $kinds->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT)[0] => '']]]);
    $stand->check($kinds->save() && !$kinds->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_OTHER) && count($kinds->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_DRAFT)) === 2, 'удаление кнопкой: отмеченный файл удалён, файл с пустой отметкой остался');

    // 7e. Through ЭДО the sending and our signature are one action (step Д1-8).
    $feed = static fn(CmsContract $contract, string $type): int => (int)CmsLog::find()->andWhere(['log_type' => $type, 'sub_model_id' => $contract->id])->count();
    $sentType = \skeeks\cms\contract\ContractFeed::TYPE_SENT;
    $ourType = \skeeks\cms\contract\ContractFeed::TYPE_SIGNED_OUR;
    $edoInput = ['method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'one-1'];
    $oneStep = $stand->contract($base + ['number' => 'К-ОШ']);
    $form = $window($oneStep, ContractService::ACTION_SENT, $edoInput + ['sign_our' => '1']);
    $stand->check($form->canSignWithSend() && $form->signsWithSend() && $form->apply() === true, 'окно: ЭДО с галочкой «Подписан нами при отправке» принято');
    $oneStep->refresh();
    $stand->check((int)$oneStep->sent_at === $today && (int)$oneStep->signed_our_at === $today && !$oneStep->signed_party_at && $oneStep->status === CmsContract::STATUS_DRAFT
        && $oneStep->snapshot_at && (int)$oneStep->getSends()->count() === 1 && !$oneStep->getContractFiles()->andWhere(['role' => \skeeks\cms\models\CmsContractFile::SIGNED_ROLES])->exists(),
        'отправка и наша подпись записаны вместе датой отправки, подписанный файл не потребовался, стороны зафиксированы');
    $stand->check($feed($oneStep, $sentType) === 1 && $feed($oneStep, $ourType) === 1, 'в ленте две обычные записи: «Отправлен» и «Подписан нами»');
    // We have signed already: the mark does nothing, only the sending is written.
    $form = $window($oneStep, ContractService::ACTION_SENT, ['edo_external_id' => 'one-2'] + $edoInput + ['sign_our' => '1']);
    $stand->check(!$form->canSignWithSend() && !$form->signsWithSend() && $form->apply() === true && (int)$oneStep->getSends()->count() === 2
        && $feed($oneStep, $ourType) === 1, 'уже подписан нами: галочка ничего не делает, второй записи о подписи нет');
    $service->markSent($oneStep, ['sent_at' => $today, 'sign_our' => true] + $edoInput);
    $stand->check($feed($oneStep, $ourType) === 1 && (int)$oneStep->getSends()->count() === 3, 'служба с sign_our у подписанного нами договора пишет только отправку');
    // Without the mark — only the sending.
    $onlySent = $stand->contract($base + ['number' => 'К-ОШ2']);
    $form = $window($onlySent, ContractService::ACTION_SENT, $edoInput + ['sign_our' => '0']);
    $form->apply();
    $onlySent->refresh();
    $stand->check($onlySent->sent_at && !$onlySent->signed_our_at && $feed($onlySent, $ourType) === 0, 'ЭДО без галочки: только отправка');
    $plainForm = new \skeeks\cms\contract\ContractActionForm(['contract' => $onlySent, 'action' => ContractService::ACTION_SENT]);
    $stand->check(!$plainForm->sign_our, 'сама форма галочку не включает (её включает окно карточки): вызов без параметра не подписывает');
    // Another method does not take the mark: the window ignores it, the service refuses.
    $byMail = $stand->contract($base + ['number' => 'К-ОШ3']);
    $form = $window($byMail, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EMAIL, 'sign_our' => '1', 'files' => [$token('mail.pdf')]]);
    $stand->check(!$form->signsWithSend() && $form->apply() === true, 'окно: почта с оставшейся галочкой — принята как обычная отправка');
    $byMail->refresh();
    $stand->check($byMail->sent_at && !$byMail->signed_our_at, 'и наша подпись при почте не отмечена');
    foreach ([CmsContractSend::METHOD_EMAIL, CmsContractSend::METHOD_PAPER] as $method) {
        $paper = $stand->contract($base + ['number' => 'К-ОШ4-'.$method]);
        $refused = null;
        try {
            $service->markSent($paper, ['sent_at' => $today, 'method' => $method, 'sign_our' => true, 'files' => [$token('paper.pdf')]]);
        } catch (ContractException $e) {
            $refused = $e->getMessage();
        }
        $paper->refresh();
        $stand->check($refused === CmsContract::SIGN_WITH_SEND_ERROR && !$paper->sent_at && !$paper->signed_our_at && !$paper->getSends()->exists(),
            'служба: подпись вместе с отправкой при способе «'.$method.'» — отказ, ничего не записано');
    }
    // The other side signed earlier: our signature with the sending is the second one — the ЭДО document confirms it.
    $partyFirst = $stand->contract($base + ['number' => 'К-ОШ5']);
    $service->signParty($partyFirst, $today - $day);
    $partyFirst->refresh();
    $form = $window($partyFirst, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EDO, 'sign_our' => '1', 'files' => [$token('edo.pdf')]]);
    $stand->check($form->apply() === false && $form->getFirstError('edo_operator') === CmsContract::SIGN_PROOF_EDO_ERROR,
        'контрагент подписал раньше, ЭДО без оператора: вторая подпись без подтверждения не отмечается, ошибка у оператора');
    $refused = null;
    try {
        $service->markSent($partyFirst, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'sign_our' => true, 'files' => [$token('edo2.pdf')]]);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $partyFirst->refresh();
    $stand->check($refused === CmsContract::SENT_EDO_ERROR && !$partyFirst->sent_at && !$partyFirst->signed_our_at && !$partyFirst->getSends()->exists()
        && !$partyFirst->getContractFiles()->andWhere(['role' => \skeeks\cms\models\CmsContractFile::SIGNED_ROLES])->exists(), 'служба: то же — отказ, и отправка не осталась записанной (одна транзакция)');
    $form = $window($partyFirst, ContractService::ACTION_SENT, $edoInput + ['sign_our' => '1']);
    $ok = $form->apply();
    $partyFirst->refresh();
    $stand->check($ok === true && $partyFirst->status === CmsContract::STATUS_ACTIVE && (int)$partyFirst->signed_our_at === $today && $partyFirst->hasSignProof()
        && (int)$partyFirst->start_at === $today, 'контрагент подписал раньше, ЭДО с номером: договор становится действующим');
    // No right to mark our signature: a refusal, nothing is written.
    $noRight = $stand->contract($base + ['number' => 'К-ОШ6']);
    $realService = Yii::$container->getDefinitions()[ContractService::class] ?? null;
    Yii::$container->set(ContractService::class, static fn() => new class extends ContractService {
        public function denyReason(string $action, CmsContract $contract, $user = null): ?string
        {
            return $action === self::ACTION_SIGN_OUR ? 'Нет права отмечать нашу подпись.' : parent::denyReason($action, $contract, $user);
        }
    });
    try {
        $form = $window($noRight, ContractService::ACTION_SENT, $edoInput + ['sign_our' => '1']);
        $stand->check(!$form->canSignWithSend() && $form->apply() === false && $form->getFirstError('sign_our') === 'Нет права отмечать нашу подпись.',
            'нет права на нашу подпись: окно галочку не предлагает и присланную отклоняет');
        $refused = null;
        try {
            ContractService::instance()->markSent($noRight, ['sent_at' => $today, 'sign_our' => true] + $edoInput);
        } catch (ContractException $e) {
            $refused = $e->getMessage();
        }
        $noRight->refresh();
        $stand->check($refused === 'Нет права отмечать нашу подпись.' && !$noRight->sent_at && !$noRight->signed_our_at && !$noRight->getSends()->exists(),
            'служба без права на подпись: отказ, ни отправки, ни подписи');
        $stand->check($window($noRight, ContractService::ACTION_SENT, $edoInput)->apply() === true, 'без галочки отправка тем же сотрудником принимается');
    } finally {
        if ($realService) {
            Yii::$container->set(ContractService::class, $realService);
        } else {
            Yii::$container->clear(ContractService::class);
        }
    }
    $stand->check(get_class(ContractService::instance()) === ContractService::class, 'служба возвращена');

    // 7f. The requisites of the sides (step Д1-8, the addition): the only ones are put by themselves, several are
    // chosen, without them a draft is saved but nothing is sent or signed.
    $typeId7f = (int)$stand->type()->id;
    $formContract = static function (\skeeks\cms\models\CmsCompany $company, array $input = []) use ($typeId7f): CmsContract {
        $model = new CmsContract();
        $model->load(['CmsContract' => $input + ['cms_contract_type_id' => $typeId7f, 'cms_company_id' => $company->id]]);

        return $model;
    };
    $oneCompany = $stand->company('одни реквизиты');
    $only = $stand->contractor(['name' => 'ООО «Единственные»'], $oneCompany);
    $model = $formContract($oneCompany, ['number' => 'Р-1']);
    $stand->check($model->save() && (int)$model->contractor_id === (int)$only->id && (int)$model->our_contractor_id > 0,
        'одни реквизиты у стороны подставляются сами, наши — по умолчанию ('.json_encode($model->errors, JSON_UNESCAPED_UNICODE).')');
    $second = $stand->contractor(['name' => 'ООО «Вторые»'], $oneCompany);
    $model = $formContract($oneCompany, ['number' => 'Р-2']);
    $stand->check(!$model->save() && $model->getFirstError('contractor_id') === CmsContract::REQUISITES_CHOOSE_ERROR, 'несколько реквизитов без выбора: форма не сохраняет, ошибка у поля');
    $model = $formContract($oneCompany, ['number' => 'Р-2', 'contractor_id' => (string)$second->id]);
    $stand->check($model->save() && (int)$model->contractor_id === (int)$second->id, 'несколько реквизитов с выбором: сохраняется');

    $bare = $stand->company('без реквизитов');
    $model = $formContract($bare, ['number' => 'Р-3']);
    $stand->check($model->save() && !$model->contractor_id && $model->requisitesError() === CmsContract::REQUISITES_PARTY_ERROR, 'у стороны нет реквизитов: черновик сохраняется, договор знает, чего не хватает');
    $noReq = CmsContract::findOne((int)$model->id);
    $noReq->attachFiles([$token('text.docx')], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT);
    foreach (['отправка' => fn() => $service->markSent($noReq, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL]),
                 'отправка через ЭДО с подписью' => fn() => $service->markSent($noReq, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'r-1', 'sign_our' => true]),
                 'подпись наша' => fn() => $service->signOur($noReq, $today),
                 'подпись контрагента' => fn() => $service->signParty($noReq, $today, [$token('scan.pdf')])] as $label => $mark) {
        $refused = null;
        try {
            $mark();
        } catch (ContractException $e) {
            $refused = $e->getMessage();
        }
        $stand->check($refused === CmsContract::REQUISITES_PARTY_ERROR, 'без реквизитов контрагента служба отклоняет: '.$label);
    }
    $noReq->refresh();
    $stand->check(!$noReq->sent_at && !$noReq->signed_our_at && !$noReq->signed_party_at && !$noReq->snapshot_at && !$noReq->getSends()->exists()
        && (int)$noReq->getContractFiles()->count() === 1, 'и ничего не записано: ни отправки, ни подписей, ни снимка, ни лишних файлов');
    foreach ([ContractService::ACTION_SENT, ContractService::ACTION_SIGN_OUR, ContractService::ACTION_SIGN_PARTY] as $actionId) {
        $form = $window($noReq, $actionId);
        $stand->check($service->can($actionId, $noReq) && $form->requisitesError() === CmsContract::REQUISITES_PARTY_ERROR && $form->apply() === false
            && in_array(CmsContract::REQUISITES_PARTY_ERROR, $form->getErrors('date'), true), 'окно «'.$actionId.'»: кнопка остаётся, окно объясняет отказ');
    }
    $model = $formContract($bare, ['number' => 'Р-4', 'status' => CmsContract::STATUS_ACTIVE, 'newFiles' => [$token('signed.pdf')]]);
    $stand->check(!$model->save() && $model->getFirstError('contractor_id') === CmsContract::REQUISITES_PARTY_ERROR, 'договор без реквизитов сразу действующим не вносится');
    $appendix = $stand->contract(['parent_id' => $noReq->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => 'Р-3/1']);
    // Step Д1-11 (В3, owner's decision 11.12.2026): a child document is signed and sent by the sides of its contract —
    // without the requisites of the main contract neither a signature nor a sending of the child is marked.
    $stand->check($appendix->requisitesError() === CmsContract::REQUISITES_PARTY_ERROR, 'В3: приложение к договору без реквизитов контрагента знает, чего не хватает основному договору');
    $appendix->attachFiles([$token('app-text.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT);
    $childRefusals = [];
    foreach (['подпись наша' => fn() => $service->signOur(CmsContract::findOne((int)$appendix->id), $today),
                 'подпись контрагента' => fn() => $service->signParty(CmsContract::findOne((int)$appendix->id), $today, [$token('app-scan.pdf')]),
                 'отправка' => fn() => $service->markSent(CmsContract::findOne((int)$appendix->id), ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL]),
                 'отправка через ЭДО с подписью' => fn() => $service->markSent(CmsContract::findOne((int)$appendix->id), ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'sign_our' => true])] as $label => $mark) {
        try {
            $mark();
            $childRefusals[$label] = null;
        } catch (ContractException $e) {
            $childRefusals[$label] = $e->getMessage();
        }
    }
    $appendixNow = CmsContract::findOne((int)$appendix->id);
    $stand->check(array_unique(array_values($childRefusals)) === [CmsContract::REQUISITES_PARTY_ERROR] && !$appendixNow->signed_our_at && !$appendixNow->signed_party_at
        && !$appendixNow->sent_at && !$appendixNow->getSends()->exists(), 'В3: приложение к договору без реквизитов не подписывается ни одной стороной и не отправляется');
    $stand->check($window($appendixNow, ContractService::ACTION_SIGN_OUR)->apply() === false, 'В3: окно подписи приложения отклоняет так же');

    // An old contract sent before the rule: the sides are fixed, the party is empty — it can be completed, not changed.
    $db->createCommand()->update(CmsContract::tableName(), ['sent_at' => $today - $day, 'send_method' => CmsContractSend::METHOD_EMAIL, 'snapshot_at' => $today - $day,
        'our_contractor_name' => 'ООО «Наша сторона»'], ['id' => $noReq->id])->execute();
    $oldSent = CmsContract::findOne((int)$noReq->id);
    $stand->check($oldSent->requisitesError() === CmsContract::REQUISITES_PARTY_ERROR && !$oldSent->partyRequisites, 'старый отправленный договор без реквизитов контрагента открывается, новая отметка для него закрыта');
    $late = $stand->contractor(['name' => 'ООО «Дозаполнили»', 'inn' => '7792000001'], $bare);
    $oldSent->load(['CmsContract' => ['contractor_id' => (string)$late->id]]);
    $stand->check($oldSent->save() && (int)$oldSent->contractor_id === (int)$late->id, 'пустые реквизиты зафиксированного договора дозаполняются ('.json_encode($oldSent->errors, JSON_UNESCAPED_UNICODE).')');
    $oldSent = CmsContract::findOne((int)$oldSent->id);
    $stand->check($oldSent->contractor_name === 'ООО «Дозаполнили»' && $oldSent->contractor_inn === '7792000001' && !empty($oldSent->partyRequisites['is_snapshot'])
        && $oldSent->our_contractor_name === 'ООО «Наша сторона»' && (int)$oldSent->snapshot_at === $today - $day,
        'снимок дозаполненной стороны записан, снимок нашей стороны и его дата не тронуты');
    $other = $stand->contractor(['name' => 'ООО «Другие»'], $bare);
    $oldSent->load(['CmsContract' => ['contractor_id' => (string)$other->id]]);
    $stand->check(!$oldSent->save() && $oldSent->hasErrors('contractor_id'), 'заполненные реквизиты зафиксированного договора сменить нельзя');
    $oldSent = CmsContract::findOne((int)$oldSent->id);
    $oldSent->load(['CmsContract' => ['contractor_id' => '']]);
    $stand->check(!$oldSent->save() && (int)CmsContract::findOne((int)$oldSent->id)->contractor_id === (int)$late->id, 'и очистить их нельзя');
    $oldSent = CmsContract::findOne((int)$oldSent->id);
    $stand->check($oldSent->requisitesError() === null && $window($oldSent, ContractService::ACTION_SIGN_OUR)->apply() === true, 'после дозаполнения подпись отмечается');

    // 7g. The list of ЭДО operators (step Д1-9): one list with stable codes for the whole CRM.
    $ops = \skeeks\cms\edo\EdoOperators::class;
    $stand->check(array_keys($ops::names()) === ['diadoc', 'sbis', 'astral', 'taxcom', '1c-edo'] && array_key_last($ops::options()) === 'other',
        'справочник: постоянные коды, «Другой» последним в выборе');
    foreach (['диадок' => 'diadoc', 'Контур' => 'diadoc', 'Контур.Диадок' => 'diadoc', 'DIADOC' => 'diadoc', 'сбис' => 'sbis', 'Saby' => 'sbis', 'ТЕНЗОР' => 'sbis',
                 'СБИС (Saby)' => 'sbis', 'Калуга-Астрал' => 'astral', 'астрал' => 'astral', 'такском' => 'taxcom', 'Taxcom' => 'taxcom', '1С-ЭДО' => '1c-edo', '1C ЭДО' => '1c-edo',
                 'diadoc' => 'diadoc', '1c-edo' => '1c-edo'] as $text => $code) {
        $stand->check($ops::code($text) === $code && $ops::normalize($text) === $code && $ops::name($text) === $ops::names()[$code], 'сопоставление: «'.$text.'» → '.$code);
    }
    $stand->check($ops::code('Синердокс') === 'other' && $ops::normalize(' Синердокс ') === 'Синердокс' && $ops::name('Синердокс') === 'Синердокс',
        'несопоставленное значение — «Другой» с исходным текстом, ничего не теряется');
    $stand->check($ops::code('') === null && $ops::code(null) === null && $ops::normalize('other') === null && $ops::name('other') === ''
        && $ops::fromForm('other', '') === null && $ops::fromForm('other', ' Мой оператор ') === 'Мой оператор' && $ops::fromForm('sbis', 'лишнее') === 'sbis',
        '«Другой» без названия — не оператор; с названием — хранится название');
    $stand->check(!CmsContract::isEdoDocument('other', 'N-1') && CmsContract::isEdoDocument('diadoc', 'N-1') && CmsContract::isEdoDocument('Мой оператор', 'N-1')
        && CmsContract::isEdoDocument('diadoc', '') && CmsContract::isEdoDocument('diadoc') && !CmsContract::isEdoDocument('', 'N-1') && !CmsContract::isEdoDocument(null, 'N-1'),
        'документ ЭДО называет оператор — код или название другого оператора; номер или ссылка необязательны');

    $opOur = $stand->contractor(['is_our' => 1, 'name' => 'ООО «Наш оператор»']);
    $opCompany = $stand->company('операторы ЭДО');
    $opBase = ['cms_company_id' => $opCompany->id, 'our_contractor_id' => $opOur->id];
    $opFirst = $stand->contract($opBase + ['number' => 'ОП-1']);
    $stand->check($opFirst->defaultEdoOperator() === null, 'оператор по умолчанию: у наших реквизитов не указан и отправок не было — пусто');
    $sendForm = static function (CmsContract $contract, array $input = []) use ($today) {
        $form = new \skeeks\cms\contract\ContractActionForm(['contract' => $contract, 'action' => ContractService::ACTION_SENT]);
        $form->applyEdoDefault();
        $form->load(['ContractAction' => $input + ['date' => (string)$today, 'method' => CmsContractSend::METHOD_EDO, 'files' => '']]);

        return $form;
    };
    $form = $sendForm($opFirst, ['edo_operator' => 'taxcom', 'edo_external_id' => 'T-1']);
    $stand->check($form->apply() === true && $opFirst->getSends()->one()->edo_operator === 'taxcom' && $opFirst->getSends()->one()->edoOperatorName === 'Такском'
        && $opFirst->getSends()->one()->edoOperatorCode === 'taxcom', 'окно: выбранный код сохраняется кодом и показывается названием');
    $stand->check((string)CmsLog::find()->andWhere(['log_type' => \skeeks\cms\contract\ContractFeed::TYPE_SENT, 'sub_model_id' => $opFirst->id])->one()->comment !== ''
        && mb_strpos((string)CmsLog::find()->andWhere(['log_type' => \skeeks\cms\contract\ContractFeed::TYPE_SENT, 'sub_model_id' => $opFirst->id])->one()->comment, 'Такском') !== false,
        'в ленте — название оператора, а не код');
    $opSecond = $stand->contract($opBase + ['number' => 'ОП-2']);
    $stand->check($opSecond->defaultEdoOperator() === 'taxcom' && $sendForm($opSecond)->edo_operator === 'taxcom',
        'оператор по умолчанию: из последней отправки через ЭДО с теми же нашими реквизитами');
    $otherOur = $stand->contractor(['is_our' => 1, 'name' => 'ООО «Другие наши»']);
    $opForeign = $stand->contract(['cms_company_id' => $opCompany->id, 'our_contractor_id' => $otherOur->id, 'number' => 'ОП-3']);
    $stand->check($opForeign->defaultEdoOperator() === null, 'отправка с другими нашими реквизитами оператора не подсказывает');
    if ($opOur->hasAttribute('edo_operator')) {
        $opOur->edo_operator = 'sbis';
        $stand->check($opOur->save() && CmsContract::findOne((int)$opSecond->id)->defaultEdoOperator() === 'sbis', 'оператор по умолчанию: указанный у наших реквизитов важнее последней отправки');
        $opOur->edo_operator = 'Синердокс';
        $stand->check(!$opOur->validate(['edo_operator']), 'у наших реквизитов оператор — только код справочника');
        $opOur->edo_operator = 'sbis';
    } else {
        echo "skip  колонки cms_contractor.edo_operator нет: миграция m261211_100000 не применена\n";
    }
    // «Другой»: the name is required; a free text of an API call is matched to the list.
    $form = $sendForm($opSecond, ['edo_operator' => 'other', 'edo_operator_name' => '', 'edo_external_id' => 'O-1']);
    $stand->check($form->edoOperator() === null && $form->apply() === false && $form->getFirstError('edo_operator_name') === CmsContract::SENT_EDO_ERROR,
        'окно: «Другой» без названия оператором не считается — отправка без файла отклонена');
    $form = $sendForm($opSecond, ['edo_operator' => 'other', 'edo_operator_name' => 'Синердокс', 'edo_external_id' => 'O-1']);
    $form->apply();
    $otherSend = $opSecond->getSends()->one();
    $stand->check($otherSend && $otherSend->edo_operator === 'Синердокс' && $otherSend->edoOperatorCode === 'other' && $otherSend->edoOperatorName === 'Синердокс',
        'окно: «Другой» с названием — хранится название, код «other»');
    $opThird = $stand->contract($opBase + ['number' => 'ОП-4']);
    $apiForm = new \skeeks\cms\contract\ContractActionForm(['contract' => $opThird, 'action' => ContractService::ACTION_SENT]);
    $stand->check($apiForm->edo_operator === null, 'сама форма оператора не подставляет (его подставляет окно): вызов API называет оператора сам');
    $apiForm->setAttributes(['date' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Контур Диадок', 'edo_external_id' => 'A-1']);
    $stand->check($apiForm->apply() === true && $opThird->getSends()->one()->edo_operator === 'diadoc', 'свободный текст («Контур Диадок») принимается и сохраняется кодом');
    // A value typed before the list is matched when it is read: nothing is rewritten, nothing is lost.
    $db->createCommand()->update(CmsContractSend::tableName(), ['edo_operator' => 'Сбис онлайн'], ['id' => $opThird->getSends()->one()->id])->execute();
    $legacy = $opThird->getSends()->one();
    $stand->check($legacy->edo_operator === 'Сбис онлайн' && $legacy->edoOperatorCode === 'sbis' && $legacy->edoOperatorName === 'СБИС (Saby)' && $opThird->hasSignProof(),
        'старое значение свободным текстом читается как оператор справочника и остаётся подтверждением');
    // The second signature confirmed by ЭДО in its window takes the operator from the same list.
    $opSign = $stand->contract($opBase + ['number' => 'ОП-5']);
    $service->signParty($opSign, $today);
    $opSign->refresh();
    $signForm = new \skeeks\cms\contract\ContractActionForm(['contract' => $opSign, 'action' => ContractService::ACTION_SIGN_OUR]);
    $signForm->applyEdoDefault();
    $stand->check($signForm->edo_operator !== null, 'окно подписи: оператор подставлен по умолчанию');
    $signForm->load(['ContractAction' => ['date' => (string)$today, 'files' => '', 'proof' => 'edo', 'edo_operator' => 'astral', 'edo_external_id' => 'S-9']]);
    $stand->check($signForm->apply() === true && CmsContract::findOne((int)$opSign->id)->status === CmsContract::STATUS_ACTIVE
        && $opSign->edoDocument()->edo_operator === 'astral', 'окно подписи: подтверждение ЭДО с оператором из списка — договор действует');

    // 7h. A replacement (step Д1-10, owner's decision 11.12.2026): when the replacing contract becomes active, the
    // replaced one ends on the day before its start; until then it acts as before.
    $feedCount = static fn(string $type, CmsContract $contract): int => (int)CmsLog::find()->andWhere(['log_type' => $type, 'sub_model_id' => (int)$contract->id])->count();
    $feedLast = static fn(string $type, CmsContract $contract): ?CmsLog => CmsLog::find()->andWhere(['log_type' => $type, 'sub_model_id' => (int)$contract->id])->orderBy(['id' => SORT_DESC])->one();
    $types = \skeeks\cms\contract\ContractFeed::class;
    $real = CmsContract::today();
    $rCompany = $stand->company('замена');
    $rParty = $stand->contractor(['name' => 'ООО «Замена»'], $rCompany);
    $rBase = ['cms_company_id' => $rCompany->id, 'our_contractor_id' => $our->id, 'contractor_id' => $rParty->id];
    $oldOne = $stand->contract($rBase + ['number' => 'З-СТАРЫЙ', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 100 * $day, 'end_at' => $real + 200 * $day]);
    $newOne = $stand->contract($rBase + ['number' => 'З-НОВЫЙ', 'replaces_contract_id' => $oldOne->id, 'start_at' => $real + 10 * $day]);
    $stand->check(CmsContract::findOne((int)$oldOne->id)->replacedLastDay === null, 'замена: новый — черновик, старый действует как прежде');
    $service->markSent($newOne, ['sent_at' => $real, 'method' => CmsContractSend::METHOD_EMAIL, 'files' => [$token('new.pdf')]]);
    $service->signOur($newOne, $real, [$token('new-our.pdf')]);
    $oldOne->refresh();
    $stand->check($oldOne->replacedLastDay === null && $oldOne->getState() === CmsContract::STATE_ACTIVE, 'замена: новый отправлен и подписан одной стороной — старый действует');
    $service->signParty($newOne, $real, [$token('new-both.pdf')]);
    $oldOne->refresh();
    $newOne->refresh();
    $stand->check($newOne->status === CmsContract::STATUS_ACTIVE && (int)$oldOne->replaced_end_at === $real + 9 * $day && (int)$oldOne->end_at === $real + 200 * $day,
        'замена: новый подписан — старый прекращается днём раньше начала нового, его собственный срок не переписан');
    $stand->check($oldOne->lastDay === $real + 9 * $day && $oldOne->getState() === CmsContract::STATE_ACTIVE
        && $oldOne->getState($real + 10 * $day - 1) === CmsContract::STATE_ACTIVE && $oldOne->getState($real + 10 * $day) === CmsContract::STATE_REPLACED,
        'замена: начало нового в будущем — старый действует по день перед ним, с начала нового «Заменён»');
    $oldLog = $feedLast($types::TYPE_REPLACED, $oldOne);
    $newLog = $feedLast($types::TYPE_REPLACES, $newOne);
    $stand->check($oldLog && $newLog && $feedCount($types::TYPE_REPLACED, $oldOne) === 1 && mb_strpos($oldLog->comment, CmsContract::formatDay($real + 10 * $day)) !== false,
        'замена: запись в ленте старого («Заменён … с даты») и в ленте нового');
    $stand->check(mb_strpos($oldLog->comment, 'З-НОВЫЙ') === false && mb_strpos($newLog->comment, 'З-СТАРЫЙ') === false
        && (int)$oldLog->data['other_contract_id'] === (int)$newOne->id && (int)$newLog->data['other_contract_id'] === (int)$oldOne->id,
        'замена: тексты лент другой договор не называют (он в данных записи — для того, кто его видит)');
    $renderer = new \skeeks\cms\log\ContractLogRenderer();
    $rendered = implode(' ', $renderer->entry($oldLog)->details);
    $stand->check(mb_strpos($rendered, 'З-НОВЫЙ') !== false, 'замена: администратору лента называет новый договор ссылкой');

    // The start of the new one has come already: without `start_at` it is the day the contract became active.
    $oldNow = $stand->contract($rBase + ['number' => 'З-СТАРЫЙ-2', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 100 * $day]);
    $newNow = $stand->contract($rBase + ['number' => 'З-НОВЫЙ-2', 'replaces_contract_id' => $oldNow->id]);
    $service->signOur($newNow, $real, [$token('n2-our.pdf')]);
    $service->signParty($newNow, $real, [$token('n2-both.pdf')]);
    $oldNow->refresh();
    $stand->check((int)$oldNow->replaced_end_at === CmsContract::dayBefore($real) && $oldNow->getState() === CmsContract::STATE_REPLACED
        && CmsContract::stateName($oldNow->getState()) === 'Заменён', 'замена: начало нового уже наступило — старый «Заменён» с этого дня');
    $inFilter = static fn(string $state, CmsContract $contract): bool => CmsContract::find()->state($state)->andWhere([CmsContract::tableName().'.id' => (int)$contract->id])->exists();
    $stand->check($inFilter(CmsContract::STATE_REPLACED, $oldNow) && !$inFilter(CmsContract::STATE_ACTIVE, $oldNow) && !$inFilter(CmsContract::STATE_EXPIRED, $oldNow)
        && $inFilter(CmsContract::STATE_ACTIVE, $oldOne) && !$inFilter(CmsContract::STATE_REPLACED, $oldOne), 'замена: фильтр списка — то же правило');
    $stand->check($service->applyReplacement($newNow) === false && $feedCount($types::TYPE_REPLACED, $oldNow) === 1, 'замена: повтор ничего не меняет и не пишет');

    // The old one ends earlier by its own term: only shortened, never prolonged by the replacement.
    $oldShort = $stand->contract($rBase + ['number' => 'З-СТАРЫЙ-3', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 100 * $day, 'end_at' => $real + 3 * $day,
        'is_auto_prolong' => 1, 'prolong_months' => 12]);
    $newLater = $stand->contract($rBase + ['number' => 'З-НОВЫЙ-3', 'replaces_contract_id' => $oldShort->id, 'start_at' => $real + 10 * $day]);
    $service->signOur($newLater, $real, [$token('n3-our.pdf')]);
    $service->signParty($newLater, $real, [$token('n3-both.pdf')]);
    $oldShort->refresh();
    $stand->check($oldShort->lastDay === $real + 3 * $day && (int)$oldShort->end_at === $real + 3 * $day
        && mb_strpos($feedLast($types::TYPE_REPLACED, $oldShort)->comment, 'заканчивается раньше') !== false,
        'замена: старый и так заканчивается раньше — его последний день не тронут');
    // Auto-prolongation goes on until the replacement: the old one acts as before up to the day before the new one.
    $stand->check($service->prolong($oldShort, $real + 4 * $day + 100) !== null && CmsContract::findOne((int)$oldShort->id)->lastDay === $real + 9 * $day,
        'замена: автопродление до начала нового действует — последний день всё равно день перед новым');
    $stand->check($service->prolong(CmsContract::findOne((int)$oldShort->id), $real + 800 * $day) === null, 'замена: заменённый договор дальше не продлевается');

    // Entered as active at once (the form) and the link put into an active contract.
    $oldForm = $stand->contract($rBase + ['number' => 'З-СТАРЫЙ-4', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 100 * $day]);
    $model = new CmsContract();
    $model->load(['CmsContract' => ['cms_contract_type_id' => (int)$stand->type()->id, 'cms_company_id' => $rCompany->id, 'number' => 'З-НОВЫЙ-4', 'status' => CmsContract::STATUS_ACTIVE,
        'start_at' => (string)($real + 5 * $day), 'replaces_contract_id' => (string)$oldForm->id, 'newFiles' => [$token('n4-signed.pdf')]]]);
    $stand->check($model->save() && (int)CmsContract::findOne((int)$oldForm->id)->replaced_end_at === $real + 4 * $day,
        'замена: новый внесён сразу действующим — старый прекращается днём раньше его начала ('.json_encode($model->errors, JSON_UNESCAPED_UNICODE).')');
    $oldLinked = $stand->contract($rBase + ['number' => 'З-СТАРЫЙ-5', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 100 * $day]);
    $acting = CmsContract::findOne((int)$model->id);
    $acting->load(['CmsContract' => ['replaces_contract_id' => (string)$oldLinked->id]]);
    $stand->check($acting->save() && (int)CmsContract::findOne((int)$oldLinked->id)->replaced_end_at === $real + 4 * $day,
        'замена: ссылка указана в уже действующем договоре — старый прекращается ('.json_encode($acting->errors, JSON_UNESCAPED_UNICODE).')');
    $oldForm->refresh();
    $stand->check($oldForm->replacedLastDay !== null && $feedCount($types::TYPE_UNREPLACED, $oldForm) === 1 && $service->can(ContractService::ACTION_UNREPLACE, $oldForm),
        'замена: ссылка убрана с прежнего старого — он сам не восстановлен, в его ленте подсказка, «Отменить замену» доступно');

    // An employee who does not see the old contract signs the new one: nothing is revealed, nothing is blocked.
    $oldHidden = $stand->contract($rBase + ['number' => 'З-СКРЫТЫЙ', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 100 * $day]);
    $newByWorker = $stand->contract($rBase + ['number' => 'З-НОВЫЙ-6', 'replaces_contract_id' => $oldHidden->id, 'worker_id' => $stand->worker->id]);
    $service->signOur($newByWorker, $real, [$token('n6-our.pdf')]);
    $stand->actAs($stand->worker);
    $stand->check(!CmsContract::find()->forManager($stand->worker)->andWhere([CmsContract::tableName().'.id' => (int)$oldHidden->id])->exists(),
        'заготовка: сотрудник не видит старый договор');
    $service->signParty($newByWorker, $real, [$token('n6-both.pdf')]);
    $oldHidden->refresh();
    $workerLog = $feedLast($types::TYPE_REPLACES, $newByWorker);
    $stand->check($oldHidden->replacedLastDay !== null && $workerLog && mb_strpos($workerLog->comment, 'З-СКРЫТЫЙ') === false
        && mb_strpos(implode(' ', $renderer->entry($workerLog)->details), 'З-СКРЫТЫЙ') === false,
        'замена: сотрудник без доступа к старому подписал новый — старый прекращён, номер старого ему не назван');
    $stand->actAs($stand->admin);

    // «Вернуть в работу» of the new one does not restore the old one; «Отменить замену» does.
    $stand->check(!$service->can(ContractService::ACTION_UNREPLACE, $oldNow) && mb_strpos((string)$service->denyReason(ContractService::ACTION_UNREPLACE, $oldNow), 'З-НОВЫЙ-2') === false,
        'отменить замену: пока заменивший договор действует — нельзя, причина его не называет');
    $stand->check(!$service->can(ContractService::ACTION_UNREPLACE, $withStart), 'отменить замену: у незаменённого договора действия нет');
    // A replaced contract no longer acts: no refusal, no termination (owner's decision 11.12.2026); one that is
    // only to be replaced still acts and may be refused or terminated.
    $refusals = [];
    foreach (['refuse' => fn() => $service->refuse($oldNow, $real, CmsContract::SIDE_OUR, $real + 30 * $day), 'terminate' => fn() => $service->terminate($oldNow, $real, 'проверка')] as $name => $call) {
        try {
            $call();
            $refusals[$name] = null;
        } catch (ContractException $e) {
            $refusals[$name] = $e->getMessage();
        }
    }
    $oldNow = CmsContract::findOne((int)$oldNow->id);
    $stand->check($refusals === ['refuse' => CmsContract::REPLACED_ERROR, 'terminate' => CmsContract::REPLACED_ERROR] && $oldNow->status === CmsContract::STATUS_ACTIVE
        && !$oldNow->refusal_at && !$oldNow->terminated_at && !$feedCount($types::TYPE_REFUSAL, $oldNow) && !$feedCount($types::TYPE_TERMINATED, $oldNow)
        && mb_strpos(CmsContract::REPLACED_ERROR, 'З-НОВЫЙ') === false,
        'заменённый договор: отказ и расторжение службой отклоняются, ничего не записано');
    $stand->check(!$service->can(ContractService::ACTION_REFUSE, $oldNow) && !$service->can(ContractService::ACTION_TERMINATE, $oldNow)
        && (new \skeeks\cms\contract\ContractActionForm(['contract' => $oldNow, 'action' => ContractService::ACTION_TERMINATE]))->apply() === false,
        'заменённый договор: действий «Заявлен отказ» и «Расторгнуть» нет, окно отклоняет');
    $stand->check($service->can(ContractService::ACTION_REFUSE, $oldOne) && $service->can(ContractService::ACTION_TERMINATE, $oldOne),
        'договор, который только заменяется с будущей даты, действует: отказ и расторжение возможны');
    $service->reopen($newNow);
    $oldNow->refresh();
    $newNow->refresh();
    $stand->check($newNow->status === CmsContract::STATUS_DRAFT && $oldNow->replacedLastDay !== null && $oldNow->getState() === CmsContract::STATE_REPLACED
        && $feedCount($types::TYPE_UNREPLACED, $oldNow) === 1, 'возврат нового в работу: старый сам не восстановлен, в его ленте запись');
    $stand->actAs($stand->worker);
    $stand->check($service->can(ContractService::ACTION_UNREPLACE, $oldNow), 'отменить замену: доступно тому, кто может править договор');
    $stand->actAs($stand->admin);
    $unreplace = new \skeeks\cms\contract\ContractActionForm(['contract' => $oldNow, 'action' => ContractService::ACTION_UNREPLACE]);
    $stand->check($unreplace->apply() === true && CmsContract::findOne((int)$oldNow->id)->replacedLastDay === null
        && CmsContract::findOne((int)$oldNow->id)->getState() === CmsContract::STATE_ACTIVE && $feedCount($types::TYPE_UNREPLACED, $oldNow) === 2,
        'отменить замену: отметка снята, договор снова действует по своему сроку, запись в ленте');
    $restoredOld = CmsContract::findOne((int)$oldNow->id);
    $service->refuse($restoredOld, $real, CmsContract::SIDE_OUR, $real + 30 * $day);
    $stand->check(CmsContract::findOne((int)$oldNow->id)->status === CmsContract::STATUS_REFUSAL && $service->can(ContractService::ACTION_TERMINATE, CmsContract::findOne((int)$oldNow->id)),
        'после отмены замены отказ и расторжение снова доступны по обычным правилам');
    // Back to an active contract for the checks below.
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_ACTIVE, 'refusal_at' => null, 'refusal_side' => null, 'ends_at_planned' => null], ['id' => $oldNow->id])->execute();
    $oldNow = CmsContract::findOne((int)$oldNow->id);
    // The sides were not changed: the confirmation still stands, the new one is signed again and replaces again.
    $service->signOur($newNow, $real);
    $service->signParty($newNow, $real);
    $stand->check((int)CmsContract::findOne((int)$oldNow->id)->replaced_end_at === CmsContract::dayBefore($real), 'новый подписан снова: старый снова заменён');
    // A reopened replaced contract is a draft: its own mark goes away.
    $service->reopen($newNow);
    $oldNow->refresh();
    $service->reopen($oldNow);
    $stand->check(CmsContract::findOne((int)$oldNow->id)->replacedLastDay === null, 'возврат в работу самого заменённого договора снимает его отметку о замене');
    // Child documents take no part in a replacement.
    $appendix = $stand->contract(['parent_id' => $newOne->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => 'З-ПРИЛ']);
    $before = (int)CmsContract::findOne((int)$oldOne->id)->replaced_end_at;
    $service->signOur($appendix, $real, [$token('app-our.pdf')]);
    $service->signParty($appendix, $real, [$token('app-both.pdf')]);
    $stand->check(CmsContract::findOne((int)$appendix->id)->status === CmsContract::STATUS_ACTIVE && $service->applyReplacement($appendix) === false
        && (int)CmsContract::findOne((int)$oldOne->id)->replaced_end_at === $before && $feedCount($types::TYPE_REPLACED, $oldOne) === 1,
        'приложения и соглашения замену не задевают');

    // 7i. After «Вернуть в работу» and a change of a side the earlier confirmations confirm nothing (step Д1-10).
    $pCompany = $stand->company('смена сторон');
    $pA = $stand->contractor(['name' => 'ООО «Сторона А»'], $pCompany);
    $pB = $stand->contractor(['name' => 'ООО «Сторона Б»'], $pCompany);
    $proofs = $stand->contract(['cms_company_id' => $pCompany->id, 'our_contractor_id' => $our->id, 'contractor_id' => $pA->id, 'number' => 'П-1']);
    $service->markSent($proofs, ['sent_at' => $real, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'edo_external_id' => 'P-OLD']);
    $service->signOur($proofs, $real, [$token('p-our.pdf')]);
    $service->signParty($proofs, $real, [$token('p-both.pdf')]);
    $service->reopen($proofs);
    $proofs = CmsContract::findOne((int)$proofs->id);
    $stand->check($proofs->status === CmsContract::STATUS_DRAFT && $proofs->hasSignProof(), 'возврат в работу: подтверждение (скан и документ ЭДО) пока действует');
    // The sides stay: the subject is corrected, the confirmation acts, both signatures pass without a new copy.
    $proofs->load(['CmsContract' => ['subject' => 'Исправленный предмет', 'end_at' => (string)($real + 300 * $day)]]);
    $stand->check($proofs->save() && $proofs->hasSignProof() && !$proofs->getSends()->andWhere(['not', ['stale_at' => null]])->exists()
        && $feedCount($types::TYPE_PROOF_RESET, $proofs) === 0, 'без смены сторон (правка срока и предмета) подтверждение действует');
    $service->signOur($proofs, $real);
    $service->signParty($proofs, $real);
    $stand->check(CmsContract::findOne((int)$proofs->id)->status === CmsContract::STATUS_ACTIVE, 'без смены сторон вторая подпись проходит с прежним подтверждением');
    $service->reopen($proofs);
    $proofs = CmsContract::findOne((int)$proofs->id);
    // The requisites of the other side are changed.
    $proofs->load(['CmsContract' => ['contractor_id' => (string)$pB->id]]);
    $stand->check($proofs->save(), 'после возврата в работу реквизиты стороны меняются ('.json_encode($proofs->errors, JSON_UNESCAPED_UNICODE).')');
    $proofs = CmsContract::findOne((int)$proofs->id);
    $staleFiles = array_filter($proofs->contractFiles, static fn($file) => $file->isStale);
    $stand->check(!$proofs->hasSignProof() && count($staleFiles) === 2 && count($proofs->contractFiles) === 3 && (int)$proofs->getSends()->count() === 1
        && $proofs->sends[0]->isStale && $proofs->edoDocument() === null,
        'смена реквизитов стороны: прежние подписанные экземпляры и документ ЭДО остались с пометкой и подпись не подтверждают');
    $stand->check(!$proofs->sent_at && $feedCount($types::TYPE_PROOF_RESET, $proofs) === 1, 'смена сторон: договор с новой стороной ещё не отправлен, в ленте запись');
    $service->signOur($proofs, $real);
    $refused = null;
    try {
        $service->signParty($proofs, $real);
    } catch (ContractException $e) {
        $refused = $e->getMessage();
    }
    $stand->check($refused === CmsContract::SIGN_PROOF_ERROR, 'смена сторон: вторая подпись со старым сканом и старым номером ЭДО отклоняется');
    $proofWindow = new \skeeks\cms\contract\ContractActionForm(['contract' => CmsContract::findOne((int)$proofs->id), 'action' => ContractService::ACTION_SIGN_PARTY]);
    $stand->check($proofWindow->needsProof(), 'смена сторон: окно второй подписи просит новое подтверждение');
    // The refused attempt left its mark in the object only: the stored contract is read again.
    $proofs = CmsContract::findOne((int)$proofs->id);
    $service->signParty($proofs, $real, [$token('p-both-new.pdf')]);
    $proofs = CmsContract::findOne((int)$proofs->id);
    $stand->check($proofs->status === CmsContract::STATUS_ACTIVE && $proofs->hasSignProof() && $proofs->contractor_name === 'ООО «Сторона Б»',
        'смена сторон: с новым экземпляром вторая подпись проходит');
    $stand->check(!CmsContract::find()->control(\skeeks\cms\models\queries\CmsContractQuery::CONTROL_NO_OUR_COPY)->andWhere([CmsContract::tableName().'.id' => (int)$proofs->id])->exists(),
        'смена сторон: новый экземпляр — «наш экземпляр» договора');
    // A new document in ЭДО confirms too; our requisites are a side as well.
    $service->reopen($proofs);
    $our2 = $stand->contractor(['is_our' => 1, 'name' => 'ООО «Наша вторая»']);
    $proofs = CmsContract::findOne((int)$proofs->id);
    $proofs->load(['CmsContract' => ['our_contractor_id' => (string)$our2->id]]);
    $stand->check($proofs->save() && !CmsContract::findOne((int)$proofs->id)->hasSignProof(), 'смена наших реквизитов — тоже смена сторон: подтверждение снято');
    $service->signOur($proofs, $real);
    $service->signParty($proofs, $real, [], ['edo_operator' => 'sbis', 'edo_external_id' => 'P-NEW']);
    $stand->check(CmsContract::findOne((int)$proofs->id)->status === CmsContract::STATUS_ACTIVE && $proofs->edoDocument()->edo_external_id === 'P-NEW',
        'смена сторон: с новым документом в ЭДО вторая подпись проходит');
    // The company itself is changed.
    $pCompany2 = $stand->company('смена сторон: другая компания');
    $pC = $stand->contractor(['name' => 'ООО «Сторона В»'], $pCompany2);
    $service->reopen($proofs);
    $proofs = CmsContract::findOne((int)$proofs->id);
    $proofs->load(['CmsContract' => ['cms_company_id' => (string)$pCompany2->id, 'contractor_id' => (string)$pC->id]]);
    $stand->check($proofs->save() && !CmsContract::findOne((int)$proofs->id)->hasSignProof() && $feedCount($types::TYPE_PROOF_RESET, $proofs) === 3,
        'смена компании: подтверждение снято ('.json_encode($proofs->errors, JSON_UNESCAPED_UNICODE).')');
    // Filling empty requisites of a contract whose sides are fixed is a completion, not a change (the rule of Д1-8).
    $bareSide = $stand->company('дозаполнение');
    $bareContract = $stand->contract(['cms_company_id' => $bareSide->id, 'our_contractor_id' => $our->id, 'contractor_id' => null, 'number' => 'П-2']);
    $db->createCommand()->insert(CmsContractSend::tableName(), ['cms_contract_id' => $bareContract->id, 'sent_at' => $real, 'method' => CmsContractSend::METHOD_EDO,
        'edo_operator' => 'diadoc', 'edo_external_id' => 'P-BARE'])->execute();
    $db->createCommand()->update(CmsContract::tableName(), ['snapshot_at' => time(), 'sent_at' => $real, 'send_method' => CmsContractSend::METHOD_EDO], ['id' => $bareContract->id])->execute();
    $filled = $stand->contractor(['name' => 'ООО «Дозаполнено»'], $bareSide);
    $bareContract = CmsContract::findOne((int)$bareContract->id);
    $bareContract->load(['CmsContract' => ['contractor_id' => (string)$filled->id]]);
    $stand->check($bareContract->save() && CmsContract::findOne((int)$bareContract->id)->hasSignProof() && (int)CmsContract::findOne((int)$bareContract->id)->sent_at === $real
        && $feedCount($types::TYPE_PROOF_RESET, $bareContract) === 0, 'дозаполнение пустых реквизитов — не смена сторон: подтверждение и отправка на месте');

    // 7j. Step Д1-11: the fixes of the release review.
    $caught = static function (callable $call): ?string {
        try {
            $call();
        } catch (\Throwable $e) {
            return get_class($e).': '.$e->getMessage();
        }

        return null;
    };
    $is = static fn(?string $caught, string $class, string $text = ''): bool => $caught !== null && strpos($caught, $class) === 0 && ($text === '' || mb_strpos($caught, $text) !== false);
    $fileRole = \skeeks\cms\models\CmsContractFile::class;

    // Б2. A replacement is within one side: a contract of company Б never ends a contract of company А.
    $sideA = $stand->company('замена: сторона А');
    $partyA = $stand->contractor(['name' => 'ООО «Сторона замены А»'], $sideA);
    $sideB = $stand->company('замена: сторона Б');
    $partyB = $stand->contractor(['name' => 'ООО «Сторона замены Б»'], $sideB);
    $baseA = ['cms_company_id' => $sideA->id, 'our_contractor_id' => $our->id, 'contractor_id' => $partyA->id];
    $oldA = $stand->contract($baseA + ['number' => 'ЗС-СТАРЫЙ-А', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 100 * $day]);
    $moved = $stand->contract($baseA + ['number' => 'ЗС-НОВЫЙ']);
    $moved->load(['CmsContract' => ['replaces_contract_id' => (string)$oldA->id]]);
    $stand->check($moved->save(), 'заготовка: черновик стороны А заменяет договор стороны А');
    $moved->load(['CmsContract' => ['cms_company_id' => (string)$sideB->id, 'contractor_id' => (string)$partyB->id]]);
    $stand->check(!$moved->save() && $moved->getFirstError('replaces_contract_id') === CmsContract::REPLACES_SIDE_ERROR
        && mb_strpos(json_encode($moved->errors, JSON_UNESCAPED_UNICODE), 'ЗС-СТАРЫЙ-А') === false
        && (int)CmsContract::findOne((int)$moved->id)->cms_company_id === (int)$sideA->id,
        'Б2: перенос черновика к другой компании с прежней ссылкой «Заменяет договор» не сохраняется, старый договор не назван');
    // The same for an employee who does not see the old contract: the link is checked whoever sees it.
    $stand->actAs($stand->worker);
    $hiddenMove = CmsContract::findOne((int)$moved->id);
    $hiddenMove->setAttributes(['cms_company_id' => (int)$sideB->id, 'contractor_id' => (int)$partyB->id], false);
    $hiddenMove->validate(['replaces_contract_id']);
    $stand->check($hiddenMove->getFirstError('replaces_contract_id') === CmsContract::REPLACES_SIDE_ERROR, 'Б2: то же для сотрудника, который старый договор не видит');
    $stand->actAs($stand->admin);
    // The incoming link: a contract another one replaces keeps its side.
    $oldDraft = $stand->contract($baseA + ['number' => 'ЗС-СТАРЫЙ-ЧЕРН']);
    $itsNew = $stand->contract($baseA + ['number' => 'ЗС-НОВЫЙ-2', 'replaces_contract_id' => $oldDraft->id]);
    $oldDraft->load(['CmsContract' => ['cms_company_id' => (string)$sideB->id, 'contractor_id' => (string)$partyB->id]]);
    $stand->check(!$oldDraft->save() && $oldDraft->getFirstError('cms_company_id') === CmsContract::REPLACED_SIDE_ERROR
        && mb_strpos(json_encode($oldDraft->errors, JSON_UNESCAPED_UNICODE), 'ЗС-НОВЫЙ-2') === false, 'Б2: у договора, который указан заменяемым, сторона не меняется');
    // The link got broken past the model (older data): the service asks again under the lock and stops the activation.
    $db->createCommand()->update(CmsContract::tableName(), ['cms_company_id' => $sideB->id, 'contractor_id' => $partyB->id], ['id' => $moved->id])->execute();
    $service->signOur(CmsContract::findOne((int)$moved->id), $real, [$token('zs-our.pdf')]);
    foreach (['администратор' => $stand->admin, 'сотрудник без доступа к старому' => $stand->worker] as $who => $user) {
        $stand->actAs($user);
        $refusal = $caught(fn() => $service->signParty(CmsContract::findOne((int)$moved->id), $real, [$token('zs-both.pdf')]));
        $after = CmsContract::findOne((int)$moved->id);
        $stand->check($is($refusal, ContractException::class, CmsContract::REPLACEMENT_BROKEN_ERROR) && mb_strpos((string)$refusal, 'ЗС-СТАРЫЙ-А') === false
            && $after->status === CmsContract::STATUS_DRAFT && !$after->signed_party_at && !$after->roleFileIds($fileRole::ROLE_SIGNED_BOTH)
            && CmsContract::findOne((int)$oldA->id)->replacedLastDay === null && CmsContract::findOne((int)$oldA->id)->getState() === CmsContract::STATE_ACTIVE,
            'Б2: вторая подпись договора Б со ссылкой на договор А ('.$who.') — отказ, переход отменён целиком, договор А действует');
    }
    $stand->actAs($stand->admin);
    $siteOne = new CmsContract(['id' => 1, 'cms_site_id' => 1, 'cms_company_id' => 5]);
    $stand->check(!$siteOne->replaceableBy(new CmsContract(['id' => 2, 'cms_site_id' => 2, 'cms_company_id' => 5]))
        && $siteOne->replaceableBy(new CmsContract(['id' => 2, 'cms_site_id' => 1, 'cms_company_id' => 5]))
        && !$siteOne->replaceableBy(new CmsContract(['id' => 2, 'cms_site_id' => 1, 'cms_company_id' => 5, 'parent_id' => 9]))
        && !$siteOne->replaceableBy(new CmsContract(['id' => 1, 'cms_site_id' => 1, 'cms_company_id' => 5]))
        && !(new CmsContract(['id' => 1, 'cms_site_id' => 1, 'cms_user_id' => 7, 'cms_company_id' => 5]))->replaceableBy(new CmsContract(['id' => 2, 'cms_site_id' => 1, 'cms_user_id' => 7])),
        'Б2: замена — в пределах одного сайта, одной стороны и между основными договорами');

    // В7. One contract is replaced by one: the database refuses a second link whatever the models checked.
    if ($db->createCommand("SHOW INDEX FROM {{%cms_contract}} WHERE Key_name = 'cms_contract__replaces_uniq'")->queryOne()) {
        $second = $stand->contract($baseA + ['number' => 'ЗС-ВТОРОЙ']);
        $second->replaces_contract_id = (int)$oldDraft->id;
        $stand->check($second->save(false) === false && $second->getFirstError('replaces_contract_id') === CmsContract::REPLACES_TAKEN_ERROR
            && !CmsContract::findOne((int)$second->id)->replaces_contract_id, 'В7: вторая замена того же договора мимо проверки модели — отказ базы, показанный ошибкой поля');
    } else {
        echo "skip  индекса cms_contract__replaces_uniq нет: миграция m261211_140000 не применена\n";
    }

    // В2. An object read before another request changed the contract writes nothing.
    $live = $stand->contract($base + ['number' => 'К-УСТАР']);
    $live->attachFiles([$token('ustar.pdf')], $fileRole::ROLE_DRAFT);
    $staleCopies = [CmsContract::findOne((int)$live->id), CmsContract::findOne((int)$live->id), CmsContract::findOne((int)$live->id), CmsContract::findOne((int)$live->id)];
    $service->signOur($live, $today, [$token('ustar-our.pdf')]);
    $service->signParty($live, $today, [$token('ustar-both.pdf')]);
    $service->terminate($live, $today, 'проверка');
    $sendsBefore = (int)$live->getSends()->count();
    $filesBefore = (int)$live->getContractFiles()->count();
    $refusals = [
        $caught(fn() => $service->markSent($staleCopies[0], ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc'])),
        $caught(fn() => $service->markSent($staleCopies[1], ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'sign_our' => true])),
        $caught(fn() => $service->signOur($staleCopies[2], $today)),
        $caught(fn() => $service->attach($staleCopies[3], [$token('ustar-late.pdf')])),
    ];
    $stand->check(count(array_filter($refusals, fn($one) => $is($one, ContractException::class))) === 4
        && (int)$live->getSends()->count() === $sendsBefore && (int)$live->getContractFiles()->count() === $filesBefore
        && CmsContract::findOne((int)$live->id)->status === CmsContract::STATUS_TERMINATED,
        'В2: отправка (с подписью и без), подпись и файл по устаревшему объекту расторгнутого договора отклонены, ничего не записано');
    // The requisites too are asked of the stored contract.
    $bareCompany = $stand->company('реквизиты убраны');
    $bareParty = $stand->contractor(['name' => 'ООО «Были реквизиты»'], $bareCompany);
    $withReq = $stand->contract(['cms_company_id' => $bareCompany->id, 'our_contractor_id' => $our->id, 'contractor_id' => $bareParty->id, 'number' => 'К-УСТАР-РЕКВ']);
    $withReq->attachFiles([$token('rekv.pdf')], $fileRole::ROLE_DRAFT);
    $staleReq = [CmsContract::findOne((int)$withReq->id), CmsContract::findOne((int)$withReq->id)];
    $db->createCommand()->update(CmsContract::tableName(), ['contractor_id' => null], ['id' => $withReq->id])->execute();
    $stand->check($is($caught(fn() => $service->markSent($staleReq[0], ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL])), ContractException::class, CmsContract::REQUISITES_PARTY_ERROR)
        && $is($caught(fn() => $service->signOur($staleReq[1], $today)), ContractException::class, CmsContract::REQUISITES_PARTY_ERROR)
        && !CmsContract::findOne((int)$withReq->id)->sent_at && !CmsContract::findOne((int)$withReq->id)->signed_our_at,
        'В2: реквизиты проверяются по сохранённому договору — устаревший объект с реквизитами не отправляет и не подписывает');

    // В4. The status of a stored contract is changed only by the service — save(false) too.
    $direct = $stand->contract($base + ['number' => 'К-ПРЯМО']);
    $direct->status = CmsContract::STATUS_ACTIVE;
    $stand->check($is($caught(fn() => $direct->save(false)), \yii\base\InvalidCallException::class)
        && CmsContract::findOne((int)$direct->id)->status === CmsContract::STATUS_DRAFT, 'В4: save(false) не делает сохранённый черновик действующим');
    foreach ([CmsContract::STATUS_REFUSAL, CmsContract::STATUS_TERMINATED] as $status) {
        $direct = CmsContract::findOne((int)$direct->id);
        $direct->status = $status;
        $stand->check($is($caught(fn() => $direct->save(false)), \yii\base\InvalidCallException::class), 'В4: save(false) не ставит статус «'.$status.'»');
    }
    $newActive = new CmsContract(['cms_site_id' => (int)Yii::$app->skeeks->site->id, 'cms_contract_type_id' => (int)$stand->type()->id, 'number' => 'К-ПРЯМО-2',
        'status' => CmsContract::STATUS_ACTIVE] + $base);
    $stand->check($is($caught(fn() => $newActive->save(false)), \yii\base\InvalidCallException::class)
        && !CmsContract::find()->andWhere(['number' => 'К-ПРЯМО-2', 'cms_company_id' => $company->id])->exists(),
        'В4: save(false) не вносит новый договор действующим без подтверждения');
    $parameter = (new ReflectionMethod(CmsContract::class, 'allowTransition'))->getParameters()[0] ?? null;
    $stand->check($parameter && !$parameter->isOptional() && (string)$parameter->getType() === ContractService::class, 'В4: разрешение на переход берёт только служба договоров (собой как ключом)');

    // В5. Through ЭДО the operator is required on every path; the number or a link stays optional.
    $noOperator = $stand->contract($base + ['number' => 'К-ЭДО-ОПЕР', 'text_file' => false]);
    $onlyFile = (int)$noOperator->attachFiles([$token('oper.pdf')], $fileRole::ROLE_DRAFT)[0]->storage_file_id;
    $form = $window($noOperator, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EDO]);
    $stand->check($form->apply() === false && $form->getFirstError('edo_operator') === CmsContract::SENT_EDO_ERROR, 'В5: ЭДО без оператора с подставленным единственным файлом — отказ, ошибка у оператора');
    $form = $window($noOperator, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EDO, 'files' => [$token('oper-2.pdf')], 'sign_our' => '1']);
    $stand->check($form->apply() === false && $form->getFirstError('edo_operator') === CmsContract::SENT_EDO_ERROR, 'В5: ЭДО без оператора с файлом окна и подписью при отправке — отказ');
    $stand->check($is($caught(fn() => $service->markSent(CmsContract::findOne((int)$noOperator->id), ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'storage_file_id' => $onlyFile])),
            ContractException::class, CmsContract::SENT_EDO_ERROR)
        && $is($caught(fn() => $service->markSent(CmsContract::findOne((int)$noOperator->id), ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'other', 'files' => [$token('oper-3.pdf')]])),
            ContractException::class, CmsContract::SENT_EDO_ERROR)
        && !$noOperator->getSends()->exists() && (int)$noOperator->getContractFiles()->count() === 1,
        'В5: служба — ЭДО без оператора с названным файлом и с «Другой» без названия отклоняется, ни отправки, ни файла не осталось');
    $form = $window($noOperator, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'sbis']);
    $stand->check($form->apply() === true && (int)$noOperator->getSends()->one()->storage_file_id === $onlyFile && $noOperator->getSends()->one()->edo_external_id === null,
        'В5: с оператором отправка через ЭДО принимается, номер документа по-прежнему необязателен');

    // В6. One selection of the files a sending may name: not «Другое», not a copy signed with other sides.
    $sideCompany = $stand->company('отправка после смены сторон');
    $sideFirst = $stand->contractor(['name' => 'ООО «Первая сторона»'], $sideCompany);
    $sideSecond = $stand->contractor(['name' => 'ООО «Вторая сторона»'], $sideCompany);
    $resent = $stand->contract(['cms_company_id' => $sideCompany->id, 'our_contractor_id' => $our->id, 'contractor_id' => $sideFirst->id, 'number' => 'К-ПЕРЕОТПР', 'text_file' => false]);
    $service->signOur($resent, $today, [$token('resent-our.pdf')]);
    $service->signParty($resent, $today, [$token('resent-both.pdf')]);
    $service->reopen($resent);
    $resent = CmsContract::findOne((int)$resent->id);
    $resent->load(['CmsContract' => ['contractor_id' => (string)$sideSecond->id]]);
    $resent->save();
    $resent = CmsContract::findOne((int)$resent->id);
    $staleId = (int)$resent->roleFileIds($fileRole::ROLE_SIGNED_BOTH)[0];
    $otherId = (int)$resent->attachFiles([$token('resent-other.pdf')], $fileRole::ROLE_OTHER)[0]->storage_file_id;
    $stand->check($resent->defaultSentFileId() === null && !$resent->isSendableFile($staleId) && !$resent->isSendableFile($otherId)
        && $window($resent, ContractService::ACTION_SENT)->contractFileOptions() === [],
        'В6: экземпляры, подписанные с прежней стороной, и «Другое» новой стороне сами не отправляются и в списке окна их нет');
    $stand->check($is($caught(fn() => $service->markSent(CmsContract::findOne((int)$resent->id), ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL])), ContractException::class, CmsContract::SENT_FILE_ERROR)
        && $is($caught(fn() => $service->markSent(CmsContract::findOne((int)$resent->id), ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL, 'storage_file_id' => $staleId])), ContractException::class, CmsContract::FOREIGN_FILE_ERROR)
        && $is($caught(fn() => $service->markSent(CmsContract::findOne((int)$resent->id), ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'storage_file_id' => $otherId])), ContractException::class, CmsContract::FOREIGN_FILE_ERROR)
        && !$resent->getSends()->exists(), 'В6: служба — явный ID устаревшего экземпляра или файла «Другое» отклоняется, почта без годного файла тоже');
    $form = $window($resent, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EMAIL, 'storage_file_id' => (string)$staleId]);
    $stand->check($form->apply() === false && $form->hasErrors('storage_file_id') && count($resent->contractFiles) === 3 && array_filter($resent->contractFiles, fn($file) => $file->isStale),
        'В6: окно отклоняет устаревший экземпляр; сам файл остаётся в карточке с пометкой');
    $form = $window($resent, ContractService::ACTION_SENT, ['method' => CmsContractSend::METHOD_EMAIL, 'files' => [$token('resent-new.pdf')]]);
    $stand->check($form->apply() === true, 'В6: с новым файлом договор новой стороне отправляется');

    // Д2-2а. A sent contract nobody has signed is returned to work: its sendings are recalled (owner's decision
    // 13.12.2026). With a signature of either side the rule of Д1 stays.
    $recallCompany = $stand->company('отзыв отправки');
    $recallParty = $stand->contractor(['name' => 'ООО «Отзыв отправки»', 'inn' => '7793000001'], $recallCompany);
    $recallBase = ['cms_company_id' => $recallCompany->id, 'our_contractor_id' => $our->id, 'contractor_id' => $recallParty->id];
    $reopenReason = static fn(CmsContract $model): ?string => $service->denyReason(ContractService::ACTION_REOPEN, CmsContract::findOne((int)$model->id));
    $recall = $stand->contract($recallBase + ['number' => 'К-ОТЗЫВ']);
    $stand->check(CmsContractSend::hasRecallColumn() && !$service->recallsSend($recall) && $reopenReason($recall) === 'Договор уже в работе.',
        'Д2-2а: черновик без отправки возвращать некуда — «Договор уже в работе»');
    $firstSend = $service->markSent($recall, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL, 'recipient' => 'client@example.test']);
    $sentFileId = (int)$firstSend->storage_file_id;
    $recall = CmsContract::findOne((int)$recall->id);
    $stand->check($recall->status === CmsContract::STATUS_DRAFT && $recall->sent_at && $recall->snapshot_at && $sentFileId > 0 && $service->recallsSend($recall)
        && $in($q::CONTROL_SENT_UNSIGNED, $recall), 'Д2-2а: заготовка — договор отправлен, подписей нет, реквизиты зафиксированы');
    $stand->actAs($stand->worker);
    $stand->check(!$service->can(ContractService::ACTION_REOPEN, $recall) && mb_strpos((string)$service->denyReason(ContractService::ACTION_REOPEN, $recall), 'только администратор') !== false
        && $is($caught(fn() => $service->reopen(CmsContract::findOne((int)$recall->id))), ContractException::class, 'только администратор'),
        'Д2-2а: вернуть в работу отправленный договор может, как и прежде, только администратор');
    $stand->actAs($stand->admin);
    $basisClass = '\skeeks\cms\shop\contract\BillContracts';
    $isBasis = static fn(CmsContract $model): bool => class_exists($basisClass) && $basisClass::isBasis(CmsContract::findOne((int)$model->id));
    $basisBefore = $isBasis($recall);
    $stand->check($service->can(ContractService::ACTION_REOPEN, $recall), 'Д2-2а: отправленный договор без единой подписи администратор может вернуть в работу');
    $service->reopen($recall);
    $recall = CmsContract::findOne((int)$recall->id);
    $row = CmsContractSend::findOne((int)$firstSend->id);
    $stand->check($recall->status === CmsContract::STATUS_DRAFT && !$recall->sent_at && !$recall->send_method && !$recall->snapshot_at
        && !$recall->hasContractorSnapshot(CmsContract::SNAPSHOT_PARTY) && !$recall->hasContractMarks(),
        'Д2-2а: после возврата договор снова не отправлен: сводки отправки нет, снимок реквизитов снят');
    $stand->check($row !== null && $row->isRecalled && (int)$row->recalled_at > 0 && (int)$row->storage_file_id === $sentFileId && (int)$row->sent_at === $today
        && $row->method === CmsContractSend::METHOD_EMAIL && $row->recipient === 'client@example.test' && (int)$recall->getSends()->count() === 1 && !$row->isStale,
        'Д2-2а: запись прежней отправки осталась в истории — с её датой, способом, получателем и файлом, с отметкой «отозвана»');
    $recallLogs = CmsLog::find()->andWhere(['log_type' => $types::TYPE_SEND_RECALLED, 'sub_model_id' => (int)$recall->id])->all();
    $recallText = $recallLogs ? (string)$recallLogs[0]->comment : '';
    $stand->check(count($recallLogs) === 1 && $feedCount($types::TYPE_REOPENED, $recall) === 0 && mb_strpos($recallText, 'Отправка отозвана') !== false
        && mb_strpos($recallText, CmsContract::formatDay($today)) !== false && (int)($recallLogs[0]->data['recalled_sends'] ?? 0) === 1
        && isset($types::labels()[$types::TYPE_SEND_RECALLED]) && isset(Yii::$app->skeeks->logTypes[$types::TYPE_SEND_RECALLED]),
        'Д2-2а: в ленте одна запись «Отправка договора отозвана» с датой прежней отправки; тип записи зарегистрирован');
    $stand->check(mb_strpos($recallText, 'К-ОТЗЫВ') === false && mb_strpos($recallText, 'Отзыв отправки') === false && mb_strpos($recallText, '7793000001') === false
        && mb_strpos($recallText, 'client@example.test') === false,
        'Д2-2а: текст записи не называет ни номер договора, ни сторону, ни получателя (лента клиента читается по правилам Д1-14)');
    $stand->check(!$in($q::CONTROL_SENT_UNSIGNED, $recall) && !$service->recallsSend($recall) && $reopenReason($recall) === 'Договор уже в работе.'
        && $recall->isSendableFile($sentFileId) && $recall->hasContractFile(),
        'Д2-2а: отозванный договор не числится «отправлен, не подписан», повторно отзывать нечего, файл договора на месте');
    $stand->check($basisBefore === false && $isBasis($recall) === false && $recall->getState() === CmsContract::STATE_DRAFT,
        'Д2-2а: основанием счёта черновик не был и после отзыва не стал (BillContracts::isBasis)');
    // The sides may be corrected again, and a new sending is a row of its own.
    $recallOther = $stand->contractor(['name' => 'ООО «Отзыв: другая сторона»', 'inn' => '7793000002'], $recallCompany);
    $edited = CmsContract::findOne((int)$recall->id);
    $edited->load(['CmsContract' => ['contractor_id' => (string)$recallOther->id, 'subject' => 'Предмет после отзыва']]);
    $stand->check($edited->save() && (int)CmsContract::findOne((int)$recall->id)->contractor_id === (int)$recallOther->id, 'Д2-2а: после возврата договор правится, сторона меняется');
    $secondSend = $service->markSent(CmsContract::findOne((int)$recall->id), ['sent_at' => $today + $day, 'method' => CmsContractSend::METHOD_PAPER, 'files' => [$token('recall-new.pdf')]]);
    $recall = CmsContract::findOne((int)$recall->id);
    $stand->check((int)$recall->getSends()->count() === 2 && (int)$secondSend->id !== (int)$firstSend->id && !CmsContractSend::findOne((int)$secondSend->id)->isRecalled
        && CmsContractSend::findOne((int)$firstSend->id)->isRecalled && (int)$recall->sent_at === $today + $day && $recall->send_method === CmsContractSend::METHOD_PAPER
        && $recall->snapshot_at && $recall->contractor_name === 'ООО «Отзыв: другая сторона»',
        'Д2-2а: новая отправка после возврата — отдельная запись; сводка договора — по ней, снимок — новой стороны');

    // A recalled sending through ЭДО confirms no signature and is not «the document at the operator».
    $edoRecall = $stand->contract($recallBase + ['number' => 'К-ОТЗЫВ-ЭДО']);
    $service->markSent($edoRecall, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'edo_external_id' => 'doc-recall']);
    $edoRecall = CmsContract::findOne((int)$edoRecall->id);
    $stand->check($edoRecall->hasSignProof() && $edoRecall->hasEdoSend() && $edoRecall->edoDocument() !== null && !$edoRecall->signed_our_at && $service->recallsSend($edoRecall),
        'Д2-2а: заготовка — отправка через ЭДО без нашей подписи подтверждает подписи, пока не отозвана');
    $service->reopen($edoRecall);
    $edoRecall = CmsContract::findOne((int)$edoRecall->id);
    $stand->check(!$edoRecall->hasSignProof() && !$edoRecall->hasEdoSend() && $edoRecall->edoDocument() === null && (int)$edoRecall->getSends()->count() === 1,
        'Д2-2а: отозванная отправка через ЭДО подписи не подтверждает и документом у оператора не считается; запись в истории есть');
    $service->signOur(CmsContract::findOne((int)$edoRecall->id), $today);
    $stand->check($is($caught(fn() => $service->signParty(CmsContract::findOne((int)$edoRecall->id), $today)), ContractException::class)
        && CmsContract::findOne((int)$edoRecall->id)->status === CmsContract::STATUS_DRAFT,
        'Д2-2а: вторая подпись без нового подтверждения отклонена — отозванный документ ЭДО не засчитан');

    // With a signature of either side: the rule of Д1 — a draft is not returned, nothing is recalled.
    $ourSigned = $stand->contract($recallBase + ['number' => 'К-ОТЗЫВ-НАША']);
    $service->markSent($ourSigned, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'sign_our' => true]);
    $ourSigned = CmsContract::findOne((int)$ourSigned->id);
    $stand->check($ourSigned->status === CmsContract::STATUS_DRAFT && $ourSigned->signed_our_at && $ourSigned->sent_at && !$service->recallsSend($ourSigned)
        && $reopenReason($ourSigned) === 'Договор уже в работе.' && $is($caught(fn() => $service->reopen(CmsContract::findOne((int)$ourSigned->id))), ContractException::class, 'уже в работе')
        && !$ourSigned->getSends()->one()->isRecalled && CmsContract::findOne((int)$ourSigned->id)->sent_at,
        'Д2-2а: ЭДО с «Подписан нами при отправке» — наша подпись есть: это не отзыв, действует правило Д1, отправка не тронута');
    $partySigned = $stand->contract($recallBase + ['number' => 'К-ОТЗЫВ-КОНТР']);
    $service->markSent($partySigned, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL]);
    $service->signParty(CmsContract::findOne((int)$partySigned->id), $today, [$token('recall-party-scan.pdf')]);
    $partySigned = CmsContract::findOne((int)$partySigned->id);
    $stand->check($partySigned->status === CmsContract::STATUS_DRAFT && $partySigned->signed_party_at && !$service->recallsSend($partySigned)
        && $reopenReason($partySigned) === 'Договор уже в работе.' && !$partySigned->getSends()->one()->isRecalled,
        'Д2-2а: подписан только контрагентом — подпись есть: отправка не отзывается, правило Д1');
    // A contract signed by both and returned by the rule of Д1: the signatures go, the sendings stay as they were.
    $bothSigned = $stand->contract($recallBase + ['number' => 'К-ОТЗЫВ-ОБЕ']);
    $service->markSent($bothSigned, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL]);
    $service->signOur(CmsContract::findOne((int)$bothSigned->id), $today, [$token('recall-both-our.pdf')]);
    $service->signParty(CmsContract::findOne((int)$bothSigned->id), $today, [$token('recall-both.pdf')]);
    $service->reopen(CmsContract::findOne((int)$bothSigned->id));
    $bothSigned = CmsContract::findOne((int)$bothSigned->id);
    $stand->check($bothSigned->status === CmsContract::STATUS_DRAFT && $bothSigned->sent_at && !$bothSigned->getSends()->one()->isRecalled
        && $feedCount($types::TYPE_REOPENED, $bothSigned) === 1 && $feedCount($types::TYPE_SEND_RECALLED, $bothSigned) === 0,
        'Д2-2а: возврат подписанного договора — прежнее правило Д1: история отправок и сводка остаются, отзыва нет');
    // A replacement and a child document.
    $recallOld = $stand->contract($recallBase + ['number' => 'К-ОТЗЫВ-СТАРЫЙ', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 30 * $day]);
    $recallNew = $stand->contract($recallBase + ['number' => 'К-ОТЗЫВ-НОВЫЙ', 'replaces_contract_id' => $recallOld->id]);
    $service->markSent($recallNew, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL]);
    $service->reopen(CmsContract::findOne((int)$recallNew->id));
    $recallOldNow = CmsContract::findOne((int)$recallOld->id);
    $stand->check(!CmsContract::findOne((int)$recallNew->id)->sent_at && (int)CmsContract::findOne((int)$recallNew->id)->replaces_contract_id === (int)$recallOld->id
        && $recallOldNow->getReplacedLastDay() === null && $recallOldNow->getState() === CmsContract::STATE_ACTIVE
        && $feedCount($types::TYPE_UNREPLACED, $recallOldNow) === 0 && $feedCount($types::TYPE_REPLACED, $recallOldNow) === 0,
        'Д2-2а: отзыв отправки договора-замены: ссылка «Заменяет договор» на месте, заменяемый договор действует как действовал, записей о замене нет');
    $recallChild = $stand->contract($recallBase + ['parent_id' => $recallOld->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'number' => 'ДС-ОТЗЫВ']);
    $service->markSent($recallChild, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL]);
    $service->reopen(CmsContract::findOne((int)$recallChild->id));
    $recallChild = CmsContract::findOne((int)$recallChild->id);
    $stand->check(!$recallChild->sent_at && !$recallChild->snapshot_at && $recallChild->getSends()->one()->isRecalled && (int)$recallChild->parent_id === (int)$recallOld->id
        && CmsContract::findOne((int)$recallOld->id)->status === CmsContract::STATUS_ACTIVE,
        'Д2-2а: отправленное и не подписанное доп. соглашение возвращается так же; основной договор не затронут');
    // Without the column of the recall (the code is installed before m261213_160000) the rule is off.
    $recallColumns = new ReflectionProperty(CmsContract::class, '_columns');
    $recallColumns->setAccessible(true);
    $recallKnown = $recallColumns->getValue();
    $noColumn = $stand->contract($recallBase + ['number' => 'К-ОТЗЫВ-БЕЗ-КОЛОНКИ']);
    $service->markSent($noColumn, ['sent_at' => $today, 'method' => CmsContractSend::METHOD_EMAIL]);
    try {
        $recallColumns->setValue(null, [CmsContractSend::tableName().'.recalled_at' => false] + $recallKnown);
        $stand->check(!CmsContractSend::hasRecallColumn() && !array_key_exists('recalled_at', CmsContractSend::actualCondition())
            && !$service->recallsSend(CmsContract::findOne((int)$noColumn->id)) && $reopenReason($noColumn) === 'Договор уже в работе.'
            && CmsContract::findOne((int)$noColumn->id)->hasContractMarks(),
            'Д2-2а: без колонки отзыва (миграция не применена) отправленный черновик не возвращается — прежнее правило, отправки читаются как раньше');
    } finally {
        $recallColumns->setValue(null, $recallKnown);
    }
    $stand->check($service->recallsSend(CmsContract::findOne((int)$noColumn->id)) && array_key_exists('recalled_at', CmsContractSend::actualCondition()), 'Д2-2а: с колонкой правило снова действует');

    // В12. A database without the columns of Д1-10: what depends on them is refused, not done halfway.
    $columns = new ReflectionProperty(CmsContract::class, '_columns');
    $columns->setAccessible(true);
    $known = $columns->getValue();
    $partial = $stand->contract(['cms_company_id' => $sideCompany->id, 'our_contractor_id' => $our->id, 'contractor_id' => $sideFirst->id, 'number' => 'К-ЧАСТИЧНО']);
    $service->signOur($partial, $today, [$token('partial-our.pdf')]);
    $service->signParty($partial, $today, [$token('partial-both.pdf')]);
    $service->reopen($partial);
    $partialOld = $stand->contract(['cms_company_id' => $sideCompany->id, 'our_contractor_id' => $our->id, 'contractor_id' => $sideFirst->id, 'number' => 'К-ЧАСТИЧНО-СТ',
        'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 30 * $day]);
    $partialNew = $stand->contract(['cms_company_id' => $sideCompany->id, 'our_contractor_id' => $our->id, 'contractor_id' => $sideFirst->id, 'number' => 'К-ЧАСТИЧНО-Н',
        'replaces_contract_id' => $partialOld->id]);
    $service->signOur($partialNew, $today, [$token('pn-our.pdf')]);
    try {
        foreach ([\skeeks\cms\models\CmsContractFile::tableName().'.stale_at', CmsContractSend::tableName().'.stale_at'] as $missing) {
            $columns->setValue(null, [$missing => false] + $known);
            $changing = CmsContract::findOne((int)$partial->id);
            $changing->load(['CmsContract' => ['contractor_id' => (string)$sideSecond->id]]);
            $refusal = $caught(fn() => $changing->save());
            $stand->check($is($refusal, \yii\base\UserException::class, CmsContract::NOT_MIGRATED_ERROR) && (int)CmsContract::findOne((int)$partial->id)->contractor_id === (int)$sideFirst->id,
                'В12: без колонки '.$missing.' смена стороны договора с подтверждениями отклоняется, а не проходит молча');
            $columns->setValue(null, $known);
        }
        $columns->setValue(null, [CmsContract::tableName().'.replaced_end_at' => false] + $known);
        $refusal = $caught(fn() => $service->signParty(CmsContract::findOne((int)$partialNew->id), $today, [$token('pn-both.pdf')]));
        $columns->setValue(null, $known);
        $stand->check($is($refusal, ContractException::class, CmsContract::NOT_MIGRATED_ERROR) && CmsContract::findOne((int)$partialNew->id)->status === CmsContract::STATUS_DRAFT
            && !CmsContract::findOne((int)$partialNew->id)->signed_party_at, 'В12: без колонки replaced_end_at заменяющий договор действующим не становится');
        // A draft without confirmations and a contract that replaces nothing are not blocked by missing columns.
        $columns->setValue(null, [\skeeks\cms\models\CmsContractFile::tableName().'.stale_at' => false, CmsContractSend::tableName().'.stale_at' => false,
            CmsContract::tableName().'.replaced_end_at' => false] + $known);
        $free = $stand->contract(['cms_company_id' => $sideCompany->id, 'our_contractor_id' => $our->id, 'contractor_id' => $sideFirst->id, 'number' => 'К-ЧАСТИЧНО-СВ']);
        $free->load(['CmsContract' => ['contractor_id' => (string)$sideSecond->id]]);
        $okSave = $free->save();
        $service->signOur($free, $today, [$token('free-our.pdf')]);
        $service->signParty($free, $today, [$token('free-both.pdf')]);
        $stand->check($okSave && CmsContract::findOne((int)$free->id)->status === CmsContract::STATUS_ACTIVE, 'В12: без колонок обычный договор (без подтверждений и замены) правится и подписывается как прежде');
    } finally {
        $columns->setValue(null, $known);
    }
    $changing = CmsContract::findOne((int)$partial->id);
    $changing->load(['CmsContract' => ['contractor_id' => (string)$sideSecond->id]]);
    $stand->check($changing->save() && !CmsContract::findOne((int)$partial->id)->hasSignProof(), 'В12: с колонками та же смена стороны проходит и снимает подтверждение');

    // В1 (owner's decision 11.12.2026). The start of an acting contract that has replaced another one is not changed
    // until the replacement is cancelled — by the form, past the rules, or by an agreement of the term.
    $startOld = $stand->contract($baseA + ['number' => 'ЗС-НАЧАЛО-СТ', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 100 * $day]);
    $startNew = $stand->contract($baseA + ['number' => 'ЗС-НАЧАЛО-Н', 'replaces_contract_id' => $startOld->id, 'start_at' => $real + 1 * $day, 'end_at' => $real + 300 * $day]);
    $startNew->load(['CmsContract' => ['start_at' => (string)($real + 3 * $day)]]);
    $stand->check($startNew->save(), 'В1: пока заменяющий договор — черновик, дата начала меняется свободно ('.json_encode($startNew->errors, JSON_UNESCAPED_UNICODE).')');
    $service->signOur($startNew, $real, [$token('start-our.pdf')]);
    $service->signParty(CmsContract::findOne((int)$startNew->id), $real, [$token('start-both.pdf')]);
    $oldLast = (int)CmsContract::findOne((int)$startOld->id)->replaced_end_at;
    $acting = CmsContract::findOne((int)$startNew->id);
    foreach ([$real + 10 * $day => 'позже', $real + 1 * $day => 'раньше'] as $moved => $where) {
        $acting->load(['CmsContract' => ['start_at' => (string)$moved]]);
        $stand->check(!$acting->save() && $acting->getFirstError('start_at') === CmsContract::REPLACER_START_ERROR
            && mb_strpos(CmsContract::REPLACER_START_ERROR, 'ЗС-НАЧАЛО-СТ') === false && (int)CmsContract::findOne((int)$startNew->id)->start_at === $real + 3 * $day
            && (int)CmsContract::findOne((int)$startOld->id)->replaced_end_at === $oldLast, 'В1: перенос начала действующего заменяющего договора ('.$where.') формой отклонён, даты обоих прежние');
        $acting = CmsContract::findOne((int)$startNew->id);
    }
    $acting->start_at = $real + 10 * $day;
    $stand->check($is($caught(fn() => $acting->save(false)), \yii\base\UserException::class, 'дату начала изменить нельзя'), 'В1: и мимо правил формы (save(false)) начало не переносится');
    $acting = CmsContract::findOne((int)$startNew->id);
    $acting->load(['CmsContract' => ['subject' => 'правка без даты', 'end_at' => (string)($real + 320 * $day)]]);
    $stand->check($acting->save(), 'В1: прочая правка такого договора (предмет, окончание) проходит ('.json_encode($acting->errors, JSON_UNESCAPED_UNICODE).')');
    $termAgreement = $stand->contract(['parent_id' => $startNew->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'number' => 'ЗС-ДС', 'status' => CmsContract::STATUS_ACTIVE]);
    $stand->check($is($caught(fn() => $service->changeParentTerm($termAgreement, $real + 10 * $day, null)), ContractException::class, 'дату начала изменить нельзя')
        && (int)CmsContract::findOne((int)$startNew->id)->start_at === $real + 3 * $day, 'В1: доп. соглашение о сроке начало такого договора не переносит');
    $byForm = new CmsContract();
    $byForm->load(['CmsContract' => ['parent_id' => (string)$startNew->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'cms_contract_type_id' => (string)$stand->type()->id,
        'number' => 'ЗС-ДС-2', 'parentStartAt' => (string)($real + 10 * $day)]]);
    $stand->check(!$byForm->validate() && $byForm->getFirstError('parentStartAt') === CmsContract::REPLACER_START_ERROR, 'В1: форма доп. соглашения с новым началом основного договора — отказ у поля');
    $service->changeParentTerm($termAgreement, null, $real + 400 * $day);
    $stand->check((int)CmsContract::findOne((int)$startNew->id)->end_at === $real + 400 * $day, 'В1: окончание срока доп. соглашением меняется как прежде');
    // After the replacement is cancelled the start is free again.
    $service->reopen(CmsContract::findOne((int)$startNew->id));
    $service->unreplace(CmsContract::findOne((int)$startOld->id));
    $freed = CmsContract::findOne((int)$startNew->id);
    $freed->load(['CmsContract' => ['start_at' => (string)($real + 10 * $day)]]);
    $stand->check($freed->save() && (int)CmsContract::findOne((int)$startNew->id)->start_at === $real + 10 * $day,
        'В1: после возврата в работу и отмены замены дата начала меняется ('.json_encode($freed->errors, JSON_UNESCAPED_UNICODE).')');

    // Б4. The feed of a main contract does not name an agreement its reader may not see.
    $termMain = $stand->contract($base + ['number' => 'К-СРОК', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 30 * $day, 'end_at' => $real + 300 * $day,
        'worker_id' => $stand->worker->id]);
    $secret = $stand->contract(['parent_id' => $termMain->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'number' => 'ДС-СЕКРЕТ-77', 'status' => CmsContract::STATUS_ACTIVE,
        'worker_id' => $stand->admin->id]);
    $service->changeParentTerm($secret, null, $real + 500 * $day);
    $termLog = CmsLog::find()->andWhere(['log_type' => \skeeks\cms\contract\ContractFeed::TYPE_TERM_CHANGED, 'sub_model_id' => $termMain->id])->orderBy(['id' => SORT_DESC])->one();
    $sees = static fn($user, CmsContract $one): bool => CmsContract::find()->forManager($user)->andWhere([CmsContract::tableName().'.id' => (int)$one->id])->exists();
    $stand->check($sees($stand->worker, $termMain) && !$sees($stand->worker, $secret), 'заготовка: сотрудник видит основной договор и не видит соглашение');
    $stand->check($termLog && mb_strpos((string)$termLog->comment, 'ДС-СЕКРЕТ-77') === false && mb_strpos((string)$termLog->comment, 'Срок изменён доп. соглашением: было') === 0
        && (int)$termLog->data['addendum_id'] === (int)$secret->id && mb_strpos(json_encode($termLog->toArray(), JSON_UNESCAPED_UNICODE), 'ДС-СЕКРЕТ-77') === false,
        'Б4: запись ленты основного договора о смене срока номер соглашения не хранит — только сроки и id в данных');
    $renderer = new \skeeks\cms\log\ContractLogRenderer();
    $stand->check(mb_strpos(implode(' ', $renderer->entry($termLog)->details), 'ДС-СЕКРЕТ-77') !== false, 'Б4: администратору лента называет соглашение ссылкой');
    $stand->actAs($stand->worker);
    $stand->check(mb_strpos(implode(' ', $renderer->entry($termLog)->details), 'ДС-СЕКРЕТ-77') === false, 'Б4: сотруднику, который соглашения не видит, оно не названо');
    $stand->actAs($stand->admin);
    // An entry written before the fix: the migration takes the number out of the stored text.
    $oldLog = \skeeks\cms\contract\ContractFeed::write($termMain, \skeeks\cms\contract\ContractFeed::TYPE_TERM_CHANGED,
        'Срок изменён доп. соглашением № ДС-СЕКРЕТ-78: было с 01.01.2026 по 31.12.2026, стало с 01.01.2026 по 31.12.2027', ['addendum_id' => (int)$secret->id]);
    require_once Yii::getAlias('@skeeks/cms/migrations/m261211_150000__update_cms_log__contract_term_changed.php');
    $fixLog = new m261211_150000__update_cms_log__contract_term_changed(['db' => $db, 'compact' => true]);
    $fixLog->safeUp();
    $fixLog->safeUp();
    $stand->check((string)CmsLog::findOne((int)$oldLog->id)->comment === 'Срок изменён доп. соглашением: было с 01.01.2026 по 31.12.2026, стало с 01.01.2026 по 31.12.2027',
        'Б4: у прежних записей миграция убирает номер соглашения из текста (повтор ничего не меняет)');

    // 7k. Step Д1-12: the replacement is applied whichever of the two contracts becomes active later.
    // а) The replaced contract is returned to work and signed again while its replacer acts.
    $lateOld = $stand->contract($rBase + ['number' => 'ЗП-СТАРЫЙ-А', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $real - 100 * $day]);
    $lateNew = $stand->contract($rBase + ['number' => 'ЗП-НОВЫЙ-А', 'replaces_contract_id' => $lateOld->id, 'start_at' => $real - 2 * $day]);
    $service->signOur($lateNew, $real, [$token('late-a-our.pdf')]);
    $service->signParty(CmsContract::findOne((int)$lateNew->id), $real, [$token('late-a-both.pdf')]);
    $lateOld = CmsContract::findOne((int)$lateOld->id);
    $stand->check($lateOld->getState() === CmsContract::STATE_REPLACED && $feedCount($types::TYPE_REPLACED, $lateOld) === 1, 'заготовка: старый заменён действующим новым');
    $service->reopen($lateOld);
    $lateOld = CmsContract::findOne((int)$lateOld->id);
    $stand->check($lateOld->status === CmsContract::STATUS_DRAFT && $lateOld->replacedLastDay === null, 'заготовка: заменённый возвращён в работу — он черновик, отметка снята');
    $service->signOur($lateOld, $real, [$token('late-a-old-our.pdf')]);
    $stand->check(CmsContract::findOne((int)$lateOld->id)->replacedLastDay === null, 'Д1-12 (а): первая подпись возвращённого договора замену не применяет — он ещё черновик');
    $service->signParty(CmsContract::findOne((int)$lateOld->id), $real, [$token('late-a-old-both.pdf')]);
    $lateOld = CmsContract::findOne((int)$lateOld->id);
    $stand->check($lateOld->status === CmsContract::STATUS_ACTIVE && (int)$lateOld->replaced_end_at === CmsContract::dayBefore($real - 2 * $day)
        && $lateOld->getState() === CmsContract::STATE_REPLACED,
        'Д1-12 (а): заменённый договор вернули в работу и подписали заново — он снова «Заменён» днём раньше начала действующего нового');
    $lateOldLog = $feedLast($types::TYPE_REPLACED, $lateOld);
    $lateNewLog = $feedLast($types::TYPE_REPLACES, $lateNew);
    $stand->check($feedCount($types::TYPE_REPLACED, $lateOld) === 2 && $feedCount($types::TYPE_REPLACES, $lateNew) === 2
        && mb_strpos($lateOldLog->comment, 'ЗП-НОВЫЙ-А') === false && mb_strpos($lateNewLog->comment, 'ЗП-СТАРЫЙ-А') === false
        && (int)$lateOldLog->data['other_contract_id'] === (int)$lateNew->id && (int)$lateNewLog->data['other_contract_id'] === (int)$lateOld->id,
        'Д1-12 (а): записи в лентах обоих договоров — как при обычной замене, другой договор в тексте не назван');
    $stand->check(!$service->can(ContractService::ACTION_UNREPLACE, $lateOld) && !$service->can(ContractService::ACTION_REFUSE, $lateOld)
        && !$service->can(ContractService::ACTION_TERMINATE, $lateOld),
        'Д1-12 (а): возврат в работу не обходит запреты заменённого договора — «Отменить замену», отказ и расторжение по-прежнему отклоняются');

    // б) The new contract was signed first, while the one it replaces was a draft.
    $draftOld = $stand->contract($rBase + ['number' => 'ЗП-СТАРЫЙ-Б', 'end_at' => $real + 300 * $day]);
    $draftNew = $stand->contract($rBase + ['number' => 'ЗП-НОВЫЙ-Б', 'replaces_contract_id' => $draftOld->id, 'start_at' => $real + 7 * $day]);
    $service->signOur($draftNew, $real, [$token('late-b-our.pdf')]);
    $service->signParty(CmsContract::findOne((int)$draftNew->id), $real, [$token('late-b-both.pdf')]);
    $stand->check(CmsContract::findOne((int)$draftNew->id)->status === CmsContract::STATUS_ACTIVE && CmsContract::findOne((int)$draftOld->id)->replacedLastDay === null
        && !$feedCount($types::TYPE_REPLACED, $draftOld), 'Д1-12 (б): новый подписан первым — у черновика старого отметки нет');
    // В1 is not a loophole here: while the old one is a draft nothing was ended, and the start of the new one is free.
    $freeStart = CmsContract::findOne((int)$draftNew->id);
    $freeStart->load(['CmsContract' => ['start_at' => (string)($real + 5 * $day)]]);
    $stand->check($freeStart->save(), 'Д1-12 (б): пока старый — черновик, начало действующего нового меняется ('.json_encode($freeStart->errors, JSON_UNESCAPED_UNICODE).')');
    // Now the old one is signed: the replacement is applied by the current start of the new one.
    $service->signOur(CmsContract::findOne((int)$draftOld->id), $real, [$token('late-b-old-our.pdf')]);
    $service->signParty(CmsContract::findOne((int)$draftOld->id), $real, [$token('late-b-old-both.pdf')]);
    $draftOld = CmsContract::findOne((int)$draftOld->id);
    $stand->check($draftOld->status === CmsContract::STATUS_ACTIVE && (int)$draftOld->replaced_end_at === $real + 4 * $day && (int)$draftOld->end_at === $real + 300 * $day
        && $draftOld->getState() === CmsContract::STATE_ACTIVE && $draftOld->getState($real + 5 * $day) === CmsContract::STATE_REPLACED,
        'Д1-12 (б): старый подписан позже нового — замена применена по текущей дате начала нового, до неё старый действует');
    $stand->check($feedCount($types::TYPE_REPLACED, $draftOld) === 1 && $feedCount($types::TYPE_REPLACES, $draftNew) === 1
        && mb_strpos($feedLast($types::TYPE_REPLACED, $draftOld)->comment, 'ЗП-НОВЫЙ-Б') === false, 'Д1-12 (б): по одной записи в ленте каждого, новый договор в тексте не назван');
    $movedStart = CmsContract::findOne((int)$draftNew->id);
    $movedStart->load(['CmsContract' => ['start_at' => (string)($real + 9 * $day)]]);
    $stand->check(!$movedStart->save() && $movedStart->getFirstError('start_at') === CmsContract::REPLACER_START_ERROR,
        'Д1-12 (б): после применённой замены начало нового снова не переносится (В1)');
    // A second signature of the old one when the replacer no longer acts: nothing to apply.
    $idleOld = $stand->contract($rBase + ['number' => 'ЗП-СТАРЫЙ-В']);
    $idleNew = $stand->contract($rBase + ['number' => 'ЗП-НОВЫЙ-В', 'replaces_contract_id' => $idleOld->id]);
    $service->signOur($idleNew, $real, [$token('late-c-our.pdf')]);
    $service->signParty(CmsContract::findOne((int)$idleNew->id), $real, [$token('late-c-both.pdf')]);
    $service->terminate(CmsContract::findOne((int)$idleNew->id), $real, 'проверка');
    $service->signOur(CmsContract::findOne((int)$idleOld->id), $real, [$token('late-c-old-our.pdf')]);
    $service->signParty(CmsContract::findOne((int)$idleOld->id), $real, [$token('late-c-old-both.pdf')]);
    $stand->check(CmsContract::findOne((int)$idleOld->id)->status === CmsContract::STATUS_ACTIVE && CmsContract::findOne((int)$idleOld->id)->replacedLastDay === null,
        'Д1-12: заменитель расторгнут — старый, подписанный позже, действует по своему сроку');
    // A draft replacer does nothing either, and a child document takes no part.
    $waitOld = $stand->contract($rBase + ['number' => 'ЗП-СТАРЫЙ-Г']);
    $stand->contract($rBase + ['number' => 'ЗП-НОВЫЙ-Г', 'replaces_contract_id' => $waitOld->id]);
    $service->signOur($waitOld, $real, [$token('late-d-our.pdf')]);
    $service->signParty(CmsContract::findOne((int)$waitOld->id), $real, [$token('late-d-both.pdf')]);
    $stand->check(CmsContract::findOne((int)$waitOld->id)->replacedLastDay === null, 'Д1-12: заменитель — черновик: старый действует как прежде');
    // The row of a contract is read by the locking query itself (the review, п. 6): the state stored now, not a snapshot.
    $stand->check(CmsContract::findLocked((int)$waitOld->id)->status === CmsContract::STATUS_ACTIVE && CmsContract::findLocked(0) === null,
        'Д1-12: строка договора под блокировкой читается самим блокирующим запросом');

    // 7l. Step Д1-15 (owner's remark 12.12.2026): the file of the contract itself is needed before any mark of a
    // sending — through ЭДО too — and before any signature. A signed copy is still not needed with ЭДО.
    $fileError = CmsContract::CONTRACT_FILE_ERROR;
    $refusal = static function (callable $call): ?string {
        try {
            $call();
        } catch (ContractException | \yii\base\UserException $e) {
            return $e->getMessage();
        }

        return null;
    };
    $fresh = static fn(CmsContract $one): CmsContract => CmsContract::findOne((int)$one->id);
    $edo = ['method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc'];
    $bare15 = $stand->contract($base + ['number' => 'ФД-БЕЗ-ФАЙЛА', 'text_file' => false]);
    $stand->check(!$bare15->hasContractFile() && $bare15->contractFileError() === $fileError, 'Д1-15: у черновика без файлов нет файла договора — он создаётся и правится без него');
    $bare15->subject = 'правка черновика без файла';
    $stand->check($bare15->save(), 'Д1-15: черновик без файла сохраняется ('.json_encode($bare15->errors, JSON_UNESCAPED_UNICODE).')');
    $stand->check($refusal(fn() => $service->markSent($fresh($bare15), ['sent_at' => $today] + $edo)) === $fileError
        && !$fresh($bare15)->sent_at && !$fresh($bare15)->getSends()->exists(), 'Д1-15: отправка через ЭДО без файла договора — отказ, ничего не записано');
    $stand->check($refusal(fn() => $service->markSent($fresh($bare15), ['sent_at' => $today, 'sign_our' => true] + $edo)) === $fileError && !$fresh($bare15)->signed_our_at,
        'Д1-15: отправка через ЭДО с нашей подписью одним действием без файла — отказ');
    foreach ([CmsContractSend::METHOD_EMAIL => 'почтой', CmsContractSend::METHOD_PAPER => 'на бумаге'] as $method => $how) {
        $stand->check($refusal(fn() => $service->markSent($fresh($bare15), ['sent_at' => $today, 'method' => $method])) === $fileError, 'Д1-15: отправка '.$how.' без файла — тот же отказ');
    }
    $stand->check($refusal(fn() => $service->signOur($fresh($bare15), $today)) === $fileError && $refusal(fn() => $service->signParty($fresh($bare15), $today)) === $fileError
        && !$fresh($bare15)->signed_our_at && !$fresh($bare15)->signed_party_at, 'Д1-15: подпись нами и контрагентом без файла договора — отказ');
    $stand->check($refusal(fn() => $service->signParty($fresh($bare15), $today, [], ['edo_operator' => 'diadoc'])) === $fileError && !$fresh($bare15)->getSends()->exists(),
        'Д1-15: подпись с подтверждением ЭДО без файла — отказ, отправка через ЭДО не записана');
    // «Другое» is not the contract; a copy signed with other sides is not either.
    $service->attach($fresh($bare15), [$token('doverennost.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_OTHER);
    $stand->check(!$fresh($bare15)->hasContractFile() && $refusal(fn() => $service->markSent($fresh($bare15), ['sent_at' => $today] + $edo)) === $fileError,
        'Д1-15: файл «Другое» файлом договора не считается');
    $stale15 = $stand->contract($base + ['number' => 'ФД-ДО-СМЕНЫ', 'text_file' => false]);
    $staleFile = $stale15->attachFiles([$token('old-signed.pdf')], \skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)[0];
    $db->createCommand()->update(\skeeks\cms\models\CmsContractFile::tableName(), ['stale_at' => time()], ['id' => $staleFile->id])->execute();
    $stand->check(!$fresh($stale15)->hasContractFile() && $refusal(fn() => $service->signOur($fresh($stale15), $today)) === $fileError,
        'Д1-15: экземпляр «до смены сторон» файлом договора не считается');
    // With the text of the contract: ЭДО needs no signed copy (the decision of 11.12.2026 stands).
    $service->attach($fresh($bare15), [$token('dogovor.docx')]);
    $stand->check($fresh($bare15)->hasContractFile(), 'Д1-15: текст договора — файл договора');
    $service->markSent($fresh($bare15), ['sent_at' => $today, 'sign_our' => true] + $edo);
    $service->signParty($fresh($bare15), $today);
    $done = $fresh($bare15);
    $stand->check($done->status === CmsContract::STATUS_ACTIVE && $done->hasSignProof() && !$done->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH)
        && !$done->roleFileIds(\skeeks\cms\models\CmsContractFile::ROLE_SCAN), 'Д1-15: с текстом договора отправка через ЭДО и обе подписи проходят без подписанного экземпляра');
    // The file may come with the action itself.
    $withSend = $stand->contract($base + ['number' => 'ФД-С-ОТПРАВКОЙ', 'text_file' => false]);
    $service->markSent($fresh($withSend), ['sent_at' => $today, 'files' => [$token('sent.pdf')]] + $edo);
    $stand->check($fresh($withSend)->sent_at && $fresh($withSend)->hasContractFile(), 'Д1-15: файл, приложенный в окне отправки через ЭДО, — файл договора');
    $withSign = $stand->contract($base + ['number' => 'ФД-С-ПОДПИСЬЮ', 'text_file' => false]);
    $service->signOur($fresh($withSign), $today, [$token('signed-our.pdf')]);
    $stand->check($fresh($withSign)->signed_our_at && $fresh($withSign)->hasContractFile(), 'Д1-15: подписанный экземпляр, приложенный при подписи, — файл договора');
    // Д1-16: a signature confirmed by ЭДО that brings the file itself — the file of the mark counts (the sending is
    // recorded before the files are attached, and must not refuse because of that order).
    $signWithFile = $stand->contract($base + ['number' => 'ФД-ПОДПИСЬ-ЭДО-ФАЙЛ', 'text_file' => false]);
    $service->signParty($fresh($signWithFile), $today, [$token('party-scan.pdf')], ['edo_operator' => 'diadoc']);
    $stand->check($fresh($signWithFile)->signed_party_at && $fresh($signWithFile)->hasContractFile() && (int)$fresh($signWithFile)->getSends()->count() === 1,
        'Д1-16: подпись с подтверждением ЭДО и файлом в той же отметке — файл отметки засчитан, отправка записана');
    // The windows say the same at the files field.
    foreach ([ContractService::ACTION_SENT => ['method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc'], ContractService::ACTION_SIGN_OUR => [], ContractService::ACTION_SIGN_PARTY => []] as $windowAction => $input) {
        $window = new \skeeks\cms\contract\ContractActionForm(['contract' => $stand->contract($base + ['number' => 'ФД-ОКНО-'.$windowAction, 'text_file' => false]), 'action' => $windowAction]);
        $window->load(['ContractAction' => ['date' => (string)$today, 'files' => ''] + $input]);
        $stand->check($window->apply() === false && $window->getFirstError('files') === $fileError && count($window->getErrors()) === 1 && $window->needsContractFile(),
            'Д1-15: окно «'.$windowAction.'» без файла договора — один отказ у поля файла');
    }
    // An appendix needs its own file: the file of the main contract does not replace it.
    $child15 = $stand->contract(['parent_id' => $done->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => 'ФД-ПРИЛ', 'text_file' => false]);
    $stand->check($refusal(fn() => $service->markSent($fresh($child15), ['sent_at' => $today] + $edo)) === $fileError && $refusal(fn() => $service->signOur($fresh($child15), $today)) === $fileError,
        'Д1-15: приложение без собственного файла не отправляется и не подписывается, хотя у основного договора файл есть');
    // Entered as active at once: the file of the form is «Другое».
    $activeOther = new CmsContract();
    $activeOther->load(['CmsContract' => ['cms_contract_type_id' => (int)$stand->type()->id, 'cms_company_id' => $company->id, 'number' => 'ФД-ДЕЙСТВ', 'status' => CmsContract::STATUS_ACTIVE,
        'newFiles' => [$token('letter.pdf')], 'newFilesOther' => '1']]);
    $stand->check(!$activeOther->save() && $activeOther->hasErrors('newFiles') && !$activeOther->hasContractFile() && $activeOther->contractFileError() === $fileError
        && !CmsContract::find()->andWhere(['number' => 'ФД-ДЕЙСТВ', 'cms_company_id' => $company->id])->exists(),
        'Д1-15: договор, внесённый сразу действующим с файлом «Другое», не сохраняется: файла договора (он же подтверждение подписи) нет');
    // The last file of a sent or signed contract is not removed; of a draft that was never sent it is.
    $sentOne = $fresh($withSend);
    $sentFileId = (int)$sentOne->sendableFiles()->select('storage_file_id')->scalar();
    $sentOne->load(['CmsContract' => ['fileRoles' => [$sentFileId => CmsContract::FILE_DELETE]]]);
    $stand->check(!$sentOne->save() && $sentOne->getFirstError('newFiles') === CmsContract::CONTRACT_FILE_KEEP_ERROR && $fresh($withSend)->ownsStorageFile($sentFileId),
        'Д1-15: последний файл отправленного договора формой не удаляется');
    $past = $fresh($withSend);
    $past->load(['CmsContract' => ['fileRoles' => [$sentFileId => CmsContract::FILE_DELETE]]]);
    $stand->check($refusal(fn() => $past->save(false)) === CmsContract::CONTRACT_FILE_KEEP_ERROR && $fresh($withSend)->ownsStorageFile($sentFileId)
        && \skeeks\cms\models\CmsStorageFile::find()->andWhere(['id' => $sentFileId])->exists() && !in_array($sentFileId, \skeeks\cms\contract\ContractFileRemoval::pending(), true),
        'Д1-15: тот же отказ мимо правил формы — связь на месте, файл не удалён и в очередь удаления не поставлен');
    $replaceLast = $fresh($withSend);
    $replaceLast->load(['CmsContract' => ['fileRoles' => [$sentFileId => CmsContract::FILE_DELETE], 'newFiles' => [$token('sent-v2.pdf')]]]);
    $stand->check($replaceLast->save() && $fresh($withSend)->hasContractFile() && !$fresh($withSend)->ownsStorageFile($sentFileId),
        'Д1-15: заменить последний файл новым в той же форме можно ('.json_encode($replaceLast->errors, JSON_UNESCAPED_UNICODE).')');
    $plainDraft = $stand->contract($base + ['number' => 'ФД-ЧЕРНОВИК', 'text_file' => false]);
    $draftFileId = (int)$plainDraft->attachFiles([$token('draft.docx')], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
    $plainDraft = $fresh($plainDraft);
    $plainDraft->load(['CmsContract' => ['fileRoles' => [$draftFileId => CmsContract::FILE_DELETE]]]);
    $stand->check($plainDraft->save() && !$fresh($plainDraft)->hasContractFile(), 'Д1-15: у черновика, который не отправляли и не подписывали, последний файл удаляется свободно');
    // A contract marked before the rule: no file, nothing is repaired — the card warns.
    $legacy15 = $stand->contract($base + ['number' => 'ФД-ПРЕЖНИЙ', 'text_file' => false]);
    $db->createCommand()->update(CmsContract::tableName(), ['sent_at' => $today, 'send_method' => CmsContractSend::METHOD_EDO, 'signed_our_at' => $today], ['id' => $legacy15->id])->execute();
    $legacy15 = $fresh($legacy15);
    $stand->check($legacy15->lacksContractFile() && !$fresh($bare15)->lacksContractFile() && !$fresh($plainDraft)->lacksContractFile(),
        'Д1-15: договор с отметкой отправки или подписи без файла — «нет файла договора»; черновик без отметок и договор с файлом — нет');
    $legacy15->subject = 'правка прежнего договора без файла';
    $stand->check($legacy15->save() && $fresh($legacy15)->signed_our_at == $today, 'Д1-15: прежний договор без файла правится, его отметки не пересчитываются ('.json_encode($legacy15->errors, JSON_UNESCAPED_UNICODE).')');
    $stand->check($refusal(fn() => $service->signParty($fresh($legacy15), $today, [], ['edo_operator' => 'diadoc'])) === $fileError,
        'Д1-15: и следующая отметка такого договора без файла не ставится');
    $stand->check(CmsContract::find()->withoutContractFile()->andWhere([CmsContract::tableName().'.id' => [(int)$legacy15->id, (int)$bare15->id, (int)$plainDraft->id]])->select('id')->column() == [(int)$legacy15->id],
        'Д1-15: выборка «нет файла договора» — то же правило в SQL');

    // 8. Deleting: a draft without children only.
    $stand->check($draft->deleteError() !== null, 'договор с дочерними документами не удаляется');
    $lonely = $stand->contract($base + ['number' => 'Д-3']);
    $stand->check($lonely->deleteError() === null && $lonely->delete() !== false, 'черновик без дочерних удаляется');
    $stand->check($withStart->deleteError() !== null, 'не черновик не удаляется');

    echo 'OK contract-states: '.$stand->checks." checks\n";
} catch (\Throwable $e) {
    echo get_class($e).': '.$e->getMessage().' ('.$e->getFile().':'.$e->getLine().")\n";
    $transaction->rollBack();
    exit(1);
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
