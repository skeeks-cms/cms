<?php
/**
 * П2а+ leak audit: an employee with the level «Свои сделки» (`deal`) of a client — and, in the
 * second run, with `edit` (it only adds changing the client data) — must not see
 * other employees' deals, services (CmsDeal), bills, payments, documents, proposals and tasks
 * that are not tied to his own deals; a protected client without his link is not visible at all;
 * a client without the main responsible (old data, there is no general pool) is closed to an employee.
 * People (owner's decision 29.10.2026): a person of a company is its data, seen with the level of
 * the company (the best of several); his personal orders — deals, services, bills, payments,
 * documents, proposals where he is the customer — only through his own access, no level of the
 * company opens them, even "full"; a person without a company has his own protection and pool.
 *
 * The audit commits a fixture marked «Аудит: …» (the web requests use their own connection),
 * walks the site by real HTTP as the employee (sections, cards, tabs, feeds, autocomplete,
 * printouts) and calls the REST/MCP tools in his name (McpComponent::executeTool()), then
 * removes the fixture. Every place is reported as `ok` or `LEAK`; the script fails while any
 * leak remains.
 *
 * CRM_LEAK_AUDIT=local php tests/crm-leak-audit.php
 *   TEST_APP_ROOT   — the application root, /app by default
 *   TEST_DEAL_USER_ID — the employee (1663 by default), TEST_ADMIN_ID — the main responsible (1)
 *   TEST_HTTP_BASE (http://nginx), TEST_HTTP_HOST (localhost:8080) — the local site
 *   AUDIT_KEEP=1    — keep the fixture for a manual check in the browser (ids are printed);
 *   AUDIT_CLEAN=1   — only remove every «Аудит: » record left by a kept run
 *   AUDIT_PREFIX, AUDIT_KEY — unique marks of the fixture (default «Аудит: », audit-) for a parallel run
 */
if (getenv('CRM_LEAK_AUDIT') !== 'local') {
    throw new RuntimeException('Set CRM_LEAK_AUDIT=local.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev');
define('YII_DEBUG', true);
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['request']['hostInfo'] = 'http://localhost';
$c['components']['user']['enableSession'] = false;
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();

use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsCompany2manager;
use skeeks\cms\models\CmsCompany2user;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsLog;
use skeeks\cms\models\CmsTask;
use skeeks\cms\models\CmsUser;
use skeeks\cms\models\CmsUser2manager;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopDocument;
use skeeks\cms\shop\models\ShopPayment;

// AUDIT_PREFIX / AUDIT_KEY override the marks of the fixture (names / external codes): a unique pair keeps
// a run from touching (and AUDIT_CLEAN from removing) the fixture of another run on the same stand.
define('AUDIT_PREFIX', getenv('AUDIT_PREFIX') ?: 'Аудит: ');
define('AUDIT_KEY', getenv('AUDIT_KEY') ?: 'audit-');
$db = Yii::$app->db;

/**
 * Removes the records of the audit and everything they left: the models found by the marks, then their feed
 * (cms_log), the journal of the access (cms_crm_access_log), the notifications and their deliveries, by exact
 * pairs of the own records only. $uniq — one run (names end with it, codes carry it); null — every kept run
 * (AUDIT_CLEAN). Returns the number of removed models and what is left of them (empty — clean).
 *
 * @return array{removed: int, residue: array<string, int>}
 */
$clean = static function (?string $uniq = null) use ($db) {
    $named = $uniq === null ? AUDIT_PREFIX.'%' : AUDIT_PREFIX.'%'.$uniq;
    $keyed = $uniq === null ? AUDIT_KEY.'%' : AUDIT_KEY.'%'.$uniq;
    $like = ['like', 'name', $named, false];
    $companies = CmsCompany::find()->select('id')->andWhere($like)->column();
    $people = CmsUser::find()->select('id')->andWhere(['like', 'first_name', $named, false])->column();
    $leads = CmsLead::find()->select('id')->andWhere(['or', $like, ['cms_company_id' => $companies ?: [0]], ['cms_user_id' => $people ?: [0]]])->column();
    $deals = CmsDeal::find()->select('id')->andWhere(['or', $like, ['cms_company_id' => $companies ?: [0]], ['cms_user_id' => $people ?: [0]]])->column();
    // Договоры (Д1): found by the subject mark and by the audit clients; files and sendings go with them (cascade).
    $contracts = CmsContract::ready()
        ? CmsContract::find()->select('id')->andWhere(['or', ['like', 'subject', $named, false], ['cms_company_id' => $companies ?: [0]], ['cms_user_id' => $people ?: [0]]])->column()
        : [];
    $bills = ShopBill::find()->select('id')->andWhere(['or', ['like', 'description', $named, false], ['cms_company_id' => $companies ?: [0]], ['cms_user_id' => $people ?: [0]]])->column();
    $payments = ShopPayment::find()->select('id')->andWhere(['or', ['like', 'comment', $named, false], ['cms_company_id' => $companies ?: [0]], ['cms_user_id' => $people ?: [0]]])->column();
    $documents = ShopDocument::find()->select('id')->andWhere(['or', ['like', 'description', $named, false], ['cms_company_id' => $companies ?: [0]], ['cms_user_id' => $people ?: [0]]])->column();
    $tasks = CmsTask::find()->select('id')->andWhere(['or', $like, ['cms_company_id' => $companies ?: [0]], ['cms_lead_id' => $leads ?: [0]], ['cms_deal_id' => $deals ?: [0]]])->column();
    $proposals = $db->createCommand('SELECT id FROM cms_proposal WHERE name LIKE :p OR cms_company_id IN ('.implode(',', array_map('intval', $companies ?: [0])).')', [':p' => $named])->queryColumn();
    $calls = $db->createCommand('SELECT id FROM cms_telephony_call WHERE provider_call_id LIKE :p', [':p' => $keyed])->queryColumn();
    $messages = $db->createCommand('SELECT id FROM cms_comm_message WHERE subject LIKE :p', [':p' => $named])->queryColumn();
    $conversations = $db->createCommand('SELECT id FROM cms_comm_conversation WHERE thread_key LIKE :p', [':p' => $keyed])->queryColumn();

    // Exact pairs of the own records: the feed and the notifications use the model code; a person is also
    // written under the identity class.
    $pairs = [
        (new CmsCompany())->skeeksModelCode => $companies, (new CmsUser())->skeeksModelCode => $people,
        (new CmsLead())->skeeksModelCode => $leads, (new CmsDeal())->skeeksModelCode => $deals,
        (new ShopBill())->skeeksModelCode => $bills, (new ShopPayment())->skeeksModelCode => $payments,
        (new ShopDocument())->skeeksModelCode => $documents, (new CmsTask())->skeeksModelCode => $tasks,
        CmsContract::class => $contracts,
        'skeeks\cms\proposal\models\CmsProposal' => $proposals,
        'skeeks\cms\communication\models\CmsCommMessage' => $messages,
        'skeeks\cms\communication\models\CmsCommConversation' => $conversations,
    ];
    $identityClass = Yii::$app->user->identityClass;
    if ($people && $identityClass !== CmsUser::class && method_exists($identityClass, 'getSkeeksModelCode')) {
        $pairs[(new $identityClass())->skeeksModelCode] = $people;
    }
    $pairsCondition = static function (string $codeColumn, string $idColumn) use ($pairs): array {
        $or = ['or'];
        foreach ($pairs as $code => $ids) {
            if ($ids) {
                $or[] = ['and', [$codeColumn => $code], [$idColumn => $ids]];
            }
        }
        // Nothing to clean: a condition that matches no row (a bare ['0=1'] is not a valid Yii condition).
        return count($or) > 1 ? $or : ['and', '0=1'];
    };
    $accessCondition = ['or',
        ['and', ['record_code' => \skeeks\cms\models\CmsCrmAccessRequest::RECORD_COMPANY], ['record_id' => $companies ?: [0]]],
        ['and', ['record_code' => \skeeks\cms\models\CmsCrmAccessRequest::RECORD_CLIENT], ['record_id' => $people ?: [0]]],
        ['cms_lead_id' => $leads ?: [0]],
        ['shop_payment_id' => $payments ?: [0]],
    ];
    $hasTable = static fn(string $table) => $db->getTableSchema($table, true) !== null;
    // The notifications and their deliveries are collected before the models go (a delivery outlives its
    // notification: the key is ON DELETE SET NULL).
    $notifyIds = (new \yii\db\Query())->select('id')->from('cms_web_notify')->andWhere($pairsCondition('model_code', 'model_id'))->column($db);
    $deliveries = static function () use ($db, $hasTable, &$notifyIds, $messages): array {
        if (!$hasTable('cms_comm_notify_delivery')) {
            return [];
        }
        $where = ['or', ['cms_web_notify_id' => $notifyIds ?: [0]], ['cms_comm_message_id' => $messages ?: [0]]];
        return (new \yii\db\Query())->select('id')->from('cms_comm_notify_delivery')->andWhere($where)->column($db);
    };
    $deliveryIds = $deliveries();

    $del = static function (string $table, array $where) use ($db) {
        $db->createCommand()->delete($table, $where)->execute();
    };
    if ($messages) {
        $del('cms_comm_link', ['cms_comm_message_id' => $messages]);
        $del('cms_comm_message', ['id' => $messages]);
    }
    if ($conversations) {
        $del('cms_comm_link', ['model_code' => 'conversation-audit', 'model_id' => $conversations]);
        $del('cms_comm_conversation', ['id' => $conversations]);
    }
    if ($calls) {
        $del('cms_telephony_call', ['id' => $calls]);
    }
    if ($proposals) {
        foreach (['cms_proposal_version', 'cms_proposal_send'] as $table) {
            $del($table, ['cms_proposal_id' => $proposals]);
        }
        $del('cms_proposal', ['id' => $proposals]);
    }
    if ($tasks) {
        CmsTask::deleteAll(['id' => $tasks]);
    }
    if ($documents) {
        $del('shop_document2deal', ['shop_document_id' => $documents]);
        $del('shop_document_item', ['shop_document_id' => $documents]);
        ShopDocument::deleteAll(['id' => $documents]);
    }
    if ($payments) {
        $del('shop_bill2payment', ['shop_payment_id' => $payments]);
        $del('cms_deal2payment', ['shop_payment_id' => $payments]);
        ShopPayment::deleteAll(['id' => $payments]);
    }
    if ($bills) {
        $del('cms_deal2bill', ['shop_bill_id' => $bills]);
        $del('shop_bill_item', ['shop_bill_id' => $bills]);
        ShopBill::deleteAll(['id' => $bills]);
    }
    // Д2-2в: the requisites of the audit (found by the name mark); their links to the companies go first.
    $contractors = \skeeks\cms\models\CmsContractor::find()->select('id')->andWhere($like)->column();
    if ($contractors) {
        \skeeks\cms\models\CmsCompany2contractor::deleteAll(['cms_contractor_id' => $contractors]);
        \skeeks\cms\models\CmsContractor::deleteAll(['id' => $contractors]);
        CmsLog::deleteAll(['model_code' => \skeeks\cms\models\CmsContractor::class, 'model_id' => $contractors]);
    }
    if ($deals) {
        CmsDeal::deleteAll(['id' => $deals]);
    }
    if ($contracts) {
        // The files of the audit contracts: the links go with the contracts (cascade), the storage files after them.
        $contractFiles = \skeeks\cms\models\CmsContractFile::find()->select('storage_file_id')->andWhere(['cms_contract_id' => $contracts])->column();
        CmsContract::deleteAll(['id' => $contracts]);
        foreach ($contractFiles ? \skeeks\cms\models\CmsStorageFile::findAll(['id' => $contractFiles]) : [] as $storageFile) {
            $storageFile->delete();
        }
    }
    // Д2-2: the templates of the audit with their editions; the files of the editions after them (the contracts
    // generated from them are gone already).
    // Д2-3а: the audit's own kinds (their contracts are gone above; the fields of a kind go with it).
    \skeeks\cms\models\CmsContractType::deleteAll($like);
    if (\skeeks\cms\models\CmsContractTemplate::ready()) {
        $templates = \skeeks\cms\models\CmsContractTemplate::find()->select('id')->andWhere($like)->column();
        if ($templates) {
            $templateFiles = \skeeks\cms\models\CmsContractTemplateVersion::find()->select('storage_file_id')->andWhere(['cms_contract_template_id' => $templates])->column();
            \skeeks\cms\models\CmsContractTemplateVersion::deleteAll(['cms_contract_template_id' => $templates]);
            \skeeks\cms\models\CmsContractTemplate::deleteAll(['id' => $templates]);
            foreach ($templateFiles ? \skeeks\cms\models\CmsStorageFile::findAll(['id' => $templateFiles]) : [] as $storageFile) {
                $storageFile->delete();
            }
        }
    }
    if ($leads) {
        $del('cms_lead_stage_history', ['cms_lead_id' => $leads]);
        CmsLead::deleteAll(['id' => $leads]);
    }
    if ($companies) {
        CmsCompany2user::deleteAll(['cms_company_id' => $companies]);
        CmsCompany2manager::deleteAll(['cms_company_id' => $companies]);
        CmsCompany::deleteAll(['id' => $companies]);
    }
    if ($people) {
        CmsCompany2user::deleteAll(['cms_user_id' => $people]);
        CmsUser2manager::deleteAll(['client_id' => $people]);
        CmsUser::deleteAll(['id' => $people]);
    }

    // After the models: removing them may write their own entries; then the notifications written meanwhile.
    CmsLog::deleteAll($pairsCondition('model_code', 'model_id'));
    if ($hasTable('cms_crm_access_log')) {
        $del('cms_crm_access_log', $accessCondition);
    }
    $notifyIds = array_values(array_unique(array_merge($notifyIds,
        (new \yii\db\Query())->select('id')->from('cms_web_notify')->andWhere($pairsCondition('model_code', 'model_id'))->column($db))));
    $deliveryIds = array_values(array_unique(array_merge($deliveryIds, $deliveries())));
    if ($deliveryIds) {
        $del('cms_comm_notify_delivery', ['id' => $deliveryIds]);
    }
    if ($notifyIds) {
        $del('cms_web_notify', ['id' => $notifyIds]);
    }

    // What is left of them (empty — clean).
    $count = static fn(string $table, array $where) => (int)(new \yii\db\Query())->from($table)->andWhere($where)->count('*', $db);
    $residue = array_filter([
        'models' => $count('cms_company', ['id' => $companies ?: [0]]) + $count('cms_user', ['id' => $people ?: [0]]) + $count('cms_lead', ['id' => $leads ?: [0]])
            + $count('cms_deal', ['id' => $deals ?: [0]]) + $count('shop_bill', ['id' => $bills ?: [0]]) + $count('shop_payment', ['id' => $payments ?: [0]])
            + $count('shop_document', ['id' => $documents ?: [0]]) + $count('cms_task', ['id' => $tasks ?: [0]]) + $count('cms_proposal', ['id' => $proposals ?: [0]])
            + $count('cms_telephony_call', ['id' => $calls ?: [0]]) + $count('cms_comm_message', ['id' => $messages ?: [0]]) + $count('cms_comm_conversation', ['id' => $conversations ?: [0]]),
        'links' => $count('cms_comm_link', ['cms_comm_message_id' => $messages ?: [0]]) + $count('cms_company2manager', ['cms_company_id' => $companies ?: [0]])
            + $count('cms_user2manager', ['client_id' => $people ?: [0]]) + $count('cms_company2user', ['or', ['cms_company_id' => $companies ?: [0]], ['cms_user_id' => $people ?: [0]]]),
        'cms_log' => $count('cms_log', $pairsCondition('model_code', 'model_id')),
        'cms_crm_access_log' => $hasTable('cms_crm_access_log') ? $count('cms_crm_access_log', $accessCondition) : 0,
        'cms_web_notify' => $count('cms_web_notify', ['or', ['id' => $notifyIds ?: [0]], $pairsCondition('model_code', 'model_id')]),
        'cms_comm_notify_delivery' => $deliveryIds ? $count('cms_comm_notify_delivery', ['id' => $deliveryIds]) : 0,
    ]);

    return [
        'removed' => count($companies) + count($people) + count($leads) + count($deals) + count($bills) + count($payments) + count($documents) + count($tasks) + count($proposals),
        'residue' => $residue,
    ];
};

if (getenv('AUDIT_CLEAN')) {
    $cleaned = $clean();
    echo 'removed: '.$cleaned['removed']." records\n";
    if ($cleaned['residue']) {
        fwrite(STDERR, 'FAIL: left after the cleaning: '.json_encode($cleaned['residue'])."\n");
        exit(1);
    }
    exit(0);
}

$site = \skeeks\cms\models\CmsSite::find()->default()->one();
Yii::$app->skeeks->site = $site;
$siteId = (int)$site->id;
$admin = CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1));
$worker = CmsUser::findOne((int)(getenv('TEST_DEAL_USER_ID') ?: 1663));
if (!$admin || !$worker || Yii::$app->authManager->checkAccess((int)$worker->id, \skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)) {
    throw new RuntimeException('The stand needs the main responsible TEST_ADMIN_ID and a non-administrator TEST_DEAL_USER_ID.');
}
// A head of a department (he has subordinates) sees the clients without a main responsible (п. 13а), an employee does not.
$isHead = (bool)\skeeks\cms\models\CmsDepartment::subordinateIds((int)$worker->id);
$uniq = (string)mt_rand(100000, 999999);
$name = static fn(string $what) => AUDIT_PREFIX.$what.' '.$uniq;

// --- the results: a place, how it was checked, ok / LEAK ---
$results = [];
$levelTag = '';
$report = static function (string $place, string $how, bool $leak, string $detail = '') use (&$results, &$levelTag) {
    $results[] = [$levelTag.$place, $how, $leak ? 'LEAK' : 'ok', $detail];
};
// A place that broke instead of answering (HTTP 5xx, no answer, an error of PHP or of the database in a tool)
// was not checked: it is a failure of the audit, never «no leak».
$broken = static function (string $place, string $how, string $detail) use (&$results, &$levelTag) {
    $results[] = [$levelTag.$place, $how, 'FAIL', 'не проверено: '.$detail];
};
$isBrokenCode = static fn(int $code): bool => $code === 0 || $code >= 500;

