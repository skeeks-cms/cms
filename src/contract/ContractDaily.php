<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract;

use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsUser;
use skeeks\cms\models\queries\CmsContractQuery;
use yii\db\Expression;

/**
 * The daily work on contracts by their dates (Д1-2; the agent
 * `cms/contract/daily`, the job type `cms.contract-daily`):
 *
 * 1. a contract in a refusal whose planned last day has passed is terminated
 *    (ContractService::endRefusal());
 * 2. an active contract with auto-prolongation whose term is over gets the
 *    next term (ContractService::prolong()) — «Договор продлён автоматически»;
 * 3. a contract without auto-prolongation whose term is over stays as it is —
 *    its shown state is «Истёк» by the dates — «Договор истёк»;
 * 4. reminders: the deadline to refuse the prolongation comes
 *    (CmsContractQuery::CONTROL_REFUSAL_SOON); a contract was sent and is not
 *    signed for 7 days, then once every 7 days.
 *
 * A notification goes to the responsible of the contract, without one — to
 * its author, and only to an employee who still sees the contract
 * (CmsContractQuery::forManager($user)). `eventKey` keeps one event from being
 * told twice, so a repeated or retried run changes and tells nothing new.
 * The schedule is a cms-job one, as every core agent with a `jobType`:
 * cms-agent pushes the job and refuses such a schedule without the `jobs`
 * component — it never runs the name as a command
 * (CmsAgentModel::validateJobConfiguration()). On an installation without
 * cms-job the work is started by an own cron entry of the console command
 * `php yii cms/contract/daily`. Works for every site of the installation.
 */
class ContractDaily
{
    const KIND_REFUSAL_DEADLINE = 'contract.refusal_deadline';
    const KIND_UNSIGNED = 'contract.unsigned';
    const KIND_EXPIRED = 'contract.expired';
    const KIND_PROLONGED = 'contract.prolonged';

    /** «Отправлен и не подписан»: the first reminder after this many days, then with the same step. */
    const UNSIGNED_DAYS = 7;

    /**
     * «Договор истёк» is told only this many days after the term: the first
     * run on a site with old contracts must not flood, and a notification
     * removed by the retention of read ones must not come back.
     */
    const EXPIRED_WINDOW_DAYS = 30;

    /**
     * «Отправлен и не подписан» is reminded for this many days after the
     * sending (12 weekly reminders): an old forgotten document does not
     * remind forever — it stays in the list «Отправлены, не подписаны».
     */
    const UNSIGNED_WINDOW_DAYS = 84;

    /** The contracts of a step are read by this many. */
    const BATCH = 200;

    /** @return array code => kind config of components.notifications.kinds (Notifications::coreKinds()) */
    public static function notifyKinds(string $category, string $audience, int $important): array
    {
        $kind = ['category' => $category, 'audience' => $audience];

        return [
            self::KIND_REFUSAL_DEADLINE => ['name' => 'Договор: приближается срок отказа от продления', 'importance' => $important] + $kind,
            self::KIND_UNSIGNED => ['name' => 'Договор отправлен и не подписан'] + $kind,
            self::KIND_EXPIRED => ['name' => 'Договор истёк', 'importance' => $important] + $kind,
            self::KIND_PROLONGED => ['name' => 'Договор продлён автоматически'] + $kind,
        ];
    }

