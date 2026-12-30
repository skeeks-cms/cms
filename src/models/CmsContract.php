<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\models;

use skeeks\cms\base\ActiveRecord;
use skeeks\cms\behaviors\CmsLogBehavior;
use skeeks\cms\contract\ContractFeed;
use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\behaviors\traits\HasLogTrait;
use skeeks\cms\models\queries\CmsContractQuery;
use skeeks\cms\services\TemporaryUploads;
use skeeks\cms\traits\ContractorSnapshotTrait;
use yii\helpers\ArrayHelper;

/**
 * A contract of a company or a person client, and its child documents — an
 * appendix, an additional agreement, a termination agreement (`parent_id` +
 * `child_kind`, one level; a child takes the side and the contractors of its
 * parent).
 *
 * The stored `status` changes only by the actions of
 * contract\ContractService (a new contract may be entered as active at once);
 * what a person sees is getState() — the status and the dates.
 *
 * @property int                   $id
 * @property int|null              $created_by
 * @property int|null              $created_at
 * @property int                   $cms_site_id
 * @property int|null              $cms_company_id
 * @property int|null              $cms_user_id
 * @property int|null              $worker_id            the responsible employee
 * @property int                   $cms_contract_type_id
 * @property int|null              $parent_id
 * @property string|null           $child_kind           CHILD_*
 * @property int|null              $replaces_contract_id
 * @property int|null              $our_contractor_id
 * @property int|null              $contractor_id
 * @property int|null              $snapshot_at
 * @property string|null           $number
 * @property string|null           $contract_date        Y-m-d
 * @property string|null           $subject
 * @property string|null           $comment
 * @property int|null              $start_at
 * @property int|null              $end_at               the last day of the term; null — without a term
 * @property int                   $is_auto_prolong
 * @property int|null              $prolong_months
 * @property int|null              $notice_days
 * @property int|null              $remind_days
 * @property string                $status               STATUS_*
 * @property int|null              $refusal_at
 * @property string|null           $refusal_side         SIDE_*
 * @property int|null              $ends_at_planned      the last day after a refusal
 * @property int|null              $terminated_at
 * @property int|null              $replaced_end_at      the last day because another contract replaced this one
 * @property string|null           $termination_reason
 * @property int|null              $signed_our_at
 * @property int|null              $signed_party_at
 * @property int|null              $sent_at
 * @property string|null           $send_method
 * @property int|null              $template_version_id
 * @property string|null           $template_data
 * @property string                $generation_status
 * @property string|null           $generation_error
 * @property string|null           $pdf_error
 *
 * @property string                $state                STATE_*
 * @property string                $signState            SIGN_*
 * @property bool                  $isChild
 * @property CmsCompany|null       $company
 * @property CmsUser|null          $user
 * @property CmsUser|null          $worker
 * @property CmsContractType       $contractType
 * @property CmsContract|null      $parent
 * @property CmsContract[]         $children
 * @property CmsContract|null      $replacesContract
 * @property CmsContract[]         $replacedBy
 * @property CmsContractor|null    $ourContractor
 * @property CmsContractor|null    $contractor
 * @property CmsContractFile[]     $contractFiles
 * @property CmsContractSend[]     $sends
 */
class CmsContract extends ActiveRecord
{
    use HasLogTrait;
    use \skeeks\cms\contract\ContractTypePropertiesTrait;
    use ContractorSnapshotTrait;

    const STATUS_DRAFT = 'draft';
    const STATUS_ACTIVE = 'active';
    const STATUS_REFUSAL = 'refusal';
    const STATUS_TERMINATED = 'terminated';

    const STATE_DRAFT = 'draft';
    const STATE_PENDING = 'pending';
    const STATE_ACTIVE = 'active';
    const STATE_REFUSAL = 'refusal';
    const STATE_EXPIRED = 'expired';
    /** Another contract replaced this one and its start has come (owner's decision 11.12.2026). */
    const STATE_REPLACED = 'replaced';
    const STATE_TERMINATED = 'terminated';

    const CHILD_APPENDIX = 'appendix';
    const CHILD_ADDENDUM = 'addendum';
    const CHILD_TERMINATION = 'termination';

    const SIDE_OUR = 'our';
    const SIDE_PARTY = 'party';

    const SIGN_NONE = 'none';
    const SIGN_OUR = 'our';
    const SIGN_PARTY = 'party';
    const SIGN_BOTH = 'both';

    /** The snapshot prefixes of the two sides (ContractorSnapshotTrait). */
    const SNAPSHOT_OUR = 'our_contractor';
    const SNAPSHOT_PARTY = 'contractor';

    /** @var bool|null */
    private static $_snapshotSigner;

    /**
     * The snapshot keeps the signer and the e-mails for documents when every
     * column of both sides is there (m261213_100000); a database without them
     * — or with the migration interrupted halfway — keeps the snapshot of Д1.
     */
    public static function contractorSnapshotHasSigner(): bool
    {
        if (self::$_snapshotSigner === null) {
            $schema = static::getDb()->getTableSchema(static::tableName());
            $needed = [];
            foreach ([self::SNAPSHOT_OUR, self::SNAPSHOT_PARTY] as $prefix) {
                foreach (static::contractorSnapshotSignerBaseFields() as $field) {
                    $needed[] = $prefix.'_'.$field;
                }
            }
            self::$_snapshotSigner = $schema !== null && !array_diff($needed, array_keys($schema->columns));
        }

        return self::$_snapshotSigner;
    }

    /** @var bool|null */
    private static $_snapshotSignerGender;

    /**
     * The snapshot keeps the gender of the signer when the column of both
     * sides is there (m261213_160000) — and the signer itself is kept.
     */
    public static function contractorSnapshotHasSignerGender(): bool
    {
        if (self::$_snapshotSignerGender === null) {
            self::$_snapshotSignerGender = static::contractorSnapshotHasSigner()
                && self::hasColumn(self::SNAPSHOT_OUR.'_signer_gender') && self::hasColumn(self::SNAPSHOT_PARTY.'_signer_gender');
        }

        return self::$_snapshotSignerGender;
    }

    /** A day of a term: `end_at` is its last day, the term is over when the next day begins. */
    const DAY = 86400;

    /**
     * Files of the form: tokens of newly attached files (AttachmentsInputWidget)
     * — they get the role $newFilesRole.
     *
     * @var array|string|null
     */
    public $newFiles;

    /**
     * @var string the role of $newFiles set by code; a person never chooses it
     * (newFilesResolvedRole()): the form has only $newFilesOther. Not a safe
     * attribute — a request cannot fill it (a project sent as «scan» would
     * be a confirmation of the signatures)
     */
    public $newFilesRole = CmsContractFile::ROLE_DRAFT;

    /** @var bool|int|string «Это не текст договора»: $newFiles get the role «Другое» */
    public $newFilesOther;

    /**
     * Files already attached, as the form sends them: storage file id =>
     * FILE_DELETE (the file is removed). Nothing else is taken from a request:
     * a role of a file is set by the action that attached it and never changed
     * by a form. A file that is not named stays as it is; only the files the
     * contract had before the save are removed (_saveFormFiles()).
     *
     * @var array|null
     */
    public $fileRoles;

    const FILE_DELETE = '__delete';

    /**
     * An additional agreement changes the term of its contract (the optional
     * block of its form): new dates of the parent, unix days; empty — that
     * date stays. Applied after the save by ContractService::changeParentTerm().
     *
     * @var int|string|null
     */
    public $parentStartAt;

    /** @var int|string|null */
    public $parentEndAt;

    /** @var bool set by ContractService: this save may change the status */
    private $_transition = false;

    /** The text of the refusal to take the last confirming file away from a signed contract. */
    const SIGN_PROOF_KEEP_ERROR = 'Договор подписан обеими сторонами: последний подписанный экземпляр удалить нельзя. Сначала прикрепите другой — кнопкой «Подписанный экземпляр» в карточке договора.';

    /** A sending names a file of another contract. */
    const FOREIGN_FILE_ERROR = 'Выберите файл этого договора.';

    /** A sending by mail or on paper is marked only with a file: the mark records what exactly was sent. */
    const SENT_FILE_ERROR = self::CONTRACT_FILE_ERROR;

    /**
     * The contract itself must be in the CRM before it is sent or signed (owner's remark 12.12.2026, step Д1-15):
     * a file of the contract — its text, the sent file, a signed copy or a scan; not «Другое» and not a copy made
     * before the sides were changed. Through ЭДО too: the operator confirms the signatures, not replaces the file.
     */
    const CONTRACT_FILE_ERROR = 'Прикрепите файл договора: без него договор нельзя отправить и подписать.';

    /** The last file of a contract that was sent or signed stays. */
    const CONTRACT_FILE_KEEP_ERROR = 'Договор отправлен или подписан: последний файл договора удалить нельзя. Сначала прикрепите другой.';

    /** A sending through ЭДО always names its operator — with a file too: without one it confirms nothing. */
    const SENT_EDO_ERROR = 'Укажите оператора ЭДО.';

    /** The field of an ЭДО document: its number at the operator or a link to it — optional (owner's decision 11.12.2026). */
    const EDO_DOCUMENT_LABEL = 'Номер или ссылка на документ';
    const EDO_DOCUMENT_HINT = 'Необязательно. Если есть — ссылка на документ у оператора или его идентификатор.';
    /**
     * The longest value of that field — the size of the column: 2000 after
     * m261211_130000 (a link fits), 255 on a database without that migration.
     */
    public static function edoDocumentMax(): int
    {
        $schema = \Yii::$app->db->getTableSchema(CmsContractSend::tableName());
        $column = $schema ? $schema->getColumn('edo_external_id') : null;

        return $column && (int)$column->size > 0 ? (int)$column->size : 255;
    }

    /** A replaced contract no longer acts: there is nothing to refuse or to terminate (owner's decision 11.12.2026). */
    const REPLACED_ERROR = 'Договор заменён другим: отказ и расторжение недоступны. Если замена ошибочна — отмените её.';

    /** A sending and a signature are marked for a contract that names the requisites of both sides. */
    const REQUISITES_PARTY_ERROR = 'Укажите реквизиты контрагента в договоре: без них отправка и подпись не отмечаются.';
    const REQUISITES_OUR_ERROR = 'Укажите наши реквизиты в договоре: без них отправка и подпись не отмечаются.';

    /** The side has several requisites: the contract does not guess which ones it is made with. */
    const REQUISITES_CHOOSE_ERROR = 'У стороны несколько реквизитов: выберите, с какими заключается договор.';

    /** «Подписан нами при отправке» is a thing of ЭДО: there the signature is put when the document is sent. */
    const SIGN_WITH_SEND_ERROR = 'Подпись вместе с отправкой отмечается только при отправке через ЭДО.';

    /** The window of the second signature: one short line at the field of the chosen confirmation. */
    const SIGN_PROOF_WINDOW_ERROR = 'Прикрепите подписанный экземпляр или укажите оператора ЭДО.';

    /** The second signature confirmed by ЭДО in its window names the operator (the number or a link is optional). */
    const SIGN_PROOF_EDO_ERROR = 'Укажите оператора ЭДО.';

