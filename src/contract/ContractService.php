<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract;

use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsContractSend;

/**
 * The actions of a contract (Д1: marks made by a person): a sending, the two
 * signatures, a refusal, a termination, «Вернуть в работу», the term of the
 * parent changed by an additional agreement. Every action is one transaction,
 * changes the contract through save() (the model events run) and writes an
 * entry to the feed (ContractFeed). The interface and the API call the same
 * methods; can() is the one rule of what is allowed.
 *
 * A refusal by the rules is a ContractException with a text for the person.
 */
class ContractService
{
    const ACTION_UPDATE = 'update';
    const ACTION_SENT = 'sent';
    const ACTION_SIGN_OUR = 'sign-our';
    const ACTION_SIGN_PARTY = 'sign-party';
    const ACTION_REFUSE = 'refuse';
    const ACTION_TERMINATE = 'terminate';
    const ACTION_REOPEN = 'reopen';
    const ACTION_DELETE = 'delete';
    /** «Прикрепить файл» of the card: allowed to whoever may edit the contract. */
    const ACTION_ATTACH = 'attach';
    /**
     * «Подписанный экземпляр» of the card of a contract signed by both sides: its windows of the signatures are
     * gone, and a regular file is the text of the contract — this action is how a signed copy gets there.
     */
    const ACTION_ATTACH_SIGNED = 'attach-signed';
    /**
     * «Отменить замену» of a contract marked as replaced whose replacer no longer acts (it was returned to work,
     * removed, or its link was taken away): the contract acts by its own term again.
     */
    const ACTION_UNREPLACE = 'unreplace';
    /** «Присвоить номер» of a draft without a number (step Д2-3): allowed to whoever may edit the contract. */
    const ACTION_ASSIGN_NUMBER = 'assign-number';

    public static function instance(): self
    {
        // Through the container: a project may replace the class.
        return \Yii::$container->get(self::class);
    }

    /**
     * Why the action is not available for the contract; null — it is. The
     * contract itself must be one the employee sees (the card and the API
     * load it through forManager()).
     *
     * @param \skeeks\cms\models\User|null $user null — the acting employee; without one (the console) only the state decides
     */
    public function denyReason(string $action, CmsContract $contract, $user = null): ?string
    {
        $user = $user ?: CrmAccess::actingWorker();
        $isAdmin = $user ? CrmAccess::instance()->isAdmin($user) : true;
        $status = $contract->status;
        switch ($action) {
            case self::ACTION_UPDATE:
            case self::ACTION_ATTACH:
                return $status === CmsContract::STATUS_TERMINATED ? 'Расторгнутый договор не редактируется.' : null;
            case self::ACTION_ATTACH_SIGNED:
                if ($status === CmsContract::STATUS_TERMINATED) {
                    return 'Расторгнутый договор не редактируется.';
                }

                // Until both signatures a signed copy comes with its mark («Подписан нами», «Подписан контрагентом»).
                return $status === CmsContract::STATUS_DRAFT ? 'Подписанный экземпляр прикладывается при отметке подписи.' : null;
            case self::ACTION_SENT:
                return $status === CmsContract::STATUS_TERMINATED ? 'Договор расторгнут.' : null;
            case self::ACTION_SIGN_OUR:
            case self::ACTION_SIGN_PARTY:
                if ($status === CmsContract::STATUS_TERMINATED) {
                    return 'Договор расторгнут.';
                }
                $signed = $action === self::ACTION_SIGN_OUR ? $contract->signed_our_at : $contract->signed_party_at;

                return $signed ? 'Эта подпись уже отмечена.' : null;
            case self::ACTION_REFUSE:
                if ($contract->parent_id) {
                    return 'Отказ заявляется по основному договору.';
                }

                if ($status !== CmsContract::STATUS_ACTIVE) {
                    return 'Отказ заявляется по действующему договору.';
                }

                // «Заменён» only: a contract that is still to be replaced acts until that day and may be refused.
                return $contract->getState() === CmsContract::STATE_REPLACED ? CmsContract::REPLACED_ERROR : null;
            case self::ACTION_TERMINATE:
                if ($contract->parent_id) {
                    return 'Расторгается основной договор.';
                }

                if (!in_array($status, [CmsContract::STATUS_ACTIVE, CmsContract::STATUS_REFUSAL], true)) {
                    return 'Расторгнуть можно действующий договор.';
                }

                return $contract->getState() === CmsContract::STATE_REPLACED ? CmsContract::REPLACED_ERROR : null;
            case self::ACTION_REOPEN:
                if (!$isAdmin) {
                    return 'Вернуть договор в работу может только администратор.';
                }

                // A draft that was sent and that nobody has signed is returned too: its sending is recalled
                // (owner's decision 13.12.2026). With a signature the rule of Д1 stays.
                return $status === CmsContract::STATUS_DRAFT && !$this->recallsSend($contract) ? 'Договор уже в работе.' : null;
            case self::ACTION_ASSIGN_NUMBER:
                // «Присвоить номер» (step Д2-3): a draft without a number gets the next one of its counter.
                if (!ContractNumbering::ready()) {
                    return ContractNumbering::NOT_MIGRATED_ERROR;
                }

                return $status === CmsContract::STATUS_DRAFT && trim((string)$contract->number) === '' ? null : ContractNumbering::NO_NUMBER_ERROR;
            case self::ACTION_UNREPLACE:
                if ($contract->getReplacedLastDay() === null) {
                    return 'Договор не отмечен заменённым.';
                }
                if ($status === CmsContract::STATUS_TERMINATED) {
                    return 'Расторгнутый договор не редактируется.';
                }

                // The replacer is not named: the employee may not see it.
                return $contract->actingReplacer()
                    ? 'Договор заменён другим договором, который действует или действовал. Отменить замену можно, когда тот возвращён в работу или в нём убрана ссылка «Заменяет договор».'
                    : null;
            case self::ACTION_DELETE:
                if ($error = $contract->deleteError()) {
                    return $error;
                }

                return $isAdmin || ($user && (int)$contract->created_by === (int)$user->id) ? null : 'Удалить договор может его автор или администратор.';
        }

        return 'Неизвестное действие.';
    }

