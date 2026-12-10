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

    public static function roleName(?string $role): string
    {
        return (string)(self::roles()[$role] ?? $role);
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
        $contractIds = static::find()->select('cms_contract_id')->andWhere(['storage_file_id' => $storageFileId])->column();
        if (!$contractIds) {
            return false;
        }

        return !CmsContract::find()->forManager($user)->andWhere([CmsContract::tableName().'.id' => $contractIds])->exists();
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
