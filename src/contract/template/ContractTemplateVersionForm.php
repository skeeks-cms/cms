<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract\template;

use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractTemplateVersion;
use skeeks\cms\services\TemporaryUploads;
use yii\base\Model;

/**
 * The window «Загрузить редакцию» of a contract template: the DOCX file,
 * «что изменилось» and whether the edition becomes the current one. The file
 * is checked before it is stored (CmsContractTemplateVersion::inspectUpload()):
 * a file that is not a DOCX and a torn mark are errors of the field.
 */
class ContractTemplateVersionForm extends Model
{
    /** @var CmsContractTemplate */
    public $template;

    /** @var string[]|string tokens of the temporary upload area (AttachmentsInputWidget) */
    public $files;

    public $comment;

    public $is_current = 1;

    /** @var CmsContractTemplateVersion|null the edition made by apply() */
    public $version;

    /** @var array|null the result of the check of the file */
    public $inspection;

    public function formName()
    {
        return 'ContractTemplateVersionForm';
    }

    /** `template` is never loaded from a request. */
    public function rules()
    {
        return [
            // The field posts an empty value too: a list before anything reads it.
            [['files'], 'filter', 'filter' => static fn($value) => array_values(array_filter((array)$value, static fn($one) => is_string($one) && TemporaryUploads::isToken($one)))],
            [['comment'], 'trim'],
            [['comment'], 'string', 'max' => 2000],
            [['is_current'], 'boolean'],
            [['files'], 'validateFile', 'skipOnEmpty' => false],
        ];
    }

    public function attributeLabels()
    {
        return [
            'files' => 'Файл шаблона (DOCX)',
            'comment' => 'Что изменилось',
            'is_current' => 'Сделать текущей редакцией',
        ];
    }

    public function attributeHints()
    {
        return [
            'comment' => 'Для истории редакций: что поправили в тексте.',
            'is_current' => 'По текущей редакции формируются файлы новых договоров. Договоры, выпущенные по прежним редакциям, не меняются.',
        ];
    }

    public function validateFile($attribute)
    {
        if (!CmsContractTemplate::canManage()) {
            $this->addError($attribute, 'Редакции шаблонов загружает сотрудник с правом «Шаблоны договоров».');

            return;
        }
        $files = (array)$this->files;
        if (count($files) !== 1) {
            $this->addError($attribute, $files ? 'Прикрепите один файл: редакция — это один документ.' : CmsContractTemplateVersion::FILE_REQUIRED_ERROR);

            return;
        }
        $this->inspection = CmsContractTemplateVersion::inspectUpload($this->template, (string)$files[0]);
        if ($this->inspection['error']) {
            $this->addError($attribute, $this->inspection['error']);
        }
        foreach ($this->inspection['broken'] as $broken) {
            $this->addError($attribute, $broken['text']);
        }
    }

    /** Stores the edition; false with the errors of the form. */
    public function apply(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        [$this->version, $this->inspection] = CmsContractTemplateVersion::upload($this->template, (string)((array)$this->files)[0], $this->comment, (bool)$this->is_current);
        if (!$this->version) {
            $this->addError('files', $this->inspection['error'] ?: 'Файл не принят.');

            return false;
        }

        return true;
    }

    /** What the person is told after the upload: the marks found, the warnings. */
    public function resultMessage(): string
    {
        $inspection = $this->inspection ?: ['tags' => [], 'unknown' => [], 'outside' => []];
        $parts = ['Редакция '.($this->version ? (int)$this->version->number : '').' загружена. Меток найдено: '.count($inspection['tags']).'.'];
        if ($inspection['unknown']) {
            $parts[] = 'Неизвестные метки (останутся в тексте как есть): '.implode(', ', array_map(static fn($tag) => '${'.$tag.'}', $inspection['unknown'])).'.';
        }
        if ($inspection['outside']) {
            $parts[] = 'Метки в сносках и примечаниях не заполняются: '.implode(', ', array_map(static fn($tag) => '${'.$tag.'}', $inspection['outside'])).'.';
        }

        return implode(' ', $parts);
    }
}