    public function can(string $action, CmsContract $contract, $user = null): bool
    {
        return $this->denyReason($action, $contract, $user) === null;
    }

    /**
     * «Отметить отправку»: a history row (every sending, a repeated one too),
     * the summary in the contract, the snapshot of the requisites at the first one.
     *
     * It is a record that a person sent the contract themselves: nothing is
     * sent from here. The mark needs a file — CmsContract::sentFileError().
     *
     * @param array $data sent_at (unix day), method (CmsContractSend::METHOD_*), edo_operator, edo_external_id,
     *                    recipient, comment, storage_file_id (a file of the contract) or files (tokens of new files);
     *                    with neither — the only file of the contract; through ЭДО with the operator and the
     *                    number of the document no file is needed; sign_our — «Подписан нами при отправке»
     *                    (only through ЭДО): our signature of the same day in the same transaction
     */
    public function markSent(CmsContract $contract, array $data): CmsContractSend
    {
        $this->guard(self::ACTION_SENT, $contract);
        $this->requisitesGuard($contract);
        if (!empty($data['sign_our']) && ($data['method'] ?? null) !== CmsContractSend::METHOD_EDO) {
            throw new ContractException(CmsContract::SIGN_WITH_SEND_ERROR);
        }

        return $this->transaction(function () use ($contract, $data) {
            // Every branch: the row is locked and read again, and the rules are asked of what is stored — an
            // object read before another request terminated or signed the contract writes nothing (В2).
            $this->lockedGuard(self::ACTION_SENT, $contract);
            $this->requisitesGuard($contract);
            // «Подписан нами при отправке» (owner's decision 11.12.2026): through ЭДО the signature is put when the
            // document is sent, so both marks are one action. A contract we have signed already just gets the sending.
            if (empty($data['sign_our']) || $contract->signed_our_at) {
                return $this->recordSend($contract, $data);
            }
            // Both rights: the sending (above) and our signature.
            $this->guard(self::ACTION_SIGN_OUR, $contract);
            $at = (int)($data['sent_at'] ?? 0);
            if ($at <= 0) {
                throw new ContractException('Укажите дату отправки.');
            }
            $send = $this->recordSend($contract, $data);
            // No signed file: the copy is at the operator. A second signature is confirmed by this very sending.
            $this->applySign($contract, self::ACTION_SIGN_OUR, $at, []);

            return $send;
        });
    }

    /** The body of a sending mark, inside the transaction of its caller (markSent(), a signature confirmed by ЭДО). */
    private function recordSend(CmsContract $contract, array $data): CmsContractSend
    {
        $send = new CmsContractSend(['cms_contract_id' => (int)$contract->id]);
        $send->setAttributes(array_intersect_key($data, array_flip(['sent_at', 'method', 'edo_operator', 'edo_external_id', 'recipient', 'comment'])), false);
        if ($send->method !== CmsContractSend::METHOD_EDO) {
            $send->edo_operator = null;
            $send->edo_external_id = null;
        }
        // One list for the CRM: a recognized operator is stored as its code, another one by its name.
        $send->edo_operator = \skeeks\cms\edo\EdoOperators::normalize($send->edo_operator);
        // Through ЭДО the operator is required whatever file comes with the mark (В5): asked before any file is attached.
        if ($send->method === CmsContractSend::METHOD_EDO && !CmsContract::isEdoDocument($send->edo_operator)) {
            throw new ContractException(CmsContract::SENT_EDO_ERROR);
        }
        $files = $contract->attachFiles((array)($data['files'] ?? []), CmsContractFile::ROLE_SENT);
        if ($files) {
            $send->storage_file_id = (int)$files[0]->storage_file_id;
        } elseif (!empty($data['storage_file_id'])) {
            // Only a file of this contract that may be sent (not «Другое», not a copy signed with other sides):
            // another one is a refusal, not a sending silently written without its file.
            if (!$contract->isSendableFile((int)$data['storage_file_id'])) {
                throw new ContractException(CmsContract::FOREIGN_FILE_ERROR);
            }
            $send->storage_file_id = (int)$data['storage_file_id'];
        } elseif ($error = $contract->sentFileError(!empty($data['brings_files']), null, (string)$send->method, $send->edo_operator, $send->edo_external_id)) {
            // The mark names what was sent: a file; through ЭДО — the operator, and the contract has its file (Д1-15).
            throw new ContractException($error);
        } else {
            // The only file of the contract; through ЭДО with several files none is named.
            $send->storage_file_id = $contract->defaultSentFileId();
        }
        if (!$send->save()) {
            throw new ContractException(implode(' ', $send->getFirstErrors()) ?: 'Отправка не сохранена.');
        }

        // The summary is the latest sending by its date, not the last one entered (and not one made with other sides).
        $last = $contract->getSends()->andWhere(CmsContractSend::actualCondition())->limit(1)->one() ?: $send;
        $contract->sent_at = (int)$last->sent_at;
        $contract->send_method = $last->method;
        $contract->ensureSnapshot();
        $this->save($contract);

        // Only the method is put in lower case: an operator is a name, a document number is kept as typed.
        $parts = [mb_strtolower($send->methodName)];
        if ($send->method === CmsContractSend::METHOD_EDO) {
            $parts[] = $send->edoDocumentText;
        }
        $comment = 'Отправлен '.$this->date((int)$send->sent_at).': '.implode(', ', array_filter($parts))
            .($send->recipient ? '. Кому: '.$send->recipient : '');
        ContractFeed::write($contract, ContractFeed::TYPE_SENT, $comment, ['send_id' => (int)$send->id, 'method' => $send->method, 'sent_at' => (int)$send->sent_at]);

        return $send;
    }

