<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link https://skeeks.com/
 * @copyright (c) 2010 SkeekS
 * @date 06.11.2017
 */
return [

    'bootstrap' => ['skeeks'],
    'vendorPath' => '@vendor',

    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm' => '@vendor/npm-asset',
    ],

    'components' => [
        'userSessions' => ['class' => \skeeks\cms\components\UserSessions::class],
        // «Войти как пользователь»: one-time links of an administrator, the bar, limits and journal.
        'impersonation' => ['class' => \skeeks\cms\components\Impersonation::class],
        'jobRegistry' => [
            'types' => [
                'cms.flush-cache' => [
                    'type' => 'cms.flush-cache',
                    'title' => 'Очистка кэша',
                    'handler' => \skeeks\cms\jobs\FlushCacheJobHandler::class,
                    'queue' => 'maintenance',
                    'timeout' => 7200,
                    'leaseSeconds' => 120,
                    'maxAttempts' => 1,
                    'idempotent' => false,
                    'overlapPolicy' => 'skip',
                    'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
                    'resourceKey' => static function () { return 'cms:cache'; },
                    'dedupKey' => static function () { return 'cms:flush-cache'; },
                ],
                'cms.cleanup-temporary-files' => [
                    'type' => 'cms.cleanup-temporary-files',
                    'title' => 'Чистка временных файлов',
                    'handler' => \skeeks\cms\jobs\CleanupTemporaryFilesJobHandler::class,
                    'queue' => 'maintenance',
                    'timeout' => 7200,
                    'leaseSeconds' => 120,
                    'maxAttempts' => 1,
                    'idempotent' => false,
                    'overlapPolicy' => 'skip',
                    'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
                    'resourceKey' => static function () { return 'cms:temporary-files'; },
                    'dedupKey' => static function () { return 'cms:cleanup-temporary-files'; },
                ],
                'cms.notify-cleanup' => [
                    'type' => 'cms.notify-cleanup',
                    'title' => 'Чистка прочитанных уведомлений',
                    'handler' => \skeeks\cms\jobs\NotifyCleanupJobHandler::class,
                    'queue' => 'maintenance',
                    'timeout' => 600,
                    'leaseSeconds' => 120,
                    'maxAttempts' => 1,
                    'idempotent' => true,
                    'overlapPolicy' => 'skip',
                    'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
                    'resourceKey' => static function () { return 'cms:notify-cleanup'; },
                    'dedupKey' => static function () { return 'cms:notify-cleanup'; },
                ],
                // The history of texts of sections, records and themes (revision\Revisions).
                'cms.revision-cleanup' => [
                    'type' => 'cms.revision-cleanup',
                    'title' => 'Чистка истории текстов сайта',
                    'handler' => \skeeks\cms\jobs\RevisionCleanupJobHandler::class,
                    'queue' => 'maintenance',
                    'timeout' => 600,
                    'leaseSeconds' => 120,
                    'maxAttempts' => 1,
                    'idempotent' => true,
                    'overlapPolicy' => 'skip',
                    'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
                    'resourceKey' => static function () { return 'cms:revision-cleanup'; },
                    'dedupKey' => static function () { return 'cms:revision-cleanup'; },
                ],
                // Tasks: reminders whose time came go as notifications (the agent cms/task/remind, TaskReminders).
                'cms.task-remind' => [
                    'type' => 'cms.task-remind',
                    'title' => 'Задачи: отправить напоминания',
                    'handler' => \skeeks\cms\jobs\TaskRemindJobHandler::class,
                    'queue' => 'maintenance',
                    'timeout' => 120,
                    'leaseSeconds' => 60,
                    'maxAttempts' => 1,
                    'idempotent' => true,
                    'overlapPolicy' => 'skip',
                    'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
                    'resourceKey' => static function () { return 'cms:task-remind'; },
                    'dedupKey' => static function () { return 'cms:task-remind'; },
                ],
                // П2д: the daily recalculation of the client protection (the agent cms/crm/protection).
                'cms.crm-protection' => [
                    'type' => 'cms.crm-protection',
                    'title' => 'Защита клиентов: снять истёкшую',
                    'handler' => \skeeks\cms\jobs\CrmProtectionJobHandler::class,
                    'queue' => 'maintenance',
                    'timeout' => 1800,
                    'leaseSeconds' => 120,
                    'maxAttempts' => 3,
                    'idempotent' => true,
                    'overlapPolicy' => 'skip',
                    'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
                    'resourceKey' => static function () { return 'cms:crm-protection'; },
                    'dedupKey' => static function () { return 'cms:crm-protection'; },
                ],
                // Договоры (Д1-2): auto-prolongation, the end after a refusal, reminders (the agent cms/contract/daily).
                'cms.contract-daily' => [
                    'type' => 'cms.contract-daily',
                    'title' => 'Договоры: продление и напоминания',
                    'handler' => \skeeks\cms\jobs\ContractDailyJobHandler::class,
                    'queue' => 'maintenance',
                    'timeout' => 1800,
                    'leaseSeconds' => 120,
                    'maxAttempts' => 3,
                    'idempotent' => true,
                    'overlapPolicy' => 'skip',
                    'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
                    'resourceKey' => static function () { return 'cms:contract-daily'; },
                    'dedupKey' => static function () { return 'cms:contract-daily'; },
                ],
                // Договоры (Д2-2): the file of a contract from a template (contract\template\ContractGenerator::request()).
                // One run per contract; a request made during a run keeps one waiting run beside it.
                'cms.contract-generate' => [
                    'type' => 'cms.contract-generate',
                    'title' => 'Договоры: файл по шаблону',
                    'handler' => \skeeks\cms\jobs\ContractGenerateJobHandler::class,
                    'queue' => 'default',
                    'visibility' => 'transient',
                    'timeout' => 300,
                    'leaseSeconds' => 60,
                    'maxAttempts' => 1,
                    'idempotent' => true,
                    'overlapPolicy' => 'coalesce',
                    'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
                    'resourceKey' => static function (array $payload) { return 'cms:contract-generate:'.(int) ($payload['contract_id'] ?? 0); },
                    'dedupKey' => static function (array $payload) { return 'cms:contract-generate:'.(int) ($payload['contract_id'] ?? 0); },
                ],
                // Local copy of Google fonts (components\LocalFonts): queued by a page that has no copy yet.
                'cms.local-fonts' => [
                    'type' => 'cms.local-fonts',
                    'title' => 'Скачать шрифты Google на сайт',
                    'handler' => \skeeks\cms\jobs\LocalFontsJobHandler::class,
                    'queue' => 'maintenance',
                    'visibility' => 'transient',
                    'timeout' => 120,
                    'leaseSeconds' => 60,
                    'maxAttempts' => 2,
                    'idempotent' => true,
                    'overlapPolicy' => 'skip',
                    'permission' => \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS,
                    // Key = URL + copies directory: the same fonts on two sites are two jobs.
                    'resourceKey' => static function (array $payload) { return 'cms:local-fonts:'.md5((string) ($payload['url'] ?? '').'|'.(string) ($payload['dir'] ?? '')); },
                    'dedupKey' => static function (array $payload) { return 'cms:local-fonts:'.md5((string) ($payload['url'] ?? '').'|'.(string) ($payload['dir'] ?? '')); },
                ],
            ],
        ],

        'cache' => [
            'class' => 'yii\caching\FileCache',
        ],

        'cms' => [
            'class' => '\skeeks\cms\components\Cms',
        ],

        'storage' => [
            'class' => 'skeeks\cms\components\Storage',
            'components' => [
                'local' => [
                    'class' => 'skeeks\cms\components\storage\ClusterLocal',
                    'priority' => 100,
                ],
            ],
        ],

        'skeeks' => [
            'class' => '\skeeks\cms\Skeeks',
        ],

        //"Сделка как услуга": access of client people to deals, access areas and deal resources.
        'dealAccess' => [
            'class' => \skeeks\cms\deal\DealAccess::class,
        ],

        //Employee rights in the CRM (who sorts, works on, assigns a deal; what of a client is visible).
        'crmAccess' => [
            'class' => \skeeks\cms\crm\CrmAccess::class,
        ],

        //An incoming letter, call or chat message and the deal of the client (packages add their kinds to `attachers`).
        'crmInbound' => [
            'class' => \skeeks\cms\crm\CrmInbound::class,
            'attachers' => [
                'call' => \skeeks\cms\crm\CrmInboundCallAttacher::class,
            ],
        ],

        //The one duplicate check of companies, people and deals (publicMailDomains, legalForms).
        'crmMatcher' => [
            'class' => \skeeks\cms\crm\CrmMatcher::class,
        ],

        //Settings of the site CRM: «Повторы клиентов» (strict / free).
        'crmSettings' => [
            'class' => \skeeks\cms\crm\CrmSettings::class,
        ],

        //Notifications of employees and clients: kinds of events, categories, channels, personal settings.
        'notifications' => [
            'class' => \skeeks\cms\notify\Notifications::class,
        ],

        // The history of the texts of sections and records, of the header, footer and CSS of a theme: limits are its properties.
        'siteRevisions' => [
            'class' => \skeeks\cms\revision\Revisions::class,
        ],

        'legal' => [
            'class' => \skeeks\cms\components\LegalComponent::class,
        ],

        // Google fonts from the site itself. Defined here so the cms-job worker (console) uses the same settings;
        // bootstrapped only in web (config/web.php).
        'localFonts' => [
            'class' => \skeeks\cms\components\LocalFonts::class,
        ],

        'imaging' => [
            'class' => '\skeeks\cms\components\Imaging',
        ],

        'console' => [
            'class' => 'skeeks\cms\components\ConsoleComponent',
        ],

        'i18n' => [
            'translations' => [
                'skeeks/cms' => [
                    'class' => 'yii\i18n\PhpMessageSource',
                    'basePath' => '@skeeks/cms/messages',
                    'fileMap' => [
                        'skeeks/cms' => 'main.php',
                    ],
                ],

                'skeeks/cms/user' => [
                    'class' => 'yii\i18n\PhpMessageSource',
                    'basePath' => '@skeeks/cms/messages',
                    'fileMap' => [
                        'skeeks/cms/user' => 'user.php',
                    ],
                ],
            ],
        ],

        'urlManager' => [
            'class' => 'yii\web\UrlManager',
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'suffix' => '',
            'normalizer' => [
                'class' => 'yii\web\UrlNormalizer',
                'collapseSlashes' => true,
                'normalizeTrailingSlash' => true,
                'action' => \yii\web\UrlNormalizer::ACTION_REDIRECT_PERMANENT,
            ],
            /*'rules' => [
                'u' => 'cms/user/index',
                'u/<username>' => 'cms/user/view',
                'u/<username>/<action>' => 'cms/user/<action>',

                '~<_a:(login|logout|register|forget|reset-password|approve-email)>' => 'cms/auth/<_a>',

                'skeeks-cms' => 'cms/cms/index',
                'skeeks-cms/<action>' => 'cms/cms/<action>',

                'favicon.<extension:\w+>' => '/cms/favicon/on-request',

                "image-preview" => ["class" => 'skeeks\cms\components\urlRules\UrlRuleImagePreview'],
                "storage-file" => ["class" => 'skeeks\cms\components\urlRules\UrlRuleStorageFile'],

                [
                    'class' => \skeeks\cms\components\urlRules\UrlRuleSavedFilter::class
                ],
            ],*/
        ],

        'cmsAgent' => [
            'commands' => [

                'cms/cache/flush-all' => [
                    'jobType' => 'cms.flush-cache',
                    'class' => \skeeks\cms\agent\CmsAgent::class,
                    'name' => ['skeeks/cms', 'Clearing the cache'],
                    'interval' => 3600 * 24,
                ],

                'ajaxfileupload/cleanup' => [
                    'jobType' => 'cms.cleanup-temporary-files',
                    'class' => \skeeks\cms\agent\CmsAgent::class,
                    'name' => ['skeeks/cms', 'Cleaning temporarily downloaded files'],
                    'interval' => 3600 * 24,
                ],

                // П2д: the protection of clients whose payment or service expired.
                'cms/crm/protection' => [
                    'jobType' => 'cms.crm-protection',
                    'class' => \skeeks\cms\agent\CmsAgent::class,
                    'name' => 'Защита клиентов: снять истёкшую',
                    'interval' => 3600 * 24,
                ],

                // Договоры (Д1-2): a cms-job schedule, as the agents above. Without the `jobs` component cms-agent
                // refuses a schedule with a jobType and never runs its name as a command; such an installation
                // starts `php yii cms/contract/daily` by its own cron entry.
                'cms/contract/daily' => [
                    'jobType' => 'cms.contract-daily',
                    'class' => \skeeks\cms\agent\CmsAgent::class,
                    'name' => 'Договоры: продление и напоминания',
                    'interval' => 3600 * 24,
                ],

                'cms/task/remind' => [
                    'jobType' => 'cms.task-remind',
                    'class' => \skeeks\cms\agent\CmsAgent::class,
                    'name' => 'Задачи: отправить напоминания',
                    'interval' => 60,
                ],

                'cms/notify/cleanup' => [
                    'jobType' => 'cms.notify-cleanup',
                    'class' => \skeeks\cms\agent\CmsAgent::class,
                    'name' => ['skeeks/cms', 'Чистка прочитанных уведомлений'],
                    'interval' => 3600 * 24,
                ],

                'cms/revision/cleanup' => [
                    'jobType' => 'cms.revision-cleanup',
                    'class' => \skeeks\cms\agent\CmsAgent::class,
                    'name' => ['skeeks/cms', 'Чистка истории текстов сайта'],
                    'interval' => 3600 * 24,
                ],

                /*'cms/utils/update-content-element-codes' => [
                    'class' => \skeeks\cms\agent\CmsAgent::class,
                    'name' => ['skeeks/cms', 'Обновляет url для элементов'],
                    'interval' => 3600 * 24 * 7,
                ],*/

            ],
        ],

        'authManager' => [
            'config' => require __DIR__ . '/_permissions.php'
        ],
    ],

    'modules' => [

        'cms' => [
            'class' => '\skeeks\cms\Module',
        ],

        'ajaxfileupload' => [
            'class' => '\skeeks\yii2\ajaxfileupload\AjaxFileUploadModule',
        ],
    ],
];
