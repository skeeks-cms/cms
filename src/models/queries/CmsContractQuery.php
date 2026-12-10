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
     * The number, the name and the INN of the other side (the snapshot, the
     * live contractor of a contract not fixed yet, the company): every word
     * must match somewhere.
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
        $expired = ['and',
            [$status => [CmsContract::STATUS_ACTIVE, CmsContract::STATUS_REFUSAL]],
            ['or', $over($table.'.end_at'), ['and', [$status => CmsContract::STATUS_REFUSAL], $over($table.'.ends_at_planned')]],
        ];
        switch ($state) {
            case CmsContract::STATE_DRAFT:
                return [$status => CmsContract::STATUS_DRAFT];
            case CmsContract::STATE_TERMINATED:
                return [$status => CmsContract::STATUS_TERMINATED];
            case CmsContract::STATE_EXPIRED:
                return $expired;
            case CmsContract::STATE_REFUSAL:
                return ['and', [$status => CmsContract::STATUS_REFUSAL], ['not', $expired]];
            case CmsContract::STATE_PENDING:
                return ['and', [$status => CmsContract::STATUS_ACTIVE], ['>', $table.'.start_at', $now], ['not', $expired]];
            case CmsContract::STATE_ACTIVE:
                return ['and', [$status => CmsContract::STATUS_ACTIVE],
                    ['or', [$table.'.start_at' => null], ['<=', $table.'.start_at', $now]], ['not', $expired]];
        }

        return '0=1';
    }

    const CONTROL_SENT_UNSIGNED = 'sent_unsigned';
    const CONTROL_NO_PARTY_SIGN = 'no_party_sign';
    const CONTROL_NO_OUR_COPY = 'no_our_copy';
    const CONTROL_REFUSAL_SOON = 'refusal_soon';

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
        ];
    }

    /**
     * The selections a person works through (lists, not notifications):
     * - sent_unsigned — sent and not signed by both sides yet;
     * - no_party_sign — signed by us, not by the other side;
     * - no_our_copy   — signed by both sides or active, but no file «Подписан обеими сторонами» or «Скан»;
     * - refusal_soon  — an auto-prolonged active contract whose deadline to refuse the prolongation
     *   (`end_at − notice_days`) is within `remind_days` and has not passed.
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
                $copies = \skeeks\cms\models\CmsContractFile::find()->select('cms_contract_id')
                    ->andWhere(['role' => [\skeeks\cms\models\CmsContractFile::ROLE_SIGNED_BOTH, \skeeks\cms\models\CmsContractFile::ROLE_SCAN]]);

                return $this->andWhere(['and', $alive,
                    ['or', ['and', ['not', [$table.'.signed_our_at' => null]], ['not', [$table.'.signed_party_at' => null]]],
                        [$table.'.status' => [CmsContract::STATUS_ACTIVE, CmsContract::STATUS_REFUSAL]]],
                    ['not in', $table.'.id', $copies]]);
            case self::CONTROL_REFUSAL_SOON:
                $day = CmsContract::DAY;
                // The last day to refuse: `notice_days` before the term is over.
                $deadline = "($table.end_at + $day - COALESCE($table.notice_days, 0) * $day)";

                return $this->andWhere(['and',
                    self::stateCondition(CmsContract::STATE_ACTIVE, $table, $now),
                    [$table.'.is_auto_prolong' => 1],
                    ['not', [$table.'.end_at' => null]],
                    ['>', new \yii\db\Expression($deadline), $now],
                    ['<=', new \yii\db\Expression("$deadline - COALESCE($table.remind_days, ".self::DEFAULT_REMIND_DAYS.") * $day"), $now],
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
