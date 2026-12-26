<?php

namespace skeeks\cms\models;

use yii\db\ActiveRecord;

/**
 * One value of one text of the site, kept by revision\Revisions, which alone writes this table. A row never changes.
 *
 * Without the common base class on purpose: a history has no cache of its table and no journal of its own.
 *
 * @property int         $id the number of the revision
 * @property int         $created_at
 * @property int|null    $created_by
 * @property int|null    $impersonated_by
 * @property int|null    $cms_site_id
 * @property string      $object_type
 * @property int         $object_id
 * @property string      $field
 * @property string      $kind
 * @property string      $source
 * @property string      $client
 * @property int|null    $restored_id
 * @property int         $size
 * @property string      $hash
 * @property string|null $content packed, see getText()
 *
 * @property CmsUser|null $createdBy
 * @property CmsUser|null $impersonatedBy
 * @property string|null  $text
 */
class CmsSiteRevision extends ActiveRecord
{
    /** The value before the first change the history knows of. */
    const KIND_INITIAL = 'initial';
    /** A value put past the models (SQL, an import): found at the next change. Its author and time are not known. */
    const KIND_OUTSIDE = 'outside';
    const KIND_CHANGE = 'change';
    const KIND_RESTORE = 'restore';

    public static function tableName()
    {
        return '{{%cms_site_revision}}';
    }

    public static function kinds(): array
    {
        return [
            self::KIND_INITIAL => 'Текст до начала истории',
            self::KIND_OUTSIDE => 'Изменено в обход истории',
            self::KIND_CHANGE  => 'Изменение',
            self::KIND_RESTORE => 'Возврат',
        ];
    }

    public static function sources(): array
    {
        return [
            'admin'   => 'Админка',
            'site'    => 'Сайт',
            'api'     => 'API',
            'console' => 'Программа на сервере',
        ];
    }

    public function getCreatedBy()
    {
        return $this->hasOne(CmsUser::class, ['id' => 'created_by']);
    }

    public function getImpersonatedBy()
    {
        return $this->hasOne(CmsUser::class, ['id' => 'impersonated_by']);
    }

    /** The author of this value is known: a value found at a later change has none. */
    public function getIsAuthored(): bool
    {
        return in_array($this->kind, [self::KIND_CHANGE, self::KIND_RESTORE], true);
    }

    /** The text; null — the value was not set at all (a setting the theme had its own value of). */
    public function getText(): ?string
    {
        // A row of a list is read without its text (Revisions::query()): «not read» is not «not set».
        $packed = array_key_exists('content', $this->getOldAttributes()) ? $this->content : static::find()->select('content')->andWhere(['id' => $this->id])->scalar();
        if ($packed === false) {
            throw new \yii\base\Exception('Редакции #'.$this->id.' уже нет в истории.');
        }
        if ($packed === null) {
            return null;
        }
        $text = @gzuncompress((string)$packed);
        if ($text === false || strlen($text) !== (int)$this->size) {
            throw new \yii\base\Exception('Редакция #'.$this->id.' повреждена.');
        }

        return $text;
    }
}
