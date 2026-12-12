<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\models\queries;

use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsUser;
use skeeks\cms\models\User;
use skeeks\cms\query\CmsActiveQuery;
use skeeks\cms\rbac\CmsManager;

/**
 * Contracts and their child documents (CmsContract).
 */
class CmsContractQuery extends CmsActiveQuery
{
    /**
     * The contracts an employee sees, as services, bills and documents
     * (owner's decision 10.12.2026): the client is seen in full, or the
     * contract is «свой» — he or his subordinate created it or is its
     * responsible (CrmAccess::clientRecordCondition()). An administrator sees
     * everything. $user goes all the way down: a nested scope without it
     * would silently use the current viewer.
     *
     * @param User|null $user null — the current user
     * @return $this
     */
    public function forManager(User $user = null)
    {
        if ($user === null) {
            $user = \Yii::$app->user->identity;
            $isCanAdmin = \Yii::$app->user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS);
        } else {
            $isCanAdmin = \Yii::$app->authManager->checkAccess($user->id, CmsManager::PERMISSION_ROLE_ADMIN_ACCESS);
        }

        if (!$user || $isCanAdmin) {
            return $this;
        }

        $access = CrmAccess::instance();
        $table = $this->getPrimaryTableName();
        $ownerIds = $access->ownerIds($user);