    /** A sending of a contract with several files does not guess which one was sent. */
    const SENT_FILE_CHOOSE_ERROR = 'У договора несколько файлов: выберите, какой из них отправлен, или приложите отправленный файл.';

    /** An additional agreement of an employee who does not see its contract cannot change the term of that contract. */
    const PARENT_HIDDEN_ERROR = 'Основной договор вам недоступен: изменить его срок нельзя.';

    /** The text of the refusal of «signed by both» without a confirmation. */
    const SIGN_PROOF_ERROR = 'Подпись обеих сторон отмечается с подтверждением: прикрепите подписанный экземпляр или скан либо отметьте отправку через ЭДО с оператором.';

    public static function tableName()
    {
        return '{{%cms_contract}}';
    }

    /**
     * @return CmsContractQuery
     */
    public static function find()
    {
        return new CmsContractQuery(get_called_class());
    }

    /** @var bool|null */
    private static $_ready;

    /** The tables exist: the package code may be installed before the migration. */
    /** @var bool[] */
    private static $_columns = [];

    /**
     * A column added after the tables (`replaced_end_at`; `stale_at` of the
     * files and the sendings): the code may be installed before its migration
     * — then the rule of that column is simply off.
     *
     * @param string|null $table the table of the contracts by default
     */
    public static function hasColumn(string $column, ?string $table = null): bool
    {
        $table = $table ?: static::tableName();
        $key = $table.'.'.$column;
        if (!isset(self::$_columns[$key])) {
            $schema = \Yii::$app->db->getTableSchema($table);
            self::$_columns[$key] = $schema !== null && $schema->getColumn($column) !== null;
        }

        return self::$_columns[$key];
    }

    public static function ready(): bool
    {
        if (self::$_ready === null) {
            // Every table of the migration: one interrupted before the files and the sendings is not ready.
            self::$_ready = true;
            foreach ([static::tableName(), CmsContractType::tableName(), CmsContractFile::tableName(), CmsContractSend::tableName()] as $table) {
                if (\Yii::$app->db->getTableSchema($table, true) === null) {
                    self::$_ready = false;
                    break;
                }
            }
        }

        return self::$_ready;
    }

    public function init()
    {
        parent::init();
        $this->on(self::EVENT_BEFORE_DELETE, [$this, '_beforeDeleteContract']);
        $this->on(self::EVENT_AFTER_DELETE, [$this, '_afterDeleteContract']);
        $this->on(self::EVENT_AFTER_INSERT, [$this, '_saveFormFiles']);
        $this->on(self::EVENT_AFTER_UPDATE, [$this, '_saveFormFiles']);
        $this->on(self::EVENT_AFTER_INSERT, [$this, '_applyParentTerm']);
        $this->on(self::EVENT_AFTER_UPDATE, [$this, '_applyParentTerm']);
    }

    public function behaviors()
    {
        // Д2-3а: the additional fields of the kind — the standard related properties (ContractTypePropertiesTrait).
        return array_merge(parent::behaviors(), static::typePropertiesBehavior(), [
            CmsLogBehavior::class => [
                'class' => CmsLogBehavior::class,
                // A change of an additional field is named in the same entry as the other changes of the save.
                'log_extra_changes' => [static::class, 'typePropertyChangesForLog'],
                // The marks have their own feed entries (ContractFeed), the snapshot is technical.
                'no_log_fields' => array_merge(
                    static::contractorSnapshotAttributes(self::SNAPSHOT_OUR),
                    static::contractorSnapshotAttributes(self::SNAPSHOT_PARTY),
                    ['snapshot_at', 'status', 'sent_at', 'send_method', 'signed_our_at', 'signed_party_at', 'refusal_at', 'refusal_side',
                        'ends_at_planned', 'terminated_at', 'termination_reason', 'replaced_end_at'],
                    // The feed is read by employees who may not see the related contract: it is never named there.
                    ['parent_id', 'replaces_contract_id'],
                    // The generation from a template is not a change made by a person; its values repeat the contract.
                    self::generationAttributes()
                ),
                'relation_map' => [
                    'cms_company_id' => 'company',
                    'cms_user_id' => 'user',
                    'worker_id' => 'worker',
                    'cms_contract_type_id' => 'contractType',
                    'our_contractor_id' => 'ourContractor',
                    'contractor_id' => 'contractor',
                ],
                'attribute_value_maps' => [
                    'child_kind' => self::childKinds(),
                    'start_at' => [self::class, 'logDate'],
                    'end_at' => [self::class, 'logDate'],
                ],
            ],
        ]);
    }

    /** A unix day as a date in the "update" entries of the feed. */
    public static function logDate($value)
    {
        return ctype_digit((string)$value) ? self::formatDay((int)$value) : $value;
    }

    /**
     * The days of a contract (start_at, end_at, the dates of the marks) are
     * midnights of the time zone the date field works in — the formatter's
     * one (DateTimeInputWidget). PHP's default zone may differ, so the days
     * are made and shown only through these helpers.
     */
    public static function dayTimeZone(): \DateTimeZone
    {
        $formatter = \Yii::$app->has('formatter') ? \Yii::$app->formatter : null;

        return new \DateTimeZone(($formatter ? $formatter->timeZone : null) ?: \Yii::$app->timeZone ?: date_default_timezone_get());
    }

    /** Today as a unix day. */
    public static function today(): int
    {
        return (new \DateTimeImmutable('today', self::dayTimeZone()))->getTimestamp();
    }

    /** A unix day as «10.12.2026». */
    public static function formatDay(?int $day): string
    {
        return $day ? (new \DateTimeImmutable('@'.$day))->setTimezone(self::dayTimeZone())->format('d.m.Y') : '';
    }

    /** The day before $day (the days are midnights of dayTimeZone(), not a fixed number of seconds). */
    public static function dayBefore(int $day): int
    {
        return (new \DateTimeImmutable('@'.$day))->setTimezone(self::dayTimeZone())->modify('-1 day')->setTime(0, 0)->getTimestamp();
    }

    /** The last day of a term of $months months that starts on $day: a year from 10.12.2026 is through 09.12.2027. */
    public static function termEnd(int $day, int $months): int
    {
        return (new \DateTimeImmutable('@'.$day))->setTimezone(self::dayTimeZone())->modify('+'.$months.' months -1 day')->setTime(0, 0)->getTimestamp();
    }

    // ---------------------------------------------------------------- lists

    /** @return array status => label */
    public static function statuses(): array
    {
        return [
            self::STATUS_DRAFT => 'Черновик',
            self::STATUS_ACTIVE => 'Действует',
            self::STATUS_REFUSAL => 'Заявлен отказ',
            self::STATUS_TERMINATED => 'Расторгнут',
        ];
    }

    /** @return array shown state => label */
    public static function states(): array
    {
        return [
            self::STATE_DRAFT => 'Черновик',
            self::STATE_PENDING => 'Ожидает вступления в силу',
            self::STATE_ACTIVE => 'Действует',
            self::STATE_REFUSAL => 'Заявлен отказ',
            self::STATE_EXPIRED => 'Истёк',
            self::STATE_REPLACED => 'Заменён',
            self::STATE_TERMINATED => 'Расторгнут',
        ];
    }

    public static function stateName(?string $state): string
    {
        return (string)(self::states()[$state] ?? $state);
    }

    /** The tone of a state for `sx-status--<tone>`; '' — neutral. */
    public static function stateTone(?string $state): string
    {
        return [
            self::STATE_PENDING => 'info',
            self::STATE_ACTIVE => 'success',
            self::STATE_REFUSAL => 'warning',
            self::STATE_EXPIRED => 'danger',
            // Not a trouble: the next contract acts instead.
            self::STATE_REPLACED => '',
            self::STATE_TERMINATED => 'danger',
        ][$state] ?? '';
    }

    /** @return array child kind => label */
    public static function childKinds(): array
    {
        return [
            self::CHILD_APPENDIX => 'Приложение',
            self::CHILD_ADDENDUM => 'Дополнительное соглашение',
            self::CHILD_TERMINATION => 'Соглашение о расторжении',
        ];
    }

    /** @return array side => label */
    public static function sides(): array
    {
        return [
            self::SIDE_OUR => 'Мы',
            self::SIDE_PARTY => 'Контрагент',
        ];
    }

    /** @return array sign state => label */
    public static function signStates(): array
    {
        return [
            self::SIGN_NONE => 'Не подписан',
            self::SIGN_OUR => 'Подписан только нами',
            self::SIGN_PARTY => 'Подписан только контрагентом',
            self::SIGN_BOTH => 'Подписан обеими сторонами',
        ];
    }

    // ---------------------------------------------------------------- state

    /** The moment a term with the last day $day is over. */
    public static function dayEnd(int $day): int
    {
        return $day + self::DAY;
    }

    /** The last day by the contract itself: the earlier of the term and the date after a refusal; null — without a term. */
    public function getOwnLastDay(): ?int
    {
        $days = array_filter([
            $this->end_at ? (int)$this->end_at : null,
            $this->status === self::STATUS_REFUSAL && $this->ends_at_planned ? (int)$this->ends_at_planned : null,
        ]);

        return $days ? min($days) : null;
    }

    /**
     * The last day because another contract replaced this one — the day
     * before that one starts (ContractService::applyReplacement()); null — not
     * replaced. It only shortens: the earlier of it and getOwnLastDay() acts.
     */
    public function getReplacedLastDay(): ?int
    {
        return self::hasColumn('replaced_end_at') && $this->replaced_end_at ? (int)$this->replaced_end_at : null;
    }

    /** The last day the contract acts: the earliest of the term, the date after a refusal and the replacement; null — without a term. */
    public function getLastDay(): ?int
    {
        $days = array_filter([$this->getOwnLastDay(), $this->getReplacedLastDay()]);

        return $days ? min($days) : null;
    }

    /**
     * The shown state — the one function of the status and the dates (the
     * list filter CmsContractQuery::state() is the same rule in SQL, the API
     * returns this value).
     *
     * @param int|null $now unix time, the current moment by default
     * @return string STATE_*
     */
    public function getState(?int $now = null): string
    {
        $now = $now ?? time();
        if ($this->status === self::STATUS_DRAFT || !$this->status) {
            return self::STATE_DRAFT;
        }
        if ($this->status === self::STATUS_TERMINATED) {
            return self::STATE_TERMINATED;
        }
        // Replaced: the replacement ended it — not its own term, which would have ended it earlier («Истёк»).
        $own = $this->getOwnLastDay();
        $replaced = $this->getReplacedLastDay();
        if ($replaced !== null && $now >= self::dayEnd($replaced) && ($own === null || $own >= $replaced)) {
            return self::STATE_REPLACED;
        }
        if ($own !== null && $now >= self::dayEnd($own)) {
            return self::STATE_EXPIRED;
        }
        if ($this->status === self::STATUS_REFUSAL) {
            return self::STATE_REFUSAL;
        }

        return $this->start_at && (int)$this->start_at > $now ? self::STATE_PENDING : self::STATE_ACTIVE;
    }

