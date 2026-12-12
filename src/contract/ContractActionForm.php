<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract;

use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\services\TemporaryUploads;
use yii\base\Model;

/**
 * The input of one action of a contract (ContractService): the window of the
 * card and the API fill it, validate() says everything the service would
 * refuse — so a standard form shows it under the fields — and apply() runs
 * the action.
 */
class ContractActionForm extends Model
{
    /** @var CmsContract */
    public $contract;

    /** @var string ContractService::ACTION_* */
    public $action;

    /** @var int|string|null the date of the action, a unix day */
    public $date;

    // «Отметить отправку»
    public $method = CmsContractSend::METHOD_EMAIL;
    /** @var string|null a code of skeeks\cms\edo\EdoOperators (the select of the window), OTHER, or a free text (an API) */
    public $edo_operator;
    /** @var string|null the name of the operator when «Другой» is chosen */
    public $edo_operator_name;
    public $edo_external_id;
    public $recipient;
    public $storage_file_id;
    public $comment;

    /**
     * @var bool|int|string «Подписан нами при отправке» (only through ЭДО): our signature is marked with the
     * sending. Off by default — the window of the card switches it on, an API call asks for it explicitly
     */
    public $sign_our;

    /** @var array tokens of files attached in the window */
    public $files = [];

    // «Заявлен отказ»
    public $side = CmsContract::SIDE_PARTY;
    public $ends_at;

    // «Расторгнуть»
    public $reason;

    /** The second signature is confirmed by a signed copy or a scan attached in the window. */
    const PROOF_FILE = 'file';
    /** … or by the document at an ЭДО operator: edo_operator and edo_external_id of the same window. */
    const PROOF_EDO = 'edo';

    /** @var string «Чем подтверждается» of the second signature, PROOF_* */
    public $proof = self::PROOF_FILE;

    // «Прикрепить файл»: the text of the contract unless $other. There is no role to choose: a file attached as
    // «scan» would be a confirmation of the signatures — a signed copy comes with a signature mark.

    /** @var bool|int|string «Это не текст договора»: the files get the role «Другое» */
    public $other;

    public function init()
    {
        parent::init();
        if ($this->date === null) {
            $this->date = CmsContract::today();
        }
        if ($this->action === ContractService::ACTION_REFUSE && $this->ends_at === null && $this->contract && $this->contract->end_at) {
            $this->ends_at = (int)$this->contract->end_at;
        }
        // The only file of the contract is the one that was sent; several are chosen by the person.
        if ($this->action === ContractService::ACTION_SENT && $this->storage_file_id === null && $this->contract) {
            $this->storage_file_id = $this->contract->defaultSentFileId();
        }
    }

    public function formName()
    {
        return 'ContractAction';
    }

    public function rules()
    {
        $is = fn(string ...$actions) => fn() => in_array($this->action, $actions, true);
        $never = 'function () { return false; }';

        return [
            [['edo_operator', 'edo_operator_name', 'edo_external_id', 'recipient', 'comment', 'reason'], 'trim'],
            // Never from the request: the window and the API set the action themselves.
            [['!action'], 'validateAllowed', 'skipOnEmpty' => false],
            [['date'], 'required', 'message' => 'Укажите дату.',
                'when' => $is(ContractService::ACTION_SENT, ContractService::ACTION_SIGN_OUR, ContractService::ACTION_SIGN_PARTY, ContractService::ACTION_REFUSE, ContractService::ACTION_TERMINATE),
                'whenClient' => $never],
            [['date', 'ends_at', 'storage_file_id'], 'integer'],
            [['storage_file_id'], 'validateStorageFile', 'when' => $is(ContractService::ACTION_SENT), 'whenClient' => $never],
            [['method'], 'required', 'when' => $is(ContractService::ACTION_SENT), 'whenClient' => $never],
            [['method'], 'in', 'range' => array_keys(CmsContractSend::methods())],
            [['edo_operator', 'edo_operator_name', 'recipient'], 'string', 'max' => 255],
            [['edo_external_id'], 'string', 'max' => CmsContract::edoDocumentMax()],
            [['comment', 'reason'], 'string', 'max' => 5000],
            [['side'], 'in', 'range' => array_keys(CmsContract::sides())],
            [['ends_at'], 'validateEndsAt', 'skipOnEmpty' => false, 'when' => $is(ContractService::ACTION_REFUSE), 'whenClient' => $never],
            // The field always posts an empty value too: a list of tokens whatever came.
            [['files'], 'filter', 'filter' => static fn($value) => array_values(array_filter((array)$value, static fn($one) => is_string($one) && $one !== ''))],
            [['files'], 'validateFiles'],
            [['files'], 'validateSentFile', 'skipOnEmpty' => false, 'when' => $is(ContractService::ACTION_SENT), 'whenClient' => $never],
            [['files'], 'required', 'message' => 'Прикрепите файл.', 'when' => $is(ContractService::ACTION_ATTACH, ContractService::ACTION_ATTACH_SIGNED), 'whenClient' => $never],
            [['other'], 'boolean'],
            [['proof'], 'in', 'range' => array_keys(self::proofs())],
            [['sign_our'], 'boolean'],
            [['sign_our'], 'validateSignWithSend', 'when' => $is(ContractService::ACTION_SENT), 'whenClient' => $never],
            [['files'], 'validateSignProof', 'skipOnEmpty' => false,
                'when' => $is(ContractService::ACTION_SIGN_OUR, ContractService::ACTION_SIGN_PARTY), 'whenClient' => $never],
        ];
    }

