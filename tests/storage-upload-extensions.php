<?php
// Run in a separate CLI process with the Composer vendor directory as argument.
use skeeks\cms\components\storage\ClusterLocal;
use skeeks\cms\components\storage\Storage;
use skeeks\cms\components\storage\UnsafeUploadExtension;
use skeeks\cms\controllers\AdminStorageFilesController;
use skeeks\cms\controllers\StorageFilesController;
use skeeks\cms\models\behaviors\HasStorageFile;
use skeeks\sx\File;
use yii\helpers\FileHelper;

$vendor = $argv[1] ?? dirname(__DIR__, 3);
define('YII_ENABLE_ERROR_HANDLER', false);
require $vendor.'/autoload.php';
require $vendor.'/yiisoft/yii2/Yii.php';
Yii::setAlias('@skeeks/cms', dirname(__DIR__).'/src');

// Exercise the real filesystem and cluster without a database or network.
class StorageTestRecord
{
    public $data;
    public $id = 77;
    public function __construct($data) { $this->data = $data; }
    public function save() { return true; }
}
class StorageTestOwner extends yii\base\Component
{
    public $image_id;
    public $name = 'test';
    public function getOldAttribute($name) { return 5; }
    public function isAttributeChanged($name) { return $this->$name !== 5; }
}
class StorageTestClient
{
    public static $body = 'test';
    public function createRequest() { return $this; }
    public function setUrl($url) { return $this; }
    public function setOptions($options) { return $this; }
    public function send() { return (object) ['isOk' => true, 'content' => self::$body]; }
}
class_alias(StorageTestRecord::class, 'skeeks\cms\models\StorageFile');
class_alias(StorageTestClient::class, 'yii\httpclient\Client');

function rejected(callable $upload)
{
    try {
        $upload();
    } catch (UnsafeUploadExtension $e) {
        return;
    }
    throw new RuntimeException('Expected an extension rejection');
}

function same($expected, $actual, $message)
{
    if ($expected !== $actual) {
        throw new RuntimeException($message.': '.var_export($actual, true));
    }
}

$root = sys_get_temp_dir().'/cms-storage-'.bin2hex(random_bytes(8));
mkdir($root);
try {
    new yii\web\Application([
        'id' => 'storage-test', 'extensions' => [], 'basePath' => $root, 'vendorPath' => $vendor,
        'components' => ['request' => ['scriptUrl' => '/index.php', 'cookieValidationKey' => 'test']],
    ]);
    if (realpath((new ReflectionClass(Storage::class))->getFileName()) !== realpath(dirname(__DIR__).'/src/components/storage/Storage.php')) {
        throw new RuntimeException('Wrong storage checkout');
    }
    $storage = new Storage(['components' => ['local' => [
        'class' => ClusterLocal::class, 'name' => 'test', 'hostInfo' => 'https://example.invalid',
        'publicBaseUrl' => '/files', 'rootBasePath' => $root.'/files', 'priority' => 1,
    ]]]);
    foreach (['php', 'PhP8', 'phtml', 'phar', 'pht', 'cgi', 'pl', 'sh'] as $ext) {
        rejected(fn() => UnsafeUploadExtension::check($ext));
    }
    foreach (['php ', "php\n", '05 итог', 'jpg~', 'док', ''] as $ext) {
        same('', UnsafeUploadExtension::check($ext), 'Not an extension');
    }
    foreach (['PDF', 'ini', 'config', 'bat', 'ps1', 'svg', 'C++'] as $ext) {
        same($ext, UnsafeUploadExtension::check($ext), 'Allowed extension');
    }
    $_FILES['imgfile'] = ['name' => 'sample.PhP', 'size' => 4, 'error' => 0];
    foreach ([StorageFilesController::class, AdminStorageFilesController::class] as $class) {
        $controller = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $result = $controller->actionUpload();
        if ($result['success'] !== false || $result['msg'] !== UnsafeUploadExtension::MESSAGE) {
            throw new RuntimeException($class);
        }
    }

    $path = $root.'/sample.PhP';
    file_put_contents($path, 'test');
    rejected(fn() => $storage->upload($path));
    rejected(fn() => $storage->upload(new File($path)));
    rejected(fn() => $storage->upload(new yii\web\UploadedFile(['name' => 'sample.php'])));
    rejected(fn() => $storage->getCluster()->upload(new File($path)));
    if (!is_file($path) || is_dir($root.'/files') || glob($root.'/runtime/tmp-skeeks/*')) {
        throw new RuntimeException('Rejected upload changed files');
    }

    foreach (['document.PDF', 'sheet.xlsx', 'data.zip', 'drawing.dwg', 'notes', 'file.tar.gz'] as $name) {
        $path = $root.'/'.$name;
        file_put_contents($path, 'test');
        $record = $storage->upload($path);
        $stored = $root.'/files/'.$record->data['cluster_file'];
        if (file_exists($path) || file_get_contents($stored) !== 'test'
            || pathinfo($stored, PATHINFO_EXTENSION) !== pathinfo($name, PATHINFO_EXTENSION)) {
            throw new RuntimeException($name);
        }
    }
    // A dot inside a name: the file is stored without an extension under its full original name.
    foreach (['Смета 12.05 итог', 'table.xlsx (1)'] as $name) {
        $path = $root.'/'.$name;
        file_put_contents($path, 'test');
        $record = $storage->upload($path);
        same('', $record->data['extension'], $name);
        same($name, $record->data['original_name'], $name);
        same('', pathinfo($record->data['cluster_file'], PATHINFO_EXTENSION), $name);
        same('test', file_get_contents($root.'/files/'.$record->data['cluster_file']), $name);
    }

    // The type of a file behind a script address comes from its content.
    StorageTestClient::$body = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n";
    foreach (['get.php?id=1', 'get.aspx?id=1', 'price.pdf', 'doc'] as $url) {
        $record = $storage->upload('https://example.invalid/'.$url);
        same('pdf', $record->data['extension'], $url);
        same('pdf', pathinfo($record->data['cluster_file'], PATHINFO_EXTENSION), $url);
    }

    StorageTestClient::$body = base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==');
    $record = $storage->upload('https://example.invalid/image.php?id=1');
    if ($record->data['extension'] !== 'gif' || !is_file($root.'/files/'.$record->data['cluster_file'])) {
        throw new RuntimeException('Dynamic image URL');
    }
    same([], glob($root.'/runtime/tmp-skeeks/*'), 'Temporary files');

    // A refused replacement keeps the previous file, an accepted one removes it.
    Yii::$app->set('storage', $storage);
    foreach (['new.php' => [5, []], 'new.txt' => [77, [5]]] as $name => [$id, $removed]) {
        file_put_contents($root.'/'.$name, 'test');
        $owner = new StorageTestOwner();
        $owner->image_id = $root.'/'.$name;
        $behavior = new HasStorageFile();
        $behavior->owner = $owner;
        $behavior->saveStorgaFile(null);
        $property = new ReflectionProperty($behavior, '_removeFiles');
        $property->setAccessible(true);
        same($id, $owner->image_id, $name);
        same($removed, $property->getValue($behavior), $name);
    }
    echo "Storage upload checks passed\n";
} finally {
    FileHelper::removeDirectory($root);
}
