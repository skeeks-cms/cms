<?php
/**
 * A content property keeps its handler-derived type and multiplicity on a
 * programmatic save when nothing read $model->handler before save(): the
 * Serialize behavior has already turned component_settings into a string by
 * the time _processBeforeSave builds the handler. Runs on the stand database
 * inside a transaction that is rolled back.
 *
 * RELATED_PROPERTY_STAND_TEST=local php tests/related-property-handler-settings-stand.php
 * (TEST_APP_ROOT — the application root, /app by default)
 */
if (getenv('RELATED_PROPERTY_STAND_TEST') !== 'local') {
    throw new RuntimeException('Set RELATED_PROPERTY_STAND_TEST=local.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev');
define('YII_DEBUG', true);
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('console', 'console-'.ENV, 'params', 'params-console-'.ENV)], 'params-console-'.ENV);
$c = $config->get($config->has('console-'.ENV) ? 'console-'.ENV : 'console');
new yii\console\Application($c);
Yii::$app->errorHandler->unregister();

use skeeks\cms\models\CmsContent;
use skeeks\cms\models\CmsContentProperty;
use skeeks\cms\relatedProperties\PropertyType;
use skeeks\cms\relatedProperties\propertyTypes\PropertyTypeList;

$checks = 0;
$check = function ($ok, $message) use (&$checks) {
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$message);
    }
    ++$checks;
};

$listComponent = null;
foreach (array_keys(Yii::$app->cms->relatedHandlers) as $id) {
    if (Yii::$app->cms->getRelatedHandler($id) instanceof PropertyTypeList) {
        $listComponent = $id;
        break;
    }
}
$check($listComponent !== null, 'list handler is registered');
$content = CmsContent::find()->orderBy(['id' => SORT_ASC])->one();
$check($content !== null, 'the stand has a content');

$transaction = Yii::$app->db->beginTransaction();
try {
    $created = [];
    foreach ([PropertyTypeList::FIELD_ELEMENT_SELECT_MULTI => 1, PropertyTypeList::FIELD_ELEMENT_SELECT => 0] as $fieldElement => $multiple) {
        // New property, settings given as an array, handler never read before save.
        $property = new CmsContentProperty();
        $property->name = 'Handler settings test '.$fieldElement;
        $property->code = 'handlerSettingsTest'.ucfirst($fieldElement).substr(md5(microtime()), 0, 8);
        $property->component = $listComponent;
        $property->component_settings = ['fieldElement' => $fieldElement];
        $property->cmsContents = [$content->id];
        $check($property->save(false), "create $fieldElement");
        $fresh = CmsContentProperty::findOne($property->id);
        $check((int)$fresh->is_multiple === $multiple, "new $fieldElement stores is_multiple=$multiple");
        $check($fresh->property_type === PropertyType::CODE_LIST, "new $fieldElement stores property_type L");
        $created[$fieldElement] = $property->id;

        // Loaded from the database, renamed, saved without touching the handler.
        $loaded = CmsContentProperty::findOne($property->id);
        $loaded->name .= ' renamed';
        $check($loaded->save(false), "rename $fieldElement");
        $fresh = CmsContentProperty::findOne($property->id);
        $check((int)$fresh->is_multiple === $multiple, "renamed $fieldElement keeps is_multiple=$multiple");
        $check($fresh->handler->fieldElement === $fieldElement, "renamed $fieldElement keeps its settings");

        // The administration path: the handler is read before save.
        $loaded = CmsContentProperty::findOne($property->id);
        $loaded->handler;
        $loaded->name .= ' again';
        $check($loaded->save(), "validated save $fieldElement");
        $check((int)CmsContentProperty::findOne($property->id)->is_multiple === $multiple, "save after reading the handler keeps is_multiple=$multiple");
    }

    // Switching settings on a loaded property without reading the handler first.
    $loaded = CmsContentProperty::findOne($created[PropertyTypeList::FIELD_ELEMENT_SELECT]);
    $loaded->component_settings = ['fieldElement' => PropertyTypeList::FIELD_ELEMENT_SELECT_MULTI];
    $check($loaded->save(false), 'switch to selectMulti');
    $check((int)CmsContentProperty::findOne($loaded->id)->is_multiple === 1, 'switch to selectMulti stores is_multiple=1');

    // A multi list already in the database survives a plain rename.
    $existing = CmsContentProperty::find()->where(['component' => $listComponent, 'is_multiple' => 1])->andWhere(['not in', 'id', array_values($created)])->one();
    if ($existing) {
        $existing->name .= ' ';
        $check($existing->save(false), "rename existing #{$existing->id}");
        $check((int)CmsContentProperty::findOne($existing->id)->is_multiple === 1, "existing #{$existing->id} keeps is_multiple=1");
    }

    // Broken or empty stored settings fall back to handler defaults without errors.
    $loaded = CmsContentProperty::findOne($created[PropertyTypeList::FIELD_ELEMENT_SELECT_MULTI]);
    $loaded->component_settings = 'not serialized';
    $check($loaded->handler->fieldElement === PropertyTypeList::FIELD_ELEMENT_SELECT, 'broken settings string gives defaults');
} finally {
    $transaction->rollBack();
}

echo "PASS $checks related property handler checks".($existing ? " (existing #{$existing->id})" : '')."\n";
