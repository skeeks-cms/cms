<?php
/**
 * @author Semenov Alexander <semenov@skeeks.com>
 * @link http://skeeks.com/
 * @copyright 2010 SkeekS (СкикС)
 * @date 12.03.2015
 */

/**
 * Меню контента
 * @return array
 */
function contentMenu()
{
    $result = [];

    if ($contentTypes = \skeeks\cms\models\CmsContentType::find()->orderBy("priority ASC")->all()) {
        /**
         * @var $contentType \skeeks\cms\models\CmsContentType
         */
        foreach ($contentTypes as $contentType) {
            $itemData = [
                'code'  => "content-block-".$contentType->id,
                'label' => $contentType->name,
                "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/content.svg'],
            ];

            $contents = $contentType->getCmsContents()->andWhere(['is_visible' => 1])->all();

            if ($contents) {
                foreach ($contents as $content) {
                    $itemData['items'][] = [
                        'label'          => $content->name,
                        'url'            => ["cms/admin-cms-content-element", "content_id" => $content->id],
                        "activeCallback" => function ($adminMenuItem) use ($content) {
                            return (bool)($content->id == \Yii::$app->request->get("content_id") && \Yii::$app->controller->uniqueId == 'cms/admin-cms-content-element');
                        },

                        "accessCallback" => function ($adminMenuItem) use ($content) {

                            $permissionNames = "cms/admin-cms-content-element__".$content->id;
                            foreach ([$permissionNames] as $permissionName) {
                                if ($permission = \Yii::$app->authManager->getPermission($permissionName)) {
                                    if (!\Yii::$app->user->can($permission->name)) {
                                        return false;
                                    }
                                }
                            }

                            return true;
                        },

                    ];
                }
            }

            if (isset($itemData['items'])) {
                $result[] = $itemData;
            }
        }
    }

    $contents = \skeeks\cms\models\CmsContent::find()->andWhere(['content_type' => null])->andWhere(['is_visible' => 1])->orderBy('priority')->all();
    if ($contents) {
        foreach ($contents as $content)
        {
            $result[] = [
                'label'          => $content->name,
                'url'            => ["cms/admin-cms-content-element", "content_id" => $content->id],
                "activeCallback" => function ($adminMenuItem) use ($content) {
                    return (bool)($content->id == \Yii::$app->request->get("content_id") && \Yii::$app->controller->uniqueId == 'cms/admin-cms-content-element');
                },

                "accessCallback" => function ($adminMenuItem) use ($content) {

                    $permissionNames = "cms/admin-cms-content-element__".$content->id;
                    foreach ([$permissionNames] as $permissionName) {
                        if ($permission = \Yii::$app->authManager->getPermission($permissionName)) {
                            if (!\Yii::$app->user->can($permission->name)) {
                                return false;
                            }
                        }
                    }

                    return true;
                },

            ];
        }
    }

    return $result;
}

;


/**
 * Меню контента
 * @return array
 */
function dashboardsMenu()
{
    $result = [];
    $dashboards = \skeeks\cms\models\CmsDashboard::find()->orderBy("priority ASC")->all();
    if (count($dashboards) > 1) {
        /**
         * @var $dashboard \skeeks\cms\models\CmsDashboard
         */
        foreach ($dashboards as $dashboard) {
            $itemData = [
                'label'          => $dashboard->name,
                "img"            => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/dashboard.svg'],
                'url'            => ["admin/admin-index/dashboard", "pk" => $dashboard->id],
                "activeCallback" => function ($adminMenuItem) {
                    return (bool)(\Yii::$app->controller->action->uniqueId == 'admin/admin-index/dashboard' && \yii\helpers\ArrayHelper::getValue($adminMenuItem->urlData,
                            'pk') == \Yii::$app->request->get('pk'));
                },
            ];

            $result[] = $itemData;
        }

        return [
            'dashboard' =>
                [
                    'priority' => 90,
                    'label'    => \Yii::t('skeeks/cms', 'Dashboards'),
                    "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/dashboard.svg'],

                    'items' => $result,
                ],
        ];

    } elseif (count($dashboards) == 1) {
        $dashboard = $dashboards[0];

        return [
            'dashboard' => [
                'priority'       => 90,
                'label'          => $dashboard->name,
                "img"            => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/dashboard.svg'],
                'url'            => ["admin/admin-index/dashboard", "pk" => $dashboard->id],
                "activeCallback" => function ($adminMenuItem) {
                    return (bool)(\Yii::$app->controller->action->uniqueId == 'admin/admin-index/dashboard' && \yii\helpers\ArrayHelper::getValue($adminMenuItem->urlData,
                            'pk') == \Yii::$app->request->get('pk'));
                },
            ],
        ];

    } else {
        $result[] = [
            "label" => \Yii::t('skeeks/cms', "Рабочий стол 1"),
            "url"   => ["admin/admin-index"],
            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/dashboard.svg'],
        ];
    }

    return $result;
}

