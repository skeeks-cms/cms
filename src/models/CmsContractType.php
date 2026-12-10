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
        ]);
    }

    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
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
