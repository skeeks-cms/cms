<?php
// Skeeks::trustedHtml(): without packages the text is returned byte for byte, a broken filter does not take the page. No database is needed.
define('YII_ENABLE_ERROR_HANDLER', false);
define('YII_DEBUG', false);
$vendor = (getenv('SKEEKS_APP_ROOT') ?: '/app').'/vendor';
require $vendor.'/autoload.php';
require $vendor.'/yiisoft/yii2/Yii.php';
new yii\console\Application(['id' => 'trusted-html-test', 'basePath' => __DIR__, 'vendorPath' => $vendor, 'extensions' => []]);
require_once dirname(__DIR__).'/src/Skeeks.php';

$failed = false;
function check($ok, string $name): void
{
    global $failed;
    echo ($ok ? 'ok    ' : 'FAIL  ').$name."\n";
    $failed = $failed || !$ok;
}

$skeeks = new skeeks\cms\Skeeks();
foreach (['', '0', " \r\n\t", "a\0b", '<p>{{ x }} <sx-block type="menu"></sx-block> [sx]w=form[/sx]', "\xff<B data-sx-item=1"] as $html) {
    check($skeeks->trustedHtml($html) === $html, 'as it is: '.json_encode($html, JSON_INVALID_UTF8_SUBSTITUTE));
}
check($skeeks->trustedHtml(null) === '', 'null is an empty text, as in a template');

$calls = 0;
$skeeks->trustedHtmlFilters = [
    'off' => null,
    'first' => function (string $html) use (&$calls) { $calls++; return $html.'1'; },
    'broken' => function () { throw new LogicException('broken'); },
    'second' => function (string $html) { return $html.'2'; },
];
check($skeeks->trustedHtml('0') === '012', 'filters in order, a broken one is skipped');
$skeeks->trustedHtml('');
$skeeks->trustedHtml(null);
check($calls === 1, 'an empty text calls nobody');

exit($failed ? 1 : 0);