;

/**
 * Меню контента
 * @return array
 */
function contentEditMenu()
{
    $result = [];

    if ($contentTypes = \skeeks\cms\models\CmsContentType::find()->orderBy("priority ASC")->all()) {
        /**
         * @var $contentType \skeeks\cms\models\CmsContentType
         */
        foreach ($contentTypes as $contentType) {
            $itemData = [
                'code'           => "content-block-edit-".$contentType->id,
                'url'            => ["/cms/admin-cms-content-type/update", "pk" => $contentType->id],
                'label'          => $contentType->name,
                "img"            => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/content.svg'],
                "activeCallback" => function ($adminMenuItem) {
                    return (bool)(\Yii::$app->controller->action->uniqueId == 'cms/admin-cms-content-type/update' && \yii\helpers\ArrayHelper::getValue($adminMenuItem->urlData,
                            'pk') == \Yii::$app->request->get('pk'));
                },
            ];

            if ($contents = $contentType->cmsContents) {
                foreach ($contents as $content) {
                    $itemData['items'][] =
                        [
                            'label'          => $content->name,
                            'url'            => ["cms/admin-cms-content/update", "pk" => $content->id],
                            "activeCallback" => function ($adminMenuItem) {
                                return (bool)(\Yii::$app->controller->action->uniqueId == 'cms/admin-cms-content/update' && \yii\helpers\ArrayHelper::getValue($adminMenuItem->urlData,
                                        'pk') == \Yii::$app->request->get('pk'));
                            },
                        ];
                }
            }


            $result[] = $itemData;
        }
    }

    return $result;
}

;

function componentsMenu()
{
    $result = [];

    if (\Yii::$app instanceof \yii\console\Application) {
        return $result;
    }

    foreach (\Yii::$app->getComponents(true) as $id => $data) {
        try {
            $loadedComponent = \Yii::$app->get($id);
            if ($loadedComponent instanceof \skeeks\cms\base\Component) {
                $result[] = [
                    'label'          => $loadedComponent->descriptor->name,
                    'url'            => ["cms/admin-settings", "component" => $loadedComponent->className()],
                    "activeCallback" => function ($adminMenuItem) {
                        return (bool)(\Yii::$app->request->getUrl() == $adminMenuItem->getUrl());
                    },
                ];
            }
        } catch (\Exception $e) {

        }

    }

    return $result;
}

