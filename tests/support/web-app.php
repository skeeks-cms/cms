<?php
/** The web application of a local stand for a test: no session, errors as exceptions, nothing leaves the stand. */
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
defined('YII_ENV') || define('YII_ENV', 'dev');
defined('YII_DEBUG') || define('YII_DEBUG', true);
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';

return (static function () {
    $config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
    $c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
    $c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
    $c['components']['request']['scriptUrl'] = '/index.php';
    $c['components']['request']['hostInfo'] = 'http://localhost';
    $c['components']['user']['enableSession'] = false;
    $c['components']['notifications']['channels'] = ['push' => null, 'messengers' => null, 'email' => null];
    unset($c['components']['notifications']['on created']);
    // Plain errors, those of the start as well: the page of an error says nothing in a console.
    $say = static function (Throwable $e) {
        fwrite(STDERR, get_class($e).': '.$e->getMessage().' in '.$e->getFile().':'.$e->getLine()."\n".$e->getTraceAsString()."\n");
        exit(1);
    };
    try {
        new yii\web\Application($c);
    } catch (Throwable $e) {
        $say($e);
    }
    Yii::$app->errorHandler->unregister();
    set_exception_handler($say);
})();