    /**
     * «Прикрепить файл» of the card: files with a role, without opening the
     * form of the contract. The right is the one of editing the contract.
     *
     * @param string[] $tokens tokens of the temporary upload area
     * @return CmsContractFile[]
     */
    public function attach(CmsContract $contract, array $tokens, string $role = CmsContractFile::ROLE_DRAFT): array
    {
        return $this->attachAs(self::ACTION_ATTACH, $contract, $tokens, $role);
    }

    /** «Подписанный экземпляр» of a contract signed by both sides: the role is set by the action. */
    public function attachSigned(CmsContract $contract, array $tokens): array
    {
        return $this->attachAs(self::ACTION_ATTACH_SIGNED, $contract, $tokens, CmsContractFile::ROLE_SIGNED_BOTH);
    }

    private function attachAs(string $action, CmsContract $contract, array $tokens, string $role): array
    {
        $this->guard($action, $contract);
        // The roles this action may give: «Прикрепить файл» — the text of the contract or «Другое»; a signed copy
        // comes only with a signature mark or by «Подписанный экземпляр» of a signed contract.
        $allowed = $action === self::ACTION_ATTACH_SIGNED ? [CmsContractFile::ROLE_SIGNED_BOTH] : [CmsContractFile::ROLE_DRAFT, CmsContractFile::ROLE_OTHER];
        if (!in_array($role, $allowed, true)) {
            throw new ContractException('Так этот файл прикрепить нельзя: подписанный экземпляр прикладывается при отметке подписи.');
        }

        return $this->transaction(function () use ($action, $contract, $tokens, $role) {
            $this->lockedGuard($action, $contract);
            $files = $contract->attachFiles($tokens, $role);
            if (!$files) {
                throw new ContractException('Прикрепите файл.');
            }
            $names = array_map(static fn(CmsContractFile $file) => (string)($file->storageFile ? ($file->storageFile->original_name ?: $file->storageFile->fileName) : ''), $files);
            ContractFeed::write($contract, ContractFeed::TYPE_FILE,
                (count($files) > 1 ? 'Прикреплены файлы' : 'Прикреплён файл').' («'.CmsContractFile::kindName($role).'»): '.implode(', ', array_filter($names)),
                ['role' => $role, 'storage_file_ids' => array_map(static fn(CmsContractFile $file) => (int)$file->storage_file_id, $files)]);

            return $files;
        });
    }

    /**
     * «Подписан нами»: the date, files (role «Подписан нами», «Подписан обеими» for the second signature — then a
     * confirmation is needed, see CmsContract::hasSignProof()).
     *
     * @param array|null $edo the confirmation of the second signature by ЭДО, given in the same window:
     *                        edo_operator, edo_external_id (recipient, comment) — a sending through ЭДО on the
     *                        day of the signature is recorded in the same transaction
     */
    public function signOur(CmsContract $contract, int $at, array $files = [], ?array $edo = null): void
    {
        $this->sign($contract, self::ACTION_SIGN_OUR, $at, $files, $edo);
    }

    /** «Подписан контрагентом»: the date, optional files (role «Подписан обеими», a scan while we have not signed); $edo — as signOur(). */
    public function signParty(CmsContract $contract, int $at, array $files = [], ?array $edo = null): void
    {
        $this->sign($contract, self::ACTION_SIGN_PARTY, $at, $files, $edo);
    }

    private function sign(CmsContract $contract, string $action, int $at, array $files, ?array $edo = null): void
    {
        if ($edo !== null && !CmsContract::isEdoDocument($edo['edo_operator'] ?? null, $edo['edo_external_id'] ?? null)) {
            throw new ContractException(CmsContract::SIGN_PROOF_EDO_ERROR);
        }
        $this->guard($action, $contract);
        $this->requisitesGuard($contract);
        if ($at <= 0) {
            throw new ContractException('Укажите дату подписания.');
        }
        $this->transaction(function () use ($contract, $action, $at, $files, $edo) {
            // Two first signatures at once: the second one waits here and sees the first.
            $this->lockedGuard($action, $contract);
            // The requisites too are asked of the stored contract, not of the object the request came with.
            $this->requisitesGuard($contract);
            if ($edo !== null) {
                // The document lies at the operator: the sending through ЭДО is the confirmation (hasSignProof()).
                // The files of this very mark are attached right after (applySign()): the sending recorded here
                // counts them as the file of the contract, and applySign() asks the rule once more with them attached.
                $this->recordSend($contract, ['sent_at' => $at, 'method' => CmsContractSend::METHOD_EDO, 'brings_files' => (bool)$files]
                    + array_intersect_key($edo, array_flip(['edo_operator', 'edo_external_id', 'recipient', 'comment'])));
            }
            $this->applySign($contract, $action, $at, $files);
        });
    }

