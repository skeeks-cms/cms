<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\models;

use skeeks\cms\base\ActiveRecord;
use yii\helpers\ArrayHelper;

/**
 * A file of a contract with its role: a draft, what was sent, a copy signed
 * by us or by both sides, a scan. The role is a string — later stages and
 * packages add their own (roles() lists the ones a person chooses).
 *
 * @property int            $id
 * @property int            $cms_contract_id
 * @property int            $storage_file_id
 * @property string         $role
 * @property int            $priority
 * @property int|null       $stale_at
 * @property int|null       $template_version_id
 *
 * @property CmsContract    $contract
 * @property CmsStorageFile $storageFile
 */
class CmsContractFile extends ActiveRecord
{
    const ROLE_DRAFT = 'draft';
    const ROLE_SENT = 'sent';
    const ROLE_SIGNED_OUR = 'signed_our';
    const ROLE_SIGNED_BOTH = 'signed_both';
    const ROLE_SCAN = 'scan';
    const ROLE_OTHER = 'other';

    /** Roles that confirm the signatures of both sides (CmsContract::hasSignProof()). */
    const SIGN_PROOF_ROLES = [self::ROLE_SIGNED_BOTH, self::ROLE_SCAN];

    public static function tableName()
    {
        return '{{%cms_contract_file}}';
    }

    /** @return array role => label, in the order of the card and the form */
    public static function roles(): array
    {
        return [
            self::ROLE_DRAFT => 'Проект',
            self::ROLE_SENT => 'Отправленный',
            self::ROLE_SIGNED_OUR => 'Подписан нами',
            self::ROLE_SIGNED_BOTH => 'Подписан обеими сторонами',
            self::ROLE_SCAN => 'Скан',
            self::ROLE_OTHER => 'Другое',
        ];
    }

    /** Every signed copy: what a change of the sides leaves without force (CmsContract::sidesChanged()). */
    const SIGNED_ROLES = [self::ROLE_SIGNED_OUR, self::ROLE_SIGNED_BOTH, self::ROLE_SCAN];

    /**
     * A where condition: the files that still tell about the contract as it
     * is — not the copies signed before its sides were changed (`stale_at`).
     *
     * @param string|null $table the table or alias of the files
     */
    public static function actualCondition(?string $table = null): array
    {
        return CmsContract::hasColumn('stale_at', static::tableName()) ? [($table ? $table.'.' : '').'stale_at' => null] : [];
    }

    /** The copy was signed before the sides of the contract were changed: it is kept and confirms nothing. */
    public function getIsStale(): bool
    {
        return $this->hasAttribute('stale_at') && (bool)$this->stale_at;
    }

    public static function roleName(?string $role): string
    {
        return (string)(self::roles()[$role] ?? $role);
    }

    /** What a person sees instead of a role: the text of the contract, a signed copy, anything else. */
    const KIND_CONTRACT = 'contract';
    const KIND_SIGNED = 'signed';
    const KIND_OTHER = 'other';

    /**
     * The kind of a file for a person (owner's decision 11.12.2026): a role
     * is set by the action that attached the file and is never chosen from a
     * list. The project and what was sent are the same text of the contract;
     * every signed copy and a scan are a signed copy; the rest is «Другое».
     */
    public static function kindOf(?string $role): string
    {
        if (in_array($role, [self::ROLE_DRAFT, self::ROLE_SENT], true)) {
            return self::KIND_CONTRACT;
        }

        return in_array($role, [self::ROLE_SIGNED_OUR, self::ROLE_SIGNED_BOTH, self::ROLE_SCAN], true) ? self::KIND_SIGNED : self::KIND_OTHER;
    }

    /** The caption of a file in the card and the form: «Договор», «Подписанный экземпляр», «Другое». */
    public static function kindName(?string $role): string
    {
        if ($role === self::ROLE_SIGNED_OUR) {
            return 'Подписанный экземпляр (только нами)';
        }

        return [self::KIND_CONTRACT => 'Договор', self::KIND_SIGNED => 'Подписанный экземпляр', self::KIND_OTHER => 'Другое'][self::kindOf($role)];
    }

