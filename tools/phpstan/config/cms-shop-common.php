<?php
/**
 * The config of skeeks/cms-shop reads $params, which yiisoft/config passes to every config file, and PHPStan does not.
 */
$params = [];

return require __DIR__ . '/../../../vendor/skeeks/cms-shop/src/config/common.php';