    /**
     * The body of a signature mark, inside the transaction of its caller and
     * after the row lock (sign(), a sending through ЭДО signed by us at once).
     */
    private function applySign(CmsContract $contract, string $action, int $at, array $files): void
    {
        $our = $action === self::ACTION_SIGN_OUR;
        if ($our) {
            $contract->signed_our_at = $at;
            $role = $contract->signed_party_at ? CmsContractFile::ROLE_SIGNED_BOTH : CmsContractFile::ROLE_SIGNED_OUR;
        } else {
            $contract->signed_party_at = $at;
            $role = $contract->signed_our_at ? CmsContractFile::ROLE_SIGNED_BOTH : CmsContractFile::ROLE_SCAN;
        }
        $contract->attachFiles($files, $role);
        // The contract itself is in the CRM before any signature (Д1-15): its text, or the signed copy of this mark.
        if ($error = $contract->contractFileError()) {
            throw new ContractException($error);
        }
        // The second signature only with a confirmation; the files of this mark count.
        if ($error = $contract->signProofError()) {
            throw new ContractException($error);
        }
        $contract->ensureSnapshot();

        // Both signatures make a draft active (owner's decision 10.12.2026); the start is the day of the second one.
        $activated = false;
        if ($contract->status === CmsContract::STATUS_DRAFT && $contract->signed_our_at && $contract->signed_party_at) {
            $contract->status = CmsContract::STATUS_ACTIVE;
            if (!$contract->start_at) {
                $contract->start_at = max((int)$contract->signed_our_at, (int)$contract->signed_party_at);
            }
            $activated = true;
        }
        $this->save($contract, ['start_at']);

        $comment = ($our ? 'Подписан нами ' : 'Подписан контрагентом ').$this->date($at)
            .($activated ? '. Подписан обеими сторонами: '.($contract->parent_id ? 'документ' : 'договор').' действует с '.$this->date((int)$contract->start_at) : '');
        ContractFeed::write($contract, $our ? ContractFeed::TYPE_SIGNED_OUR : ContractFeed::TYPE_SIGNED_PARTY, $comment,
            ['signed_at' => $at, 'activated' => $activated]);
        if ($activated) {
            // The same transaction: the contract it replaces ends the day before this one starts…
            $this->applyReplacement($contract);
            // …and when the one that replaces it acts already, this contract is the replaced one from now.
            $this->applyReplacementOf($contract);
        }
    }

    /**
     * The other order of a replacement (step Д1-12): $old became active while
     * the contract that replaces it acts already — it was signed first, or
     * $old was returned to work and signed again. The same applyReplacement()
     * with all its checks; the date is by the current start of the replacer,
     * so a start that has come makes $old «Заменён» at once. Called in the
     * transaction that made $old active, its row is locked there.
     *
     * A draft becomes active only by its second signature (applySign()): a
     * contract entered as active at once is new and nothing refers to it yet.
     * The replacer is read without a lock of its row — the order of the locks
     * stays «new, then old» (a signature of the replacer waits for this
     * transaction at the row of $old and applies the replacement itself). A
     * link that is not within one side is not applied and does not stop the
     * signature of $old: its signer cannot repair a link of another contract.
     *
     * @return bool the mark of $old was written
     */
    private function applyReplacementOf(CmsContract $old): bool
    {
        if ($old->parent_id || !CmsContract::hasColumn('replaced_end_at') || !in_array($old->status, [CmsContract::STATUS_ACTIVE, CmsContract::STATUS_REFUSAL], true)) {
            return false;
        }
        $replacer = CmsContract::find()->andWhere(['replaces_contract_id' => (int)$old->id, 'status' => [CmsContract::STATUS_ACTIVE, CmsContract::STATUS_REFUSAL]])
            ->orderBy(['id' => SORT_ASC])->one();
        if (!$replacer || !$old->replaceableBy($replacer)) {
            return false;
        }
        $applied = $this->applyReplacement($replacer);
        if ($applied) {
            // The mark was written to the stored row: the object of the caller shows it too.
            $old->refreshLocked();
        }

        return $applied;
    }

