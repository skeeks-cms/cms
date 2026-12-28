<?php
// The header and the footer of the site brought by packages: Skeeks::siteArea(). No database is needed.
define('YII_ENABLE_ERROR_HANDLER', false);
define('YII_DEBUG', false);
error_reporting(E_ALL & ~E_DEPRECATED);
$vendor = (getenv('SKEEKS_APP_ROOT') ?: '/app').'/vendor';
require $vendor.'/autoload.php';
require $vendor.'/yiisoft/yii2/Yii.php';
new yii\console\Application(['id' => 'site-area-test', 'basePath' => __DIR__, 'vendorPath' => $vendor, 'extensions' => []]);
require_once dirname(__DIR__).'/src/Skeeks.php';

$failed = false;
function check($ok, string $name): void
{
    global $failed;
    echo ($ok ? 'ok    ' : 'FAIL  ').$name."\n";
    $failed = $failed || !$ok;
}

$skeeks = new skeeks\cms\Skeeks();
check($skeeks->siteAreas === [] && $skeeks->siteArea('header') === null && $skeeks->siteArea('footer') === null, 'no packages');
$asked = [];
$skeeks->siteAreas = [
    'off' => null,
    'broken' => function () { throw new Error('broken'); },
    'not a text' => function () { return ['x']; },
    'blank' => function () { return " \n"; },
    'mine' => function ($area) use (&$asked) { $asked[] = $area; return $area === 'header' ? '<header>x</header>' : null; },
    'late' => function ($area) { return "late $area"; },
];
check($skeeks->siteArea('header') === '<header>x</header>', 'the first answer is taken, a blank one is not a header');
check($skeeks->siteArea('footer') === 'late footer' && $asked === ['header', 'footer'], 'null — not mine, the next one is asked');
check($skeeks->siteArea('sidebar') === null && $skeeks->siteArea('') === null && $asked === ['header', 'footer'], 'there are two areas, others are never asked about');
unset($skeeks->siteAreas['mine'], $skeeks->siteAreas['late']);
check($skeeks->siteArea('header') === null, 'nobody answered');

check($skeeks->siteAreaNotes('header') === [], 'nothing to say without packages');
$skeeks->siteAreaNotes = ['off' => null, 'broken' => function () { throw new Error('broken'); }, 'empty' => function () { return ''; }, 'none' => function () { return null; }, 'say' => function ($area) { return "about $area"; }];
check($skeeks->siteAreaNotes('header') === ['about header'] && $skeeks->siteAreaNotes('footer') === ['about footer'] && $skeeks->siteAreaNotes('sidebar') === [], 'notes about both, a broken one is skipped');

exit($failed ? 1 : 0);
