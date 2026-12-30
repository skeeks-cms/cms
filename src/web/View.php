<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 27.03.2015
 */

namespace skeeks\cms\web;

use skeeks\cms\base\Theme;
use skeeks\cms\models\CmsSite;
use skeeks\cms\models\CmsSiteTheme;
use skeeks\cms\models\CmsTheme;
use yii\caching\TagDependency;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\web\Application;

/**
 * @property array $availableThemes
 *
 * @author Semenov Alexander <semenov@skeeks.com>
 */
class View extends \yii\web\View
{
    /**
     * @var string
     */
    public $defaultThemeId = '';

    /**
     * Принудительно включить эту тему
     * Нужно например для разработки, можно включить окружение и в нем прописать использование нужного шаблона
     * Тогда для всех пользователей будет использован 1 шаблон, а для разработчика свой шаблон
     * @var string
     */
    public $forceThemeId = '';

    /**
     * @var array Доступные темы
     */
    public $themes = [
        /*'one' =>
        [
            'class' => 'skeeks\cms\view\ThemeComponent',
            'sites' => [
                1, 20
            ],
        ]*/
    ];


    /**
     * @var null
     */
    protected $_availableThemes = null;
    /**
     * @return array
     */
    public function getAvailableThemes(CmsSite $site = null)
    {
        if ($this->_availableThemes === null) {
            if ($site === null) {
                $site = \Yii::$app->skeeks->site;
            } 
            

            $result = [];
            foreach ($this->themes as $id => $themeData)
            {
                //Если тема доступна не для всех сайтов
                $siteIds = (array) ArrayHelper::getValue($themeData, 'site_ids');
                if ($siteIds) {
                    //Если для текущего сайта шаблон недоступен, то пропускаем его
                    if (!in_array($site->id, $siteIds)) {
                        continue;
                    }
                }

                $result[$id] = $themeData;
            }

            $this->_availableThemes = $result;
        }


        return $this->_availableThemes;
    }

    /**
     * @param $themes
     * @return $this
     */
    public function setAvailableThemes($themes = [])
    {
        $this->_availableThemes = $themes;
        return $this;
    }

    /**
     * @return void
     */
    public function init()
    {
        if (!$this->availableThemes) {
            return parent::init();
        }

        if ($this->forceThemeId) {
            $cmsTheme = CmsTheme::getDb()->cache(function ($db) {
                return CmsTheme::find()->cmsSite()->andWhere(['code' => $this->forceThemeId])->one();
            },
                null,
                new TagDependency([
                    'tags' => [
                        (new CmsTheme())->getTableCacheTagCmsSite(),
                        \Yii::$app->skeeks->site->cacheTag
                    ],
                ])
            );
        } else {
            //Поиск настроек сохраненных в базу данных
            $cmsTheme = CmsTheme::getDb()->cache(function ($db) {
                return CmsTheme::find()->cmsSite()->active()->one();
            },
                null,
                new TagDependency([
                    'tags' => [
                        (new CmsTheme())->getTableCacheTagCmsSite(),
                        \Yii::$app->skeeks->site->cacheTag
                    ],
                ])
            );
        }



        $themeData = [];
        if ($cmsTheme) {
            //Бурется настройки из конфига
            /**
             * @var CmsTheme $cmsTheme
             */
            $themeData = (array)ArrayHelper::getValue($this->availableThemes, $cmsTheme->code);
            //$themeData = ArrayHelper::merge($themeData, (array) $cmsTheme->config);

            //print_r($themeData);die;
        } else {

            if ($this->forceThemeId) {
                $themeData = (array)ArrayHelper::getValue($this->availableThemes, $this->forceThemeId);
            } else if ($this->defaultThemeId) {
                $themeData = (array)ArrayHelper::getValue($this->availableThemes, $this->defaultThemeId);
            }
        }

        if ($themeData) {
            $this->theme = $themeData;
        }

        //Тут создание объекта тему
        parent::init();

        //Из настроек сайта выбралась тема
        $defaultSelectTheme = $this->theme;

        //Перед рендером темы, нужно проверить та ли тема сейчас установлена?
        //Она могла переопределиться в процессе
        \Yii::$app->on(Application::EVENT_BEFORE_ACTION, function ($event) use ($cmsTheme, $defaultSelectTheme) {
            if (\Yii::$app->controller && \Yii::$app->controller->module && in_array(\Yii::$app->controller->module->id, ['debug', 'gii'])) {
                return false;
            }
            if ($this->theme instanceof $defaultSelectTheme) {
                //Если тема та, то нужно установить настройки в тему из базы данных
                if ($cmsTheme) {
                    $cmsTheme->loadConfigToTheme($this->theme);
                    $this->theme->trigger(static::EVENT_BEFORE_RENDER, $event);
                }
            }
        });
    }

    /**
     * The last place before the head of a page: titles and descriptions of brands, collections, saved filters and of controllers of
     * projects come here past Skeeks::metaText(), and a visitor must not see the tag of a live block written into them.
     */
    public function beginPage()
    {
        if (stripos((string)$this->title, '<sx-block') !== false) {
            $this->title = \skeeks\cms\Skeeks::withoutBlocks($this->title);
        }
        foreach ($this->metaTags as $key => $tag) {
            if (is_string($tag) && stripos($tag, '&lt;sx-block') !== false) {
                $this->metaTags[$key] = preg_replace_callback('~(?<=\scontent=")[^"]*~', static function (array $match) {
                    return Html::encode(\skeeks\cms\Skeeks::withoutBlocks(Html::decode($match[0]), true));
                }, $tag);
            }
        }

        parent::beginPage();
    }

    /**
     * Before the head is rendered: the link preview card for a page without its own og:image.
     * @param bool $ajaxMode
     */
    public function endPage($ajaxMode = false)
    {
        if (!$ajaxMode && \Yii::$app->has('ogImage')) {
            \Yii::$app->get('ogImage')->apply($this);
        }

        parent::endPage($ajaxMode);
    }

    /**
     * @return string
     */
    /*public function getCurrentThemeId()
    {
        $cmsTheme = CmsTheme::find()->cmsSite()->active()->one();
        if ($cmsTheme) {
            return (string) $cmsTheme->code;
        }

        return $this->defaultThemeId;
    }*/
}