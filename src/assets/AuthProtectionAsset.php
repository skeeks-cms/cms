<?php

namespace skeeks\cms\assets;

use skeeks\cms\base\AssetBundle;

/**
 * The browser part of auth\AuthCodeGuard; registered with the login widgets by the guard itself.
 */
class AuthProtectionAsset extends AssetBundle
{
    public $sourcePath = '@skeeks/cms/assets/src/auth-protection';

    public $js = [
        'auth-protection.js',
    ];

    public $depends = [
        'yii\web\JqueryAsset',
    ];
}
