<?php
// Titles and descriptions of pages with live blocks: Skeeks::metaText(), its fallback, and the last net in View::beginPage(). No database is needed.
define('YII_ENABLE_ERROR_HANDLER', false);
define('YII_DEBUG', false);
error_reporting(E_ALL & ~E_DEPRECATED);
$vendor = (getenv('SKEEKS_APP_ROOT') ?: (getenv('TEST_APP_ROOT') ?: '/app')).'/vendor';
require $vendor.'/autoload.php';
require $vendor.'/yiisoft/yii2/Yii.php';
new yii\console\Application(['id' => 'meta-text-test', 'basePath' => __DIR__, 'vendorPath' => $vendor, 'extensions' => []]);
require_once dirname(__DIR__).'/src/Skeeks.php';
require_once dirname(__DIR__).'/src/web/View.php';

$failed = false;
function check($actual, $expected, string $name): void
{
    global $failed;
    $ok = $actual === $expected;
    echo ($ok ? 'ok    ' : 'FAIL  ').$name.($ok ? '' : "\n      expected ".var_export($expected, true)."\n      got      ".var_export($actual, true))."\n";
    $failed = $failed || !$ok;
}

use skeeks\cms\Skeeks;

$skeeks = new Skeeks();
$asked = 0;
$skeeks->metaTextFilters = ['count' => function ($text) use (&$asked) { $asked++; return $text; }];
foreach (['', null, 'Plain', "  two  spaces \n", '<b>A</b> &amp; "B" <5', 'sx-block', '< sx-block>', '0'] as $text) {
    check($skeeks->metaText($text), (string)$text, 'without a block: byte for byte '.json_encode($text));
    check($skeeks->metaText($text, true), (string)$text, 'a description as well');
}
check($asked, 0, 'packages are not asked about them');

$tag = '<sx-block type="content" view="price">';
$cases = [
    ["Panels — {$tag}on request</sx-block>", 'Panels — on request', 'the fallback text'],
    ["{$tag}<b>from</b> 5&nbsp;&lt; 6 &amp; 7</sx-block>", "from 5 < 6 & 7", 'it is HTML: tags off, entities decoded'],
    ["A <sx-block a=\"x>y\" b='>'>B</sx-block> C", 'A B C', '«>» in quotes'],
    ["A <SX-BLOCK type=x>B</SX-Block > C", 'A B C', 'any case'],
    ['A <sx-block type="x"/> C', 'A C', 'closed by itself'],
    ['A <sx-block type="x"> C', 'A C', 'without a pair'],
    ['A <sx-block type="x', 'A', 'cut in the middle'],
    ['A</sx-block> C', 'A</sx-block> C', 'a closing one alone is not a block'],
    ["{$tag}1</sx-block>{$tag}2</sx-block>", '12', 'two in a row'],
    ['A <sx-block a>B<sx-block b>C</sx-block></sx-block>', 'A BC', 'one in another'],
    ["{$tag}</sx-block>", '', 'nothing'],
    ["A \"q\" & <5 {$tag}x</sx-block>", 'A "q" & <5 x', 'what is around it stays'],
];
foreach ([['no package', []], ['switched off', ['x' => null]], ['a broken one', ['x' => function () { throw new Error('broken'); }]], ['one that does nothing', ['x' => function ($text) { return $text; }]]] as [$name, $filters]) {
    $skeeks->metaTextFilters = $filters;
    foreach ($cases as [$text, $expected, $what]) {
        check($skeeks->metaText($text), $expected, "$name: $what");
    }
}
check($skeeks->metaText("<b>A</b> {$tag}B</sx-block>", true), 'A B', 'a description: no tags around');
$got = [];
$skeeks->metaTextFilters = ['x' => function ($text, $strip) use (&$got) { $got[] = [$text, $strip]; return 'done <5'; }, 'late' => function () { throw new Error('not reached'); }];
check([$skeeks->metaText("$tag</sx-block>"), $skeeks->metaText("$tag</sx-block>", true)], ['done <5', 'done <5'], 'the first who has made it');
check($got, [["$tag</sx-block>", false], ["$tag</sx-block>", true]], 'what it is given');
$huge = str_repeat('<sx-block a="', 20000);
$time = microtime(true);
check(stripos(Skeeks::withoutBlocks($huge), '<sx-block'), false, 'a broken long text');
check(stripos(Skeeks::withoutBlocks(str_repeat("$tag x ", 20000)), '<sx-block'), false, 'thousands of open ones');
check(microtime(true) - $time < 5, true, 'and not for long');

// The net of the view: what came past metaText().
$view = (new ReflectionClass(\skeeks\cms\web\View::class))->newInstanceWithoutConstructor();
$view->title = "Brand {$tag}x</sx-block>";
$view->metaTags = [];
$view->registerMetaTag(['property' => 'og:title', 'content' => $view->title], 'og:title');
$view->registerMetaTag(['name' => 'description', 'content' => "\"A\" & <b>{$tag}x</sx-block>"], 'description');
$view->registerMetaTag(['name' => 'keywords', 'content' => 'a, "b" &amp; <c>'], 'keywords');
$keywords = $view->metaTags['keywords'];
ob_start();
$view->beginPage();
ob_end_clean();
check($view->title, 'Brand x', 'the title');
check(array_values($view->metaTags), ['<meta property="og:title" content="Brand x">', '<meta name="description" content="&quot;A&quot; &amp; x">', $keywords], 'the tags of the head, others untouched');

exit($failed ? 1 : 0);