    /**
     * A contract that replaces another one has become active (owner's
     * decision 11.12.2026): the replaced contract ends on the day before the
     * start of the new one — its `start_at`, without one the day it became
     * active. Only `replaced_end_at` of the old contract is written: its own
     * term stays, and the earlier of the two acts (CmsContract::getLastDay()),
     * so a contract that ends earlier anyway is not prolonged by this.
     *
     * Called in the transaction of what made the new contract active — the
     * second signature (applySign()), a contract entered as active at once or
     * the link put into an active one (CmsContract::afterSave()) — and of
     * what made the old one active when the new one acts already
     * (applyReplacementOf()). The row of the old contract is locked. The acting employee is not asked whether he
     * sees the old contract: the replacement was checked when the link was
     * set (CmsContract::validateReplaces()), and the feeds never name the
     * other contract in their text.
     *
     * @return bool the mark of the old contract was written or changed
     */
    public function applyReplacement(CmsContract $new): bool
    {
        if ($new->parent_id || !$new->replaces_contract_id || !in_array($new->status, [CmsContract::STATUS_ACTIVE, CmsContract::STATUS_REFUSAL], true)) {
            return false;
        }
        // В12: without the column the old contract cannot be ended — the new one does not become active silently.
        if (!CmsContract::hasColumn('replaced_end_at')) {
            throw new ContractException(CmsContract::NOT_MIGRATED_ERROR);
        }

        return (bool)$this->transaction(function () use ($new) {
            $old = $this->lockedById((int)$new->replaces_contract_id);
            if (!$old) {
                return false;
            }
            // The link itself, once more and under the lock: within one side and one site, between main contracts,
            // and one replacer per contract. Asked whoever sees the old contract (it is not named), and a broken
            // link stops what made the new contract active — it never ends a contract of another client.
            if (!$old->replaceableBy($new)) {
                throw new ContractException(CmsContract::REPLACEMENT_BROKEN_ERROR);
            }
            if (CmsContract::find()->andWhere(['replaces_contract_id' => (int)$old->id])->andWhere(['<>', 'id', (int)$new->id])->exists()) {
                throw new ContractException('Замена указана неверно: заменяемый договор уже заменён другим договором. Уберите ссылку «Заменяет договор» в договоре и повторите.');
            }
            // Only a contract that acts: a draft and a terminated one have nothing to end.
            if (!in_array($old->status, [CmsContract::STATUS_ACTIVE, CmsContract::STATUS_REFUSAL], true)) {
                return false;
            }
            $start = $new->start_at ? (int)$new->start_at : CmsContract::today();
            $last = CmsContract::dayBefore($start);
            if ((int)$old->replaced_end_at === $last) {
                return false;
            }
            $ownLast = $old->getOwnLastDay();
            $old->replaced_end_at = $last;
            $this->save($old);
            // Its own term ends earlier: the replacement changes nothing about its last day.
            $earlier = $ownLast !== null && $ownLast < $last;
            $data = ['other_contract_id' => (int)$new->id, 'replaced_from' => $start, 'replaced_end_at' => $last];
            ContractFeed::write($old, ContractFeed::TYPE_REPLACED,
                'Заменён другим договором с '.$this->date($start).($earlier
                    ? '. Срок этого договора заканчивается раньше — '.$this->date($ownLast)
                    : ': действует по '.$this->date($last)),
                $data);
            ContractFeed::write($new, ContractFeed::TYPE_REPLACES,
                'Заменил прежний договор с '.$this->date($start).($earlier ? '' : ': прежний действует по '.$this->date($last)),
                ['other_contract_id' => (int)$old->id] + $data);

            return true;
        });
    }

    /**
     * The contract that replaced $oldId no longer acts as its replacer (it
     * was returned to work, or its link was changed). The old contract is
     * not restored by itself — a word in its feed says what to do.
     */
    public function replacementLeft(int $oldId, string $what): void
    {
        $old = $oldId && CmsContract::hasColumn('replaced_end_at') ? CmsContract::findOne($oldId) : null;
        if (!$old || $old->getReplacedLastDay() === null) {
            return;
        }
        ContractFeed::write($old, ContractFeed::TYPE_UNREPLACED,
            $what.'. Этот договор остаётся заменённым (действует по '.$this->date((int)$old->replaced_end_at)
            .'): чтобы он снова действовал по своему сроку, нажмите «Отменить замену» в его карточке.');
    }

    /**
     * «Присвоить номер»: a draft without a number gets the next free number
     * of its counter (of its parent — a child document), in one transaction
     * under the lock of its row. The change is journalled as any change of
     * the number; a file generated before is told outdated by the generator.
     *
     * @return string the number given
     */
    public function assignNumber(CmsContract $contract): string
    {
        $this->guard(self::ACTION_ASSIGN_NUMBER, $contract);

        return (string)$this->transaction(function () use ($contract) {
            // Two clicks at once: the second sees the number of the first and is refused.
            $this->lockedGuard(self::ACTION_ASSIGN_NUMBER, $contract);
            $contract->number = ContractNumbering::instance()->assign($contract);
            $this->save($contract);

            return $contract->number;
        });
    }

    /** «Отменить замену»: the mark of the replacement is taken away, the contract acts by its own term. */
    public function unreplace(CmsContract $contract): void
    {
        $this->guard(self::ACTION_UNREPLACE, $contract);
        $this->transaction(function () use ($contract) {
            $this->lockedGuard(self::ACTION_UNREPLACE, $contract);
            $was = (int)$contract->replaced_end_at;
            $contract->replaced_end_at = null;
            $this->save($contract);
            $last = $contract->getLastDay();
            ContractFeed::write($contract, ContractFeed::TYPE_UNREPLACED,
                'Замена отменена (договор считался заменённым, действовал по '.$this->date($was).'). Договор действует по своему сроку'
                .($last ? ': по '.$this->date($last) : ', бессрочно'),
                ['replaced_end_at_before' => $was]);
        });
    }

    /**
     * The sides of the contract were changed (CmsContract::sidesChanged(),
     * possible only after «Вернуть в работу»): the copies signed before and
     * the sendings made before were with other sides (owner's decision
     * 11.12.2026). They stay in the card with a mark (`stale_at`) and no
     * longer confirm the signatures; the summary of the sending is taken
     * from what is left. Without a change of the sides nothing is marked.
     */
    public function resetProofs(CmsContract $contract): void
    {
        $fileTable = CmsContractFile::tableName();
        $sendTable = CmsContractSend::tableName();
        if (!CmsContract::proofColumnsReady()) {
            // В12: without the columns nothing can be marked — the change of the sides is refused (the model asks
            // the same before the save), never passed with the old confirmations still counted after the migration.
            if ($contract->hasAnyProofRecords()) {
                throw new ContractException(CmsContract::NOT_MIGRATED_ERROR);
            }

            return;
        }
        $this->transaction(function () use ($contract) {
            $now = time();
            $files = CmsContractFile::updateAll(['stale_at' => $now],
                ['cms_contract_id' => (int)$contract->id, 'role' => CmsContractFile::SIGNED_ROLES, 'stale_at' => null]);
            $sends = CmsContractSend::updateAll(['stale_at' => $now], ['cms_contract_id' => (int)$contract->id, 'stale_at' => null]);
            if (!$files && !$sends) {
                return;
            }
            if ($sends && ($contract->sent_at || $contract->send_method)) {
                // The contract with the new side has not been sent yet.
                $contract->sent_at = null;
                $contract->send_method = null;
                $this->save($contract);
            }
            unset($contract->contractFiles, $contract->sends);
            ContractFeed::write($contract, ContractFeed::TYPE_PROOF_RESET,
                'Стороны договора изменены. Подписанные экземпляры и отправки, сделанные раньше, остались в карточке с пометкой «до смены сторон» и подпись не подтверждают: '
                .'для подписи нужен новый экземпляр или новый документ в ЭДО',
                ['files' => (int)$files, 'sends' => (int)$sends]);
        });
    }

