<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\models;

use skeeks\cms\relatedProperties\models\RelatedPropertyModel;
use skeeks\cms\relatedProperties\propertyTypes\PropertyTypeNumber;
use skeeks\cms\relatedProperties\propertyTypes\PropertyTypeText;
use yii\helpers\ArrayHelper;

/**
 * An additional field of a kind of contract (step Д2-3а, owner's decision
 * 14.12.2026): a standard related property of the platform — as an element
 * of a form of the form builder — owned by a kind. The manager fills it in
 * the contract; a template takes it by the mark `${field.<code>}`.
 *
 * Two things differ from the standard property, on purpose:
 * - `required_mode` instead of `is_required`. The standard flag refuses to
 *   save a record without the value, and a draft of a contract is saved
 *   incomplete (the short form creates it with nothing but the sides). Here
 *   an empty value is a line of «чего не хватает» of the generation: a
 *   warning (`warn`) or a refusal (`block`).
 * - the form elements offered are the ones whose value is a text of a
 *   template: handlers().
 *
 * `child_kind` — the document of the kind the field belongs to: empty — the
 * main contract, else the kind of a child document, as a template has it.
 * A field that has values in contracts is not deleted — it is switched off
 * (`is_active`): the values stay, the forms and the memo do not show it.
 *
 * @property int         $cms_contract_type_id
 * @property string|null $child_kind
 * @property string|null $required_mode
 *
 * @property CmsContractType $contractType
 */
class CmsContractTypeProperty extends RelatedPropertyModel
{
    /** The choices of a select that mean «empty» in the table: a select does not show an option with an empty value as chosen. */
    const REQUIRED_NONE = 'none';
    const DOCUMENT_MAIN = 'main';

    const REQUIRED_WARN = 'warn';
    const REQUIRED_BLOCK = 'block';

    /** The prefix of the marks of the fields: `${field.<code>}`. */
    const TAG_PREFIX = 'field.';

    const HAS_VALUES_ERROR = 'Поле заполнено в договорах: удалить его нельзя, значения пропали бы. Поле можно выключить — оно исчезнет из форм, значения сохранятся.';

    private static $_ready;

    public static function tableName()
    {
        return '{{%cms_contract_type_property}}';
    }

    /** Both tables exist (m261214_150000); without them a contract has no additional fields. */
    public static function ready(): bool
    {
        if (self::$_ready === null) {
            $db = \Yii::$app->db;
            self::$_ready = CmsContract::ready() && $db->getTableSchema(static::tableName()) !== null && $db->getTableSchema(CmsContractProperty::tableName()) !== null;
        }

        return self::$_ready;
    }

    /** The schema was changed (a test of the migration). */
    public static function resetReady(): void
    {
        self::$_ready = null;
    }

    /** @return array handler id => name: the form elements whose value is a text of a template */
    public static function handlers(): array
    {
        return [
            PropertyTypeText::class => 'Текст (строка или многострочный)',
            PropertyTypeNumber::class => 'Число',
        ];
    }

    /** @return array mode => label */
    public static function requiredModes(): array
    {
        return [
            self::REQUIRED_NONE => 'Не обязательно',
            self::REQUIRED_WARN => 'Желательно — предупреждение при формировании файла',
            self::REQUIRED_BLOCK => 'Обязательно — без него файл по шаблону не формируется',
        ];
    }

    /** @return array DOCUMENT_MAIN => «Основной договор», child kind => label */
    public static function documents(): array
    {
        return [self::DOCUMENT_MAIN => 'Основной договор'] + CmsContract::childKinds();
    }

    /** «Не обязательно», «Желательно», «Обязательно» — the mode of this field in a word. */
    public function getRequiredName(): string
    {
        return ['' => 'Не обязательно', self::REQUIRED_WARN => 'Желательно', self::REQUIRED_BLOCK => 'Обязательно'][(string)$this->required_mode] ?? '';
    }

    /** The document of the kind the field belongs to, in words. */
    public function getDocumentName(): string
    {
        return (string)(static::documents()[trim((string)$this->child_kind) === '' ? self::DOCUMENT_MAIN : (string)$this->child_kind] ?? $this->child_kind);
    }

    public function init()
    {
        parent::init();
        $this->on(self::EVENT_BEFORE_DELETE, function () {
            if ($this->hasValues()) {
                throw new \yii\base\UserException(self::HAS_VALUES_ERROR);
            }
        });
    }

