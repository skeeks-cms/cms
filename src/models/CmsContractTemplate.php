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
 * A template of a contract (step Д2-2): a DOCX with marks of a kind of
 * contracts, kept as editions (CmsContractTemplateVersion). A template lives
 * on a site; our requisites in it are marks, so one template serves all our
 * legal entities — `our_contractor_id` limits it only when the texts differ.
 *
 * @property int         $id
 * @property int         $cms_site_id
 * @property int         $cms_contract_type_id
 * @property string      $name
 * @property string|null $child_kind         empty — the main contract; CmsContract::CHILD_* — an appendix or an agreement
 * @property int|null    $our_contractor_id  the template is only for these our requisites
 * @property int         $is_active
 *
 * @property CmsContractType                  $contractType
 * @property CmsContractor|null               $ourContractor
 * @property CmsContractTemplateVersion[]     $versions
 * @property CmsContractTemplateVersion|null  $currentVersion
 */
class CmsContractTemplate extends ActiveRecord
{
    /** «Шаблоны договоров»: templates, editions, the default template of a kind. An administrator has it by default. */
    const PERMISSION = 'cms/contract-templates';

    const NOT_MIGRATED_ERROR = 'Шаблоны договоров недоступны: база сайта не обновлена (не применена миграция шаблонов договоров). Обратитесь к администратору.';

    public static function tableName()
    {
        return '{{%cms_contract_template}}';
    }

    /** @var bool|null */
    private static $_ready;

    /**
     * The tables and every column of the step exist: the code may be
     * installed before the migration, and a migration stopped halfway is not
     * ready — then templates and generation are simply off, the rest of the
     * contracts works as before.
     */
    public static function ready(): bool
    {
        if (self::$_ready === null) {
            self::$_ready = self::schemaReady();
        }

        return self::$_ready;
    }

    /** A test that changes the schema asks again. */
    public static function resetReady(): void
    {
        self::$_ready = null;
    }

    private static function schemaReady(): bool
    {
        if (!CmsContract::ready()) {
            return false;
        }
        $db = \Yii::$app->db;
        $need = [
            static::tableName() => ['id', 'cms_contract_type_id', 'child_kind', 'our_contractor_id', 'is_active'],
            CmsContractTemplateVersion::tableName() => ['id', 'cms_contract_template_id', 'number', 'storage_file_id', 'is_current', 'tags'],
            CmsContractType::tableName() => ['default_template_id', 'data_provider'],
            CmsContract::tableName() => ['template_version_id', 'template_data', 'generated_at', 'generation_status', 'generation_error'],
            CmsContractFile::tableName() => ['template_version_id'],
        ];
        foreach ($need as $table => $columns) {
            $schema = $db->getTableSchema($table, true);
            if ($schema === null) {
                return false;
            }
            foreach ($columns as $column) {
                if ($schema->getColumn($column) === null) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The employee manages templates: the permission «Шаблоны договоров».
     *
     * @param User|null $user null — the user of the request
     */
    public static function canManage($user = null): bool
    {
        if ($user === null) {
            return \Yii::$app->has('user') && \Yii::$app->user instanceof \yii\web\User && !\Yii::$app->user->isGuest
                && \Yii::$app->user->can(self::PERMISSION);
        }

        return \Yii::$app->authManager && \Yii::$app->authManager->checkAccess((int)$user->id, self::PERMISSION);
    }

    public function init()
    {
        parent::init();
        $this->on(self::EVENT_BEFORE_DELETE, function () {
            if ($this->isUsed()) {
                throw new \yii\base\UserException('По шаблону сформированы договоры: его нельзя удалить, можно отключить.');
            }
        });
        // The files of the editions go with the template, when the removal is final.
        $this->on(self::EVENT_BEFORE_DELETE, function () {
            $this->_deletedFiles = array_map('intval', CmsContractTemplateVersion::find()->select('storage_file_id')
                ->andWhere(['cms_contract_template_id' => (int)$this->id])->column());
            CmsContractTemplateVersion::deleteAll(['cms_contract_template_id' => (int)$this->id]);
        });
        $this->on(self::EVENT_AFTER_DELETE, function () {
            foreach ($this->_deletedFiles as $storageFileId) {
                CmsContractTemplateVersion::removeStorageFile($storageFileId);
            }
            $this->_deletedFiles = [];
        });
    }

    /** @var int[] */
    private $_deletedFiles = [];

    /** Contracts or files of contracts are generated by an edition of the template. */
    public function isUsed(): bool
    {
        if ($this->isNewRecord) {
            return false;
        }
        $versions = CmsContractTemplateVersion::find()->select('id')->andWhere(['cms_contract_template_id' => (int)$this->id]);

        return CmsContract::find()->andWhere(['template_version_id' => $versions])->exists()
            || CmsContractFile::find()->andWhere(['template_version_id' => $versions])->exists();
    }

    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [['cms_site_id'], 'default', 'value' => function () {
                return \Yii::$app->has('skeeks') && \Yii::$app->skeeks->site ? (int)\Yii::$app->skeeks->site->id : null;
            }],
            [['name'], 'trim'],
            [['name', 'cms_site_id', 'cms_contract_type_id'], 'required'],
            [['name'], 'string', 'max' => 255],
            [['cms_site_id', 'cms_contract_type_id', 'our_contractor_id'], 'integer'],
            [['child_kind', 'our_contractor_id'], 'default', 'value' => null],
            [['child_kind'], 'in', 'range' => array_keys(CmsContract::childKinds())],
            [['is_active'], 'default', 'value' => 1],
            [['is_active'], 'boolean'],
            [['cms_contract_type_id'], 'validateType'],
            [['our_contractor_id'], 'validateOurContractor'],
        ]);
    }

