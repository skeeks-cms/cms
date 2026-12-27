<?php
// Only a filter may be created from the address of a preview. No site bootstrap or DB.
// Usage: php image-preview-filter-class.php <vendor> <candidate ImagePreviewController.php>
define('YII_ENABLE_ERROR_HANDLER', false);
$vendor = $argv[1];
require $vendor . '/autoload.php';
require $vendor . '/yiisoft/yii2/Yii.php';
require $argv[2];
use skeeks\cms\components\Imaging;
use skeeks\cms\components\imaging\Filter;
use skeeks\cms\components\imaging\filters\Thumbnail;
use skeeks\cms\components\imaging\filters\ThumbnailFix;
use skeeks\cms\controllers\ImagePreviewController;

$checks = 0;
function check($condition, $message) {
    global $checks;
    $checks++;
    if (!$condition) { throw new RuntimeException($message); }
}
/** Not a filter: must never be created. */
class ProbeStranger { public static $made = 0; public function __construct($config = []) { self::$made++; } }
abstract class ProbeAbstract extends Filter { public static $made = 0; public function __construct($config = []) { self::$made++; parent::__construct($config); } }
/** A filter of a project, with a list among its parameters. */
class ProbeOwn extends Filter {
    public $w = 10;
    public $s = [0, 0];
    protected function _save() { copy($this->_originalRootFilePath, $this->_newRootFilePath); }
}

$root = sys_get_temp_dir() . '/skeeks-filter-class-' . bin2hex(random_bytes(6));
mkdir($root . '/web/uploads', 0700, true);
$image = imagecreatetruecolor(120, 90);
imagejpeg($image, $root . '/web/uploads/a.jpg');
imagejpeg($image, $root . '/outside.jpg');
$app = new yii\web\Application([
    'id' => 'filter-class', 'basePath' => $root, 'vendorPath' => $vendor, 'extensions' => [], 'bootstrap' => [],
    'components' => [
        'request' => ['class' => yii\web\Request::class, 'cookieValidationKey' => 'test', 'scriptFile' => $root . '/web/index.php', 'scriptUrl' => '/index.php'],
        'imaging' => ['class' => Imaging::class],
        'seo' => new class extends yii\base\Component { public $img_preview_quality = 90; },
    ],
]);
Yii::setAlias('@webroot', $root . '/web');
$open = function ($path, array $params) use ($app) {
    $app->request->setPathInfo($path);
    $app->request->setQueryParams($params);
    $_GET = $params;
    $app->set('response', new yii\web\Response());
    return (new ImagePreviewController('image-preview', $app))->actionProcess();
};
/** A correctly signed address: the check string is not what stops a stranger. */
$address = function ($class, array $params, $file = 'uploads/a', $name = 'x.jpg') use ($app) {
    return $file . '/' . Imaging::THUMBNAIL_PREFIX . str_replace('\\', '-', $class) . ($params ? '/' . $app->imaging->getParamsCheckString($params) : '') . '/' . $name;
};
$refused = function ($message, $path, array $params) use ($open, $root) {
    $before = iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)));
    try {
        $open($path, $params);
    } catch (yii\web\NotFoundHttpException $e) {
        check(iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS))) === $before, "$message: a file appeared");
        return;
    } catch (Throwable $e) {
        check(false, "$message: " . get_class($e) . ' ' . $e->getMessage());
    }
    check(false, "$message: not refused");
};
try {
    foreach ([[], ['w' => '1']] as $params) {
        $refused('stranger', $address('ProbeStranger', $params), $params);
        $refused('abstract', $address('ProbeAbstract', $params), $params);
        $refused('base filter', $address(Filter::class, $params), $params);
        $refused('missing', $address('no\\such\\ClassName', $params), $params);
        $refused('strange name', $address('..\\..\\x', $params), $params);
    }
    $refused('component', $address(yii\web\Cookie::class, ['noSuch' => '1']), ['noSuch' => '1']);
    check(ProbeStranger::$made === 0 && ProbeAbstract::$made === 0, 'A class was created before the refusal');

    foreach ([['as x' => ['class' => 'ProbeStranger']], ['on y' => 'phpinfo'], ['w' => ['a' => ['class' => 'ProbeStranger']]], ['w.h' => '1']] as $params) {
        $refused('parameter ' . key($params), $address(Thumbnail::class, $params), $params);
    }
    check(ProbeStranger::$made === 0, 'A class was created from a parameter');

    $small = ['w' => '20', 'h' => '20'];
    $refused('wrong check string', str_replace($app->imaging->getParamsCheckString($small), str_repeat('0', 32), $address(Thumbnail::class, $small)), $small);
    $asPhp = $small + ['ext' => 'jpg'];
    $refused('result is not a picture', $address(Thumbnail::class, $asPhp, 'uploads/a', 'x.php'), $asPhp);
    $refused('outside of the site', $address(Thumbnail::class, $small, 'uploads/../../outside'), $small);

    // What works must keep working: the addresses the site itself makes.
    foreach ([new Thumbnail(['w' => 40, 'h' => 0]), new Thumbnail(['w' => 40, 'h' => 30, 'm' => 2, 'sx_preview' => 'small']), new Thumbnail(['h' => 30, 'w' => 0, 'q' => 80]), new ThumbnailFix(['w' => 30]), new ProbeOwn(['w' => 5, 's' => [1, 2]]), new ProbeOwn()] as $filter) {
        foreach ([false, true] as $webp) {
            $url = $app->imaging->thumbnailUrlOnRequest('/uploads/a.jpg', $filter, 'news-1.2', $webp);
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $response = $open(ltrim(parse_url($url, PHP_URL_PATH), '/'), $query);
            check($response instanceof yii\web\Response && is_file($root . '/web' . parse_url($url, PHP_URL_PATH)), 'Preview: ' . $url);
        }
    }
    echo "image-preview-filter-class: OK, $checks checks\n";
} catch (Throwable $e) {
    echo 'FAIL ' . $e->getMessage() . "\n";
    $failed = true;
} finally {
    yii\helpers\FileHelper::removeDirectory($root);
}
exit(empty($failed) ? 0 : 1);
