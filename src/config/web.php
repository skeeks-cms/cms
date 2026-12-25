<?php
/**
 * Самый базовый конфиг приложения на базе skeeks cms
 * По умолчанию конфигурирование всех базовых используемых компонентов и админки
 *
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010-2014 SkeekS (Sx)
 * @date 31.10.2014
 * @since 1.0.0
 */
$config = [
    'bootstrap' => ['cms', 'upaBackend', 'localFonts', 'impersonation', 'authCodeGuard'],

    'components' => [

        // A short link of a notification for mail and messengers: opens the record in the CRM (controllers\NotifyController).
        'urlManager' => [
            'rules' => [
                '~n/<id:\d+>' => 'cms/notify/open',
            ],
        ],

        'adult' => [
            'class' => \skeeks\cms\components\Adult::class,
        ],

        'errorHandler' => [
            'errorAction' => 'cms/error/error',
        ],

        'user' => [
            'class'           => \skeeks\cms\web\SessionUser::class,
            // "Devices and sessions" for every site; switches itself off until
            // the cms_user_session migration is applied. Enabling it once signs
            // out existing logins: they are not in the session registry.
            'trackSessions'   => true,
            'identityClass'   => 'skeeks\cms\models\CmsUser',
            'enableAutoLogin' => true,
            'loginUrl'        => ['cms/auth/login'],
        ],

        'session' => [

            //Чтобы не разрушался сеанс сессии, после закрытия браузера нужно уставить cookie
            'timeout'      => 3600 * 24 * 365,
            'useCookies'   => true,
            'cookieParams' => [
                'httponly' => true,
                'lifetime' => 3600 * 24 * 365,
            ],
        ],

        'assetManager' => [
            'appendTimestamp' => true,

            'bundles' => [
                'yii\web\JqueryAsset' => [
                    'js' => [
                        'jquery.min.js',
                    ],
                ],

                'yii\bootstrap\BootstrapPluginAsset' => [
                    'js' => [
                        'js/bootstrap.min.js',
                    ],
                ],

                'yii\bootstrap\BootstrapAsset' => [
                    'css' => [
                        'css/bootstrap.min.css',
                    ],
                ],
            ],
        ],

        'view' => [
            'class' => '\skeeks\cms\web\View',
            /*'themes' => [
                "id" => [
                    'class' => \skeeks\cms\base\Theme::class
                ],
            ]*/
        ],

        'breadcrumbs' => [
            'class' => '\skeeks\cms\components\Breadcrumbs',
        ],

        // Protection of login codes (SMS, calls, email): the browser check, limits, attempts.
        'authCodeGuard' => [
            'class' => \skeeks\cms\auth\AuthCodeGuard::class,
        ],

        // Link preview card (og:image 1200x630) for pages without their own picture; the site sets its style here.
        'ogImage' => [
            'class' => \skeeks\cms\components\OgImage::class,
        ],

        'upaBackend' => [
            'id'    => 'upaBackend',
            'class' => \skeeks\cms\components\UpaBackendComponent::class,
            'menu' => [
                'data' => [
                    'personal' => [
                        'name' => ['skeeks/cms', 'Мой профиль'],
                        'url'  => ['/cms/upa-personal/view'],
                        'icon' => 'far fa-user',
                    ],
                    'work' => [
                        'name'     => 'Кабинет сотрудника',
                        'url'      => ['/admin/admin-index'],
                        'icon'     => 'fas fa-tachometer-alt',
                        'priority' => 10,
                        'visible'  => function ($item) {
                            return \Yii::$app->user->can(\skeeks\cms\rbac\CmsManager::PERMISSION_ADMIN_ACCESS);
                        },
                    ],
                    'profile' =>
                    [
                        'priority' => 9999,
                        'name' => 'Личные данные',
                        'url'  => ['/cms/upa-personal/update'],

                        'items' => [
                            [
                                'name' => 'Личные данные',
                                'url'  => ['/cms/upa-personal/update'],
                            ],
                            [
                                'name' => 'Смена пароля',
                                'url'  => ['/cms/upa-personal/password'],
                            ],
                            [
                                'name' => 'Устройства и сеансы',
                                'url' => ['/cms/upa-personal/devices'],
                                'visible' => static function () {
                                    return \Yii::$app->user instanceof \skeeks\cms\web\SessionUser
                                        && \Yii::$app->user->trackSessions;
                                },
                            ],
                        ],

                    ],
                ],
            ],
        ],
    ],


    'modules' => [
        'datecontrol' => [
            'class' => 'skeeks\cms\modules\datecontrol\Module',
        ],
    ],
];

return $config;
