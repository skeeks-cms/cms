<?php
// Own pages of records: Skeeks::elementPage() and the point of ContentElementController::actionView(). No database is needed.
define('YII_ENABLE_ERROR_HANDLER', false);
define('YII_DEBUG', false);
error_reporting(E_ALL & ~E_DEPRECATED);
$vendor = (getenv('SKEEKS_APP_ROOT') ?: '/app').'/vendor';
require $vendor.'/autoload.php';
require $vendor.'/yiisoft/yii2/Yii.php';
new yii\console\Application(['id' => 'element-page-test', 'basePath' => __DIR__, 'vendorPath' => $vendor, 'extensions' => []]);
$src = dirname(__DIR__).'/src';
require_once $src.'/Skeeks.php';
require_once $src.'/controllers/ContentElementController.php';

$failed = false;
function check($ok, string $name): void
{
    global $failed;
    echo ($ok ? 'ok    ' : 'FAIL  ').$name."\n";
    $failed = $failed || !$ok;
}

$skeeks = new skeeks\cms\Skeeks();
$record = new class extends skeeks\cms\models\CmsContentElement { public $id = 5; public function __construct() {} };
$model = $record;
check($skeeks->elementPage($model) === null, 'no packages');
$seen = [];
$skeeks->elementPages = [
    'off' => null,
    'broken' => function () { throw new Error('broken'); },
    'not a text' => function () { return ['x']; },
    'not mine' => function ($record) use (&$seen) { $seen[] = $record; return null; },
    'mine' => function () { return ''; },
    'late' => function () { return 'late'; },
];
check($skeeks->elementPage($model) === '', 'the first answer is taken, an empty page too');
check($seen === [$model], 'the record is passed as it is');
check($skeeks->elementPage(new stdClass()) === null && $skeeks->elementPage(null) === null, 'only records have pages');
unset($skeeks->elementPages['mine'], $skeeks->elementPages['late']);
check($skeeks->elementPage($model) === null, 'nobody answered');

$content = new class extends skeeks\cms\models\CmsContent { public $id = 3; public $isNewRecord = false; public function __construct() {} };
check($skeeks->contentPageNotes($content) === [], 'nothing to say about a content');
$skeeks->contentPageNotes = ['off' => null, 'broken' => function () { throw new Error('broken'); }, 'empty' => function () { return ''; }, 'none' => function () { return null; }, 'say' => function ($c) { return 'content '.$c->id; }];
check($skeeks->contentPageNotes($content) === ['content 3'] && $skeeks->contentPageNotes(null) === [], 'notes about a content, a broken one is skipped');

// The place of the point: after the checks, the counter and the metadata, before the view of the theme.
$method = new ReflectionMethod(skeeks\cms\controllers\ContentElementController::class, 'actionView');
$lines = array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);
$code = implode('', $lines);
$at = array_map(function ($text) use ($code) { return strpos($code, $text); }, ['is_active', '->redirect(', 'is_show_on_all_sites', 'show_counter', '_initStandartMetaData()', '->elementPage(', 'ViewNameValidator::forRender']);
$sorted = $at;
sort($sorted);
check(!in_array(false, $at, true) && $at === $sorted && substr_count($code, 'elementPage(') === 1, 'the order of actionView()');
ob_start();
(function ($html) use ($src) { require $src.'/views/content-element/package-page.php'; })("a\n<b>");
check(ob_get_clean() === "a\n<b>", 'the view prints the page byte for byte');

exit($failed ? 1 : 0);