    /**
     * @param int|null $now unix time, the current moment by default
     * @return array terminated, prolonged, notified — what this run did
     */
    public function run(?int $now = null): array
    {
        $result = ['terminated' => 0, 'prolonged' => 0, 'notified' => 0];
        if (!CmsContract::ready()) {
            return $result;
        }
        $now = $now ?? time();
        $day = CmsContract::DAY;
        $table = CmsContract::tableName();
        $service = ContractService::instance();
        $over = static fn(string $column) => ['and', ['not', [$table.'.'.$column => null]], ['<=', new Expression($table.'.'.$column.' + '.$day), $now]];

        // 1. A refusal whose planned last day has passed.
        foreach ($this->each(CmsContract::find()->andWhere([$table.'.status' => CmsContract::STATUS_REFUSAL])->andWhere($over('ends_at_planned'))) as $contract) {
            if ($service->endRefusal($contract, $now)) {
                $result['terminated']++;
            }
        }

        // 2. Auto-prolongation.
        $prolongable = CmsContractQuery::autoProlongCondition($table);
        foreach ($this->each(CmsContract::find()->main()->andWhere([$table.'.status' => CmsContract::STATUS_ACTIVE])->andWhere($prolongable)->andWhere($over('end_at'))
            ->andWhere(CmsContractQuery::prolongableCondition($table))) as $contract) {
            $id = (int)$contract->id;
            $end = $service->prolong($contract, $now);
            if ($end === null) {
                continue;
            }
            $result['prolonged']++;
            // The actual last day: a contract that is to be replaced acts up to the day before the new one (В8).
            $fresh = CmsContract::findOne($id);
            $last = $fresh ? $fresh->getLastDay() : null;
            $result['notified'] += $this->notify($contract, self::KIND_PROLONGED,
                'Договор продлён автоматически по '.CmsContract::formatDay($end)
                .($last !== null && $last < $end ? ', но действует по '.CmsContract::formatDay($last).': дальше его заменяет другой договор' : ''),
                'contract.prolonged:'.$id.':'.$end);
        }

        // 3. The term is over and nothing prolongs it.
        // Written out, not `NOT (…)`: an empty `prolong_months` would make the negation NULL and hide the contract.
        $notProlongable = ['or', [$table.'.is_auto_prolong' => 0], [$table.'.is_auto_prolong' => null], [$table.'.prolong_months' => null], ['<', $table.'.prolong_months', 1]];
        $expired = CmsContract::find()->main()->andWhere([$table.'.status' => CmsContract::STATUS_ACTIVE])->andWhere($notProlongable)
            ->andWhere($over('end_at'))
            // A contract replaced by another one is «Заменён», not «Истёк»: nothing to tell.
            ->andWhere(CmsContractQuery::prolongableCondition($table))
            ->andWhere(['>', new Expression($table.'.end_at + '.$day), $now - self::EXPIRED_WINDOW_DAYS * $day]);
        foreach ($this->each($expired) as $contract) {
            $result['notified'] += $this->notify($contract, self::KIND_EXPIRED,
                'Срок договора истёк '.CmsContract::formatDay((int)$contract->end_at), 'contract.expired:'.(int)$contract->id.':'.(int)$contract->end_at);
        }

        // 4. The deadline to refuse the prolongation comes.
        foreach ($this->each(CmsContract::find()->main()->control(CmsContractQuery::CONTROL_REFUSAL_SOON, $now)) as $contract) {
            $result['notified'] += $this->notify($contract, self::KIND_REFUSAL_DEADLINE,
                'Договор продлится автоматически: отказаться от продления можно по '.CmsContract::formatDay(self::refusalDeadline($contract)),
                'contract.refusal_deadline:'.(int)$contract->id.':'.(int)$contract->end_at);
        }

        // 5. Sent and not signed: after 7 days, then once every 7 days (the step is a part of the key).
        $step = self::UNSIGNED_DAYS * $day;
        // Child documents too (a sent agreement waits for its signatures); the text names what was sent.
        // A replaced contract no longer waits for signatures: it stays in the control list, the reminders stop (В9).
        $unsigned = CmsContract::find()->control(CmsContractQuery::CONTROL_SENT_UNSIGNED, $now)
            ->andWhere(['not', CmsContractQuery::stateCondition(CmsContract::STATE_REPLACED, $table, $now)])->andWhere(['<=', $table.'.sent_at', $now - $step])
            ->andWhere(['>', $table.'.sent_at', $now - (self::UNSIGNED_WINDOW_DAYS + 1) * $day]);
        foreach ($this->each($unsigned) as $contract) {
            $id = (int)$contract->id;
            $steps = intdiv($now - (int)$contract->sent_at, $step);
            $result['notified'] += $this->notify($contract, self::KIND_UNSIGNED,
                $contract->asText().': отправлен '.CmsContract::formatDay((int)$contract->sent_at).' и не подписан, прошло '.self::days(intdiv($now - (int)$contract->sent_at, $day)),
                'contract.unsigned:'.$id.':'.(int)$contract->sent_at.':'.$steps);
        }

        return $result;
    }

