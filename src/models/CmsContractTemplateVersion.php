<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\models;

use skeeks\cms\base\ActiveRecord;
use skeeks\cms\contract\template\ContractDataProviders;
use skeeks\cms\contract\template\ContractTags;
use skeeks\cms\contract\template\DocxTemplate;
use skeeks\cms\services\TemporaryUploads;
use yii\helpers\ArrayHelper;

/**
 * An edition of a template of a contract (step Д2-2): the DOCX file as it
 * was uploaded. An edition is never changed — a correction is a new edition;
 * only the mark «текущая» moves. Contracts issued by an edition keep it.
 *
 * @property int         $id
 * @property int|null    $created_by
 * @property int|null    $created_at
 * @property int         $cms_contract_template_id
 * @property int         $number          the number of the edition inside its template
 * @property int         $storage_file_id
 * @property string|null $comment         what changed
 * @property int         $is_current
 * @property string|null $tags            JSON: the marks found in the file at the upload
 *
 * @property CmsContractTemplate $template
 * @property CmsStorageFile|null $storageFile
 * @property string[]            $tagList
 */
class CmsContractTemplateVersion extends ActiveRecord
{
    const FILE_REQUIRED_ERROR = 'Прикрепите файл шаблона в формате Word (DOCX).';

    public static function tableName()
    {
        return '{{%cms_contract_template_version}}';
    }

    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [['cms_contract_template_id', 'number', 'storage_file_id'], 'required'],
            [['cms_contract_template_id', 'number', 'storage_file_id'], 'integer'],
            [['comment'], 'trim'],
            [['comment'], 'string', 'max' => 2000],
            [['comment'], 'default', 'value' => null],
            [['is_current'], 'boolean'],
        ]);
    }

    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
            'number' => 'Редакция',
            'comment' => 'Что изменилось',
            'is_current' => 'Текущая',
        ]);
    }

    public function beforeSave($insert)
    {
        if (!parent::beforeSave($insert)) {
            return false;
        }
        // An uploaded edition is not edited: only the mark of the current one moves.
        if (!$insert) {
            foreach (['cms_contract_template_id', 'number', 'storage_file_id', 'comment', 'tags'] as $attribute) {
                if ($this->isAttributeChanged($attribute, false)) {
                    throw new \yii\base\InvalidCallException('CmsContractTemplateVersion: an uploaded edition is not changed ('.$attribute.').');
                }
            }
        }

        return true;
    }

    /** @return string[] the marks found in the file when it was uploaded */
    public function getTagList(): array
    {
        $tags = $this->tags ? json_decode((string)$this->tags, true) : [];

        return is_array($tags) ? array_values(array_map('strval', $tags)) : [];
    }

    public function hasTag(string $name): bool
    {
        return in_array($name, $this->getTagList(), true);
    }

    /** One of the names is in the file. */
    public function hasAnyTag(array $names): bool
    {
        return (bool)array_intersect($names, $this->getTagList());
    }

    public function asText()
    {
        return 'Редакция '.(int)$this->number;
    }

    /** The name the file is downloaded with. */
    public function getDownloadName(): string
    {
        $template = $this->template;
        $name = trim(preg_replace('/[^\p{L}\p{N} _.,()«»-]+/u', ' ', (string)($template ? $template->name : 'Шаблон')));

        return ($name !== '' ? $name : 'Шаблон').' — редакция '.(int)$this->number.'.docx';
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getTemplate()
    {
        return $this->hasOne(CmsContractTemplate::class, ['id' => 'cms_contract_template_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getStorageFile()
    {
        return $this->hasOne(CmsStorageFile::class, ['id' => 'storage_file_id']);
    }

    /** The path of the DOCX on the disk; '' when the file is not readable. */
    public function getFilePath(): string
    {
        $stored = $this->storageFile;
        $path = $stored && $stored->cluster ? (string)$stored->rootSrc : '';

        return $path !== '' && is_readable($path) ? $path : '';
    }

    /**
     * What a file would be as an edition of the template: DocxTemplate::inspect()
     * with the marks the kind of the template fills (the common ones and those
     * of the provider of the kind).
     *
     * @param string $token a token of the temporary upload area
     */
    public static function inspectUpload(CmsContractTemplate $template, string $token): array
    {
        $path = TemporaryUploads::isToken($token) ? TemporaryUploads::path($token) : null;
        if (!$path) {
            return ['tags' => [], 'unknown' => [], 'broken' => [], 'outside' => [], 'error' => 'Файл устарел: загрузите его заново.'];
        }
        if (mb_strtolower(pathinfo(TemporaryUploads::name($token), PATHINFO_EXTENSION)) !== 'docx') {
            return ['tags' => [], 'unknown' => [], 'broken' => [], 'outside' => [], 'error' => DocxTemplate::NOT_DOCX_ERROR];
        }

        return DocxTemplate::inspect($path, ContractTags::names(ContractDataProviders::ofType($template->contractType), CmsContractTypeProperty::forTemplate($template)));
    }

    /**
     * Uploads a new edition: the file is checked (a readable DOCX without
     * torn marks), stored, numbered after the latest edition and, when asked
     * or when it is the first one, made the current one.
     *
     * @param string $token a token of the temporary upload area
     * @return array [CmsContractTemplateVersion|null, array $inspection] — null when the file is refused
     */
    public static function upload(CmsContractTemplate $template, string $token, ?string $comment = null, bool $makeCurrent = true): array
    {
        $inspection = self::inspectUpload($template, $token);
        if ($inspection['error'] || $inspection['broken']) {
            return [null, $inspection];
        }
        $db = static::getDb();
        $transaction = $db->beginTransaction();
        try {
            // The row of the template is locked: two uploads at once get different numbers.
            $db->createCommand('SELECT id FROM '.$db->quoteTableName(CmsContractTemplate::tableName()).' WHERE id = :id FOR UPDATE', [':id' => (int)$template->id])->queryScalar();
            $stored = TemporaryUploads::store($token);
            $version = new static([
                'cms_contract_template_id' => (int)$template->id,
                'number' => (int)static::find()->andWhere(['cms_contract_template_id' => (int)$template->id])->max('number') + 1,
                'storage_file_id' => (int)$stored->id,
                'comment' => $comment,
                'tags' => json_encode($inspection['tags'], JSON_UNESCAPED_UNICODE),
                'is_current' => 0,
            ]);
            if (!$version->save()) {
                throw new \yii\base\UserException(implode(' ', $version->getFirstErrors()) ?: 'Редакция не сохранена.');
            }
            if ($makeCurrent || !static::find()->andWhere(['cms_contract_template_id' => (int)$template->id, 'is_current' => 1])->exists()) {
                $version->makeCurrent();
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return [$version, $inspection];
    }

    /** This edition becomes the current one of its template: new contracts are generated from it. */
    public function makeCurrent(): void
    {
        $db = static::getDb();
        $transaction = $db->beginTransaction();
        try {
            static::updateAll(['is_current' => 0], ['and', ['cms_contract_template_id' => (int)$this->cms_contract_template_id], ['<>', 'id', (int)$this->id]]);
            static::updateAll(['is_current' => 1], ['id' => (int)$this->id]);
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        $this->is_current = 1;
        $this->setOldAttribute('is_current', 1);
    }

    // ------------------------------------------------- the file in the storage

    /**
     * The storage file is a file of an edition and the employee does not
     * manage templates: the generic download and the common list of the
     * storage do not give it. An employee who creates contracts downloads an
     * edition through the section of the contracts (the action `template-file`).
     *
     * @param User|null $user null — the user of the request
     */
    public static function storageFileDenied(int $storageFileId, $user = null): bool
    {
        if ($storageFileId <= 0 || !CmsContractTemplate::ready()) {
            return false;
        }

        return static::find()->andWhere(['storage_file_id' => $storageFileId])->exists() && !CmsContractTemplate::canManage($user);
    }

    /**
     * A where condition for the common list of the storage: the files of the
     * editions are listed only for who manages templates.
     *
     * @return array|string
     */
    public static function storageListCondition(string $idColumn, $user = null)
    {
        if (!CmsContractTemplate::ready() || CmsContractTemplate::canManage($user)) {
            return '1=1';
        }

        return ['not in', $idColumn, static::find()->select('storage_file_id')];
    }

    /**
     * The file of an edition is not removed through the storage: an edition
     * is the history of what contracts were issued by.
     *
     * @param \yii\base\ModelEvent $event StorageFile::EVENT_BEFORE_STORAGE_DELETE
     */
    public static function onStorageFileDelete($event): void
    {
        $file = $event->sender;
        if ($file && $file->id && CmsContractTemplate::ready() && static::find()->andWhere(['storage_file_id' => (int)$file->id])->exists()) {
            throw new \yii\base\UserException('Это файл редакции шаблона договора: он удаляется только вместе с шаблоном.');
        }
    }

    /** The file of a removed edition leaves the storage when the removal is final. */
    public static function removeStorageFile(int $storageFileId): void
    {
        \skeeks\cms\contract\ContractFileRemoval::schedule($storageFileId);
    }
}