    public function rules()
    {
        // The code is the name of a mark: a person names it, nothing is invented for him, and its form is the one of a
        // mark — the standard rules of a code (any case, a generated default) are replaced by the ones below.
        $rules = array_values(array_filter(parent::rules(), static fn($rule) => (array)$rule[0] !== ['code'] && $rule[0] !== 'code'));

        return ArrayHelper::merge($rules, [
            [['code'], 'trim'],
            [['code'], 'filter', 'filter' => static fn($value) => is_string($value) ? mb_strtolower($value) : $value],
            [['cms_contract_type_id', 'code'], 'required'],
            [['cms_contract_type_id'], 'integer'],
            [['cms_contract_type_id'], 'exist', 'targetClass' => CmsContractType::class, 'targetAttribute' => ['cms_contract_type_id' => 'id']],
            [['code'], 'match', 'pattern' => '/^[a-z][a-z0-9_]{0,62}$/',
                'message' => 'Код — латинские буквы, цифры и подчёркивание, первой идёт буква: например, delivery_terms. Он становится меткой шаблона ${field.код}.'],
            [['code'], 'unique', 'targetAttribute' => ['cms_contract_type_id', 'code'], 'message' => 'У этого вида уже есть поле с таким кодом.'],
            // The «empty» choices of the form are stored as an empty value.
            [['required_mode'], 'filter', 'filter' => static fn($value) => $value === self::REQUIRED_NONE ? null : $value],
            [['child_kind'], 'filter', 'filter' => static fn($value) => $value === self::DOCUMENT_MAIN ? null : $value],
            [['child_kind', 'required_mode'], 'default', 'value' => null],
            [['child_kind'], 'in', 'range' => array_keys(CmsContract::childKinds())],
            [['required_mode'], 'in', 'range' => [self::REQUIRED_WARN, self::REQUIRED_BLOCK]],
            [['component'], 'in', 'range' => array_keys(static::handlers()), 'message' => 'Выберите элемент формы из списка.'],
            // The standard flag would refuse to save a draft without the value (see the class comment).
            [['is_required'], 'filter', 'filter' => static fn() => 0],
            [['name'], 'validateRight', 'skipOnEmpty' => false],
            [['cms_contract_type_id', 'child_kind'], 'validatePlace', 'skipOnEmpty' => false],
        ]);
    }

    /** The fields of a kind are set by who manages the templates (the same right as its numbering and default template). */
    public function validateRight($attribute)
    {
        if (\Yii::$app instanceof \yii\web\Application && !CmsContractTemplate::canManage()) {
            $this->addError($attribute, 'Дополнительные поля вида настраивает сотрудник с правом «Шаблоны договоров».');
        }
    }

    /** A field that has values stays with its kind and its document: the values belong to the contracts of those. */
    public function validatePlace($attribute)
    {
        if (!$this->isNewRecord && $this->isAttributeChanged($attribute, false) && $this->hasValues()) {
            $this->addError($attribute, 'Поле заполнено в договорах: его нельзя перенести в другой вид или документ. Создайте новое поле, а это выключите.');
        }
    }

    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), [
            'cms_contract_type_id' => 'Вид договора',
            'child_kind' => 'Документ',
            'required_mode' => 'Обязательность',
            'name' => 'Название',
            'code' => 'Код',
            'component' => 'Тип поля',
            'hint' => 'Подсказка под полем',
            'priority' => 'Порядок',
            'is_active' => 'Используется',
        ]);
    }

    public function attributeHints()
    {
        return array_merge(parent::attributeHints(), [
            'code' => 'Латиницей: delivery_terms. В шаблоне договора поле ставится меткой ${field.код}.',
            'child_kind' => 'В форме какого документа этого вида заполняется поле: основного договора, приложения или соглашения.',
            'required_mode' => 'Что делать, если поле в договоре не заполнено. Сам договор сохраняется и без него; «обязательно» останавливает только формирование файла по шаблону, в котором есть метка поля.',
            'is_active' => 'Выключенное поле не показывается в договорах и в памятке меток; уже заполненные значения сохраняются.',
        ]);
    }

    /** The mark of the field in a template: `field.<code>`. */
    public function getTag(): string
    {
        return self::TAG_PREFIX.$this->code;
    }

    /** A contract has a value of this field. */
    public function hasValues(): bool
    {
        return !$this->isNewRecord && CmsContractProperty::find()->andWhere(['property_id' => (int)$this->id])->exists();
    }

    /**
     * The active fields of a document of a kind, in their order.
     *
     * @param string|null $childKind empty — the main contract
     * @return static[]
     */
    public static function forDocument(?int $typeId, ?string $childKind = null): array
    {
        if (!$typeId || !static::ready()) {
            return [];
        }

        return static::documentQuery($typeId, $childKind)->all();
    }

    /** @return \yii\db\ActiveQuery the active fields of a document of a kind */
    public static function documentQuery(int $typeId, ?string $childKind = null)
    {
        $childKind = trim((string)$childKind);

        return static::find()
            ->andWhere(['cms_contract_type_id' => $typeId, 'is_active' => 1])
            ->andWhere($childKind === '' ? ['or', ['child_kind' => null], ['child_kind' => '']] : ['child_kind' => $childKind])
            ->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC]);
    }

    /** @return static[] the fields a template of a kind may use (the document of the template) */
    public static function forTemplate(?CmsContractTemplate $template): array
    {
        return $template ? static::forDocument((int)$template->cms_contract_type_id, $template->child_kind) : [];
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
    public function getElementProperties()
    {
        return $this->hasMany(CmsContractProperty::class, ['property_id' => 'id']);
    }

    /**
     * No list values: the offered form elements (handlers()) have none.
     *
     * @return \yii\db\ActiveQuery
     */
    public function getEnums()
    {
        return $this->hasMany(static::class, ['id' => 'id'])->andWhere('1 = 0');
    }
}
