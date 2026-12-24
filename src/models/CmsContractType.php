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
 * The kind of a contract (договор оказания услуг, поставки…): a site list
 * with the defaults a new contract of the kind starts with.
 *
 * @property int         $id
 * @property int         $cms_site_id
 * @property string      $name
 * @property int         $sort
 * @property int         $is_active
 * @property int|null    $term_months     the term of a new contract; null — without a term
 * @property int         $is_auto_prolong
 * @property int|null    $prolong_months
 * @property int|null    $notice_days     a refusal of prolongation is declared this many days before the end
 * @property int|null    $remind_days     remind this many days before the refusal deadline
 * @property int|null    $default_template_id
 *
 * @property CmsContract[] $contracts
 */
class CmsContractType extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%cms_contract_type}}';
    }

    /** The table exists (the code may be installed before the migration). */
    public static function ready(): bool
    {
        return CmsContract::ready();
    }

    public function init()
    {
        parent::init();
        $this->on(self::EVENT_BEFORE_DELETE, function ($event) {
            if ($this->getContracts()->exists()) {
                throw new \yii\base\UserException('Вид договора используется в договорах: его нельзя удалить, можно отключить.');
            }
        });
    }

    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [['cms_site_id'], 'default', 'value' => function () {
                return \Yii::$app->has('skeeks') && \Yii::$app->skeeks->site ? (int)\Yii::$app->skeeks->site->id : null;
            }],
            [['name'], 'trim'],
            [['name', 'cms_site_id'], 'required'],
            [['name'], 'string', 'max' => 255],
            [['name'], 'unique', 'targetAttribute' => ['cms_site_id', 'name'], 'message' => 'Такой вид договора уже есть.'],
            [['sort'], 'default', 'value' => 100],
            [['cms_site_id', 'sort'], 'integer'],
            [['is_active', 'is_auto_prolong'], 'boolean'],
            [['term_months', 'prolong_months', 'notice_days', 'remind_days'], 'default', 'value' => null],
            [['term_months', 'prolong_months'], 'integer', 'min' => 1, 'max' => 1200],
            [['notice_days', 'remind_days'], 'integer', 'min' => 0, 'max' => 3650],
        ], $this->hasAttribute('default_template_id') && $this->hasAttribute('data_provider') ? [
            [['default_template_id', 'data_provider'], 'default', 'value' => null],
            [['default_template_id'], 'integer'],
            [['default_template_id'], 'validateDefaultTemplate'],
            [['data_provider'], 'string', 'max' => 64],
            [['data_provider'], 'validateDataProvider'],
        ] : [], \skeeks\cms\contract\ContractNumbering::ready() ? [
            // The numbering of the kind (step Д2-3).
            [['number_format', 'number_prefix'], 'trim'],
            [['number_format', 'number_prefix', 'number_reset'], 'default', 'value' => null],
            [['number_format'], 'string', 'max' => 64],
            [['number_prefix'], 'string', 'max' => 32],
            [['number_prefix'], 'match', 'pattern' => '~^[^{}]*$~u', 'message' => 'В префиксе не должно быть фигурных скобок.'],
            [['number_reset'], 'in', 'range' => array_keys(\skeeks\cms\contract\ContractNumbering::resets())],
            [['number_format'], 'validateNumberFormat'],
            [['number_format', 'number_prefix', 'number_reset'], 'validateNumberingRight'],
        ] : []);
    }

    public function validateNumberFormat($attribute)
    {
        if ($error = \skeeks\cms\contract\ContractNumbering::formatError($this->{$attribute})) {
            $this->addError($attribute, $error);
        }
    }

    /** The numbering of a kind is set by who manages templates (the same right as the default template). */
    public function validateNumberingRight($attribute)
    {
        if ($this->isAttributeChanged($attribute, false) && \Yii::$app instanceof \yii\web\Application && !CmsContractTemplate::canManage()) {
            $this->addError($attribute, 'Нумерацию вида настраивает сотрудник с правом «Шаблоны договоров».');
        }
    }

    /** «ДГ-2026-1»: how the next number of the kind would look for a contract dated today (a sample for the form, nothing is asked of the counter). */
    public function numberSample(int $n = 1): string
    {
        return \skeeks\cms\contract\ContractNumbering::instance()->format($this, (int)(new \DateTimeImmutable('now', CmsContract::dayTimeZone()))->format('Y'), $n);
    }

    /** The default template is a template of this kind for the main contract; set by who manages templates. */
    public function validateDefaultTemplate($attribute)
    {
        if (!$this->default_template_id || !$this->isAttributeChanged($attribute, false)) {
            return;
        }
        if (\Yii::$app instanceof \yii\web\Application && !CmsContractTemplate::canManage()) {
            $this->addError($attribute, 'Шаблон по умолчанию выбирает сотрудник с правом «Шаблоны договоров».');

            return;
        }
        $template = CmsContractTemplate::ready() ? CmsContractTemplate::findOne((int)$this->default_template_id) : null;
        if (!$template || $this->isNewRecord || (int)$template->cms_contract_type_id !== (int)$this->id || $template->child_kind) {
            $this->addError($attribute, 'Выберите шаблон основного договора этого вида.');
        }
    }

    /** The provider of the data is one of the registered; a stored code of a removed package may stay as it is. */
    public function validateDataProvider($attribute)
    {
        if ($this->data_provider !== null && $this->data_provider !== '' && $this->isAttributeChanged($attribute, false)
            && !isset(\skeeks\cms\contract\template\ContractDataProviders::options()[$this->data_provider])) {
            $this->addError($attribute, 'Такой поставщик данных не подключён.');
        }
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getDefaultTemplate()
    {
        return $this->hasOne(CmsContractTemplate::class, ['id' => 'default_template_id']);
    }

    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
            'default_template_id' => 'Шаблон по умолчанию',
            'number_format' => 'Формат номера',
            'number_prefix' => 'Префикс',
            'number_reset' => 'Сброс нумерации',
            'data_provider' => 'Поставщик данных',
            'name' => 'Название',
            'sort' => 'Порядок',
            'is_active' => 'Активен',
            'term_months' => 'Срок договора, месяцев',
            'is_auto_prolong' => 'Автопродление',
            'prolong_months' => 'Продлевается на, месяцев',
            'notice_days' => 'Отказ от продления — за, дней',
            'remind_days' => 'Напомнить о сроке отказа — за, дней',
        ]);
    }

    public function attributeHints()
    {
        return ArrayHelper::merge(parent::attributeHints(), [
            'term_months' => 'Пусто — договор бессрочный. Значения этого вида подставляются в новый договор, их можно изменить в самом договоре.',
            'notice_days' => 'За сколько дней до окончания срока сторона должна заявить, что не продлевает договор.',
            'remind_days' => 'За сколько дней до крайнего срока отказа напомнить ответственному.',
            'default_template_id' => 'По нему формируется файл нового договора этого вида; при формировании можно выбрать другой шаблон.',
            'data_provider' => 'Добавляет в шаблоны этого вида свои метки — например, перечни из разделов проекта.',
        ]);
    }

    public function asText()
    {
        return (string)$this->name;
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getContracts()
    {
        return $this->hasMany(CmsContract::class, ['cms_contract_type_id' => 'id']);
    }

    /** id => name of the active kinds of the current site (and $keepId, the kind of an opened contract). */
    public static function options(?int $keepId = null): array
    {
        $query = static::find()->cmsSite()->orderBy(['sort' => SORT_ASC, 'name' => SORT_ASC]);
        $query->andWhere($keepId ? ['or', ['is_active' => 1], ['id' => $keepId]] : ['is_active' => 1]);

        return ArrayHelper::map($query->all(), 'id', 'name');
    }
}