    public function getStateName(): string
    {
        return self::stateName($this->getState());
    }

    /** @return string SIGN_* */
    public function getSignState(): string
    {
        if ($this->signed_our_at && $this->signed_party_at) {
            return self::SIGN_BOTH;
        }
        if ($this->signed_our_at) {
            return self::SIGN_OUR;
        }

        return $this->signed_party_at ? self::SIGN_PARTY : self::SIGN_NONE;
    }

    public function getIsChild(): bool
    {
        return (bool)$this->parent_id;
    }

    /** «Договор», «Приложение», «Дополнительное соглашение»… */
    public function getKindName(): string
    {
        return $this->parent_id ? (string)(self::childKinds()[$this->child_kind] ?? 'Документ') : 'Договор';
    }

    public function asText()
    {
        $text = $this->getKindName().(trim((string)$this->number) !== '' ? ' № '.trim((string)$this->number) : ' без номера');
        if ($this->contract_date && ($time = strtotime((string)$this->contract_date))) {
            $text .= ' от '.date('d.m.Y', $time);
        }

        return $text;
    }

    public function getAsShortText()
    {
        return $this->asText();
    }

    // ------------------------------------------------------------- validation

    /**
     * ContractService: the next save may change the status and the marks. The
     * permission is for one save — afterSave() takes it back, and the service
     * also does when the save did not happen (endTransition()).
     */
    public function allowTransition(\skeeks\cms\contract\ContractService $service): self
    {
        // Not a lever for any code: the permission is taken by the service of the contracts, with itself as the key.
        $this->_transition = true;

        return $this;
    }

    public function endTransition(): void
    {
        $this->_transition = false;
    }

    /**
     * Attributes a list never shows as a column of its own (GridView): an automatic column would print the
     * number of the parent or of the replaced contract to an employee who may not see it.
     */
    public function gridAutoColumnsExcluded(): array
    {
        return array_merge(['parent_id', 'replaces_contract_id'], self::generationAttributes());
    }

    /**
     * The service columns of the generation from a template (step Д2-2):
     * written only by contract\template\ContractGenerator, never loaded from
     * a request, never journalled, never an automatic column of a list.
     *
     * @return string[]
     */
    public static function generationAttributes(): array
    {
        // `pdf_error` (Д2-4) — why the PDF of the generated file was not made: the same kind of a service column.
        return array_merge(['template_version_id', 'template_data', 'generated_at', 'generation_status', 'generation_error'],
            self::hasColumn('pdf_error') ? ['pdf_error'] : []);
    }

    /**
     * The stored row of a contract, locked until the end of the transaction.
     * The row itself is read by the locking query: a plain read after
     * `SELECT id … FOR UPDATE` would come from the snapshot of a transaction
     * that has read before (REPEATABLE READ) and miss what another request
     * committed while this one waited for the lock.
     */
    public static function findLocked(int $id): ?self
    {
        if ($id <= 0) {
            return null;
        }
        $db = static::getDb();
        if ($db->driverName !== 'mysql') {
            return static::findOne($id);
        }

        return static::findBySql('SELECT * FROM '.$db->quoteTableName(static::tableName()).' WHERE id = :id FOR UPDATE', [':id' => $id])->one();
    }

    /** refresh() under the lock of the row (findLocked()); false — the contract is gone. */
    public function refreshLocked(): bool
    {
        return $this->refreshInternal(static::findLocked((int)$this->id));
    }

    /** The database lacks a column of step Д1-10: what depends on it is refused, not done halfway. */
    const NOT_MIGRATED_ERROR = 'База не обновлена до конца (не применены миграции договоров от 11.12.2026): действие недоступно. Обратитесь к администратору.';

    /**
     * What only ContractService writes: the marks of sending, signatures,
     * refusal and termination and the snapshot of the requisites.
     *
     * @return string[]
     */
    public static function serviceAttributes(): array
    {
        return array_merge(
            ['signed_our_at', 'signed_party_at', 'sent_at', 'send_method', 'refusal_at', 'refusal_side', 'ends_at_planned',
                'terminated_at', 'termination_reason', 'snapshot_at'],
            self::hasColumn('replaced_end_at') ? ['replaced_end_at'] : [],
            static::contractorSnapshotAttributes(self::SNAPSHOT_OUR),
            static::contractorSnapshotAttributes(self::SNAPSHOT_PARTY)
        );
    }

    /**
     * A request never fills the marks, the author or the site: load() and
     * setAttributes() skip them whatever the rules say.
     */
    public function safeAttributes()
    {
        return array_values(array_diff(parent::safeAttributes(),
            static::serviceAttributes(), self::generationAttributes(), ['cms_site_id', 'created_by', 'updated_by', 'created_at', 'updated_at']));
    }

    /** The marks a save outside ContractService tries to change. */
    protected function changedServiceAttributes(): array
    {
        $changed = [];
        foreach (static::serviceAttributes() as $attribute) {
            $value = $this->{$attribute};
            if ($this->isNewRecord ? ($value !== null && $value !== '') : $this->isAttributeChanged($attribute, false)) {
                $changed[] = $attribute;
            }
        }

        return $changed;
    }

    public function validateServiceAttributes($attribute)
    {
        if (!$this->_transition && $this->changedServiceAttributes()) {
            $this->addError($attribute, 'Отметки договора (отправка, подписи, отказ, расторжение) ставятся действиями в карточке договора.');
        }
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        // A save without validation passes the rules: the marks are guarded here too.
        if (!$this->_transition && ($changed = $this->changedServiceAttributes())) {
            throw new \yii\base\InvalidCallException('CmsContract: '.implode(', ', $changed).' are written only by contract\\ContractService.');
        }
        // В1: the start of an acting replacer stays — past the rules too (the term changed by an agreement goes
        // through ContractService::changeParentTerm(), which asks the same before it saves).
        if (!$insert && $this->isAttributeChanged('start_at', false) && $this->startChangeError($this->start_at ? (int)$this->start_at : null)) {
            throw new \yii\base\UserException(self::REPLACER_START_ERROR);
        }
        // …and the status: save(false) never makes a stored contract active, refused or terminated, and never
        // enters a new one as active without its confirmation and requisites (validateStatus, validateSignProof
        // and validateRequisites say the same to a form).
        if (!$this->_transition) {
            if (!$insert && $this->isAttributeChanged('status', false)) {
                throw new \yii\base\InvalidCallException('CmsContract: the status is changed only by contract\\ContractService.');
            }
            if ($insert && $this->status !== self::STATUS_DRAFT
                && ($this->status !== self::STATUS_ACTIVE || $this->signProofError() || $this->requisitesError() || $this->contractFileError())) {
                throw new \yii\base\InvalidCallException('CmsContract: a new contract is a draft, or an active one with its confirmation and requisites.');
            }
            // В12: a change of a side needs the columns that mark the earlier confirmations.
            if (!$insert && !$this->parent_id && $this->sidesChanged($this->oldSideAttributes()) && !self::proofColumnsReady() && $this->hasAnyProofRecords()) {
                throw new \yii\base\UserException(self::NOT_MIGRATED_ERROR);
            }
        }
        // A contract entered as active at once is a signed one: its requisites are fixed as at a signature.
        if ($insert && $this->status === self::STATUS_ACTIVE && !$this->snapshot_at) {
            $this->ensureSnapshot();
        }
        // The number (step Д2-3), inside the transaction of this save: a contract made from a template gets the
        // next one of its counter — a creation rolled back spends none; a number typed by hand moves the counter
        // up to itself when it reads as a number of the format of the kind.
        $numbering = \skeeks\cms\contract\ContractNumbering::instance();
        if ($insert && trim((string)$this->number) === '' && $numbering->isAuto($this)) {
            $this->number = $numbering->assign($this);
        } elseif (trim((string)$this->number) !== '' && ($insert || $this->isAttributeChanged('number', false))) {
            $numbering->catchUp($this);
        }
        // Requisites filled into a contract whose sides are fixed already: the empty side of the snapshot is
        // completed (validateSide lets an empty value be filled and never a filled one be changed).
        if (!$insert && $this->snapshot_at) {
            foreach ([self::SNAPSHOT_OUR => 'our_contractor_id', self::SNAPSHOT_PARTY => 'contractor_id'] as $prefix => $attribute) {
                if ($this->{$attribute} && $this->isAttributeChanged($attribute, false) && !$this->hasContractorSnapshot($prefix)) {
                    $this->fillContractorSnapshot($prefix, CmsContractor::findOne((int)$this->{$attribute}));
                }
            }
        }

        return true;
    }

    /**
     * A save with what follows it is one transaction: the files of the form,
     * the term of the parent, the replaced contract (applyReplacement()) and
     * the confirmations left without force by a change of the sides.
     */
    public function transactions()
    {
        return [self::SCENARIO_DEFAULT => self::OP_INSERT | self::OP_UPDATE];
    }

    /**
     * Two drafts saved at the same moment may both pass validateReplaces():
     * the unique index of m261211_140000 refuses the second one, and it is
     * told as the same error of the field, not as a failure of the database.
     */
    public function save($runValidation = true, $attributeNames = null)
    {
        try {
            return parent::save($runValidation, $attributeNames);
        } catch (\yii\db\IntegrityException $e) {
            if (strpos($e->getMessage(), 'cms_contract__replaces_uniq') === false) {
                throw $e;
            }
            $this->_transition = false;
            $this->addError('replaces_contract_id', self::REPLACES_TAKEN_ERROR);

            return false;
        }
    }

