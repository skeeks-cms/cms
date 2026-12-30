<?php

defined('ROOT_DIR') or define('ROOT_DIR', dirname(__DIR__, 2));
defined('VENDOR_DIR') or define('VENDOR_DIR', ROOT_DIR . '/vendor');
defined('YII_ENV') or define('YII_ENV', 'dev');
defined('YII_DEBUG') or define('YII_DEBUG', true);
defined('ENV') or define('ENV', YII_ENV);
defined('APP_ENV_GLOBAL_FILE') or define('APP_ENV_GLOBAL_FILE', ROOT_DIR . '/global.php');

require_once VENDOR_DIR . '/yiisoft/yii2/Yii.php';
