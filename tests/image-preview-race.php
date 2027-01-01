<?php
// The first requests for one preview come together: every answer is the whole picture. Real simultaneous requests to a PHP server, no site, no DB.
// Usage: php image-preview-race.php <vendor> <candidate src of skeeks/cms> [rounds]
if (PHP_SAPI === 'cli-server') {
    $root = getenv('SX_ROOT');
    $vendor = getenv('SX_VENDOR');
    define('YII_DEBUG', true);
    require $vendor . '/autoload.php';
    require $vendor . '/yiisoft/yii2/Yii.php';
    require getenv('SX_SRC') . '/components/imaging/Filter.php';
    require getenv('SX_SRC') . '/controllers/ImagePreviewController.php';
    $app = new yii\web\Application([
        'id' => 'preview-race', 'basePath' => $root, 'vendorPath' => $vendor, 'extensions' => [], 'bootstrap' => [],
        'controllerMap' => ['image-preview' => skeeks\cms\controllers\ImagePreviewController::class],
        'catchAll' => ['image-preview/process'],
        'components' => [
            'request' => ['class' => yii\web\Request::class, 'cookieValidationKey' => 'test', 'scriptFile' => $root . '/web/index.php', 'scriptUrl' => '/index.php'],
            'imaging' => ['class' => skeeks\cms\components\Imaging::class],
            'seo' => new class extends yii\base\Component { public $img_preview_quality = 90; },
            'log' => ['targets' => []],
        ],
    ]);
    Yii::setAlias('@webroot', $root . '/web');
    // All requests of a round start together.
    $_SERVER['HTTP_X_AT'] and time_sleep_until(max((float)$_SERVER['HTTP_X_AT'], microtime(true) + 0.0001));
    $app->run();
    exit;
}

[, $vendor, $src] = $argv;
$rounds = (int)($argv[3] ?? 8);
require $vendor . '/autoload.php';
require $vendor . '/yiisoft/yii2/Yii.php';
$app = new yii\console\Application(['id' => 'race', 'basePath' => __DIR__, 'vendorPath' => $vendor, 'extensions' => [], 'components' => ['imaging' => ['class' => skeeks\cms\components\Imaging::class],
    'seo' => new class extends yii\base\Component { public $img_preview_quality = 90; public $is_webp = 1; }]]);
$filterClass = skeeks\cms\components\imaging\filters\Thumbnail::class;
$root = sys_get_temp_dir() . '/skeeks-race-' . bin2hex(random_bytes(6));
mkdir($root . '/web/uploads', 0700, true);
$picture = imagecreatetruecolor(1400, 1000);
mt_srand(7);
for ($i = 0; $i < 9000; $i++) {
    imagefilledrectangle($picture, $x = mt_rand(0, 1399), $y = mt_rand(0, 999), $x + mt_rand(2, 30), $y + mt_rand(2, 30), mt_rand(0, 0xFFFFFF));
}
imagejpeg($picture, $root . '/source.jpg', 92);

$workers = 8;
$port = 20000 + random_int(0, 20000);
$server = proc_open([PHP_BINARY, '-d', 'short_open_tag=1', '-d', 'memory_limit=512M', '-d', 'display_errors=0', '-S', '127.0.0.1:' . $port, '-t', $root . '/web', __FILE__],
    [['file', '/dev/null', 'r'], ['file', $root . '/server.log', 'w'], ['file', $root . '/server.log', 'a']], $pipes, null,
    ['PHP_CLI_SERVER_WORKERS' => $workers, 'SX_ROOT' => $root, 'SX_VENDOR' => realpath($vendor), 'SX_SRC' => realpath($src)] + getenv());