    /**
     * «Заявлен отказ»: the contract acts until $endsAt — by default the last
     * day of the current term; a contract without a term needs the date.
     *
     * @param string $side CmsContract::SIDE_*
     */
    public function refuse(CmsContract $contract, int $at, string $side, ?int $endsAt = null): void
    {
        $this->guard(self::ACTION_REFUSE, $contract);
        if (!isset(CmsContract::sides()[$side])) {
            throw new ContractException('Укажите, кто заявил отказ.');
        }
        $endsAt = $endsAt ?: ($contract->end_at ? (int)$contract->end_at : null);
        if ($at <= 0 || !$endsAt) {
            throw new ContractException($at <= 0 ? 'Укажите дату отказа.' : 'Договор бессрочный: укажите дату, до которой он действует.');
        }
        $this->transaction(function () use ($contract, $at, $side, $endsAt) {
            $this->lockedGuard(self::ACTION_REFUSE, $contract);
            $contract->status = CmsContract::STATUS_REFUSAL;
            $contract->refusal_at = $at;
            $contract->refusal_side = $side;
            $contract->ends_at_planned = $endsAt;
            $this->save($contract);
            ContractFeed::write($contract, ContractFeed::TYPE_REFUSAL,
                'Отказ заявлен '.$this->date($at).' ('.($side === CmsContract::SIDE_OUR ? 'нами' : 'контрагентом').'). Договор действует до '.$this->date($endsAt),
                ['refusal_at' => $at, 'side' => $side, 'ends_at_planned' => $endsAt]);
        });
    }

    /** «Расторгнуть»: the date and the reason; the draft child documents are closed with it. */
    public function terminate(CmsContract $contract, int $at, string $reason = ''): void
    {
        $this->guard(self::ACTION_TERMINATE, $contract);
        if ($at <= 0) {
            throw new ContractException('Укажите дату расторжения.');
        }
        $reason = trim($reason);
        $this->transaction(function () use ($contract, $at, $reason) {
            $this->lockedGuard(self::ACTION_TERMINATE, $contract);
            $contract->status = CmsContract::STATUS_TERMINATED;
            $contract->terminated_at = $at;
            $contract->termination_reason = $reason !== '' ? $reason : null;
            $this->save($contract);
            $closed = $this->closeDraftChildren($contract, $at);
            ContractFeed::write($contract, ContractFeed::TYPE_TERMINATED,
                'Расторгнут '.$this->date($at).($reason !== '' ? '. Причина: '.$reason : '').($closed ? '. Закрыто черновиков приложений и соглашений: '.$closed : ''),
                ['terminated_at' => $at, 'closed_children' => $closed]);
        });
    }

    /**
     * «Вернуть в работу» of this contract is a recall of its sending: a
     * draft marked as sent that has no signature at all — neither ours nor
     * of the other side (owner's decision 13.12.2026). Through ЭДО with
     * «Подписан нами при отправке» our signature is there, so that is not
     * this case. Without the column of the recall (m261213_160000) the rule
     * is off and a draft stays «уже в работе».
     */
    public function recallsSend(CmsContract $contract): bool
    {
        if ($contract->status !== CmsContract::STATUS_DRAFT || $contract->signed_our_at || $contract->signed_party_at || !CmsContractSend::hasRecallColumn()) {
            return false;
        }

        return $contract->sent_at || $contract->getSends()->andWhere(CmsContractSend::actualCondition())->exists();
    }

    /**
     * «Вернуть в работу» (an administrator): back to a draft — the
     * signatures, the refusal, the termination and the snapshot are cleared,
     * so the sides may be corrected; the history of sendings stays.
     *
     * A sent draft without signatures (recallsSend()): its sendings are
     * marked as recalled — the rows and their files stay in the history, the
     * contract is «не отправлен» again, the snapshot is cleared, so the file
     * may be generated anew and sent again (a new sending is a new row).
     */
    public function reopen(CmsContract $contract): void
    {
        $this->guard(self::ACTION_REOPEN, $contract);
        $this->transaction(function () use ($contract) {
            $this->lockedGuard(self::ACTION_REOPEN, $contract);
            if ($this->recallsSend($contract)) {
                $this->recallSends($contract);

                return;
            }
            $was = CmsContract::statuses()[$contract->status] ?? $contract->status;
            $contract->status = CmsContract::STATUS_DRAFT;
            foreach (['signed_our_at', 'signed_party_at', 'refusal_at', 'refusal_side', 'ends_at_planned', 'terminated_at', 'termination_reason'] as $attribute) {
                $contract->{$attribute} = null;
            }
            $contract->dropSnapshot();
            // A draft is not a replaced contract: its own mark of a replacement goes with the other marks.
            if (CmsContract::hasColumn('replaced_end_at')) {
                $contract->replaced_end_at = null;
            }
            $this->save($contract);
            ContractFeed::write($contract, ContractFeed::TYPE_REOPENED, 'Возвращён в работу (был: '.mb_strtolower((string)$was).'). Отметки подписей сняты.');
            // The contract it replaced is not restored by itself (an interpretation of the architecture session).
            if (!$contract->parent_id && $contract->replaces_contract_id) {
                $this->replacementLeft((int)$contract->replaces_contract_id, 'Договор, который заменил этот, возвращён в работу');
            }
        });
    }

