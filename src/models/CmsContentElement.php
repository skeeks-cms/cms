<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 19.05.2015
 */

namespace skeeks\cms\models;

use skeeks\cms\behaviors\CmsLogBehavior;
use skeeks\cms\components\Cms;
use skeeks\cms\components\urlRules\UrlRuleContentElement;
use skeeks\cms\models\behaviors\HasMultiLangAndSiteFields;
use skeeks\cms\models\behaviors\HasRelatedProperties;
use skeeks\cms\models\behaviors\HasStatus;
use skeeks\cms\models\behaviors\HasStorageFile;
use skeeks\cms\models\behaviors\HasStorageFileMulti;
use skeeks\cms\models\behaviors\HasTrees;
use skeeks\cms\models\behaviors\TimestampPublishedBehavior;
use skeeks\cms\models\behaviors\traits\HasLogTrait;
use skeeks\cms\models\behaviors\traits\HasRelatedPropertiesTrait;
use skeeks\cms\models\behaviors\traits\HasTreesTrait;
use skeeks\cms\models\behaviors\traits\HasUrlTrait;
use skeeks\cms\query\CmsContentElementActiveQuery;
use skeeks\cms\relatedProperties\models\RelatedElementModel;
use skeeks\yii2\yaslug\YaSlugBehavior;
use Yii;
use yii\base\Exception;
use yii\caching\TagDependency;
use yii\helpers\ArrayHelper;
use yii\helpers\Url;
use yii\web\Application;

/**
 * This is the model class for table "{{%cms_content_element}}".
 *
 * @property integer                     $id
 * @property integer                     $created_by
 * @property integer                     $updated_by
 * @property integer                     $created_at
 * @property integer                     $updated_at
 * @property integer                     $published_at
 * @property integer                     $published_to
 * @property integer                     $priority
 * @property string                      $active
 * @property string                      $name
 * @property string                      $code
 * @property string                      $description_short
 * @property string                      $description_full
 * @property integer                     $content_id
 * @property integer                     $image_id
 * @property integer                     $image_full_id
 * @property integer                     $tree_id
 * @property integer                     $show_counter
 * @property integer                     $show_counter_start
 * @property string                      $meta_title
 * @property string                      $meta_description
 * @property string                      $meta_keywords
 * @property string                      $seo_h1
 * @property integer|null                $cms_site_id
 * @property integer|null                $cms_content_model_id
 *
 * @property string|null                 $external_id
 * @property integer|null                $main_cce_id
 * @property integer|null                $main_cce_at
 * @property integer|null                $main_cce_by
 * 
 * @property integer|null                $sx_id
 * @property integer                     $is_sx_info_update
 *
 * @property integer|null                $shop_is_brand
 * @property integer|null                $shop_is_collection
 * @property integer|null                $shop_is_ccountry
 *
 * @property bool                        $is_active
 * @property bool                        $is_adult
 *
 * @property integer                     $parent_content_element_id version > 2.4.8
 *
 *
 * @property string                      $permissionName
 *
 * @property string                      $description_short_type
 * @property string                      $description_full_type
 *
 * @property string                      $absoluteUrl
 * @property string                      $url
 *
 * @property CmsContent                  $cmsContent
 * @property Tree                        $cmsTree
 * @property CmsSite                     $cmsSite
 * @property CmsContentElementProperty[] $relatedElementProperties
 * @property CmsContentProperty[]        $relatedProperties
 * @property CmsContentElementTree[]     $cmsContentElementTrees
 * @property CmsContentElementProperty[] $cmsContentElementProperties
 * @property CmsContentElementProperty[] $cmsContentElementPropertyValues
 * @property CmsContentProperty[]        $cmsContentProperties
 * @property CmsFaq[]      $cmsFaqs
 *
 * @property CmsStorageFile              $image
 * @property CmsStorageFile              $fullImage
 *
 * @property CmsContentElementFile[]     $cmsContentElementFiles
 * @property CmsContentElementImage[]    $cmsContentElementImages
 *
 * @property CmsStorageFile[]            $files
 * @property CmsStorageFile[]            $images
 *
 * @property bool                        $isAllowIndex
 * @version > 2.4.8
 * @property CmsContentElement           $parentContentElement
 * @property CmsContentElement[]         $childrenContentElements
 *
 * @property CmsContentElement2cmsUser[] $cmsContentElement2cmsUsers
 * @property CmsUser[]                   $usersToFavorites
 * @property string                      $seoName
 *
 * @property CmsContentElement           $mainCmsContentElement
 * @property CmsContentModel           $cmsContentModel
 *
 */
