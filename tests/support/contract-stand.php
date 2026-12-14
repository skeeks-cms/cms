<?php
/**
 * The stand application and a fixture for the contract tests (contract-states.php,
 * contract-snapshot.php, contract-access-stand.php): the stand database, every write inside a
 * transaction the test rolls back.
 *
 *   $stand = require __DIR__.'/support/contract-stand.php';
 *   $stand->check(bool, 'what');  $stand->company('имя');  $stand->contractor([...]);  $stand->contract([...]);
 *   $stand->token('scan.pdf') — a file of a form (stored files of a test stay in the storage: the
 *   database is rolled back, the files are not).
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
// Temporary uploads belong to a session: one without cookies, opened before any output.
ini_set('session.use_cookies', '0');
Yii::$app->session->setId(bin2hex(random_bytes(16)));
Yii::$app->session->open();

/**
 * The numbering of the tests (step Д2-3). A kind of the stand may have a template somebody keeps there, and then
 * the CRM would number every new contract of that kind by itself: the suites of Д1 and Д2-2 are not about that and
 * must not depend on the templates of the stand, so here a contract gets only the number a test gives it. The suite
 * of the numbering switches the real rule on: `ContractStandNumbering::$auto = true`.
 */
class ContractStandNumbering extends \skeeks\cms\contract\ContractNumbering
{
    /** @var bool the CRM numbers a contract made from a template, as outside the tests */
    public static $auto = false;

    public function isAuto(\skeeks\cms\models\CmsContract $contract): bool
    {
        return self::$auto && parent::isAuto($contract);
    }
}
Yii::$container->set(\skeeks\cms\contract\ContractNumbering::class, ContractStandNumbering::class);

// The converter to PDF (step Д2-4) is a setting of the site: a stand may have one. The suites must not depend on it
// (and must not start a real program on every generated file) — a test that is about the PDF names its converter.
if (Yii::$app->has('skeeks') && property_exists(Yii::$app->skeeks, 'contractPdfConverter')) {
    Yii::$app->skeeks->contractPdfConverter = null;
}

/**
 * DaData of the tests (step Д2-2в): no request leaves the stand. `Yii::$app->set('dadataClient', new
 * ContractStandDadata([...]))` — the answers by INN (the `suggestions` of DaData: value, unrestricted_value, data);
 * `$calls` — the INNs asked; `$fail` — the service is down.
 */
class ContractStandDadata
{
    /** @var self the client itself answers `->suggest->findByIdParty()` */
    public $suggest;
    public $answers = [];
    public $calls = [];
    public $fail = false;

    public function __construct(array $answers = [])
    {
        $this->answers = $answers;
        $this->suggest = $this;
    }

    public function findByIdParty($query, array $data = [])
    {
        $this->calls[] = (string)$query;
        if ($this->fail) {
            throw new \RuntimeException('DaData is down (a test)');
        }

        return isset($this->answers[(string)$query]) ? [$this->answers[(string)$query]] : [];
    }
}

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

    /** A token of a file «attached» in a form: the temporary upload area of the test session. */
    public function token(string $name): string
    {
        return \skeeks\cms\services\TemporaryUploads::putBytes('%PDF-1.4 contract test', $name)['token'];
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

    /** @var int|null the storage file every fixture contract gets as its text (one per run) */
    private $textFileId;

    /**
     * A contract of a test. A sending and a signature need the file of the contract itself (step Д1-15), and most
     * tests are not about it: the fixture gives every contract its text — one stored file shared by the contracts
     * of the run (the links are rolled back with the test). `'text_file' => false` — a contract without files.
     */
    public function contract(array $attributes): \skeeks\cms\models\CmsContract
    {
        $withText = !array_key_exists('text_file', $attributes) || $attributes['text_file'];
        unset($attributes['text_file']);
        $contract = new \skeeks\cms\models\CmsContract();
        // «Действует» of the form needs a signed copy (contract-states, section 4b): the tests of
        // states and access are not about it, so an active contract is validated as a draft and
        // saved with its status as the service does.
        $active = ($attributes['status'] ?? null) === \skeeks\cms\models\CmsContract::STATUS_ACTIVE;
        if ($active) {
            unset($attributes['status']);
        }
        // The marks (signatures, a refusal, a termination) are not a part of a form either: the
        // fixture validates the contract without them and writes them as the service does.
        // A sending and a signature need the requisites of both sides (step Д1-8): the fixture gives the side
        // requisites, unless the test names `contractor_id` itself (null — a side without chosen requisites).
        if (empty($attributes['parent_id']) && !array_key_exists('contractor_id', $attributes)) {
            $probe = new \skeeks\cms\models\CmsContract(array_intersect_key($attributes, array_flip(['cms_company_id', 'cms_user_id'])));
            $ids = $probe->partyContractorIds();
            if (!$ids && ($probe->cms_company_id || $probe->cms_user_id)) {
                $contractor = $this->contractor([]);
                Yii::$app->db->createCommand()->insert($probe->cms_company_id ? '{{%cms_company2contractor}}' : \skeeks\cms\models\CmsContractorMap::tableName(),
                    ($probe->cms_company_id ? ['cms_company_id' => (int)$probe->cms_company_id] : ['cms_user_id' => (int)$probe->cms_user_id])
                    + ['cms_contractor_id' => (int)$contractor->id])->execute();
                $ids = [(int)$contractor->id];
            }
            if ($ids) {
                $attributes['contractor_id'] = $ids[0];
            }
        }
        $marks = array_intersect_key($attributes, array_flip(\skeeks\cms\models\CmsContract::serviceAttributes()));
        $contract->setAttributes(array_merge(['cms_contract_type_id' => (int)$this->type()->id], array_diff_key($attributes, $marks)), false);
        if (!$contract->validate()) {
            throw new RuntimeException('contract: '.json_encode($contract->errors, JSON_UNESCAPED_UNICODE));
        }
        if ($active) {
            $contract->status = \skeeks\cms\models\CmsContract::STATUS_ACTIVE;
        }
        $contract->setAttributes($marks, false);
        // An active contract of the fixture is saved as the service does; its file is linked right after.
        if (!$contract->allowTransition(\skeeks\cms\contract\ContractService::instance())->save(false)) {
            throw new RuntimeException('contract is not saved');
        }
        if ($withText) {
            if ($this->textFileId === null) {
                $this->textFileId = (int)\skeeks\cms\services\TemporaryUploads::store($this->token('fixture-text.docx'))->id;
            }
            $file = new \skeeks\cms\models\CmsContractFile(['cms_contract_id' => (int)$contract->id, 'storage_file_id' => $this->textFileId,
                'role' => \skeeks\cms\models\CmsContractFile::ROLE_DRAFT, 'priority' => 100]);
            if (!$file->save()) {
                throw new RuntimeException('contract file: '.json_encode($file->errors, JSON_UNESCAPED_UNICODE));
            }
        }

        return \skeeks\cms\models\CmsContract::findOne((int)$contract->id);
    }
};
