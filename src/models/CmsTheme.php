<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 20.05.2015
 */

namespace skeeks\cms\models;

use skeeks\cms\base\ActiveRecord;
use skeeks\cms\base\Theme;
use skeeks\cms\models\behaviors\HasStorageFile;
use skeeks\cms\models\behaviors\Serialize;
use skeeks\modules\cms\user\models\User;
use Yii;
use yii\base\Exception;
use yii\helpers\ArrayHelper;

/**
 * This is the model class for table "cms_site_theme".
 *
 * @property int            $id
 * @property int|null       $created_by
 * @property int|null       $updated_by
 * @property int|null       $created_at
 * @property int|null       $updated_at
 * @property int            $cms_site_id
 * @property string         $code Уникальный код темы
 *
 * @property string|null    $config Настройки темы
 *
 * @property string|null    $name Название темы
 * @property string|null    $description Описание темы
 *
 * @property int|null       $cms_image_id Фото
 * @property int            $priority
 * @property int|null       $is_active Активирована?
 *
 * ***
 *
 * @property string         $themeName
 * @property string         $themeDescription
 * @property string         $themeImageSrc
 *
 * @property Theme          $objectTheme
 * @property CmsStorageFile $cmsImage
 * @property CmsSite        $cmsSite
 */
class CmsTheme extends ActiveRecord
{
    use \skeeks\cms\revision\HasRevisionsTrait;

    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return '{{%cms_theme}}';
    }

    public function init()
    {
        $this->on(static::EVENT_BEFORE_UPDATE, [$this, '_beforeUpdate']);
        return parent::init();
    }

    public function _beforeUpdate()
    {
        //Перед обновлением активности шаблона, нужно деактивировать другие у этого сайта.
        if ($this->is_active == 1 && $this->isAttributeChanged("is_active")) {
            static::updateAll(['is_active' => null], ['cms_site_id' => $this->cms_site_id]);
        }
    }

    public function behaviors()
    {
        return ArrayHelper::merge(parent::behaviors(), [

            HasStorageFile::className() => [
                'class'  => HasStorageFile::className(),
                'fields' => ['cms_image_id'],
            ],

            Serialize::class => [
                'class'  => Serialize::class,
                'fields' => ['config'],
            ],
        ]);
    }

    /**
     * @inheritdoc
     */
    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), [
            'id' => Yii::t('skeeks/cms', 'ID'),
        ]);
    }


    /**
     * @inheritdoc
     */
    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [['created_by', 'updated_by', 'created_at', 'updated_at', 'cms_site_id', 'cms_image_id', 'priority', 'is_active'], 'integer'],
            [['code'], 'required'],
            [['config'], 'safe'],
            [['code', 'name', 'description'], 'string', 'max' => 255],
            [['cms_site_id', 'code'], 'unique', 'targetAttribute' => ['cms_site_id', 'code']],
            //[['cms_site_id', 'is_active'], 'unique', 'targetAttribute' => ['cms_site_id', 'is_active']],
            [['cms_image_id'], 'exist', 'skipOnError' => true, 'targetClass' => CmsStorageFile::className(), 'targetAttribute' => ['cms_image_id' => 'id']],
            [['cms_site_id'], 'exist', 'skipOnError' => true, 'targetClass' => CmsSite::className(), 'targetAttribute' => ['cms_site_id' => 'id']],
            [['created_by'], 'exist', 'skipOnError' => true, 'targetClass' => CmsUser::className(), 'targetAttribute' => ['created_by' => 'id']],
            [['updated_by'], 'exist', 'skipOnError' => true, 'targetClass' => CmsUser::className(), 'targetAttribute' => ['updated_by' => 'id']],
            [['is_active'], 'default', 'value' => null],

            //TODO: добавить для null [['is_main', 'cms_site_id'], 'unique', 'targetAttribute' => ['is_main', 'cms_site_id']],
            [
                'cms_site_id',
                'default',
                'value' => function () {
                    if (\Yii::$app->skeeks->site) {
                        return \Yii::$app->skeeks->site->id;
                    }
                },
            ],
        ]);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsSite()
    {
        $class = \Yii::$app->skeeks->siteClass;
        return $this->hasOne($class, ['id' => 'cms_site_id']);
    }

    /**
     * @return string
     */
    public function getCmsImage()
    {
        return $this->hasOne(CmsStorageFile::class, ['id' => 'cms_image_id']);
    }

    protected $_themeObject = null;

    /**
     * @return false|\skeeks\cms\base\Theme
     * @throws \yii\base\InvalidConfigException
     */
    public function getObjectTheme()
    {
        if ($this->_themeObject === null) {
            $themes = \Yii::$app->view->availableThemes;
            $themeData = \yii\helpers\ArrayHelper::getValue($themes, $this->code);
            $theme = false;
            if ($themeData) {
                /**
                 * @var $theme \skeeks\cms\base\Theme
                 */
                $theme = \Yii::createObject($themeData);
                $this->loadConfigToTheme($theme);
            }

            $this->_themeObject = $theme;
        }

        return $this->_themeObject;
    }

    /**
     * @return string|null
     */
    public function getThemeName()
    {
        return $this->name ? $this->name : $this->objectTheme->descriptor->name;
    }

    /**
     * @return string|null
     */
    public function getThemeDescription()
    {
        return $this->description ? $this->description : $this->objectTheme->descriptor->description;
    }
    /**
     * @return string|null
     */
    public function getThemeImageSrc()
    {
        return $this->cmsImage ? $this->cmsImage->src : $this->objectTheme->descriptor->image;
    }


    /**
     * Тема описана в конфигурации приложения (view->themes) и разрешена для сайта этой записи (site_ids).
     * @return bool
     */
    public function isAvailableForSite()
    {
        $view = \Yii::$app->has('view') ? \Yii::$app->view : null;
        if (!$view || !$view->hasProperty('themes')) {
            return false;
        }
        $themeData = ArrayHelper::getValue((array)$view->themes, $this->code);
        if (!$themeData) {
            return false;
        }
        $siteIds = array_map('intval', (array)ArrayHelper::getValue($themeData, 'site_ids'));
        return !$siteIds || in_array((int)$this->cms_site_id, $siteIds, true);
    }

    /**
     * Активная тема сайта.
     * @param int $cmsSiteId
     * @return static|null
     */
    public static function findActiveForSite($cmsSiteId)
    {
        return static::find()
            ->andWhere(['cms_site_id' => (int)$cmsSiteId, 'is_active' => 1])
            ->orderBy(['id' => SORT_ASC])
            ->one();
    }

    /**
     * Делает тему единственной активной темой её сайта (то же, что «Включить» в разделе «Дизайн сайта»).
     *
     * Настройки (config) хранятся у каждой темы отдельно и при смене темы сами не переносятся.
     * $copyConfig переносит сохранённые настройки прежней активной темы в эту:
     * false — не переносить; true — все ключи, которые принимает форма настроек этой темы; array — только эти ключи.
     * Переносимые значения проверяются формой настроек этой темы; при ошибке ничего не сохраняется.
     *
     * @param bool|string[] $copyConfig
     * @param bool          $dryRun только посчитать результат, ничего не сохраняя
     * @return array previous (CmsTheme|null), changed (bool), copied (ключи), skipped (ключ => причина: not_set|not_supported)
     * @throws Exception
     */
    public function activate($copyConfig = false, $dryRun = false)
    {
        if ($this->isNewRecord) {
            throw new Exception('Тема ещё не сохранена.');
        }
        if (!$this->isAvailableForSite()) {
            throw new Exception("Тема «{$this->code}» недоступна для сайта #{$this->cms_site_id}.");
        }

        $previous = static::findActiveForSite($this->cms_site_id);
        $otherActive = (int)static::find()
            ->andWhere(['cms_site_id' => $this->cms_site_id, 'is_active' => 1])
            ->andWhere(['!=', 'id', $this->id])
            ->count();
        $alreadyActive = (int)$this->is_active === 1 && $otherActive === 0;

        $copied = [];
        $skipped = [];
        $values = [];
        $source = $previous && (int)$previous->id !== (int)$this->id ? $previous : null;
        if ($copyConfig && $source) {
            $sourceConfig = (array)$source->config;
            $keys = is_array($copyConfig) ? array_values(array_unique(array_map('strval', $copyConfig))) : array_keys($sourceConfig);

            $object = $this->objectTheme;
            $model = $object ? $object->configFormModel : null;
            if (!$model) {
                throw new Exception("Тема «{$this->code}» не принимает настройки.");
            }
            $allowed = $model->safeAttributes();
            foreach ($keys as $key) {
                if (!array_key_exists($key, $sourceConfig)) {
                    $skipped[$key] = 'not_set';
                } elseif (!in_array($key, $allowed, true)) {
                    $skipped[$key] = 'not_supported';
                } else {
                    $values[$key] = $sourceConfig[$key];
                }
            }
            if ($values) {
                $model->setAttributes($values);
                if (!$model->validate(array_keys($values))) {
                    $errors = [];
                    foreach ($model->getFirstErrors() as $attribute => $error) {
                        $errors[] = $attribute.': '.$error;
                    }
                    throw new Exception('Настройки прежней темы не подходят этой теме: '.implode('; ', $errors));
                }
                $values = $model->getAttributes(array_keys($values));
                $copied = array_keys($values);
            }
        }

        $result = [
            'previous' => $previous,
            'changed'  => !$alreadyActive || (bool)$copied,
            'copied'   => $copied,
            'skipped'  => $skipped,
        ];
        if ($dryRun || !$result['changed']) {
            return $result;
        }

        $transaction = static::getDb()->beginTransaction();
        try {
            static::updateAll(['is_active' => null], ['and', ['cms_site_id' => $this->cms_site_id], ['!=', 'id', $this->id]]);
            if ($values) {
                $this->config = array_merge((array)$this->config, $values);
            }
            $this->is_active = 1;
            // save() сбрасывает кеш таблицы (HasTableCache), по нему View выбирает тему сайта.
            if (!$this->save()) {
                throw new Exception('Не удалось включить тему: '.print_r($this->errors, true));
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }

        return $result;
    }

    /**
     * @param Theme $theme
     * @return $this
     */
    public function loadConfigToTheme(Theme $theme)
    {
        if ($this->config) {
            foreach ($this->config as $key => $value) {
                if ($theme->canSetProperty($key)) {
                    $theme->{$key} = $value;
                }
            }
        }
        return $this;
    }
}