class CmsContentElement extends RelatedElementModel
{
    use HasRelatedPropertiesTrait;
    use HasTreesTrait;
    use HasUrlTrait;
    use HasLogTrait;
    use \skeeks\cms\revision\HasRevisionsTrait;

    protected $_image_ids = null;
    protected $_file_ids = null;
    /**
     * @inheritdoc
     */
    public static function tableName()
    {
        return '{{%cms_content_element}}';
    }

    public function init()
    {
        parent::init();

        if (\Yii::$app->skeeks->site) {
            $this->cms_site_id = \Yii::$app->skeeks->site->id;
        }


        $this->on(self::EVENT_BEFORE_DELETE, [$this, '_beforeDeleteE']);
        $this->on(self::EVENT_AFTER_DELETE, [$this, '_afterDeleteE']);

        $this->on(self::EVENT_BEFORE_INSERT, [$this, "_beforeSaveEvent"]);
        $this->on(self::EVENT_BEFORE_UPDATE, [$this, "_beforeSaveEvent"]);
    }

    /**
     * Перед сохранением модели, всегда следим за типом товара
     * @param $event
     */
    public function _beforeSaveEvent($event)
    {
        if ($this->isAttributeChanged('main_cce_id')) {
            if ($this->main_cce_id) {
                $this->main_cce_at = time();

                if (isset(\Yii::$app->user) && !\Yii::$app->user->isGuest) {
                    $this->main_cce_by = \Yii::$app->user->id;
                } else {
                    $this->main_cce_by = null;
                }

            } else {
                $this->main_cce_id = null;
                $this->main_cce_by = null;
            }
        }
    }

