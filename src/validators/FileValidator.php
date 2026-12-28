<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link https://skeeks.com/
 * @copyright (c) 2010 SkeekS
 * @date 05.05.2017
 */

namespace skeeks\cms\validators;

use yii\helpers\FileHelper;
use yii\helpers\StringHelper;
use yii\web\UploadedFile;

/**
 * Class FileValidator
 *
 * @package skeeks\yii2\ajaxfileupload\validators
 */
class FileValidator extends \yii\validators\FileValidator
{
    /**
     * @param mixed $value
     *
     * @return array|null
     */
    protected function validateValue($value)
    {
        if (is_string($value) && file_exists($value)) {
            $uploadFile = new UploadedFile();
            $uploadFile->size = filesize($value);
            $uploadFile->type = FileHelper::getMimeType($value, null, false);
            $uploadFile->tempName = $value;
            $uploadFile->name = StringHelper::basename($value); // имя стоит в сообщениях проверки

            $value = $uploadFile;

            return parent::validateValue($value);
        } else {
            //TODO:: Создавать UploadedFile из CmsStorageFile
            return null;
        }
    }

    /**
     * Загрузка файлов реализована частями, поэтому не сильно важны параметры из настроек php
     * @return float|int|void
     */
    public function getSizeLimit()
    {
        if ($this->maxSize) {
            return $this->maxSize;
        }
        
        return 1024;
    }

    public function validateAttribute($model, $attribute)
    {
        if ($this->maxFiles != 1 || $this->minFiles > 1) {
            $files = $model->$attribute;
            if (!is_array($files)) {
                //$this->addError($model, $attribute, $this->uploadRequired);
                return;
            }

            $filesCount = count($files);

            if ($this->minFiles && $this->minFiles > $filesCount) {
                $this->addError($model, $attribute, $this->tooFew, ['limit' => $this->minFiles]);
            }


            if ($this->maxFiles && $filesCount > $this->maxFiles) {
                $this->addError($model, $attribute, $this->tooMany, ['limit' => $this->maxFiles]);
            } else {
                foreach ($files as $file) {
                    $result = $this->validateValue($file);
                    if (!empty($result)) {
                        $this->addError($model, $attribute, $result[0], $result[1]);
                    }
                }
            }
        } else {
            $result = $this->validateValue($model->$attribute);
            if (!empty($result)) {
                $this->addError($model, $attribute, $result[0], $result[1]);
            }
            //TODO: не работает в yii > 2.0.52
            //return parent::validateAttribute($model, $attribute);
        }
    }

    /**
     * @inheritdoc
     */
    public function clientValidateAttribute($model, $attribute, $view)
    {
        return '';
    }
}