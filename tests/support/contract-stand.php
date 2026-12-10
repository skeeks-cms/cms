<?php
/**
 * The stand application and a fixture for the contract tests (contract-states.php,
 * contract-snapshot.php, contract-access-stand.php): the stand database, every write inside a
 * transaction the test rolls back.
 *
 *   $stand = require __DIR__.'/support/contract-stand.php';
 *   $stand->check(bool, 'what');  $stand->company('имя');  $stand->contractor([...]);  $stand->contract([...]);
 *
 * TEST_APP_ROOT — the application root (/app); TEST_ADMIN_ID — an administrator (1);
 * TEST_DEAL_USER_ID — an ordinary employee (1663).
 */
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

return new class {
    public int $checks = 0;

    /** @var \skeeks\cms\models\CmsUser */
    public $admin;

    /** @var \skeeks\cms\models\CmsUser */
    public $worker;

    public function __construct()
    {
        Yii::$app->skeeks->site = \skeeks\cms\models\CmsSite::find()->default()->one();
        $this->admin = \skeeks\cms\models\CmsUser::findOne((int)(getenv('TEST_ADMIN_ID') ?: 1));
        $this->worker = \skeeks\cms\models\CmsUser::findOne((int)(getenv('TEST_DEAL_USER_ID') ?: 1663));
    }

    public function check(bool $condition, string $message): void
    {
        $this->checks++;
        if (!$condition) {
            throw new RuntimeException('FAIL: '.$message);
        }
        echo 'ok    '.$message."\n";
    }

    /** The acting employee of the next writes and scopes; null — nobody (system work). */
    public function actAs($user): void
    {
        if ($user) {
            Yii::$app->user->setIdentity($user);
        } else {
            Yii::$app->user->setIdentity(null);
        }
        \skeeks\cms\crm\CrmAccess::instance()->resetMemo();
    }

    public function company(string $name): \skeeks\cms\models\CmsCompany
    {
        $company = new \skeeks\cms\models\CmsCompany(['name' => 'Проверка договоров: '.$name]);
        if (!$company->save()) {
            throw new RuntimeException('company: '.json_encode($company->errors, JSON_UNESCAPED_UNICODE));
        }

        return $company;
    }

    /** A contractor; with $company — in its requisites. */
    public function contractor(array $attributes, ?\skeeks\cms\models\CmsCompany $company = null): \skeeks\cms\models\CmsContractor
    {
        $contractor = new \skeeks\cms\models\CmsContractor();
        $contractor->setAttributes(array_merge([
            'contractor_type' => \skeeks\cms\models\CmsContractor::TYPE_LEGAL,
            'name' => 'ООО «Проверка договоров»',
            'full_name' => 'Общество с ограниченной ответственностью «Проверка договоров»',
            'inn' => (string)random_int(1000000000, 9999999999),
            'kpp' => '770101001',
            'ogrn' => '1027700000000',
            'address' => 'г. Москва, ул. Проверочная, д. 1',
            'mailing_postcode' => '101000',
        ], $attributes), false);
        $contractor->cms_site_id = (int)Yii::$app->skeeks->site->id;
        if (!$contractor->save(false)) {
            throw new RuntimeException('contractor');
        }
        if ($company) {
            Yii::$app->db->createCommand()->insert('{{%cms_company2contractor}}', [
                'cms_company_id' => (int)$company->id, 'cms_contractor_id' => (int)$contractor->id,
            ])->execute();
        }

        return $contractor;
    }

    public function type(): \skeeks\cms\models\CmsContractType
    {
        $type = \skeeks\cms\models\CmsContractType::find()->cmsSite()->orderBy(['sort' => SORT_ASC, 'id' => SORT_ASC])->one();
        if (!$type) {
            throw new RuntimeException('The site has no contract type: run the migrations.');
        }

        return $type;
    }

    public function contract(array $attributes): \skeeks\cms\models\CmsContract
    {
        $contract = new \skeeks\cms\models\CmsContract();
        $contract->setAttributes(array_merge(['cms_contract_type_id' => (int)$this->type()->id], $attributes), false);
        if (!$contract->save()) {
            throw new RuntimeException('contract: '.json_encode($contract->errors, JSON_UNESCAPED_UNICODE));
        }

        return \skeeks\cms\models\CmsContract::findOne((int)$contract->id);
    }
};
