<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract;

use skeeks\cms\models\behaviors\HasRelatedProperties;
use skeeks\cms\models\CmsContractProperty;
use skeeks\cms\models\CmsContractTypeProperty;
use skeeks\cms\relatedProperties\models\RelatedPropertiesModel;

/**
 * The additional fields of a contract (step Д2-3а) — the standard related
 * properties of the platform (models\behaviors\HasRelatedProperties), owned
 * by the kind of the contract: CmsContractTypeProperty, the values in
 * CmsContractProperty.
 *
 * What CmsContract adds to the standard behaviour:
 * - the properties of a contract are the active ones of its kind and of its
 *   document (the main contract or a child kind) — getRelatedProperties();
 * - the values are a part of the contract: load() takes them from the same
 *   request, the validation of the contract asks them, and they are saved in
 *   afterSave() — inside the transaction of the save, before the journal
 *   entry of the contract, which names the changed fields;
 * - a draft is saved with empty fields: «обязательность» of a field is asked
 *   by the generation of the file (template\ContractGenerator::missing()).
 *
 * Without the tables (m261214_150000) there are no fields and nothing here
 * touches the database.
 */
trait ContractTypePropertiesTrait
{
    /** The longest text of one field (as «Предмет»). */
    public static $typePropertyMaxLength = 20000;

    /** @var string|null the kind and the document the properties model was built for */
    private $_typePropertiesKey;
    /** @var bool values were given (a form, a call) and wait for the save */
    private $_typePropertiesLoaded = false;
    /** @var array code => [name, old text, new text] of the last save — for the journal entry */
    private $_typePropertyChanges = [];

    /** The contracts have additional fields (the tables of m261214_150000 exist). */
    public static function hasTypeProperties(): bool
    {
        return CmsContractTypeProperty::ready();
    }

    /** @return array the behaviour for behaviors(); empty without the tables */
    protected static function typePropertiesBehavior(): array
    {
        return static::hasTypeProperties() ? [
            HasRelatedProperties::class => [
                'class' => HasRelatedProperties::class,
                'relatedElementPropertyClassName' => CmsContractProperty::class,
                'relatedPropertyClassName' => CmsContractTypeProperty::class,
            ],
        ] : [];
    }

    /**
     * The properties of this contract: the active fields of its kind for its document.
     * (The standard behaviour asks every property of the class — here they belong to a kind.)
     *
     * @return \yii\db\ActiveQuery
     */
    public function getRelatedProperties()
    {
        $query = CmsContractTypeProperty::documentQuery((int)$this->cms_contract_type_id, $this->parent_id ? (string)$this->child_kind : null);
        $query->multiple = true;

        return $query;
    }

    /**
     * The values of the additional fields as the standard model of related properties (an attribute per code);
     * null without the tables. Built anew when the kind or the document of the contract changes: the fields of
     * another kind are other properties, a value never moves to a field of the same code.
     */
    public function getTypePropertiesModel(): ?RelatedPropertiesModel
    {
        if (!static::hasTypeProperties() || !($behavior = $this->getBehavior(HasRelatedProperties::class))) {
            return null;
        }
        $key = (int)$this->cms_contract_type_id.'|'.($this->parent_id ? (string)$this->child_kind : '');
        if ($this->_typePropertiesKey !== $key) {
            $this->_typePropertiesKey = $key;
            $this->_typePropertiesLoaded = false;
            $behavior->_relatedPropertiesModel = null;
            unset($this->relatedProperties, $this->relatedElementProperties);
        }

        return $behavior->getRelatedPropertiesModel();
    }

    /** @return CmsContractTypeProperty[] the fields of the contract, in their order (code => property) */
    public function getTypeProperties(): array
    {
        $model = $this->getTypePropertiesModel();

        return $model ? $model->properties : [];
    }

    /**
     * Gives values to the fields (code => value); unknown codes are ignored. Saved with the contract.
     */
    public function setTypePropertyValues(array $values): void
    {
        if ($model = $this->getTypePropertiesModel()) {
            $model->setAttributes(array_intersect_key($values, $this->getTypeProperties()));
            $this->_typePropertiesLoaded = true;
        }
    }

    /** @return array code => the value as a text (what a template gets); '' — empty */
    public function getTypePropertyTexts(): array
    {
        $texts = [];
        $model = $this->getTypePropertiesModel();
        foreach ($model ? $model->properties : [] as $code => $property) {
            $texts[$code] = trim((string)$model->getAttributeAsText($code));
        }

        return $texts;
    }

    /** The values of the fields come with the request of the form of the contract (`RelatedPropertiesModel[code]`). */
    public function load($data, $formName = null)
    {
        $loaded = parent::load($data, $formName);
        if (is_array($data) && ($model = $this->getTypePropertiesModel()) && $model->properties && $model->load($data)) {
            $this->_typePropertiesLoaded = true;
        }

        return $loaded;
    }

    /** The given values are asked by the rules of their form elements; an error names the field. */
    public function validateTypeProperties($attribute)
    {
        if (!$this->_typePropertiesLoaded || !($model = $this->getTypePropertiesModel())) {
            return;
        }
        foreach ($model->properties as $code => $property) {
            $value = $model->getAttribute($code);
            if (is_string($value)) {
                $model->setAttribute($code, $value = trim($value));
                if (mb_strlen($value) > static::$typePropertyMaxLength) {
                    $this->addError('typeProperties', 'Поле «'.$property->name.'»: не длиннее '.static::$typePropertyMaxLength.' знаков.');
                }
            }
        }
        if (!$model->validate()) {
            foreach ($model->getFirstErrors() as $code => $error) {
                $property = $model->properties[$code] ?? null;
                $this->addError('typeProperties', 'Поле «'.($property ? $property->name : $code).'»: '.$error);
            }
        }
    }

    /**
     * Saves the given values — called by afterSave() before the events of the save, inside its transaction.
     * A failure stops the save of the contract.
     */
    protected function saveTypeProperties(): void
    {
        $this->_typePropertyChanges = [];
        if (!$this->_typePropertiesLoaded || !($model = $this->getTypePropertiesModel())) {
            return;
        }
        $this->_typePropertiesLoaded = false;
        $dirty = array_keys($model->getDirtyAttributes());
        if (!$dirty) {
            return;
        }
        $old = [];
        foreach ($dirty as $code) {
            $old[$code] = trim((string)$model->getOldAttribute($code));
        }
        if (!$model->save(false)) {
            throw new \RuntimeException('Дополнительные поля договора не сохранены: '.implode(' ', $model->getFirstErrors()));
        }
        unset($this->relatedElementProperties);
        foreach ($dirty as $code) {
            $new = trim((string)$model->getAttributeAsText($code));
            if ($new !== $old[$code] && isset($model->properties[$code])) {
                $this->_typePropertyChanges[$code] = [(string)$model->properties[$code]->name, $old[$code], $new];
            }
        }
    }

    /**
     * The changed fields for the journal entry of the contract (CmsLogBehavior::$log_extra_changes): the entry
     * is read by who reads the contract.
     */
    public static function typePropertyChangesForLog(array $changedAttributes, $contract): array
    {
        $entries = [];
        foreach ($contract->_typePropertyChanges as $code => [$name, $old, $new]) {
            $entries[CmsContractTypeProperty::TAG_PREFIX.$code] = ['name' => $name, 'value' => $new, 'as_text' => $new, 'old_value' => $old, 'old_as_text' => $old];
        }
        $contract->_typePropertyChanges = [];

        return $entries;
    }
}
