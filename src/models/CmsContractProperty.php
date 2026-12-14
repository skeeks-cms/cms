<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\models;

use skeeks\cms\relatedProperties\models\RelatedElementPropertyModel;

/**
 * A value of an additional field of a contract (step Д2-3а): the standard
 * value of a related property, `element_id` is the contract. Data of the
 * contract — read and written only through the contract
 * (CmsContract::getTypePropertiesModel()), by its rules.
 *
 * @property int    $property_id
 * @property int    $element_id
 * @property string $value
 *
 * @property CmsContractTypeProperty $property
 * @property CmsContract             $element
 */
class CmsContractProperty extends RelatedElementPropertyModel
{
    public static function tableName()
    {
        return '{{%cms_contract_property}}';
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getProperty()
    {
        return $this->hasOne(CmsContractTypeProperty::class, ['id' => 'property_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getElement()
    {
        return $this->hasOne(CmsContract::class, ['id' => 'element_id']);
    }
}