    public function init()
    {
        parent::init();
        // Д2-4: a PDF made from a file of the contract goes with that file — a DOCX is never left with the PDF of
        // another text, and a PDF never outlives the document it shows.
        $this->on(self::EVENT_AFTER_DELETE, function () {
            \skeeks\cms\contract\template\ContractPdf::removeMadeFrom($this);
        });
    }

    /** The file is a PDF made by the CRM from another file of the contract (the generated DOCX). */
    public function getIsConvertedPdf(): bool
    {
        return $this->hasAttribute('source_storage_file_id') && (int)$this->source_storage_file_id > 0;
    }

    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [['cms_contract_id', 'storage_file_id'], 'required'],
            [['cms_contract_id', 'storage_file_id', 'priority'], 'integer'],
            [['role'], 'default', 'value' => self::ROLE_OTHER],
            [['role'], 'string', 'max' => 32],
            [['storage_file_id'], 'unique', 'targetAttribute' => ['storage_file_id', 'cms_contract_id']],
        ]);
    }

    /**
     * The storage file belongs to contracts and the employee sees none of
     * them: the generic download of the storage refuses it. A file that is
     * not a contract's is not this rule's business (false).
     *
     * @param User|null $user null — the current user
     */
    public static function storageFileDenied(int $storageFileId, $user = null): bool
    {
        if ($storageFileId <= 0 || !CmsContract::ready()) {
            return false;
        }
        // The file of an edition of a contract template: only who manages templates (the callers of this rule —
        // the generic download of the storage and the API — get both rules by one question).
        if (CmsContractTemplateVersion::storageFileDenied($storageFileId, $user)) {
            return true;
        }
        $contractIds = static::find()->select('cms_contract_id')->andWhere(['storage_file_id' => $storageFileId])->column();
        if (!$contractIds) {
            return false;
        }

        return !CmsContract::find()->forManager($user)->andWhere([CmsContract::tableName().'.id' => $contractIds])->exists();
    }

    /**
     * A where condition for a list of storage files (the common section
     * «Файлы»): a file attached to contracts is listed only for an employee
     * who sees one of them — the list gives the address and the preview of a
     * file, so it follows the same rule as the download (storageFileDenied()).
     * Files that are not a contract's are not this rule's business.
     *
     * @param string    $idColumn the column of the storage file id in the list query
     * @param User|null $user     null — the current user
     * @return array|string
     */
    public static function storageListCondition(string $idColumn, $user = null)
    {
        if (!CmsContract::ready()) {
            return '1=1';
        }
        $seen = CmsContract::find()->forManager($user)->select(CmsContract::tableName().'.id');

        return ['and',
            ['or',
                ['not in', $idColumn, static::find()->select('storage_file_id')],
                ['in', $idColumn, static::find()->select('storage_file_id')->andWhere(['cms_contract_id' => $seen])],
            ],
            // …and the files of the editions of contract templates only for who manages templates.
            CmsContractTemplateVersion::storageListCondition($idColumn, $user),
        ];
    }

    /**
     * A file of a contract is removed only in the form of the contract (its
     * rule keeps the last confirmation of the signatures): the storage
     * section, a bulk action or other code do not remove it. The model
     * removes the link first, so its own removals pass.
     *
     * @param \yii\base\ModelEvent $event StorageFile::EVENT_BEFORE_STORAGE_DELETE
     */
    public static function onStorageFileDelete($event): void
    {
        $file = $event->sender;
        if ($file && $file->id && CmsContract::ready() && static::find()->andWhere(['storage_file_id' => (int)$file->id])->exists()) {
            throw new \yii\base\UserException('Файл прикреплён к договору: удалить его можно только в форме договора.');
        }
    }

    /** The file was generated from a template (the mark `template_version_id`), not uploaded by a person. */
    public function getIsGenerated(): bool
    {
        return $this->hasAttribute('template_version_id') && (int)$this->template_version_id > 0;
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getTemplateVersion()
    {
        return $this->hasOne(CmsContractTemplateVersion::class, ['id' => 'template_version_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getContract()
    {
        return $this->hasOne(CmsContract::class, ['id' => 'cms_contract_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getStorageFile()
    {
        return $this->hasOne(CmsStorageFile::class, ['id' => 'storage_file_id']);
    }
}