    /** The last day to refuse the prolongation: `notice_days` before the day after the term. */
    public static function refusalDeadline(CmsContract $contract): int
    {
        return (new \DateTimeImmutable('@'.(int)$contract->end_at))->setTimezone(CmsContract::dayTimeZone())
            ->modify('-'.(int)$contract->notice_days.' days')->setTime(0, 0)->getTimestamp();
    }

    /**
     * Whom a reminder of the contract goes to: the responsible, without one
     * (or when he no longer works or no longer sees the contract) — the
     * author; null — nobody to tell.
     */
    public function recipient(CmsContract $contract): ?int
    {
        foreach (array_unique(array_filter([(int)$contract->worker_id, (int)$contract->created_by])) as $userId) {
            $user = CmsUser::findOne($userId);
            if (!$user || !$user->is_active || !$user->is_worker) {
                continue;
            }
            $sees = $this->withUserComponent(get_class($user), static fn() => CmsContract::find()->forManager($user)
                ->andWhere([CmsContract::tableName().'.id' => (int)$contract->id])->exists());
            if ($sees) {
                return $userId;
            }
        }

        return null;
    }

    /** @return int stored notifications: 0 — nobody to tell, a repeat of the same event, or the kind is muted */
    protected function notify(CmsContract $contract, string $kind, string $text, string $eventKey): int
    {
        if (!\Yii::$app->has('notifications') || !($userId = $this->recipient($contract))) {
            return 0;
        }

        // The record is the link of the row (a job has no request to build a backend URL).
        return count(\Yii::$app->notifications->notify($userId, $kind, ['name' => $text, 'model' => $contract, 'eventKey' => $eventKey]));
    }

    /**
     * The contracts of a selection, read by batches in the order of the id.
     * The rows change while the list is walked (a prolonged or terminated
     * contract leaves its selection), so the next batch starts after the last
     * id read, not from an offset.
     *
     * @return \Generator|CmsContract[]
     */
    private function each(CmsContractQuery $query): \Generator
    {
        $table = CmsContract::tableName();
        $last = 0;
        do {
            $batch = (clone $query)->andWhere(['>', $table.'.id', $last])->orderBy([$table.'.id' => SORT_ASC])->limit(self::BATCH)->all();
            foreach ($batch as $contract) {
                $last = (int)$contract->id;
                yield $contract;
            }
        } while (count($batch) === self::BATCH);
    }

    /**
     * A forManager($user) check in the console: core relations of CRM records
     * read the user class from the «user» component, which a console
     * application lacks — a session-less one is set only for the call.
     */
    private function withUserComponent(string $identityClass, callable $callback)
    {
        if (\Yii::$app->has('user')) {
            return $callback();
        }
        \Yii::$app->set('user', [
            'class' => \yii\web\User::class,
            'identityClass' => $identityClass,
            'enableSession' => false,
            'enableAutoLogin' => false,
        ]);
        try {
            return $callback();
        } finally {
            \Yii::$app->clear('user');
        }
    }

    private static function days(int $days): string
    {
        $mod10 = $days % 10;
        $mod100 = $days % 100;
        $word = $mod10 === 1 && $mod100 !== 11 ? 'день' : ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14) ? 'дня' : 'дней');

        return $days.' '.$word;
    }
}