    public function validateAllowed($attribute)
    {
        $reason = $this->contract ? ContractService::instance()->denyReason((string)$this->action, $this->contract) : 'Договор не найден.';
        if ($reason !== null) {
            $this->addError(in_array($this->action, [ContractService::ACTION_ATTACH, ContractService::ACTION_ATTACH_SIGNED], true) ? 'files' : 'date', $reason);
        } elseif ($error = $this->requisitesError()) {
            $this->addError('date', $error);
        }
    }

    /** A sending and a signature need the requisites of both sides in the contract (the service asks the same). */
    public function requisitesError(): ?string
    {
        return $this->contract && in_array($this->action, [ContractService::ACTION_SENT, ContractService::ACTION_SIGN_OUR, ContractService::ACTION_SIGN_PARTY], true)
            ? $this->contract->requisitesError() : null;
    }

    /** «Какой файл отправлен» — only a file of this contract. */
    public function validateStorageFile($attribute)
    {
        if ($this->contract && !$this->contract->isSendableFile((int)$this->{$attribute})) {
            $this->addError($attribute, CmsContract::FOREIGN_FILE_ERROR);
        }
    }

    /** A sending is marked with a file: a new one, a chosen one or the only file of the contract. */
    public function validateSentFile($attribute)
    {
        $error = $this->contract ? $this->contract->sentFileError((bool)$this->files, (int)$this->storage_file_id ?: null,
            (string)$this->method, $this->edoOperator(), $this->edo_external_id) : null;
        if ($error !== null) {
            // Where the person fixes it: the ЭДО operator, otherwise the file.
            $this->addError($error === CmsContract::SENT_EDO_ERROR ? $this->edoOperatorField() : $attribute, $error);
        }
    }

    public function validateEndsAt($attribute)
    {
        if (!$this->ends_at) {
            $this->addError($attribute, 'Укажите дату, до которой действует договор.');
        } elseif ($this->date && (int)$this->ends_at < (int)$this->date) {
            $this->addError($attribute, 'Договор не может прекратиться раньше, чем заявлен отказ.');
        }
    }

    /** Whether this mark is the second signature: the contract becomes «signed by both». */
    public function isSecondSignature(): bool
    {
        if (!$this->contract) {
            return false;
        }

        return (bool)($this->action === ContractService::ACTION_SIGN_OUR ? $this->contract->signed_party_at
            : ($this->action === ContractService::ACTION_SIGN_PARTY ? $this->contract->signed_our_at : null));
    }

    /** «Подписан нами при отправке» may be offered: we have not signed yet and may mark our signature. */
    public function canSignWithSend(): bool
    {
        return $this->contract && !$this->contract->signed_our_at
            && ContractService::instance()->can(ContractService::ACTION_SIGN_OUR, $this->contract);
    }