    /** The body of reopen() for a sent draft nobody signed; inside its transaction, the row is locked. */
    private function recallSends(CmsContract $contract): void
    {
        $was = $contract->sent_at ? (int)$contract->sent_at : null;
        $recalled = CmsContractSend::updateAll(['recalled_at' => time()],
            ['and', ['cms_contract_id' => (int)$contract->id], CmsContractSend::actualCondition() ?: '1=1']);
        $contract->sent_at = null;
        $contract->send_method = null;
        $contract->dropSnapshot();
        $this->save($contract);
        unset($contract->sends);
        // The text names neither the number nor the sides: the feed of the client is read by Д1-14.
        ContractFeed::write($contract, ContractFeed::TYPE_SEND_RECALLED,
            'Отправка отозвана'.($was ? ' (был отправлен '.$this->date($was).')' : '').': возвращён в работу до подписей. '
            .'Запись об отправке осталась в истории с пометкой «отозвана», зафиксированные реквизиты сняты — файл можно изменить и отправить заново',
            ['recalled_sends' => (int)$recalled, 'sent_at' => $was]);
    }

    /**
     * An additional agreement changes the term of its contract: the given
     * dates are written to the parent (null — that date stays), the parent's
     * feed gets «срок изменён доп. соглашением №». Other terms are never
     * merged automatically. The acting employee must see the parent itself:
     * being the responsible of the agreement is not enough.
     */
    public function changeParentTerm(CmsContract $addendum, ?int $startAt, ?int $endAt): void
    {
        $parent = $addendum->parent_id ? $addendum->parent : null;
        if (!$parent || $addendum->child_kind !== CmsContract::CHILD_ADDENDUM) {
            throw new ContractException('Срок основного договора меняет только дополнительное соглашение.');
        }
        if (!$addendum->visibleParent()) {
            throw new ContractException(CmsContract::PARENT_HIDDEN_ERROR);
        }
        if ($parent->status === CmsContract::STATUS_TERMINATED) {
            throw new ContractException('Основной договор расторгнут.');
        }
        $newStart = $startAt ?: ($parent->start_at ? (int)$parent->start_at : null);
        $newEnd = $endAt ?: ($parent->end_at ? (int)$parent->end_at : null);
        // В1: an acting contract that has replaced another one keeps its start — an agreement does not move it either.
        if ($error = $parent->startChangeError($newStart)) {
            throw new ContractException($error);
        }
        if ($newStart && $newEnd && $newEnd < $newStart) {
            throw new ContractException('Окончание срока не может быть раньше начала.');
        }
        if ($newStart === ($parent->start_at ? (int)$parent->start_at : null) && $newEnd === ($parent->end_at ? (int)$parent->end_at : null)) {
            return;
        }
        $this->transaction(function () use ($addendum, $parent, $newStart, $newEnd) {
            $term = fn(?int $start, ?int $end) => ($start ? 'с '.$this->date($start) : 'начало не указано').($end ? ' по '.$this->date($end) : ', бессрочно');
            $before = $term($parent->start_at ? (int)$parent->start_at : null, $parent->end_at ? (int)$parent->end_at : null);
            $parent->start_at = $newStart;
            $parent->end_at = $newEnd;
            $this->save($parent, ['start_at', 'end_at']);
            ContractFeed::write($parent, ContractFeed::TYPE_TERM_CHANGED,
                // The agreement is not named in the text: the feed of the contract is read by employees who may
                // not see it. Its id is in the data — the renderer shows a link to who sees the agreement (Б4).
                'Срок изменён доп. соглашением: было '.$before.', стало '.$term($newStart, $newEnd),
                ['addendum_id' => (int)$addendum->id, 'start_at' => $newStart, 'end_at' => $newEnd]);
        });
    }

    /**
     * Automatic prolongation (the daily job, ContractDaily): an active main
     * contract with auto-prolongation whose term is over gets the next term —
     * `prolong_months` from the day after the last one, repeated until the
     * term covers $now (a job that did not run for a while catches up in one
     * entry). A contract with a refusal, without a term or without
     * `prolong_months` is not prolonged. The check and the change are one
     * transaction on a locked row, so two runs never prolong twice.
     *
     * @return int|null the new last day; null — nothing to prolong
     */
    public function prolong(CmsContract $contract, ?int $now = null): ?int
    {
        $now = $now ?? time();

        return $this->transaction(function () use ($contract, $now) {
            $contract = $this->locked($contract);
            if (!$contract || $contract->parent_id || $contract->status !== CmsContract::STATUS_ACTIVE || !$contract->is_auto_prolong
                || !$contract->end_at || (int)$contract->prolong_months < 1 || $now < CmsContract::dayEnd((int)$contract->end_at)) {
                return null;
            }
            // Replaced on or before the last day of its term: there is nothing to prolong.
            $replaced = $contract->getReplacedLastDay();
            if ($replaced !== null && $replaced <= (int)$contract->end_at) {
                return null;
            }
            $before = (int)$contract->end_at;
            $end = $before;
            $terms = 0;
            // 1200 terms is the limit of the field: a guard against an endless loop on broken dates.
            while ($now >= CmsContract::dayEnd($end) && $terms < 1200) {
                $end = CmsContract::termEnd(CmsContract::dayEnd($end), (int)$contract->prolong_months);
                $terms++;
            }
            $contract->end_at = $end;
            $this->save($contract, ['end_at']);
            // The actual last day: a contract that is to be replaced acts only up to the day before the new one.
            $last = $contract->getLastDay();
            ContractFeed::write($contract, ContractFeed::TYPE_PROLONGED,
                'Продлён автоматически: срок был по '.$this->date($before).', стал по '.$this->date($end)
                .($terms > 1 ? ' (периодов продления: '.$terms.')' : '')
                .($last !== null && $last < $end ? '. Договор заменяется другим: действует по '.$this->date($last) : ''),
                ['end_at_before' => $before, 'end_at' => $end, 'terms' => $terms, 'auto' => true]);

            return $end;
        });
    }