    public function _beforeDeleteE($e)
    {
        //Если есть дочерние элементы
        if ($this->childrenContentElements) {
            //Удалить все дочерние элементы
            if ($this->cmsContent->parent_content_on_delete == CmsContent::CASCADE) {
                foreach ($this->childrenContentElements as $childrenElement) {
                    $childrenElement->delete();
                }
            }

            if ($this->cmsContent->parent_content_on_delete == CmsContent::RESTRICT) {
                throw new Exception("Для начала необходимо удалить вложенные элементы");
            }

            if ($this->cmsContent->parent_content_on_delete == CmsContent::SET_NULL) {
                foreach ($this->childrenContentElements as $childrenElement) {
                    $childrenElement->parent_content_element_id = null;
                    $childrenElement->save();
                }
            }

        }
    }
    public function _afterDeleteE($e)
    {
        if ($permission = \Yii::$app->authManager->getPermission($this->permissionName)) {
            \Yii::$app->authManager->remove($permission);
        }
    }
    /**
     * @return array
     */
    public function behaviors()
    {
        return array_merge(parent::behaviors(), [
            TimestampPublishedBehavior::className() => [
                'class' => TimestampPublishedBehavior::className(),
                'preserveNonEmptyValues' => true,
            ],

            HasStorageFile::className()      => [
                'class'  => HasStorageFile::className(),
                'fields' => ['image_id', 'image_full_id'],
            ],

            // Element and product HTML is trusted (like site sections): only images pasted into the editor are stored on save.
            \skeeks\cms\behaviors\RichTextBehavior::class => [
                'class'      => \skeeks\cms\behaviors\RichTextBehavior::class,
                'attributes' => ['description_short' => false, 'description_full' => false],
            ],

            HasStorageFileMulti::className() => [
                'class'     => HasStorageFileMulti::className(),
                'relations' => [
                    [
                        'relation' => 'images',
                        'property' => 'imageIds',
                    ],
                    [
                        'relation' => 'files',
                        'property' => 'fileIds',
                    ],
                ],
            ],

            HasRelatedProperties::className() => [
                'class'                           => HasRelatedProperties::className(),
                'relatedElementPropertyClassName' => CmsContentElementProperty::className(),
                'relatedPropertyClassName'        => CmsContentProperty::className(),
            ],

            HasTrees::className() => [
                'class' => HasTrees::className(),
            ],

            YaSlugBehavior::class => [
                'class'         => YaSlugBehavior::class,
                'attribute'     => 'seoName',
                'slugAttribute' => 'code',
                'ensureUnique'  => false,
                'maxLength'     => \Yii::$app->cms->element_max_code_length,
            ],

            CmsLogBehavior::class     => [
                'class' => CmsLogBehavior::class,
                'no_log_fields' => [
                    'description_short_type',
                    'description_full_type',
                    'show_counter',
                ],
                'relation_map' => [
                    'content_id' => 'cmsContent',
                    'tree_id' => 'cmsTree',
                ],
            ],
        ]);
    }
    /**
     * @inheritdoc
     */
    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), [
            'published_at'           => Yii::t('skeeks/cms', 'Published At'),
            'published_to'           => Yii::t('skeeks/cms', 'Published To'),
            'priority'               => Yii::t('skeeks/cms', 'Priority'),
            'active'                 => Yii::t('skeeks/cms', 'Показывается на сайте?'),
            'name'                   => Yii::t('skeeks/cms', 'Name'),
            'code'                   => Yii::t('skeeks/cms', 'Code'),
            'description_short'      => Yii::t('skeeks/cms', 'Description Short'),
            'description_full'       => Yii::t('skeeks/cms', 'Description Full'),
            'content_id'             => Yii::t('skeeks/cms', 'Content'),
            'tree_id'                => Yii::t('skeeks/cms', 'The main section'),
            'show_counter'           => Yii::t('skeeks/cms', 'Количество просмотров'),
            'show_counter_start'     => Yii::t('skeeks/cms', 'Show Counter Start'),
            'meta_title'             => Yii::t('skeeks/cms', 'Meta Title'),
            'meta_keywords'          => Yii::t('skeeks/cms', 'Meta Keywords'),
            'meta_description'       => Yii::t('skeeks/cms', 'Meta Description'),
            'description_short_type' => Yii::t('skeeks/cms', 'Description Short Type'),
            'description_full_type'  => Yii::t('skeeks/cms', 'Description Full Type'),
            'image_id'               => Yii::t('skeeks/cms', 'Main Image'),
            'image_full_id'          => Yii::t('skeeks/cms', 'Main Image'),

            'imageIds'                  => Yii::t('skeeks/cms', 'Images'),
            'fileIds'                   => Yii::t('skeeks/cms', 'Files'),
            'images'                    => Yii::t('skeeks/cms', 'Images'),
            'files'                     => Yii::t('skeeks/cms', 'Files'),
            'treeIds'                   => Yii::t('skeeks/cms', 'Additional sections'),
            'parent_content_element_id' => Yii::t('skeeks/cms', 'Parent element'),
            'show_counter'              => Yii::t('skeeks/cms', 'Количество просмотров'),
            'seo_h1'                    => Yii::t('skeeks/cms', 'SEO заголовок h1'),
            'external_id'               => Yii::t('skeeks/cms', 'Уникальный код'),
            'main_cce_id'               => Yii::t('skeeks/cms', 'Инфо карточка'),
            'sx_id'               => Yii::t('skeeks/cms', 'SkeekS ID'),
            'is_sx_info_update'   => Yii::t('skeeks/cms', 'Получать информацию из сервиса SkeekS Товары?'),

            'is_adult' => Yii::t('skeeks/cms', 'Контент для взрослых?'),
        ]);
    }
    /**
     * @inheritdoc
     */
    public function attributeHints()
    {
        return array_merge(parent::attributeHints(), [
            'treeIds'     => Yii::t('skeeks/cms', 'You can specify some additional sections that will show your records.'),
            'seo_h1'      => 'Заголовок будет показан на детальной странице, в случае если его использование задано в шаблоне.',
            'external_id' => Yii::t('skeeks/cms', 'Обычно заполняется если этот элемент выгружается из какой-либо внешней системы'),
            'is_adult'    => Yii::t('skeeks/cms', 'Если эта страница содержит контент для взрослых, то есть имеет возрастные ограничения 18+ нужно поставить эту галочку!'),
            'active'      => Yii::t('skeeks/cms', 'Если эта галочка не стоит, то контент не показывается и не индексируется поисковыми системами'),
            'priority'      => Yii::t('skeeks/cms', 'В некоторых блоках сортировка товаров производится согласно значению в этмо поле'),
            'show_counter'      => Yii::t('skeeks/cms', 'Количество просмотров, от этого зависит популярность товара. По умолчанию чем популярнее товар, тем он выше в списке, в разделе.'),
        ]);
    }
    /**
     * Ограничения стандартных полей загрузки элемента контента (image_id, image_full_id, imageIds, fileIds).
     *
     * Действует и для наследников (товары ShopCmsContentElement).
     * Общие значения задаются в настройках компонента cms (\Yii::$app->cms, «Загрузка фото и файлов»).
     * Точка расширения: настройки контента (CmsContent) передаются сюда вторым аргументом
     * getUploadLimits() и при пустом значении откатываются на общие.
     *
     * @return array ['image_max_size' => байты, 'images_max_count' => int, 'file_max_size' => байты, 'files_max_count' => int]
     */
    public function fileUploadLimits()
    {
        if (\Yii::$app && \Yii::$app->has('cms')) {
            return \Yii::$app->cms->getUploadLimits(Cms::UPLOAD_SCOPE_ELEMENT);
        }

        return Cms::defaultUploadLimits(Cms::UPLOAD_SCOPE_ELEMENT);
    }

    /**
     * @inheritdoc
     */
    public function rules()
    {
        $uploadLimits = $this->fileUploadLimits();

        return array_merge(parent::rules(), [
            [
                [
                    'created_by',
                    'updated_by',
                    'created_at',
                    'updated_at',
                    'published_at',
                    'published_to',
                    'priority',
                    'content_id',
                    'tree_id',
                    'show_counter',
                    'cms_site_id',
                    'show_counter_start',
                    'main_cce_id',
                    'main_cce_at',
                    'main_cce_by',
                    'is_adult',
                    'is_sx_info_update',
                    'sx_id',
                    'cms_content_model_id',
                ],
                'integer',
            ],
            [['name'], 'required'],
            [['name'], 'trim'],
            [['description_short', 'description_full'], 'string'],
            [['active'], 'string', 'max' => 1],
            [['name', 'code'], 'string', 'max' => 255],
            [['seo_h1'], 'string', 'max' => 255],

            [['external_id'], 'trim'],
            [['external_id'], 'string', 'max' => 255],
            [['external_id'], 'default', 'value' => null],
            [['cms_content_model_id'], 'default', 'value' => null],
            /*[
                ['content_id', 'code'],
                'unique',
                'targetAttribute' => ['content_id', 'code'],
                'message'         => \Yii::t('skeeks/cms', 'For the content of this code is already in use.'),
            ],
            [
                ['tree_id', 'code'],
                'unique',
                'targetAttribute' => ['tree_id', 'code'],
                'message'         => \Yii::t('skeeks/cms', 'For this section of the code is already in use.'),
            ],*/
            [['treeIds'], 'safe'],
            ['priority', 'default', 'value' => 500],
            ['active', 'default', 'value' => Cms::BOOL_Y],
            [['meta_title', 'meta_description', 'meta_keywords'], 'string'],
            [['meta_title', 'meta_description', 'meta_keywords', 'seo_h1'], 'default', 'value' => ''],
            [['meta_title'], 'string', 'max' => 500],

            ['description_short_type', 'string'],
            ['description_full_type', 'string'],
            ['description_short_type', 'default', 'value' => "text"],
            ['description_full_type', 'default', 'value' => "text"],
            ['main_cce_id', 'default', 'value' => null],
            ['sx_id', 'default', 'value' => null],
            ['is_sx_info_update', 'default', 'value' => 1],

            [
                ['main_cce_at'],
                'default',
                'value' => function () {
                    if ($this->main_cce_id) {
                        return time();
                    }

                    return null;
                },
            ],

            [
                ['main_cce_by'],
                'default',
                'value' => function () {
                    if ($this->main_cce_id) {
                        if (isset(\Yii::$app->user) && !\Yii::$app->user->isGuest) {
                            return \Yii::$app->user->id;
                        }
                    }

                    return null;
                },
            ],
            [
                'tree_id',
                'default',
                'value' => function () {
                    if ($this->cmsContent->defaultTree) {
                        return $this->cmsContent->defaultTree->id;
                    }
                },
            ],
            [
                'cms_site_id',
                'default',
                'value' => function () {
                    if (\Yii::$app->skeeks->site) {
                        return \Yii::$app->skeeks->site->id;
                    }
                },
            ],

            [['image_id', 'image_full_id'], 'safe'],
            [
                ['image_id', 'image_full_id'],
                \skeeks\cms\validators\FileValidator::class,
                'skipOnEmpty' => true,
                'extensions'  => ['jpg', 'jpeg', 'gif', 'png', 'webp'],
                'maxFiles'    => 1,
                'maxSize'     => $uploadLimits['image_max_size'],
                'minSize'     => 256,
            ],
            [['imageIds', 'fileIds'], 'safe'],

            [
                ['imageIds'],
                \skeeks\cms\validators\FileValidator::class,
                'skipOnEmpty' => false,
                'extensions'  => ['jpg', 'jpeg', 'gif', 'png', 'webp'],
                'maxFiles'    => $uploadLimits['images_max_count'],
                'maxSize'     => $uploadLimits['image_max_size'],
                'minSize'     => 256,
            ],
            [
                ['fileIds'],
                \skeeks\cms\validators\FileValidator::class,
                'skipOnEmpty' => false,
                //'extensions'    => [''],
                'maxFiles'    => $uploadLimits['files_max_count'],
                'maxSize'     => $uploadLimits['file_max_size'],
                'minSize'     => 256,
            ],


            ['parent_content_element_id', 'integer'],
            ['parent_content_element_id', 'validateParentContentElement'],
            [
                'parent_content_element_id',
                'required',
                'when'       => function (CmsContentElement $model) {

                    if ($model->cmsContent && $model->cmsContent->parentContent) {
                        return (bool)($model->cmsContent->is_parent_content_required);
                    }

                    return false;
                },
                'whenClient' => "function (attribute, value) {
                return $('#cmscontent-is_parent_content_required').val() == '1';
            }",
            ],

            [
                ['cms_site_id', 'external_id', 'content_id'],
                'unique',
                'targetAttribute' => ['cms_site_id', 'external_id', 'content_id'],
                'when'            => function (CmsContentElement $model) {
                    return (bool)$model->external_id;
                },
            ],

            [
                ['tree_id', 'cms_site_id'],
                function ($attribute) {
                    if ($this->cmsTree && $this->cmsSite) {
                        if ($this->cmsSite->id != $this->cmsTree->cms_site_id) {
                            $this->addError($attribute, "Раздел к которому привязывается элемент должен относится к тому же сайту");
                        }
                    }
                },
            ],
            [
                ['tree_id'],
                function ($attribute) {
                    if ($this->cmsTree && $this->cmsContent->cms_tree_type_id) {
                        if ($this->cmsTree->tree_type_id != $this->cmsContent->cms_tree_type_id) {
                            $typeName = $this->cmsContent->cmsTreeType->asText;
                            $this->addError($attribute, "Нельзя привязать к этому разделу. Разрешено привязывать к разделам у которых тип '{$typeName}'");
                            return false;
                        }
                    }
                },
            ],
            [
                "tree_id",
                "required",
                'when' => function (self $model) {

                    if ($model->cmsContent && $model->cmsContent->is_tree_required) {
                        return true;
                    }

                    return false;
                },
            ],

        ]);
    }

    /**
     * @return CmsContentModel
     */
    public function getCmsContentModel()
    {
        return $this->hasOne(CmsContentModel::class, ['id' => 'cms_content_model_id'])->from(['cmsContentModel' => CmsContentModel::tableName()]);

    }

    /**
     * Валидация родительского элемента
     *
     * @param $attribute
     * @return bool
     */
    public function validateParentContentElement($attribute)
    {
        if (!$this->cmsContent) {
            return false;
        }

        if (!$this->cmsContent->parentContent) {
            return false;
        }

        if ($this->$attribute) {
            $contentElement = static::findOne($this->$attribute);
            if ($contentElement->cmsContent->id != $this->cmsContent->parentContent->id) {
                $this->addError($attribute,
                    \Yii::t('skeeks/cms', 'The parent must be a content element: «{contentName}».',
                        ['contentName' => $this->cmsContent->parentContent->name]));
            }
        }
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsContent()
    {
        return $this->hasOne(CmsContent::className(), ['id' => 'content_id']);
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsTree()
    {
        return $this->hasOne(CmsTree::className(), ['id' => 'tree_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsSite()
    {
        $class = \Yii::$app->skeeks->siteClass;
        return $this->hasOne($class, ['id' => 'cms_site_id']);
    }

    static public $_contents = [];
    static public $_relatedProperties = [];

    /**
     * Все возможные свойства связанные с моделью
     * @return CmsContentProperty[]
     */
    public function getRelatedProperties()
    {
        $siteId = $this->cms_site_id ? $this->cms_site_id : 0;
        $contentId = $this->content_id ? $this->content_id : 0;
        $treeId = $this->tree_id ? $this->tree_id : 0;

        $cacheKey = "{$siteId}-{$contentId}-{$treeId}";

        /*if (\Yii::$app->request->post()) {
            print_r($cacheKey);
        }*/
        /*echo $cacheKey;
        echo "<br>";*/

        if (isset(self::$_relatedProperties[$cacheKey])) {
            /*print_r(self::$_relatedProperties[$cacheKey]);die;*/
            return self::$_relatedProperties[$cacheKey];
        }

        /**
         * @var CmsContent $cmsContent
         */
        //return $this->treeType->getCmsTreeTypeProperties();
        if (isset(self::$_contents[$this->content_id])) {
            $cmsContent = self::$_contents[$this->content_id];
        } else {
            self::$_contents[$this->content_id] = $this->cmsContent;
            $cmsContent = self::$_contents[$this->content_id];
        }

        $q = $cmsContent->getCmsContentProperties()
            ->groupBy(\skeeks\cms\models\CmsContentProperty::tableName().".id");

        if ($treeId) {
            $q->joinWith('cmsContentProperty2trees as map2trees');
            $q->andWhere([
                'or',
                ['map2trees.cms_tree_id' => $treeId],
                ['map2trees.cms_tree_id' => null],
            ]);
        } else {
            $q->joinWith('cmsContentProperty2trees as map2trees');
            $q->andWhere(
                ['map2trees.cms_tree_id' => null]
            );
        }

        if ($this->cms_site_id) {
            $q->andWhere([
                'or',
                [CmsContentProperty::tableName().'.cms_site_id' => null],
                [CmsContentProperty::tableName().'.cms_site_id' => $this->cms_site_id],
            ]);
        }

        $q->orderBy(['priority' => SORT_ASC]);
        /*if (\Yii::$app->request->post()) {
            print_r($q->createCommand()->rawSql);
        }*/

        /*if (YII_ENV_DEV) {
            print_r($this->toArray());die;
            var_dump($treeId);die;
            print_r($q->createCommand()->rawSql);die;
        }*/
        $result = $q->all();


        self::$_relatedProperties[$cacheKey] = $result;

        /*print_r(self::$_relatedProperties[$cacheKey]);
        echo count(self::$_relatedProperties[$cacheKey]);
        echo "------<br>";*/

        //Память может переполниться...
        if (count(self::$_relatedProperties[$cacheKey]) > 20) {
            self::$_relatedProperties = [];
        }

        return $result;


        return $q;
        //return $this->cmsContent->getCmsContentProperties();

        //return $this->cmsContent->getCmsContentProperties();

        /*$query = $this->cmsContent->getCmsContentProperties();
        $query->joinWith('cmsContentProperty2trees as map2trees')
            ->andWhere(['map2trees.cms_tree_id' => $this->treeIds])
        ;

        $query->groupBy(CmsContentProperty::tableName() . ".id");
        return $query;

        $query = CmsContentProperty::find()
            ->from(CmsContentProperty::tableName() . ' AS property')
            ->joinWith('cmsContentProperty2contents as map2contents')
            ->joinWith('cmsContentProperty2trees as map2trees')
            ->andWhere(['map2contents.cms_content_id' => $this->content_id])
            ->all()
        ;*/
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsContentElementTrees()
    {
        return $this->hasMany(CmsContentElementTree::className(), ['element_id' => 'id']);
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsContentElementProperties()
    {
        return $this->hasMany(CmsContentElementProperty::className(), ['element_id' => 'id']);
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsContentProperties()
    {
        return $this->hasMany(CmsContentProperty::className(), ['id' => 'property_id'])
            ->via('cmsContentElementProperties');
    }

    /**
     * Значения свойств
     *
     * @return \yii\db\ActiveQuery
     */
    public function getCmsContentElementPropertyValues()
    {
        return $this->hasMany(CmsContentElementProperty::className(), ['value_element_id' => 'id'])->from(['values' => CmsContentElementProperty::tableName()]);
    }

    /**
     * @return string
     */
    public function getAbsoluteUrl($scheme = false, $params = [])
    {
        return $this->getUrl(true, $params);
    }
    /**
     * @return string
     */
    public function getUrl($scheme = false, $params = [])
    {
        //Это можно использовать только в коротких сценариях, иначе произойдет переполнение памяти
        if (\Yii::$app instanceof Application) {
            UrlRuleContentElement::$models[$this->id] = $this;
        }

        $isSavedFilter = false;
        if ($savedFilterCmsTree = static::getContentMainTreeForSavedFilter($this->content_id)) {

            $savedFilter = CmsSavedFilter::find()->cmsSite()
                ->andWhere([
                    'cms_tree_id' => $savedFilterCmsTree->id,
                ])
                ->andWhere([
                    'value_content_element_id' => $this->id,
                ])
                ->one();

            if ($savedFilter) {
                $isSavedFilter = true;
                if ($params) {
                    $params = ArrayHelper::merge([
                        '/cms/saved-filter/view',
                        'model' => $savedFilter,
                    ], $params);
                } else {
                    $params = [
                        '/cms/saved-filter/view',
                        'model' => $savedFilter,
                    ];
                }
            }
        }

        if ($isSavedFilter === false) {
            if ($params) {
                $params = ArrayHelper::merge(['/cms/content-element/view', 'id' => $this->id], $params);
            } else {
                $params = ['/cms/content-element/view', 'id' => $this->id];
            }
        }

        return Url::to($params, $scheme);
    }

    static protected $_contentSavedFilter = [];

    /**
     * Главный раздел для посадочной страницы
     * @param $content_id
     * @return null|CmsTree
     */
    static public function getContentMainTreeForSavedFilter($content_id)
    {
        $mainCmsTree = ArrayHelper::getValue(static::$_contentSavedFilter, $content_id, false);
        if ($mainCmsTree === false) {
            static::$_contentSavedFilter[$content_id] = null;

            $dependencyContent = new TagDependency([
                'tags' => [
                    (new CmsContent())->getTableCacheTag(),
                ],
            ]);


            $cmsContent = CmsContent::getDb()->cache(function ($db) use ($content_id) {
                return CmsContent::findOne($content_id);
            }, null, $dependencyContent);

            if ($cmsContent) {
                if ($cmsContent->saved_filter_tree_type_id) {
                    $mainCmsTree = CmsTree::find()
                        ->cmsSite()
                        ->andWhere(['tree_type_id' => $cmsContent->saved_filter_tree_type_id])
                        ->orderBy(['level' => SORT_ASC, 'priority' => SORT_ASC])
                        ->limit(1)
                        ->one();

                    static::$_contentSavedFilter[$content_id] = $mainCmsTree;
                }
            }
        }

        return static::$_contentSavedFilter[$content_id];
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getImage()
    {
        return $this->hasOne(StorageFile::className(), ['id' => 'image_id']);
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getFullImage()
    {
        return $this->hasOne(StorageFile::className(), ['id' => 'image_full_id']);
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsContentElementFiles()
    {
        return $this->hasMany(CmsContentElementFile::className(), ['content_element_id' => 'id']);
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsContentElementImages()
    {
        return $this->hasMany(CmsContentElementImage::className(), ['content_element_id' => 'id']);
    }
    /**
     * @return array
     */
    public function getImageIds()
    {
        if ($this->_image_ids !== null) {
            return $this->_image_ids;
        }

        if ($this->images) {
            return ArrayHelper::map($this->images, 'id', 'id');
        }

        return [];
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function setImageIds($ids)
    {
        $this->_image_ids = $ids;
        return $this;
    }
    /**
     * @return array
     */
    public function getFileIds()
    {
        if ($this->_file_ids !== null) {
            return $this->_file_ids;
        }

        if ($this->files) {
            return ArrayHelper::map($this->files, 'id', 'id');
        }

        return [];
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function setFileIds($ids)
    {
        $this->_file_ids = $ids;
        return $this;
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getImages()
    {
        return $this->hasMany(StorageFile::className(), ['id' => 'storage_file_id'])
            ->via('cmsContentElementImages')
            ->orderBy(['priority' => SORT_ASC]);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getFiles()
    {
        return $this->hasMany(StorageFile::className(), ['id' => 'storage_file_id'])
            ->via('cmsContentElementFiles')
            ->orderBy(['priority' => SORT_ASC]);
    }

    /**
     * @return string
     */
    public function getPermissionName()
    {
        return 'cms/cms-content-element__'.$this->id;
    }


    /**
     * version > 2.4.8
     * @return \yii\db\ActiveQuery
     */
    public function getParentContentElement()
    {
        return $this->hasOne(static::className(), ['id' => 'parent_content_element_id']);
    }

    /**
     * version > 2.4.8
     * @return \yii\db\ActiveQuery
     */
    public function getChildrenContentElements()
    {
        return $this->hasMany(static::className(), ['parent_content_element_id' => 'id'])->from(['childElements' => static::tableName()]);
    }


    /**
     * version > 2.6.1
     * @return \yii\db\ActiveQuery
     */
    public function getCmsContentElement2cmsUsers()
    {
        return $this->hasMany(CmsContentElement2cmsUser::className(), ['cms_content_element_id' => 'id']);
    }

    /**
     * version > 2.6.1
     * @return \yii\db\ActiveQuery
     */
    public function getUsersToFavorites()
    {
        return $this->hasMany(CmsUser::className(), ['id' => 'cms_user_id'])
            ->via('cmsContentElement2cmsUsers');
    }


    /**
     * @return CmsContentElement|static
     */
    public function copy($add_copy_name = true)
    {
        $newImage = null;
        $newImage2 = null;

        try {
            $transaction = \Yii::$app->db->beginTransaction();

            $data = $this->toArray();

            ArrayHelper::remove($data, 'id');
            ArrayHelper::remove($data, 'created_at');
            ArrayHelper::remove($data, 'created_by');
            ArrayHelper::remove($data, 'updated_at');
            ArrayHelper::remove($data, 'updated_by');
            ArrayHelper::remove($data, 'image_id');
            ArrayHelper::remove($data, 'image_full_id');
            ArrayHelper::remove($data, 'code');

            $newModel = new static($data);

            if ($add_copy_name) {
                $newModel->name = $newModel->name." (копия)";
            }


            $newModel->external_id = null;
            $newModel->main_cce_at = null;
            $newModel->main_cce_by = null;
            $newModel->main_cce_id = null;

            //$newModel->active = "N";
            if ($newModel->save()) {

                /**
                 * @var CmsContentElement $newModel
                 */
                if ($this->image) {
                    $newImage = $this->image->copy();
                    $newModel->link('image', $newImage);
                }

                if ($this->fullImage) {
                    $newImage2 = $this->fullImage->copy();
                    $newModel->link('fullImage', $newImage2);
                }


                if ($this->images) {
                    foreach ($this->images as $img) {
                        $newImg = $img->copy();
                        $newModel->link('images', $newImg);
                    }

                }
            }

            if ($rp = $this->relatedPropertiesModel) {
                $this->relatedPropertiesModel->initAllProperties();
                $newRp = $newModel->relatedPropertiesModel;
                $newRp->initAllProperties();
                $newRp->setAttributes($rp->toArray());
                //$rp->relatedElementModel = $newModel;
                $newRp->save();
            }

            $transaction->commit();

            return $newModel;

        } catch (\Exception $e) {

            if ($newImage) {
                $newImage->delete();
            }
            if ($newImage2) {
                $newImage2->delete();
            }
            $transaction->rollBack();
            throw $e;
        }
    }

    /**
     * Полное название
     *
     * @return string
     */
    public function getSeoName()
    {
        $result = "";
        if ($this->seo_h1) {
            return $this->seo_h1;
        } else {
            return $this->name;
        }
    }

    public function getIs_active()
    {
        return (bool)($this->active == "Y");
    }

    public function setIs_active(bool $active)
    {
        if ($active === true) {
            $this->active = "Y";
        } else {
            $this->active = "N";
        }
        
        return $this;
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getMainCmsContentElement()
    {
        return $this->hasOne(static::class, ['id' => 'main_cce_id'])->from(['mainCce' => self::tableName()]);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getSecondaryCmsContentElements()
    {
        return $this->hasMany(static::class, ['main_cce_id' => 'id'])->from(['secondaryCCE' => static::tableName()]);
    }


    /**
     * @return bool
     */
    public function getIsAllowIndex()
    {
        //Если страница 18+, и не разрешено индексировать такой контент, то не индексируем!
        if ($this->is_adult && !\Yii::$app->seo->is_allow_index_adult_content) {
            return false;
        }

        return true;
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsFaqs()
    {
        return $this->hasMany(CmsFaq::class,
            ['id' => 'cms_faq_id'])->viaTable("cms_faq2content_element", ['cms_content_element_id' => 'id'])->orderBy(['priority' => SORT_ASC]);
    }
    /**
     * @return \skeeks\cms\query\CmsActiveQuery|CmsContentElementActiveQuery
     */
    public static function find()
    {
        if (self::safeGetTableSchema() && self::safeGetTableSchema()->getColumn('is_active')) {
            return new CmsContentElementActiveQuery(get_called_class(), ['is_active' => true]);
        }

        return new CmsContentElementActiveQuery(get_called_class(), ['is_active' => false]);
    }



    public function joinToModel(array $element_ids = [])
    {
        if ($element_ids) {

            $t = \Yii::$app->db->beginTransaction();

            try {
                if (!$this->cms_content_model_id) {
                    $spModel = new CmsContentModel();
                    if (!$spModel->save()) {
                        throw new Exception(print_r($spModel->errors, true));
                    }

                    $this->cms_content_model_id = $spModel->id;
                    $this->update(false, ['cms_content_model_id']);
                } else {
                    $spModel = $this->cmsContentModel;
                }


                foreach ($element_ids as $product_id) {
                    if ($product_id) {

                        if ($sp = CmsContentElement::findOne($product_id)) {
                            $sp->cms_content_model_id = $spModel->id;
                            $sp->update(false, ['cms_content_model_id']);
                        }

                    }

                }

                $t->commit();
            } catch (\Exception $exception) {
                $t->rollBack();
                throw $exception;
            }

        }
    }
}