    public function validateType($attribute)
    {
        $type = CmsContractType::findOne((int)$this->cms_contract_type_id);
        if (!$type || (int)$type->cms_site_id !== (int)$this->cms_site_id) {
            $this->addError($attribute, 'Выберите вид договора этого сайта.');
        } elseif (!$this->isNewRecord && $this->isAttributeChanged($attribute, false) && $this->isUsed()) {
            $this->addError($attribute, 'По шаблону сформированы договоры: вид договора у него не меняется.');
        }
    }

    public function validateOurContractor($attribute)
    {
        if ($this->our_contractor_id && !CmsContractor::find()->andWhere(['id' => (int)$this->our_contractor_id, 'is_our' => 1])->exists()) {
            $this->addError($attribute, 'Выберите наши реквизиты.');
        }
    }

    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
            'name' => 'Название',
            'cms_contract_type_id' => 'Вид договора',
            'child_kind' => 'Для какого документа',
            'our_contractor_id' => 'Только для наших реквизитов',
            'is_active' => 'Активен',
        ]);
    }

    public function attributeHints()
    {
        return ArrayHelper::merge(parent::attributeHints(), [
            'child_kind' => 'Основной договор либо приложение, доп. соглашение, соглашение о расторжении к договору этого вида.',
            'our_contractor_id' => 'Обычно пусто: наши реквизиты в шаблоне — метки, и один шаблон подходит всем нашим юрлицам. Выберите, только если текст для этих реквизитов другой.',
            'is_active' => 'Выключенный шаблон не предлагается при формировании файла; сформированные по нему договоры остаются как есть.',
        ]);
    }

    public function asText()
    {
        return (string)$this->name;
    }

    /** «Основной договор» or the name of the child kind. */
    public function getKindName(): string
    {
        return $this->child_kind ? (string)(CmsContract::childKinds()[$this->child_kind] ?? $this->child_kind) : 'Основной договор';
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getContractType()
    {
        return $this->hasOne(CmsContractType::class, ['id' => 'cms_contract_type_id']);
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
    public function getVersions()
    {
        return $this->hasMany(CmsContractTemplateVersion::class, ['cms_contract_template_id' => 'id'])->orderBy(['number' => SORT_DESC]);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCurrentVersion()
    {
        return $this->hasOne(CmsContractTemplateVersion::class, ['cms_contract_template_id' => 'id'])->andWhere(['is_current' => 1]);
    }

    /**
     * The templates a file of the contract may be generated from: active,
     * of its site and kind, for its document (the main contract or its child
     * kind), with a current edition, not limited to other our requisites.
     * Templates of exactly these our requisites go first.
     *
     * @return static[]
     */
    public static function forContract(CmsContract $contract): array
    {
        if (!self::ready() || !$contract->cms_contract_type_id) {
            return [];
        }
        $query = static::find()
            ->andWhere(['cms_site_id' => (int)$contract->cms_site_id, 'cms_contract_type_id' => (int)$contract->cms_contract_type_id, 'is_active' => 1])
            ->andWhere($contract->parent_id ? ['child_kind' => (string)$contract->child_kind] : ['or', ['child_kind' => null], ['child_kind' => '']])
            ->andWhere(['in', 'id', CmsContractTemplateVersion::find()->select('cms_contract_template_id')->andWhere(['is_current' => 1])]);
        $query->andWhere($contract->our_contractor_id
            ? ['or', ['our_contractor_id' => null], ['our_contractor_id' => (int)$contract->our_contractor_id]]
            : ['our_contractor_id' => null]);

        return $query->orderBy(['our_contractor_id' => SORT_DESC, 'name' => SORT_ASC, 'id' => SORT_ASC])->all();
    }

    /**
     * The template offered first: of a main contract — the default one of
     * its kind when it suits; otherwise the only suitable one. Several
     * templates without a default are a choice of the person.
     */
    public static function defaultFor(CmsContract $contract): ?self
    {
        $templates = self::forContract($contract);
        if (!$templates) {
            return null;
        }
        $type = $contract->contractType;
        if (!$contract->parent_id && $type && $type->hasAttribute('default_template_id') && $type->default_template_id) {
            foreach ($templates as $template) {
                if ((int)$template->id === (int)$type->default_template_id) {
                    return $template;
                }
            }
        }

        return count($templates) === 1 ? $templates[0] : null;
    }
}