    /**
     * This sending also marks our signature: the mark is on, the method is
     * ЭДО and we have not signed. With another method the mark of the window
     * (on by default there) is simply not used.
     */
    public function signsWithSend(): bool
    {
        return (bool)$this->sign_our && $this->method === CmsContractSend::METHOD_EDO && $this->contract && !$this->contract->signed_our_at;
    }

    /**
     * Our signature with the sending needs the right to sign, and — when the
     * other side has signed already — the confirmation of both signatures:
     * the ЭДО document of this very window (or what the contract has).
     */
    public function validateSignWithSend($attribute)
    {
        if (!$this->signsWithSend()) {
            return;
        }
        $reason = ContractService::instance()->denyReason(ContractService::ACTION_SIGN_OUR, $this->contract);
        if ($reason !== null) {
            $this->addError($attribute, $reason);
        } elseif ($this->contract->signed_party_at && !$this->contract->hasSignProof()
            && !CmsContract::isEdoDocument($this->edoOperator(), $this->edo_external_id)) {
            $this->addError($this->edoOperatorField(), CmsContract::SIGN_PROOF_EDO_ERROR);
        }
    }

    /** The field a missing operator is fixed in: the name when «Другой» is chosen, otherwise the list. */
    public function edoOperatorField(): string
    {
        return $this->edo_operator === \skeeks\cms\edo\EdoOperators::OTHER ? 'edo_operator_name' : 'edo_operator';
    }

    /**
     * The operator to store: the code chosen in the window, the name typed
     * for «Другой», or a free text of an API call matched to the list. Null
     * — no operator («Другой» without a name is none).
     */
    public function edoOperator(): ?string
    {
        return \skeeks\cms\edo\EdoOperators::fromForm($this->edo_operator, $this->edo_operator_name);
    }

    /**
     * The window offers the operator of our requisites (or of the latest
     * sending through ЭДО) by default. Called by the window, not by init():
     * an API call names its operator itself.
     */
    public function applyEdoDefault(): void
    {
        if ($this->edo_operator !== null || !$this->contract) {
            return;
        }
        $default = $this->contract->defaultEdoOperator();
        if (\skeeks\cms\edo\EdoOperators::code($default) === \skeeks\cms\edo\EdoOperators::OTHER) {
            $this->edo_operator = \skeeks\cms\edo\EdoOperators::OTHER;
            $this->edo_operator_name = $default;
        } else {
            $this->edo_operator = $default;
        }
    }

    /** @return array PROOF_* => label */
    public static function proofs(): array
    {
        return [
            self::PROOF_FILE => 'Подписанный экземпляр или скан',
            self::PROOF_EDO => 'Документ в ЭДО',
        ];
    }

    /** This mark is the second signature and the contract has no confirmation yet: the window asks for one. */
    public function needsProof(): bool
    {
        return $this->isSecondSignature() && !$this->contract->hasSignProof();
    }

    /** The second signature is confirmed by ЭДО in this window: a sending through ЭДО is recorded with it. */
    public function proofByEdo(): bool
    {
        return $this->proof === self::PROOF_EDO && $this->needsProof();
    }

    /**
     * The second signature needs a confirmation: what the contract already
     * has, a file of this window, or the ЭДО document named in it. One short
     * error at the field of the chosen confirmation.
     */
    /** The window must bring the file of the contract: the contract has none yet (step Д1-15). */
    public function needsContractFile(): bool
    {
        return $this->contract && in_array($this->action, [ContractService::ACTION_SENT, ContractService::ACTION_SIGN_OUR, ContractService::ACTION_SIGN_PARTY], true)
            && !$this->contract->hasContractFile();
    }

    public function validateSignProof($attribute)
    {
        // The contract itself first: without its file no signature is marked, whatever confirms it.
        if ($this->needsContractFile() && !$this->files) {
            $this->addError($attribute, CmsContract::CONTRACT_FILE_ERROR);

            return;
        }
        if (!$this->needsProof()) {
            return;
        }
        if ($this->proof === self::PROOF_EDO) {
            if (!CmsContract::isEdoDocument($this->edoOperator(), $this->edo_external_id)) {
                $this->addError($this->edoOperatorField(), CmsContract::SIGN_PROOF_EDO_ERROR);
            }
        } elseif (!$this->files) {
            $this->addError($attribute, CmsContract::SIGN_PROOF_WINDOW_ERROR);
        }
    }

