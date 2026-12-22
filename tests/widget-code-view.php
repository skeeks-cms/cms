<?php
// Templates chosen by code may live outside @app/views; settings and page markup may not.
define('YII_ENABLE_ERROR_HANDLER', false);
define('YII_DEBUG', false);
$vendor = (getenv('SKEEKS_APP_ROOT') ?: '/app').'/vendor';
require $vendor.'/autoload.php';
require $vendor.'/yiisoft/yii2/Yii.php';
$base = sys_get_temp_dir().'/widget-code-view-'.bin2hex(random_bytes(6));
$app = new yii\console\Application([
    'id' => 'widget-code-view-test', 'basePath' => __DIR__, 'vendorPath' => $vendor, 'extensions' => [],
    'language' => 'ru-RU',
    'components' => [
        'cache' => ['class' => yii\caching\ArrayCache::class],
        'i18n' => ['translations' => ['skeeks/*' => [
            'class' => yii\i18n\PhpMessageSource::class, 'sourceLanguage' => 'ru-RU',
        ]]],
    ],
]);

class CodeViewWidget extends skeeks\cms\base\WidgetRenderable
{
    public static $stored = [];
    public function fetchOverrideSettings($overrideName)
    {
        return $overrideName === self::OVERRIDE_DEFAULT ? self::$stored : [];
    }
    public function getCacheDependency() { return null; }
    public function getViewPath() { return Yii::getAlias('@testpackage/views'); }
}

function check($ok, string $name): void
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ').$name."\n";
    $failed = $failed || !$ok;
}
function runWidget(array $config, array $stored = []): string
{
    CodeViewWidget::$stored = $stored;
    Yii::$app->cache->flush();
    return CodeViewWidget::widget($config);
}

$failed = false;
$refused = static function (string $html) { return strpos($html, 'Не удалось загрузить блок') === 0; };
mkdir($base.'/views', 0700, true);
file_put_contents($base.'/views/block.php', 'PACKAGE');
file_put_contents($base.'/views/default.php', 'DEFAULT');
file_put_contents($base.'/outside.php', 'OUTSIDE');
Yii::setAlias('@testpackage', $base);
Yii::setAlias('@webroot', $base);
$path = '@testpackage/views/block';
try {
    check(runWidget(['viewFile' => $path]) === 'PACKAGE', 'code configuration');
    check(runWidget(['viewFile' => $path.'.php']) === 'PACKAGE', 'code configuration with extension');
    CodeViewWidget::$stored = [];
    ob_start();
    $widget = CodeViewWidget::beginWidget('late');
    $widget->viewFile = $path;
    CodeViewWidget::end();
    check(ob_get_clean() === 'PACKAGE', 'assignment after init');
    check(runWidget(['viewFile' => $path], ['viewFile' => $path]) === 'PACKAGE', 'stored value equal to code');
    check(runWidget(['viewFile' => $path], ['viewFile' => 'default']) === 'DEFAULT', 'stored name overrides code');

    check($refused(runWidget([], ['viewFile' => $path])), 'stored alias refused');
    check($refused(runWidget(['viewFile' => 'default'], ['viewFile' => '@testpackage/outside'])), 'stored alias over code refused');
    check($refused(runWidget(['attributes' => ['viewFile' => $path]])), 'mass assignment refused');
    foreach (['@testpackage/views/../outside', '../outside', $base.'/outside', '@testpackage/views/block.txt',
        '@app/views/../outside', '@app/runtime/block', "@testpackage/views/block\n", 'x\\y'] as $bad) {
        check($refused(runWidget(['viewFile' => $bad])), 'code path refused: '.json_encode($bad));
    }
    $form = new CodeViewWidget();
    $form->viewFile = $path;
    check(!$form->validate(['viewFile']), 'settings form still refuses alias');

    $markup = static function (array $config) { return skeeks\cms\Skeeks::textWidget('\\CodeViewWidget', $config); };
    CodeViewWidget::$stored = [];
    check($refused($markup(['viewFile' => $path])), 'markup alias refused');
    check($refused($markup(['viewFile' => [$path]])), 'markup array refused');
    check($refused($markup(['attributes' => ['viewFile' => $path]])), 'markup mass assignment refused');
    check($markup(['viewFile' => 'default']) === 'DEFAULT', 'markup name accepted');

    if (is_dir($vendor.'/skeeks/cms-search/src')) {
        $source = file_get_contents($vendor.'/skeeks/cms-search/src/views/result/index.php');
        check(preg_match("~'viewFile' => '([^']+)'~", $source, $match) === 1, 'cms-search template found');
        Yii::setAlias('@skeeks/cms/search', $vendor.'/skeeks/cms-search/src');
        file_put_contents($base.'/views/result.php', '');
        $search = new class(['viewFile' => $match[1]]) extends CodeViewWidget {
            public $label = 'SEARCH';
            public function getDataProvider() { return new yii\data\ArrayDataProvider(['allModels' => []]); }
        };
        check(strpos((string)$search->run(), 'SEARCH') !== false, 'cms-search results template');
    }
} finally {
    array_map('unlink', glob($base.'/views/*.php'));
    unlink($base.'/outside.php');
    rmdir($base.'/views');
    rmdir($base);
}
exit($failed ? 1 : 0);