return array_merge(dashboardsMenu(), [
    /*'dashboard' =>
        [
            'priority' => 90,
            'label'    => \Yii::t('skeeks/cms', 'Dashboards'),
            "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/dashboard.png'],

            'items' => dashboardsMenu(),
        ],*/





    'content' =>
        [
            'priority' => 180,
            'label'    => \Yii::t('skeeks/cms', 'Сайт'),
            "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/sections.svg'],
            "url"      => ["cms/admin-tree"],

            'items' => array_merge([

                'tree' => [
                    "label"    => \Yii::t('skeeks/cms', "Разделы сайта"),
                    "url"      => ["cms/admin-tree"],
                    "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/sections.svg'],
                ],

                /*[
                    "label" => \Yii::t('skeeks/cms', "Sections"),
                    "url"   => ["cms/admin-tree"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/sections.png'],
                ],*/

                /*[
                    "label" => \Yii::t('skeeks/cms', "File manager"),
                    "url"   => ["cms/admin-file-manager"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/folder.png'],
                ],*/



                [
                    "label" => \Yii::t('skeeks/cms', "Сохраненные фильтры"),
                    "url"   => ["cms/admin-cms-saved-filter"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/filter.svg'],
                ],

                [
                    "label" => \Yii::t('skeeks/cms', "Вопрос/Ответ"),
                    "url"   => ["cms/admin-cms-faq"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/faq.svg'],
                ],


            ], contentMenu()),
        ],

    'file-storage' => [
        'priority' => 2000,
        "label" => \Yii::t('skeeks/cms', "Файловое хранилище"),
        "url"   => ["cms/admin-storage-files"],
        "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/storage.svg'],
    ],

    //«Услуги»: services of clients (CmsDeal) first, then resources that packages add
    //to the same group key ('project': cms-hosting, project menus) with the default priority.
    'project' => [
        'label'    => \Yii::t('skeeks/cms', 'Услуги'),
        'priority' => 200,
        "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/deal.svg'],
        'items' => [
            [
                'label'    => \Yii::t('skeeks/cms', 'Услуги клиентов'),
                'priority' => 10,
                "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/deal.svg'],
                "url"      => ["cms/admin-cms-deal"],
            ],
        ],
    ],

    'crm' => [
        'label'    => \Yii::t('skeeks/cms', 'Клиенты и сделки'),
        'priority' => 190,
        "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/users.svg'],
        "url"      => ["cms/admin-cms-lead"],
        'items' => [
            [
                'label'    => \Yii::t('skeeks/cms', 'Компании'),
                'priority' => 110,
                "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/company.svg'],
                "url"      => ["cms/admin-cms-company"],
            ],

            [
                'label'    => \Yii::t('skeeks/cms', 'Клиенты'),
                'priority' => 120,
                "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/users.svg'],
                "url"      => ["cms/admin-user"],

                /*'items' => [
                    [
                        "label"    => \Yii::t('skeeks/cms', "Users"),
                        "url"      => ["cms/admin-user"],
                        "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/user.png'],
                        'priority' => 0,
                    ],
                ],*/
            ],
            // The journal of the access to clients; the counter — requests waiting for my decision
            // (the default tab «Ждут моего решения» opens).
            [
                'label'          => 'Доступы',
                'priority'       => 190,
                "img"            => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/access-request.svg'],
                "url"            => ["cms/admin-cms-crm-access-log"],
                'accessCallback' => static fn() => \skeeks\cms\crm\CrmAccessLog::ready() && \skeeks\cms\crm\CrmAccess::mainReady(),
                'badge'          => static fn() => \skeeks\cms\crm\CrmAccess::instance()->pendingRequestsCount((int)\Yii::$app->user->id),
            ],
            [
                'label'    => \Yii::t('skeeks/cms', 'Сделки'),
                'priority' => 100,
                "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/users.svg'],
                "url"      => ["cms/admin-cms-lead"],
            ],
            [
                'label'    => \Yii::t('skeeks/cms', 'Счета'),
                'priority' => 130,
                "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/bill.svg'],
                "url"      => ["cms/admin-cms-bill"],
            ],
            // Договоры (Д1): between the bills and the documents; shown once the tables exist.
            [
                'label'          => 'Договоры',
                'priority'       => 140,
                "img"            => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/bill.svg'],
                "url"            => ["cms/admin-cms-contract"],
                'accessCallback' => static fn() => \skeeks\cms\models\CmsContract::ready(),
            ],
            [
                'label'    => \Yii::t('skeeks/cms', 'Документы'),
                'priority' => 150,
                "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/bill.svg'],
                "url"      => ["cms/admin-cms-document"],
            ],

            [
                "label" => \Yii::t('skeeks/cms', 'Реквизиты'),
                'priority' => 160,
                "url"   => ["/cms/admin-cms-contractor"],
                "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/contractor.svg'],
            ],
        ]
    ],



    'task' => [
        'label'    => \Yii::t('skeeks/cms', 'Задачи'),
        'priority' => 190,
        "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/task.svg'],
        "url"      => ["cms/admin-cms-task"],
        'items' => [
            [
                'label'    => \Yii::t('skeeks/cms', 'Задачи'),
                'priority' => 190,
                "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/task.svg'],
                "url"      => ["cms/admin-cms-task"],
            ],

            [
                'label'    => \Yii::t('skeeks/cms', 'Проекты'),
                'priority' => 190,
                "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/project.svg'],
                "url"      => ["cms/admin-cms-project"],
            ],


        ]
    ],

    'settings' => [
        'priority' => 300,
        'label'    => \Yii::t('skeeks/cms', 'Settings'),
        "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/settings.svg'],

        'items' =>
            [
                'siteinfo' => [
                    //'priority' => 290,
                    'label'    => \Yii::t('skeeks/cms', 'Моя компания'),
                    "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/company.svg'],

                    'items' => [
                        [
                            'label' => 'Общая',
                            'url'   => ['cms/admin-cms-site-info'],
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/info.svg'],
                        ],
                        [
                            'label' => 'Шаблоны документов',
                            'url'   => ['cms/admin-cms-document-template'],
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/task.svg'],
                        ],
                        [
                            'label' => 'Телефоны',
                            'url'   => ['cms/admin-cms-site-phone'],
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/phone.svg'],
                        ],
                        [
                            'label' => 'Email-ы',
                            'url'   => ['cms/admin-cms-site-email'],
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/sms.svg'],
                        ],
                        [
                            'label' => 'Адреса',
                            'url'   => ['cms/admin-cms-site-address'],
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/company.svg'],
                        ],
                        [
                            'label' => 'Социальные сети',
                            'url'   => ['cms/admin-cms-site-social'],
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/users.svg'],
                        ],
                        [
                            'label' => 'Структура',
                            /*"img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/users_clients_group.png'],*/
                            'url'   => ['cms/admin-cms-department'],
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/sections.svg'],
                        ],
                        [
                            'label' => 'Сотрудники',
                            "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/users.svg'],
                            'url'   => ['cms/admin-worker'],
                        ],
                        [
                            "label" => \Yii::t('skeeks/cms', 'Реквизиты'),
                            "url"   => ["/cms/admin-cms-contractor-our"],
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/contractor.svg'],
                        ],
                        [
                            'label' => 'Домены',
                            'url'   => ['cms/admin-cms-site-domain'],
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/storage.svg'],
                        ],
                    ],
                ],

                'list' => [
                    //'priority' => 290,
                    'label'    => \Yii::t('skeeks/cms', 'Справочники'),
                    "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/directory.svg'],

                    'items' => [
[
                        "name"  => ['skeeks/measure', 'Страны'],
                            "url"   => ["cms/admin-cms-country"],
                            "image" => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/country.svg'],
                        ],

                        [
                            "label" => \Yii::t('skeeks/cms', "Languages"),
                            "url"   => ["cms/admin-cms-lang"],
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/language.svg'],
                        ],
                        [
                            "label" => \Yii::t('skeeks/cms', "Типы сделок"),
                            "url"   => ["cms/admin-cms-deal-type"],
                            'priority' => 900,
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/deal.svg'],
                            /*"img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/ru.png'],*/
                        ],
                        [
                            "label" => "Виды договоров",
                            "url"   => ["cms/admin-cms-contract-type"],
                            'priority' => 900,
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/bill.svg'],
                            'accessCallback' => static fn() => \skeeks\cms\models\CmsContract::ready(),
                        ],
                        [
                            "label" => "Шаблоны договоров",
                            "url"   => ["cms/admin-cms-contract-template"],
                            'priority' => 900,
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/bill.svg'],
                            'accessCallback' => static fn() => \skeeks\cms\models\CmsContractTemplate::ready() && \skeeks\cms\models\CmsContractTemplate::canManage(),
                        ],
                        [
                            "label" => "Роли доступа клиентов",
                            "url"   => ["cms/admin-cms-deal-role"],
                            'priority' => 900,
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/users.svg'],
                        ],
                        [
                            "label" => \Yii::t('skeeks/cms', "Статусы компаний"),
                            "url"   => ["cms/admin-cms-company-status"],
                            'priority' => 900,
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/company.svg'],
                            /*"img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/ru.png'],*/
                        ],
                        [
                            // П2б: pipelines with their stages (the stage list is the tab «Этапы» of a pipeline).
                            "label" => "Воронки и этапы сделок",
                            "url"   => ["cms/admin-cms-lead-pipeline"],
                            'priority' => 900,
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/users.svg'],
                        ],
                        [
                            "label" => \Yii::t('skeeks/cms', "Причины отказа по сделкам"),
                            "url"   => ["cms/admin-cms-lead-reject-reason"],
                            'priority' => 900,
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/users.svg'],
                        ],
                        [
                            // «Откуда узнали» (crm\LeadReferrals): the site list the client keeps himself.
                            "label" => "Откуда узнали",
                            "url"   => ["cms/admin-cms-lead-referral"],
                            'priority' => 900,
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/users.svg'],
                        ],
                        [
                            "label" => \Yii::t('skeeks/cms', "Категории компаний"),
                            "url"   => ["cms/admin-cms-company-category"],
                            'priority' => 900,
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/directory.svg'],
                            /*"img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/ru.png'],*/
                        ],
                    ],
                ],


                [
                    "label" => \Yii::t('skeeks/cms', 'Дизайн'),
                    "url"   => ["/cms/admin-cms-theme"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/design.svg'],

                ],




                [
                    "label" => \Yii::t('skeeks/cms', "Components"),
                    "url"   => ["cms/admin-settings"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/component.svg'],
                    /*'items' => componentsMenu(),*/
                ],


                [
                    "label" => \Yii::t('skeeks/cms', "Settings sections"),
                    //"url"       => ["cms/admin-cms-tree-type"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/sections.svg'],
                    "items" =>
                        [
                            [
                                "label" => \Yii::t('skeeks/cms', "Properties"),
                                "url"   => ["cms/admin-cms-tree-type-property"],
                                "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/settings.svg'],
                                //"img"       => ['\skeeks\cms\assets\CmsAsset', 'images/icons/icon.tree.gif'],
                            ],

                            [
                                "label" => \Yii::t('skeeks/cms', "Options"),
                                "url"   => ["cms/admin-cms-tree-type-property-enum"],
                                "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/directory.svg'],
                                //"img"       => ['\skeeks\cms\assets\CmsAsset', 'images/icons/icon.tree.gif'],
                            ],

                            [
                                "label" => \Yii::t('skeeks/cms', "Types"),
                                "url"   => ["cms/admin-cms-tree-type"],
                                "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/sections.svg'],
                            ],
                        ],
                ],

                [
                    "label" => \Yii::t('skeeks/cms', "Content settings"),
                    //"url"   => ["cms/admin-cms-content-type"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/content.svg'],

                    'items' => [
                        [
                            'url'   => ["cms/admin-cms-content"],
                            'label' => \Yii::t('skeeks/cms', "Контент"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/content.svg'],
                        ],

                        [
                            'url'   => ["cms/admin-cms-content-property"],
                            'label' => \Yii::t('skeeks/cms', "Properties"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/settings.svg'],
                        ],
                        [
                            'url'   => ["cms/admin-cms-content-property-enum"],
                            'label' => \Yii::t('skeeks/cms', "Options"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/directory.svg'],
                        ],



                        [
                            'url'   => ["cms/admin-cms-content-type"],
                            'label' => \Yii::t('skeeks/cms', "Группы контента"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/sections.svg'],
                        ],
                    ],
                    //contentEditMenu()
                ],

                [
                    "label" => \Yii::t('skeeks/cms', "SMS"),
                    //"url"   => ["cms/admin-cms-content-type"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/sms.svg'],

                    'items' => [
                        [
                            'url'   => ["/cms/admin-cms-sms-provider"],
                            'label' => \Yii::t('skeeks/cms', "SMS провайдеры"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/component.svg'],
                        ],
                        [
                            'url'   => ["/cms/admin-cms-sms-message"],
                            'label' => \Yii::t('skeeks/cms', "SMS сообщения"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/sms.svg'],
                        ],
                    ],
                    //contentEditMenu()
                ],

                [
                    "label" => \Yii::t('skeeks/cms', "Телефония"),
                    //"url"   => ["cms/admin-cms-content-type"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/phone.svg'],

                    'items' => [
                        [
                            'url'   => ["/cms/admin-cms-telephony-provider"],
                            'label' => \Yii::t('skeeks/cms', "Провайдеры"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/component.svg'],
                        ],

                        [
                            'url'   => ["/cms/admin-cms-telephony-user"],
                            'label' => \Yii::t('skeeks/cms', "Пользователи"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/user.svg'],
                        ],


                        [
                            'url'   => ["/cms/admin-cms-telephony-call"],
                            'label' => \Yii::t('skeeks/cms', "Звонки"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/phone.svg'],
                        ],

                        /*[
                            'url'   => ["/cms/admin-cms-sms-message"],
                            'label' => \Yii::t('skeeks/cms', "SMS сообщения"),
                        ],*/
                    ],
                    //contentEditMenu()
                ],

                [
                    'url'   => ["/cms/admin-auth-protection"],
                    'label' => "Защита входа",
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/call-auth.svg'],
                ],

                [
                    "label" => \Yii::t('skeeks/cms', "Авторизация по звонку"),
                    //"url"   => ["cms/admin-cms-content-type"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/call-auth.svg'],

                    'items' => [
                        [
                            'url'   => ["/cms/admin-cms-callcheck-provider"],
                            'label' => \Yii::t('skeeks/cms', "Провайдеры"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/component.svg'],
                        ],
                        [
                            'url'   => ["/cms/admin-cms-callcheck-message"],
                            'label' => \Yii::t('skeeks/cms', "Дозвоны"),
                            "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/call-auth.svg'],
                        ],
                    ],
                    //contentEditMenu()
                ],


                [
                    "label" => \Yii::t('skeeks/cms', "User settings"),
                    "url"   => ["cms/admin-cms-user-universal-property"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/user.svg'],
                    "items" =>
                        [
                            [
                                "label"    => \Yii::t('skeeks/rbac', 'Roles'),
                                "url"      => ["rbac/admin-role"],
                                "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/role.svg'],
                                'enabled'  => true,
                                'priority' => 500,
                            ],

                            [
                                "label"    => \Yii::t('skeeks/rbac', 'Privileges'),
                                "url"      => ["rbac/admin-permission"],
                                "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/permission.svg'],
                                'enabled'  => true,
                                'priority' => 500,
                            ],

                            [
                                "label" => \Yii::t('skeeks/cms', "User properties"),
                                "url"   => ["cms/admin-cms-user-universal-property"],
                                "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/settings.svg'],
                            ],

                            [
                                "label" => \Yii::t('skeeks/cms', "Options"),
                                "url"   => ["cms/admin-cms-user-universal-property-enum"],
                                "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/directory.svg'],
                            ],

                        ],
                ],



                'clear' => [
                    "label" => \Yii::t('skeeks/cms', "Clearing temporary data"),
                    "url"   => ["cms/admin-clear"],
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/cache-clear.svg'],
                ],

                'activity' => [
                    "label" => "Активность",
                    "url"   => ["cms/admin-cms-log/index"],
                    "accessCallback"   => function() {
                        return \Yii::$app->user->can(\skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS);
                    },
                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/activity.svg'],
                    //"img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/clear.png'],
                ],


            ],
    ],

    /*'sites' => [
        'priority' => 310,
        'label'    => \Yii::t('skeeks/cms', 'Sites'),
        "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/www.png'],
        "url"      => ["/cms/admin-cms-site"],
    ],*/


    'other' =>
        [
            'priority' => 500,
            'label'    => \Yii::t('skeeks/cms', 'Additionally'),
            "img"      => ['\skeeks\cms\assets\CmsAsset', 'images/icons/admin-menu/more.svg'],

            'items' =>
                [

                    /*'dev' => [
                        "label" => \Yii::t('skeeks/cms', "Для разработчика"),
                        "url"   => ["cms/admin-info"],
                        "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/icon.infoblock.png'],
                    ],*/

                    /*[
                        'label'    => \Yii::t('skeeks/cms', 'Instruments'),
                        'priority' => 0,
                        'enabled'  => true,

                        "img" => ['\skeeks\cms\assets\CmsAsset', 'images/icons/tools.png'],

                        'items' =>
                            [
                                [
                                    "label" => \Yii::t('skeeks/cms', "Information"),
                                    "url"   => ["cms/admin-info"],
                                    "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/icon.infoblock.png'],
                                ],
                            ],
                    ],*/
                    /*'clear' => [
                        "label" => \Yii::t('skeeks/cms', "Clearing temporary data"),
                        "url"   => ["cms/admin-clear"],
                        "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/clear.png'],
                    ],*/
                ],
        ],


    /*'sites' => [
        'priority' => 9000,
        "label" => \Yii::t('skeeks/cms', 'Sites'),
        "url"   => ["/cms/admin-cms-site"],
        "img"   => ['\skeeks\cms\assets\CmsAsset', 'images/icons/www.png'],

    ],*/
]);