    public function validateFiles($attribute)
    {
        foreach ((array)$this->files as $token) {
            if (!TemporaryUploads::isToken($token) || !TemporaryUploads::path($token)) {
                $this->addError($attribute, 'Файл «'.(TemporaryUploads::isToken($token) ? TemporaryUploads::name($token) : 'без имени').'» устарел: прикрепите его заново.');
            }
        }
    }

    public function attributeLabels()
    {
        $dates = [
            ContractService::ACTION_SENT => 'Дата отправки',
            ContractService::ACTION_SIGN_OUR => 'Дата нашей подписи',
            ContractService::ACTION_SIGN_PARTY => 'Дата подписи контрагента',
            ContractService::ACTION_REFUSE => 'Отказ заявлен',
            ContractService::ACTION_TERMINATE => 'Дата расторжения',
        ];

        return [
            'date' => $dates[$this->action] ?? 'Дата',
            'method' => 'Способ отправки',
            'edo_operator' => 'Оператор ЭДО',
            'edo_operator_name' => 'Название оператора',
            'edo_external_id' => CmsContract::EDO_DOCUMENT_LABEL,
            'recipient' => 'Кому',
            'storage_file_id' => 'Какой файл отправлен',
            'comment' => 'Комментарий',
            'files' => 'Файлы',
            'side' => 'Кто заявил отказ',
            'ends_at' => 'Договор действует до',
            'reason' => 'Причина',
            'other' => 'Это не текст договора',
            'proof' => 'Чем подтверждается',
            'sign_our' => 'Подписан нами при отправке',
        ];
    }

    /** @return array storage file id => «Вид: имя файла» of the contract; «Другое» is not what is sent */
    public function contractFileOptions(): array
    {
        $options = [];
        foreach ($this->contract->contractFiles as $file) {
            // The selection of the service (CmsContract::sendableFiles()): not «Другое», not a copy signed with other sides.
            if ($file->storageFile && $file->role !== CmsContractFile::ROLE_OTHER && !$file->isStale) {
                $options[(int)$file->storage_file_id] = CmsContractFile::kindName($file->role).': '.($file->storageFile->original_name ?: $file->storageFile->fileName);
            }
        }

        return $options;
    }

    /** Runs the action; false — the input is not valid (the errors are in the form). */
    public function apply(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        $service = ContractService::instance();
        switch ($this->action) {
            case ContractService::ACTION_SENT:
                $service->markSent($this->contract, [
                    'sent_at' => (int)$this->date,
                    'method' => $this->method,
                    'edo_operator' => $this->edoOperator(),
                    'edo_external_id' => $this->edo_external_id,
                    'recipient' => $this->recipient,
                    'comment' => $this->comment,
                    'storage_file_id' => $this->storage_file_id,
                    'files' => $this->files,
                    'sign_our' => $this->signsWithSend(),
                ]);
                break;
            case ContractService::ACTION_SIGN_OUR:
            case ContractService::ACTION_SIGN_PARTY:
                $edo = $this->proofByEdo() ? ['edo_operator' => $this->edoOperator(), 'edo_external_id' => $this->edo_external_id] : null;
                if ($this->action === ContractService::ACTION_SIGN_OUR) {
                    $service->signOur($this->contract, (int)$this->date, $this->files, $edo);
                } else {
                    $service->signParty($this->contract, (int)$this->date, $this->files, $edo);
                }
                break;
            case ContractService::ACTION_REFUSE:
                $service->refuse($this->contract, (int)$this->date, (string)$this->side, (int)$this->ends_at);
                break;
            case ContractService::ACTION_TERMINATE:
                $service->terminate($this->contract, (int)$this->date, (string)$this->reason);
                break;
            case ContractService::ACTION_REOPEN:
                $service->reopen($this->contract);
                break;
            case ContractService::ACTION_UNREPLACE:
                $service->unreplace($this->contract);
                break;
            case ContractService::ACTION_ATTACH:
                $service->attach($this->contract, $this->files, $this->other ? CmsContractFile::ROLE_OTHER : CmsContractFile::ROLE_DRAFT);
                break;
            case ContractService::ACTION_ATTACH_SIGNED:
                $service->attachSigned($this->contract, $this->files);
                break;
        }

        return true;
    }
}