    public function afterSave($insert, $changedAttributes)
    {
        $this->_transition = false;
        // Before the events of the save: the journal entry of the contract names the changed fields.
        $this->saveTypeProperties();
        parent::afterSave($insert, $changedAttributes);

        if (!$insert && !$this->parent_id && $this->sidesChanged($changedAttributes)) {
            \skeeks\cms\contract\ContractService::instance()->resetProofs($this);
        }
        // A contract that replaces another one is active from this save (entered as active at once, or the link
        // was put into an active contract): the replaced one ends the day before. A signature does it in the service.
        $acting = in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_REFUSAL], true);
        $linked = array_key_exists('replaces_contract_id', $changedAttributes)
            && (int)$changedAttributes['replaces_contract_id'] !== (int)$this->replaces_contract_id;
        if ($acting && !$this->parent_id && ($insert || $linked)) {
            $service = \skeeks\cms\contract\ContractService::instance();
            if (!$insert && $changedAttributes['replaces_contract_id']) {
                $service->replacementLeft((int)$changedAttributes['replaces_contract_id'], 'В договоре, который заменил этот, ссылка на замену убрана');
            }
            $service->applyReplacement($this);
        }
    }

    /**
     * Whether a save changed a side of the contract: the company, the person
     * client, or filled requisites of either side. Requisites put into an
     * empty field are a completion, not a change (the rule of Д1-8).
     */
    /** The stored values of the side attributes that this save changes (as afterSave() gets them). */
    protected function oldSideAttributes(): array
    {
        $old = [];
        foreach (['cms_company_id', 'cms_user_id', 'our_contractor_id', 'contractor_id'] as $attribute) {
            if ($this->isAttributeChanged($attribute, false)) {
                $old[$attribute] = $this->getOldAttribute($attribute);
            }
        }

        return $old;
    }

    /** `stale_at` of the files and the sendings is there (m261211_110000). */
    public static function proofColumnsReady(): bool
    {
        return self::hasColumn('stale_at', CmsContractFile::tableName()) && self::hasColumn('stale_at', CmsContractSend::tableName());
    }

    /** The contract has signed copies or sendings — what a change of the sides must mark. */
    public function hasAnyProofRecords(): bool
    {
        return CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$this->id, 'role' => CmsContractFile::SIGNED_ROLES])->exists()
            || CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$this->id])->exists();
    }

    protected function sidesChanged(array $changedAttributes): bool
    {
        foreach (['cms_company_id', 'cms_user_id', 'our_contractor_id', 'contractor_id'] as $attribute) {
            if (!array_key_exists($attribute, $changedAttributes) || (int)$changedAttributes[$attribute] === (int)$this->{$attribute}) {
                continue;
            }
            if (in_array($attribute, ['cms_company_id', 'cms_user_id'], true) || (int)$changedAttributes[$attribute]) {
                return true;
            }
        }

        return false;
    }

    public function beforeValidate()
    {
        if (!$this->cms_site_id && \Yii::$app->has('skeeks') && \Yii::$app->skeeks->site) {
            $this->cms_site_id = (int)\Yii::$app->skeeks->site->id;
        }
        foreach (['cms_company_id', 'cms_user_id', 'worker_id', 'parent_id', 'replaces_contract_id', 'our_contractor_id', 'contractor_id',
                     'start_at', 'end_at', 'prolong_months', 'contract_date', 'child_kind'] as $attribute) {
            if ($this->{$attribute} === '' || $this->{$attribute} === '0' || $this->{$attribute} === 0) {
                $this->{$attribute} = null;
            }
        }
        // Zero days is a value («отказ — до последнего дня срока», «напомнить в последний день»); only an empty field is «not set».
        foreach (['notice_days', 'remind_days'] as $attribute) {
            if ($this->{$attribute} === '') {
                $this->{$attribute} = null;
            }
        }
        if ($this->isNewRecord) {
            if (!$this->status) {
                $this->status = self::STATUS_DRAFT;
            }
            if (!$this->worker_id && ($worker = CrmAccess::actingWorker())) {
                $this->worker_id = (int)$worker->id;
            }
        }
        // The requisites of the sides (owner's decision 11.12.2026): the only requisites of the chosen side and our
        // default ones are put by themselves — in the form, the service and the API alike. Several are chosen by a person.
        if (!$this->parent_id) {
            if (!$this->contractor_id && count($ids = $this->partyContractorIds()) === 1) {
                $this->contractor_id = $ids[0];
            }
            if (!$this->our_contractor_id && ($our = self::defaultOurContractorId())) {
                $this->our_contractor_id = $our;
            }
        }
        // A child document takes the side, the contractors and the kind of its contract.
        if ($this->parent_id && ($parent = self::findOne((int)$this->parent_id))) {
            foreach (['cms_site_id', 'cms_company_id', 'cms_user_id', 'our_contractor_id', 'contractor_id', 'cms_contract_type_id'] as $attribute) {
                $this->{$attribute} = $parent->{$attribute};
            }
        }

        return parent::beforeValidate();
    }

    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [['number', 'subject', 'comment'], 'trim'],
            [['number', 'subject', 'comment'], 'default', 'value' => null],
            [['cms_site_id', 'cms_contract_type_id'], 'required'],
            [['status'], 'validateServiceAttributes', 'skipOnEmpty' => false],
            [['cms_site_id', 'cms_company_id', 'cms_user_id', 'worker_id', 'cms_contract_type_id', 'parent_id', 'replaces_contract_id',
                'our_contractor_id', 'contractor_id', 'start_at', 'end_at'], 'integer'],
            [['is_auto_prolong'], 'boolean'],
            [['prolong_months'], 'integer', 'min' => 1, 'max' => 1200],
            [['notice_days', 'remind_days'], 'integer', 'min' => 0, 'max' => 3650],
            [['number'], 'string', 'max' => 64],
            [['child_kind'], 'string', 'max' => 16],
            [['subject', 'comment'], 'string', 'max' => 20000],
            [['contract_date'], 'date', 'format' => 'php:Y-m-d', 'message' => 'Дата договора указана неверно.'],
            [['end_at'], 'compare', 'compareAttribute' => 'start_at', 'operator' => '>=', 'type' => 'number', 'skipOnEmpty' => true,
                'when' => fn() => (bool)$this->start_at, 'whenClient' => 'function () { return false; }',
                'message' => 'Окончание срока не может быть раньше начала.'],

            [['status'], 'validateStatus', 'skipOnEmpty' => false],
            [['parent_id'], 'validateParent', 'skipOnEmpty' => false],
            [['cms_contract_type_id'], 'exist', 'skipOnError' => true, 'targetClass' => CmsContractType::class, 'targetAttribute' => ['cms_contract_type_id' => 'id']],
            [['cms_contract_type_id'], 'validateType'],
            // Д2-3а: the values of the additional fields given with this save.
            [['cms_contract_type_id'], 'validateTypeProperties', 'skipOnEmpty' => false],

            // The side: exactly one, available to the acting employee (as a bill without a deal).
            [['cms_company_id'], 'validateSide', 'skipOnEmpty' => false],
            [['cms_company_id'], 'exist', 'skipOnError' => true, 'targetClass' => CmsCompany::class, 'targetAttribute' => ['cms_company_id' => 'id']],
            [['cms_user_id'], 'exist', 'skipOnError' => true, 'targetClass' => CmsUser::class, 'targetAttribute' => ['cms_user_id' => 'id']],
            [['worker_id'], 'exist', 'skipOnError' => true, 'targetClass' => CmsUser::class, 'targetAttribute' => ['worker_id' => 'id'],
                'filter' => ['is_worker' => 1], 'message' => 'Ответственный — сотрудник.'],
            [['our_contractor_id', 'contractor_id'], 'validateContractor'],
            [['contractor_id'], 'validateRequisites', 'skipOnEmpty' => false],
            [['replaces_contract_id'], 'validateReplaces'],
            [['start_at'], 'validateStartAt', 'skipOnEmpty' => false],

            [['newFiles'], 'filter', 'filter' => static fn($value) => array_values(array_filter((array)$value, static fn($one) => is_string($one) && $one !== ''))],
            [['newFiles'], 'validateNewFiles'],
            [['newFilesOther'], 'boolean'],
            // Only removals: a role named for a file is dropped here, whatever it is.
            [['fileRoles'], 'filter', 'filter' => static fn($value) => self::fileRemovals($value)],
            // After the files of the form are known: a file and the mark may come in one request.
            // «!»: validated, never filled from a request (the mark itself is written by ContractService).
            [['!signed_party_at'], 'validateSignProof', 'skipOnEmpty' => false],
            [['parentStartAt', 'parentEndAt'], 'integer'],
            [['parentEndAt'], 'validateParentTerm', 'skipOnEmpty' => false],
        ]);
    }

    /** The kind belongs to the site of the contract (a child takes the kind of its parent). */
    public function validateType($attribute)
    {
        if ($this->parent_id || (!$this->isNewRecord && !$this->isAttributeChanged($attribute, false))) {
            return;
        }
        $siteId = CmsContractType::find()->andWhere(['id' => (int)$this->{$attribute}])->select('cms_site_id')->scalar();
        if ($siteId && $this->cms_site_id && (int)$siteId !== (int)$this->cms_site_id) {
            $this->addError($attribute, 'Выберите вид договора этого сайта.');
        }
    }

    public function validateStatus($attribute)
    {
        if (!isset(self::statuses()[$this->status])) {
            $this->addError($attribute, 'Неизвестный статус договора.');
            return;
        }
        if ($this->_transition) {
            return;
        }
        if ($this->isNewRecord) {
            // An old contract with its scan is entered as active at once; the rest only by the actions.
            if (!in_array($this->status, [self::STATUS_DRAFT, self::STATUS_ACTIVE], true)) {
                $this->addError($attribute, 'Новый договор — черновик или действующий.');
            }
        } elseif ($this->isAttributeChanged('status', false)) {
            $this->addError($attribute, 'Статус договора меняется действиями: «Подписан», «Заявлен отказ», «Расторгнуть».');
        }
    }

    /**
     * Whether saving makes the contract «signed by both»: the second of the
     * two signature marks is being set, or a new contract is entered as
     * active at once (an old signed one).
     */
    public function needsSignProof(): bool
    {
        if ($this->isNewRecord) {
            return $this->status === self::STATUS_ACTIVE || ($this->signed_our_at && $this->signed_party_at);
        }

        return $this->signed_our_at && $this->signed_party_at
            && ($this->isAttributeChanged('signed_our_at', false) || $this->isAttributeChanged('signed_party_at', false));
    }

    /**
     * The confirmation of both signatures (owner's decisions 10.12.2026 and
     * 11.12.2026): a file «Подписан обеими сторонами» or «Скан», or a sending
     * through ЭДО that names the operator — the number of the document or a
     * link to it is an extra detail, not a condition. The files of the form
     * being saved (newFiles, fileRoles) are counted as they will be after it.
     */
    public function hasSignProof(): bool
    {
        $roles = [];
        if (!$this->isNewRecord) {
            $removed = self::fileRemovals($this->fileRoles) ?: [];
            // A copy attached before the sides were changed confirms nothing (owner's decision 11.12.2026).
            foreach (CmsContractFile::find()->select(['storage_file_id', 'role'])->andWhere(['cms_contract_id' => (int)$this->id])
                         ->andWhere(CmsContractFile::actualCondition())->asArray()->all() as $row) {
                if (!isset($removed[(int)$row['storage_file_id']])) {
                    $roles[] = (string)$row['role'];
                }
            }
        }
        if (array_filter((array)$this->newFiles, static fn($one) => is_string($one) && $one !== '')) {
            $roles[] = $this->newFilesResolvedRole($this->isNewRecord);
        }
        if (array_intersect($roles, CmsContractFile::SIGN_PROOF_ROLES)) {
            return true;
        }

        return !$this->isNewRecord && CmsContractSend::find()
                ->andWhere(['cms_contract_id' => (int)$this->id, 'method' => CmsContractSend::METHOD_EDO])
                ->andWhere(CmsContractSend::actualCondition())
                ->andWhere(CmsContractSend::edoDocumentCondition())->exists();
    }

    /**
     * What a form may ask about attached files: only removals. Roles are
     * never taken from a request — a project turned into «scan» would confirm
     * the signatures.
     *
     * @return array|null storage file id => FILE_DELETE
     */
    public static function fileRemovals($value): ?array
    {
        if (!is_array($value)) {
            return null;
        }
        $removals = [];
        foreach ($value as $id => $command) {
            if ($command === self::FILE_DELETE && (int)$id > 0) {
                $removals[(int)$id] = self::FILE_DELETE;
            }
        }

        return $removals ?: null;
    }

    /** The one refusal of a second signature without a confirmation: the form, the windows and the service say it. */
    public function signProofError(): ?string
    {
        return $this->needsSignProof() && !$this->hasSignProof() ? self::SIGN_PROOF_ERROR : null;
    }

    /**
     * The contract has a file of the contract itself (step Д1-15): one the
     * selection sendableFiles() gives — the text, the sent file, a signed
     * copy or a scan; not «Другое», not a copy made before the sides were
     * changed. The files of the form being saved (newFiles, fileRoles) are
     * counted as they will be after it. The one function of the rule: the
     * form, the windows, the service and the API ask here.
     */
    public function hasContractFile(): bool
    {
        if (array_filter((array)$this->newFiles, static fn($one) => is_string($one) && $one !== '')
            && $this->newFilesResolvedRole($this->isNewRecord) !== CmsContractFile::ROLE_OTHER) {
            return true;
        }
        if ($this->isNewRecord) {
            return false;
        }
        $removed = self::fileRemovals($this->fileRoles) ?: [];
        $query = $this->sendableFiles();
        if ($removed) {
            $query->andWhere(['not in', 'storage_file_id', array_keys($removed)]);
        }

        return $query->exists();
    }

    /** Why the contract cannot be sent or signed yet; null — it has its file (or the action brings one). */
    public function contractFileError(bool $hasNewFiles = false): ?string
    {
        return $hasNewFiles || $this->hasContractFile() ? null : self::CONTRACT_FILE_ERROR;
    }

    /** The contract was sent or signed, or acts: what needs the file of the contract. */
    public function hasContractMarks(): bool
    {
        return $this->status !== self::STATUS_DRAFT || $this->sent_at || $this->signed_our_at || $this->signed_party_at;
    }

    /**
     * A contract marked as sent or signed without a file of the contract —
     * written before the rule of step Д1-15. Nothing is repaired: the card
     * warns, the list has a filter (CmsContractQuery::withoutContractFile()).
     */
    public function lacksContractFile(): bool
    {
        return !$this->isNewRecord && $this->hasContractMarks() && !$this->sendableFiles()->exists();
    }

    /**
     * Whether the files of the form being saved take the last file of the
     * contract away from a contract that was sent or signed. A contract that
     * had none (marked before the rule) and a draft never sent are edited freely.
     */
    public function losesContractFile(): bool
    {
        if ($this->isNewRecord || !$this->hasContractMarks() || !self::fileRemovals($this->fileRoles) || $this->hasContractFile()) {
            return false;
        }

        return $this->sendableFiles()->exists();
    }

    public function validateSignProof($attribute)
    {
        if ($error = $this->signProofError()) {
            // Under the files field: that is where the person fixes it.
            $this->addError('newFiles', $error);
        } elseif ($this->losesSignProof()) {
            $this->addError('newFiles', self::SIGN_PROOF_KEEP_ERROR);
        } elseif ($this->isNewRecord && $this->status === self::STATUS_ACTIVE && !$this->_transition && ($error = $this->contractFileError())) {
            // Entered as active at once: the signed copy of the form is the contract; a file «Другое» is not.
            $this->addError('newFiles', $error);
        } elseif ($this->losesContractFile()) {
            $this->addError('newFiles', self::CONTRACT_FILE_KEEP_ERROR);
        }
    }

    /**
     * Whether the files of the form being saved take the confirmation away
     * from a signed contract: the last confirming file is removed or gets
     * another role. A contract that had no confirmation (entered before the
     * rule) is edited freely; a draft («Вернуть в работу») too.
     */
    public function losesSignProof(): bool
    {
        if ($this->isNewRecord || $this->status === self::STATUS_DRAFT || !is_array($this->fileRoles) || !$this->fileRoles || $this->hasSignProof()) {
            return false;
        }
        [$fileRoles, $newFiles] = [$this->fileRoles, $this->newFiles];
        $this->fileRoles = $this->newFiles = null;
        try {
            return $this->hasSignProof();
        } finally {
            [$this->fileRoles, $this->newFiles] = [$fileRoles, $newFiles];
        }
    }

    public function validateParent($attribute)
    {
        if (!$this->isNewRecord && $this->isAttributeChanged('parent_id', false)) {
            $this->addError($attribute, 'Документ нельзя перенести в другой договор.');
            return;
        }
        if (!$this->parent_id) {
            if ($this->child_kind) {
                $this->addError('child_kind', 'Вид документа указывается только у приложений и соглашений к договору.');
            }
            return;
        }
        $parent = self::findOne((int)$this->parent_id);
        if (!$parent) {
            $this->addError($attribute, 'Основной договор не найден.');
            return;
        }
        if ($parent->parent_id) {
            $this->addError($attribute, 'Приложения и соглашения создаются только к основному договору.');
            return;
        }
        if (!isset(self::childKinds()[$this->child_kind])) {
            $this->addError('child_kind', 'Выберите вид документа: приложение, доп. соглашение или соглашение о расторжении.');
        }
        if ($this->isNewRecord && ($worker = CrmAccess::actingWorker())
            && !self::find()->forManager($worker)->andWhere([self::tableName().'.id' => (int)$parent->id])->exists()) {
            $this->addError($attribute, 'Основной договор не найден.');
        }
    }

    public function validateSide($attribute)
    {
        if ($this->cms_company_id && $this->cms_user_id) {
            $this->addError($attribute, 'Договор заключается либо с компанией, либо с клиентом: укажите что-то одно.');
            return;
        }
        if (!$this->cms_company_id && !$this->cms_user_id) {
            $this->addError($attribute, 'Укажите, с кем договор: компанию или клиента.');
            return;
        }
        $sideChanged = !$this->isNewRecord && ($this->isAttributeChanged('cms_company_id', false) || $this->isAttributeChanged('cms_user_id', false));
        // Filling empty requisites is not a change of the sides: a contract sent before the requisites were asked
        // for must be completable. A filled value never changes here.
        $contractorsChanged = false;
        foreach (['our_contractor_id', 'contractor_id'] as $requisites) {
            if (!$this->isNewRecord && $this->isAttributeChanged($requisites, false) && $this->getOldAttribute($requisites)) {
                $contractorsChanged = true;
            }
        }
        if (!$this->parent_id && ($sideChanged || $contractorsChanged)) {
            if ($this->getOldAttribute('snapshot_at')) {
                $this->addError($sideChanged ? $attribute : 'contractor_id', 'Стороны договора зафиксированы при отправке или подписании и не меняются.');
                return;
            }
            if ($this->getChildren()->exists()) {
                $this->addError($sideChanged ? $attribute : 'contractor_id', 'У договора есть приложения или соглашения: стороны не меняются.');
                return;
            }
            // A replacement is within one side: a contract another one replaces keeps its side (the other
            // contract is not named — the employee may not see it).
            if ($sideChanged && $this->getReplacedBy()->exists()) {
                $this->addError($attribute, self::REPLACED_SIDE_ERROR);
                return;
            }
            // A service is provided to the client of its contract (CmsDeal::validateContract()).
            if ($sideChanged && CmsDeal::hasContractColumn() && $this->getDeals()->exists()) {
                $this->addError($attribute, 'По договору оказываются услуги: сторона не меняется. Сначала уберите договор из услуг.');
                return;
            }
        }
        // The client must be available to the acting employee; a hidden one is never named.
        if (!$this->parent_id) {
            CrmAccess::instance()->validateLeadLink($this, $this->cms_company_id ? 'cms_company_id' : 'cms_user_id');
        }
    }

    /** @return int[] the requisites (contractors) of the chosen side — the company, otherwise the person */
    public function partyContractorIds(): array
    {
        if ($this->cms_company_id) {
            $query = CmsCompany2contractor::find()->select('cms_contractor_id')->andWhere(['cms_company_id' => (int)$this->cms_company_id]);
        } elseif ($this->cms_user_id) {
            $query = CmsContractorMap::find()->select('cms_contractor_id')->andWhere(['cms_user_id' => (int)$this->cms_user_id]);
        } else {
            return [];
        }

        return array_values(array_unique(array_map('intval', $query->column())));
    }

    /**
     * Why a sending or a signature cannot be marked yet: the contract names
     * no requisites of a side (a snapshot written earlier counts). Child
     * documents take the sides of their contract and are not asked.
     */
    public function requisitesError(): ?string
    {
        // A child document is signed and sent by the sides of its contract (owner's decision 11.12.2026, В3):
        // the actual requisites and the snapshot of the parent are asked, not the copy the child took when it
        // was saved.
        if ($this->parent_id) {
            $parent = self::findOne((int)$this->parent_id);

            return $parent && !$parent->parent_id ? $parent->requisitesError() : null;
        }
        if (!$this->contractor_id && !$this->hasContractorSnapshot(self::SNAPSHOT_PARTY)) {
            return self::REQUISITES_PARTY_ERROR;
        }

        return !$this->our_contractor_id && !$this->hasContractorSnapshot(self::SNAPSHOT_OUR) ? self::REQUISITES_OUR_ERROR : null;
    }

    /**
     * The requisites of the other side in a form: several requisites of the
     * side need a choice; a side without requisites may have a draft (the
     * card warns), but a contract entered as active at once needs both.
     */
    public function validateRequisites($attribute)
    {
        if ($this->parent_id || (!$this->cms_company_id && !$this->cms_user_id)) {
            return;
        }
        if (!$this->contractor_id && count($this->partyContractorIds()) > 1) {
            $this->addError('contractor_id', self::REQUISITES_CHOOSE_ERROR);
        } elseif ($this->isNewRecord && $this->status === self::STATUS_ACTIVE && ($error = $this->requisitesError())) {
            $this->addError($error === self::REQUISITES_OUR_ERROR ? 'our_contractor_id' : 'contractor_id', $error);
        }
    }

    public function validateContractor($attribute)
    {
        // Unchanged requisites are checked again when the side changes: they belong to the previous one.
        $sideChanged = $attribute === 'contractor_id' && ($this->isAttributeChanged('cms_company_id', false) || $this->isAttributeChanged('cms_user_id', false));
        if ($this->parent_id || !$this->{$attribute} || (!$this->isNewRecord && !$sideChanged && !$this->isAttributeChanged($attribute, false))) {
            return;
        }
        $contractor = CmsContractor::findOne((int)$this->{$attribute});
        if ($attribute === 'our_contractor_id') {
            if (!$contractor || !$contractor->is_our) {
                $this->addError($attribute, 'Выберите нашего контрагента.');
            }
            return;
        }
        $owned = $contractor && ($this->cms_company_id
                ? CmsCompany2contractor::find()->andWhere(['cms_company_id' => (int)$this->cms_company_id, 'cms_contractor_id' => (int)$contractor->id])->exists()
                : CmsContractorMap::find()->andWhere(['cms_user_id' => (int)$this->cms_user_id, 'cms_contractor_id' => (int)$contractor->id])->exists());
        if (!$owned) {
            $this->addError($attribute, 'Выберите контрагента из реквизитов этой стороны.');
        }
    }

    /** The link «Заменяет договор» of a contract whose side was changed points to a contract of the previous side. */
    const REPLACES_SIDE_ERROR = 'Договор заменяет другой договор прежней стороны. Сначала уберите ссылку «Заменяет договор».';

    /** The side of a contract that another contract replaces cannot be changed: the replacement is within one side. */
    const REPLACED_SIDE_ERROR = 'Этот договор указан заменяемым в другом договоре: сторону изменить нельзя, пока та замена не убрана.';

    /** A replacement that is not within one side and one site is never applied (ContractService::applyReplacement()). */
    const REPLACEMENT_BROKEN_ERROR = 'Замена указана неверно: заменяемый договор не относится к этой стороне. Уберите ссылку «Заменяет договор» в договоре и повторите.';

    /** One contract is replaced by one contract. */
    const REPLACES_TAKEN_ERROR = 'Этот договор уже заменён другим договором.';

    /**
     * A replacement is within one side (the company, or the person client of a
     * contract without a company), one site and between main contracts — the
     * integrity of the link, whoever sees the other contract. The kind may
     * differ: a contract of a new kind may replace one of an old kind.
     */
    public function replaceableBy(self $new): bool
    {
        if ((int)$this->id === (int)$new->id || $this->parent_id || $new->parent_id || (int)$this->cms_site_id !== (int)$new->cms_site_id) {
            return false;
        }

        return $new->cms_company_id
            ? (int)$this->cms_company_id === (int)$new->cms_company_id
            : !$this->cms_company_id && (int)$new->cms_user_id > 0 && (int)$this->cms_user_id === (int)$new->cms_user_id;
    }

    public function validateReplaces($attribute)
    {
        $sideChanged = !$this->isNewRecord && ($this->isAttributeChanged('cms_company_id', false) || $this->isAttributeChanged('cms_user_id', false)
                || $this->isAttributeChanged('cms_site_id', false));
        if (!$this->isNewRecord && !$this->isAttributeChanged($attribute, false)) {
            // The link stays and the side changes: the link must still be within one side — checked whether
            // the employee sees the other contract or not, and without naming it.
            if ($sideChanged && (!($kept = self::findOne((int)$this->{$attribute})) || !$kept->replaceableBy($this))) {
                $this->addError($attribute, self::REPLACES_SIDE_ERROR);
            }

            return;
        }
        $query = self::find()->andWhere([self::tableName().'.id' => (int)$this->{$attribute}])->main();
        if ($worker = CrmAccess::actingWorker()) {
            $query->forManager($worker);
        }
        $other = $query->one();
        if (!$other || !$other->replaceableBy($this)) {
            $this->addError($attribute, 'Заменить можно другой договор этой же стороны.');
            return;
        }
        // One chain: a contract is replaced by one contract, and never by one it replaced itself.
        $taken = self::find()->andWhere(['replaces_contract_id' => (int)$other->id]);
        if (!$this->isNewRecord) {
            $taken->andWhere(['!=', 'id', (int)$this->id]);
        }
        if ($taken->exists()) {
            $this->addError($attribute, self::REPLACES_TAKEN_ERROR);
            return;
        }
        if (!$this->isNewRecord) {
            $seen = [];
            for ($cursor = $other; $cursor && $cursor->replaces_contract_id && !isset($seen[(int)$cursor->id]); $cursor = self::findOne((int)$cursor->replaces_contract_id)) {
                $seen[(int)$cursor->id] = true;
                if ((int)$cursor->replaces_contract_id === (int)$this->id) {
                    $this->addError($attribute, 'Этот договор сам заменяет текущий: замена по кругу невозможна.');
                    return;
                }
            }
        }
    }

    public function validateNewFiles($attribute)
    {
        foreach ((array)$this->newFiles as $token) {
            if (!TemporaryUploads::isToken($token) || !TemporaryUploads::path($token)) {
                $this->addError($attribute, 'Файл «'.(TemporaryUploads::isToken($token) ? TemporaryUploads::name($token) : 'без имени').'» устарел: прикрепите его заново.');
            }
        }
    }

    /**
     * The start of an acting contract that has replaced another one is not
     * changed (owner's decision 11.12.2026, В1): the old contract was ended
     * on the day before this start, and nothing recalculates that day.
     */
    const REPLACER_START_ERROR = 'Этот договор заменил прежний, и прежний прекращён днём раньше его начала: дату начала изменить нельзя. '
        .'Чтобы изменить её, верните договор в работу, отмените замену в карточке прежнего договора и подпишите договор заново.';

    /** This acting contract has ended the contract it replaces (`replaced_end_at` of that one is its work). */
    public function hasAppliedReplacement(): bool
    {
        return !$this->parent_id && $this->replaces_contract_id && self::hasColumn('replaced_end_at')
            && in_array($this->isNewRecord ? $this->status : ($this->getOldAttribute('status') ?: $this->status), [self::STATUS_ACTIVE, self::STATUS_REFUSAL], true)
            && self::find()->andWhere(['id' => (int)($this->getOldAttribute('replaces_contract_id') ?: $this->replaces_contract_id)])
                ->andWhere(['not', ['replaced_end_at' => null]])->exists();
    }

    /** Why the start cannot become $start; null — it can. One rule for the form, the API and an agreement of the term. */
    public function startChangeError(?int $start): ?string
    {
        $stored = $this->isNewRecord ? null : ((int)$this->getOldAttribute('start_at') ?: null);

        return !$this->isNewRecord && $start !== $stored && $this->hasAppliedReplacement() ? self::REPLACER_START_ERROR : null;
    }

    public function validateStartAt($attribute)
    {
        if ($error = $this->startChangeError($this->start_at ? (int)$this->start_at : null)) {
            $this->addError($attribute, $error);
        }
    }

    public function validateParentTerm($attribute)
    {
        if (!$this->parentStartAt && !$this->parentEndAt) {
            return;
        }
        $parent = $this->parent_id ? self::findOne((int)$this->parent_id) : null;
        if (!$parent || $this->child_kind !== self::CHILD_ADDENDUM) {
            $this->addError($attribute, 'Срок основного договора меняет только дополнительное соглашение.');
            return;
        }
        // The term of a contract is changed only by an employee who sees that contract.
        if (!$this->visibleParent()) {
            $this->addError($attribute, self::PARENT_HIDDEN_ERROR);
            return;
        }
        if ($parent->status === self::STATUS_TERMINATED) {
            $this->addError($attribute, 'Основной договор расторгнут.');
            return;
        }
        if ($this->parentStartAt && ($error = $parent->startChangeError((int)$this->parentStartAt))) {
            $this->addError('parentStartAt', $error);
            return;
        }
        $start = (int)($this->parentStartAt ?: $parent->start_at);
        $end = (int)($this->parentEndAt ?: $parent->end_at);
        if ($start && $end && $end < $start) {
            $this->addError($attribute, 'Окончание срока не может быть раньше начала.');
        }
    }

    /** After a save: the new term of the parent, with its feed entry. */
    public function _applyParentTerm()
    {
        $start = $this->parentStartAt ? (int)$this->parentStartAt : null;
        $end = $this->parentEndAt ? (int)$this->parentEndAt : null;
        $this->parentStartAt = $this->parentEndAt = null;
        if ($start || $end) {
            \skeeks\cms\contract\ContractService::instance()->changeParentTerm($this, $start, $end);
        }
    }

    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
            'parentStartAt' => 'Новое начало действия основного договора',
            'parentEndAt' => 'Новое окончание основного договора (последний день)',
            'cms_company_id' => 'Компания',
            'cms_user_id' => 'Клиент',
            'worker_id' => 'Ответственный',
            'cms_contract_type_id' => 'Вид договора',
            'parent_id' => 'Основной договор',
            'child_kind' => 'Вид документа',
            'replaces_contract_id' => 'Заменяет договор',
            'our_contractor_id' => 'Наш контрагент',
            'contractor_id' => 'Контрагент стороны',
            'number' => 'Номер',
            'contract_date' => 'Дата договора',
            'subject' => 'Предмет',
            'comment' => 'Комментарий',
            'start_at' => 'Начало действия',
            'end_at' => 'Окончание (последний день)',
            'is_auto_prolong' => 'Автопродление',
            'prolong_months' => 'Продлевается на, месяцев',
            'notice_days' => 'Отказ от продления — за, дней',
            'remind_days' => 'Напомнить о сроке отказа — за, дней',
            'status' => 'Статус',
            'refusal_at' => 'Отказ заявлен',
            'refusal_side' => 'Кто заявил отказ',
            'ends_at_planned' => 'Действует до',
            'terminated_at' => 'Расторгнут',
            'termination_reason' => 'Причина расторжения',
            'signed_our_at' => 'Подписан нами',
            'signed_party_at' => 'Подписан контрагентом',
            'sent_at' => 'Отправлен',
            'send_method' => 'Способ отправки',
            'newFiles' => 'Файлы',
            'newFilesRole' => 'Что это за файлы',
            'newFilesOther' => 'Это не текст договора',
        ]);
    }

    public function attributeHints()
    {
        return ArrayHelper::merge(parent::attributeHints(), [
            'end_at' => 'Пусто — договор бессрочный.',
            'status' => 'Старый договор, который уже действует, можно внести сразу действующим.',
            'notice_days' => 'За сколько дней до окончания срока нужно заявить, что договор не продлевается.',
        ]);
    }

    // ------------------------------------------------------------- relations

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCompany()
    {
        return $this->hasOne(CmsCompany::class, ['id' => 'cms_company_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getUser()
    {
        return $this->hasOne(CmsUser::class, ['id' => 'cms_user_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getWorker()
    {
        return $this->hasOne(CmsUser::class, ['id' => 'worker_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getContractType()
    {
        return $this->hasOne(CmsContractType::class, ['id' => 'cms_contract_type_id']);
    }

    /**
     * The edition of the template the file of the contract is generated from.
     *
     * @return \yii\db\ActiveQuery
     */
    public function getTemplateVersion()
    {
        return $this->hasOne(CmsContractTemplateVersion::class, ['id' => 'template_version_id']);
    }

    /**
     * @return CmsContractQuery
     */
    public function getParent()
    {
        return $this->hasOne(self::class, ['id' => 'parent_id']);
    }

    /**
     * @return CmsContractQuery
     */
    public function getChildren()
    {
        return $this->hasMany(self::class, ['parent_id' => 'id'])->orderBy(['contract_date' => SORT_ASC, 'id' => SORT_ASC]);
    }

    /**
     * @return CmsContractQuery
     */
    public function getReplacesContract()
    {
        return $this->hasOne(self::class, ['id' => 'replaces_contract_id']);
    }

    /**
     * The contracts that replaced this one («заменён договором №»).
     *
     * @return CmsContractQuery
     */
    public function getReplacedBy()
    {
        return $this->hasMany(self::class, ['replaces_contract_id' => 'id']);
    }

    /**
     * The related contracts an employee sees (CmsContractQuery::forManager()):
     * a card, a form and the API name only these; of the rest they tell only
     * that it exists — no number, no id.
     *
     * @param User|null $user null — the current user
     */
    public function visibleParent($user = null): ?self
    {
        return $this->parent_id ? $this->visibleTo($this->getParent(), $user)->one() : null;
    }

    /** @return CmsContractQuery */
    public function visibleChildren($user = null)
    {
        return $this->visibleTo($this->getChildren(), $user);
    }

    public function visibleReplaces($user = null): ?self
    {
        return $this->replaces_contract_id ? $this->visibleTo($this->getReplacesContract(), $user)->one() : null;
    }

    /** @return CmsContractQuery */
    public function visibleReplacedBy($user = null)
    {
        return $this->visibleTo($this->getReplacedBy(), $user);
    }

    /**
     * The contract that replaced this one and acts (or acted): the mark
     * `replaced_end_at` is its work. One at most (validateReplaces()).
     */
    public function actingReplacer(): ?self
    {
        return $this->getReplacedBy()->andWhere([self::tableName().'.status' => [self::STATUS_ACTIVE, self::STATUS_REFUSAL, self::STATUS_TERMINATED]])
            ->orderBy([self::tableName().'.id' => SORT_DESC])->limit(1)->one();
    }

    /** System work (the console, a job) has no viewer: nothing is hidden from it. */
    private function visibleTo(CmsContractQuery $query, $user): CmsContractQuery
    {
        if ($user === null && (!\Yii::$app->has('user') || !(\Yii::$app->user instanceof \yii\web\User) || \Yii::$app->user->isGuest)) {
            return $query;
        }

        return $query->forManager($user);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getOurContractor()
    {
        return $this->hasOne(CmsContractor::class, ['id' => 'our_contractor_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getContractor()
    {
        return $this->hasOne(CmsContractor::class, ['id' => 'contractor_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getContractFiles()
    {
        return $this->hasMany(CmsContractFile::class, ['cms_contract_id' => 'id'])->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC]);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getSends()
    {
        return $this->hasMany(CmsContractSend::class, ['cms_contract_id' => 'id'])->orderBy(['sent_at' => SORT_DESC, 'id' => SORT_DESC]);
    }

    /**
     * The services under the contract (`cms_deal.cms_contract_id`, Д1-2);
     * for a list of an employee add `->forManager()`.
     *
     * @return queries\CmsDealQuery
     */
    public function getDeals()
    {
        return $this->hasMany(CmsDeal::class, ['cms_contract_id' => 'id']);
    }

    /**
     * The feed of the card: the changes of the contract itself and its marks
     * — «Отправлен», «Подписан…» (ContractFeed writes them to the feed of the
     * client with the contract as the sub-record).
     *
     * @return queries\CmsLogQuery
     */
    public function getLogs()
    {
        $table = CmsLog::tableName();
        $query = CmsLog::find()->andWhere(['or',
            ['and', [$table.'.model_code' => $this->skeeksModelCode], [$table.'.model_id' => (int)$this->id]],
            ['and', [$table.'.log_type' => ContractFeed::types()], [$table.'.sub_model_code' => $this->skeeksModelCode], [$table.'.sub_model_id' => (int)$this->id]],
        ])->orderBy([$table.'.created_at' => SORT_DESC, $table.'.id' => SORT_DESC]);
        $query->multiple = true;

        return $query;
    }

    // ----------------------------------------------------------------- sides

    /** The company or the person the contract is with. */
    public function getClient()
    {
        return $this->cms_company_id ? $this->company : ($this->cms_user_id ? $this->user : null);
    }

    /** The requisites of our side: the snapshot, otherwise the live contractor. */
    public function getOurRequisites(): array
    {
        return $this->contractorSnapshot(self::SNAPSHOT_OUR, $this->ourContractor);
    }

    /** The requisites of the other side: the snapshot, otherwise the live contractor. */
    public function getPartyRequisites(): array
    {
        return $this->contractorSnapshot(self::SNAPSHOT_PARTY, $this->contractor);
    }

    /**
     * Fixes the requisites of both sides once — at the first sending or
     * signature; later calls change nothing.
     *
     * @return bool the snapshot was written now (the caller saves the record)
     */
    public function ensureSnapshot(): bool
    {
        if ($this->snapshot_at) {
            return false;
        }
        $this->fillContractorSnapshot(self::SNAPSHOT_OUR, $this->ourContractor);
        $this->fillContractorSnapshot(self::SNAPSHOT_PARTY, $this->contractor);
        $this->snapshot_at = time();

        return true;
    }

    /** «Вернуть в работу»: the sides may be corrected again, the next mark fixes them anew. */
    public function dropSnapshot(): void
    {
        $this->clearContractorSnapshot(self::SNAPSHOT_OUR);
        $this->clearContractorSnapshot(self::SNAPSHOT_PARTY);
        $this->snapshot_at = null;
    }

    // ---------------------------------------------------------------- number

    /**
     * The defaults of the kind in a new contract: the term from the start
     * (today when it is empty), the prolongation and the reminders.
     */
    public function applyTypeDefaults(): void
    {
        $type = $this->contractType;
        if (!$type) {
            return;
        }
        $this->is_auto_prolong = (int)$type->is_auto_prolong;
        $this->prolong_months = $type->prolong_months;
        $this->notice_days = $type->notice_days;
        $this->remind_days = $type->remind_days;
        if ($type->term_months) {
            $start = $this->start_at ? (int)$this->start_at : self::today();
            $this->start_at = $start;
            $this->end_at = self::termEnd($start, (int)$type->term_months);
        } else {
            $this->end_at = null;
        }
    }

    /**
     * The next number of the kind as a hint of a form (step Д2-3): nothing is reserved. null — the numbering is off
     * or the contract has no kind. It tells only «the next number of the kind» to who is creating a contract of it.
     */
    public function nextNumber(): ?string
    {
        return \skeeks\cms\contract\ContractNumbering::instance()->peek($this);
    }

    /** The CRM numbers this contract itself when it is created (it is made from a template). */
    public function isNumberedByCrm(): bool
    {
        return \skeeks\cms\contract\ContractNumbering::instance()->isAuto($this);
    }

    /** The number of the latest contract of this kind (a hint under the field: the number is typed by hand). */
    public function lastNumberOfType(): ?string
    {
        if (!$this->cms_contract_type_id) {
            return null;
        }
        $table = self::tableName();
        $query = self::find()->main()->select($table.'.number')
            ->andWhere([$table.'.cms_contract_type_id' => (int)$this->cms_contract_type_id])
            ->andWhere(['not', [$table.'.number' => null]])
            ->andFilterWhere([$table.'.cms_site_id' => $this->cms_site_id ?: null])
            ->andFilterWhere([$table.'.our_contractor_id' => $this->our_contractor_id ?: null])
            ->orderBy([self::tableName().'.id' => SORT_DESC])->limit(1);
        // A hint only from the contracts the employee sees: a number of a hidden one is not shown.
        if ($worker = CrmAccess::actingWorker()) {
            $query->forManager($worker);
        }
        if (!$this->isNewRecord) {
            $query->andWhere(['!=', self::tableName().'.id', (int)$this->id]);
        }
        $number = $query->scalar();

        return $number === false || $number === null ? null : (string)$number;
    }

    /**
     * Another contract of the same kind and our contractor has this number: a
     * warning, never a refusal. Counted over all contracts on purpose (a
     * number must not repeat whoever sees the other one); the answer is only
     * yes or no, so the caller has nothing of the other record to show.
     */
    public function hasNumberDuplicate(): bool
    {
        if ($this->parent_id || trim((string)$this->number) === '' || !$this->cms_contract_type_id) {
            return false;
        }
        $query = self::find()->main()
            ->andWhere(['cms_contract_type_id' => (int)$this->cms_contract_type_id, 'number' => trim((string)$this->number)])
            ->andWhere(['our_contractor_id' => $this->our_contractor_id ?: null])
            ->andFilterWhere(['cms_site_id' => $this->cms_site_id ?: null]);
        if (!$this->isNewRecord) {
            $query->andWhere(['!=', 'id', (int)$this->id]);
        }

        return $query->exists();
    }

    /** Our contractor of a new contract: the one of the latest contract of the site, else the first of ours. */
    public static function defaultOurContractorId(): ?int
    {
        $siteId = \Yii::$app->has('skeeks') && \Yii::$app->skeeks->site ? (int)\Yii::$app->skeeks->site->id : null;
        $last = self::find()->select('our_contractor_id')->andWhere(['not', ['our_contractor_id' => null]])
            ->andFilterWhere(['cms_site_id' => $siteId])->orderBy(['id' => SORT_DESC])->limit(1)->scalar();
        if ($last) {
            return (int)$last;
        }
        $first = CmsContractor::find()->our()->select(CmsContractor::tableName().'.id')
            ->andFilterWhere([CmsContractor::tableName().'.cms_site_id' => $siteId])->orderBy([CmsContractor::tableName().'.id' => SORT_ASC])->limit(1)->scalar();

        return $first ? (int)$first : null;
    }

    // ----------------------------------------------------------------- files

    /**
     * @return array role => CmsContractFile[] (only roles with files), in the order of CmsContractFile::roles(), other roles after
     */
    public function getFilesByRole(): array
    {
        $grouped = [];
        foreach ($this->contractFiles as $file) {
            $grouped[$file->role][] = $file;
        }
        $result = [];
        foreach (array_keys(CmsContractFile::roles()) as $role) {
            if (isset($grouped[$role])) {
                $result[$role] = $grouped[$role];
                unset($grouped[$role]);
            }
        }

        return $result + $grouped;
    }

    /**
     * The files as a person sees them: by kind, not by role.
     *
     * @return array caption (CmsContractFile::kindName()) => CmsContractFile[]
     */
    public function getFilesByKind(): array
    {
        $result = [];
        foreach ($this->filesByRole as $role => $files) {
            $caption = CmsContractFile::kindName((string)$role);
            $result[$caption] = array_merge($result[$caption] ?? [], $files);
        }
        // «Договор» first, signed copies, «Другое» last, whatever the order of the roles.
        $order = array_flip(['Договор', 'Подписанный экземпляр', 'Подписанный экземпляр (только нами)', 'Другое']);
        uksort($result, static fn($a, $b) => ($order[$a] ?? 9) <=> ($order[$b] ?? 9));

        return $result;
    }

    /** The storage file is attached to this contract. */
    public function ownsStorageFile(int $storageFileId): bool
    {
        return $storageFileId > 0 && CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$this->id, 'storage_file_id' => $storageFileId])->exists();
    }

    /**
     * The file of a sending when the mark names none and brings no new one:
     * the only file of the contract. Several files are not guessed (null).
     */
    public function defaultSentFileId(): ?int
    {
        $files = $this->sendableFiles()->limit(3)->all();
        // Д2-4: a generated DOCX and the PDF made from it are one text of the contract — the PDF is what is sent.
        if (count($files) === 2) {
            foreach ([[0, 1], [1, 0]] as [$pdf, $docx]) {
                if ($files[$pdf]->isConvertedPdf && (int)$files[$pdf]->source_storage_file_id === (int)$files[$docx]->storage_file_id) {
                    return (int)$files[$pdf]->storage_file_id;
                }
            }
        }

        return count($files) === 1 ? (int)$files[0]->storage_file_id : null;
    }

    /**
     * What «Отметить отправку» needs to tell what was sent (owner's decisions
     * 10.12.2026 and 11.12.2026). By mail and on paper — a file: a new one of
     * the mark, a chosen file of the contract, or its only file. Through ЭДО
     * the document lies at the operator: the operator is enough (the number
     * or a link is optional), a file is optional. The one rule of the window
     * (ContractActionForm) and of the service.
     *
     * @param bool        $hasNewFiles   the mark attaches files itself
     * @param int|null    $storageFileId the chosen file of the contract
     * @param string|null $method        CmsContractSend::METHOD_*
     * @return string|null the refusal; null — the sending names what was sent
     */
    public function sentFileError(bool $hasNewFiles, ?int $storageFileId, ?string $method = null, $edoOperator = null, $edoExternalId = null): ?string
    {
        // Through ЭДО the operator is required on every path — with a file of the window, with the only file of
        // the contract and without files (В5): the operator is what the sending is known by.
        if ($method === CmsContractSend::METHOD_EDO) {
            if (!self::isEdoDocument($edoOperator, $edoExternalId)) {
                return self::SENT_EDO_ERROR;
            }

            // The contract itself must be in the CRM (Д1-15); which of its files went to the operator is not asked.
            return $this->contractFileError($hasNewFiles || $storageFileId);
        }
        if ($hasNewFiles || $storageFileId || $this->defaultSentFileId()) {
            return null;
        }

        return $this->sendableFiles()->exists() ? self::SENT_FILE_CHOOSE_ERROR : self::CONTRACT_FILE_ERROR;
    }

    /**
     * The files a sending may name — the one selection for the file taken by
     * itself, the list of the window and an id given by an API call (В6):
     * files of this contract, not «Другое» (a power of attorney, letters are
     * not the contract) and not a copy signed before the sides were changed
     * (`stale_at`: it was made with another side). The history keeps showing
     * every file with its mark.
     */
    public function sendableFiles(): \yii\db\ActiveQuery
    {
        return CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$this->id])->andWhere(['<>', 'role', CmsContractFile::ROLE_OTHER])
            ->andWhere(CmsContractFile::actualCondition())->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC]);
    }

    /** The storage file may be named as what was sent (sendableFiles()). */
    public function isSendableFile(int $storageFileId): bool
    {
        return $storageFileId > 0 && $this->sendableFiles()->andWhere(['storage_file_id' => $storageFileId])->exists();
    }

    /**
     * A document at an ЭДО operator is named by the operator: a code of the
     * list or the name of another one («Другой» without a name is none). Its
     * number or a link ($edoExternalId) is optional and decides nothing.
     */
    public static function isEdoDocument($edoOperator, $edoExternalId = null): bool
    {
        return \skeeks\cms\edo\EdoOperators::normalize($edoOperator) !== null;
    }

    /**
     * The ЭДО operator a window of this contract offers by default: the one
     * of our requisites, otherwise the operator of the latest sending through
     * ЭДО made with the same requisites of ours. A stored value of
     * EdoOperators (a code, or the name of another operator), or null.
     */
    public function defaultEdoOperator(): ?string
    {
        $our = $this->our_contractor_id ? $this->ourContractor : null;
        if ($our && $our->hasAttribute('edo_operator') && ($own = \skeeks\cms\edo\EdoOperators::normalize($our->edo_operator)) !== null) {
            return $own;
        }
        if (!$this->our_contractor_id) {
            return null;
        }
        $last = CmsContractSend::find()->alias('send')
            ->innerJoin(['contract' => self::tableName()], 'contract.id = send.cms_contract_id')
            ->andWhere(['send.method' => CmsContractSend::METHOD_EDO, 'contract.our_contractor_id' => (int)$this->our_contractor_id])
            ->andFilterWhere(['contract.cms_site_id' => $this->cms_site_id ? (int)$this->cms_site_id : null])
            ->andWhere(['not', ['send.edo_operator' => null]])->andWhere(['<>', 'send.edo_operator', ''])
            ->orderBy(['send.sent_at' => SORT_DESC, 'send.id' => SORT_DESC])->select('send.edo_operator')->limit(1)->scalar();

        return \skeeks\cms\edo\EdoOperators::normalize($last ?: null);
    }

    /** The contract was sent through ЭДО (with or without the number): the signed copy lies at the operator. */
    public function hasEdoSend(): bool
    {
        return CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$this->id, 'method' => CmsContractSend::METHOD_EDO])
            ->andWhere(CmsContractSend::actualCondition())->exists();
    }

    /** The latest sending through ЭДО that names the operator: where the document lies when there is no file. */
    public function edoDocument(): ?CmsContractSend
    {
        return CmsContractSend::find()
            ->andWhere(['cms_contract_id' => (int)$this->id, 'method' => CmsContractSend::METHOD_EDO])
            ->andWhere(CmsContractSend::actualCondition())
            ->andWhere(CmsContractSend::edoDocumentCondition())
            ->orderBy(['sent_at' => SORT_DESC, 'id' => SORT_DESC])->limit(1)->one();
    }

    /** @return int[] the storage file ids of a role */
    public function roleFileIds(string $role): array
    {
        return array_map('intval', CmsContractFile::find()->select('storage_file_id')
            ->andWhere(['cms_contract_id' => (int)$this->id, 'role' => $role])->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])->column());
    }

    /**
     * Attaches files to the contract with a role: tokens of the temporary
     * upload area (AttachmentsInputWidget) are moved into the storage.
     *
     * @param string[] $tokens
     * @return CmsContractFile[]
     */
    public function attachFiles(array $tokens, string $role): array
    {
        $files = [];
        $priority = (int)CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$this->id])->max('priority');
        foreach ($tokens as $token) {
            if (!is_string($token) || !TemporaryUploads::isToken($token)) {
                continue;
            }
            $stored = TemporaryUploads::store($token);
            $priority += 100;
            $file = new CmsContractFile(['cms_contract_id' => (int)$this->id, 'storage_file_id' => (int)$stored->id, 'role' => $role, 'priority' => $priority]);
            if (!$file->save()) {
                throw new \RuntimeException('Не удалось прикрепить файл к договору.');
            }
            $files[] = $file;
        }
        unset($this->contractFiles);

        return $files;
    }

    /**
     * The role of the files attached by the form — set by what is being
     * done, not chosen by the person (owner's decision 11.12.2026): «Другое»
     * with the mark «Это не текст договора»; a signed copy when a contract is
     * entered as active at once (that file is its confirmation); otherwise
     * the text of the contract. A role given by code ($newFilesRole) is kept.
     *
     * @param bool $insert the contract is being created
     */
    public function newFilesResolvedRole(bool $insert): string
    {
        if ($this->newFilesOther) {
            return CmsContractFile::ROLE_OTHER;
        }
        if ($this->newFilesRole !== CmsContractFile::ROLE_DRAFT && isset(CmsContractFile::roles()[$this->newFilesRole])) {
            return (string)$this->newFilesRole;
        }

        return $insert && $this->status === self::STATUS_ACTIVE ? CmsContractFile::ROLE_SIGNED_BOTH : CmsContractFile::ROLE_DRAFT;
    }

    /**
     * After a save of the form: files removed, new files attached with the
     * role of the action. The role of an attached file is never changed here.
     *
     * The save is a transaction and this row has just been written, so the
     * row is locked: the final check of the confirmation sees what every
     * change of the files left, and a refusal rolls the whole save back.
     *
     * @param \yii\base\Event|null $event EVENT_AFTER_INSERT or EVENT_AFTER_UPDATE
     */
    public function _saveFormFiles($event = null)
    {
        $removals = self::fileRemovals($this->fileRoles) ?: [];
        $newFiles = is_array($this->newFiles) ? $this->newFiles : [];
        $this->fileRoles = $this->newFiles = null;
        // The files the contract had before this save: a file attached by the same request is not among them,
        // so its id cannot be commanded by that request.
        $removed = $removals ? CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$this->id, 'storage_file_id' => array_keys($removals)])->all() : [];
        $confirmed = $removed && $this->status !== self::STATUS_DRAFT && $this->hasSignProof();
        $hadFile = $removed && $this->sendableFiles()->exists();
        // New files first: when the storage fails, nothing has been removed yet (a replaced scan stays).
        if ($newFiles) {
            $this->attachFiles($newFiles, $this->newFilesResolvedRole($event && $event->name === self::EVENT_AFTER_INSERT));
            $this->newFilesOther = null;
        }
        // Only the links are removed here — rows a rollback brings back. The files themselves leave the storage
        // after the commit of the outermost transaction (contract\ContractFileRemoval): a refusal below, or a
        // rollback of whatever called this save, leaves every file where it was.
        foreach ($removed as $file) {
            $file->delete();
        }
        if ($removed) {
            unset($this->contractFiles);
        }
        // After every change of the files and before any of them is deleted: a signed contract keeps its confirmation.
        if ($confirmed && !$this->hasSignProof()) {
            throw new \yii\base\UserException(self::SIGN_PROOF_KEEP_ERROR);
        }
        // …and a contract that was sent or signed keeps a file of the contract (Д1-15).
        if ($hadFile && $this->hasContractMarks() && !$this->sendableFiles()->exists()) {
            throw new \yii\base\UserException(self::CONTRACT_FILE_KEEP_ERROR);
        }
        foreach ($removed as $file) {
            \skeeks\cms\contract\ContractFileRemoval::schedule((int)$file->storage_file_id);
        }
    }

    // ---------------------------------------------------------------- delete

    /**
     * Why the contract cannot be deleted; null — it can. Only a draft without
     * child documents (and, from Д1-2, without services).
     */
    public function deleteError(): ?string
    {
        if ($this->status !== self::STATUS_DRAFT) {
            return 'Удалить можно только черновик.';
        }
        if ($this->getChildren()->exists()) {
            return 'У договора есть приложения или соглашения.';
        }
        if (CmsDeal::hasContractColumn() && $this->getDeals()->exists()) {
            return 'По договору оказываются услуги.';
        }

        return null;
    }

    /** @var int[] the storage files of a contract that is being deleted */
    private $_deletedFiles = [];

    public function _beforeDeleteContract($event)
    {
        if ($error = $this->deleteError()) {
            throw new \yii\base\UserException($error);
        }
        $this->_deletedFiles = array_map('intval', CmsContractFile::find()->select('storage_file_id')->andWhere(['cms_contract_id' => (int)$this->id])->column());
    }

    public function _afterDeleteContract()
    {
        // The links went with the contract; the files go when the removal is final (contract\ContractFileRemoval).
        foreach ($this->_deletedFiles as $storageFileId) {
            \skeeks\cms\contract\ContractFileRemoval::schedule($storageFileId);
        }
        $this->_deletedFiles = [];
    }
}