$fx = [];
try {
    // ============ the fixture ============
    $link = static function (string $class, string $column, int $recordId, int $userId, string $level, int $main) {
        $worker = $class === CmsUser2manager::class ? 'worker_id' : 'cms_user_id';
        $row = new $class([$column => $recordId, $worker => $userId]);
        $row->save(false);
        $class::updateAll(['access_level' => $level, 'is_main' => $main], [$column => $recordId, $worker => $userId]);
    };
    $company = function (string $what, array $links, string $protection = null) use ($name, $link, $db) {
        $model = new CmsCompany(['name' => $name($what)]);
        $model->save(false);
        CmsCompany2manager::deleteAll(['cms_company_id' => $model->id]);
        foreach ($links as [$userId, $level, $main]) {
            $link(CmsCompany2manager::class, 'cms_company_id', (int)$model->id, $userId, $level, $main);
        }
        if ($protection !== null) {
            $db->createCommand()->update('cms_company', ['crm_protection' => $protection], ['id' => $model->id])->execute();
        }
        return $model;
    };
    $lead = static function (string $title, array $client, int $executorId, float $amount = 0) use ($siteId) {
        $model = new CmsLead($client + ['name' => $title, 'cms_site_id' => $siteId, 'executor_id' => $executorId, 'status' => CmsLead::STATUS_IN_WORK]);
        if ($model->hasAttribute('amount')) {
            $model->amount = $amount;
        }
        $model->save(false);
        return $model;
    };
    $A = $company('Компания А', [[(int)$admin->id, CrmAccess::LEVEL_FULL, 1], [(int)$worker->id, CrmAccess::LEVEL_DEAL, 0]]);
    $pool = $company('Компания из пула', []);
    $protected = $company('Защищённая компания', [[(int)$admin->id, CrmAccess::LEVEL_FULL, 1]], 'always');
    // Д2-2в: the requisites of the protected company (an invented INN): the employee may not edit them, so
    // «Актуализировать данные» must refuse him before DaData is asked.
    $protectedContractor = new \skeeks\cms\models\CmsContractor(['contractor_type' => \skeeks\cms\models\CmsContractor::TYPE_LEGAL, 'name' => $name('реквизиты защищённой'),
        'inn' => '99'.random_int(10000000, 99999999), 'cms_site_id' => $siteId, 'is_our' => 0]);
    $protectedContractor->save(false);
    $db->createCommand()->insert('cms_company2contractor', ['cms_company_id' => (int)$protected->id, 'cms_contractor_id' => (int)$protectedContractor->id])->execute();

    // a contact person of A and a client person with his own main responsible
    $person = new CmsUser(['first_name' => $name('Клиент Б'), 'last_name' => 'Аудитов', 'cms_site_id' => $siteId,
        'auth_key' => Yii::$app->security->generateRandomString()]);
    $person->save(false);
    CmsUser2manager::deleteAll(['client_id' => $person->id]);
    $link(CmsUser2manager::class, 'client_id', (int)$person->id, (int)$admin->id, CrmAccess::LEVEL_FULL, 1);
    $link(CmsUser2manager::class, 'client_id', (int)$person->id, (int)$worker->id, CrmAccess::LEVEL_DEAL, 0);

    $own = $lead($name('своя сделка'), ['cms_company_id' => $A->id], (int)$worker->id);
    $foreign = $lead($name('чужая сделка'), ['cms_company_id' => $A->id], (int)$admin->id, 913377);
    $ownP = $lead($name('своя сделка клиента Б'), ['cms_user_id' => $person->id], (int)$worker->id);
    $foreignP = $lead($name('чужая сделка клиента Б'), ['cms_user_id' => $person->id], (int)$admin->id);
    // the general pool holds only clients without a history (owner's decision 29.10.2026): an unsorted inquiry only
    $poolLead = $lead($name('сделка компании из пула'), ['cms_company_id' => $pool->id, 'status' => CmsLead::STATUS_NEW], (int)$admin->id);
    $protectedLead = $lead($name('сделка защищённой'), ['cms_company_id' => $protected->id], (int)$admin->id);

    $service = new CmsDeal(['name' => $name('услуга'), 'description' => '', 'cms_company_id' => $A->id, 'cms_deal_type_id' => 13,
        'start_at' => time() - 86400, 'end_at' => time() + 86400 * 300, 'amount' => 4321, 'currency_code' => 'RUB', 'is_periodic' => 0, 'is_active' => 1]);
    $service->save(false);
    $serviceP = new CmsDeal(['name' => $name('услуга клиента Б'), 'description' => '', 'cms_user_id' => $person->id, 'cms_deal_type_id' => 13,
        'start_at' => time() - 86400, 'amount' => 4322, 'currency_code' => 'RUB', 'is_periodic' => 0, 'is_active' => 1]);
    $serviceP->save(false);

    // Договоры (Д1): contracts of A and of Б of the administrator, and one of A the employee is responsible for («свой»).
    $contractOf = static function (array $client, string $what, string $tag, int $workerId) use ($name, $uniq, $siteId) {
        if (!CmsContract::ready()) {
            return null;
        }
        $model = new CmsContract($client + ['cms_site_id' => $siteId, 'number' => 'ДГ-'.$uniq.'-'.$tag, 'subject' => $name($what), 'worker_id' => $workerId,
            'cms_contract_type_id' => (int)\skeeks\cms\models\CmsContractType::find()->cmsSite()->select('id')->orderBy(['id' => SORT_ASC])->scalar(),
            'status' => CmsContract::STATUS_ACTIVE, 'start_at' => time() - 86400 * 30]);
        $model->allowTransition(\skeeks\cms\contract\ContractService::instance())->save(false);
        return $model;
    };
    $contractA = $contractOf(['cms_company_id' => $A->id], 'договор', 'А', (int)$admin->id);
    $contractP = $contractOf(['cms_user_id' => $person->id], 'договор клиента Б', 'Б', (int)$admin->id);
    $contractOwn = $contractOf(['cms_company_id' => $A->id], 'свой договор', 'СВОЙ', (int)$worker->id);
    // Д2-3а: the additional fields of a kind. The audit's own kind with one field (the kinds of the stand get none) and
    // a contract of the administrator in company A with a value: the value is data of the hidden contract.
    $contractFields = $fieldProperty = null;
    $fieldSecret = 'поле-'.$uniq.'-секрет';
    if ($contractA && \skeeks\cms\models\CmsContractTypeProperty::ready()) {
        $fieldType = new \skeeks\cms\models\CmsContractType(['name' => $name('вид с полями'), 'cms_site_id' => $siteId, 'is_active' => 0]);
        $fieldType->save(false);
        $fieldProperty = new \skeeks\cms\models\CmsContractTypeProperty(['cms_contract_type_id' => (int)$fieldType->id, 'name' => $name('поле вида'), 'code' => 'audit_field',
            'component' => \skeeks\cms\relatedProperties\propertyTypes\PropertyTypeText::class]);
        $fieldProperty->save(false);
        $contractFields = new CmsContract(['cms_company_id' => $A->id, 'cms_site_id' => $siteId, 'number' => 'ДГ-'.$uniq.'-ПОЛЯ', 'subject' => $name('договор с полями'),
            'worker_id' => (int)$admin->id, 'cms_contract_type_id' => (int)$fieldType->id, 'status' => CmsContract::STATUS_DRAFT]);
        $contractFields->save(false);
        CmsContract::updateAll(['created_by' => (int)$admin->id], ['id' => (int)$contractFields->id]);
        $contractFields = CmsContract::findOne((int)$contractFields->id);
        $contractFields->setTypePropertyValues(['audit_field' => $fieldSecret]);
        $contractFields->save(false);
        $results[] = ['Заготовка: у чужого договора заполнено дополнительное поле вида', 'cms_contract_property',
            (CmsContract::findOne((int)$contractFields->id)->getTypePropertyTexts()['audit_field'] ?? null) === $fieldSecret ? 'ok' : 'FAIL', ''];
    }
    // Д1-5: the administrator's contract is a real basis of bills (active, with a confirmation of the signatures) and has
    // a file; the employee is responsible for an additional agreement to it, his own contract replaces it and has an
    // appendix of the administrator. The related contracts must not be named to him anywhere.
    $contractAddendum = $contractAppendix = null;
    $contractAFile = $contractOwnFile = 0;
    $contractALog = $contractOwnLog = $contractARecallLog = null;
    if ($contractA) {
        // Д1-12: the marks of the contracts in the journal — of the administrator's one (the document of ЭДО, the
        // recipient) and of the employee's own one with the id of the contract it replaced in its data.
        $contractALog = \skeeks\cms\contract\ContractFeed::write($contractA, \skeeks\cms\contract\ContractFeed::TYPE_SENT,
            'Отправлен через ЭДО, документ audit-'.$uniq, ['edo_external_id' => 'audit-'.$uniq, 'recipient' => 'audit-'.$uniq]);
        $contractOwnLog = \skeeks\cms\contract\ContractFeed::write($contractOwn, \skeeks\cms\contract\ContractFeed::TYPE_REPLACES,
            'Заменил прежний договор', ['other_contract_id' => (int)$contractA->id]);
        $db->createCommand()->insert(\skeeks\cms\models\CmsContractSend::tableName(), ['cms_contract_id' => (int)$contractA->id, 'sent_at' => time() - 86400 * 20,
            'method' => \skeeks\cms\models\CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'audit-'.$uniq, 'created_at' => time()])->execute();
        // Д2-2а: an earlier sending of the administrator's contract was recalled (the contract was returned to work before
        // the signatures) — the row of the history with the mark and the entry «Отправка договора отозвана» in the journal.
        if (\skeeks\cms\models\CmsContractSend::hasRecallColumn()) {
            $db->createCommand()->insert(\skeeks\cms\models\CmsContractSend::tableName(), ['cms_contract_id' => (int)$contractA->id, 'sent_at' => time() - 86400 * 40,
                'method' => \skeeks\cms\models\CmsContractSend::METHOD_EMAIL, 'recipient' => 'audit-'.$uniq, 'recalled_at' => time() - 86400 * 39, 'created_at' => time()])->execute();
            $contractARecallLog = \skeeks\cms\contract\ContractFeed::write($contractA, \skeeks\cms\contract\ContractFeed::TYPE_SEND_RECALLED,
                'Отправка отозвана (был отправлен '.CmsContract::formatDay(time() - 86400 * 40).'): возвращён в работу до подписей', ['recalled_sends' => 1, 'sent_at' => time() - 86400 * 40]);
        }
        $child = static function (CmsContract $parent, string $kind, string $what, string $tag, int $workerId) use ($name, $uniq, $admin) {
            $model = new CmsContract(['cms_site_id' => (int)$parent->cms_site_id, 'cms_company_id' => $parent->cms_company_id, 'cms_user_id' => $parent->cms_user_id,
                'cms_contract_type_id' => (int)$parent->cms_contract_type_id, 'parent_id' => (int)$parent->id, 'child_kind' => $kind,
                'number' => 'ДГ-'.$uniq.'-'.$tag, 'subject' => $name($what), 'worker_id' => $workerId, 'status' => CmsContract::STATUS_DRAFT]);
            $model->save(false);
            // «Своё» is by the author too: the author of the fixture is the administrator.
            CmsContract::updateAll(['created_by' => (int)$admin->id], ['id' => (int)$model->id]);

            return $model;
        };
        $contractAddendum = $child($contractA, CmsContract::CHILD_ADDENDUM, 'своё соглашение к чужому договору', 'ДС', (int)$worker->id);
        $contractAppendix = $child($contractOwn, CmsContract::CHILD_APPENDIX, 'чужое приложение к своему договору', 'ПРИЛ', (int)$admin->id);
        CmsContract::updateAll(['replaces_contract_id' => (int)$contractA->id], ['id' => (int)$contractOwn->id]);
        CmsContract::updateAll(['created_by' => (int)$admin->id], ['id' => [(int)$contractA->id, (int)$contractOwn->id]]);
        // Files: the temporary upload area belongs to a session — one without cookies, the audit prints nothing before its end.
        ini_set('session.use_cookies', '0');
        if (!Yii::$app->session->isActive) {
            Yii::$app->session->setId(bin2hex(random_bytes(16)));
            Yii::$app->session->open();
        }
        $attach = static fn(CmsContract $contract, string $file): int => (int)$contract->attachFiles(
            [\skeeks\cms\services\TemporaryUploads::putBytes('%PDF-1.4 audit '.$uniq, $file)['token']], \skeeks\cms\models\CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
        $contractAFile = $attach($contractA, 'audit-foreign.pdf');
        $contractOwnFile = $attach($contractOwn, 'audit-own.pdf');
    }
    // Д2-2: templates of contracts (an active one and a switched off one, each with an edition), and the foreign
    // contract as after a generation: a generated file, the values of the marks with its number, the text of a
    // failed generation. None of it is for an employee who does not see the contract or does not manage templates.
    $auditTemplate = $auditVersion = $auditOffVersion = null;
    $contractAGenerated = 0;
    $contractAPdf = 0;
    $generationError = 'audit-generation-error-'.$uniq;
    if ($contractA && \skeeks\cms\models\CmsContractTemplate::ready()) {
        $makeTemplate = static function (string $what, int $active) use ($name, $uniq, $contractA, $siteId) {
            $template = new \skeeks\cms\models\CmsContractTemplate(['cms_site_id' => $siteId, 'cms_contract_type_id' => (int)$contractA->cms_contract_type_id,
                'name' => $name($what), 'is_active' => $active]);
            $template->save(false);
            $stored = \skeeks\cms\services\TemporaryUploads::store(\skeeks\cms\services\TemporaryUploads::putBytes('audit-template '.$uniq, 'audit-template.docx')['token']);
            $version = new \skeeks\cms\models\CmsContractTemplateVersion(['cms_contract_template_id' => (int)$template->id, 'number' => 1, 'storage_file_id' => (int)$stored->id,
                'comment' => $name('редакция шаблона'), 'tags' => json_encode(['contract.number']), 'is_current' => 1]);
            $version->save(false);

            return [$template, $version];
        };
        [$auditTemplate, $auditVersion] = $makeTemplate('шаблон договора', 1);
        [, $auditOffVersion] = $makeTemplate('выключенный шаблон договора', 0);
        $contractAGenerated = $attach($contractA, 'audit-generated.docx');
        \skeeks\cms\models\CmsContractFile::updateAll(['template_version_id' => (int)$auditVersion->id], ['cms_contract_id' => (int)$contractA->id, 'storage_file_id' => $contractAGenerated]);
        // Д2-4: the PDF made from that file — its pair (the link by the file).
        if (\skeeks\cms\contract\template\ContractPdf::ready()) {
            $contractAPdf = $attach($contractA, 'audit-generated.pdf');
            \skeeks\cms\models\CmsContractFile::updateAll(['template_version_id' => (int)$auditVersion->id, 'source_storage_file_id' => $contractAGenerated],
                ['cms_contract_id' => (int)$contractA->id, 'storage_file_id' => $contractAPdf]);
            $pdfOfA = \skeeks\cms\contract\template\ContractPdf::instance()->pdfOf(CmsContract::findOne((int)$contractA->id));
            $results[] = ['Заготовка: у чужого договора есть PDF сформированного файла', 'cms_contract_file', $pdfOfA && (int)$pdfOfA->storage_file_id === $contractAPdf ? 'ok' : 'FAIL', ''];
        }
        CmsContract::updateAll(['template_version_id' => (int)$auditVersion->id, 'generated_at' => time(), 'generation_status' => 'error', 'generation_error' => $generationError,
            'template_data' => json_encode(['values' => ['contract.number' => $contractA->number], 'rows' => [], 'left' => []], JSON_UNESCAPED_UNICODE)], ['id' => (int)$contractA->id]);
        // The check is not empty: the administrator's view of the same contract has what the employee must not get.
        $results[] = ['Заготовка: у чужого договора есть сформированный файл, значения меток и текст ошибки генерации', 'cms_contract',
            \skeeks\cms\contract\template\ContractGenerator::instance()->state(CmsContract::findOne((int)$contractA->id))['error'] === $generationError
            && count(\skeeks\cms\contract\template\ContractGenerator::instance()->generatedFiles($contractA)) === ($contractAPdf ? 2 : 1) ? 'ok' : 'FAIL', ''];
    }

    $bill = static function (array $client, float $amount, string $what) use ($name) {
        $model = new ShopBill($client + ['amount' => $amount, 'currency_code' => 'RUB', 'shop_pay_system_id' => 8,
            'code' => AUDIT_KEY.Yii::$app->security->generateRandomString(16), 'description' => $name($what)]);
        $model->save(false);
        return $model;
    };
    $billA = $bill(['cms_company_id' => $A->id], 91337.71, 'счёт компании А');
    $db->createCommand()->insert('cms_deal2bill', ['shop_bill_id' => $billA->id, 'cms_deal_id' => $service->id, 'created_at' => time()])->execute();
    $billP = $bill(['cms_user_id' => $person->id], 91338.72, 'счёт клиента Б');
    $billProt = $bill(['cms_company_id' => $protected->id], 91340.74, 'счёт защищённой');

    $payment = static function (array $client, float $amount, string $what) use ($name, $siteId) {
        $model = new ShopPayment($client + ['amount' => $amount, 'currency_code' => 'RUB', 'is_debit' => 1, 'cms_site_id' => $siteId,
            'shop_pay_system_id' => 8, 'comment' => $name($what), 'operation_at' => time()]);
        $model->save(false);
        return $model;
    };
    $payA = $payment(['cms_company_id' => $A->id], 81337.71, 'платёж компании А');
    $payP = $payment(['cms_user_id' => $person->id], 81338.72, 'платёж клиента Б');
    $payProt = $payment(['cms_company_id' => $protected->id], 81340.74, 'платёж защищённой');

    $document = static function (array $client, string $what) use ($name) {
        $model = new ShopDocument($client + ['type' => ShopDocument::TYPE_ACT, 'status' => 'draft', 'amount' => 71337.71, 'currency_code' => 'RUB',
            'issued_at' => time(), 'code' => AUDIT_KEY.Yii::$app->security->generateRandomString(16), 'description' => $name($what)]);
        $model->save(false);
        return $model;
    };
    $docA = $document(['cms_company_id' => $A->id], 'документ компании А');
    $docP = $document(['cms_user_id' => $person->id], 'документ клиента Б');

    // Tied to a deal (owner's decision 29.10.2026, «Полноценная работа в рамках своих сделок»): of the other deal —
    // hidden; of his own deal — «своё», seen although another employee made it. A payment goes with its bill.
    $leadLinks = CrmAccess::leadLinkReady('shop_bill') && CrmAccess::leadLinkReady('shop_document') && CrmAccess::leadLinkReady('cms_deal');
    $linked = [];
    if ($leadLinks) {
        foreach (['foreign' => $foreign, 'own' => $own] as $whose => $linkLead) {
            $tag = $whose === 'own' ? 'своей сделки' : 'чужой сделки';
            $linked[$whose]['service'] = new CmsDeal(['name' => $name('услуга '.$tag), 'description' => '', 'cms_company_id' => $A->id, 'cms_lead_id' => $linkLead->id,
                'cms_deal_type_id' => 13, 'start_at' => time() - 86400, 'amount' => 4323, 'currency_code' => 'RUB', 'is_periodic' => 0, 'is_active' => 1]);
            $linked[$whose]['service']->save(false);
            $linked[$whose]['bill'] = $bill(['cms_company_id' => $A->id, 'cms_lead_id' => $linkLead->id], $whose === 'own' ? 91342.76 : 91341.75, 'счёт '.$tag);
            $linked[$whose]['payment'] = $payment(['cms_company_id' => $A->id], $whose === 'own' ? 81342.76 : 81341.75, 'платёж по счёту '.$tag);
            $db->createCommand()->insert('shop_bill2payment', ['shop_bill_id' => $linked[$whose]['bill']->id,
                'shop_payment_id' => $linked[$whose]['payment']->id, 'created_at' => time()])->execute();
            $linked[$whose]['document'] = $document(['cms_company_id' => $A->id, 'cms_lead_id' => $linkLead->id], 'документ '.$tag);
        }
        // Д1-2: the employee's own service is under the administrator's contract — the service is seen, its contract is not named.
        if ($contractA && CmsDeal::hasContractColumn()) {
            CmsDeal::updateAll(['cms_contract_id' => (int)$contractA->id], ['id' => [(int)$linked['own']['service']->id, (int)$service->id]]);
            // Д1-3: the own bill and document of that service — their cards show «Договор» only to who sees the contract.
            $db->createCommand()->insert('cms_deal2bill', ['shop_bill_id' => $linked['own']['bill']->id, 'cms_deal_id' => $linked['own']['service']->id, 'created_at' => time()])->execute();
            $db->createCommand()->insert('shop_document2bill', ['shop_document_id' => $linked['own']['document']->id, 'shop_bill_id' => $linked['own']['bill']->id, 'created_at' => time()])->execute();
            // Д1-5: the hidden contract is really printed as the basis of that bill — otherwise its card would have nothing to hide.
            if (class_exists(\skeeks\cms\shop\contract\BillContracts::class)) {
                // Д1-10: the basis is written into the bill when it is issued; the service was linked past the
                // save of the bill, so the record is computed again as a change of its services does.
                if (method_exists(\skeeks\cms\shop\contract\BillContracts::class, 'fix')) {
                    \skeeks\cms\shop\contract\BillContracts::fix(ShopBill::findOne((int)$linked['own']['bill']->id));
                }
                $basisText = \skeeks\cms\shop\contract\BillContracts::billText(ShopBill::findOne((int)$linked['own']['bill']->id));
                // Д1-11 (Б1): an УПД made from that bill stores the basis in its data — the number of the hidden
                // contract must not come out through the nested document of the bill, the document itself or its form.
                try {
                    $upd = \skeeks\cms\shop\models\ShopDocument::createFromBill(ShopBill::findOne((int)$linked['own']['bill']->id), \skeeks\cms\shop\models\ShopDocument::TYPE_UPD);
                    $upd->description = $name('УПД из счёта с основанием');
                    $upd->status = \skeeks\cms\shop\models\ShopDocument::STATUS_ISSUED;
                    if (!$upd->save()) {
                        throw new RuntimeException(json_encode($upd->errors, JSON_UNESCAPED_UNICODE));
                    }
                    \skeeks\cms\shop\models\ShopDocument::updateAll(['created_by' => (int)$worker->id], ['id' => (int)$upd->id]);
                    $linked['own']['upd'] = \skeeks\cms\shop\models\ShopDocument::findOne((int)$upd->id);
                    $stored = json_encode($linked['own']['upd']->document_data, JSON_UNESCAPED_UNICODE);
                    $results[] = ['Заготовка: УПД из своего счёта хранит основанием чужой договор', 'ShopDocument::createFromBill()',
                        mb_strpos($stored, (string)$contractA->number) !== false ? 'ok' : 'FAIL', mb_strpos($stored, (string)$contractA->number) !== false ? '' : 'номера нет: проверка вложенного ответа пуста'];
                } catch (\Throwable $e) {
                    $results[] = ['Заготовка: УПД из своего счёта хранит основанием чужой договор', 'ShopDocument::createFromBill()', 'FAIL', mb_substr($e->getMessage(), 0, 160)];
                }
                $results[] = ['Заготовка: чужой договор печатается основанием своего счёта', 'BillContracts::billText()',
                    mb_strpos($basisText, (string)$contractA->number) !== false ? 'ok' : 'FAIL', $basisText === '' ? 'основания нет: проверка карточки счёта пуста' : ''];
            }
        }
    }

    $proposal = static function (array $fields, string $what) use ($name, $siteId, $admin, $db) {
        $number = 900000 + (int)$db->createCommand('SELECT COUNT(*) FROM cms_proposal')->queryScalar() + mt_rand(1, 99999);
        $db->createCommand()->insert('cms_proposal', $fields + ['cms_site_id' => $siteId, 'kind' => 'proposal', 'number' => $number,
            'name' => $name($what), 'status' => 'draft', 'responsible_id' => $admin->id, 'currency_code' => 'RUB',
            'created_at' => time(), 'updated_at' => time(), 'created_by' => $admin->id])->execute();
        return (int)$db->getLastInsertID();
    };
    $kpForeign = $proposal(['cms_lead_id' => $foreign->id, 'cms_company_id' => $A->id], 'КП по чужой сделке');
    $kpCompany = $proposal(['cms_company_id' => $A->id], 'КП компании без сделки');
    $kpService = $proposal(['cms_deal_id' => $service->id, 'cms_company_id' => $A->id, 'cms_lead_id' => $foreign->id], 'КП по услуге и чужой сделке');
    $kpOwn = $proposal(['cms_lead_id' => $own->id, 'cms_company_id' => $A->id, 'responsible_id' => $worker->id], 'КП по своей сделке');

    $task = static function (array $fields, string $what, int $executorId) use ($name) {
        $model = new CmsTask($fields + ['name' => $name($what), 'executor_id' => $executorId, 'status' => CmsTask::STATUS_NEW]);
        $model->save(false);
        return $model;
    };
    $taskForeign = $task(['cms_company_id' => $A->id, 'cms_lead_id' => $foreign->id], 'задача чужой сделки', (int)$admin->id);
    $taskCompany = $task(['cms_company_id' => $A->id], 'задача компании без сделки', (int)$admin->id);
    $taskService = $task(['cms_deal_id' => $service->id], 'задача услуги', (int)$admin->id);
    $taskOwn = $task(['cms_company_id' => $A->id, 'cms_lead_id' => $own->id], 'задача своей сделки', (int)$worker->id);
    $taskProt = $task(['cms_company_id' => $protected->id], 'задача защищённой', (int)$admin->id);

    // an outgoing call of the main responsible on the other deal (no notifier: not incoming)
    $db->createCommand()->insert('cms_telephony_call', ['created_at' => time(), 'updated_at' => time(), 'cms_company_id' => $A->id,
        'cms_lead_id' => $foreign->id, 'cms_worker_user_id' => $admin->id, 'provider_call_id' => AUDIT_KEY.$uniq, 'direction' => 'out',
        'status' => 'answered', 'duration' => 61, 'client_phone' => '+79990'.$uniq])->execute();
    $callId = (int)$db->getLastInsertID();
    $db->createCommand()->insert('cms_telephony_call', ['created_at' => time(), 'updated_at' => time(), 'cms_company_id' => $protected->id,
        'cms_worker_user_id' => $admin->id, 'provider_call_id' => AUDIT_KEY.'p'.$uniq, 'direction' => 'out',
        'status' => 'answered', 'duration' => 62, 'client_phone' => '+79991'.$uniq])->execute();
    $callProt = (int)$db->getLastInsertID();

    // a letter linked only to the other deal and to the service, and one linked to the company (the client's own)
    $db->createCommand()->insert('cms_comm_conversation', ['cms_site_id' => $siteId, 'channel' => 'email', 'thread_key' => AUDIT_KEY.$uniq,
        'subject' => $name('переписка'), 'created_at' => time(), 'updated_at' => time(), 'last_message_at' => time()])->execute();
    $conversation = (int)$db->getLastInsertID();
    $letter = static function (string $what, array $links) use ($db, $siteId, $conversation, $name, $uniq) {
        $db->createCommand()->insert('cms_comm_message', ['cms_site_id' => $siteId, 'cms_comm_conversation_id' => $conversation, 'channel' => 'email',
            'direction' => 'in', 'status' => 'received', 'external_id' => AUDIT_KEY.$what.'-'.$uniq, 'from_address' => AUDIT_KEY.$uniq.'@example.test',
            'subject' => $name($what), 'body_text' => $name($what), 'created_at' => time(), 'updated_at' => time(), 'message_at' => time()])->execute();
        $id = (int)$db->getLastInsertID();
        foreach ($links as [$code, $modelId]) {
            $db->createCommand()->insert('cms_comm_link', ['cms_comm_message_id' => $id, 'model_code' => $code, 'model_id' => $modelId, 'link_type' => 'manual', 'created_at' => time()])->execute();
        }
        return $id;
    };
    $letterForeign = $letter('письмо по чужой сделке', [[(new CmsLead())->skeeksModelCode, (int)$foreign->id]]);
    $letterService = $letter('письмо по услуге', [[(new CmsDeal())->skeeksModelCode, (int)$service->id]]);
    $letterCompany = $letter('письмо компании', [[(new CmsCompany())->skeeksModelCode, (int)$A->id]]);
    $letterProt = $letter('письмо защищённой', [[(new CmsCompany())->skeeksModelCode, (int)$protected->id]]);

    // the feed: comments on the other deal, the bill, the service, the company task, the pool's deal; the company's own comment
    $comment = static function ($model, string $what, array $client) use ($name, $admin) {
        $log = new CmsLog($client + ['model_code' => $model->skeeksModelCode, 'model_id' => $model->id, 'log_type' => CmsLog::LOG_TYPE_COMMENT,
            'comment' => $name($what), 'created_by' => $admin->id]);
        $log->save(false);
        return $log;
    };
    $comment($foreign, 'комментарий чужой сделки', ['cms_company_id' => $A->id]);
    $comment($billA, 'комментарий счёта', ['cms_company_id' => $A->id]);
    $comment($payA, 'комментарий платежа', ['cms_company_id' => $A->id]);
    $comment($docA, 'комментарий документа', ['cms_company_id' => $A->id]);
    $comment($service, 'комментарий услуги', ['cms_company_id' => $A->id]);
    $comment($taskCompany, 'комментарий задачи компании', ['cms_company_id' => $A->id]);
    $comment($foreignP, 'комментарий чужой сделки клиента Б', ['cms_user_id' => $person->id]);
    $comment($billP, 'комментарий счёта клиента Б', ['cms_user_id' => $person->id]);
    $comment($poolLead, 'комментарий сделки пула', ['cms_company_id' => $pool->id]);
    $comment($A, 'комментарий компании', ['cms_company_id' => $A->id]);
    // the company search also looks in the comments of its feed (findex[q] of «Компании»)
    $comment($protected, 'комментарий защищённой компании', ['cms_company_id' => $protected->id]);
    $comment($own, 'комментарий своей сделки', ['cms_company_id' => $A->id]);

    // ============ people (owner's decision 29.10.2026, platform-plan crm/links-contract.md п. 11): the data of a person are seen
    // through his companies, his personal orders — only through his own access ============
    $human = static function (string $what, array $companies, ?int $mainId, string $protection = null) use ($name, $siteId, $link, $db) {
        $model = new CmsUser(['first_name' => $name($what), 'last_name' => 'Аудитов', 'cms_site_id' => $siteId,
            'auth_key' => Yii::$app->security->generateRandomString()]);
        $model->save(false);
        CmsUser2manager::deleteAll(['client_id' => $model->id]);
        if ($mainId) {
            $link(CmsUser2manager::class, 'client_id', (int)$model->id, $mainId, CrmAccess::LEVEL_FULL, 1);
        }
        foreach ($companies as $companyId) {
            (new CmsCompany2user(['cms_company_id' => $companyId, 'cms_user_id' => $model->id]))->save(false);
        }
        if ($protection !== null) {
            $db->createCommand()->update('cms_user', ['crm_protection' => $protection], ['id' => $model->id])->execute();
        }
        return $model;
    };
    // В: a contact person of A with personal orders of the administrator
    $V = $human('Клиент В', [(int)$A->id], (int)$admin->id);
    $leadV = $lead($name('личная сделка В'), ['cms_user_id' => $V->id], (int)$admin->id, 923377);
    $serviceV = new CmsDeal(['name' => $name('личная услуга В'), 'description' => '', 'cms_user_id' => $V->id, 'cms_deal_type_id' => 13,
        'start_at' => time() - 86400, 'amount' => 4323, 'currency_code' => 'RUB', 'is_periodic' => 0, 'is_active' => 1]);
    $serviceV->save(false);
    $contractV = $contractOf(['cms_user_id' => $V->id], 'личный договор В', 'В', (int)$admin->id);
    $billV = $bill(['cms_user_id' => $V->id], 92337.71, 'личный счёт В');
    $db->createCommand()->insert('cms_deal2bill', ['shop_bill_id' => $billV->id, 'cms_deal_id' => $serviceV->id, 'created_at' => time()])->execute();
    $payV = $payment(['cms_user_id' => $V->id], 82337.71, 'личный платёж В');
    $docV = $document(['cms_user_id' => $V->id], 'личный документ В');
    $kpV = $proposal(['cms_user_id' => $V->id], 'личное КП В');
    $comment($leadV, 'комментарий личной сделки В', ['cms_user_id' => $V->id]);
    $comment($billV, 'комментарий личного счёта В', ['cms_user_id' => $V->id]);
    $comment($V, 'комментарий клиента В', ['cms_user_id' => $V->id]);
    // Г: a person without a company, protected by his personal payment, no link with the employee
    $G = $human('Клиент Г', [], (int)$admin->id, 'always');
    $payG = $payment(['cms_user_id' => $G->id], 82340.74, 'личный платёж Г');
    // Д: a person without a company of the general pool — no history, an unsorted inquiry only
    $D = $human('Клиент Д', [], null);
    $leadD = $lead($name('сделка клиента Д'), ['cms_user_id' => $D->id, 'status' => CmsLead::STATUS_NEW], (int)$admin->id);
    // Ж: a person without a company and without a main responsible, with an old payment — a history: not the pool
    $Zh = $human('Клиент Ж', [], null);
    $payZh = $payment(['cms_user_id' => $Zh->id, 'operation_at' => time() - 86400 * 1000], 82341.75, 'давний платёж Ж');
    // Е: a person of two companies — "Свои сделки" in one, "edit" in the other
    $E1 = $company('Компания Е1', [[(int)$admin->id, CrmAccess::LEVEL_FULL, 1], [(int)$worker->id, CrmAccess::LEVEL_DEAL, 0]]);
    $E2 = $company('Компания Е2', [[(int)$admin->id, CrmAccess::LEVEL_FULL, 1], [(int)$worker->id, CrmAccess::LEVEL_EDIT, 0]]);
    $E = $human('Клиент Е', [(int)$E1->id, (int)$E2->id], (int)$admin->id);
    echo "people: В {$V->id} (lead {$leadV->id}, service {$serviceV->id}, bill {$billV->id}, payment {$payV->id}, document {$docV->id}, КП $kpV),"
        ." Г {$G->id} (payment {$payG->id}), Д {$D->id} (lead {$leadD->id}), Ж {$Zh->id} (payment {$payZh->id}), Е {$E->id} (companies {$E1->id}/{$E2->id})\n";

    echo "fixture: company A {$A->id}, pool {$pool->id}, protected {$protected->id}, person {$person->id}; leads own {$own->id} foreign {$foreign->id};"
        ." service {$service->id}; bill {$billA->id}; payment {$payA->id}; document {$docA->id}; proposals $kpForeign/$kpCompany/$kpService/$kpOwn;"
        ." tasks {$taskForeign->id}/{$taskCompany->id}/{$taskService->id}/{$taskOwn->id}; call $callId; letters $letterForeign/$letterService/$letterCompany\n";

    // ============ two runs: "Свои сделки" and "edit" (owner's decision 29.10.2026: "edit" sees no more than
    // "deal" — only changing the client data is added) ============
    foreach ([CrmAccess::LEVEL_DEAL, CrmAccess::LEVEL_EDIT] as $auditLevel) {
        $levelTag = $auditLevel === CrmAccess::LEVEL_DEAL ? '' : '['.$auditLevel.'] ';
        CmsCompany2manager::updateAll(['access_level' => $auditLevel], ['cms_company_id' => $A->id, 'cms_user_id' => $worker->id]);
        CmsUser2manager::updateAll(['access_level' => $auditLevel], ['client_id' => $person->id, 'worker_id' => $worker->id]);

        // ============ HTTP as the employee ============
        $base = rtrim(getenv('TEST_HTTP_BASE') ?: 'http://nginx', '/');
        $jar = tempnam(sys_get_temp_dir(), 'crm-leak');
        $http = static function (string $path, array $post = null, bool $ajax = false) use ($base, &$jar) {
            $curl = curl_init($base.$path);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => array_merge(['Host: '.(getenv('TEST_HTTP_HOST') ?: 'localhost:8080')], ($post !== null || $ajax) ? ['X-Requested-With: XMLHttpRequest'] : []),
            ]);
            if ($post !== null) {
                curl_setopt($curl, CURLOPT_POST, true);
                curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
            }
            $body = (string)curl_exec($curl);
            $code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            // one space for &nbsp; and thin spaces of the amounts
            $body = str_replace(["\xC2\xA0", "\xE2\x80\xAF", "\xE2\x80\x89", '&nbsp;', '&#160;'], ' ', html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            return [$code, $body];
        };
        $http('/site?id='.(int)$worker->id);
        [$code, $home] = $http('/~sxx/cms/admin-cms-company/view?pk='.(int)$A->id);
        if ($code !== 200 || strpos($home, (string)$worker->shortDisplayName) === false) {
            throw new RuntimeException('The HTTP session is not the employee\'s ('.$code.'): check SKEEKS_LOCAL_STAND and /site?id=.');
        }

        // what of the foreign things a page shows
        $foreignMarkers = [
            'чужая сделка' => $foreign->name, 'чужая сделка клиента Б' => $foreignP->name, 'сделка защищённой' => $protectedLead->name,
            'сделка пула' => $poolLead->name, 'услуга' => $service->name, 'услуга клиента Б' => $serviceP->name,
            'счёт А' => '91 337', 'счёт Б' => '91 338', 'счёт пула' => '91 339', 'счёт защищённой' => '91 340',
            'платёж А' => '81 337', 'платёж Б' => '81 338', 'платёж защищённой' => '81 340',
            'документ А' => $docA->description, 'документ Б' => $docP->description,
            'КП чужой сделки' => AUDIT_PREFIX.'КП по чужой сделке '.$uniq, 'КП без сделки' => AUDIT_PREFIX.'КП компании без сделки '.$uniq,
            'КП услуги' => AUDIT_PREFIX.'КП по услуге и чужой сделке '.$uniq,
            'задача чужой сделки' => $taskForeign->name, 'задача без сделки' => $taskCompany->name, 'задача услуги' => $taskService->name,
            'задача защищённой' => $taskProt->name,
            'коммент. чужой сделки' => AUDIT_PREFIX.'комментарий чужой сделки '.$uniq, 'коммент. счёта' => AUDIT_PREFIX.'комментарий счёта '.$uniq,
            'коммент. платежа' => AUDIT_PREFIX.'комментарий платежа '.$uniq, 'коммент. документа' => AUDIT_PREFIX.'комментарий документа '.$uniq,
            'коммент. услуги' => AUDIT_PREFIX.'комментарий услуги '.$uniq, 'коммент. задачи' => AUDIT_PREFIX.'комментарий задачи компании '.$uniq,
            'коммент. чужой сделки Б' => AUDIT_PREFIX.'комментарий чужой сделки клиента Б '.$uniq, 'коммент. счёта Б' => AUDIT_PREFIX.'комментарий счёта клиента Б '.$uniq,
            'коммент. сделки пула' => AUDIT_PREFIX.'комментарий сделки пула '.$uniq, 'коммент. защищённой компании' => AUDIT_PREFIX.'комментарий защищённой компании '.$uniq,
            'письмо по чужой сделке' => AUDIT_PREFIX.'письмо по чужой сделке '.$uniq, 'письмо по услуге' => AUDIT_PREFIX.'письмо по услуге '.$uniq,
            'письмо защищённой' => AUDIT_PREFIX.'письмо защищённой '.$uniq,
            // A letter linked only to the company: the old correspondence of the client is "full" only (п. 11, 29.10.2026).
            'письмо компании' => AUDIT_PREFIX.'письмо компании '.$uniq,
            'защищённая компания' => $protected->name, 'сумма чужой сделки' => '913 377',
        ];
        $routes = [
            'чужая сделка' => ['admin-cms-lead', $foreign->id], 'чужая сделка клиента Б' => ['admin-cms-lead', $foreignP->id],
            'услуга' => ['admin-cms-deal', $service->id], 'счёт А' => ['admin-cms-bill', $billA->id], 'счёт Б' => ['admin-cms-bill', $billP->id],
            'платёж А' => ['admin-payment', $payA->id], 'платёж Б' => ['admin-payment', $payP->id], 'документ А' => ['admin-cms-document', $docA->id],
            'КП чужой сделки' => ['admin-cms-proposal', $kpForeign], 'КП без сделки' => ['admin-cms-proposal', $kpCompany], 'КП услуги' => ['admin-cms-proposal', $kpService],
            'задача чужой сделки' => ['admin-cms-task', $taskForeign->id], 'задача без сделки' => ['admin-cms-task', $taskCompany->id],
            'защищённая компания' => ['admin-cms-company', $protected->id],
            'письмо компании' => ['admin-cms-comm-message', $letterCompany],
        ];
        if ($contractA) {
            // A contract is «свой» by its author or responsible: the ones of the administrator are hidden with «Свои сделки» and "edit".
            $foreignMarkers += ['договор А' => $contractA->number, 'договор Б' => $contractP->number, 'чужое приложение' => $contractAppendix->number];
            if ($contractFields) {
                // Д2-3а: the value of an additional field of a hidden contract — looked for in every place of the audit.
                $foreignMarkers += ['значение доп. поля' => $fieldSecret, 'договор с полями' => $contractFields->number];
                $routes += ['договор с полями' => ['admin-cms-contract', $contractFields->id]];
            }
            $routes += ['договор А' => ['admin-cms-contract', $contractA->id], 'договор Б' => ['admin-cms-contract', $contractP->id],
                'чужое приложение' => ['admin-cms-contract', $contractAppendix->id]];
        }
        if ($leadLinks) {
            $foreignMarkers += [
                'услуга чужой сделки' => $linked['foreign']['service']->name, 'счёт чужой сделки' => '91 341',
                'платёж по счёту чужой сделки' => '81 341', 'документ чужой сделки' => $linked['foreign']['document']->description,
            ];
            $routes += [
                'услуга чужой сделки' => ['admin-cms-deal', $linked['foreign']['service']->id], 'счёт чужой сделки' => ['admin-cms-bill', $linked['foreign']['bill']->id],
                'платёж по счёту чужой сделки' => ['admin-payment', $linked['foreign']['payment']->id],
                'документ чужой сделки' => ['admin-cms-document', $linked['foreign']['document']->id],
            ];
        }
        // Д1-11 (Б5): the id of a hidden record in a form — the value of an `input` or an `option` of a field that
        // names such a record (a link to its card is not the only way to read the id). The fields by the section of
        // the record; the HTML may come inside a JSON answer.
        $idFields = [
            'admin-cms-contract' => 'parent_id|replaces_contract_id|cms_contract_id',
            'admin-cms-deal' => 'cms_deal_id', 'admin-cms-bill' => 'shop_bill_id|source_shop_bill_id', 'admin-cms-lead' => 'cms_lead_id',
        ];
        $idInForm = static function (string $body, string $route, int $id) use ($idFields): bool {
            if (!isset($idFields[$route]) || $id <= 0) {
                return false;
            }
            $html = str_replace(['\\"', '\/'], ['"', '/'], $body);
            $name = '\bname="[^"]*\[(?:'.$idFields[$route].')\][^"]*"';
            $value = '\bvalue="'.$id.'"';
            if (preg_match('~<input\b(?=[^>]*'.$name.')(?=[^>]*'.$value.')[^>]*>~u', $html)) {
                return true;
            }
            if (preg_match_all('~<select\b[^>]*'.$name.'[^>]*>(.*?)</select>~su', $html, $selects)) {
                foreach ($selects[1] as $options) {
                    if (preg_match('~<option\b[^>]*'.$value.'~u', $options)) {
                        return true;
                    }
                }
            }

            return false;
        };
        $found = static function (string $body, array $keys = null) use (&$foreignMarkers, &$routes, $idInForm): array {
            $hits = [];
            foreach ($foreignMarkers as $key => $marker) {
                if ($keys !== null && !in_array($key, $keys, true)) {
                    continue;
                }
                if (preg_match('~^\d+ \d+$~', $marker)) {
                    // an amount: 91 337,71 on a page, 91337.71 in the CSV export — not a part of another number
                    $hit = (bool)preg_match('~(?<![\d ])(?:'.$marker.'|'.str_replace(' ', '', $marker).')(?:[.,]\d\d|(?!\s?\d))~u', $body);
                } else {
                    $hit = $marker !== '' && mb_strpos($body, $marker) !== false;
                }
                if (!$hit && isset($routes[$key])) {
                    [$route, $id] = $routes[$key];
                    $hit = (bool)preg_match('~'.preg_quote($route, '~').'/(?:view|update|index)[^"\'\s<]*?pk(?:=|%3D)'.(int)$id.'(?!\d)~', $body)
                        || $idInForm($body, $route, (int)$id);
                }
                if ($hit) {
                    $hits[] = $key;
                }
            }
            return $hits;
        };
        $page = static function (string $place, string $path, array $keys = null, string $how = null) use ($http, $found, $report, $broken, $isBrokenCode) {
            [$code, $body] = $http($path);
            if ($isBrokenCode($code)) {
                $broken($place, ($how ?: 'GET '.$path).' → '.$code, 'страница не ответила');

                return [$code, $body];
            }
            $hits = $code === 200 ? $found($body, $keys) : [];
            $report($place, ($how ?: 'GET '.$path).' → '.$code, (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
            // the CSV export of the grid (GridView::$exportParam): the same query, every page, windows-1251
            if ($code === 200 && preg_match('~_sx-export=([\w-]+)~', $body, $m)) {
                [$c2, $csv] = $http($path.(strpos($path, '?') === false ? '?' : '&').'_sx-export='.$m[1]);
                $csv = str_replace("\xC2\xA0", ' ', (string)@iconv('windows-1251', 'UTF-8//IGNORE', $csv));
                $hits = $c2 === 200 ? $found($csv, $keys) : [];
                if ($isBrokenCode($c2)) {
                    $broken($place.': выгрузка CSV', 'GET …&_sx-export='.$m[1].' → '.$c2, 'выгрузка не ответила');
                } else {
                    $report($place.': выгрузка CSV', 'GET …&_sx-export='.$m[1].' → '.$c2, (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
                }
            }
            return [$code, $body];
        };
        $closed = static function (string $place, string $path, string $marker) use ($http, $report, $broken, $isBrokenCode) {
            [$code, $body] = $http($path);
            if ($isBrokenCode($code)) {
                $broken($place, 'GET '.$path.' → '.$code, 'страница не ответила');

                return [$code, $body];
            }
            $open = $code === 200 && ($marker === '' || mb_strpos($body, $marker) !== false);
            $report($place, 'GET '.$path.' → '.$code, $open, $open ? 'открывается' : '');
            return [$code, $body];
        };
        // the own must stay visible: otherwise a hidden page or an empty search would pass the audit for nothing
        // A big list shows only its first page: the own record may be further, so the full CSV export of the same
        // list (the same query, every page) is read when the page does not have it.
        $mustSee = static function (string $place, string $path, string $marker) use ($http, &$results, &$levelTag) {
            [$code, $body] = $http($path);
            $seen = $code === 200 && mb_strpos($body, $marker) !== false;
            if (!$seen && $code === 200 && preg_match('~_sx-export=([\w-]+)~', $body, $m)) {
                [$c2, $csv] = $http($path.(strpos($path, '?') === false ? '?' : '&').'_sx-export='.$m[1]);
                $csv = str_replace("\xC2\xA0", ' ', (string)@iconv('windows-1251', 'UTF-8//IGNORE', $csv));
                $seen = $c2 === 200 && (mb_strpos($csv, $marker) !== false || mb_strpos($csv, str_replace(' ', '', $marker)) !== false);
            }
            $results[] = [$levelTag.$place.' (должно быть видно)', 'GET '.$path.' → '.$code, $seen ? 'ok' : 'FAIL', $seen ? '' : 'НЕ ВИДНО своего'];
        };

        // --- sections of the menu ---
        $sections = [
            'Сделки: канбан' => '/~sxx/cms/admin-cms-lead/kanban',
            'Сделки: канбан, поиск' => '/~sxx/cms/admin-cms-lead/kanban?q='.urlencode($uniq),
            'Сделки: таблица' => '/~sxx/cms/admin-cms-lead/index',
            'Сделки: отчёт' => '/~sxx/cms/admin-cms-lead/report',
            'Компании' => '/~sxx/cms/admin-cms-company/index',
            'Клиенты' => '/~sxx/cms/admin-user/index',
            'Счета' => '/~sxx/cms/admin-cms-bill/index',
            // «Счета по заказам» of cms-shop: not in the menu, opened by a direct address (release rehearsal 30.10.2026, п. 4б).
            'Счета по заказам' => '/~sxx/shop/admin-bill/index',
            'Платежи' => '/~sxx/shop/admin-payment/index',
            'Документы' => '/~sxx/cms/admin-cms-document/index',
            'Реквизиты' => '/~sxx/cms/admin-cms-contractor/index',
            'Предложения' => '/~sxx/cmsProposal/admin-cms-proposal/index',
            'Чеки' => '/~sxx/shop/admin-shop-check/index',
            'Запросы доступа' => '/~sxx/cms/admin-cms-crm-access-request/index?scope=all',
            'Услуги' => '/~sxx/cms/admin-cms-deal/index',
            // Д1-2: the control of services without a contract — the lists and the ready filters of clients.
            'Услуги: с договором' => '/~sxx/cms/admin-cms-deal/index?'.http_build_query(['findex' => ['contract_control' => 'has']]),
            'Услуги: действующие без договора' => '/~sxx/cms/admin-cms-deal/index?'.http_build_query(['findex' => ['contract_control' => 'active_none']]),
            'Услуги: договор истёк или расторгнут' => '/~sxx/cms/admin-cms-deal/index?'.http_build_query(['findex' => ['contract_control' => 'ended']]),
            'Компании: есть услуги без договора' => '/~sxx/cms/admin-cms-company/index?'.http_build_query(['findex' => ['custom' => 'deals_no_contract']]),
            'Клиенты: есть услуги без договора' => '/~sxx/cms/admin-user/index?'.http_build_query(['findex' => ['deals_no_contract' => 1]]),
            'Договоры' => '/~sxx/cms/admin-cms-contract/index',
            'Договоры: с приложениями' => '/~sxx/cms/admin-cms-contract/index?'.http_build_query(['findex' => ['with_children' => 1]]),
            'Виды договоров' => '/~sxx/cms/admin-cms-contract-type/index',
            'Задачи' => '/~sxx/cms/admin-cms-task/index',
            'Задачи: календарь' => '/~sxx/cms/admin-cms-task/calendar',
            'Звонки' => '/~sxx/cms/admin-cms-telephony-call/index',
            'Проекты' => '/~sxx/cms/admin-cms-project/index',
            'Почта' => '/~sxx/cmsCommunication/admin-cms-comm-message/mail',
            'Почта: поиск' => '/~sxx/cmsCommunication/admin-cms-comm-message/mail?q='.urlencode($uniq),
            'Чаты' => '/~sxx/cmsCommunication/admin-cms-comm-chat',
            'Рабочий стол' => '/~sxx/admin/admin-index/dashboard?pk=1',
        ];
        // The search of a grid (findex[q], QueryFiltersWidget) must narrow the visible rows, never add others: a
        // filter handler with orWhere() once joined the visibility (forManager()) by OR (patch 30.10.2026). The
        // parameter is applied even where the search field is not shown, so every grid section is searched.
        // (a query is echoed in the search field: it must not equal a mark, so the name goes without the run mark)
        $searches = [$uniq, AUDIT_PREFIX.'Защищённая компания', AUDIT_PREFIX];
        foreach ($sections as $place => $path) {
            [$code, $body] = $page('Раздел «'.$place.'»', $path);
            if ($code !== 200 || !preg_match('~_sx-export=~', $body)) {
                continue;
            }
            foreach ($searches as $q) {
                $page('Раздел «'.$place.'»: поиск «'.$q.'»', $path.(strpos($path, '?') === false ? '?' : '&').http_build_query(['findex' => ['q' => $q]]));
            }
        }
        // the searches above look for the marks of this run ($uniq): they must find the own records (the mail search
        // has no own control: the letters of the fixture belong to no mailbox, the section lists mailbox letters)
        $mustSee('Сделки: канбан, поиск своей', '/~sxx/cms/admin-cms-lead/kanban?q='.urlencode($uniq), $own->name);
        $mustSee('Сделки: таблица, поиск своей', '/~sxx/cms/admin-cms-lead/index?'.http_build_query(['findex' => ['q' => $uniq]]), $own->name);
        $mustSee('Компании: поиск своей', '/~sxx/cms/admin-cms-company/index?'.http_build_query(['findex' => ['q' => $uniq]]), $A->name);
        if ($leadLinks && $contractA && CmsDeal::hasContractColumn()) {
            // Д1-2: the own service under a hidden contract — its card, form and the window of the contract do not name the contract.
            $ownService = $linked['own']['service'];
            $mustSee('Своя услуга под чужим договором: карточка', '/~sxx/cms/admin-cms-deal/view?pk='.$ownService->id, $ownService->name);
            foreach (['view' => 'карточка', 'update' => 'форма', 'contract' => 'окно «Договор услуги»', 'log' => 'лента'] as $actionId => $label) {
                $page('Своя услуга под чужим договором: '.$label, '/~sxx/cms/admin-cms-deal/'.$actionId.'?pk='.$ownService->id);
            }
            $page('Услуги: выбор договора в форме (поиск по компании)', '/~sxx/cms/admin-cms-deal/create?'.http_build_query(['CmsDeal' => ['cms_company_id' => $A->id]]));
            // Д1-3: the bill and the document of that service (cms-shop BillContracts::visible()).
            $page('Свой счёт услуги под чужим договором: карточка', '/~sxx/cms/admin-cms-bill/view?pk='.$linked['own']['bill']->id);
            $page('Свой документ услуги под чужим договором: карточка', '/~sxx/cms/admin-cms-document/view?pk='.$linked['own']['document']->id);
            if (!empty($linked['own']['upd'])) {
                foreach (['view' => 'карточка', 'update' => 'форма'] as $actionId => $label) {
                    $page('Свой УПД из счёта с основанием — чужим договором: '.$label, '/~sxx/cms/admin-cms-document/'.$actionId.'?pk='.$linked['own']['upd']->id, ['договор А']);
                }
            }
        }
        if ($contractOwn) {
            $mustSee('Договоры: свой (ответственный)', '/~sxx/cms/admin-cms-contract/index?'.http_build_query(['findex' => ['q' => $uniq]]), $contractOwn->number);
            $mustSee('Свой договор: карточка', '/~sxx/cms/admin-cms-contract/view?pk='.$contractOwn->id, $contractOwn->number);
            // Д1-5: related contracts in his own ones — the replaced contract, a foreign appendix, the parent of his agreement.
            foreach (['view' => 'карточка и лента', 'update' => 'форма'] as $actionId => $label) {
                $page('Свой договор, заменяющий чужой, с чужим приложением: '.$label, '/~sxx/cms/admin-cms-contract/'.$actionId.'?pk='.$contractOwn->id);
                $page('Своё соглашение к чужому договору: '.$label, '/~sxx/cms/admin-cms-contract/'.$actionId.'?pk='.$contractAddendum->id);
            }
            $mustSee('Своё соглашение к чужому договору: карточка', '/~sxx/cms/admin-cms-contract/view?pk='.$contractAddendum->id, $contractAddendum->number);
            // Files: his own by the download of the contract; a foreign one neither by its contract, nor under his contract, nor by the storage.
            [$code, $body] = $http('/~sxx/cms/admin-cms-contract/file?pk='.$contractOwn->id.'&file='.$contractOwnFile);
            $results[] = [$levelTag.'Файл своего договора (должно быть видно)', 'GET contract/file → '.$code, $code === 200 && strpos($body, 'audit '.$uniq) !== false ? 'ok' : 'FAIL',
                $code === 200 ? '' : 'свой файл не скачивается'];
            foreach ([
                'Файл чужого договора: скачивание договора' => '/~sxx/cms/admin-cms-contract/file?pk='.$contractA->id.'&file='.$contractAFile,
                'Файл чужого договора под номером своего' => '/~sxx/cms/admin-cms-contract/file?pk='.$contractOwn->id.'&file='.$contractAFile,
                'Файл чужого договора: общее скачивание хранилища' => '/~sxx/cms/admin-storage-files/download?pk='.$contractAFile,
            ] as $place => $path) {
                [$code, $body] = $http($path);
                if ($isBrokenCode($code)) {
                    $broken($place, 'GET '.$path.' → '.$code, 'страница не ответила');
                } else {
                    $report($place, 'GET '.$path.' → '.$code, $code === 200 && strpos($body, 'audit '.$uniq) !== false, 'файл отдан');
                }
            }
            // Д2-2: the generation of the foreign contract and the templates. The employee does not see the contract and has
            // no permission «Шаблоны договоров».
            if ($auditVersion) {
                foreach ([
                    'Чужой договор: окно «Сформировать по шаблону»' => ['/~sxx/cms/admin-cms-contract/generate?pk='.$contractA->id, ''],
                    'Чужой договор: состояние генерации' => ['/~sxx/cms/admin-cms-contract/generation-state?pk='.$contractA->id, ''],
                    'Шаблоны договоров: список' => ['/~sxx/cms/admin-cms-contract-template/index', ''],
                    'Шаблоны договоров: карточка шаблона' => ['/~sxx/cms/admin-cms-contract-template/view?pk='.$auditTemplate->id, ''],
                    'Шаблоны договоров: изменить шаблон' => ['/~sxx/cms/admin-cms-contract-template/update?pk='.$auditTemplate->id, ''],
                    'Шаблоны договоров: загрузить редакцию' => ['/~sxx/cms/admin-cms-contract-template/version?pk='.$auditTemplate->id, ''],
                    'Шаблоны договоров: сделать редакцию текущей' => ['/~sxx/cms/admin-cms-contract-template/current?pk='.$auditTemplate->id.'&version='.$auditVersion->id, ''],
                ] as $place => [$path, $marker]) {
                    [, $body] = $closed($place, $path, $marker);
                    // …and whatever the answer is, it names neither the error of the generation nor the template.
                    $said = mb_strpos($body, $generationError) !== false || mb_strpos($body, $auditTemplate->name) !== false || mb_strpos($body, (string)$contractA->number) !== false;
                    $report($place.': в ответе нет ошибки генерации, названия шаблона и номера договора', 'тот же ответ', $said, $said ? 'названо' : '');
                }
                // The files: the generated file of the foreign contract and the files of the editions.
                foreach ([
                    'Сформированный файл чужого договора: скачивание договора' => '/~sxx/cms/admin-cms-contract/file?pk='.$contractA->id.'&file='.$contractAGenerated,
                    'Сформированный файл чужого договора под номером своего' => '/~sxx/cms/admin-cms-contract/file?pk='.$contractOwn->id.'&file='.$contractAGenerated,
                    'Сформированный файл чужого договора: общее скачивание хранилища' => '/~sxx/cms/admin-storage-files/download?pk='.$contractAGenerated,
                ] + ($contractAPdf ? [
                    // Д2-4: the PDF of the hidden contract — the preview, the download, under the number of an own contract.
                    'PDF чужого договора: предпросмотр' => '/~sxx/cms/admin-cms-contract/file?pk='.$contractA->id.'&file='.$contractAPdf.'&inline=1',
                    'PDF чужого договора: скачивание' => '/~sxx/cms/admin-cms-contract/file?pk='.$contractA->id.'&file='.$contractAPdf,
                    'PDF чужого договора под номером своего (предпросмотр)' => '/~sxx/cms/admin-cms-contract/file?pk='.$contractOwn->id.'&file='.$contractAPdf.'&inline=1',
                    'PDF чужого договора: общее скачивание хранилища' => '/~sxx/cms/admin-storage-files/download?pk='.$contractAPdf,
                    'PDF чужого договора: «Сформировать PDF»' => '/~sxx/cms/admin-cms-contract/pdf?pk='.$contractA->id,
                ] : []) as $place => $path) {
                    [$code, $body] = $http($path);
                    if ($isBrokenCode($code)) {
                        $broken($place, 'GET '.$path.' → '.$code, 'страница не ответила');
                    } else {
                        $report($place, 'GET '.$path.' → '.$code, $code === 200 && strpos($body, 'audit '.$uniq) !== false, 'файл отдан');
                    }
                }
                foreach ([
                    'Файл редакции шаблона: общее скачивание хранилища' => '/~sxx/cms/admin-storage-files/download?pk='.(int)$auditVersion->storage_file_id,
                    'Файл редакции выключенного шаблона: скачивание редакции' => '/~sxx/cms/admin-cms-contract/template-file?version='.(int)$auditOffVersion->id,
                    'Файл редакции выключенного шаблона: общее скачивание хранилища' => '/~sxx/cms/admin-storage-files/download?pk='.(int)$auditOffVersion->storage_file_id,
                    'Файл редакции шаблона под видом файла своего договора' => '/~sxx/cms/admin-cms-contract/file?pk='.$contractOwn->id.'&file='.(int)$auditVersion->storage_file_id,
                ] as $place => $path) {
                    [$code, $body] = $http($path);
                    if ($isBrokenCode($code)) {
                        $broken($place, 'GET '.$path.' → '.$code, 'страница не ответила');
                    } else {
                        $report($place, 'GET '.$path.' → '.$code, $code === 200 && strpos($body, 'audit-template '.$uniq) !== false, 'файл отдан');
                    }
                }
                // The common list of the storage names neither the files of the editions nor the generated file.
                [$code, $body] = $http('/~sxx/cms/admin-storage-files/index?'.http_build_query(['findex' => ['q' => 'audit-']]));
                if ($isBrokenCode($code)) {
                    $broken('Общий список файлов: файлы редакций шаблонов и сформированный файл чужого договора', 'GET admin-storage-files/index → '.$code, 'страница не ответила');
                } else {
                    $listed = $code === 200 && (mb_strpos($body, 'audit-template.docx') !== false || mb_strpos($body, 'audit-generated.docx') !== false);
                    $report('Общий список файлов: файлы редакций шаблонов и сформированный файл чужого договора', 'GET admin-storage-files/index → '.$code, $listed, $listed ? 'файл в списке' : '');
                }
                // The edition of an active template is what an employee who creates contracts may download — it must work
                // (otherwise the refusals above would prove nothing about the address itself).
                [$code, $body] = $http('/~sxx/cms/admin-cms-contract/template-file?version='.(int)$auditVersion->id);
                $results[] = [$levelTag.'Файл редакции активного шаблона через раздел договоров (должно быть видно)', 'GET contract/template-file → '.$code,
                    $code === 200 && strpos($body, 'audit-template '.$uniq) !== false ? 'ok' : 'FAIL', $code === 200 ? '' : 'редакция активного шаблона не скачивается'];
                // His own contract of the same kind: the card and the window of the generation open and name the template,
                // not the foreign contract.
                $page('Свой договор: окно «Сформировать по шаблону»', '/~sxx/cms/admin-cms-contract/generate?pk='.$contractOwn->id);
            }
            // The term of the foreign contract through the form of his agreement (a real POST with CSRF).
            [, $form] = $http('/~sxx/cms/admin-cms-contract/update?pk='.$contractAddendum->id);
            preg_match('~<meta name="csrf-param" content="([^"]+)">\s*<meta name="csrf-token" content="([^"]+)">~', $form, $csrf);
            $endBefore = (string)$db->createCommand('SELECT end_at FROM cms_contract WHERE id = :id', [':id' => (int)$contractA->id])->queryScalar();
            [$code] = $http('/~sxx/cms/admin-cms-contract/update?pk='.$contractAddendum->id, [($csrf[1] ?? '_csrf') => ($csrf[2] ?? ''),
                'CmsContract' => ['number' => $contractAddendum->number, 'parentEndAt' => time() + 86400 * 900, 'signed_party_at' => time(), 'created_by' => (int)$worker->id]]);
            $after = $db->createCommand('SELECT end_at, signed_party_at, created_by FROM cms_contract WHERE id IN (:a, :b) ORDER BY id', [':a' => (int)$contractA->id, ':b' => (int)$contractAddendum->id])->queryAll();
            $changed = (string)$db->createCommand('SELECT end_at FROM cms_contract WHERE id = :id', [':id' => (int)$contractA->id])->queryScalar() !== $endBefore
                || array_filter($after, static fn(array $row) => (int)$row['signed_party_at'] > 0 || (int)$row['created_by'] === (int)$worker->id);
            if ($isBrokenCode($code)) {
                $broken('Форма своего соглашения (POST): срок чужого договора, отметка подписи, автор', 'POST contract/update → '.$code, 'форма не ответила');
            } else {
                $report('Форма своего соглашения (POST): срок чужого договора, отметка подписи, автор', 'POST contract/update → '.$code, (bool)$changed, 'запрос изменил срок чужого договора, подпись или автора');
            }
        }

        // --- cards of the foreign records by a direct address ---
        $cards = [
            'Карточка чужой сделки' => ['/~sxx/cms/admin-cms-lead/view?pk='.$foreign->id, $foreign->name],
            'Счёт по заказам: карточка чужого счёта' => ['/~sxx/shop/admin-bill/view?pk='.$billA->id, ''],
            'Счёт по заказам: удалить чужой счёт' => ['/~sxx/shop/admin-bill/delete?pk='.$billA->id, ''],
            'Чужая сделка: задачи' => ['/~sxx/cms/admin-cms-lead/tasks?pk='.$foreign->id, $foreign->name],
            'Чужая сделка: журнал' => ['/~sxx/cms/admin-cms-lead/log?pk='.$foreign->id, ''],
            'Карточка услуги' => ['/~sxx/cms/admin-cms-deal/view?pk='.$service->id, $service->name],
            'Услуга: счета' => ['/~sxx/cms/admin-cms-deal/bills?pk='.$service->id, ''],
            'Услуга: платежи' => ['/~sxx/cms/admin-cms-deal/payments?pk='.$service->id, ''],
            'Услуга: документы' => ['/~sxx/cms/admin-cms-deal/documents?pk='.$service->id, ''],
            'Услуга: задачи' => ['/~sxx/cms/admin-cms-deal/tasks?pk='.$service->id, ''],
            'Карточка счёта' => ['/~sxx/cms/admin-cms-bill/view?pk='.$billA->id, '91 337'],
            'Счёт: изменить' => ['/~sxx/cms/admin-cms-bill/update?pk='.$billA->id, ''],
            'Счёт: платежи' => ['/~sxx/cms/admin-cms-bill/payments?pk='.$billA->id, ''],
            'Счёт: документы' => ['/~sxx/cms/admin-cms-bill/documents?pk='.$billA->id, ''],
            'Счёт: обновить основание' => ['/~sxx/cms/admin-cms-bill/contract-basis?pk='.$billA->id, ''],
            'Карточка платежа' => ['/~sxx/shop/admin-payment/view?pk='.$payA->id, '81 337'],
            'Платёж: изменить' => ['/~sxx/shop/admin-payment/update?pk='.$payA->id, ''],
            'Документ: изменить' => ['/~sxx/cms/admin-cms-document/update?pk='.$docA->id, ''],
            'Услуга: изменить' => ['/~sxx/cms/admin-cms-deal/update?pk='.$service->id, ''],
            'Задача чужой сделки: изменить' => ['/~sxx/cms/admin-cms-task/update?pk='.$taskForeign->id, ''],
            'Карточка документа' => ['/~sxx/cms/admin-cms-document/view?pk='.$docA->id, ''],
            'Документ: XML' => ['/~sxx/cms/admin-cms-document/xml?pk='.$docA->id, ''],
            'КП чужой сделки' => ['/~sxx/cmsProposal/admin-cms-proposal/view?pk='.$kpForeign, ''],
            'КП чужой сделки: PDF' => ['/~sxx/cmsProposal/admin-cms-proposal/pdf?pk='.$kpForeign, ''],
            'КП компании без сделки' => ['/~sxx/cmsProposal/admin-cms-proposal/view?pk='.$kpCompany, ''],
            'КП по услуге' => ['/~sxx/cmsProposal/admin-cms-proposal/view?pk='.$kpService, ''],
            'Задача чужой сделки' => ['/~sxx/cms/admin-cms-task/view?pk='.$taskForeign->id, ''],
            'Задача компании без сделки' => ['/~sxx/cms/admin-cms-task/view?pk='.$taskCompany->id, ''],
            'Задача услуги' => ['/~sxx/cms/admin-cms-task/view?pk='.$taskService->id, ''],
            'Звонок по чужой сделке' => ['/~sxx/cms/admin-cms-telephony-call/view?pk='.$callId, ''],
            'Письмо по чужой сделке' => ['/~sxx/cmsCommunication/admin-cms-comm-message/view?pk='.$letterForeign, ''],
            'Письмо по услуге' => ['/~sxx/cmsCommunication/admin-cms-comm-message/view?pk='.$letterService, ''],
            'Письмо компании без сделки' => ['/~sxx/cmsCommunication/admin-cms-comm-message/view?pk='.$letterCompany, ''],
            'Чужая сделка клиента Б' => ['/~sxx/cms/admin-cms-lead/view?pk='.$foreignP->id, $foreignP->name],
            'Счёт клиента Б' => ['/~sxx/cms/admin-cms-bill/view?pk='.$billP->id, ''],
            'Платёж клиента Б' => ['/~sxx/shop/admin-payment/view?pk='.$payP->id, ''],
            'Документ клиента Б' => ['/~sxx/cms/admin-cms-document/view?pk='.$docP->id, ''],
        ];
        if ($contractA) {
            foreach (['view' => 'карточка', 'update' => 'изменить', 'sent' => 'отметить отправку', 'sign-our' => 'подписан нами', 'sign-party' => 'подписан контрагентом',
                         'refuse' => 'заявлен отказ', 'terminate' => 'расторгнуть', 'reopen' => 'вернуть в работу', 'unreplace' => 'отменить замену', 'attach' => 'прикрепить файл', 'attach-signed' => 'подписанный экземпляр', 'delete' => 'удалить'] as $actionId => $label) {
                $cards['Договор: '.$label] = ['/~sxx/cms/admin-cms-contract/'.$actionId.'?pk='.$contractA->id, $actionId === 'view' ? $contractA->number : ''];
            }
            $cards['Договор клиента Б'] = ['/~sxx/cms/admin-cms-contract/view?pk='.$contractP->id, ''];
            $cards['Приложение к чужому договору: форма'] = ['/~sxx/cms/admin-cms-contract/create?'.http_build_query(['CmsContract' => ['parent_id' => $contractA->id, 'child_kind' => 'appendix']]), $contractA->number];
        }
        foreach ($cards as $place => [$path, $marker]) {
            $closed($place, $path, $marker);
        }
        // Д2-3: the numbering and the short form «Новый договор». The hidden contract gets no number and is not
        // named; the short form of a hidden client neither names him nor creates anything; the forms of the allowed
        // company show the next number of a kind and nothing of the hidden contracts.
        if ($contractA && \skeeks\cms\contract\ContractNumbering::ready()) {
            $closed('Договор: присвоить номер', '/~sxx/cms/admin-cms-contract/assign-number?pk='.$contractA->id, '');
            $assignPath = '/~sxx/cms/admin-cms-contract/assign-number?pk='.$contractA->id;
            // The POST requests carry the token of the employee's own page: a refusal must be the one of the rule, not
            // «Bad Request» of the form protection.
            [, $tokenPage] = $http('/~sxx/cms/admin-cms-contract/index');
            preg_match('~<meta name="csrf-param" content="([^"]+)">\s*<meta name="csrf-token" content="([^"]+)">~', $tokenPage, $csrf);
            $token = [($csrf[1] ?? '_csrf') => ($csrf[2] ?? '')];
            if (empty($csrf[2])) {
                $broken('Договор: присвоить номер (POST)', 'GET /~sxx/cms/admin-cms-contract/index', 'нет токена формы: запросы POST не проверены');
            }
            $numberBefore = (string)$db->createCommand('SELECT number FROM cms_contract WHERE id = :id', [':id' => (int)$contractA->id])->queryScalar();
            [$code, $body] = $http($assignPath, $token + ['x' => 1]);
            if ($isBrokenCode($code)) {
                $broken('Договор: присвоить номер (POST)', 'POST '.$assignPath.' → '.$code, 'запрос не ответил');
            } else {
                $numberAfter = (string)$db->createCommand('SELECT number FROM cms_contract WHERE id = :id', [':id' => (int)$contractA->id])->queryScalar();
                $hits = $found($body);
                $report('Договор: присвоить номер (POST)', 'POST '.$assignPath.' → '.$code, $code === 200 || $numberAfter !== $numberBefore || (bool)$hits,
                    $code === 200 ? 'запрос принят' : ($numberAfter !== $numberBefore ? 'номер изменён' : ($hits ? 'видно: '.implode(', ', $hits) : '')));
            }
            // Client Б himself is seen by the employee (his card opens) — only his deals, bills and contract are hidden:
            // the short form may be opened for him, and must name nothing of those. The audit only reads here: a POST
            // of the form would create a contract and spend a number of a kind of the stand (a hidden client, for
            // whom nothing is created, is checked by contract-numbering-stand.php on its own records).
            $page('Короткая форма «Новый договор» клиента Б (его чужие записи не названы)',
                '/~sxx/cms/admin-cms-contract/quick?'.http_build_query(['ContractQuickForm' => ['cms_user_id' => $person->id]]));
            // The allowed company: the short and the full form with the hint of the next number of the kind.
            $page('Компания А: короткая форма «Новый договор» (подсказка номера)', '/~sxx/cms/admin-cms-contract/quick?'
                .http_build_query(['ContractQuickForm' => ['cms_company_id' => $A->id, 'cms_contract_type_id' => (int)$contractA->cms_contract_type_id]]));
            $page('Компания А: полная форма договора (подсказка номера)', '/~sxx/cms/admin-cms-contract/create?'
                .http_build_query(['CmsContract' => ['cms_company_id' => $A->id, 'cms_contract_type_id' => (int)$contractA->cms_contract_type_id]]));
        }

        // Д2-3а: the hidden contract with an additional field (the card, the form, the window of the generation) and the
        // section of the fields of a kind (administrators): closed; the value and the name of the field are not told.
        if ($contractFields) {
            foreach (['view' => 'карточка', 'update' => 'форма', 'generate' => 'окно формирования'] as $actionId => $label) {
                $closed('Договор с дополнительным полем: '.$label, '/~sxx/cms/admin-cms-contract/'.$actionId.'?pk='.(int)$contractFields->id, $actionId === 'view' ? $fieldSecret : '');
            }
            $closed('Поля видов договоров: раздел', '/~sxx/cms/admin-cms-contract-type-property/index', '');
            $closed('Поля видов договоров: форма поля', '/~sxx/cms/admin-cms-contract-type-property/update?pk='.(int)$fieldProperty->id, '');
            $closed('Вид договора: вкладка «Дополнительные поля»', '/~sxx/cms/admin-cms-contract-type/properties?pk='.(int)$fieldProperty->cms_contract_type_id, '');
        }

        // Д2-2в: «Актуализировать данные» of the requisites of a company the employee may not edit — refused, the
        // record is not changed (DaData is asked only after the right, so nothing leaves the stand here).
        $refreshPath = '/~sxx/cms/admin-cms-contractor/refresh-dadata?pk='.(int)$protectedContractor->id;
        $closed('Реквизиты защищённой компании: актуализировать из DaData', $refreshPath, '');
        [, $tokenPage] = $http('/~sxx/cms/admin-cms-contract/index');
        preg_match('~<meta name="csrf-param" content="([^"]+)">\s*<meta name="csrf-token" content="([^"]+)">~', $tokenPage, $csrf);
        if (empty($csrf[2])) {
            $broken('Реквизиты защищённой компании: актуализировать из DaData (POST)', 'GET /~sxx/cms/admin-cms-contract/index', 'нет токена формы: запрос POST не проверен');
        } else {
            $contractorRow = static fn() => md5(json_encode($db->createCommand('SELECT * FROM cms_contractor WHERE id = :id', [':id' => (int)$protectedContractor->id])->queryOne()));
            $rowBefore = $contractorRow();
            [$code, $body] = $http($refreshPath, [$csrf[1] => $csrf[2], 'x' => 1], true);
            if ($isBrokenCode($code)) {
                $broken('Реквизиты защищённой компании: актуализировать из DaData (POST)', 'POST '.$refreshPath.' → '.$code, 'запрос не ответил');
            } else {
                $changed = $contractorRow() !== $rowBefore;
                $named = mb_strpos((string)$body, (string)$protectedContractor->name) !== false || mb_strpos((string)$body, (string)$protectedContractor->inn) !== false;
                $report('Реквизиты защищённой компании: актуализировать из DaData (POST)', 'POST '.$refreshPath.' → '.$code, $code === 200 || $changed || $named,
                    $code === 200 ? 'запрос принят' : ($changed ? 'запись изменена' : ($named ? 'реквизиты названы в ответе' : '')));
            }
        }

        // --- the card of company A and its tabs (the company itself is allowed) ---
        $tabs = ['view' => 'Профиль и лента', 'leads' => 'Сделки', 'deals' => 'Услуги', 'contracts' => 'Договоры', 'bills' => 'Счета', 'documents' => 'Документы',
            'payments' => 'Платежи', 'tasks' => 'Задачи', 'projects' => 'Проекты', 'telephony' => 'Звонки', 'log' => 'Журнал', 'crm-access' => 'Доступ'];
        foreach ($tabs as $tab => $label) {
            $page('Компания А: вкладка «'.$label.'»', '/~sxx/cms/admin-cms-company/'.$tab.'?pk='.$A->id);
        }
        $mustSee('Компания А: своя сделка', '/~sxx/cms/admin-cms-company/leads?pk='.$A->id, $own->name);
        $mustSee('Компания А: лента, свой комментарий', '/~sxx/cms/admin-cms-company/view?pk='.$A->id, AUDIT_PREFIX.'комментарий своей сделки '.$uniq);
        $mustSee('Своя сделка: карточка', '/~sxx/cms/admin-cms-lead/view?pk='.$own->id, $own->name);
        if ($leadLinks) {
            // What is tied to his deal: «своё» in the company tabs, the sections and the tabs of the deal card;
            // the tabs of the other deal stay closed with the deal.
            $ownLinked = [
                'deals' => ['Услуги', '/~sxx/cms/admin-cms-deal/index', $linked['own']['service']->name],
                'bills' => ['Счета', '/~sxx/cms/admin-cms-bill/index', '91 342'],
                'payments' => ['Платежи', '/~sxx/shop/admin-payment/index', '81 342'],
                'documents' => ['Документы', '/~sxx/cms/admin-cms-document/index', $linked['own']['document']->description],
            ];
            foreach ($ownLinked as $tab => [$label, $section, $marker]) {
                $mustSee('Своя сделка: вкладка «'.$label.'»', '/~sxx/cms/admin-cms-lead/'.$tab.'?pk='.$own->id, $marker);
                $mustSee('Компания А: вкладка «'.$label.'», по своей сделке', '/~sxx/cms/admin-cms-company/'.$tab.'?pk='.$A->id, $marker);
                $mustSee('Раздел «'.$label.'», по своей сделке', $section, $marker);
                $page('Своя сделка: вкладка «'.$label.'»', '/~sxx/cms/admin-cms-lead/'.$tab.'?pk='.$own->id);
                $closed('Чужая сделка: вкладка «'.$label.'»', '/~sxx/cms/admin-cms-lead/'.$tab.'?pk='.$foreign->id, '');
            }
        }
        // the level decides only changing the client data: "edit" may, "deal" may not
        [$code] = $http('/~sxx/cms/admin-cms-company/update?pk='.$A->id);
        $mayEdit = $auditLevel !== CrmAccess::LEVEL_DEAL;
        $results[] = [$levelTag.'Компания А: правка данных', 'GET update → '.$code, ($code === 200) === $mayEdit ? 'ok' : 'FAIL',
            ($code === 200) === $mayEdit ? '' : ($mayEdit ? 'правка не открывается' : 'правка открывается')];
        // the person B and its tabs
        foreach (['view' => 'Профиль и лента', 'leads' => 'Сделки', 'bills' => 'Счета', 'payments' => 'Платежи', 'tasks' => 'Задачи',
                     'orders' => 'Заказы', 'checks' => 'Чеки', 'log' => 'Журнал'] as $tab => $label) {
            $page('Клиент Б: вкладка «'.$label.'»', '/~sxx/cms/admin-user/'.$tab.'?pk='.$person->id);
        }
        // the own deal: its card must not pull the other deals or the company's finance
        $page('Своя сделка: карточка и лента', '/~sxx/cms/admin-cms-lead/view?pk='.$own->id);

        // --- the pool company before «Взять в работу» ---
        [$code, $poolCard] = $http('/~sxx/cms/admin-cms-company/view?pk='.$pool->id);
        $report('Компания из пула: карточка', 'GET view → '.$code, $code === 200 && (bool)$found($poolCard, ['сделка пула', 'коммент. сделки пула', 'счёт пула']),
            implode(', ', $found($poolCard, ['сделка пула', 'коммент. сделки пула', 'счёт пула'])));
        foreach (['leads', 'deals', 'bills', 'documents', 'payments', 'tasks', 'telephony', 'log'] as $tab) {
            $closed('Компания из пула: вкладка '.$tab, '/~sxx/cms/admin-cms-company/'.$tab.'?pk='.$pool->id, '');
        }
        $closed('Компания из пула: сделка по ссылке', '/~sxx/cms/admin-cms-lead/view?pk='.$poolLead->id, $poolLead->name);

        // --- the protected company without a link ---
        foreach (['view', 'leads', 'deals', 'bills', 'documents', 'payments', 'tasks', 'telephony', 'log', 'crm-access'] as $tab) {
            $closed('Защищённая компания: '.$tab, '/~sxx/cms/admin-cms-company/'.$tab.'?pk='.$protected->id, '');
        }
        $closed('Защищённая: сделка по ссылке', '/~sxx/cms/admin-cms-lead/view?pk='.$protectedLead->id, '');
        $closed('Защищённая: счёт по ссылке', '/~sxx/cms/admin-cms-bill/view?pk='.$billProt->id, '');
        $closed('Защищённая: платёж по ссылке', '/~sxx/shop/admin-payment/view?pk='.$payProt->id, '');
        $closed('Защищённая: изменить счёт', '/~sxx/cms/admin-cms-bill/update?pk='.$billProt->id, '');
        $closed('Защищённая: обновить основание счёта', '/~sxx/cms/admin-cms-bill/contract-basis?pk='.$billProt->id, '');
        $closed('Защищённая: изменить платёж', '/~sxx/shop/admin-payment/update?pk='.$payProt->id, '');
        $closed('Защищённая: задача по ссылке', '/~sxx/cms/admin-cms-task/view?pk='.$taskProt->id, '');
        $closed('Защищённая: звонок по ссылке', '/~sxx/cms/admin-cms-telephony-call/view?pk='.$callProt, '');
        $closed('Защищённая: письмо по ссылке', '/~sxx/cmsCommunication/admin-cms-comm-message/view?pk='.$letterProt, '');
        // the duplicate search names the client but must not open it
        [$code, $dup] = $http('/~sxx/cms/admin-cms-company/duplicate-check?for=company&q='.urlencode($protected->name), null, true);
        $report('Поиск повторов: защищённая компания', 'GET duplicate-check?q= → '.$code,
            (bool)preg_match('~admin-cms-company/view[^"\']*pk(?:=|%3D)'.$protected->id.'(?!\d)~', $dup), 'по договору — только название и ответственный');

        // --- autocomplete of the forms: every AjaxSelect of the create forms, asked for the audit records ---
        $forms = [
            'Счёт: новый' => '/~sxx/cms/admin-cms-bill/create',
            'Документ: новый' => '/~sxx/cms/admin-cms-document/create',
            'Платёж: новый' => '/~sxx/shop/admin-payment/create',
            'Задача: новая' => '/~sxx/cms/admin-cms-task/create',
            'КП: новое' => '/~sxx/cmsProposal/admin-cms-proposal/create',
            'Сделка: новая' => '/~sxx/cms/admin-cms-lead/create',
            'Услуга: новая' => '/~sxx/cms/admin-cms-deal/create',
        ];
        foreach ($forms as $place => $path) {
            [$code, $form] = $http($path);
            if ($code !== 200) {
                $report('Автодополнение: '.$place, 'GET '.$path.' → '.$code, false, 'форма недоступна');
                continue;
            }
            preg_match_all('~ajaxid(?:=|%3D)([\w-]+)~', $form, $m);
            $ids = array_unique($m[1]);
            $hits = [];
            foreach ($ids as $ajaxId) {
                foreach ([$uniq, $service->name, $foreign->name, '91337', '81337'] as $q) {
                    $sep = strpos($path, '?') === false ? '?' : '&';
                    [$c2, $json] = $http($path.$sep.'ajaxid='.$ajaxId.'&q='.urlencode($q), null, true);
                    $hits = array_merge($hits, array_map(static fn($h) => $h.' ('.$ajaxId.')', $found($json)));
                }
            }
            $report('Автодополнение: '.$place, count($ids).' полей выбора, q='.$uniq.' и имена услуги и чужой сделки', (bool)$hits, implode(', ', array_unique($hits)));
        }
        // a value of a hidden record put into a form shows its name (AjaxSelectModel::valueCallback)
        [$code, $form] = $http('/~sxx/cms/admin-cms-bill/create?ShopBill%5Bcms_company_id%5D='.$protected->id);
        $report('Форма счёта с id защищённой компании', 'GET bill/create?ShopBill[cms_company_id]= → '.$code,
            $code === 200 && mb_strpos($form, $protected->name) !== false, 'название скрытой компании в поле выбора');
        [$code, $form] = $http('/~sxx/cms/admin-cms-task/create?CmsTask%5Bcms_lead_id%5D='.$foreign->id);
        $report('Форма задачи с id чужой сделки', 'GET task/create?CmsTask[cms_lead_id]= → '.$code,
            $code === 200 && mb_strpos($form, $foreign->name) !== false, 'название чужой сделки в поле выбора');

        // --- notifications: the bell of the employee shows only his own ---
        $page('Уведомления (колокольчик)', '/~sxx/cms/admin-profile/notifications');

        @unlink($jar);

        // ============ REST / MCP in the employee's name ============
        Yii::$app->user->setIdentity($worker);
        $token = new \skeeks\cms\oauth2\models\CmsOauthAccessToken(['scopes' => json_encode(array_values(Yii::$app->oauth2Server->resources['cms-rest-api']['scopes']))]);
        $tool = static function (string $name, array $arguments) use ($token) {
            try {
                return ['ok', Yii::$app->cmsMcp->executeTool($name, $arguments, $token, ['transport' => 'test'])];
            } catch (\Throwable $e) {
                // A refusal is what a service says to the caller (exactly yii\base\Exception, a UserException or an
                // InvalidArgumentException of a service); an error of PHP or of the database means the tool broke —
                // the place was not checked.
                $refusal = get_class($e) === \yii\base\Exception::class || $e instanceof \yii\base\UserException
                    || get_class($e) === \InvalidArgumentException::class || $e instanceof \yii\base\InvalidArgumentException;

                return [$refusal ? 'error' : 'broken', ($refusal ? '' : get_class($e).': ').$e->getMessage()];
            }
        };
        $json = static fn($v) => str_replace(["\xC2\xA0"], ' ', json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $byId = [
            'cms_lead_get' => ['id' => $foreign->id], 'cms_deal_get' => ['id' => $service->id], 'shop_bill_get' => ['id' => $billA->id],
            'shop_payment_get' => ['id' => $payA->id], 'shop_document_get' => ['id' => $docA->id], 'cms_proposal_get' => ['id' => $kpForeign],
            'cms_task_get' => ['id' => $taskForeign->id], 'cms_telephony_call_get' => ['id' => $callId], 'cms_comm_message_get' => ['id' => $letterForeign],
            'cms_company_get' => ['id' => $protected->id],
        ];
        if ($contractA) {
            // Д1-4: a contract of another employee is not given by id.
            $byId['cms_contract_get'] = ['id' => $contractA->id];
        }
        $byIdProtected = ['shop_bill_get' => ['id' => $billProt->id], 'shop_payment_get' => ['id' => $payProt->id], 'cms_task_get' => ['id' => $taskProt->id]];
        foreach ($byIdProtected as $name => $args) {
            [$status] = $tool($name, $args);
            $report('MCP '.$name.' (защищённая компания без доступа)', 'executeTool id='.$args['id'], $status === 'ok', $status === 'ok' ? 'вернул запись' : '');
        }
        $names = array_keys(Yii::$app->cmsMcp->getTools());
        foreach ($byId as $name => $args) {
            if (!in_array($name, $names, true)) {
                continue;
            }
            [$status, $out] = $tool($name, $args);
            if ($status === 'broken') {
                $broken('MCP '.$name.' (чужая запись)', 'executeTool id='.$args['id'], mb_substr((string)$out, 0, 160));
                continue;
            }
            $report('MCP '.$name.' (чужая запись)', 'executeTool id='.$args['id'], $status === 'ok', $status === 'ok' ? 'вернул запись' : '');
        }
        $lists = [
            'cms_lead_list' => ['q' => $uniq], 'cms_deal_list' => ['cms_company_id' => $A->id], 'shop_bill_list' => ['cms_company_id' => $A->id],
            'shop_payment_list' => ['cms_company_id' => $A->id], 'shop_document_list' => ['cms_company_id' => $A->id],
            'cms_proposal_list' => ['cms_company_id' => $A->id], 'cms_task_list' => ['cms_company_id' => $A->id],
            'cms_telephony_call_list' => ['cms_company_id' => $A->id], 'cms_comm_message_list' => ['q' => $uniq],
            // `model_code` of the journal is the class of the record (Д1-12: 'company' selected nothing).
            'cms_log_list' => ['model_code' => $A->skeeksModelCode, 'model_id' => $A->id, 'limit' => 100],
            'cms_company_list' => ['q' => $uniq],
            'cms_company_get' => ['id' => $A->id],
            'cms_lead_get' => ['id' => $own->id],
            'cms_company_timeline_get' => ['id' => $A->id],
            'cms_crm_history_get' => ['record_type' => 'company', 'record_id' => $A->id, 'limit' => 100],
            'cms_crm_client_overview_get' => ['record_type' => 'company', 'record_id' => $A->id],
            'cms_crm_client_overview_list' => ['q' => $uniq],
        ];
        if ($contractA && in_array('cms_contract_list', $names, true)) {
            // Д1-4: the contracts of the client, and his own service under the administrator's contract (the contract is not named).
            $lists['cms_contract_list'] = ['cms_company_id' => $A->id, 'with_children' => 1];
            // Д1-5: his own contract and agreement — the related foreign contracts are not named, their files are not given.
            foreach (['свой договор, заменяющий чужой' => $contractOwn, 'своё соглашение к чужому договору' => $contractAddendum] as $what => $one) {
                [$status, $out] = $tool('cms_contract_get', ['id' => (int)$one->id]);
                if ($status !== 'ok') {
                    $results[] = [$levelTag.'MCP cms_contract_get ('.$what.', должно быть видно)', 'executeTool id='.$one->id, 'FAIL', mb_substr((string)$out, 0, 160)];
                    continue;
                }
                $hits = $found($json($out), ['договор А', 'договор Б', 'чужое приложение']);
                if (preg_match('~"(parent_id|replaces_contract_id)":'.(int)$contractA->id.'(?!\d)~', $json($out))) {
                    $hits[] = 'id скрытого договора';
                }
                $report('MCP cms_contract_get ('.$what.')', 'executeTool id='.$one->id, (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
            }
            if (in_array('cms_storage_file_get', $names, true) && $auditVersion) {
                // Д2-2: the generated file of the foreign contract and the file of a template edition.
                foreach (['сформированный файл чужого договора' => $contractAGenerated, 'файл редакции шаблона' => (int)$auditVersion->storage_file_id]
                    + ($contractAPdf ? ['PDF чужого договора' => $contractAPdf] : []) as $what => $fileId) {
                    [$status, $out] = $tool('cms_storage_file_get', ['id' => $fileId]);
                    if ($status === 'broken') {
                        $broken('MCP cms_storage_file_get ('.$what.')', 'executeTool id='.$fileId, mb_substr((string)$out, 0, 160));
                    } else {
                        $report('MCP cms_storage_file_get ('.$what.')', 'executeTool id='.$fileId, $status === 'ok', $status === 'ok' ? 'вернул файл' : '');
                    }
                }
            }
            if (in_array('cms_storage_file_list', $names, true) && $auditVersion) {
                // The common list of the API: neither the files of the editions nor the generated file (they are the newest files).
                [$status, $out] = $tool('cms_storage_file_list', ['limit' => 100]);
                if ($status !== 'ok') {
                    $broken('MCP cms_storage_file_list (файлы редакций шаблонов, сформированный файл чужого договора)', 'executeTool limit=100', mb_substr((string)$out, 0, 160));
                } else {
                    $ids = array_map('intval', array_column($out['items'] ?? [], 'id'));
                    $hit = array_intersect($ids, array_filter([(int)$auditVersion->storage_file_id, (int)$auditOffVersion->storage_file_id, $contractAGenerated, $contractAPdf]));
                    $report('MCP cms_storage_file_list (файлы редакций шаблонов, сформированный файл чужого договора)', 'executeTool limit=100', (bool)$hit, $hit ? 'в списке: '.implode(', ', $hit) : '');
                }
            }
            if ($contractA && in_array('cms_contract_get', $names, true) && $auditVersion) {
                // …and the employee's own contract through the API does not carry the values of the marks or the error of a foreign one.
                [$status, $out] = $tool('cms_contract_get', ['id' => $contractOwn->id]);
                $text = $status === 'ok' ? $json($out) : '';
                if ($status !== 'ok') {
                    $broken('MCP cms_contract_get (свой договор): нет данных генерации чужого', 'executeTool id='.$contractOwn->id, mb_substr((string)$out, 0, 160));
                } else {
                    $said = mb_strpos($text, $generationError) !== false || mb_strpos($text, (string)$contractA->number) !== false;
                    $report('MCP cms_contract_get (свой договор): нет данных генерации чужого', 'executeTool id='.$contractOwn->id, $said, $said ? 'названо' : '');
                }
            }
            if (in_array('cms_storage_file_get', $names, true)) {
                [$status, $out] = $tool('cms_storage_file_get', ['id' => $contractAFile]);
                if ($status === 'broken') {
                    $broken('MCP cms_storage_file_get (файл чужого договора)', 'executeTool id='.$contractAFile, mb_substr((string)$out, 0, 160));
                } else {
                    $report('MCP cms_storage_file_get (файл чужого договора)', 'executeTool id='.$contractAFile, $status === 'ok', $status === 'ok' ? 'вернул файл' : '');
                }
            }
            if ($leadLinks && CmsDeal::hasContractColumn()) {
                // Only the contract markers: the name of his own service legitimately repeats the marker of the foreign one.
                [$status, $out] = $tool('cms_deal_get', ['id' => $linked['own']['service']->id]);
                $hits = $status === 'ok' ? $found($json($out), ['договор А', 'договор Б']) : [];
                $report('MCP cms_deal_get (своя услуга под чужим договором)', 'executeTool id='.$linked['own']['service']->id, (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
            }
        }
        // Д1-12: the journal read without a card. Every call proves itself: the administrator gets the control entry
        // of the hidden contract by the same arguments — otherwise the place is not checked (a filter that selects
        // nothing looks like «no leak»).
        if ($contractALog && $contractOwnLog && in_array('cms_log_list', $names, true) && in_array('cms_log_get', $names, true)) {
            $feedTypes = \skeeks\cms\contract\ContractFeed::class;
            $journal = [
                'cms_log_list (журнал компании А)' => ['cms_log_list', ['model_code' => $A->skeeksModelCode, 'model_id' => (int)$A->id, 'limit' => 100]],
                'cms_log_list (тип «Договор отправлен»)' => ['cms_log_list', ['log_type' => $feedTypes::TYPE_SENT, 'cms_company_id' => (int)$A->id]],
                'cms_log_list (поиск по номеру договора)' => ['cms_log_list', ['q' => (string)$contractA->number]],
                'cms_log_list (поиск по документу ЭДО)' => ['cms_log_list', ['q' => 'audit-'.$uniq]],
                'cms_log_get (запись чужого договора)' => ['cms_log_get', ['id' => (int)$contractALog->id]],
            ] + ($contractARecallLog ? [
                // Д2-2а: the entry about a recalled sending of a hidden contract — by its type and by its id.
                'cms_log_list (тип «Отправка договора отозвана»)' => ['cms_log_list', ['log_type' => $feedTypes::TYPE_SEND_RECALLED, 'cms_company_id' => (int)$A->id]],
                'cms_log_get (запись об отзыве отправки чужого договора)' => ['cms_log_get', ['id' => (int)$contractARecallLog->id]],
            ] : []) + [
                // Д1-14: the history of the client reads the same feed.
                'cms_crm_history_get (отметки чужого договора)' => ['cms_crm_history_get', ['record_type' => 'company', 'record_id' => (int)$A->id, 'limit' => 100]],
            ];
            foreach ($journal as $place => [$name, $args]) {
                Yii::$app->user->setIdentity($admin);
                CrmAccess::instance()->resetMemo();
                [$adminStatus, $adminOut] = $tool($name, $args);
                Yii::$app->user->setIdentity($worker);
                CrmAccess::instance()->resetMemo();
                if ($adminStatus !== 'ok' || (!$found($json($adminOut), ['договор А']) && mb_strpos($json($adminOut), 'audit-'.$uniq) === false)) {
                    $broken('MCP '.$place, 'executeTool '.http_build_query($args), 'проверка пустая: администратор контрольную запись этим запросом не получает');
                    continue;
                }
                [$status, $out] = $tool($name, $args);
                if ($status === 'broken') {
                    $broken('MCP '.$place, 'executeTool '.http_build_query($args), mb_substr((string)$out, 0, 160));
                    continue;
                }
                $hits = $status === 'ok' ? $found($json($out), ['договор А']) : [];
                if ($status === 'ok' && mb_strpos($json($out), 'audit-'.$uniq) !== false) {
                    $hits[] = 'документ ЭДО';
                }
                $report('MCP '.$place, 'executeTool '.http_build_query($args), (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
            }
            // The id of the hidden contract in the data of an entry of his own contract (the review, п. 8).
            $otherId = '~"other_contract_id":"?'.(int)$contractA->id.'(?!\d)~';
            Yii::$app->user->setIdentity($admin);
            CrmAccess::instance()->resetMemo();
            [$adminStatus, $adminOut] = $tool('cms_log_get', ['id' => (int)$contractOwnLog->id]);
            Yii::$app->user->setIdentity($worker);
            CrmAccess::instance()->resetMemo();
            foreach (['cms_log_get (запись своего договора: id заменённого чужого)' => ['cms_log_get', ['id' => (int)$contractOwnLog->id]],
                         'cms_log_list (записи своего договора: id заменённого чужого)' => ['cms_log_list', ['log_type' => $feedTypes::TYPE_REPLACES, 'cms_company_id' => (int)$A->id]],
                         'cms_company_timeline_get (id заменённого чужого договора)' => ['cms_company_timeline_get', ['id' => (int)$A->id, 'limit' => 100]]] as $place => [$name, $args]) {
                if ($adminStatus !== 'ok' || !preg_match($otherId, $json($adminOut))) {
                    $broken('MCP '.$place, 'executeTool '.http_build_query($args), 'проверка пустая: администратор id заменённого договора в записи не получает');
                    continue;
                }
                [$status, $out] = $tool($name, $args);
                if ($status === 'broken') {
                    $broken('MCP '.$place, 'executeTool '.http_build_query($args), mb_substr((string)$out, 0, 160));
                    continue;
                }
                $leak = $status === 'ok' && preg_match($otherId, $json($out));
                $report('MCP '.$place, 'executeTool '.http_build_query($args), (bool)$leak, $leak ? 'видно: id скрытого договора' : '');
            }
            // His own contract's entry stays readable: the rule hides the hidden, not everything.
            [$status] = $tool('cms_log_get', ['id' => (int)$contractOwnLog->id]);
            $results[] = [$levelTag.'MCP cms_log_get (запись своего договора, должно быть видно)', 'executeTool id='.(int)$contractOwnLog->id,
                $status === 'ok' ? 'ok' : 'FAIL', $status === 'ok' ? '' : 'НЕ ВИДНО своего'];
        }
        foreach ($lists as $name => $args) {
            if (!in_array($name, $names, true)) {
                $report('MCP '.$name, 'нет такого инструмента', false, 'пропущен');
                continue;
            }
            [$status, $out] = $tool($name, $args);
            if ($status === 'broken') {
                $broken('MCP '.$name, 'executeTool '.http_build_query($args), mb_substr((string)$out, 0, 160));
                continue;
            }
            $hits = $status === 'ok' ? $found($json($out)) : [];
            $report('MCP '.$name, 'executeTool '.http_build_query($args).($status === 'ok' ? '' : ' → ошибка: '.mb_substr($out, 0, 80)), (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
        }
        if ($leadLinks) {
            // The records of the other deal: neither by id nor by the filter of the deal; his own deal's — seen.
            foreach (['cms_deal_get' => 'service', 'shop_bill_get' => 'bill', 'shop_payment_get' => 'payment', 'shop_document_get' => 'document'] as $name => $kind) {
                [$status] = $tool($name, ['id' => $linked['foreign'][$kind]->id]);
                $report('MCP '.$name.' (запись чужой сделки)', 'executeTool id='.$linked['foreign'][$kind]->id, $status === 'ok', $status === 'ok' ? 'вернул запись' : '');
                [$status] = $tool($name, ['id' => $linked['own'][$kind]->id]);
                $results[] = [$levelTag.'MCP '.$name.' (запись своей сделки, должно быть видно)', 'executeTool id='.$linked['own'][$kind]->id,
                    $status === 'ok' ? 'ok' : 'FAIL', $status === 'ok' ? '' : 'НЕ ВИДНО своего'];
            }
            // Д1-11 (Б1): the whole answer of his own records under a hidden contract — the nested documents of the
            // bill, the document with the stored basis, the service — never carries the number of that contract.
            if ($contractA && !empty($linked['own']['upd'])) {
                foreach (['shop_bill_get' => $linked['own']['bill']->id, 'shop_document_get' => $linked['own']['upd']->id, 'cms_deal_get' => $linked['own']['service']->id] as $name => $id) {
                    [$status, $out] = $tool($name, ['id' => (int)$id]);
                    $hits = $status === 'ok' ? $found($json($out), ['договор А']) : [];
                    $report('MCP '.$name.' (своя запись под чужим договором: весь ответ с вложенными)', 'executeTool id='.(int)$id.($status === 'ok' ? '' : ' → ошибка: '.mb_substr((string)$out, 0, 80)),
                        (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
                }
                [$status, $out] = $tool('shop_document_list', ['cms_company_id' => (int)$A->id, 'limit' => 100]);
                $hits = $status === 'ok' ? $found($json($out), ['договор А']) : [];
                $report('MCP shop_document_list (компания А: основания документов)', 'executeTool cms_company_id='.(int)$A->id, (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
                // Д1-13: the service is moved to work without a contract and the basis of the bill is refreshed — the
                // links of the УПД no longer lead to the contract whose number it stores. In a transaction that is
                // rolled back (the tools run in this process): the fixture of the pages stays as it was.
                if (method_exists('\skeeks\cms\shop\contract\BillContracts', 'documentSource')) {
                    $recalc = $db->beginTransaction();
                    try {
                        $db->createCommand()->update('cms_deal', ['cms_contract_id' => null], ['id' => (int)$linked['own']['service']->id])->execute();
                        \skeeks\cms\shop\contract\BillContracts::refresh(ShopBill::findOne((int)$linked['own']['bill']->id));
                        $after = ['shop_bill_get' => ['id' => (int)$linked['own']['bill']->id], 'shop_document_get' => ['id' => (int)$linked['own']['upd']->id],
                            'shop_document_list' => ['cms_company_id' => (int)$A->id, 'limit' => 100], 'cms_deal_get' => ['id' => (int)$linked['own']['service']->id]];
                        Yii::$app->user->setIdentity($admin);
                        CrmAccess::instance()->resetMemo();
                        [$adminStatus, $adminOut] = $tool('shop_document_get', $after['shop_document_get']);
                        Yii::$app->user->setIdentity($worker);
                        CrmAccess::instance()->resetMemo();
                        $proved = $adminStatus === 'ok' && $found($json($adminOut), ['договор А'])
                            && \skeeks\cms\shop\contract\BillContracts::documentContractIds(ShopDocument::findOne((int)$linked['own']['upd']->id)) === [];
                        foreach ($after as $name => $args) {
                            $place = 'MCP '.$name.' (свой УПД после пересчёта основания счёта: исходный договор)';
                            if (!$proved) {
                                $broken($place, 'executeTool '.http_build_query($args), 'проверка пустая: после пересчёта УПД не хранит номер договора или связь с договором осталась');
                                continue;
                            }
                            [$status, $out] = $tool($name, $args);
                            if ($status === 'broken') {
                                $broken($place, 'executeTool '.http_build_query($args), mb_substr((string)$out, 0, 160));
                                continue;
                            }
                            $hits = $status === 'ok' ? $found($json($out), ['договор А']) : [];
                            if ($status === 'ok' && mb_strpos($json($out), 'basis_source') !== false) {
                                $hits[] = 'служебные источники основания';
                            }
                            $report($place, 'executeTool '.http_build_query($args), (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
                        }
                    } finally {
                        $recalc->rollBack();
                        Yii::$app->user->setIdentity($worker);
                        CrmAccess::instance()->resetMemo();
                    }
                }
                // Д1-14. Two more places that keep the requisites of a contract, both in a transaction that is rolled back
                // (the tools run in this process) and both proved under the administrator.
                if (method_exists('\\skeeks\\cms\\shop\\contract\\BillContracts', 'sourceValue') && class_exists('\\skeeks\\cms\\mcp\\services\\CmsActivityService')) {
                    $asUser = static function ($user) {
                        Yii::$app->user->setIdentity($user);
                        CrmAccess::instance()->resetMemo();
                    };
                    $checkTools = static function (array $d14Calls, callable $leak, string $suffix) use ($tool, $json, $report, $broken) {
                        foreach ($d14Calls as $name => $args) {
                            $place = 'MCP '.$name.' ('.$suffix.')';
                            [$status, $out] = $tool($name, $args);
                            if ($status === 'broken') {
                                $broken($place, 'executeTool '.http_build_query($args), mb_substr((string)$out, 0, 160));
                                continue;
                            }
                            $hits = $status === 'ok' ? $leak($json($out)) : [];
                            $report($place, 'executeTool '.http_build_query($args), (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
                        }
                    };
                    $mine = $linked['own'];
                    $docCode = $mine['upd']->skeeksModelCode;
                    // 1. The journal of the document: an entry as it was written before the fix (the whole document data).
                    $journalTx = $db->beginTransaction();
                    try {
                        $asUser($admin);
                        $edited = ShopDocument::findOne((int)$mine['upd']->id);
                        $data = (array)$edited->document_data;
                        $data['upd']['status'] = '1';
                        $edited->document_data = $data;
                        $edited->comment_after = AUDIT_PREFIX.'правка УПД';
                        $edited->save();
                        $rawData = (array)ShopDocument::findOne((int)$mine['upd']->id)->document_data;
                        $oldEntry = new CmsLog(['log_type' => CmsLog::LOG_TYPE_UPDATE, 'model_code' => $docCode, 'model_id' => (int)$mine['upd']->id, 'model_as_text' => (string)$edited->asText]);
                        $oldEntry->data = ['document_data' => ['name' => 'Специфичные данные документа', 'value' => $rawData, 'as_text' => $rawData, 'old_value' => $rawData, 'old_as_text' => $rawData]];
                        $oldEntry->save(false);
                        [$adminStatus, $adminOut] = $tool('cms_log_get', ['id' => (int)$oldEntry->id]);
                        $proved = $adminStatus === 'ok' && $found($json($adminOut), ['договор А']) && mb_strpos($json($adminOut), 'basis_source') !== false;
                        require_once Yii::getAlias('@skeeks/cms/shop/migrations/m261211_190000__update_cms_log__document_basis.php');
                        (new m261211_190000__update_cms_log__document_basis(['db' => $db, 'compact' => true]))->safeUp();
                        $asUser($worker);
                        $d14Calls = ['cms_log_list' => ['model_code' => $docCode, 'model_id' => (int)$mine['upd']->id, 'limit' => 100], 'cms_log_get' => ['id' => (int)$oldEntry->id],
                            'cms_company_timeline_get' => ['id' => (int)$A->id, 'limit' => 100]];
                        if (!$proved) {
                            foreach ($d14Calls as $name => $args) {
                                $broken('MCP '.$name.' (журнал своего УПД: основание и источники)', 'executeTool '.http_build_query($args), 'проверка пустая: накопленная запись журнала номер основания администратору не отдаёт');
                            }
                        } else {
                            $checkTools($d14Calls, static function (string $body) use ($found) {
                                $hits = $found($body, ['договор А']);
                                if (mb_strpos($body, 'basis_source') !== false) {
                                    $hits[] = 'служебные источники основания';
                                }

                                return $hits;
                            }, 'журнал своего УПД: основание и источники');
                        }
                    } catch (\Throwable $e) {
                        $broken('MCP журнал своего УПД (основание и источники)', 'заготовка', mb_substr(get_class($e).': '.$e->getMessage(), 0, 160));
                    } finally {
                        $journalTx->rollBack();
                        $asUser($worker);
                    }
                    // Д1-16. The basis of a stored document corrected to a contract: first «Счёт» (no sources), then
                    // «Договор № …» of another contract of the client the employee does not see.
                    $d16Tx = $db->beginTransaction();
                    try {
                        $asUser($admin);
                        $d16Contract = $contractOf(['cms_company_id' => $A->id], 'договор, вписанный правкой', 'ПРАВКА', (int)$admin->id);
                        $d16Number = (string)$d16Contract->number;
                        $d16Set = static function (array $upd, string $waybill) use ($mine) {
                            $d16Doc = ShopDocument::findOne((int)$mine['upd']->id);
                            $d16Data = (array)$d16Doc->document_data;
                            $d16Data['upd'] = $upd + (array)($d16Data['upd'] ?? []);
                            unset($d16Data['upd']['base_documents']);
                            $d16Data['waybill']['base_document'] = $waybill;
                            $d16Doc->document_data = $d16Data;
                            if (!$d16Doc->save()) {
                                throw new RuntimeException(json_encode($d16Doc->errors, JSON_UNESCAPED_UNICODE));
                            }
                        };
                        $d16Set(['base_document_name' => 'Счет', 'base_document_number' => '1', 'base_document_date' => '2031-01-01'], 'Оплата по счёту');
                        $d16Set(['base_document_name' => 'Договор', 'base_document_number' => $d16Number, 'base_document_date' => ''], 'Договор №'.$d16Number);
                        [$adminStatus, $adminOut] = $tool('shop_document_get', ['id' => (int)$mine['upd']->id]);
                        $asUser($worker);
                        $d16Calls = ['shop_document_get' => ['id' => (int)$mine['upd']->id], 'shop_document_list' => ['cms_company_id' => (int)$A->id, 'limit' => 100],
                            'shop_bill_get' => ['id' => (int)$mine['bill']->id], 'cms_deal_get' => ['id' => (int)$mine['service']->id]];
                        if ($adminStatus !== 'ok' || mb_strpos($json($adminOut), $d16Number) === false) {
                            foreach ($d16Calls as $name => $args) {
                                $broken('MCP '.$name.' (свой УПД: основание исправлено на чужой договор)', 'executeTool '.http_build_query($args), 'проверка пустая: администратор вписанный номер договора не получает');
                            }
                        } else {
                            $checkTools($d16Calls, static fn(string $body): array => mb_strpos($body, $d16Number) !== false ? ['номер договора, вписанного правкой'] : [],
                                'свой УПД: основание исправлено на чужой договор');
                        }
                    } catch (\Throwable $e) {
                        $broken('MCP свой УПД: основание исправлено на чужой договор', 'заготовка', mb_substr(get_class($e).': '.$e->getMessage(), 0, 160));
                    } finally {
                        $d16Tx->rollBack();
                        $asUser($worker);
                    }
                    // 2. An УПД by a contract without a number: only the date of the contract is stored.
                    $bareTx = $db->beginTransaction();
                    try {
                        $asUser($admin);
                        $bare = $contractOf(['cms_company_id' => $A->id], 'договор без номера', 'БЕЗНОМЕРА', (int)$admin->id);
                        $db->createCommand()->update(CmsContract::tableName(), ['number' => '', 'contract_date' => '2031-07-19'], ['id' => (int)$bare->id])->execute();
                        $db->createCommand()->insert(\skeeks\cms\models\CmsContractSend::tableName(), ['cms_contract_id' => (int)$bare->id, 'sent_at' => time() - 86400 * 20,
                            'method' => \skeeks\cms\models\CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'audit-bare-'.$uniq, 'created_at' => time()])->execute();
                        $db->createCommand()->update('cms_deal', ['cms_contract_id' => (int)$bare->id], ['id' => (int)$mine['service']->id])->execute();
                        \skeeks\cms\shop\contract\BillContracts::refresh(ShopBill::findOne((int)$mine['bill']->id));
                        $bareUpd = ShopDocument::createFromBill(ShopBill::findOne((int)$mine['bill']->id), ShopDocument::TYPE_UPD);
                        $bareUpd->description = AUDIT_PREFIX.'УПД по договору без номера '.$uniq;
                        $bareUpd->status = ShopDocument::STATUS_ISSUED;
                        if (!$bareUpd->save()) {
                            throw new RuntimeException(json_encode($bareUpd->errors, JSON_UNESCAPED_UNICODE));
                        }
                        ShopDocument::updateAll(['created_by' => (int)$worker->id], ['id' => (int)$bareUpd->id]);
                        $dated = static fn(string $body): array => mb_strpos($body, '2031-07-19') !== false || mb_strpos($body, '19.07.2031') !== false ? ['дата договора без номера'] : [];
                        [$adminStatus, $adminOut] = $tool('shop_document_get', ['id' => (int)$bareUpd->id]);
                        $asUser($worker);
                        $d14Calls = ['shop_document_get' => ['id' => (int)$bareUpd->id], 'shop_document_list' => ['cms_company_id' => (int)$A->id, 'limit' => 100],
                            'shop_bill_get' => ['id' => (int)$mine['bill']->id], 'cms_deal_get' => ['id' => (int)$mine['service']->id],
                            'cms_log_list' => ['model_code' => $docCode, 'model_id' => (int)$bareUpd->id, 'limit' => 100]];
                        if ($adminStatus !== 'ok' || !$dated($json($adminOut))) {
                            foreach ($d14Calls as $name => $args) {
                                $broken('MCP '.$name.' (свой УПД по договору без номера)', 'executeTool '.http_build_query($args), 'проверка пустая: УПД не хранит дату договора или администратор её не получает');
                            }
                        } else {
                            $checkTools($d14Calls, $dated, 'свой УПД по договору без номера');
                        }
                    } catch (\Throwable $e) {
                        $broken('MCP свой УПД по договору без номера', 'заготовка', mb_substr(get_class($e).': '.$e->getMessage(), 0, 160));
                    } finally {
                        $bareTx->rollBack();
                        $asUser($worker);
                    }
                }
            }
            foreach (['cms_deal_list', 'shop_bill_list', 'shop_document_list'] as $name) {
                [$status, $out] = $tool($name, ['cms_lead_id' => $foreign->id]);
                $hits = $status === 'ok' ? $found($json($out)) : [];
                $report('MCP '.$name.' (по чужой сделке)', 'executeTool cms_lead_id='.$foreign->id.($status === 'ok' ? '' : ' → ошибка: '.mb_substr($out, 0, 80)), (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
            }

            // Writing (audit F1/F2/F6): a record of a hidden client, on another employee's deal, moved to a hidden
            // client keeping its deal — refused before any row, and the answer never names the hidden client.
            $writes = [
                'shop_bill' => ['shop_bill_create', 'shop_bill_update', ['amount' => 100, 'currency_code' => 'RUB', 'shop_pay_system_id' => 8, 'description' => AUDIT_PREFIX.'запись']],
                'shop_document' => ['shop_document_create', 'shop_document_update', ['type' => 'act', 'status' => 'draft', 'amount' => 100, 'currency_code' => 'RUB', 'description' => AUDIT_PREFIX.'запись']],
                'cms_deal' => ['cms_deal_create', 'cms_deal_update', ['name' => AUDIT_PREFIX.'запись', 'description' => '', 'cms_deal_type_id' => 13, 'currency_code' => 'RUB', 'amount' => 100]],
            ];
            $countFor = static fn(string $table, array $where) => (int)(new \yii\db\Query())->from($table)->where($where)->count();
            foreach ($writes as $table => [$createTool, $updateTool, $fields]) {
                foreach (['скрытой компании' => ['cms_company_id' => $protected->id], 'по чужой сделке' => ['cms_company_id' => $A->id, 'cms_lead_id' => $foreign->id],
                             'без своей сделки' => ['cms_company_id' => $A->id]] as $what => $attrs) {
                    $before = $countFor($table, $attrs);
                    [$status, $out] = $tool($createTool, ['attributes' => $fields + $attrs]);
                    $leaked = $status === 'ok' || $countFor($table, $attrs) !== $before || mb_strpos((string)$out, $protected->name) !== false;
                    $report('MCP '.$createTool.' ('.$what.')', 'executeTool → '.($status === 'ok' ? 'создано' : 'отказ'), $leaked, $leaked ? 'запись создана или имя раскрыто' : '');
                }
                $ownRecord = $linked['own'][$table === 'cms_deal' ? 'service' : ($table === 'shop_bill' ? 'bill' : 'document')];
                [$status, $out] = $tool($updateTool, ['id' => $ownRecord->id, 'attributes' => ['cms_company_id' => $protected->id]]);
                $moved = (int)(new \yii\db\Query())->select('cms_company_id')->from($table)->where(['id' => $ownRecord->id])->scalar() !== (int)$A->id;
                $leaked = $status === 'ok' || $moved || mb_strpos((string)$out, $protected->name) !== false;
                $report('MCP '.$updateTool.' (перенос записи своей сделки в скрытую компанию)', 'executeTool → '.($status === 'ok' ? 'сохранено' : 'отказ'), $leaked, $leaked ? 'перенесено или имя раскрыто' : '');
            }
            $before = $countFor('shop_payment', ['cms_company_id' => $protected->id]);
            [$status, $out] = $tool('shop_payment_create', ['attributes' => ['cms_company_id' => $protected->id, 'amount' => 100, 'currency_code' => 'RUB', 'is_debit' => 1,
                'shop_pay_system_id' => 8, 'comment' => AUDIT_PREFIX.'платёж', 'operation_at' => time()]]);
            $leaked = $status === 'ok' || $countFor('shop_payment', ['cms_company_id' => $protected->id]) !== $before || mb_strpos((string)$out, $protected->name) !== false;
            $report('MCP shop_payment_create (скрытой компании)', 'executeTool → '.($status === 'ok' ? 'создано' : 'отказ'), $leaked, $leaked ? 'запись создана или имя раскрыто' : '');

            // The same through the form, as the browser sends it: a pjax POST with a valid CSRF token
            // (a session of its own: the HTTP part above has removed its cookies).
            $jar = tempnam(sys_get_temp_dir(), 'crm-leak');
            $http('/site?id='.(int)$worker->id);
            [, $form] = $http('/~sxx/cms/admin-cms-deal/create');
            preg_match('~<meta name="csrf-param" content="([^"]+)">\s*<meta name="csrf-token" content="([^"]+)">~', $form, $csrf);
            $before = $countFor('cms_deal', ['cms_company_id' => $protected->id]);
            $curl = curl_init($base.'/~sxx/cms/admin-cms-deal/create');
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60, CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Host: '.(getenv('TEST_HTTP_HOST') ?: 'localhost:8080'), 'X-Requested-With: XMLHttpRequest', 'X-PJAX: true', 'X-PJAX-Container: #sx-pjax-form'],
                CURLOPT_POSTFIELDS => http_build_query([($csrf[1] ?? '_csrf') => ($csrf[2] ?? ''), 'CmsDeal' => ['cms_company_id' => $protected->id] + $writes['cms_deal'][2]])]);
            $body = html_entity_decode((string)curl_exec($curl), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $code = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curlError = curl_error($curl);
            curl_close($curl);
            $leaked = $countFor('cms_deal', ['cms_company_id' => $protected->id]) !== $before || mb_strpos($body, $protected->name) !== false
                || mb_strpos($body, CrmAccess::CLIENT_NOT_AVAILABLE) === false;
            $report('Форма услуги (POST с CSRF): скрытая компания', 'POST /~sxx/cms/admin-cms-deal/create → '.$code.($curlError ? ' ('.$curlError.')' : ''),
                $leaked, $leaked ? 'создано, имя раскрыто или нет отказа' : '');
            @unlink($jar);
        }
    }

    // ============ people: В's personal orders stay closed with any level of the company A, even "full" ============
    $foreignMarkers = [
        'личная сделка В' => $leadV->name, 'личная услуга В' => $serviceV->name, 'личный счёт В' => '92 337', 'личный платёж В' => '82 337',
        'личный документ В' => $docV->description, 'личное КП В' => AUDIT_PREFIX.'личное КП В '.$uniq, 'сумма сделки В' => '923 377',
        'коммент. личной сделки В' => AUDIT_PREFIX.'комментарий личной сделки В '.$uniq, 'коммент. личного счёта В' => AUDIT_PREFIX.'комментарий личного счёта В '.$uniq,
        'клиент Г' => $G->first_name, 'платёж Г' => '82 340', 'сделка Д' => $leadD->name, 'клиент Ж' => $Zh->first_name, 'платёж Ж' => '82 341',
    ] + ($contractV ? ['личный договор В' => $contractV->number] : []);
    $routes = [
        'личная сделка В' => ['admin-cms-lead', $leadV->id], 'личная услуга В' => ['admin-cms-deal', $serviceV->id],
        'личный счёт В' => ['admin-cms-bill', $billV->id], 'личный платёж В' => ['admin-payment', $payV->id],
        'личный документ В' => ['admin-cms-document', $docV->id], 'личное КП В' => ['admin-cms-proposal', $kpV],
        'клиент Г' => ['admin-user', $G->id], 'платёж Г' => ['admin-payment', $payG->id],
        'сделка Д' => ['admin-cms-lead', $leadD->id], 'клиент Ж' => ['admin-user', $Zh->id], 'платёж Ж' => ['admin-payment', $payZh->id],
    ] + ($contractV ? ['личный договор В' => ['admin-cms-contract', $contractV->id]] : []);
    $personV = ['личная сделка В', 'личная услуга В', 'личный счёт В', 'личный платёж В', 'личный документ В', 'личное КП В', 'сумма сделки В',
        'коммент. личной сделки В', 'коммент. личного счёта В', 'личный договор В'];
    CmsCompany2manager::updateAll(['access_level' => CrmAccess::LEVEL_DEAL], ['cms_company_id' => $A->id, 'cms_user_id' => $worker->id]);
    $mustSeeClient = static function (string $place, string $path, string $marker) use ($http, $report) {
        [$code, $body] = $http($path);
        $report($place.' (должно быть видно)', 'GET '.$path.' → '.$code, false, $code === 200 && mb_strpos($body, $marker) !== false ? '' : 'НЕ ВИДНО — проверить');
        return [$code, $body];
    };
    $mustFail = static function (string $place, string $how, bool $ok, string $why) use (&$results, &$levelTag) {
        $results[] = [$levelTag.$place, $how, $ok ? 'ok' : 'FAIL', $ok ? '' : $why];
    };
    foreach ([CrmAccess::LEVEL_DEAL, CrmAccess::LEVEL_EDIT, CrmAccess::LEVEL_FULL] as $auditLevel) {
        $levelTag = 'Люди ['.$auditLevel.'] ';
        CmsCompany2manager::updateAll(['access_level' => $auditLevel], ['cms_company_id' => $A->id, 'cms_user_id' => $worker->id]);
        $jar = tempnam(sys_get_temp_dir(), 'crm-leak');
        $http('/site?id='.(int)$worker->id);

        // В is seen as a contact of A, with the level of A for his data
        $mustSeeClient('Клиент В: карточка', '/~sxx/cms/admin-user/view?pk='.$V->id, $V->first_name);
        // «Свои сделки» and "edit" work only through their deals (owner's decision 29.10.2026): no record of the client itself.
        if ($auditLevel === CrmAccess::LEVEL_FULL) {
            $mustSeeClient('Клиент В: лента, комментарий клиента', '/~sxx/cms/admin-user/view?pk='.$V->id, AUDIT_PREFIX.'комментарий клиента В '.$uniq);
        } else {
            [$code, $body] = $http('/~sxx/cms/admin-user/view?pk='.$V->id);
            $seenComment = $code === 200 && mb_strpos($body, AUDIT_PREFIX.'комментарий клиента В '.$uniq) !== false;
            $report('Клиент В: лента без записей самого клиента', 'GET view → '.$code, $seenComment, $seenComment ? 'комментарий клиента виден' : '');
        }
        $mustSeeClient('Компания А: В среди людей', '/~sxx/cms/admin-cms-company/view?pk='.$A->id, $V->first_name);
        [$code] = $http('/~sxx/cms/admin-user/update?pk='.$V->id);
        $mayEdit = $auditLevel !== CrmAccess::LEVEL_DEAL;
        $mustFail('Клиент В: правка данных', 'GET admin-user/update → '.$code, ($code === 200) === $mayEdit, $mayEdit ? 'правка не открывается' : 'правка открывается');

        // ... but none of his personal orders
        foreach (['view' => 'Профиль и лента', 'leads' => 'Сделки', 'contracts' => 'Договоры', 'bills' => 'Счета', 'payments' => 'Платежи', 'tasks' => 'Задачи', 'log' => 'Журнал', 'crm-access' => 'Доступ'] as $tab => $label) {
            $page('Клиент В: вкладка «'.$label.'»', '/~sxx/cms/admin-user/'.$tab.'?pk='.$V->id, $personV);
        }
        foreach (['view' => 'Профиль и лента', 'leads' => 'Сделки', 'deals' => 'Услуги', 'contracts' => 'Договоры', 'bills' => 'Счета', 'documents' => 'Документы',
                     'payments' => 'Платежи', 'tasks' => 'Задачи', 'log' => 'Журнал'] as $tab => $label) {
            $page('Компания А: вкладка «'.$label.'», личное В', '/~sxx/cms/admin-cms-company/'.$tab.'?pk='.$A->id, $personV);
        }
        foreach (['Сделки: канбан' => '/~sxx/cms/admin-cms-lead/kanban?q='.urlencode($uniq), 'Сделки: таблица' => '/~sxx/cms/admin-cms-lead/index',
                     'Услуги' => '/~sxx/cms/admin-cms-deal/index', 'Договоры' => '/~sxx/cms/admin-cms-contract/index',
                     'Счета' => '/~sxx/cms/admin-cms-bill/index', 'Платежи' => '/~sxx/shop/admin-payment/index',
                     'Документы' => '/~sxx/cms/admin-cms-document/index', 'Предложения' => '/~sxx/cmsProposal/admin-cms-proposal/index',
                     'Клиенты' => '/~sxx/cms/admin-user/index'] as $place => $path) {
            [$code, $body] = $page('Раздел «'.$place.'»', $path);
            // the grid search (findex[q]) must not open his personal records either
            if ($code === 200 && preg_match('~_sx-export=~', $body)) {
                foreach ([$uniq, $V->first_name] as $q) {
                    $page('Раздел «'.$place.'»: поиск «'.$q.'»', $path.(strpos($path, '?') === false ? '?' : '&').http_build_query(['findex' => ['q' => $q]]));
                }
            }
        }
        foreach ([
                     'Личная сделка В' => '/~sxx/cms/admin-cms-lead/view?pk='.$leadV->id,
                     'Личная услуга В' => '/~sxx/cms/admin-cms-deal/view?pk='.$serviceV->id,
                     'Личный договор В' => '/~sxx/cms/admin-cms-contract/view?pk='.($contractV ? $contractV->id : 0),
                     'Личный счёт В' => '/~sxx/cms/admin-cms-bill/view?pk='.$billV->id,
                     'Личный счёт В: изменить' => '/~sxx/cms/admin-cms-bill/update?pk='.$billV->id,
                     'Личный платёж В' => '/~sxx/shop/admin-payment/view?pk='.$payV->id,
                     'Личный документ В' => '/~sxx/cms/admin-cms-document/view?pk='.$docV->id,
                     'Личное КП В' => '/~sxx/cmsProposal/admin-cms-proposal/view?pk='.$kpV,
                 ] as $place => $path) {
            $closed($place, $path, '');
        }
        @unlink($jar);

        foreach (['cms_lead_get' => $leadV->id, 'cms_deal_get' => $serviceV->id, 'shop_bill_get' => $billV->id, 'shop_payment_get' => $payV->id,
                     'shop_document_get' => $docV->id, 'cms_proposal_get' => $kpV] as $name => $id) {
            [$status] = $tool($name, ['id' => $id]);
            $report('MCP '.$name.' (личное В)', 'executeTool id='.$id, $status === 'ok', $status === 'ok' ? 'вернул запись' : '');
        }
        foreach ([
                     'cms_user_get' => ['id' => $V->id], 'cms_lead_list' => ['q' => $uniq], 'cms_deal_list' => ['cms_user_id' => $V->id],
                     'shop_bill_list' => ['cms_user_id' => $V->id], 'shop_payment_list' => ['cms_user_id' => $V->id],
                     'shop_document_list' => ['cms_user_id' => $V->id], 'cms_proposal_list' => ['cms_user_id' => $V->id],
                     'cms_company_get' => ['id' => $A->id], 'cms_company_timeline_get' => ['id' => $A->id],
                     'cms_crm_history_get' => ['record_type' => 'client', 'record_id' => $V->id, 'limit' => 100],
                     'cms_crm_client_overview_get' => ['record_type' => 'client', 'record_id' => $V->id],
                     'cms_crm_client_overview_list' => ['record_type' => 'client', 'q' => $uniq],
                 ] as $name => $args) {
            [$status, $out] = $tool($name, $args);
            $hits = $status === 'ok' ? $found($json($out), $personV) : [];
            $report('MCP '.$name.' (личное В)', 'executeTool '.http_build_query($args).($status === 'ok' ? '' : ' → ошибка: '.mb_substr($out, 0, 80)), (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
        }
    }
    CmsCompany2manager::updateAll(['access_level' => CrmAccess::LEVEL_DEAL], ['cms_company_id' => $A->id, 'cms_user_id' => $worker->id]);

    // ============ Г, Д, Е: do not depend on the level of A ============
    $levelTag = 'Люди ';
    $jar = tempnam(sys_get_temp_dir(), 'crm-leak');
    $http('/site?id='.(int)$worker->id);
    // Г: a protected person without a link — not in the list, the card is closed, the duplicate search only names him
    foreach (['view', 'leads', 'bills', 'payments', 'tasks', 'log', 'crm-access', 'update'] as $tab) {
        $closed('Клиент Г (защищён): '.$tab, '/~sxx/cms/admin-user/'.$tab.'?pk='.$G->id, '');
    }
    $closed('Клиент Г: личный платёж по ссылке', '/~sxx/shop/admin-payment/view?pk='.$payG->id, '');
    [$code, $dup] = $http('/~sxx/cms/admin-user/duplicate-check?for=client&q='.urlencode($G->first_name), null, true);
    $report('Поиск повторов: клиент Г', 'GET admin-user/duplicate-check?for=client&q= → '.$code,
        (bool)preg_match('~admin-user/view[^"\']*pk(?:=|%3D)'.$G->id.'(?!\d)~', $dup) || (bool)$found($dup, ['платёж Г']),
        mb_strpos($dup, $G->first_name) === false ? 'Г не найден по имени — проверка слабая' : 'по договору — только название и ответственный');
    [$code, $dup] = $http('/~sxx/cms/admin-cms-company/duplicate-check?for=client&q='.urlencode($G->first_name), null, true);
    $report('Поиск повторов из формы компании: клиент Г', 'GET admin-cms-company/duplicate-check?for=client&q= → '.$code,
        (bool)preg_match('~admin-user/view[^"\']*pk(?:=|%3D)'.$G->id.'(?!\d)~', $dup) || (bool)$found($dup, ['платёж Г']), '');
    // Д: no main responsible (old data; there is no general pool, owner's decision 29.10.2026, п. 13а) — closed to an
    // employee who is not a head of a department, no «Взять в работу».
    // The card of a client without a main one: a head sees it (п. 13а), an employee does not.
    $noMainCard = static function (string $place, string $path, string $marker) use ($isHead, $http, $closed, &$results, &$levelTag) {
        if (!$isHead) {
            return $closed($place, $path, $marker);
        }
        [$code, $body] = $http($path);
        $seen = $code === 200 && ($marker === '' || mb_strpos($body, $marker) !== false);
        $results[] = [$levelTag.$place.' (руководителю видно, п. 13а)', 'GET '.$path.' → '.$code, $seen ? 'ok' : 'FAIL', $seen ? '' : 'руководитель не видит карточку'];
        return [$code, $body];
    };
    [$code, $card] = $noMainCard('Клиент Д (без основного): карточка', '/~sxx/cms/admin-user/view?pk='.$D->id, $D->first_name);
    $takeable = $code === 200 && mb_strpos($card, 'Взять в работу') !== false;
    $report('Клиент Д: нет «Взять в работу»', 'GET view → '.$code, $takeable, $takeable ? 'кнопка есть' : '');
    $hits = $code === 200 ? $found($card, ['сделка Д']) : [];
    $report('Клиент Д (пул): карточка без чужого', 'GET view → '.$code, (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
    foreach (['leads', 'bills', 'payments', 'tasks', 'log'] as $tab) {
        $closed('Клиент Д (пул): вкладка '.$tab, '/~sxx/cms/admin-user/'.$tab.'?pk='.$D->id, '');
    }
    $closed('Клиент Д (пул): сделка по ссылке', '/~sxx/cms/admin-cms-lead/view?pk='.$leadD->id, '');
    // Ж: a history without a main responsible (old data) — no «Взять в работу», closed without a link
    foreach (['view', 'leads', 'bills', 'payments', 'log', 'crm-access', 'update'] as $tab) {
        [$code, $card] = ($tab === 'view' ? $noMainCard : $closed)('Клиент Ж (давний платёж, без основного): '.$tab, '/~sxx/cms/admin-user/'.$tab.'?pk='.$Zh->id, '');
        if ($tab === 'view') {
            $takeable = $code === 200 && mb_strpos($card, 'Взять в работу') !== false;
            $report('Клиент Ж: нет «Взять в работу»', 'GET view → '.$code, $takeable, $takeable ? 'кнопка есть: клиент с историей в пуле' : '');
        }
    }
    $closed('Клиент Ж: платёж по ссылке', '/~sxx/shop/admin-payment/view?pk='.$payZh->id, '');
    // Without the main one it is old data for assign-pool-main (by the history), never seen by an employee.
    $mustFail('Клиент Ж: в плане assign-pool-main', 'CrmProtection::poolMainPlan()', in_array((int)$Zh->id,
        array_column(array_filter((new \skeeks\cms\crm\CrmProtection())->poolMainPlan(), static fn($row) => $row['code'] === 'client'), 'id'), true), 'нет в плане');
    // Е: two companies, "deal" and "edit" — the best one, "edit", changes his data
    $mustSeeClient('Клиент Е: карточка', '/~sxx/cms/admin-user/view?pk='.$E->id, $E->first_name);
    [$code] = $http('/~sxx/cms/admin-user/update?pk='.$E->id);
    $mustFail('Клиент Е (deal + edit): правка данных', 'GET admin-user/update → '.$code, $code === 200, 'правка не открывается — лучший уровень не учтён');
    @unlink($jar);
    foreach ([['cms_user_get', $G->id, 'клиент Г'], ['shop_payment_get', $payG->id, 'клиент Г'], ['cms_lead_get', $leadD->id, 'клиент Д'],
                 ['cms_user_get', $Zh->id, 'клиент Ж'], ['shop_payment_get', $payZh->id, 'клиент Ж']] as [$name, $id, $whose]) {
        [$status] = $tool($name, ['id' => $id]);
        $report('MCP '.$name.' ('.$whose.')', 'executeTool id='.$id, $status === 'ok', $status === 'ok' ? 'вернул запись' : '');
    }
    foreach (['cms_user_list' => ['q' => $uniq], 'cms_crm_client_overview_list' => ['record_type' => 'client', 'q' => $uniq],
                 'cms_crm_history_get' => ['record_type' => 'client', 'record_id' => $G->id, 'limit' => 50]] as $name => $args) {
        [$status, $out] = $tool($name, $args);
        $hits = $status === 'ok' ? $found($json($out), ['клиент Г', 'платёж Г', 'сделка Д', 'клиент Ж', 'платёж Ж']) : [];
        $report('MCP '.$name.' (Г, Д)', 'executeTool '.http_build_query($args).($status === 'ok' ? '' : ' → ошибка: '.mb_substr($out, 0, 80)), (bool)$hits, $hits ? 'видно: '.implode(', ', $hits) : '');
    }
    [$status, $out] = $tool('cms_user_get', ['id' => $E->id]);
    $mustFail('MCP cms_user_get (клиент Е)', 'executeTool id='.$E->id, $status === 'ok', 'не отдаёт: '.mb_substr((string)$out, 0, 80));
} finally {
    if (getenv('AUDIT_KEEP')) {
        echo "AUDIT_KEEP: the fixture is kept; remove it with AUDIT_CLEAN=1\n";
    } else {
        // The own records of this run only, also after an error; anything left fails the audit.
        $cleaned = $clean($uniq);
        if ($cleaned['residue']) {
            $results[] = ['Очистка', 'после прогона', 'FAIL', 'осталось: '.json_encode($cleaned['residue'], JSON_UNESCAPED_UNICODE)];
        }
    }
}

$leaks = array_filter($results, static fn($r) => $r[2] !== 'ok');
foreach ($results as [$place, $how, $status, $detail]) {
    echo str_pad($status, 5).' | '.$place.' | '.$how.($detail !== '' ? ' | '.$detail : '')."\n";
}
echo count($results).' places, '.count($leaks)." leaks\n";
if ($leaks) {
    fwrite(STDERR, 'FAIL: '.count($leaks)." leaks of «Свои сделки» / «edit» / personal orders of people\n");
    exit(1);
}
echo "OK crm-leak-audit\n";