        return $this->andWhere($access->clientRecordCondition($user, $table, [
            [$table.'.created_by' => $ownerIds],
            [$table.'.worker_id' => $ownerIds],
        ]));
    }

    /**
     * Contracts marked as sent or signed (or not drafts) without a file of the contract itself —
     * CmsContract::lacksContractFile() in SQL (step Д1-15): written before the rule, shown as a control list.
     *
     * @return $this
     */
    public function withoutContractFile()
    {
        $table = $this->getPrimaryTableName();
        $files = \skeeks\cms\models\CmsContractFile::find()->select(new \yii\db\Expression('1'))
            ->andWhere('cms_contract_id = '.$table.'.id')->andWhere(['<>', 'role', \skeeks\cms\models\CmsContractFile::ROLE_OTHER])
            ->andWhere(\skeeks\cms\models\CmsContractFile::actualCondition());

        return $this->andWhere(['or', ['<>', $table.'.status', \skeeks\cms\models\CmsContract::STATUS_DRAFT], ['not', [$table.'.sent_at' => null]],
            ['not', [$table.'.signed_our_at' => null]], ['not', [$table.'.signed_party_at' => null]]])->andWhere(['not exists', $files]);
    }

    /**
     * The number, the name and the INN of the other side (the snapshot, the
     * live contractor of a contract not fixed yet, the company, the name of a
     * person client): every word must match somewhere.
     *
     * @return $this
     */
    public function search($word = '')
    {
        $words = $this->searchWords($word);
        if (!$words) {
            return $this;
        }
        $table = $this->getPrimaryTableName();
        $conditions = ['and'];
        foreach ($words as $one) {
            $condition = ['or',
                ['like', $table.'.number', $one],
                ['like', $table.'.contractor_name', $one],
                ['like', $table.'.contractor_full_name', $one],
                ['like', $table.'.contractor_inn', $one],
                [$table.'.contractor_id' => CmsContractor::find()->select(CmsContractor::tableName().'.id')
                    ->andWhere(['or', ['like', 'name', $one], ['like', 'full_name', $one], ['like', 'inn', $one], ['like', 'last_name', $one]])],
                [$table.'.cms_company_id' => CmsCompany::find()->select(CmsCompany::tableName().'.id')->andWhere(['like', 'name', $one])],
                // A person client without requisites is found by his name.
                ['and', [$table.'.cms_company_id' => null], [$table.'.cms_user_id' => CmsUser::find()->select(CmsUser::tableName().'.id')
                    ->andWhere(['or', ['like', 'last_name', $one], ['like', 'first_name', $one], ['like', 'patronymic', $one]])]],
            ];
            if ($id = $this->searchIdCondition($one)) {
                $condition[] = $id;
            }
            $conditions[] = $condition;
        }

        return $this->andWhere($conditions);
    }

    /** Main contracts only: appendices and agreements are opened from their contract. */
    public function main()
    {
        return $this->andWhere([$this->getPrimaryTableName().'.parent_id' => null]);
    }

    /**
     * The shown state (CmsContract::getState()) as a list filter: the same
     * rule in SQL. An unknown state gives nothing.
     *
     * @param string   $state CmsContract::STATE_*
     * @param int|null $now   unix time, the current moment by default
     * @return $this
     */
    public function state(string $state, ?int $now = null)
    {
        return $this->andWhere(self::stateCondition($state, $this->getPrimaryTableName(), $now));
    }

    /**
     * @param string $table the table or alias of the contracts
     * @return array|string a where condition
     */
    public static function stateCondition(string $state, string $table, ?int $now = null)
    {
        $now = $now ?? time();
        $status = $table.'.status';
        // The last day is included: the term is over when the next day begins (CmsContract::dayEnd()).
        $over = static fn(string $column) => ['and', ['not', [$column => null]], ['<=', new \yii\db\Expression($column.' + '.CmsContract::DAY), $now]];
        // Replaced: the day of the replacement is over and it is not later than the contract's own last day
        // (a contract whose own term ended earlier is «Истёк»). Without the column nothing is replaced.
        $replacedAt = $table.'.replaced_end_at';
        $replaced = CmsContract::hasColumn('replaced_end_at') ? ['and',
            [$status => [CmsContract::STATUS_ACTIVE, CmsContract::STATUS_REFUSAL]],
            $over($replacedAt),
            ['or', [$table.'.end_at' => null], ['>=', $table.'.end_at', new \yii\db\Expression($replacedAt)]],
            ['or', ['<>', $status, CmsContract::STATUS_REFUSAL], [$table.'.ends_at_planned' => null],
                ['>=', $table.'.ends_at_planned', new \yii\db\Expression($replacedAt)]],
        ] : '0=1';
        $expired = ['and',
            [$status => [CmsContract::STATUS_ACTIVE, CmsContract::STATUS_REFUSAL]],
            ['or', $over($table.'.end_at'), ['and', [$status => CmsContract::STATUS_REFUSAL], $over($table.'.ends_at_planned')]],
            ['not', $replaced],
        ];
        $ended = ['or', $expired, $replaced];
        switch ($state) {
            case CmsContract::STATE_DRAFT:
                return [$status => CmsContract::STATUS_DRAFT];
            case CmsContract::STATE_TERMINATED:
                return [$status => CmsContract::STATUS_TERMINATED];
            case CmsContract::STATE_EXPIRED:
                return $expired;
            case CmsContract::STATE_REPLACED:
                return $replaced;
            case CmsContract::STATE_REFUSAL:
                return ['and', [$status => CmsContract::STATUS_REFUSAL], ['not', $ended]];
            case CmsContract::STATE_PENDING:
                return ['and', [$status => CmsContract::STATUS_ACTIVE], ['>', $table.'.start_at', $now], ['not', $ended]];
            case CmsContract::STATE_ACTIVE:
                return ['and', [$status => CmsContract::STATUS_ACTIVE],
                    ['or', [$table.'.start_at' => null], ['<=', $table.'.start_at', $now]], ['not', $ended]];
        }

        return '0=1';
    }

    /**
     * The term of the contract may still go on: it is not replaced by another
     * contract on or before its last day (a replaced contract is not
     * prolonged past the replacement and is not told as expired).
     *
     * @return array|string a where condition
     */
    public static function prolongableCondition(string $table)
    {
        if (!CmsContract::hasColumn('replaced_end_at')) {
            return '1=1';
        }

        return ['or', [$table.'.replaced_end_at' => null], ['>', $table.'.replaced_end_at', new \yii\db\Expression($table.'.end_at')]];
    }

    /**
     * Auto-prolongation that really prolongs: the mark and a positive period.
     * One condition for the daily job and the reminder of the refusal deadline.
     */
    public static function autoProlongCondition(string $table): array
    {
        return ['and', [$table.'.is_auto_prolong' => 1], ['>=', $table.'.prolong_months', 1]];
    }

    const CONTROL_SENT_UNSIGNED = 'sent_unsigned';
    const CONTROL_NO_PARTY_SIGN = 'no_party_sign';
    const CONTROL_NO_OUR_COPY = 'no_our_copy';
    const CONTROL_REFUSAL_SOON = 'refusal_soon';
    /** Marked as sent or signed without a file of the contract itself (written before the rule of step Д1-15). */
    const CONTROL_NO_FILE = 'no_file';

    /** A reminder of the refusal deadline starts this many days before it when the contract does not say. */
    const DEFAULT_REMIND_DAYS = 14;

    /** @return array control selection => label (the ready tabs of the list) */
    public static function controls(): array
    {
        return [
            self::CONTROL_SENT_UNSIGNED => 'Отправлены, не подписаны',
            self::CONTROL_NO_OUR_COPY => 'Нет нашего экземпляра',
            self::CONTROL_NO_PARTY_SIGN => 'Нет подписи контрагента',
            self::CONTROL_REFUSAL_SOON => 'Срок отказа близко',
            self::CONTROL_NO_FILE => 'Нет файла договора',
        ];
    }

    /**
     * The selections a person works through (lists, not notifications):
     * - sent_unsigned — sent and not signed by both sides yet (child documents too: a sent agreement
     *   waits for its signatures as a contract does);
     * - no_party_sign — signed by us, not by the other side;
     * - no_our_copy   — signed by both sides or active, but no file «Подписан обеими сторонами» or «Скан»;
     * - refusal_soon  — an auto-prolonged active contract whose last day to refuse the prolongation
     *   (`end_at − notice_days`) is within `remind_days` days and has not passed: with the term through
     *   31.12, notice 10 and remind 7 the last day is 21.12 and the contract is here from 14.12 through
     *   21.12. Zero `remind_days` — only on the last day; zero `notice_days` — the last day of the term.
     * - no_file       — marked as sent or signed (or not a draft) without a file of the contract itself
     *   (withoutContractFile(), step Д1-15).
     * Terminated contracts are never in them. An unknown selection gives nothing.
     *
     * @return $this
     */
    public function control(string $control, ?int $now = null)
    {
        $now = $now ?? time();
        $table = $this->getPrimaryTableName();
        $alive = ['<>', $table.'.status', CmsContract::STATUS_TERMINATED];
        switch ($control) {
            case self::CONTROL_SENT_UNSIGNED:
                return $this->andWhere(['and', $alive, ['not', [$table.'.sent_at' => null]],
                    ['or', [$table.'.signed_our_at' => null], [$table.'.signed_party_at' => null]]]);
            case self::CONTROL_NO_PARTY_SIGN:
                return $this->andWhere(['and', $alive, ['not', [$table.'.signed_our_at' => null]], [$table.'.signed_party_at' => null]]);
            case self::CONTROL_NO_OUR_COPY:
                // A copy signed before the sides were changed is not «our copy» of the contract as it is.
                $copies = \skeeks\cms\models\CmsContractFile::find()->select('cms_contract_id')
                    ->andWhere(['role' => [\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH, \skeeks\cms\models\CmsContractFile::ROLE_SCAN]])
                    ->andWhere(\skeeks\cms\models\CmsContractFile::actualCondition());

                return $this->andWhere(['and', $alive,
                    ['or', ['and', ['not', [$table.'.signed_our_at' => null]], ['not', [$table.'.signed_party_at' => null]]],
                        [$table.'.status' => [CmsContract::STATUS_ACTIVE, CmsContract::STATUS_REFUSAL]]],
                    ['not in', $table.'.id', $copies]]);
            case self::CONTROL_NO_FILE:
                return $this->andWhere($alive)->withoutContractFile();
            case self::CONTROL_REFUSAL_SOON:
                $day = CmsContract::DAY;
                // The moment the last day to refuse is over: `notice_days` before the term is.
                $deadline = "($table.end_at + $day - COALESCE($table.notice_days, 0) * $day)";
                // The first day of the reminder is `remind_days` before the last day to refuse — a day that
                // starts one more day before the moment above.
                $remind = "(COALESCE($table.remind_days, ".self::DEFAULT_REMIND_DAYS.") + 1)";

                return $this->andWhere(['and',
                    self::stateCondition(CmsContract::STATE_ACTIVE, $table, $now),
                    [$table.'.is_auto_prolong' => 1],
                    // The same condition as the daily job prolongs by: without a positive period nothing is prolonged,
                    // so there is no prolongation to refuse (В8).
                    self::autoProlongCondition($table),
                    ['not', [$table.'.end_at' => null]],
                    // A contract replaced before its term ends is not prolonged: nothing to refuse.
                    self::prolongableCondition($table),
                    ['>', new \yii\db\Expression($deadline), $now],
                    ['<=', new \yii\db\Expression("$deadline - $remind * $day"), $now],
                ]);
        }

        return $this->andWhere('0=1');
    }

    /**
     * By the signatures: CmsContract::SIGN_NONE, SIGN_OUR (only ours),
     * SIGN_PARTY (only theirs), SIGN_BOTH.
     *
     * @return $this
     */
    public function signed(string $signState)
    {
        $table = $this->getPrimaryTableName();
        $our = [$table.'.signed_our_at' => null];
        $party = [$table.'.signed_party_at' => null];
        switch ($signState) {
            case CmsContract::SIGN_NONE:
                return $this->andWhere($our)->andWhere($party);
            case CmsContract::SIGN_OUR:
                return $this->andWhere(['not', $our])->andWhere($party);
            case CmsContract::SIGN_PARTY:
                return $this->andWhere($our)->andWhere(['not', $party]);
            case CmsContract::SIGN_BOTH:
                return $this->andWhere(['not', $our])->andWhere(['not', $party]);
        }

        return $this->andWhere('0=1');
    }
}