$faults = [];
$checks = 0;
$check = function ($condition, $message) use (&$faults, &$checks) {
    $checks++;
    $condition or $faults[$message] = ($faults[$message] ?? 0) + 1;
};
/** @return array[] [code, type, body] of every address, asked at the same moment; $watch is called all the time while they run */
$ask = function (array $urls, ?callable $watch = null) use ($port) {
    $multi = curl_multi_init();
    $at = microtime(true) + 0.05;
    $handles = [];
    foreach ($urls as $url) {
        $handles[] = $c = curl_init('http://127.0.0.1:' . $port . $url);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FRESH_CONNECT => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['X-At: ' . $at]]);
        curl_multi_add_handle($multi, $c);
    }
    do {
        curl_multi_exec($multi, $running);
        $watch and $watch();
        $running and curl_multi_select($multi, 0.0005);
    } while ($running);
    return array_map(fn ($c) => [curl_getinfo($c, CURLINFO_HTTP_CODE), curl_getinfo($c, CURLINFO_CONTENT_TYPE), (string)curl_multi_getcontent($c)], $handles);
};
$files = fn () => iterator_to_array(new CallbackFilterIterator(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/web', FilesystemIterator::SKIP_DOTS)), fn ($f) => !$f->isDir()), false);
try {
    for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(50000);
    }
    $expected = [];
    foreach (['name' => 'sofa', 'without a name' => ''] as $kind => $name) {
        foreach ([true, false] as $webp) {
            for ($n = 0; $n < $rounds; $n++) {
                $id = "$kind-" . (int)$webp . "-$n";
                copy($root . '/source.jpg', $root . '/web/uploads/p' . md5($id) . '.jpg');
                $url = $app->imaging->thumbnailUrlOnRequest('/uploads/p' . md5($id) . '.jpg', new $filterClass(['w' => 900, 'h' => 0]), $name, $webp);
                $file = $root . '/web' . parse_url($url, PHP_URL_PATH);
                // What a web server would give to a visitor who came in the middle: the file the moment it is there.
                $seen = [];
                $answers = $ask(array_fill(0, $workers - 1, $url), function () use ($file, &$seen) {
                    $now = @file_get_contents($file);
                    $now === false or $seen[md5($now)] = strlen($now);
                });
                $good = (string)@file_get_contents($file);
                $expected[(int)$webp] ??= md5($good);
                $check(md5($good) === $expected[(int)$webp] && getimagesizefromstring($good), "$kind: the picture left on the disk is broken");
                foreach ($answers as [$code, $type, $body]) {
                    $check($code === 200, "$kind: answer $code");
                    $code === 200 and $check($body === $good && $type === ($webp ? 'image/webp' : 'image/jpeg'), "$kind: the answer is not the whole picture");
                }
                foreach ($seen as $hash => $length) {
                    $check($hash === md5($good), "$kind: a visitor could read an unfinished file");
                }
            }
        }
    }
    foreach ($files() as $f) {
        $check(!preg_match('~sx-file-~', $f->getFilename()), 'a temporary file is left');
    }

    // Other failures are failures as before, and nothing is left after them.
    $one = function (string $id, string $name, callable $spoil) use ($root, $app, $filterClass, $ask) {
        copy($root . '/source.jpg', $root . "/web/uploads/$id.jpg");
        $url = $app->imaging->thumbnailUrlOnRequest("/uploads/$id.jpg", new $filterClass(['w' => 90, 'h' => 0]), $name, true);
        $spoil($root . "/web/uploads/$id.jpg", $root . '/web' . parse_url($url, PHP_URL_PATH));
        return $ask([$url])[0];
    };
    $r = $one('broken', 'x', fn ($source) => file_put_contents($source, 'not a picture'));
    $check($r[0] === 500, 'broken source: ' . $r[0]);
    $r = $one('busy', 'x', fn ($source, $file) => file_put_contents(substr($source, 0, -4), 'a file instead of a folder'));
    $check($r[0] === 500, 'the folder cannot be made: ' . $r[0]);
    $r = $one('place', 'x', function ($source, $file) { mkdir($file, 0700, true); });
    $check($r[0] === 500, 'a folder instead of the link: ' . $r[0]);
    $r = $one('link', 'x', function ($source, $file) { mkdir(dirname($file), 0700, true); symlink('nowhere.webp', $file); });
    $check($r[0] === 200, 'a link to nowhere: ' . $r[0]);
    $r = $one('target', 'x', function ($source, $file) { mkdir(dirname($file) . '/sx-file.webp', 0700, true); });
    $check($r[0] === 500, 'a folder instead of the picture: ' . $r[0]);
    $r = $one('gone', 'x', fn ($source) => unlink($source));
    $check($r[0] === 404, 'no source: ' . $r[0]);
    $check(count(array_filter($files(), fn ($f) => str_contains($f->getFilename(), 'sx-file-'))) === 0, 'a temporary file is left after a failure');
    // The second request for a ready preview works too.
    $r = $one('again', 'x', fn () => null);
    $again = $one('again', 'x', fn () => null);
    $check($r[0] === 200 && $again === $r, 'a repeated request: ' . $r[0] . ', ' . $again[0]);
} finally {
    $status = proc_get_status($server);
    // The server with workers is a group of processes of its own children.
    foreach (glob('/proc/[0-9]*/stat') as $stat) {
        preg_match('~^(\d+) \(.*\) \S (\d+)~', (string)@file_get_contents($stat), $m) && (int)$m[2] === $status['pid'] && posix_kill((int)$m[1], 9);
    }
    proc_terminate($server, 9);
    proc_close($server);
    yii\helpers\FileHelper::removeDirectory($root);
}
foreach ($faults as $message => $count) {
    echo "FAIL $message, times: $count\n";
}
echo 'image-preview-race: ' . ($faults ? 'FAIL' : 'OK') . ", $checks checks, PHP " . PHP_VERSION . "\n";
exit($faults ? 1 : 0);
