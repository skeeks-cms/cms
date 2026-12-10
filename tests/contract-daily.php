<?php
/**
 * Договоры (Д1-2): the daily job (contract\ContractDaily, the agent cms/contract/daily).
 *
 * - auto-prolongation: an active main contract with auto-prolongation whose term is over gets
 *   the next term, a missed period is caught up; a refusal, an empty `prolong_months`, a draft
 *   and a contract whose last day is today are not prolonged; the feed gets «Продлён»;
 * - a refusal whose planned last day has passed becomes terminated (the last day is included);
 * - reminders to the responsible (without one — to the author): the contract is prolonged,
 *   expired, the deadline to refuse the prolongation comes, sent and not signed for 7 days and
 *   then once every 7 days — every event once (`eventKey`), a repeated run tells nothing;
 * - the recipient is an acting employee who still sees the contract.
 *
 * The stand database, rolled back; the moment of every run is given explicitly.
 *
 * CONTRACT_DAILY_TEST=local php tests/contract-daily.php
 */
if (getenv('CONTRACT_DAILY_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_DAILY_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';

use skeeks\cms\contract\ContractDaily;
use skeeks\cms\contract\ContractFeed;
use skeeks\cms\contract\ContractService;
use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\models\CmsLog;
use skeeks\cms\models\CmsWebNotify;

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
try {
    $admin = $stand->admin;
    $worker = $stand->worker;
    $service = ContractService::instance();
    $daily = new ContractDaily();
    $today = CmsContract::today();
    $day = CmsContract::DAY;
    // Noon of today: every day boundary is far from the moment of the run.
    $now = $today + 12 * 3600;
    $shift = static fn(int $days): int => (new DateTimeImmutable('@'.$today))->setTimezone(CmsContract::dayTimeZone())->modify(($days >= 0 ? '+' : '').$days.' days')->setTime(0, 0)->getTimestamp();

    $stand->actAs($admin);
    $company = $stand->company('ежедневное задание');
    CrmAccess::instance()->grantLink('company', (int)$company->id, (int)$worker->id, CrmAccess::LEVEL_FULL);
    CrmAccess::instance()->resetMemo();
    $n = 0;
    $contract = static function (array $attributes) use ($stand, $company, $worker, $today, $day, &$n): CmsContract {
        return $stand->contract($attributes + ['cms_company_id' => $company->id, 'number' => 'ЕЖЕДН-'.(++$n), 'worker_id' => $worker->id,
            'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 800 * $day]);
    };
    $fresh = static fn(CmsContract $model): CmsContract => CmsContract::findOne((int)$model->id);
    $notes = static fn(CmsContract $model, string $kind, ?int $userId = null): array => CmsWebNotify::find()
        ->andWhere(['like', 'event_key', $kind.':'.(int)$model->id.':%', false])->andFilterWhere(['cms_user_id' => $userId])->orderBy(['id' => SORT_ASC])->all();
    $feed = static fn(CmsContract $model, string $type): array => CmsLog::find()
        ->andWhere(['log_type' => $type, 'sub_model_code' => $model->skeeksModelCode, 'sub_model_id' => (int)$model->id])->all();

    $kinds = Yii::$app->notifications->kindList;
    $stand->check(isset($kinds[ContractDaily::KIND_PROLONGED], $kinds[ContractDaily::KIND_EXPIRED], $kinds[ContractDaily::KIND_REFUSAL_DEADLINE], $kinds[ContractDaily::KIND_UNSIGNED])
        && $kinds[ContractDaily::KIND_UNSIGNED]['audience'] === 'worker', 'четыре вида уведомлений о договорах зарегистрированы для сотрудников');
    $stand->check(isset(ContractFeed::labels()[ContractFeed::TYPE_PROLONGED]) && isset(Yii::$app->skeeks->logTypes[ContractFeed::TYPE_PROLONGED]), 'тип записи ленты «Продлён» зарегистрирован');

    // ---------------------------------------------------------------- auto-prolongation
    $over = $contract(['end_at' => $shift(-1), 'is_auto_prolong' => 1, 'prolong_months' => 12]);
    $lastDay = $contract(['end_at' => $shift(0), 'is_auto_prolong' => 1, 'prolong_months' => 12]);
    $missed = $contract(['end_at' => $shift(-760), 'is_auto_prolong' => 1, 'prolong_months' => 12]);
    $noMonths = $contract(['end_at' => $shift(-1), 'is_auto_prolong' => 1, 'prolong_months' => null]);
    $manual = $contract(['end_at' => $shift(-1), 'is_auto_prolong' => 0]);
    $oldExpired = $contract(['end_at' => $shift(-60), 'is_auto_prolong' => 0]);
    $draft = $contract(['end_at' => $shift(-1), 'is_auto_prolong' => 1, 'prolong_months' => 12, 'status' => CmsContract::STATUS_DRAFT]);
    $refusedAuto = $contract(['end_at' => $shift(-1), 'is_auto_prolong' => 1, 'prolong_months' => 12]);
    $service->refuse($refusedAuto, $shift(-20), CmsContract::SIDE_PARTY, $shift(10));

    // ---------------------------------------------------------------- refusal → terminated
    $refusalOver = $contract(['end_at' => $shift(300)]);
    $service->refuse($refusalOver, $shift(-30), CmsContract::SIDE_OUR, $shift(-1));
    $refusalLastDay = $contract(['end_at' => $shift(300)]);
    $service->refuse($refusalLastDay, $shift(-30), CmsContract::SIDE_OUR, $shift(0));
    $childDraft = $stand->contract(['parent_id' => $refusalOver->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => 'П-1']);

    // ---------------------------------------------------------------- reminders
    // The last day to refuse is in 10 days (the term ends in 20, the notice is 10); the reminder starts 14 days before it.
    $deadlineSoon = $contract(['end_at' => $shift(20), 'is_auto_prolong' => 1, 'prolong_months' => 12, 'notice_days' => 10, 'remind_days' => 14]);
    $deadlineFar = $contract(['end_at' => $shift(60), 'is_auto_prolong' => 1, 'prolong_months' => 12, 'notice_days' => 10, 'remind_days' => 14]);
    $sent = static function (CmsContract $model, int $at) use ($service) {
        $service->markSent($model, ['sent_at' => $at, 'method' => CmsContractSend::METHOD_EMAIL, 'recipient' => 'проверка']);
    };
    $unsigned = $contract(['status' => CmsContract::STATUS_DRAFT]);
    $sent($unsigned, $shift(-8));
    $unsignedFresh = $contract(['status' => CmsContract::STATUS_DRAFT]);
    $sent($unsignedFresh, $shift(-3));
    $unsignedOurs = $contract(['status' => CmsContract::STATUS_DRAFT]);
    $sent($unsignedOurs, $shift(-15));
    $service->signOur($unsignedOurs, $shift(-14));
    // The author gets the reminder when there is no responsible, or the responsible no longer works.
    $noWorker = $contract(['status' => CmsContract::STATUS_DRAFT, 'worker_id' => null]);
    CmsContract::updateAll(['worker_id' => null], ['id' => (int)$noWorker->id]);
    $sent($fresh($noWorker), $shift(-8));
    $nobody = $contract(['status' => CmsContract::STATUS_DRAFT]);
    $sent($nobody, $shift(-8));
    CmsContract::updateAll(['worker_id' => null, 'created_by' => null], ['id' => (int)$nobody->id]);

    $stand->check($daily->recipient($fresh($over)) === (int)$worker->id, 'получатель — ответственный за договор');
    $stand->check($daily->recipient($fresh($noWorker)) === (int)$admin->id, 'без ответственного получатель — автор договора');
    $stand->check($daily->recipient($fresh($nobody)) === null, 'без ответственного и автора уведомлять некого');

    // «Своё» by the responsible or the author is seen without a link to the client (contract-access-stand.php),
    // so the visibility check of the recipient holds for both; it guards a later change of that rule.
    $hiddenCompany = $stand->company('ежедневное задание: клиент без связи');
    $hidden = $stand->contract(['cms_company_id' => $hiddenCompany->id, 'number' => 'ЕЖЕДН-БЕЗ-СВЯЗИ', 'status' => CmsContract::STATUS_DRAFT, 'worker_id' => $worker->id]);
    $stand->check(CmsContract::find()->forManager($worker)->andWhere([CmsContract::tableName().'.id' => (int)$hidden->id])->exists()
        && $daily->recipient($hidden) === (int)$worker->id, 'ответственный без связи с клиентом видит свой договор и получает напоминания');
    $inactive = $contract(['status' => CmsContract::STATUS_DRAFT]);
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 0], ['id' => (int)$worker->id])->execute();
    $stand->check($daily->recipient($fresh($inactive)) === (int)$admin->id, 'ответственный больше не работает: получатель — автор');
    $db->createCommand()->update('{{%cms_user}}', ['is_active' => 1], ['id' => (int)$worker->id])->execute();

    // ---------------------------------------------------------------- the run
    $stand->actAs(null);
    $result = $daily->run($now);
    $stand->check($result['prolonged'] >= 2 && $result['terminated'] >= 1 && $result['notified'] >= 5, 'задание отработало: '.json_encode($result));

    $stand->check((int)$fresh($over)->end_at === CmsContract::termEnd($shift(0), 12) && $fresh($over)->status === CmsContract::STATUS_ACTIVE
        && $fresh($over)->getState($now) === CmsContract::STATE_ACTIVE, 'срок вышел вчера: договор продлён на 12 месяцев со следующего дня и действует');
    $entries = $feed($over, ContractFeed::TYPE_PROLONGED);
    $stand->check(count($entries) === 1 && mb_strpos((string)$entries[0]->comment, 'Продлён автоматически') !== false
        && (int)$entries[0]->cms_company_id === (int)$company->id, 'в ленте клиента запись «Продлён» с договором');
    $stand->check(count($notes($over, 'contract.prolonged', (int)$worker->id)) === 1, 'ответственный получил «Договор продлён автоматически»');
    $stand->check((int)$fresh($lastDay)->end_at === $shift(0) && !$feed($lastDay, ContractFeed::TYPE_PROLONGED), 'последний день срока — сегодня: ещё не продлевается');
    $missedEnd = (int)$fresh($missed)->end_at;
    $stand->check($missedEnd >= $today && $fresh($missed)->getState($now) === CmsContract::STATE_ACTIVE && count($feed($missed, ContractFeed::TYPE_PROLONGED)) === 1
        && (int)($feed($missed, ContractFeed::TYPE_PROLONGED)[0]->data['terms'] ?? 0) === 3, 'пропущенные периоды навёрстываются одной записью (три периода по 12 месяцев)');
    $stand->check((int)$fresh($noMonths)->end_at === $shift(-1) && $fresh($noMonths)->getState($now) === CmsContract::STATE_EXPIRED,
        'автопродление без числа месяцев не продлевает: договор истёк');
    $stand->check(count($notes($noMonths, 'contract.expired', (int)$worker->id)) === 1 && count($notes($manual, 'contract.expired', (int)$worker->id)) === 1,
        '«Договор истёк»: ответственному, один раз по каждому договору');
    $stand->check((int)$fresh($manual)->end_at === $shift(-1) && $fresh($manual)->status === CmsContract::STATUS_ACTIVE, 'без автопродления срок не меняется, статус остаётся');
    $stand->check(!$notes($oldExpired, 'contract.expired'), 'истёкший больше 30 дней назад не напоминается (первый запуск не засыпает уведомлениями)');
    $stand->check((int)$fresh($draft)->end_at === $shift(-1) && $fresh($draft)->status === CmsContract::STATUS_DRAFT, 'черновик не продлевается');
    $stand->check((int)$fresh($refusedAuto)->end_at === $shift(-1) && $fresh($refusedAuto)->status === CmsContract::STATUS_REFUSAL, 'договор с заявленным отказом не продлевается');

    $ended = $fresh($refusalOver);
    $stand->check($ended->status === CmsContract::STATUS_TERMINATED && (int)$ended->terminated_at === $shift(-1) && $ended->getState($now) === CmsContract::STATE_TERMINATED,
        'отказ: день прекращения прошёл — договор расторгнут этим днём');
    $stand->check(count($feed($refusalOver, ContractFeed::TYPE_TERMINATED)) === 1 && $fresh($childDraft)->status === CmsContract::STATUS_TERMINATED,
        'запись в ленте о прекращении, черновик приложения закрыт');
    $stand->check($fresh($refusalLastDay)->status === CmsContract::STATUS_REFUSAL, 'отказ: последний день действия — сегодня, договор ещё действует');

    $soon = $notes($deadlineSoon, 'contract.refusal_deadline', (int)$worker->id);
    $stand->check(count($soon) === 1 && mb_strpos((string)$soon[0]->name, CmsContract::formatDay($shift(10))) !== false,
        'приближается срок отказа от продления: напоминание с последним днём отказа');
    $stand->check(!$notes($deadlineFar, 'contract.refusal_deadline'), 'до срока отказа далеко: напоминания нет');

    $stand->check(count($notes($unsigned, 'contract.unsigned', (int)$worker->id)) === 1, 'отправлен 8 дней назад и не подписан: напоминание ответственному');
    $stand->check(!$notes($unsignedFresh, 'contract.unsigned'), 'отправлен 3 дня назад: напоминания ещё нет');
    $stand->check(count($notes($unsignedOurs, 'contract.unsigned', (int)$worker->id)) === 1, 'подписан только нами — всё ещё «не подписан» обеими сторонами');
    $stand->check(count($notes($noWorker, 'contract.unsigned', (int)$admin->id)) === 1 && !$notes($nobody, 'contract.unsigned'),
        'без ответственного напоминание уходит автору; без автора — никому');
    $one = $notes($unsigned, 'contract.unsigned')[0];
    $stand->check($one->model_code === $unsigned->skeeksModelCode && (int)$one->model_id === (int)$unsigned->id && !$one->url, 'уведомление ссылается на договор записью, без сохранённого адреса');

    // ---------------------------------------------------------------- repeats
    $count = static fn(): int => (int)CmsWebNotify::find()->andWhere(['like', 'event_key', 'contract.%', false])->count();
    $logs = static fn(): int => (int)CmsLog::find()->andWhere(['log_type' => [ContractFeed::TYPE_PROLONGED, ContractFeed::TYPE_TERMINATED]])->count();
    $before = [$count(), $logs()];
    $again = $daily->run($now);
    $stand->check($again['prolonged'] === 0 && $again['terminated'] === 0 && $again['notified'] === 0 && [$count(), $logs()] === $before,
        'повторный запуск в тот же день ничего не меняет и не повторяет уведомления');

    // The next week: «не подписан» comes once more, the others do not repeat.
    $week = $daily->run($now + 7 * $day);
    $stand->check(count($notes($unsigned, 'contract.unsigned', (int)$worker->id)) === 2 && count($notes($over, 'contract.prolonged')) === 1
        && count($notes($manual, 'contract.expired')) === 1 && count($notes($deadlineSoon, 'contract.refusal_deadline')) === 1,
        'через 7 дней: «не подписан» напоминается ещё раз, остальные события не повторяются ('.json_encode($week).')');
    $stand->check(count($notes($unsignedFresh, 'contract.unsigned', (int)$worker->id)) === 1, 'через 7 дней: первое напоминание по договору, отправленному 3 дня назад');
    $third = $daily->run($now + 7 * $day + 3600);
    $stand->check($third['notified'] === 0, 'повтор на той же неделе снова ничего не шлёт');

    // Signed by both sides: no more «не подписан».
    $stand->actAs($admin);
    $service->signOur($fresh($unsigned), $shift(0));
    $service->signParty($fresh($unsigned), $shift(0), [$stand->token('signed.pdf')]);
    $stand->actAs(null);
    $daily->run($now + 14 * $day);
    $stand->check(count($notes($unsigned, 'contract.unsigned')) === 2, 'после подписи обеими сторонами напоминания прекращаются');

    // The service methods alone: nothing to do — nothing changes.
    $stand->check($service->prolong($fresh($manual), $now) === null && $service->prolong($fresh($lastDay), $now) === null
        && $service->endRefusal($fresh($refusalLastDay), $now) === false && $service->endRefusal($fresh($manual), $now) === false,
        'prolong() и endRefusal() сами проверяют условия и без оснований ничего не меняют');
} finally {
    $transaction->rollBack();
}
echo 'OK contract-daily ('.$stand->checks." checks)\n";