    /**
     * The end of a contract after a refusal (the daily job): the planned last
     * day `ends_at_planned` has passed — the contract becomes terminated on
     * that day. Draft child documents are closed as by terminate().
     *
     * @return bool false — it is not the time yet or the contract is not in a refusal
     */
    public function endRefusal(CmsContract $contract, ?int $now = null): bool
    {
        $now = $now ?? time();

        return (bool)$this->transaction(function () use ($contract, $now) {
            $contract = $this->locked($contract);
            if (!$contract || $contract->status !== CmsContract::STATUS_REFUSAL || !$contract->ends_at_planned
                || $now < CmsContract::dayEnd((int)$contract->ends_at_planned)) {
                return false;
            }
            // Replaced before the refusal ends it: it stays «Заменён».
            $replaced = $contract->getReplacedLastDay();
            if ($replaced !== null && $replaced <= (int)$contract->ends_at_planned) {
                return false;
            }
            $at = (int)$contract->ends_at_planned;
            $contract->status = CmsContract::STATUS_TERMINATED;
            $contract->terminated_at = $at;
            $contract->termination_reason = 'Отказ от договора: срок действия закончился';
            $this->save($contract);
            $closed = $this->closeDraftChildren($contract, $at);
            ContractFeed::write($contract, ContractFeed::TYPE_TERMINATED,
                'Прекращён '.$this->date($at).' по заявленному отказу'.($closed ? '. Закрыто черновиков приложений и соглашений: '.$closed : ''),
                ['terminated_at' => $at, 'closed_children' => $closed, 'auto' => true]);

            return true;
        });
    }

    /** The current row of the contract, locked until the end of the transaction. */
    private function locked(CmsContract $contract): ?CmsContract
    {
        return $this->lockedById((int)$contract->id);
    }

    private function lockedById(int $id): ?CmsContract
    {
        return CmsContract::findLocked($id);
    }

    private function closeDraftChildren(CmsContract $contract, int $at): int
    {
        $closed = 0;
        foreach ($contract->getChildren()->andWhere(['status' => CmsContract::STATUS_DRAFT])->all() as $child) {
            $child->status = CmsContract::STATUS_TERMINATED;
            $child->terminated_at = $at;
            $child->termination_reason = 'Расторгнут основной договор';
            $this->save($child);
            $closed++;
        }

        return $closed;
    }

    /**
     * Inside the transaction of an action: the row is locked, the object gets
     * its current state and the rule is asked again — a request that read the
     * contract before another one changed it acts on what is stored. The row
     * is read by the locking query itself (CmsContract::findLocked()).
     */
    private function lockedGuard(string $action, CmsContract $contract): void
    {
        if (!$contract->refreshLocked()) {
            throw new ContractException('Договор не найден.');
        }
        $this->guard($action, $contract);
    }

    /**
     * A sending and a signature are marked for a contract with the requisites
     * of both sides (owner's decision 11.12.2026). Not a part of denyReason():
     * the buttons of the card stay, the window says what to do.
     */
    private function requisitesGuard(CmsContract $contract): void
    {
        if ($error = $contract->requisitesError()) {
            throw new ContractException($error);
        }
    }

    private function guard(string $action, CmsContract $contract): void
    {
        if ($reason = $this->denyReason($action, $contract)) {
            throw new ContractException($reason);
        }
    }

    /**
     * The inputs are checked by the action: the record is saved as is, with
     * its events. $quiet — attributes the action changes and tells about in
     * its own feed entry: the generic «Изменение данных» entry skips them.
     */
    private function save(CmsContract $contract, array $quiet = []): void
    {
        $log = $quiet ? $contract->getBehavior(\skeeks\cms\behaviors\CmsLogBehavior::class) : null;
        $before = $log ? $log->no_log_fields : null;
        if ($log) {
            $log->no_log_fields = array_merge((array)$before, $quiet);
        }
        try {
            if (!$contract->allowTransition($this)->save(false)) {
                throw new \RuntimeException('Договор не сохранён.');
            }
        } finally {
            // The permission is for this save only, also when it did not happen.
            $contract->endTransition();
            if ($log) {
                $log->no_log_fields = $before;
            }
        }
    }

    private function transaction(callable $work)
    {
        $transaction = \Yii::$app->db->beginTransaction();
        try {
            $result = $work();
            $transaction->commit();

            return $result;
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
    }

    private function date(int $time): string
    {
        return CmsContract::formatDay($time);
    }
}
