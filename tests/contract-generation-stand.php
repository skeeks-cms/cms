<?php
/**
 * Договоры в CRM, шаг Д2-2: templates of contracts with their editions, «чего не хватает» and the file of a
 * contract generated from a template.
 *
 *  1. templates and editions: an upload is checked (a torn mark, not a DOCX), an edition is never changed, the
 *     current one moves; what is offered to a contract (the kind, the child kind, our requisites, the default);
 *  2. «чего не хватает»: what blocks and what only warns, for an organisation and a sole proprietor;
 *  3. the generation in the request: the generated file is the text of the contract (Д1-15), a regeneration
 *     replaces only generated files, the replaced file leaves the storage after the commit and stays after a
 *     rollback; refused after a sending, allowed after «Вернуть в работу»; a failure of the library is the state
 *     `error` and keeps the previous file; nothing of it is journalled or loaded from a request;
 *  4. the generation by the background job: the asked-for state, one waiting run, a refusal as the state `error`;
 *  5. rights and the real controller: the section of the templates with and without the permission, the download
 *     of an edition, the storage rules for the file of an edition, the card and the window of the contract.
 *
 * Real commits are needed (a file is removed after the commit), so the test works on its own records only — a kind
 * «Проверка шаблонов …», a company «Проверка договоров: шаблоны …» — and removes them at the end, also when it
 * fails. The documents are made by code (tests/support/docx-fixture.php): nobody's real requisites.
 *
 *   CONTRACT_GENERATION_TEST=local php tests/contract-generation-stand.php
 */
if (getenv('CONTRACT_GENERATION_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_GENERATION_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';
$docx = require __DIR__.'/support/docx-fixture.php';

use skeeks\cms\contract\ContractException;
use skeeks\cms\contract\ContractService;
use skeeks\cms\contract\template\ContractDataProviderInterface;
use skeeks\cms\contract\template\ContractDataProviders;
use skeeks\cms\contract\template\ContractGenerateForm;
use skeeks\cms\contract\template\ContractGenerator;
use skeeks\cms\contract\template\ContractTemplateVersionForm;
use skeeks\cms\contract\template\DocxTemplate;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractTemplateVersion;
use skeeks\cms\models\CmsContractType;
use skeeks\cms\models\CmsContractTypeProperty;
use skeeks\cms\models\CmsStorageFile;
use skeeks\cms\services\TemporaryUploads;

/** The generator of a site without the background jobs: the file is made in the request. */
class SyncContractGenerator extends ContractGenerator
{
    public function jobsAvailable(): bool
    {
        return false;
    }
}

/** A conditional provider of a kind: a mark, a table and a remark of its own. */
class GenerationTestProvider implements ContractDataProviderInterface
{
    public static $rows = [];
    public static $missing = [];
    public static $seenUser = false;

    public function name(): string
    {
        return 'Проверочный поставщик';
    }

    public function tags(): array
    {
        return ['demo.tariff' => 'Тариф', 'item.n' => 'Номер строки', 'item.name' => 'Наименование'];
    }

    public function values(CmsContract $contract, $user = null): array
    {
        self::$seenUser = $user ? (int)$user->id : null;

        return ['demo.tariff' => 'Базовый'];
    }

    public function rows(CmsContract $contract, $user = null): array
    {
        return ['item' => self::$rows];
    }

    public function missing(CmsContract $contract, $user = null): array
    {
        return self::$missing;
    }
}

/** A request to a backend action as the acting employee: the real controller. @return array{0: string, 1: string} */
$request = static function (string $route, array $get, ?array $post = null): array {
    $r = Yii::$app->request;
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
    $_GET = $get;
    $_POST = $post ?? [];
    $r->setQueryParams($get);
    $r->setBodyParams($post ?? []);
    $r->enableCsrfValidation = false;
    if ($post === null) {
        $r->headers->remove('X-Requested-With');
    } else {
        $r->headers->set('X-Requested-With', 'XMLHttpRequest');
    }
    $r->setUrl('/~sxx/'.$route.'?'.http_build_query($get));
    Yii::$app->response->clear();
    try {
        $result = Yii::$app->runAction($route, $get);
    } catch (\yii\web\NotFoundHttpException $e) {
        return ['404', $e->getMessage()];
    } catch (\yii\web\ForbiddenHttpException $e) {
        return ['403', $e->getMessage()];
    } finally {
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }
    if ($result instanceof \yii\web\Response) {
        if ($result->stream) {
            return ['200', 'FILE:'.(string)$result->headers->get('Content-Disposition')];
        }

        return ['200', is_string($result->content) ? $result->content : json_encode($result->data, JSON_UNESCAPED_UNICODE)];
    }

    return ['200', is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE)];
};

$db = Yii::$app->db;
$suffix = substr(md5(microtime(true)), 0, 6);
$admin = $stand->admin;
$worker = $stand->worker;
$contractorsBefore = (int)$db->createCommand('SELECT COALESCE(MAX(id), 0) FROM cms_contractor')->queryScalar();
$storageBefore = (int)$db->createCommand('SELECT COALESCE(MAX(id), 0) FROM cms_storage_file')->queryScalar();
$logsBefore = (int)$db->createCommand('SELECT COALESCE(MAX(id), 0) FROM cms_log')->queryScalar();
$type = $otherType = null;
$companies = [];
$failed = null;
$hadJobs = Yii::$app->has('jobs');

/** A token of a DOCX «attached» in a form. */
$token = static fn(string $path, string $name = 'template.docx'): string => TemporaryUploads::putBytes((string)file_get_contents($path), $name)['token'];
$versionsOf = static fn(CmsContractTemplate $template): int => (int)CmsContractTemplateVersion::find()->andWhere(['cms_contract_template_id' => (int)$template->id])->count();
$generated = static fn(CmsContract $contract): array => CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$contract->id])
    ->andWhere(['not', ['template_version_id' => null]])->all();
$fresh = static fn(CmsContract $contract): CmsContract => CmsContract::findOne((int)$contract->id);
$pathOf = static function (int $storageId): string {
    $stored = CmsStorageFile::findOne($storageId);

    return $stored && $stored->cluster ? (string)$stored->rootSrc : '';
};
$refusal = static function (callable $work): ?string {
    try {
        $work();
    } catch (\yii\base\UserException $e) {
        return $e->getMessage();
    }

    return null;
};

try {
    Yii::$container->set(ContractGenerator::class, SyncContractGenerator::class);
    Yii::$app->skeeks->contractDataProviders['generation-test'] = GenerationTestProvider::class;
    ContractDataProviders::reset();
    $generator = ContractGenerator::instance();
    $stand->check($generator instanceof SyncContractGenerator && CmsContractTemplate::ready() && DocxTemplate::available(),
        'стенд: шаблоны готовы, библиотека установлена, генератор — без фоновых задач');
    $stand->check(CmsContractTemplate::canManage($admin) && !CmsContractTemplate::canManage($worker), 'право «Шаблоны договоров» есть у администратора и нет у сотрудника');

    // Own records.
    $stand->actAs($admin);
    $type = new CmsContractType(['name' => 'Проверка шаблонов '.$suffix, 'is_active' => 1, 'term_months' => 12]);
    $otherType = new CmsContractType(['name' => 'Проверка шаблонов (другой вид) '.$suffix, 'is_active' => 1]);
    if (!$type->save() || !$otherType->save()) {
        throw new RuntimeException('type: '.json_encode($type->errors + $otherType->errors, JSON_UNESCAPED_UNICODE));
    }
    $company = $companies[] = $stand->company('шаблоны '.$suffix);
    $party = $stand->contractor(['name' => 'ООО «Генерация»', 'full_name' => 'Общество с ограниченной ответственностью «Генерация»', 'inn' => '7700100001',
        'signer_name' => 'Орлов Олег Олегович', 'signer_name_genitive' => 'Орлова Олега Олеговича', 'signer_position' => 'Директор',
        'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава', 'doc_emails' => 'docs@generation.test'], $company);
    $ipCompany = $companies[] = $stand->company('шаблоны ИП '.$suffix);
    $ip = $stand->contractor(['contractor_type' => CmsContractor::TYPE_INDIVIDUAL, 'name' => null, 'full_name' => null, 'last_name' => 'Петров', 'first_name' => 'Пётр',
        'patronymic' => 'Петрович', 'inn' => '770010000002', 'kpp' => null, 'ogrn' => '304770000000002', 'doc_emails' => 'ip@generation.test'], $ipCompany);
    $our = $stand->contractor(['name' => 'ООО «Наша сторона»', 'full_name' => 'Общество с ограниченной ответственностью «Наша сторона»', 'inn' => '7700100003', 'is_our' => 1,
        'signer_name' => 'Наш Николай Николаевич', 'signer_name_genitive' => 'Нашего Николая Николаевича', 'signer_position' => 'Директор',
        'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава', 'doc_emails' => 'our@generation.test']);
    $otherOur = $stand->contractor(['name' => 'ООО «Наша вторая»', 'inn' => '7700100004', 'is_our' => 1]);
    $newContract = static function (array $more = []) use ($stand, $company, $party, $our, $type): CmsContract {
        return $stand->contract($more + ['cms_company_id' => $company->id, 'contractor_id' => $party->id, 'our_contractor_id' => $our->id,
            'cms_contract_type_id' => $type->id, 'number' => 'Ш-'.random_int(100, 999), 'contract_date' => '2026-12-10', 'subject' => 'Оказание услуг',
            'start_at' => CmsContract::today(), 'text_file' => false]);
    };

    // ================================================================ 1. templates and editions
    $template = new CmsContractTemplate(['name' => 'Типовой договор '.$suffix, 'cms_contract_type_id' => $type->id]);
    $stand->check($template->save() && (int)$template->cms_site_id === (int)Yii::$app->skeeks->site->id && (int)$template->is_active === 1 && $template->kindName === 'Основной договор',
        'шаблон создан: сайт — текущий, активен, для основного договора');
    $foreignType = new CmsContractTemplate(['name' => 'Чужой вид', 'cms_contract_type_id' => 0]);
    $badOur = new CmsContractTemplate(['name' => 'Не наши', 'cms_contract_type_id' => $type->id, 'our_contractor_id' => $party->id]);
    $stand->check(!$foreignType->validate() && $foreignType->hasErrors('cms_contract_type_id') && !$badOur->validate() && $badOur->hasErrors('our_contractor_id'),
        'шаблон: вид — только этого сайта, ограничение — только наши реквизиты');

    $contract = $newContract();
    $stand->check(CmsContractTemplate::forContract($contract) === [], 'шаблон без загруженной редакции договору не предлагается');

    $mainDocx = $docx->make([
        ['Договор № ${contract.number} от ${contract.date_text}'],
        ['${our.intro}, и ${party.intro}, заключили договор.'],
        ['Предмет: ${contract.subject}.'],
        ['${party.requisites}'],
    ]);
    $tornDocx = $docx->make([['Заказчик ', '${party.', 'name}']]);
    [$refused, $inspection] = CmsContractTemplateVersion::upload($template, $token($tornDocx));
    $stand->check($refused === null && count($inspection['broken']) === 1 && $inspection['broken'][0]['tag'] === 'party.name' && $versionsOf($template) === 0,
        'редакция с разорванной меткой не принимается: названа метка, редакция не создана');
    [$refused, $inspection] = CmsContractTemplateVersion::upload($template, $token($mainDocx, 'template.pdf'));
    $stand->check($refused === null && $inspection['error'] === DocxTemplate::NOT_DOCX_ERROR, 'файл с другим расширением — отказ «не DOCX»');
    [$refused, $inspection] = CmsContractTemplateVersion::upload($template, $token($docx->make([], ['raw' => 'не документ']), 'template.docx'));
    $stand->check($refused === null && $inspection['error'] === DocxTemplate::NOT_DOCX_ERROR && $versionsOf($template) === 0, 'повреждённый файл — тот же отказ, редакция не создана');

    [$v1, $inspection] = CmsContractTemplateVersion::upload($template, $token($mainDocx), 'Первая редакция');
    $stand->check($v1 && (int)$v1->number === 1 && (int)$v1->is_current === 1 && (int)$v1->created_by === (int)$admin->id && $v1->comment === 'Первая редакция'
        && $v1->tagList === ['contract.number', 'contract.date_text', 'our.intro', 'party.intro', 'contract.subject', 'party.requisites'] && $inspection['unknown'] === []
        && $v1->getFilePath() !== '' && $v1->getDownloadName() === 'Типовой договор '.$suffix.' — редакция 1.docx',
        'редакция 1 загружена: текущая, метки файла сохранены, автор и комментарий записаны');
    $secondDocx = $docx->make([['Договор № ${contract.number}'], ['${our.name} и ${party.name}. Скидка ${discount.percent}.']]);
    [$v2, $inspection] = CmsContractTemplateVersion::upload($template, $token($secondDocx), 'Убрана преамбула');
    $stand->check($v2 && (int)$v2->number === 2 && (int)$v2->is_current === 1 && (int)CmsContractTemplateVersion::findOne($v1->id)->is_current === 0
        && $inspection['unknown'] === ['discount.percent'], 'редакция 2: номер следующий, текущая — она, неизвестная метка — предупреждение, редакция принята');
    $changed = null;
    try {
        $edit = CmsContractTemplateVersion::findOne($v1->id);
        $edit->comment = 'Правка задним числом';
        $edit->save(false);
    } catch (\yii\base\InvalidCallException $e) {
        $changed = $e->getMessage();
    }
    $stand->check($changed !== null && CmsContractTemplateVersion::findOne($v1->id)->comment === 'Первая редакция', 'загруженная редакция не правится');
    [$v3] = CmsContractTemplateVersion::upload($template, $token($mainDocx), 'Не делать текущей', false);
    $stand->check((int)$v3->number === 3 && (int)$v3->is_current === 0 && (int)CmsContractTemplateVersion::findOne($v2->id)->is_current === 1, 'редакция без отметки «сделать текущей» текущую не меняет');
    CmsContractTemplateVersion::findOne($v1->id)->makeCurrent();
    $stand->check((int)CmsContractTemplateVersion::find()->andWhere(['cms_contract_template_id' => $template->id, 'is_current' => 1])->count() === 1
        && (int)CmsContractTemplate::findOne($template->id)->currentVersion->id === (int)$v1->id, 'выбор текущей: текущая редакция всегда одна');
    $v1 = CmsContractTemplateVersion::findOne($v1->id);
    $v2 = CmsContractTemplateVersion::findOne($v2->id);

    // What is offered to a contract.
    $offered = static fn(CmsContract $contract): array => array_map(static fn($one) => (int)$one->id, CmsContractTemplate::forContract($contract));
    $stand->check($offered($contract) === [(int)$template->id] && (int)CmsContractTemplate::defaultFor($contract)->id === (int)$template->id,
        'договору предлагается шаблон его вида; единственный — он же по умолчанию');
    $limited = new CmsContractTemplate(['name' => 'Только для второй '.$suffix, 'cms_contract_type_id' => $type->id, 'our_contractor_id' => $otherOur->id]);
    $limited->save();
    CmsContractTemplateVersion::upload($limited, $token($secondDocx));
    $childTemplate = new CmsContractTemplate(['name' => 'Приложение '.$suffix, 'cms_contract_type_id' => $type->id, 'child_kind' => CmsContract::CHILD_APPENDIX]);
    $childTemplate->save();
    $childDocx = $docx->make([['Приложение № ${contract.number} к договору № ${parent.number} от ${parent.date}'], ['${party.name}']]);
    [$childVersion] = CmsContractTemplateVersion::upload($childTemplate, $token($childDocx));
    $foreign = new CmsContractTemplate(['name' => 'Другого вида '.$suffix, 'cms_contract_type_id' => $otherType->id]);
    $foreign->save();
    CmsContractTemplateVersion::upload($foreign, $token($secondDocx));
    $stand->check($offered($contract) === [(int)$template->id], 'шаблон других наших реквизитов, шаблон приложения и шаблон другого вида основному договору не предлагаются');
    $forOther = $newContract(['our_contractor_id' => $otherOur->id]);
    $stand->check($offered($forOther) === [(int)$limited->id, (int)$template->id] && CmsContractTemplate::defaultFor($forOther) === null,
        'договору от вторых наших реквизитов — их шаблон первым и общий; без шаблона по умолчанию у вида выбор за человеком');
    $type->default_template_id = (int)$template->id;
    $savedDefault = $type->save();
    $stand->check($savedDefault && (int)CmsContractTemplate::defaultFor($fresh($forOther))->id === (int)$template->id,
        'шаблон по умолчанию у вида — выбирается первым'.($savedDefault ? '' : ' — '.json_encode($type->errors, JSON_UNESCAPED_UNICODE)));
    $wrong = CmsContractType::findOne($type->id);
    $wrong->default_template_id = (int)$foreign->id;
    $wrongChild = CmsContractType::findOne($type->id);
    $wrongChild->default_template_id = (int)$childTemplate->id;
    $stand->check(!$wrong->validate() && $wrong->hasErrors('default_template_id') && !$wrongChild->validate(),
        'шаблон по умолчанию — только шаблон основного договора этого вида');
    $stand->actAs($worker);
    $byWorker = CmsContractType::findOne($type->id);
    $byWorker->default_template_id = (int)$limited->id;
    $stand->check(!$byWorker->validate() && mb_strpos((string)$byWorker->getFirstError('default_template_id'), 'Шаблоны договоров') !== false,
        'шаблон по умолчанию у вида меняет только сотрудник с правом «Шаблоны договоров»');
    $stand->actAs($admin);
    $template->is_active = 0;
    $template->save();
    $stand->check($offered($contract) === [], 'выключенный шаблон не предлагается');
    $template->is_active = 1;
    $template->save();

    // ================================================================ 2. «чего не хватает»
    $texts = static fn(array $items, bool $blocking): array => array_values(array_map(static fn($item) => $item['text'],
        array_filter($items, static fn($item) => $item['blocking'] === $blocking)));
    $missing = $generator->missing($contract, $v1, $admin);
    $stand->check($texts($missing, true) === [] && $generator->blockingError($contract, $v1, $admin) === null && $generator->denyReason($contract, $admin) === null,
        'договор с реквизитами, подписантами и номером: ничего не блокирует ('.json_encode($texts($missing, false), JSON_UNESCAPED_UNICODE).')');
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_name_genitive' => null, 'doc_emails' => null], ['id' => (int)$party->id])->execute();
    $missing = $generator->missing($fresh($contract), $v1, $admin);
    $blocking = array_values(array_filter($missing, static fn($item) => $item['blocking']));
    $stand->check(count($blocking) === 1 && mb_strpos($blocking[0]['text'], 'ФИО подписанта в родительном падеже') !== false && mb_strpos($blocking[0]['text'], 'ООО «Генерация»') !== false
        && $blocking[0]['target'] === ContractGenerator::TARGET_CONTRACTOR && (int)$blocking[0]['id'] === (int)$party->id,
        'организация без подписанта в родительном падеже, шаблон использует ${party.intro}: блокирует, со ссылкой на реквизиты контрагента');
    $stand->check(count(array_filter($texts($missing, false), static fn($text) => mb_strpos($text, 'почта для обмена документами') !== false)) === 1,
        'нет почты для документов — предупреждение, не блокирует');
    $stand->check($texts($generator->missing($fresh($contract), $v2, $admin), true) === [],
        'та же организация, но шаблон не использует подписанта в родительном падеже — не блокирует');
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_name_genitive' => 'Орлова Олега Олеговича', 'doc_emails' => 'docs@generation.test'], ['id' => (int)$party->id])->execute();
    // The genitive left as a copy of the nominative (the draft of the form): a warning naming the fields, never a block.
    $sameLines = static fn(array $items): array => array_values(array_filter($items, static fn($item) => mb_strpos($item['text'], 'совпадает с именительным') !== false));
    $stand->check($sameLines($generator->missing($fresh($contract), $v1, $admin)) === [], 'родительный падеж заполнен по-настоящему — предупреждения о совпадении нет');
    $genitiveBefore = (new \yii\db\Query())->select(['signer_name_genitive', 'signer_position_genitive'])->from('{{%cms_contractor}}')->where(['id' => (int)$party->id])->one();
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_name_genitive' => new \yii\db\Expression('[[signer_name]]'), 'signer_position_genitive' => new \yii\db\Expression('[[signer_position]]')], ['id' => (int)$party->id])->execute();
    $lines = $sameLines($generator->missing($fresh($contract), $v1, $admin));
    $stand->check(count($lines) === 1 && !$lines[0]['blocking'] && mb_strpos($lines[0]['text'], 'ФИО, должность') !== false && mb_strpos($lines[0]['text'], 'ООО «Генерация»') !== false
        && $lines[0]['target'] === ContractGenerator::TARGET_CONTRACTOR && (int)$lines[0]['id'] === (int)$party->id && $lines[0]['field'] === 'signer_name_genitive'
        && $generator->blockingError($fresh($contract), $v1, $admin) === null,
        'родительный падеж — копия именительного: предупреждение с полями и ссылкой на реквизиты контрагента, не блокирует');
    $stand->check($sameLines($generator->missing($fresh($contract), $v2, $admin)) === [], 'шаблон без родительного падежа и фразы преамбулы — о совпадении не спрашивает');
    $db->createCommand()->update('{{%cms_contractor}}', $genitiveBefore, ['id' => (int)$party->id])->execute();

    $ipContract = $stand->contract(['cms_company_id' => $ipCompany->id, 'contractor_id' => $ip->id, 'our_contractor_id' => $our->id, 'cms_contract_type_id' => $type->id,
        'number' => 'ИП-7', 'contract_date' => '2026-12-10', 'text_file' => false]);
    $stand->check($texts($generator->missing($ipContract, $v1, $admin), true) === [], 'ИП без подписанта: не требуется, ничего не блокирует');
    // Д2-2а: the gender of a signer is not told and the template uses the phrase of the preamble — a warning, never a block.
    $genderLines = static fn(array $items): array => array_values(array_filter($items, static fn($item) => mb_strpos($item['text'], 'род подписанта') !== false));
    $lines = $genderLines($generator->missing($fresh($contract), $v1, $admin));
    $stand->check(count($lines) === 2 && !$lines[0]['blocking'] && !$lines[1]['blocking'] && mb_strpos($lines[0]['text'], 'ООО «Генерация»') !== false
        && $lines[0]['target'] === ContractGenerator::TARGET_CONTRACTOR && (int)$lines[0]['id'] === (int)$party->id
        && $lines[1]['target'] === ContractGenerator::TARGET_OUR_CONTRACTOR && (int)$lines[1]['id'] === (int)$our->id && mb_strpos($lines[0]['text'], 'действующего') !== false
        && $generator->blockingError($fresh($contract), $v1, $admin) === null,
        'Д2-2а: род подписанта не указан, шаблон использует ${party.intro} и ${our.intro}: предупреждение по каждой стороне со ссылкой на реквизиты, не блокирует');
    $stand->check($genderLines($generator->missing($fresh($contract), $v2, $admin)) === [], 'Д2-2а: шаблон без фразы преамбулы и метки слова — о роде не спрашивает');
    $actingDocx = $docx->make([['${party.name} в лице ${party.position_genitive} ${party.signer_genitive}, ${party.acting} на основании ${party.basis}']]);
    $actingTemplate = new CmsContractTemplate(['name' => 'С меткой слова '.$suffix, 'cms_contract_type_id' => $otherType->id]);
    $actingTemplate->save();
    [$actingVersion, $inspection] = CmsContractTemplateVersion::upload($actingTemplate, $token($actingDocx));
    $lines = $genderLines($generator->missing($fresh($contract), $actingVersion, $admin));
    $stand->check($actingVersion && $inspection['unknown'] === [] && count($lines) === 1 && $lines[0]['target'] === ContractGenerator::TARGET_CONTRACTOR,
        'Д2-2а: метка слова ${party.acting} известна проверке файла; без рода — предупреждение только по той стороне, чью метку шаблон использует');
    $stand->check(count($genderLines($generator->missing($ipContract, $v1, $admin))) === 1 && $genderLines($generator->missing($ipContract, $v1, $admin))[0]['target'] === ContractGenerator::TARGET_OUR_CONTRACTOR,
        'Д2-2а: у ИП род не спрашивается (подписывает сам) — предупреждение только о нашей организации');
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_gender' => 'female'], ['id' => (int)$party->id])->execute();
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_gender' => 'male'], ['id' => (int)$our->id])->execute();
    $stand->check($genderLines($generator->missing($fresh($contract), $v1, $admin)) === [] && $genderLines($generator->missing($fresh($contract), $actingVersion, $admin)) === [],
        'Д2-2а: род указан у обеих сторон — предупреждения нет');
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_gender' => null], ['id' => [(int)$party->id, (int)$our->id]])->execute();
    $noNumber = $newContract(['number' => null]);
    $stand->check(count(array_filter($texts($generator->missing($noNumber, $v1, $admin), true), static fn($text) => mb_strpos($text, 'Укажите номер договора') !== false)) === 1,
        'номера нет, шаблон подставляет ${contract.number}: блокирует');
    $noNumberTag = $docx->make([['${our.name} и ${party.name}']]);
    $plain = new CmsContractTemplate(['name' => 'Без номера '.$suffix, 'cms_contract_type_id' => $otherType->id]);
    $plain->save();
    [$plainVersion] = CmsContractTemplateVersion::upload($plain, $token($noNumberTag));
    $stand->check(!array_filter($texts($generator->missing($noNumber, $plainVersion, $admin), true), static fn($text) => mb_strpos($text, 'номер') !== false),
        'номера нет, а метки номера в шаблоне нет — номер не спрашивается');
    $emptyCompany = $companies[] = $stand->company('шаблоны без реквизитов '.$suffix);
    $noSide = $stand->contract(['cms_company_id' => $emptyCompany->id, 'contractor_id' => null, 'our_contractor_id' => $our->id, 'cms_contract_type_id' => $type->id,
        'number' => 'Ш-0', 'text_file' => false]);
    $stand->check(in_array(CmsContract::REQUISITES_PARTY_ERROR, $texts($generator->missing($noSide, $v1, $admin), true), true),
        'в договоре не выбраны реквизиты контрагента: блокирует тем же правилом, что отправку и подпись (Д1-8)');
    $noTemplate = $generator->missing($contract, null, $admin);
    $stand->check(count($texts($noTemplate, true)) === 1 && mb_strpos($texts($noTemplate, true)[0], 'нет шаблона') !== false, 'шаблон не выбран: «у вида нет шаблона» — блокирует');
    $stand->check(count(array_filter($texts($generator->missing($contract, $v2, $admin), false), static fn($text) => mb_strpos($text, '${discount.percent}') !== false)) === 1,
        'метка, которую нечем заполнить, — предупреждение с её названием');
    $stand->check($generator->versionError($contract, $v2) !== null && $generator->versionError($contract, $v1) === null && $generator->versionError($contract, $childVersion) !== null,
        'генерация — только по текущей редакции шаблона, подходящего договору');
    DocxTemplate::$libraryClass = 'Missing\\Docx\\Library';
    $withoutLibrary = $generator->missing($contract, $v1, $admin);
    $requestWithoutLibrary = $refusal(static fn() => $generator->request($contract, $v1, $admin));
    DocxTemplate::$libraryClass = 'PhpOffice\\PhpWord\\TemplateProcessor';
    $stand->check(in_array(DocxTemplate::NO_LIBRARY_ERROR, $texts($withoutLibrary, true), true) && $requestWithoutLibrary !== null
        && mb_strpos($requestWithoutLibrary, 'phpoffice/phpword') !== false && $generated($contract) === [] && ContractGenerator::statusOf($fresh($contract)) === 'none',
        'без библиотеки: «чего не хватает» и запрос отвечают понятным отказом, договор не тронут');

    // ================================================================ 3. the generation in the request
    $logCount = static fn(CmsContract $contract): int => (int)$db->createCommand('SELECT COUNT(*) FROM cms_log WHERE model_code = :code AND model_id = :id',
        [':code' => CmsContract::class, ':id' => (int)$contract->id])->queryScalar();
    $stand->check(!$contract->hasContractFile() && $contract->contractFileError() === CmsContract::CONTRACT_FILE_ERROR, 'заготовка: у договора нет файла — отправка и подпись закрыты (Д1-15)');
    $ownLogs = $logCount($contract);
    $stand->check($generator->request($contract, $v1, $admin) === ContractGenerator::STATUS_DONE, 'без пакета фоновых задач файл формируется в запросе');
    $contract = $fresh($contract);
    $files = $generated($contract);
    $first = $files[0] ?? null;
    $stand->check(count($files) === 1 && $first->role === CmsContractFile::ROLE_DRAFT && (int)$first->template_version_id === (int)$v1->id && $first->isGenerated
        && CmsContractFile::kindName($first->role) === 'Договор', 'сформированный файл — файл договора вида «текст договора» с отметкой редакции');
    $stand->check($contract->hasContractFile() && $contract->contractFileError() === null && $contract->defaultSentFileId() === (int)$first->storage_file_id,
        'сформированный файл засчитывается как файл договора: отправка и подпись открыты, он же предлагается отправленным');
    $firstPath = $pathOf((int)$first->storage_file_id);
    $text = $docx->text($firstPath);
    $stand->check($docx->isReadable($firstPath) && mb_strpos($text, 'Договор № '.$contract->number.' от 10 декабря 2026 г.') !== false
        && mb_strpos($text, 'Общество с ограниченной ответственностью «Наша сторона», ОГРН 1027700000000, ИНН 7700100003, в лице директора Нашего Николая Николаевича, действующего на основании Устава') !== false
        && mb_strpos($text, 'Общество с ограниченной ответственностью «Генерация», ОГРН 1027700000000, ИНН 7700100001, в лице директора Орлова Олега Олеговича, действующего на основании Устава') !== false
        && mb_strpos($text, "E-mail: docs@generation.test") !== false && mb_strpos($text, '${') === false,
        'в документе: номер, дата словами, преамбулы обеих сторон, блок реквизитов; меток не осталось');
    $stored = CmsStorageFile::findOne((int)$first->storage_file_id);
    $stand->check($stored->original_name === $type->name.' № '.$contract->number.' от 10.12.2026.docx', 'имя файла: вид, номер и дата договора ('.$stored->original_name.')');
    $data = json_decode((string)$contract->template_data, true);
    $stand->check(ContractGenerator::statusOf($contract) === 'done' && (int)$contract->template_version_id === (int)$v1->id && (int)$contract->generated_at > 0
        && $contract->generation_error === null && ($data['values']['contract.number'] ?? null) === $contract->number
        && ($data['values']['party.signer_genitive'] ?? null) === 'Орлова Олега Олеговича' && $data['left'] === [],
        'у договора: редакция, время, состояние «сформирован», значения меток на момент генерации');
    $stand->check($logCount($contract) === $ownLogs, 'генерация в журнал изменений договора не пишется');
    $feed = $db->createCommand('SELECT comment FROM cms_log WHERE sub_model_code = :code AND sub_model_id = :id AND log_type = :type ORDER BY id DESC LIMIT 1',
        [':code' => CmsContract::class, ':id' => (int)$contract->id, ':type' => 'contract_file'])->queryScalar();
    $stand->check($feed === 'Файл договора сформирован по шаблону «Типовой договор '.$suffix.'», редакция 1' && mb_strpos((string)$feed, (string)$contract->number) === false,
        'в ленте клиента — запись о формировании файла, без номера договора в тексте');

    // The service columns are not a part of a form, a list or the journal.
    $loaded = $fresh($contract);
    $loaded->load(['CmsContract' => ['template_data' => '{}', 'generation_status' => 'none', 'template_version_id' => 0, 'generation_error' => 'x', 'comment' => 'правка формы']]);
    $stand->check($loaded->save() && $fresh($contract)->comment === 'правка формы' && ContractGenerator::statusOf($fresh($contract)) === 'done'
        && (int)$fresh($contract)->template_version_id === (int)$v1->id && $fresh($contract)->generation_error === null,
        'форма договора служебные поля генерации не принимает');
    $stand->check(!array_diff(CmsContract::generationAttributes(), $contract->gridAutoColumnsExcluded())
        && !array_diff(CmsContract::generationAttributes(), $contract->getBehavior(\skeeks\cms\behaviors\CmsLogBehavior::class)->no_log_fields),
        'служебные поля генерации — не автоколонки списка и не поля журнала');

    // A regeneration replaces only the generated file; one a person attached stays.
    $manual = ContractService::instance()->attach($contract, [$stand->token('manual.docx')])[0];
    $generator->request($fresh($contract), $v1, $admin);
    $contract = $fresh($contract);
    $files = $generated($contract);
    $second = $files[0] ?? null;
    $stand->check(count($files) === 1 && (int)$second->storage_file_id !== (int)$first->storage_file_id
        && CmsContractFile::find()->andWhere(['cms_contract_id' => $contract->id, 'storage_file_id' => $manual->storage_file_id])->exists()
        && (int)CmsContractFile::find()->andWhere(['cms_contract_id' => $contract->id])->count() === 2,
        'перегенерация: сформированный файл заменён новым, прикреплённый вручную не тронут');
    $stand->check(!CmsStorageFile::find()->andWhere(['id' => (int)$first->storage_file_id])->exists() && !is_file($firstPath),
        'прежний сформированный файл ушёл из хранилища после завершения операции');
    $secondPath = $pathOf((int)$second->storage_file_id);

    // A rollback of the operation that called the generation keeps the previous file.
    $outer = $db->beginTransaction();
    $generator->generate($fresh($contract), $v1, $admin);
    $inside = $generated($contract);
    $stand->check(count($inside) === 1 && (int)$inside[0]->storage_file_id !== (int)$second->storage_file_id && is_file($secondPath),
        'внутри внешней операции: новый файл прикреплён, прежний ещё на диске (до фиксации не удаляется)');
    $outer->rollBack();
    $after = $generated($contract);
    $stand->check(count($after) === 1 && (int)$after[0]->storage_file_id === (int)$second->storage_file_id && is_file($secondPath)
        && $docx->isReadable($secondPath) && CmsStorageFile::find()->andWhere(['id' => (int)$second->storage_file_id])->exists(),
        'откат внешней операции: прежний сформированный файл на месте — связь, запись хранилища и содержимое');

    // The contract changed after the generation: the card warns.
    $stand->check(!$generator->isOutdated($fresh($contract)), 'файл сформирован по текущим данным договора');
    $edited = $fresh($contract);
    $edited->subject = 'Поставка товара';
    $edited->save();
    $stand->check($generator->isOutdated($fresh($contract)), 'после правки предмета договора: «данные изменились, сформируйте заново»');

    // Д2-2а: the gender of the signer in the generated text, and a change of it is «данные изменились».
    $womanParty = $stand->contractor(['name' => 'ООО «Директор»', 'full_name' => 'Общество с ограниченной ответственностью «Директор»', 'inn' => '7700100006',
        'signer_name' => 'Орлова Анна Викторовна', 'signer_name_genitive' => 'Орловой Анны Викторовны', 'signer_position' => 'Директор',
        'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава', 'signer_gender' => 'female', 'doc_emails' => 'docs@director.test'], $company);
    $womanContract = $newContract(['contractor_id' => $womanParty->id]);
    $generator->request($womanContract, $v1, $admin);
    $womanText = $docx->text($pathOf((int)$generated($womanContract)[0]->storage_file_id));
    $womanData = json_decode((string)$fresh($womanContract)->template_data, true);
    $stand->check(mb_strpos($womanText, 'в лице директора Орловой Анны Викторовны, действующей на основании Устава') !== false
        && mb_strpos($womanText, 'в лице директора Нашего Николая Николаевича, действующего на основании Устава') !== false
        && ($womanData['values']['party.acting'] ?? null) === 'действующей' && ($womanData['values']['our.acting'] ?? null) === 'действующего',
        'Д2-2а: в сформированном тексте — «действующей» у подписанта-женщины и «действующего» у стороны, где род не указан; значения сохранены в договоре');
    $stand->check(!$generator->isOutdated($fresh($womanContract)), 'Д2-2а: файл сформирован по текущему роду подписанта');
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_gender' => 'male'], ['id' => (int)$womanParty->id])->execute();
    $stand->check($generator->isOutdated($fresh($womanContract)), 'Д2-2а: род подписанта изменён после формирования — «данные изменились, сформируйте заново»');

    // Д2-2в: «Актуализировать данные» of the contractor is an edit of the requisites like any other — the file of a
    // draft made before it is «данные изменились». DaData is replaced: no request leaves the stand.
    $dadataParty = $stand->contractor(['name' => 'ООО «До DaData»', 'full_name' => 'Общество с ограниченной ответственностью «До DaData»', 'inn' => '7700100007', 'ogrn' => '',
        'signer_name' => 'Орлов Олег Олегович', 'signer_name_genitive' => 'Орлова Олега Олеговича', 'signer_position' => 'Директор',
        'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава', 'doc_emails' => 'docs@dadata.test'], $company);
    $dadataContract = $newContract(['contractor_id' => $dadataParty->id]);
    $generator->request($dadataContract, $v1, $admin);
    $stand->check(!$generator->isOutdated($fresh($dadataContract)), 'Д2-2в: файл сформирован по текущим реквизитам контрагента');
    Yii::$app->set('dadataClient', new ContractStandDadata(['7700100007' => ['value' => 'ООО «Из DaData»', 'unrestricted_value' => 'ООО «Из DaData»',
        'data' => ['type' => 'LEGAL', 'inn' => '7700100007', 'ogrn' => '1027700100007']]]));
    $filled = \skeeks\cms\contractor\DadataRefresh::run(\skeeks\cms\models\CmsContractor::findOne((int)$dadataParty->id));
    $stand->check($filled === ['ogrn'] && $generator->isOutdated($fresh($dadataContract)),
        'Д2-2в: реквизиты дозаполнены из DaData после формирования — «данные изменились, сформируйте заново» ('.implode(', ', $filled).')');

    // Д2-2а: sent, nobody has signed — «Вернуть в работу» recalls the sending, and the file is generated and sent anew.
    $recallContract = $newContract();
    $generator->request($recallContract, $v1, $admin);
    $recallFirst = (int)$generated($recallContract)[0]->storage_file_id;
    $recallFirstPath = $pathOf($recallFirst);
    $recallSend = ContractService::instance()->markSent($fresh($recallContract), ['sent_at' => CmsContract::today(), 'method' => CmsContractSend::METHOD_EMAIL, 'storage_file_id' => $recallFirst]);
    $stand->check($generator->denyReason($fresh($recallContract), $admin) === ContractGenerator::SENT_ERROR && !$generator->isOffered($fresh($recallContract), $admin)
        && ContractService::instance()->recallsSend($fresh($recallContract)), 'Д2-2а: заготовка — договор отправлен без подписей: формирование закрыто, возврат в работу возможен');
    ContractService::instance()->reopen($fresh($recallContract));
    $back = $fresh($recallContract);
    $stand->check($back->status === CmsContract::STATUS_DRAFT && !$back->sent_at && !$back->snapshot_at && $generator->denyReason($back, $admin) === null && $generator->isOffered($back, $admin)
        && (int)$generated($back)[0]->storage_file_id === $recallFirst, 'Д2-2а: после возврата отправленного договора формирование снова открыто, прежний файл на месте');
    $back->subject = 'Предмет после отзыва отправки';
    $back->save();
    $generator->request($fresh($recallContract), $v1, $admin);
    $recallSecond = (int)$generated($fresh($recallContract))[0]->storage_file_id;
    $recallKept = CmsContractFile::find()->andWhere(['cms_contract_id' => $recallContract->id, 'storage_file_id' => $recallFirst])->one();
    $recallRow = CmsContractSend::findOne((int)$recallSend->id);
    $stand->check(count($generated($fresh($recallContract))) === 1 && $recallSecond !== $recallFirst
        && mb_strpos($docx->text($pathOf($recallSecond)), 'Предмет: Предмет после отзыва отправки.') !== false,
        'Д2-2а: файл сформирован заново с новыми данными');
    $stand->check($recallRow && $recallRow->isRecalled && (int)$recallRow->storage_file_id === $recallFirst && is_file($recallFirstPath) && $recallKept
        && $recallKept->role === CmsContractFile::ROLE_SENT && !$recallKept->isGenerated,
        'Д2-2а: запись прежней отправки осталась с её файлом и отметкой «отозвана»; тот файл остался отправленным, уже не «сформированным»');
    $newSend = ContractService::instance()->markSent($fresh($recallContract), ['sent_at' => CmsContract::today(), 'method' => CmsContractSend::METHOD_EMAIL, 'storage_file_id' => $recallSecond]);
    $stand->check((int)$fresh($recallContract)->getSends()->count() === 2 && !CmsContractSend::findOne((int)$newSend->id)->isRecalled && (int)$newSend->storage_file_id === $recallSecond
        && $fresh($recallContract)->sent_at && $generator->denyReason($fresh($recallContract), $admin) === ContractGenerator::SENT_ERROR,
        'Д2-2а: новая отправка — отдельная запись с новым файлом; формирование снова закрыто');

    // A failure of the library: the state `error`, the previous file stays.
    $brokenTemplate = new CmsContractTemplate(['name' => 'Сломанный файл '.$suffix, 'cms_contract_type_id' => $otherType->id]);
    $brokenTemplate->save();
    [$brokenVersion] = CmsContractTemplateVersion::upload($brokenTemplate, $token($noNumberTag));
    file_put_contents($brokenVersion->getFilePath(), 'этот файл испорчен после загрузки');
    $broken = $stand->contract(['cms_company_id' => $company->id, 'contractor_id' => $party->id, 'our_contractor_id' => $our->id, 'cms_contract_type_id' => $otherType->id,
        'number' => 'Ш-СБОЙ', 'text_file' => false]);
    $error = $refusal(static fn() => $generator->request($broken, $brokenVersion, $admin));
    $broken = $fresh($broken);
    $stand->check($error === ContractGenerator::FAILED_ERROR && ContractGenerator::statusOf($broken) === 'error' && $broken->generation_error === ContractGenerator::FAILED_ERROR
        && $generated($broken) === [] && !$broken->hasContractFile(), 'ошибка библиотеки: состояние «ошибка» с понятным текстом, файла нет');
    $state = $generator->state($broken);
    $stand->check($state['status'] === 'error' && $state['error'] === ContractGenerator::FAILED_ERROR, 'состояние для карточки: ошибка и её текст');

    // After a sending the file and the values do not change; «Вернуть в работу» allows it again.
    ContractService::instance()->markSent($fresh($contract), ['sent_at' => CmsContract::today(), 'method' => CmsContractSend::METHOD_PAPER,
        'storage_file_id' => (int)$second->storage_file_id]);
    $sent = $fresh($contract);
    $dataBefore = (string)$sent->template_data;
    $error = $refusal(static fn() => $generator->request($sent, $v1, $admin));
    $stand->check($error === ContractGenerator::SENT_ERROR && $generator->denyReason($sent, $admin) === ContractGenerator::SENT_ERROR
        && (int)$generated($sent)[0]->storage_file_id === (int)$second->storage_file_id && (string)$fresh($contract)->template_data === $dataBefore && is_file($secondPath),
        'после отметки отправки: формирование отклонено, файл и значения меток прежние');
    $form = new ContractGenerateForm(['contract' => $sent]);
    $stand->check(!$form->validate() && $form->getFirstError('template_id') === ContractGenerator::SENT_ERROR, 'окно формирования говорит тот же отказ');
    // A sent draft is made active by both signatures; «Вернуть в работу» (an administrator) makes it a draft again.
    ContractService::instance()->signOur($fresh($contract), CmsContract::today(), [$stand->token('signed-our.pdf')]);
    ContractService::instance()->signParty($fresh($contract), CmsContract::today(), [$stand->token('scan.pdf')]);
    $stand->check($fresh($contract)->status === CmsContract::STATUS_ACTIVE && $generator->denyReason($fresh($contract), $admin) === ContractGenerator::SENT_ERROR
        && !$generator->isOutdated($fresh($contract)), 'подписанный договор: формирование закрыто, «данные изменились» не показывается');
    ContractService::instance()->reopen($fresh($contract));
    $reopened = $fresh($contract);
    $stand->check($reopened->status === CmsContract::STATUS_DRAFT && $reopened->sent_at && $generator->denyReason($reopened, $admin) === null,
        '«Вернуть в работу» снова разрешает формирование (сводка прежней отправки при этом остаётся)');
    // The side is corrected after the return: the new generation replaces the generated file with the new side.
    $otherParty = $stand->contractor(['name' => 'ООО «Новая сторона»', 'full_name' => 'Общество с ограниченной ответственностью «Новая сторона»', 'inn' => '7700100005',
        'signer_name' => 'Новый Никита Никитич', 'signer_name_genitive' => 'Нового Никиты Никитича', 'signer_position' => 'Директор',
        'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава'], $company);
    $reopened->contractor_id = (int)$otherParty->id;
    $stand->check($reopened->save(), 'после возврата в работу сторона исправлена');
    $generator->request($fresh($contract), $v1, $admin);
    $contract = $fresh($contract);
    $third = $generated($contract)[0];
    $thirdPath = $pathOf((int)$third->storage_file_id);
    $stand->check(count($generated($contract)) === 1 && (int)$third->storage_file_id !== (int)$second->storage_file_id
        && mb_strpos($docx->text($thirdPath), '«Новая сторона»') !== false && mb_strpos($docx->text($thirdPath), '«Генерация»') === false
        && mb_strpos($docx->text($thirdPath), 'Предмет: Поставка товара.') !== false,
        'после смены стороны прежний сформированный файл заменён новой генерацией с новой стороной');
    // The file the earlier sending names is the history of what was sent: kept, as the sent file.
    $send = CmsContractSend::find()->andWhere(['cms_contract_id' => $contract->id])->one();
    $kept = CmsContractFile::find()->andWhere(['cms_contract_id' => $contract->id, 'storage_file_id' => (int)$second->storage_file_id])->one();
    $stand->check($send && (int)$send->storage_file_id === (int)$second->storage_file_id && is_file($secondPath) && $kept && $kept->role === CmsContractFile::ROLE_SENT
        && !$kept->isGenerated, 'файл, который назван в прежней отправке, не удалён: остался отправленным файлом, уже не «сформированным»');

    // A child document: its own template, the marks of the main contract.
    $appendix = $stand->contract(['parent_id' => $contract->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => '1', 'contract_date' => '2026-12-11', 'text_file' => false]);
    $stand->check($offered($appendix) === [(int)$childTemplate->id] && (int)CmsContractTemplate::defaultFor($appendix)->id === (int)$childTemplate->id,
        'приложению предлагается шаблон его вида документа, шаблоны основного договора — нет');
    $generator->request($appendix, $childVersion, $admin);
    $appendixFile = $generated($appendix)[0];
    $stand->check(mb_strpos($docx->text($pathOf((int)$appendixFile->storage_file_id)), 'Приложение № 1 к договору № '.$contract->number.' от 10.12.2026') !== false,
        'приложение сформировано: метки основного договора заполнены');
    $addendum = $stand->contract(['parent_id' => $contract->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'number' => '1', 'text_file' => false]);
    $stand->check($offered($addendum) === [] && mb_strpos((string)$generator->blockingError($addendum, null, $admin), 'нет шаблона') !== false,
        'доп. соглашению без своего шаблона ничего не предлагается: «нет шаблона»');
    // The appendix whose responsible does not see the main contract: the marks of the main contract block.
    $hiddenAppendix = $stand->contract(['parent_id' => $contract->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => '2', 'worker_id' => $worker->id, 'text_file' => false]);
    $stand->check($hiddenAppendix->visibleParent($worker) === null
        && in_array(ContractGenerator::PARENT_HIDDEN_ERROR, $texts($generator->missing($hiddenAppendix, $childVersion, $worker), true), true)
        && !in_array(ContractGenerator::PARENT_HIDDEN_ERROR, $texts($generator->missing($hiddenAppendix, $childVersion, $admin), true), true),
        'сотрудник, который не видит основной договор, файл приложения с его номером не формирует; администратор — формирует');

    // The provider of the kind: its marks, its rows, its remarks, the acting employee.
    $otherType->data_provider = 'generation-test';
    $wrongProvider = CmsContractType::findOne($type->id);
    $wrongProvider->data_provider = 'нет-такого';
    $stand->check($otherType->save() && !$wrongProvider->validate(['data_provider']), 'поставщик данных вида — только из зарегистрированных');
    $providerTemplate = new CmsContractTemplate(['name' => 'С таблицей '.$suffix, 'cms_contract_type_id' => $otherType->id]);
    $providerTemplate->save();
    [$providerVersion, $inspection] = CmsContractTemplateVersion::upload($providerTemplate,
        $token($docx->make([['Тариф ${demo.tariff}, договор ${contract.number}']], ['table' => [['${item.n}', '${item.name}']]])));
    $stand->check($inspection['unknown'] === [], 'метки поставщика при загрузке редакции шаблона его вида — известные');
    $withProvider = $stand->contract(['cms_company_id' => $company->id, 'contractor_id' => $party->id, 'our_contractor_id' => $our->id, 'cms_contract_type_id' => $otherType->id,
        'number' => 'Ш-ПОСТ', 'worker_id' => $worker->id, 'text_file' => false]);
    GenerationTestProvider::$missing = [['text' => 'Не выбран тариф', 'blocking' => true, 'url' => '/tariff'], ['text' => 'Не указана скидка', 'blocking' => false]];
    $missing = $generator->missing($withProvider, $providerVersion, $admin);
    $stand->check(in_array('Не выбран тариф', $texts($missing, true), true) && in_array('Не указана скидка', $texts($missing, false), true)
        && $refusal(static fn() => $generator->request($withProvider, $providerVersion, $admin)) !== null && $generated($withProvider) === [],
        'замечания поставщика: обязательное блокирует, остальное — предупреждение');
    GenerationTestProvider::$missing = [];
    GenerationTestProvider::$rows = [['item.n' => '1', 'item.name' => 'Первая строка'], ['item.n' => '2', 'item.name' => 'Вторая строка']];
    $generator->request($withProvider, $providerVersion, $worker);
    $providerText = $docx->text($pathOf((int)$generated($withProvider)[0]->storage_file_id));
    $stand->check(mb_strpos($providerText, 'Тариф Базовый, договор Ш-ПОСТ') !== false && mb_strpos($providerText, "1\nПервая строка\n2\nВторая строка") !== false
        && GenerationTestProvider::$seenUser === (int)$worker->id, 'поставщик: своя метка и строки таблицы в документе; поставщик получил действующего сотрудника');

    // ================================================================ 4. the background job
    if ($hadJobs) {
        Yii::$container->set(ContractGenerator::class, ContractGenerator::class);
        $jobs = ContractGenerator::instance();
        $stand->check(!($jobs instanceof SyncContractGenerator) && $jobs->jobsAvailable(), 'на стенде есть фоновые задачи и тип cms.contract-generate зарегистрирован');
        $definition = Yii::$app->jobs->getRegistry()->get(ContractGenerator::JOB_TYPE);
        $stand->check($definition->overlapPolicy === 'coalesce' && $definition->handler === \skeeks\cms\jobs\ContractGenerateJobHandler::class,
            'тип задания: один запуск на договор, запрос во время запуска оставляет один ожидающий');
        $queued = $newContract();
        $runs = static fn(): int => (int)$db->createCommand('SELECT COUNT(*) FROM cms_job_run WHERE job_type = :type AND dedup_key = :key',
            [':type' => ContractGenerator::JOB_TYPE, ':key' => 'cms:contract-generate:'.(int)$queued->id])->queryScalar();
        // The runs and the messages of the queue stay inside this transaction: nothing is left for a worker.
        $jobTransaction = $db->beginTransaction();
        try {
            $stand->check($jobs->request($queued, $v1, $admin) === ContractGenerator::STATUS_QUEUED, 'с фоновыми задачами запрос ставит задание');
            $queued = $fresh($queued);
            $stand->check(ContractGenerator::statusOf($queued) === 'queued' && (int)$queued->template_version_id === (int)$v1->id && $generated($queued) === []
                && $jobs->state($queued)['status'] === 'queued' && !$jobs->state($queued)['stale'] && $runs() === 1,
                'состояние сразу «формируется»: редакция записана, файла ещё нет, задание одно');
            // «coalesce»: beside the first run one waiting run is kept (it reads the state when it starts), never more.
            $jobs->request($queued, $v1, $admin);
            $afterSecond = $runs();
            $jobs->request($queued, $v1, $admin);
            $jobs->request($queued, $v1, $admin);
            $stand->check($afterSecond === 2 && $runs() === 2 && ContractGenerator::statusOf($fresh($queued)) === 'queued',
                'повторные запросы по тому же договору: рядом с первым заданием одно ожидающее, больше не ставится');
            // The handler of the job, with what a run gives it.
            $run = new class { public $payload = []; public function getPayload() { return $this->payload; } };
            $run->payload = ['contract_id' => (int)$queued->id, 'user_id' => (int)$admin->id];
            $reporter = new class implements \skeeks\cms\job\contracts\JobReporterInterface {
                public $result = [];
                public function setStage(string $stage, ?string $message = null): void {}
                public function setTotal(?int $total): void {}
                public function advance(int $by = 1): void {}
                public function countSuccess(int $by = 1): void {}
                public function countWarning(int $by = 1): void {}
                public function countError(int $by = 1): void {}
                public function countSkipped(int $by = 1): void {}
                public function info(string $message, array $context = []): void {}
                public function warning(string $message, array $context = []): void {}
                public function error(string $message, array $context = []): void {}
                public function itemError(string $itemType, $itemId, string $message, array $row = []): void {}
                public function heartbeat(): void {}
                public function isCancelled(): bool { return false; }
                public function addArtifact(string $type, string $path, array $options = []): \skeeks\cms\job\models\CmsJobRunArtifact { throw new RuntimeException('not used'); }
                public function setResult(array $result): void { $this->result = $result; }
            };
            $stand->actAs(null);
            (new \skeeks\cms\jobs\ContractGenerateJobHandler())->run(new \skeeks\cms\job\runtime\JobContext(['run' => $run]), $reporter);
            $stand->actAs($admin);
            $queued = $fresh($queued);
            $stand->check($reporter->result === ['generation' => 'done'] && ContractGenerator::statusOf($queued) === 'done' && count($generated($queued)) === 1
                && $queued->hasContractFile(), 'обработчик задания формирует файл: состояние «сформирован», файл договора есть');
            $stand->check($jobs->runQueued((int)$queued->id, (int)$admin->id) === 'none' && count($generated($queued)) === 1, 'повторный запуск задания по уже сформированному договору ничего не делает');
            // A refusal a person can correct: the state `error`, not a failure of the job.
            $jobs->request($queued, $v1, $admin);
            $db->createCommand()->update(CmsContract::tableName(), ['number' => null], ['id' => (int)$queued->id])->execute();
            $result = $jobs->runQueued((int)$queued->id, (int)$admin->id);
            $queued = $fresh($queued);
            $stand->check($result === 'error' && ContractGenerator::statusOf($queued) === 'error' && mb_strpos((string)$queued->generation_error, 'Укажите номер договора') !== false
                && count($generated($queued)) === 1, 'пока задание ждало, номер убрали: состояние «ошибка» с причиной, прежний файл остаётся');
            // A queued generation nobody picked up: the next request makes the file in the request.
            $db->createCommand()->update(CmsContract::tableName(), ['number' => 'Ш-ОЖИД', 'generation_status' => 'queued',
                'generated_at' => time() - ContractGenerator::QUEUE_STALE_SECONDS - 5], ['id' => (int)$queued->id])->execute();
            $queued = $fresh($queued);
            $stand->check($jobs->state($queued)['stale'] && $jobs->request($queued, $v1, $admin) === ContractGenerator::STATUS_DONE
                && ContractGenerator::statusOf($fresh($queued)) === 'done', 'задание ждёт дольше пяти минут (фоновые задачи не запущены): повторный запрос формирует файл сразу');
        } finally {
            $jobTransaction->rollBack();
        }
        Yii::$container->set(ContractGenerator::class, SyncContractGenerator::class);
        $generator = ContractGenerator::instance();
    } else {
        echo "skip  фоновых задач на стенде нет: путь задания не проверен\n";
    }

    // ================================================================ 5. rights and the real controller
    $versionFileId = (int)$v1->storage_file_id;
    $stand->actAs($admin);
    // The list itself is checked by an HTTP request to the stand: a grid needs the backend of a real request
    // (its saved views), which runAction() of a test does not have.
    [$code, $card] = $request('cms/admin-cms-contract-template/view', ['pk' => (int)$template->id]);
    $stand->check($code === '200' && mb_strpos($card, 'data-sx-contract-template-versions') !== false && mb_strpos($card, 'Загрузить редакцию') !== false
        && mb_strpos($card, 'Первая редакция') !== false && mb_strpos($card, '${party.intro}') !== false && mb_strpos($card, 'Памятка: метки шаблона') !== false
        && mb_strpos($card, 'template-file?version='.(int)$v1->id) !== false && mb_strpos($card, 'Сделать текущей') !== false,
        'карточка шаблона: редакции со ссылками на скачивание, «Сделать текущей», памятка меток');
    $stand->check((string)$v1->storageFile->cluster_file !== '' && mb_strpos($card, (string)$v1->storageFile->cluster_file) === false
        && mb_strpos($card, 'admin-storage-files') === false, 'карточка шаблона не называет адрес файла в хранилище и не ведёт в общий раздел файлов');
    [$code, $window] = $request('cms/admin-cms-contract-template/version', ['pk' => (int)$template->id]);
    $stand->check($code === '200' && mb_strpos($window, 'ContractTemplateVersionForm[files]') !== false && mb_strpos($window, 'Что изменилось') !== false, 'окно «Загрузить редакцию» открывается');
    $before = $versionsOf($template);
    [$code, $answer] = $request('cms/admin-cms-contract-template/version', ['pk' => (int)$template->id],
        ['ContractTemplateVersionForm' => ['files' => ['', $token($tornDocx)], 'comment' => 'С разрывом', 'is_current' => 1]]);
    $stand->check($versionsOf($template) === $before && mb_strpos($answer, 'разорвана') !== false && mb_strpos($answer, 'party.name') !== false,
        'контроллер: редакция с разорванной меткой отклонена с названием метки');
    [$code, $answer] = $request('cms/admin-cms-contract-template/version', ['pk' => (int)$template->id],
        ['ContractTemplateVersionForm' => ['files' => [''], 'comment' => 'Без файла']]);
    $stand->check($versionsOf($template) === $before && mb_strpos($answer, 'Прикрепите файл шаблона') !== false, 'контроллер: без файла — «прикрепите файл шаблона»');
    [$code, $answer] = $request('cms/admin-cms-contract-template/version', ['pk' => (int)$template->id],
        ['ContractTemplateVersionForm' => ['files' => ['', $token($secondDocx)], 'comment' => 'Через окно', 'is_current' => 0]]);
    $uploaded = CmsContractTemplateVersion::find()->andWhere(['cms_contract_template_id' => $template->id])->orderBy(['number' => SORT_DESC])->one();
    $stand->check($versionsOf($template) === $before + 1 && $uploaded->comment === 'Через окно' && (int)$uploaded->is_current === 0
        && mb_strpos($answer, 'Меток найдено: 4') !== false && mb_strpos($answer, 'discount.percent') !== false,
        'контроллер: редакция загружена, в ответе — сколько меток найдено и какая неизвестна');
    [$code] = $request('cms/admin-cms-contract-template/current', ['pk' => (int)$template->id, 'version' => (int)$uploaded->id], ['DynamicModel' => ['confirm' => 1]]);
    $stand->check((int)CmsContractTemplateVersion::findOne($uploaded->id)->is_current === 1 && (int)CmsContractTemplateVersion::findOne($v1->id)->is_current === 0,
        'контроллер: «Сделать текущей» переносит отметку');
    [$code] = $request('cms/admin-cms-contract-template/current', ['pk' => (int)$template->id, 'version' => (int)$childVersion->id], ['DynamicModel' => ['confirm' => 1]]);
    $stand->check($code === '404' && (int)CmsContractTemplateVersion::findOne($childVersion->id)->is_current === 1, 'редакция чужого шаблона по адресу этого шаблона — 404');
    CmsContractTemplateVersion::findOne($v1->id)->makeCurrent();
    $v1 = CmsContractTemplateVersion::findOne($v1->id);
    [$code, $file] = $request('cms/admin-cms-contract/template-file', ['version' => (int)$v1->id]);
    $stand->check($code === '200' && strpos($file, 'FILE:') === 0 && mb_strpos(rawurldecode($file), 'редакция 1.docx') !== false, 'администратор скачивает файл редакции');
    [$code, $typeForm] = $request('cms/admin-cms-contract-type/update', ['pk' => (int)$type->id]);
    $stand->check($code === '200' && mb_strpos($typeForm, 'CmsContractType[default_template_id]') !== false && mb_strpos($typeForm, 'CmsContractType[data_provider]') !== false
        && mb_strpos($typeForm, 'Проверочный поставщик') !== false, 'форма вида договора: шаблон по умолчанию и поставщик данных');

    // The storage: the file of an edition is not given by the generic download or list and is not removed there.
    $listed = static fn($user): bool => CmsStorageFile::find()->andWhere(['id' => $versionFileId])
        ->andWhere(CmsContractFile::storageListCondition(CmsStorageFile::tableName().'.id', $user))->exists();
    $stand->check(!CmsContractFile::storageFileDenied($versionFileId, $admin) && CmsContractFile::storageFileDenied($versionFileId, $worker)
        && $listed($admin) && !$listed($worker), 'хранилище: файл редакции скачивается и виден в общем списке только с правом «Шаблоны договоров»');
    $deleted = $refusal(static fn() => CmsStorageFile::findOne($versionFileId)->delete());
    $stand->check($deleted !== null && mb_strpos($deleted, 'редакции шаблона') !== false && is_file($v1->getFilePath()), 'файл редакции через хранилище не удаляется');
    $usedDelete = $refusal(static fn() => CmsContractTemplate::findOne($template->id)->delete());
    $stand->check($usedDelete !== null && mb_strpos($usedDelete, 'нельзя удалить') !== false && CmsContractTemplate::findOne($template->id) !== null,
        'шаблон, по которому сформированы договоры, не удаляется');

    // The card and the window of the contract.
    $cardContract = $newContract(['worker_id' => $worker->id]);
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$cardContract->id]);
    $stand->check($code === '200' && mb_strpos($card, 'Сформировать по шаблону') !== false && mb_strpos($card, 'Сформируйте файл договора') !== false
        && mb_strpos($card, 'admin-cms-contract/generate') !== false && mb_strpos($card, 'Прикрепить файл') !== false,
        'карточка черновика вида с шаблоном: первый шаг «Сформируйте файл договора», кнопка «Сформировать по шаблону», ручная загрузка остаётся');
    [$code, $window] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$cardContract->id]);
    $stand->check($code === '200' && mb_strpos($window, 'ContractGenerateForm[template_id]') !== false && mb_strpos($window, 'Типовой договор '.$suffix.' — редакция 1') !== false
        && mb_strpos($window, 'Чего не хватает') !== false && mb_strpos($window, 'data-sx-missing="blocking"') === false,
        'окно формирования: шаблон вида выбран, список «чего не хватает» без блокирующих строк');
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_basis' => null], ['id' => (int)$party->id])->execute();
    [$code, $window] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$cardContract->id]);
    $stand->check(mb_strpos($window, 'data-sx-missing="blocking"') !== false && mb_strpos($window, 'основание полномочий подписанта') !== false
        && mb_strpos($window, 'admin-cms-contractor/update?pk='.(int)$party->id) !== false, 'окно: недостающее основание подписанта — блокирующая строка со ссылкой «Исправить»');
    // Д2-2б (owner's remark): «Исправить» opens the standard action window of the backend — a drawer over this one —
    // right at the input to correct; no new tab and no plain transition. The list is asked again by this very window.
    $fixLinks = static function (string $html): array {
        preg_match_all('~<a\b[^>]*>Исправить</a>~u', $html, $found);
        $links = [];
        foreach ($found[0] as $tag) {
            preg_match('~data-sx-generate-fix="([^"]*)"~u', $tag, $url);
            preg_match('~data-sx-generate-fix-target="([^"]*)"~u', $tag, $target);
            $links[] = ['tag' => $tag, 'url' => html_entity_decode($url[1] ?? '', ENT_QUOTES), 'target' => $target[1] ?? ''];
        }

        return $links;
    };
    $links = $fixLinks($window);
    $byTarget = static fn(array $links, string $target): array => array_values(array_filter($links, static fn($link) => $link['target'] === $target));
    $inWindow = static fn(array $link): bool => $link['url'] !== '' && mb_strpos(rawurldecode($link['url']), '_sxb[el]=1') !== false;
    $stand->check($links && !array_filter($links, static fn($link) => !$inWindow($link) || preg_match('~\starget=~u', $link['tag'])),
        'Д2-2б: каждая «Исправить» несёт адрес стандартного окна действия (пустая оболочка), без target=_blank ('.count($links).')');
    $basisLink = $byTarget($links, ContractGenerator::TARGET_CONTRACTOR)[0] ?? null;
    $stand->check($basisLink && mb_strpos($basisLink['url'], 'admin-cms-contractor/update?pk='.(int)$party->id) !== false
        && mb_substr($basisLink['url'], -mb_strlen('#cmscontractor-signer_basis')) === '#cmscontractor-signer_basis'
        && mb_strpos(rawurldecode($basisLink['url']), '_sxb[noma]=1') !== false,
        'Д2-2б: пункт о подписанте ведёт на форму реквизитов контрагента — сразу к недостающему полю (#cmscontractor-signer_basis)');
    $stand->check(mb_strpos($window, 'sxContractGenerateFix') !== false && mb_strpos($window, 'updateSuccessCallback: refresh') !== false
        && mb_strpos($window, 'new sx.classes.backend.widgets.Action({isOpenNewWindow: true') !== false
        && mb_strpos($window, "getWindow().on('model-update', refresh)") !== false && mb_strpos($window, "getWindow().on('model-create', refresh)") !== false
        && mb_strpos($window, '$.get(window.location.href)') !== false,
        'Д2-2б: окно открывает цель стандартным действием backend и перечитывает список по его событию сохранения и при закрытии');
    // Owner's decision 14.12.2026: the main button of the window says what it does.
    preg_match_all('~<button[^>]*class="[^"]*sx-btn-save[^"]*"[^>]*>(.*?)</button>~us', $window, $submits);
    $stand->check(count($submits[0]) === 1 && trim(strip_tags($submits[1][0])) === 'Сформировать файл' && mb_strpos($submits[0][0], 'sx-btn-save-and-close') !== false,
        'окно «Сформировать по шаблону»: главная кнопка — «Сформировать файл» (стандартная кнопка отправки формы, не «Сохранить»): '.json_encode(array_map('strip_tags', $submits[1]), JSON_UNESCAPED_UNICODE));
    $fieldOf = static function (array $items, string $needle): ?string {
        foreach ($items as $item) {
            if (mb_strpos($item['text'], $needle) !== false) {
                return $item['field'] ?? null;
            }
        }

        return 'нет пункта';
    };
    $db->createCommand()->update('{{%cms_contractor}}', ['doc_emails' => null], ['id' => [(int)$party->id, (int)$our->id]])->execute();
    $db->createCommand()->update(CmsContract::tableName(), ['number' => null, 'contract_date' => null], ['id' => (int)$cardContract->id])->execute();
    $items = $generator->missing($fresh($cardContract), $v1, $admin);
    $stand->check($fieldOf($items, 'основание полномочий') === 'signer_basis' && $fieldOf($items, 'род подписанта') === 'signer_gender'
        && $fieldOf($items, 'почта для обмена') === 'doc_emails' && $fieldOf($items, 'номер договора') === 'number' && $fieldOf($items, 'дата договора') === 'contract_date',
        'Д2-2б: каждый пункт «чего не хватает» называет поле, которое надо исправить');
    $unknownItem = array_values(array_filter($generator->missing($contract, $v2, $admin), static fn($item) => mb_strpos($item['text'], '${discount.percent}') !== false))[0] ?? [];
    $stand->check(($unknownItem['target'] ?? null) === ContractGenerator::TARGET_TEMPLATES && (int)($unknownItem['id'] ?? 0) === (int)$template->id,
        'Д2-2б: пункт о метках шаблона называет сам шаблон — «Исправить» откроет его карточку');
    [$code, $window] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$cardContract->id]);
    $links = $fixLinks($window);
    $ends = static fn(?array $link, string $anchor): bool => $link !== null && mb_substr($link['url'], -mb_strlen($anchor)) === $anchor;
    $numberLink = array_values(array_filter($byTarget($links, ContractGenerator::TARGET_CONTRACT), static fn($link) => $ends($link, '#cmscontract-number')))[0] ?? null;
    $ourLink = $byTarget($links, ContractGenerator::TARGET_OUR_CONTRACTOR)[0] ?? null;
    $stand->check($numberLink && mb_strpos($numberLink['url'], 'admin-cms-contract/update?pk='.(int)$cardContract->id) !== false
        && array_filter($byTarget($links, ContractGenerator::TARGET_CONTRACT), static fn($link) => $ends($link, '#cmscontract-contract_date'))
        && $ourLink && mb_strpos($ourLink['url'], 'admin-cms-contractor-our/update?pk='.(int)$our->id) !== false && $ends($ourLink, '#cmscontractor-signer_gender')
        && array_filter($byTarget($links, ContractGenerator::TARGET_CONTRACTOR), static fn($link) => $ends($link, '#cmscontractor-doc_emails')),
        'Д2-2б: номер и дата ведут на форму договора, почта контрагента — на форму его реквизитов, род нашего подписанта — на форму наших реквизитов; каждая к своему полю');
    // Every target really opens for the administrator, and its form shows the input the address names.
    $opens = true;
    foreach ($links as $link) {
        $parts = parse_url($link['url']);
        parse_str($parts['query'] ?? '', $query);
        [$targetCode, $targetPage] = $request(ltrim(str_replace('/~sxx/', '', $parts['path']), '/'), array_intersect_key($query, ['pk' => 1]));
        $opens = $opens && $targetCode === '200' && mb_strpos($targetPage, 'id="'.($parts['fragment'] ?? '').'"') !== false && mb_strpos($targetPage, 'scrollIntoView') !== false;
    }
    $stand->check($opens && count($links) >= 5, 'Д2-2б: каждая цель открывается, в её форме есть названное поле, и форма сама показывает его (FormFieldAnchor)');
    $anchor = \skeeks\cms\helpers\FormFieldAnchor::class;
    $stand->check($anchor::anchor(new CmsContractor(), 'doc_emails') === '#cmscontractor-doc_emails' && $anchor::anchor($cardContract, 'number') === '#cmscontract-number'
        && $anchor::anchor(new CmsContractor(), null) === '' && $anchor::anchor(new CmsContractor(), 'doc emails"><') === '',
        'Д2-2б: якорь поля — id ввода формы; без поля и с посторонним текстом — пусто');
    // The refresh is a GET of the same window: after the correction the line is gone, the rest stays.
    $db->createCommand()->update(CmsContract::tableName(), ['number' => 'Ш-ОКНО', 'contract_date' => '2026-12-10'], ['id' => (int)$cardContract->id])->execute();
    $db->createCommand()->update('{{%cms_contractor}}', ['doc_emails' => 'docs@generation.test'], ['id' => (int)$party->id])->execute();
    [$code, $refreshed] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$cardContract->id]);
    $stand->check($code === '200' && mb_strpos($refreshed, 'номер договора') === false && !$byTarget($fixLinks($refreshed), ContractGenerator::TARGET_CONTRACT)
        && count($byTarget($fixLinks($refreshed), ContractGenerator::TARGET_OUR_CONTRACTOR)) === 1 && mb_strpos($refreshed, 'основание полномочий подписанта') !== false
        && mb_strpos($refreshed, 'data-sx-generate-check') !== false && mb_strpos($refreshed, 'ContractGenerateForm[template_id]') !== false,
        'Д2-2б: повторный запрос окна после исправления — закрытых пунктов нет, остальные на месте, выбор шаблона тот же');
    $db->createCommand()->update('{{%cms_contractor}}', ['doc_emails' => 'our@generation.test'], ['id' => (int)$our->id])->execute();
    [$code, $answer] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$cardContract->id], ['ContractGenerateForm' => ['template_id' => (int)$template->id]]);
    $stand->check($generated($cardContract) === [] && mb_strpos($answer, 'основание полномочий подписанта') !== false, 'контроллер: формирование с блокирующей строкой отклонено с её текстом');
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_basis' => 'Устава'], ['id' => (int)$party->id])->execute();
    [$code, $answer] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$cardContract->id], ['ContractGenerateForm' => ['template_id' => (int)$limited->id]]);
    $stand->check($generated($cardContract) === [], 'контроллер: шаблон, который договору не предлагается, не принимается');
    [$code, $answer] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$cardContract->id], ['ContractGenerateForm' => ['template_id' => (int)$template->id]]);
    $stand->check(count($generated($cardContract)) === 1 && mb_strpos($answer, 'Файл сформирован') !== false, 'контроллер: файл сформирован');
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$cardContract->id]);
    $stand->check(mb_strpos($card, 'по шаблону, редакция 1') !== false && mb_strpos($card, 'Сформировать заново') !== false && mb_strpos($card, 'data-sx-contract-generated') !== false
        && mb_strpos($card, 'Отметить отправку') !== false, 'карточка: файл с отметкой «по шаблону, редакция 1», кнопка «Сформировать заново»');
    [$code, $state] = $request('cms/admin-cms-contract/generation-state', ['pk' => (int)$cardContract->id]);
    $stand->check($code === '200' && (json_decode($state, true)['status'] ?? null) === 'done', 'состояние генерации отдаётся карточке');
    $db->createCommand()->update(CmsContract::tableName(), ['generation_status' => 'queued', 'generated_at' => time()], ['id' => (int)$cardContract->id])->execute();
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$cardContract->id]);
    $stand->check(mb_strpos($card, 'data-sx-contract-generation="queued"') !== false && mb_strpos($card, 'Файл формируется') !== false && mb_strpos($card, 'generation-state') !== false,
        'карточка в состоянии «формируется»: «Файл формируется…» и опрос состояния');
    $db->createCommand()->update(CmsContract::tableName(), ['generation_status' => 'error', 'generation_error' => 'Проверочная ошибка'], ['id' => (int)$cardContract->id])->execute();
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$cardContract->id]);
    $stand->check(mb_strpos($card, 'data-sx-contract-generation="error"') !== false && mb_strpos($card, 'Проверочная ошибка') !== false, 'карточка: ошибка генерации показана текстом');
    $db->createCommand()->update(CmsContract::tableName(), ['generation_status' => 'done', 'generation_error' => null], ['id' => (int)$cardContract->id])->execute();

    // Д2-2а: the library is optional. Without it the card offers neither the button nor the step, a direct request
    // gets the refusal as before, and the section of the templates says what is switched off and what to install.
    $bareContract = $newContract(['worker_id' => $worker->id]);
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$bareContract->id]);
    $stand->check($code === '200' && mb_strpos($card, 'Сформировать по шаблону') !== false && mb_strpos($card, 'Сформируйте файл договора') !== false,
        'Д2-2а: с библиотекой карточка черновика предлагает «Сформировать по шаблону» и шаг «Сформируйте файл договора»');
    [$code, $page] = $request('cms/admin-cms-contract-template/view', ['pk' => (int)$template->id]);
    $stand->check($code === '200' && mb_strpos($page, 'data-sx-contract-no-library') === false, 'Д2-2а: с библиотекой в карточке шаблона предупреждения нет');
    DocxTemplate::$libraryClass = 'Missing\\Docx\\Library';
    try {
        [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$bareContract->id]);
        $stand->check($code === '200' && mb_strpos($card, 'Сформировать по шаблону') === false && mb_strpos($card, 'Сформируйте файл') === false
            && mb_strpos($card, 'admin-cms-contract/generate') === false && mb_strpos($card, 'Прикрепите текст договора') !== false && mb_strpos($card, 'Прикрепить файл') !== false,
            'Д2-2а: без библиотеки в карточке черновика нет ни кнопки «Сформировать по шаблону», ни шага «Сформируйте файл договора»: первый шаг — «Прикрепите текст договора»');
        [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$cardContract->id]);
        $stand->check($code === '200' && mb_strpos($card, 'Сформировать заново') === false && mb_strpos($card, 'admin-cms-contract/generate') === false
            && mb_strpos($card, 'по шаблону, редакция 1') !== false, 'Д2-2а: без библиотеки «Сформировать заново» скрыта; уже сформированный файл и его отметка остаются');
        [$code, $answer] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$bareContract->id], ['ContractGenerateForm' => ['template_id' => (int)$template->id]]);
        // The answer is JSON: the slash of the package name is escaped there.
        $stand->check($generated($bareContract) === [] && mb_strpos($answer, 'phpword') !== false && mb_strpos($answer, 'не установлена библиотека') !== false
            && ContractGenerator::statusOf($fresh($bareContract)) === 'none',
            'Д2-2а: прямой запрос формирования без библиотеки — прежний понятный отказ, договор не тронут');
        [$code, $page] = $request('cms/admin-cms-contract-template/view', ['pk' => (int)$template->id]);
        $stand->check($code === '200' && mb_strpos($page, 'data-sx-contract-no-library') !== false && mb_strpos($page, 'Формирование договоров по шаблонам выключено') !== false
            && mb_strpos($page, 'composer require phpoffice/phpword') !== false && mb_strpos($page, 'zip и gd') !== false && mb_strpos($page, 'Загрузить редакцию') !== false,
            'Д2-2а: карточка шаблона без библиотеки — предупреждение: формирование выключено и что установить; раздел доступен');
        // The list of the section: what it puts above the grid (the grid itself needs a real request — see the HTTP check).
        $listNotice = static function (): string {
            $controller = Yii::$app->createController('cms/admin-cms-contract-template')[0];
            $event = new \skeeks\cms\backend\events\ViewRenderEvent();
            call_user_func($controller->actions()['index']['on beforeRender'], $event);

            return (string)$event->content;
        };
        $notice = $listNotice();
        DocxTemplate::$libraryClass = 'PhpOffice\PhpWord\TemplateProcessor';
        $withLibrary = $listNotice();
        DocxTemplate::$libraryClass = 'Missing\Docx\Library';
        $stand->check(mb_strpos($notice, 'data-sx-contract-no-library') !== false && mb_strpos($notice, 'Формирование договоров по шаблонам выключено') !== false
            && mb_strpos($notice, 'composer require phpoffice/phpword') !== false && $withLibrary === '',
            'Д2-2а: список шаблонов без библиотеки — то же предупреждение над списком; с библиотекой его нет');
        $before = $versionsOf($template);
        [$code, $answer] = $request('cms/admin-cms-contract-template/version', ['pk' => (int)$template->id],
            ['ContractTemplateVersionForm' => ['files' => ['', $token($secondDocx)], 'comment' => 'Без библиотеки', 'is_current' => 0]]);
        $stand->check($versionsOf($template) === $before + 1 && mb_strpos($answer, 'Меток найдено: 4') !== false, 'Д2-2а: без библиотеки редакция загружается и проверяется как прежде');
    } finally {
        DocxTemplate::$libraryClass = 'PhpOffice\\PhpWord\\TemplateProcessor';
    }
    // Without the `zip` extension the upload is refused with a text, not broken.
    DocxTemplate::$zipClass = 'Missing\\ZipArchive';
    try {
        $before = $versionsOf($template);
        [$code, $answer] = $request('cms/admin-cms-contract-template/version', ['pk' => (int)$template->id],
            ['ContractTemplateVersionForm' => ['files' => ['', $token($secondDocx)], 'comment' => 'Без zip', 'is_current' => 0]]);
        $stand->check($code === '200' && $versionsOf($template) === $before && mb_strpos($answer, 'расширения PHP zip') !== false,
            'Д2-2а: без расширения zip загрузка редакции отклонена понятным текстом, редакция не создана');
    } finally {
        DocxTemplate::$zipClass = 'ZipArchive';
    }

    // Д2-2а: «Вернуть в работу» of a sent contract nobody signed, through the real controller.
    $sentCard = $newContract(['worker_id' => $worker->id]);
    $generator->request($sentCard, $v1, $admin);
    $sentCardFile = (int)$generated($sentCard)[0]->storage_file_id;
    $sentCardSend = ContractService::instance()->markSent($fresh($sentCard), ['sent_at' => CmsContract::today(), 'method' => CmsContractSend::METHOD_EMAIL, 'storage_file_id' => $sentCardFile]);
    $stand->actAs($worker);
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$sentCard->id]);
    $stand->check($code === '200' && mb_strpos($card, 'admin-cms-contract/reopen') === false && mb_strpos($card, 'Сформировать заново') === false,
        'Д2-2а: ответственный сотрудник (не администратор) в карточке отправленного договора «Вернуть в работу» не видит; формирование закрыто');
    [$code] = $request('cms/admin-cms-contract/reopen', ['pk' => (int)$sentCard->id], ['ContractAction' => ['comment' => '']]);
    $stand->check($code === '403' && $fresh($sentCard)->sent_at && !CmsContractSend::findOne((int)$sentCardSend->id)->isRecalled, 'Д2-2а: его прямой запрос возврата в работу — 403, отправка не отозвана');
    $stand->actAs($admin);
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$sentCard->id]);
    $stand->check($code === '200' && mb_strpos($card, 'admin-cms-contract/reopen') !== false && mb_strpos($card, 'Вернуть в работу') !== false
        && mb_strpos($card, 'data-sx-contract-send-recalled') === false, 'Д2-2а: администратору карточка отправленного договора без подписей предлагает «Вернуть в работу»');
    [$code, $window] = $request('cms/admin-cms-contract/reopen', ['pk' => (int)$sentCard->id]);
    $stand->check($code === '200' && mb_strpos($window, 'Отправка будет отмечена отозванной') !== false && mb_strpos($window, 'предупредите его сами') !== false,
        'Д2-2а: окно возврата говорит, что отправка будет отозвана, а контрагента CRM не извещает');
    [$code] = $request('cms/admin-cms-contract/reopen', ['pk' => (int)$sentCard->id], ['ContractAction' => ['comment' => '']]);
    $stand->check($code === '200' && !$fresh($sentCard)->sent_at && !$fresh($sentCard)->snapshot_at && CmsContractSend::findOne((int)$sentCardSend->id)->isRecalled,
        'Д2-2а: контроллер — отправленный договор возвращён в работу, отправка отмечена отозванной');
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$sentCard->id]);
    $stand->check($code === '200' && mb_strpos($card, 'data-sx-contract-send-recalled="'.(int)$sentCardSend->id.'"') !== false && mb_strpos($card, '>отозвана<') !== false
        && mb_strpos($card, 'Сформировать заново') !== false && mb_strpos($card, 'Отметить отправку') !== false && mb_strpos($card, 'admin-cms-contract/reopen') === false,
        'Д2-2а: карточка после возврата — отправка в истории с пометкой «отозвана», «Сформировать заново» и «Отметить отправку» доступны, возвращать больше нечего');
    [$code] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$sentCard->id], ['ContractGenerateForm' => ['template_id' => (int)$template->id]]);
    $stand->check(count($generated($sentCard)) === 1 && (int)$generated($sentCard)[0]->storage_file_id !== $sentCardFile, 'Д2-2а: контроллер — после возврата файл сформирован заново');

    // An employee without the permission of the templates.
    $stand->actAs($worker);
    foreach (['index' => [], 'view' => ['pk' => (int)$template->id], 'create' => [], 'update' => ['pk' => (int)$template->id], 'version' => ['pk' => (int)$template->id],
                 'current' => ['pk' => (int)$template->id, 'version' => (int)$uploaded->id], 'delete' => ['pk' => (int)$plain->id]] as $action => $get) {
        [$code, $page] = $request('cms/admin-cms-contract-template/'.$action, $get);
        $stand->check($code === '403' && mb_strpos($page, $suffix) === false, 'сотрудник без права: раздел шаблонов, действие «'.$action.'» — 403');
    }
    $before = $versionsOf($template);
    [$code] = $request('cms/admin-cms-contract-template/version', ['pk' => (int)$template->id], ['ContractTemplateVersionForm' => ['files' => ['', $token($secondDocx)]]]);
    $stand->check($code === '403' && $versionsOf($template) === $before, 'сотрудник без права: загрузка редакции — 403, редакция не создана');
    $directForm = new ContractTemplateVersionForm(['template' => $template]);
    $directForm->load(['ContractTemplateVersionForm' => ['files' => [$token($secondDocx)]]]);
    $stand->check(!$directForm->validate() && mb_strpos((string)$directForm->getFirstError('files'), 'Шаблоны договоров') !== false, 'и сама форма редакции без права отказывает');
    [$code, $file] = $request('cms/admin-cms-contract/template-file', ['version' => (int)$v1->id]);
    $stand->check($code === '200' && strpos($file, 'FILE:') === 0, 'сотрудник, который создаёт договоры, скачивает редакцию активного шаблона через раздел договоров');
    $db->createCommand()->update(CmsContractTemplate::tableName(), ['is_active' => 0], ['id' => (int)$plain->id])->execute();
    [$code] = $request('cms/admin-cms-contract/template-file', ['version' => (int)$plainVersion->id]);
    $stand->check($code === '404', 'редакция выключенного шаблона сотруднику без права не отдаётся');
    [$code] = $request('cms/admin-cms-contract/template-file', ['version' => 0]);
    $stand->check($code === '404', 'несуществующая редакция — 404');
    [$code, $typeForm] = $request('cms/admin-cms-contract-type/update', ['pk' => (int)$type->id]);
    $stand->check($code === '403' || mb_strpos($typeForm, 'default_template_id') === false, 'форма вида договора сотруднику без права шаблон по умолчанию не предлагает');
    // His own contract: he may generate (the right of editing the contract), the section of the templates is not linked.
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$cardContract->id]);
    $stand->check($code === '200' && mb_strpos($card, 'Сформировать заново') !== false, 'сотрудник — ответственный договора: карточка открыта, формирование доступно');
    [$code, $window] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$cardContract->id]);
    $stand->check($code === '200' && mb_strpos($window, 'admin-cms-contract-template') === false, 'его окно формирования на раздел шаблонов не ссылается');
    // Д2-2б: a link only to what the employee may open; otherwise the line says who corrects it.
    $db->createCommand()->update('{{%cms_contractor}}', ['doc_emails' => null], ['id' => [(int)$party->id, (int)$our->id]])->execute();
    $db->createCommand()->update(CmsContract::tableName(), ['number' => null], ['id' => (int)$cardContract->id])->execute();
    [$code, $window] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$cardContract->id]);
    $workerLinks = $fixLinks($window);
    [$partyCode] = $request('cms/admin-cms-contractor/update', ['pk' => (int)$party->id]);
    [$ourCode] = $request('cms/admin-cms-contractor-our/update', ['pk' => (int)$our->id]);
    [$ownCode] = $request('cms/admin-cms-contract/update', ['pk' => (int)$cardContract->id]);
    $stand->check($partyCode === '403' && $ourCode === '403' && $ownCode === '200', 'заготовка: сотруднику формы реквизитов контрагента и наших реквизитов закрыты, форма его договора открыта');
    $stand->check(count($workerLinks) === count($byTarget($workerLinks, ContractGenerator::TARGET_CONTRACT)) && count($workerLinks) === 1
        && mb_strpos($window, 'admin-cms-contractor/update') === false && mb_strpos($window, 'admin-cms-contractor-our/update') === false
        && mb_strpos($window, 'почта для обмена документами') !== false,
        'Д2-2б: сотруднику без права на цель ссылки «Исправить» нет — ни на реквизиты контрагента, ни на наши; на свой договор — есть');
    $stand->check(mb_strpos($window, 'data-sx-generate-fix-none="'.ContractGenerator::TARGET_OUR_CONTRACTOR.'"') !== false && mb_strpos($window, 'наши реквизиты исправит администратор') !== false
        && mb_strpos($window, 'data-sx-generate-fix-none="'.ContractGenerator::TARGET_CONTRACTOR.'"') !== false && mb_strpos($window, 'исправит ответственный за клиента или администратор') !== false,
        'Д2-2б: вместо ссылки пункт говорит, кто это исправит');
    $db->createCommand()->update('{{%cms_contractor}}', ['doc_emails' => 'docs@generation.test'], ['id' => (int)$party->id])->execute();
    $db->createCommand()->update('{{%cms_contractor}}', ['doc_emails' => 'our@generation.test'], ['id' => (int)$our->id])->execute();
    $db->createCommand()->update(CmsContract::tableName(), ['number' => 'Ш-ОКНО'], ['id' => (int)$cardContract->id])->execute();
    $was = (int)$generated($cardContract)[0]->storage_file_id;
    [$code] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$cardContract->id], ['ContractGenerateForm' => ['template_id' => (int)$template->id]]);
    $stand->check(count($generated($cardContract)) === 1 && (int)$generated($cardContract)[0]->storage_file_id !== $was, 'и формирует файл своего договора заново');
    // A contract he does not see: the card, the state, the window and the file answer as a missing contract.
    $hiddenContract = $contract;
    $hiddenFile = (int)$generated($hiddenContract)[0]->storage_file_id;
    $stand->check(!CmsContract::find()->forManager($worker)->andWhere([CmsContract::tableName().'.id' => (int)$hiddenContract->id])->exists(), 'заготовка: чужой договор сотруднику недоступен');
    foreach (['view' => [], 'generate' => [], 'generation-state' => [], 'file' => ['file' => $hiddenFile]] as $action => $more) {
        [$code, $page] = $request('cms/admin-cms-contract/'.$action, ['pk' => (int)$hiddenContract->id] + $more);
        $stand->check($code === '404' && mb_strpos($page, (string)$hiddenContract->number) === false, 'сотрудник без доступа к договору: «'.$action.'» — 404, номера в ответе нет');
    }
    [$code] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$hiddenContract->id], ['ContractGenerateForm' => ['template_id' => (int)$template->id]]);
    $stand->check($code === '404' && (int)$generated($hiddenContract)[0]->storage_file_id === $hiddenFile, 'и сформировать его файл он не может');
    $stand->check(CmsContractFile::storageFileDenied($hiddenFile, $worker) && !CmsContractFile::storageFileDenied($hiddenFile, $admin),
        'сформированный файл — файл договора: общее скачивание хранилища отказывает тому, кто не видит договор');
    $stand->actAs($admin);
    // ================================================================ Д2-3а. the additional fields of a kind
    // The standard related properties of the platform, owned by a kind: set at the kind, filled in the contract, put
    // into the template by `${field.<code>}`. Own kind ($otherType), invented fields.
    $stand->actAs($admin);
    $textHandler = \skeeks\cms\relatedProperties\propertyTypes\PropertyTypeText::class;
    $numberHandler = \skeeks\cms\relatedProperties\propertyTypes\PropertyTypeNumber::class;
    $property = static function (array $attributes) use ($otherType, $textHandler): CmsContractTypeProperty {
        $one = new CmsContractTypeProperty($attributes + ['cms_contract_type_id' => (int)$otherType->id, 'component' => $textHandler]);
        $one->save();

        return $one;
    };
    $stand->check(CmsContractTypeProperty::ready() && CmsContract::hasTypeProperties() && $contract->getBehavior(\skeeks\cms\models\behaviors\HasRelatedProperties::class) !== null,
        'Д2-3а: таблицы полей есть (m261214_150000), у договора — стандартное поведение связанных свойств');

    // --- the settings of a field and their errors
    $terms = $property(['name' => 'Условия поставки', 'code' => 'Delivery_Terms', 'component_settings' => ['fieldElement' => 'textarea'], 'required_mode' => CmsContractTypeProperty::REQUIRED_BLOCK, 'priority' => 20]);
    $delay = $property(['name' => 'Отсрочка, дней', 'code' => 'delay_days', 'component' => $numberHandler, 'required_mode' => CmsContractTypeProperty::REQUIRED_WARN, 'priority' => 10]);
    $note = $property(['name' => 'Особые условия', 'code' => 'special', 'priority' => 30, 'hint' => 'Пишется одной строкой']);
    $stand->check(!$terms->isNewRecord && $terms->code === 'delivery_terms' && $terms->tag === 'field.delivery_terms' && (int)$terms->is_required === 0 && !$delay->isNewRecord && !$note->isNewRecord,
        'Д2-3а: поля вида созданы; код приведён к нижнему регистру и даёт метку ${field.delivery_terms}; стандартная «обязательность» не включается');
    $bad = [];
    foreach (['пусто' => '', 'кириллица' => 'условия', 'с цифры' => '1terms', 'дефис' => 'delivery-terms', 'пробел' => 'delivery terms', 'точка' => 'a.b'] as $what => $code) {
        $one = $property(['name' => 'Неверный код', 'code' => $code]);
        if ($one->isNewRecord && $one->hasErrors('code')) {
            $bad[] = $what;
        }
    }
    $repeat = $property(['name' => 'Повтор кода', 'code' => 'SPECIAL']);
    $otherKind = new CmsContractTypeProperty(['cms_contract_type_id' => (int)$type->id, 'name' => 'Тот же код у другого вида', 'code' => 'special', 'component' => $textHandler]);
    $stand->check(count($bad) === 6 && $repeat->isNewRecord && $repeat->hasErrors('code') && $otherKind->save(),
        'Д2-3а: неверный код (пусто, кириллица, с цифры, дефис, пробел, точка) и повтор кода в виде — ошибка поля «Код»; у другого вида тот же код разрешён ('.implode(', ', $bad).')');
    $otherKind->delete();
    $wrongHandler = $property(['name' => 'Файл', 'code' => 'file_field', 'component' => \skeeks\cms\relatedProperties\propertyTypes\PropertyTypeStorageFile::class]);
    $wrongMode = $property(['name' => 'Режим', 'code' => 'mode_field', 'required_mode' => 'always']);
    $wrongDocument = $property(['name' => 'Документ', 'code' => 'doc_field', 'child_kind' => 'letter']);
    $stand->check($wrongHandler->isNewRecord && $wrongHandler->hasErrors('component') && $wrongMode->isNewRecord && $wrongMode->hasErrors('required_mode')
        && $wrongDocument->isNewRecord && $wrongDocument->hasErrors('child_kind'),
        'Д2-3а: элемент формы — только из тех, чьё значение — текст шаблона; обязательность и документ — из своих списков');
    $forced = $property(['name' => 'Стандартная обязательность', 'code' => 'std_required', 'is_required' => 1]);
    $stand->check(!$forced->isNewRecord && (int)CmsContractTypeProperty::findOne((int)$forced->id)->is_required === 0,
        'Д2-3а: стандартная галочка «обязательное» не сохраняется — она запретила бы сохранить черновик договора');
    $forced->delete();
    $chosen = $property(['name' => 'Выбор «пусто»', 'code' => 'empty_choice', 'required_mode' => CmsContractTypeProperty::REQUIRED_NONE, 'child_kind' => CmsContractTypeProperty::DOCUMENT_MAIN]);
    $stored = $db->createCommand('SELECT required_mode, child_kind FROM cms_contract_type_property WHERE id = :id', [':id' => (int)$chosen->id])->queryOne();
    $stand->check(!$chosen->isNewRecord && $stored === ['required_mode' => null, 'child_kind' => null] && $chosen->requiredName === 'Не обязательно' && $chosen->documentName === 'Основной договор'
        && $terms->requiredName === 'Обязательно' && $delay->requiredName === 'Желательно',
        'Д2-3а: «Не обязательно» и «Основной договор» формы поля хранятся пустым значением');
    $chosen->delete();

    // --- the right: who manages the templates; the section of the kinds itself is the administrator's
    $stand->actAs($worker);
    $byWorker = $property(['name' => 'Поле сотрудника', 'code' => 'by_worker']);
    $renamed = CmsContractTypeProperty::findOne((int)$note->id);
    $renamed->name = 'Переименовано сотрудником';
    $stand->check($byWorker->isNewRecord && $byWorker->hasErrors('name') && !$renamed->save() && CmsContractTypeProperty::findOne((int)$note->id)->name === 'Особые условия',
        'Д2-3а: сотрудник без права «Шаблоны договоров» поле вида не создаёт и не меняет');
    foreach (['index' => [], 'create' => ['CmsContractTypeProperty' => ['cms_contract_type_id' => (int)$otherType->id]], 'update' => ['pk' => (int)$note->id], 'delete' => ['pk' => (int)$note->id]] as $action => $get) {
        [$code, $page] = $request('cms/admin-cms-contract-type-property/'.$action, $get, $action === 'delete' ? [] : null);
        $stand->check($code === '403' && mb_strpos($page, 'Особые условия') === false, 'Д2-3а: раздел полей вида сотруднику закрыт — «'.$action.'»: 403');
    }
    $stand->actAs($admin);
    // (A grid is not drawn outside a backend request: the tab and the list are looked at in a browser.)
    $typeController = Yii::$app->createController('cms/admin-cms-contract-type')[0];
    $typeController->model = $otherType;
    $tabAction = $typeController->createAction('properties');
    $stand->check($tabAction && $tabAction->isAllow && $tabAction->name === 'Дополнительные поля' && $tabAction->controllerRoute === '/cms/admin-cms-contract-type-property'
        && $tabAction->relation === ['cms_contract_type_id' => 'id'], 'Д2-3а: в карточке вида — вкладка «Дополнительные поля»: стандартный список свойств этого вида');
    [$code, $form] = $request('cms/admin-cms-contract-type-property/update', ['pk' => (int)$terms->id]);
    $stand->check($code === '200' && mb_strpos($form, 'name="CmsContractTypeProperty[code]"') !== false && mb_strpos($form, 'name="CmsContractTypeProperty[required_mode]"') !== false
        && mb_strpos($form, 'name="CmsContractTypeProperty[child_kind]"') !== false && mb_strpos($form, 'CmsContractTypeProperty[is_required]') === false
        && mb_strpos($form, 'fieldElement') !== false, 'Д2-3а: форма поля — код, обязательность, документ, настройки элемента формы; стандартной галочки «обязательное» нет');
    [$code] = $request('cms/admin-cms-contract-type-property/update', ['pk' => (int)$note->id], ['CmsContractTypeProperty' => ['name' => 'Особые условия', 'code' => 'special',
        'component' => $textHandler, 'hint' => 'Одной строкой', 'priority' => 30, 'cms_contract_type_id' => (int)$otherType->id, 'is_active' => 1], 'fieldElement' => 'textInput', 'rows' => 5]);
    $stand->check($code === '200' && CmsContractTypeProperty::findOne((int)$note->id)->hint === 'Одной строкой', 'Д2-3а: POST формы поля сохраняет его ('.$code.')');

    // --- the fields in a contract: the form, the save, the card, the journal
    $fieldsContract = $newContract(['cms_contract_type_id' => (int)$otherType->id, 'number' => 'ДП-1']);
    $stand->check(array_keys($fieldsContract->getTypeProperties()) === ['delay_days', 'delivery_terms', 'special'], 'Д2-3а: у договора — поля его вида в заданном порядке');
    $stand->check($contract->getTypeProperties() === [] && $contract->getTypePropertyTexts() === [], 'Д2-3а: у договора другого вида этих полей нет');
    [$code, $form] = $request('cms/admin-cms-contract/update', ['pk' => (int)$fieldsContract->id]);
    $positions = array_map(static fn($name) => mb_strpos($form, 'name="RelatedPropertiesModel['.$name.']"'), ['delay_days', 'delivery_terms', 'special']);
    $stand->check($code === '200' && !in_array(false, $positions, true) && $positions[0] < $positions[1] && $positions[1] < $positions[2]
        && mb_strpos($form, 'data-sx-contract-type-properties') !== false && mb_strpos($form, 'Дополнительные поля') !== false
        && (bool)preg_match('~<textarea[^>]*name="RelatedPropertiesModel\[delivery_terms\]"~u', $form)
        && mb_strpos($form, 'data-sx-contract-property-required="block"') !== false && mb_strpos($form, 'data-sx-contract-property-required="warn"') !== false
        && mb_strpos($form, 'Одной строкой') !== false,
        'Д2-3а: форма договора — блок «Дополнительные поля»: поля по порядку, многострочное — textarea, подсказка поля и пометка обязательности');
    [, $otherForm] = $request('cms/admin-cms-contract/update', ['pk' => (int)$contract->id]);
    $stand->check(mb_strpos($otherForm, 'data-sx-contract-type-properties') === false, 'Д2-3а: у договора вида без полей блока нет');
    $multiline = "Самовывоз со склада.\nОтгрузка по вторникам & четвергам <до 12:00>, код \${field.special}";
    $base = ['number' => 'ДП-1', 'contract_date' => '2026-12-10', 'subject' => 'Оказание услуг', 'cms_contract_type_id' => (int)$otherType->id];
    $logsWas = $logCount($fieldsContract);
    [$code] = $request('cms/admin-cms-contract/update', ['pk' => (int)$fieldsContract->id], ['CmsContract' => $base, 'RelatedPropertiesModel' => ['delivery_terms' => $multiline, 'delay_days' => '14', 'special' => '']]);
    $saved = $fresh($fieldsContract);
    $stand->check($code === '200' && $saved->getTypePropertyTexts() === ['delay_days' => '14', 'delivery_terms' => $multiline, 'special' => ''],
        'Д2-3а: POST формы договора сохраняет значения полей как введены — переносы строк и спецсимволы целы; пустое обязательное поле сохранению не мешает ('.$code.')');
    $entry = (string)$db->createCommand('SELECT data FROM cms_log WHERE model_code = :code AND model_id = :id ORDER BY id DESC LIMIT 1', [':code' => CmsContract::class, ':id' => (int)$saved->id])->queryScalar();
    $entry = json_decode($entry, true) ?: [];
    $stand->check($logCount($saved) === $logsWas + 1 && ($entry['field.delivery_terms']['name'] ?? null) === 'Условия поставки' && ($entry['field.delivery_terms']['as_text'] ?? null) === $multiline
        && ($entry['field.delay_days']['as_text'] ?? null) === '14' && ($entry['field.delay_days']['old_as_text'] ?? null) === '' && !isset($entry['field.special']),
        'Д2-3а: журнал договора — одна запись правки с названиями изменённых полей, прежним и новым значением; неизменённое поле не названо ('.($logCount($saved) - $logsWas).': '.mb_substr(json_encode($entry, JSON_UNESCAPED_UNICODE), 0, 400).')');
    [$code] = $request('cms/admin-cms-contract/update', ['pk' => (int)$fieldsContract->id], ['CmsContract' => $base, 'RelatedPropertiesModel' => ['delivery_terms' => $multiline, 'delay_days' => '14', 'special' => '']]);
    $stand->check($logCount($saved) === $logsWas + 1, 'Д2-3а: сохранение без изменений записи в журнал не добавляет');
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$fieldsContract->id]);
    $stand->check($code === '200' && mb_strpos($card, 'data-sx-contract-type-properties') !== false && mb_strpos($card, 'Условия поставки') !== false
        && mb_strpos($card, \yii\helpers\Html::encode($multiline)) !== false && mb_strpos($card, 'Особые условия') === false,
        'Д2-3а: карточка договора показывает заполненные поля (текст экранирован), пустые не показывает');
    [, $longAnswer] = $request('cms/admin-cms-contract/update', ['pk' => (int)$fieldsContract->id], ['CmsContract' => $base, 'RelatedPropertiesModel' => ['delivery_terms' => str_repeat('я', 20001)]]);
    $stand->check($fresh($fieldsContract)->getTypePropertyTexts()['delivery_terms'] === $multiline && mb_strpos($longAnswer, 'Условия поставки') !== false,
        'Д2-3а: значение длиннее 20 000 знаков отклоняется с названием поля, договор не сохранён');
    $api = $fresh($fieldsContract);
    $api->setTypePropertyValues(['special' => 'Без предоплаты', 'unknown_code' => 'x']);
    $stand->check($api->save() && $fresh($fieldsContract)->getTypePropertyTexts()['special'] === 'Без предоплаты', 'Д2-3а: значения задаются и программно (setTypePropertyValues), неизвестный код не принимается');

    // --- the marks: the memo, the values, an unknown mark
    $fieldsTemplate = new CmsContractTemplate(['name' => 'Шаблон с полями '.$suffix, 'cms_contract_type_id' => (int)$otherType->id]);
    $fieldsTemplate->save();
    $fieldsDocx = $docx->make([['Договор № ${contract.number}'], ['Условия: ${field.delivery_terms}'], ['Отсрочка ${field.delay_days} дн. Прочее: ${field.absent}.']]);
    [$fv1, $inspection] = CmsContractTemplateVersion::upload($fieldsTemplate, $token($fieldsDocx), 'С полями');
    $stand->check($fv1 && $inspection['unknown'] === ['field.absent'], 'Д2-3а: при загрузке редакции метки полей вида известны, метка поля, которого у вида нет, — неизвестная ('.json_encode($inspection['unknown'] ?? null).')');
    $catalog = \skeeks\cms\contract\template\ContractTags::catalog(null, CmsContractTypeProperty::forTemplate($fieldsTemplate));
    $stand->check(($catalog[\skeeks\cms\contract\template\ContractTags::FIELDS_GROUP] ?? null) === ['field.delay_days' => 'Отсрочка, дней', 'field.delivery_terms' => 'Условия поставки',
            'field.special' => 'Особые условия — Одной строкой'] && !isset(\skeeks\cms\contract\template\ContractTags::catalog(null, CmsContractTypeProperty::forTemplate($template))[\skeeks\cms\contract\template\ContractTags::FIELDS_GROUP]),
        'Д2-3а: памятка меток — группа «Дополнительные поля вида» с метками и названиями полей этого вида; у шаблона другого вида её нет');
    [$code, $memo] = $request('cms/admin-cms-contract-template/view', ['pk' => (int)$fieldsTemplate->id]);
    $stand->check($code === '200' && mb_strpos($memo, '${field.delivery_terms}') !== false && mb_strpos($memo, 'Дополнительные поля вида') !== false
        && (bool)preg_match('~sx-contract-tag--unknown[^>]*>\$\{field\.absent\}~u', $memo) && !preg_match('~sx-contract-tag--unknown[^>]*>\$\{field\.delivery_terms\}~u', $memo),
        'Д2-3а: карточка шаблона — метки полей в памятке; метка без поля помечена как неизвестная, метка поля — нет');
    $values = \skeeks\cms\contract\template\ContractTags::values($fresh($fieldsContract), $admin);
    $stand->check($values['field.delivery_terms'] === $multiline && $values['field.delay_days'] === '14' && $values['field.special'] === 'Без предоплаты' && !isset($values['field.absent']),
        'Д2-3а: значения меток ${field.…} — значения полей договора');

    // --- «чего не хватает»
    $emptyContract = $newContract(['cms_contract_type_id' => (int)$otherType->id, 'number' => 'ДП-2']);
    $fieldItems = static fn(array $items): array => array_values(array_filter($items, static fn($item) => mb_strpos($item['text'], 'Не заполнено поле') !== false));
    $items = $fieldItems($generator->missing($emptyContract, $fv1, $admin));
    $stand->check(count($items) === 2 && mb_strpos($items[0]['text'], '«Отсрочка, дней»') !== false && $items[0]['blocking'] === false
        && mb_strpos($items[1]['text'], '«Условия поставки»') !== false && $items[1]['blocking'] === true
        && $items[1]['target'] === ContractGenerator::TARGET_CONTRACT && (int)$items[1]['id'] === (int)$emptyContract->id && $items[1]['anchor'] === '#relatedpropertiesmodel-delivery_terms',
        'Д2-3а: пустое «обязательное» поле блокирует формирование, «желательное» — предупреждение; необязательное пустое поле в список не попадает');
    $stand->check(mb_strpos((string)$generator->blockingError($emptyContract, $fv1, $admin), '«Условия поставки»') !== false
        && $refusal(static fn() => $generator->request($emptyContract, $fv1, $admin)) !== null && $generated($emptyContract) === [],
        'Д2-3а: без обязательного поля файл не формируется — отказ называет поле');
    // A template without the mark of the obligatory field: the field cannot spoil the text — a warning only.
    $plainDocx = $docx->make([['Договор № ${contract.number}, отсрочка ${field.delay_days}']]);
    $plainTemplate = new CmsContractTemplate(['name' => 'Шаблон без метки поля '.$suffix, 'cms_contract_type_id' => (int)$otherType->id]);
    $plainTemplate->save();
    [$pv1] = CmsContractTemplateVersion::upload($plainTemplate, $token($plainDocx));
    $items = $fieldItems($generator->missing($emptyContract, $pv1, $admin));
    $stand->check(count($items) === 2 && !array_filter($items, static fn($item) => $item['blocking']) && $generator->blockingError($emptyContract, $pv1, $admin) === null,
        'Д2-3а: обязательное поле, метки которого в выбранном шаблоне нет, формирование не блокирует — остаётся предупреждением');
    [$code, $window] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$emptyContract->id]);
    $links = array_values(array_filter($fixLinks($window), static fn($link) => $ends($link, '#relatedpropertiesmodel-delivery_terms')));
    $stand->check($code === '200' && mb_strpos($window, 'Не заполнено поле «Условия поставки»') !== false && count($links) >= 1
        && mb_strpos($links[0]['url'], 'admin-cms-contract/update?pk='.(int)$emptyContract->id) !== false && $inWindow($links[0]) && $links[0]['target'] === ContractGenerator::TARGET_CONTRACT,
        'Д2-3а: окно формирования — пункт о поле со ссылкой «Исправить» выезжающим окном на форму договора у этого поля');
    $target = parse_url($links[0]['url']);
    parse_str((string)($target['query'] ?? ''), $query);
    [$code, $fixForm] = $request('cms/admin-cms-contract/update', $query);
    $stand->check($code === '200' && mb_strpos($fixForm, 'id="relatedpropertiesmodel-delivery_terms"') !== false && mb_strpos($fixForm, 'sx-form-field-anchor') === false
        && mb_strpos($fixForm, "window.location.hash") !== false, 'Д2-3а: форма по ссылке «Исправить» открывается, поле с таким id в ней есть, форма сама показывает поле из адреса');

    // --- the file: multi-line text, special characters; the data of the file; «данные изменились»
    $generator->request($fresh($fieldsContract), $fv1, $admin);
    $fieldsFile = $generated($fieldsContract)[0] ?? null;
    $fieldsPath = $fieldsFile ? $pathOf((int)$fieldsFile->storage_file_id) : '';
    $fieldsText = $fieldsPath !== '' ? $docx->text($fieldsPath) : '';
    $stand->check($fieldsFile && $docx->isReadable($fieldsPath) && mb_strpos($fieldsText, 'Условия: Самовывоз со склада.') !== false
        && mb_strpos($fieldsText, 'Отгрузка по вторникам & четвергам <до 12:00>, код ${field.special}') !== false && mb_strpos($fieldsText, 'Отсрочка 14 дн.') !== false
        && mb_strpos($fieldsText, '${field.absent}') !== false,
        'Д2-3а: в сформированном файле — значения полей: спецсимволы (&, <, ${) целы и не подставляются повторно, метка без поля осталась как есть');
    $lines = preg_split('/\R/u', $fieldsText);
    $first = array_values(array_filter(array_keys($lines), static fn($i) => mb_strpos($lines[$i], 'Самовывоз со склада.') !== false))[0] ?? null;
    $stand->check($first !== null && mb_strpos($lines[$first], 'Отгрузка') === false && mb_strpos((string)($lines[$first + 1] ?? ''), 'Отгрузка по вторникам') === 0,
        'Д2-3а: многострочный текст сохраняет перенос строки в документе');
    $data = json_decode((string)$fresh($fieldsContract)->template_data, true);
    $stand->check(($data['values']['field.delivery_terms'] ?? null) === $multiline && ($data['values']['field.delay_days'] ?? null) === '14' && !$generator->isOutdated($fresh($fieldsContract)),
        'Д2-3а: значения полей сохранены в данных сформированного файла; файл актуален');
    $changed = $fresh($fieldsContract);
    $changed->setTypePropertyValues(['delay_days' => '30']);
    $changed->save();
    $stand->check($generator->isOutdated($fresh($fieldsContract)), 'Д2-3а: значение поля изменено после формирования — «данные изменились, сформируйте заново»');
    [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$fieldsContract->id]);
    $stand->check(mb_strpos($card, 'data-sx-contract-generation="outdated"') !== false, 'Д2-3а: карточка договора показывает это предупреждение');

    // --- a child document: the fields of its own document
    $appendixField = $property(['name' => 'Состав работ', 'code' => 'scope', 'child_kind' => CmsContract::CHILD_APPENDIX, 'required_mode' => CmsContractTypeProperty::REQUIRED_BLOCK]);
    $child = $stand->contract(['parent_id' => (int)$fieldsContract->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => '1', 'contract_date' => '2026-12-11', 'text_file' => false]);
    $addendum = $stand->contract(['parent_id' => (int)$fieldsContract->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'number' => '1', 'contract_date' => '2026-12-11', 'text_file' => false]);
    $stand->check(!$appendixField->isNewRecord && array_keys($child->getTypeProperties()) === ['scope'] && $addendum->getTypeProperties() === []
        && array_keys($fresh($fieldsContract)->getTypeProperties()) === ['delay_days', 'delivery_terms', 'special'],
        'Д2-3а: у приложения — поля, заданные для приложений этого вида; у соглашения и у основного договора их нет');
    [$code, $childForm] = $request('cms/admin-cms-contract/update', ['pk' => (int)$child->id]);
    $stand->check($code === '200' && mb_strpos($childForm, 'name="RelatedPropertiesModel[scope]"') !== false && mb_strpos($childForm, 'RelatedPropertiesModel[delivery_terms]') === false,
        'Д2-3а: форма приложения — только его поле');
    $appendixCatalog = \skeeks\cms\contract\template\ContractTags::catalog(null, CmsContractTypeProperty::forDocument((int)$otherType->id, CmsContract::CHILD_APPENDIX));
    $stand->check(array_keys($appendixCatalog[\skeeks\cms\contract\template\ContractTags::FIELDS_GROUP]) === ['field.scope'], 'Д2-3а: памятка шаблона приложения — метки полей приложения');

    // --- a fixed contract: the fields follow «Предмет» — edited by the rule of the contract itself
    $sentContract = $newContract(['cms_contract_type_id' => (int)$otherType->id, 'number' => 'ДП-3', 'status' => CmsContract::STATUS_ACTIVE]);
    $sentContract = $fresh($sentContract);
    $sentContract->setTypePropertyValues(['special' => 'После подписания']);
    $sentContract->subject = 'Предмет после подписания';
    $stand->check($sentContract->save() && $fresh($sentContract)->getTypePropertyTexts()['special'] === 'После подписания' && $fresh($sentContract)->subject === 'Предмет после подписания',
        'Д2-3а: у действующего договора поля правятся так же, как «Предмет» (правило Д1 для данных договора не ослаблено и не ужесточено)');
    $db->createCommand()->update(CmsContract::tableName(), ['status' => CmsContract::STATUS_TERMINATED], ['id' => (int)$sentContract->id])->execute();
    [$code, $answer] = $request('cms/admin-cms-contract/update', ['pk' => (int)$sentContract->id], ['CmsContract' => ['number' => 'ДП-3', 'subject' => 'Правка расторгнутого'],
        'RelatedPropertiesModel' => ['special' => 'Правка расторгнутого']]);
    $stand->check($fresh($sentContract)->getTypePropertyTexts()['special'] === 'После подписания' && $fresh($sentContract)->subject === 'Предмет после подписания',
        'Д2-3а: расторгнутый договор не редактируется — ни «Предмет», ни дополнительные поля ('.$code.')');

    // --- a change of the settings of a kind with filled contracts
    $termsNow = CmsContractTypeProperty::findOne((int)$terms->id);
    $refused = $refusal(static fn() => $termsNow->delete());
    $stand->check($termsNow->hasValues() && $refused === CmsContractTypeProperty::HAS_VALUES_ERROR && CmsContractTypeProperty::findOne((int)$terms->id) !== null
        && $fresh($fieldsContract)->getTypePropertyTexts()['delivery_terms'] === $multiline, 'Д2-3а: поле, заполненное в договорах, не удаляется — значения целы');
    $rawRefused = false;
    try {
        $db->createCommand()->delete(CmsContractTypeProperty::tableName(), ['id' => (int)$terms->id])->execute();
    } catch (\yii\db\Exception $e) {
        $rawRefused = true;
    }
    $stand->check($rawRefused && (int)$db->createCommand('SELECT COUNT(*) FROM cms_contract_property WHERE property_id = :id', [':id' => (int)$terms->id])->queryScalar() > 0,
        'Д2-3а: и мимо модели — внешний ключ не даёт удалить поле вместе со значениями');
    [$code] = $request('cms/admin-cms-contract-type-property/delete', ['pk' => (int)$terms->id], []);
    $stand->check($code === '403' && CmsContractTypeProperty::findOne((int)$terms->id) !== null, 'Д2-3а: действие «Удалить» у заполненного поля закрыто ('.$code.')');
    $moved = CmsContractTypeProperty::findOne((int)$terms->id);
    $moved->child_kind = CmsContract::CHILD_APPENDIX;
    $movedType = CmsContractTypeProperty::findOne((int)$terms->id);
    $movedType->cms_contract_type_id = (int)$type->id;
    $stand->check(!$moved->save() && $moved->hasErrors('child_kind') && !$movedType->save() && $movedType->hasErrors('cms_contract_type_id'),
        'Д2-3а: заполненное поле не переносится в другой документ или вид');
    $unused = $property(['name' => 'Никем не заполнено', 'code' => 'unused']);
    $stand->check(!$unused->isNewRecord && !$unused->hasValues() && $unused->delete() !== false && CmsContractTypeProperty::findOne((int)$unused->id) === null, 'Д2-3а: поле без значений удаляется');
    $recoded = CmsContractTypeProperty::findOne((int)$terms->id);
    $recoded->code = 'shipping_terms';
    $stand->check($recoded->save() && $fresh($fieldsContract)->getTypePropertyTexts() === ['delay_days' => '30', 'shipping_terms' => $multiline, 'special' => 'Без предоплаты']
        && \skeeks\cms\contract\template\ContractTags::values($fresh($fieldsContract))['field.shipping_terms'] === $multiline,
        'Д2-3а: смена кода поля значений не теряет — они привязаны к полю, а не к коду; метка становится новой');
    $unknownNow = array_values(array_filter($generator->missing($fresh($fieldsContract), $fv1, $admin), static fn($item) => mb_strpos($item['text'], 'нечем заполнить') !== false))[0]['text'] ?? '';
    $stand->check(mb_strpos($unknownNow, '${field.delivery_terms}') !== false && mb_strpos($unknownNow, '${field.delay_days}') === false,
        'Д2-3а: прежняя метка в загруженном шаблоне после смены кода — «нечем заполнить», о ней сказано при формировании; метки существующих полей к таким не относятся');
    $recoded->code = 'delivery_terms';
    $recoded->save();
    $hidden = CmsContractTypeProperty::findOne((int)$note->id);
    $hidden->is_active = 0;
    $hidden->save();
    $afterHide = $fresh($fieldsContract);
    [, $hiddenForm] = $request('cms/admin-cms-contract/update', ['pk' => (int)$fieldsContract->id]);
    $stand->check(array_keys($afterHide->getTypeProperties()) === ['delay_days', 'delivery_terms'] && mb_strpos($hiddenForm, 'RelatedPropertiesModel[special]') === false
        && !isset(\skeeks\cms\contract\template\ContractTags::values($afterHide)['field.special'])
        && (string)$db->createCommand('SELECT value FROM cms_contract_property WHERE property_id = :p AND element_id = :e', [':p' => (int)$note->id, ':e' => (int)$fieldsContract->id])->queryScalar() === 'Без предоплаты',
        'Д2-3а: выключенное поле исчезает из формы и из меток, его значение в базе сохранено');
    $hidden->is_active = 1;
    $hidden->save();
    $stand->check($fresh($fieldsContract)->getTypePropertyTexts()['special'] === 'Без предоплаты', 'Д2-3а: включённое обратно поле показывает прежнее значение');

    // --- a change of the kind of a draft: the values never move to a field of the same code
    $sameCode = new CmsContractTypeProperty(['cms_contract_type_id' => (int)$type->id, 'name' => 'Особые условия другого вида', 'code' => 'special', 'component' => $textHandler]);
    $sameCode->save();
    $switched = $fresh($fieldsContract);
    $before = array_keys($switched->getTypeProperties());
    $switched->cms_contract_type_id = (int)$type->id;
    // The form of a contract changes the kind of the very object it shows: its fields follow at once.
    $stand->check($before === ['delay_days', 'delivery_terms', 'special'] && array_keys($switched->getTypeProperties()) === ['special']
        && $switched->getTypePropertyTexts() === ['special' => ''], 'Д2-3а: вид изменён у открытого договора — поля и значения сразу нового вида, прежние не показываются');
    $switched->save();
    $switched = $fresh($fieldsContract);
    $stand->check((int)$switched->cms_contract_type_id === (int)$type->id && $switched->getTypePropertyTexts() === ['special' => '']
        && \skeeks\cms\contract\template\ContractTags::values($switched)['field.special'] === '',
        'Д2-3а: у черновика сменён вид — поле нового вида с тем же кодом пусто, значение прежнего вида в него не подставлено');
    $switched->cms_contract_type_id = (int)$otherType->id;
    $switched->save();
    $stand->check($fresh($fieldsContract)->getTypePropertyTexts()['special'] === 'Без предоплаты', 'Д2-3а: вид возвращён — значения прежнего вида на месте (они не удалялись)');
    $sameCode->delete();

    // --- the visibility: the values are data of the contract
    $stand->actAs($worker);
    $stand->check(!CmsContract::find()->forManager($worker)->andWhere([CmsContract::tableName().'.id' => (int)$fieldsContract->id])->exists(), 'Д2-3а (заготовка): договор с полями сотруднику не виден');
    foreach (['view' => null, 'update' => null, 'generate' => null] as $action => $unused) {
        [$code, $page] = $request('cms/admin-cms-contract/'.$action, ['pk' => (int)$fieldsContract->id]);
        $stand->check($code === '404' && mb_strpos($page, 'Самовывоз') === false && mb_strpos($page, 'Без предоплаты') === false, 'Д2-3а: сотрудник без доступа к договору — «'.$action.'»: 404, значений полей нет');
    }
    [$code] = $request('cms/admin-cms-contract/update', ['pk' => (int)$fieldsContract->id], ['CmsContract' => ['number' => 'ДП-1'], 'RelatedPropertiesModel' => ['special' => 'Чужая правка']]);
    $stand->check($code === '404' && $fresh($fieldsContract)->getTypePropertyTexts()['special'] === 'Без предоплаты', 'Д2-3а: и записать значение поля чужого договора он не может ('.$code.')');
    $stand->actAs($admin);
    $stand->check(!array_filter(array_keys(CmsContract::getTableSchema()->columns), static fn($column) => mb_strpos($column, 'property') !== false || mb_strpos($column, 'field') !== false),
        'Д2-3а: значения полей лежат в своей таблице — у договора нет колонки с ними (ни список, ни поиск, ни общий вывод договора их не получают)');
    if (class_exists('\skeeks\cms\mcp\services\CmsContractService')) {
        $apiService = Yii::createObject(\skeeks\cms\mcp\services\CmsContractService::class);
        $answer = $apiService->contractGet(['id' => (int)$fieldsContract->id]);
        // The data of the generated file (`template_data`) are a column of the contract the tool gave before this step:
        // the values the file was made with are there, as the values of every other mark.
        $withFile = mb_strpos(json_encode($answer['template_data'] ?? null, JSON_UNESCAPED_UNICODE), 'Самовывоз') !== false;
        unset($answer['template_data']);
        $got = json_encode($answer, JSON_UNESCAPED_UNICODE);
        $stand->check(mb_strpos($got, 'Без предоплаты') === false && mb_strpos($got, 'Самовывоз') === false && ($answer['number'] ?? null) === 'ДП-1',
            'Д2-3а: инструмент cms_contract_get работает как прежде; своих ключей у полей в ответе нет (чтение и запись через API — шаг Д2-6)'
            .($withFile ? '; значения, с которыми сформирован файл, видны в прежнем template_data' : ''));
    }

    // --- a contract goes with its values; a kind — with its fields
    $gone = $newContract(['cms_contract_type_id' => (int)$otherType->id, 'number' => 'ДП-4']);
    $gone->setTypePropertyValues(['special' => 'Удаляемое значение']);
    $gone->save();
    $goneId = (int)$gone->id;
    $valuesOf = static fn(int $id): int => (int)$db->createCommand('SELECT COUNT(*) FROM cms_contract_property WHERE element_id = :id', [':id' => $id])->queryScalar();
    $had = $valuesOf($goneId);
    $fresh($gone)->delete();
    $stand->check($had === 1 && $valuesOf($goneId) === 0, 'Д2-3а: значения полей удаляются вместе со своим договором');

    // ================================================================ Д2-4. the PDF of a generated file
    // The converter is replaced by stub programs (a real LibreOffice is tried at the end when the stand has one):
    // every run of a stub writes its arguments into a file, so «the program was not started» is seen.
    $stand->actAs($admin);
    $pdfService = \skeeks\cms\contract\template\ContractPdf::instance();
    $converter = \skeeks\cms\contract\template\PdfConverter::instance();
    $stubDir = sys_get_temp_dir().'/sx-pdf-stubs-'.$suffix;
    @mkdir($stubDir, 0700, true);
    $callsFile = $stubDir.'/calls.log';
    $stub = static function (string $name, string $body) use ($stubDir, $callsFile): string {
        $path = $stubDir.'/'.$name.'.sh';
        file_put_contents($path, "#!/bin/sh\necho \"\$@\" >> '".$callsFile."'\nout=''; prev=''; last=''\nfor a in \"\$@\"; do if [ \"\$prev\" = '--outdir' ]; then out=\"\$a\"; fi; prev=\"\$a\"; last=\"\$a\"; done\n"
            ."name=\$(basename \"\$last\" .docx)\n".$body."\n");
        chmod($path, 0700);

        return $path;
    };
    $stubs = [
        'ok' => $stub('ok', "printf '%%PDF-1.4 stub of %s\\n' \"\$name\" > \"\$out/\$name.pdf\""),
        'fail' => $stub('fail', "echo 'internal failure: /secret/path' >&2\nexit 3"),
        'empty' => $stub('empty', ": > \"\$out/\$name.pdf\""),
        'notpdf' => $stub('notpdf', "echo '<html>not a pdf</html>' > \"\$out/\$name.pdf\""),
        // A run that never ends, with a child of its own: both carry the arguments of the run in their command line.
        'hang' => $stub('hang', "( while :; do :; done ) &\nwhile :; do :; done"),
    ];
    $calls = static fn(): int => is_file($callsFile) ? count(file($callsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : 0;
    $useConverter = static function (?string $path, int $timeout = 20): void {
        Yii::$app->skeeks->contractPdfConverter = $path;
        Yii::$app->skeeks->contractPdfTimeout = $timeout;
    };
    $workDirs = static fn(): array => glob(sys_get_temp_dir().'/sx-contract-pdf-*') ?: [];
    $pdfRows = static fn(CmsContract $one): array => CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$one->id])->andWhere(['not', ['source_storage_file_id' => null]])->all();
    $docxRows = static fn(CmsContract $one): array => CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$one->id, 'source_storage_file_id' => null])
        ->andWhere(['not', ['template_version_id' => null]])->all();
    $pdfError = static fn(CmsContract $one): ?string => $db->createCommand('SELECT pdf_error FROM cms_contract WHERE id = :id', [':id' => (int)$one->id])->queryScalar() ?: null;
    $stand->check(\skeeks\cms\contract\template\ContractPdf::ready() && in_array('pdf_error', CmsContract::generationAttributes(), true),
        'Д2-4: колонки шага есть (m261214_170000); причина отказа PDF — служебная колонка, как состояние формирования');

    // --- the converter itself
    $sample = $docx->make([['Договор № 1'], ['Текст договора']]);
    $made = $stubDir.'/made.pdf';
    $convert = static function (string $stubPath, int $timeout = 20) use ($useConverter, $converter, $sample, $made): ?string {
        $useConverter($stubPath, $timeout);
        @unlink($made);
        try {
            $converter->convert($sample, $made);
        } catch (\skeeks\cms\contract\template\PdfConverterException $e) {
            return $e->getMessage();
        }

        return null;
    };
    $before = $workDirs();
    $stand->check($convert($stubs['ok']) === null && is_file($made) && strpos((string)file_get_contents($made), '%PDF-1.4 stub of contract') === 0 && $workDirs() === $before,
        'Д2-4: конвертер — успех: PDF получен, рабочий каталог запуска убран');
    $line = (string)(file($callsFile, FILE_IGNORE_NEW_LINES)[0] ?? '');
    $stand->check(mb_strpos($line, '--headless') !== false && mb_strpos($line, '-env:UserInstallation=file://') !== false && mb_strpos($line, '/sx-contract-pdf-') !== false
        && mb_strpos($line, '--infilter=MS Word 2007 XML') !== false && mb_strpos($line, '--convert-to pdf:writer_pdf_Export') !== false
        && mb_strpos($line, '/in/contract.docx') !== false && mb_strpos($line, basename($sample)) === false,
        'Д2-4: программа запускается без интерфейса, со своим профилем и каталогом на запуск, только с фильтром Word; документ передан копией под нейтральным именем');
    $stand->check($convert($stubs['fail']) === \skeeks\cms\contract\template\PdfConverter::FAILED && !is_file($made) && $workDirs() === $before,
        'Д2-4: конвертер завершился с ошибкой — причина словами без технического текста, каталог убран');
    $stand->check($convert($stubs['empty']) === \skeeks\cms\contract\template\PdfConverter::EMPTY_RESULT && $convert($stubs['notpdf']) === \skeeks\cms\contract\template\PdfConverter::EMPTY_RESULT
        && !is_file($made) && $workDirs() === $before, 'Д2-4: пустой файл и файл, который не начинается как PDF, — отказ «пустой или испорченный файл»');
    $started = microtime(true);
    $hangReason = $convert($stubs['hang'], 2);
    $elapsed = microtime(true) - $started;
    usleep(300000);
    $left = [];
    foreach (@scandir('/proc') ?: [] as $entry) {
        $cmd = ctype_digit((string)$entry) ? (string)@file_get_contents('/proc/'.$entry.'/cmdline') : '';
        if ($cmd !== '' && strpos($cmd, $stubDir.'/hang.sh') !== false) {
            $left[] = (int)$entry;
        }
    }
    $stand->check($hangReason === \skeeks\cms\contract\template\PdfConverter::TIMEOUT && $elapsed < 8 && $left === [] && $workDirs() === $before,
        'Д2-4: зависший конвертер — отказ по времени ('.round($elapsed, 1).' с при лимите 2 с), процесс и его дочерний процесс завершены, каталог убран');
    $stand->check($convert($stubDir.'/absent.sh') === \skeeks\cms\contract\template\PdfConverter::NOT_STARTED && $workDirs() === $before, 'Д2-4: программы по указанному пути нет — «конвертер не запустился»');
    $callsWas = $calls();
    $stand->check($convert('') === \skeeks\cms\contract\template\PdfConverter::NOT_CONFIGURED && !$converter->isConfigured() && $calls() === $callsWas,
        'Д2-4: путь не задан — конвертера нет, программа не вызывается');

    // --- without a converter: everything as before
    $useConverter(null);
    $plain = $newContract();
    $callsWas = $calls();
    $generator->request($plain, $v1, $admin);
    $state = $pdfService->state($fresh($plain));
    $stand->check(count($docxRows($plain)) === 1 && $pdfRows($plain) === [] && $state['docx'] && !$state['pdf'] && !$state['available'] && $state['error'] === null
        && $calls() === $callsWas && $pdfError($plain) === null && \skeeks\cms\contract\template\ContractGenerator::statusOf($fresh($plain)) === ContractGenerator::STATUS_DONE,
        'Д2-4: без конвертера файл формируется как прежде — только DOCX, программа не вызывается, отказа нет');
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$plain->id]);
    $stand->check($code === '200' && mb_strpos($card, 'data-sx-contract-pdf="off"') !== false && mb_strpos($card, \skeeks\cms\contract\template\PdfConverter::NOT_CONFIGURED) !== false
        && mb_strpos($card, 'data-sx-contract-pdf-make') === false && mb_strpos($card, 'data-sx-contract-pdf-preview') === false && mb_strpos($card, 'data-sx-contract-pdf="error"') === false,
        'Д2-4: карточка без конвертера — одна спокойная строка, без кнопки и без ошибки');
    $stand->check($pdfService->denyReason($fresh($plain), $admin) === \skeeks\cms\contract\template\PdfConverter::NOT_CONFIGURED, 'Д2-4: «Сформировать PDF» без конвертера — отказ словами');
    [$code, $answer] = $request('cms/admin-cms-contract/pdf', ['pk' => (int)$plain->id], []);
    $stand->check($code === '200' && mb_strpos($answer, '"success":false') !== false && $pdfRows($plain) === [] && $calls() === $callsWas, 'Д2-4: и прямой запрос без конвертера — отказ, программа не вызывается');

    // --- a DOCX made before the step (no PDF): «Сформировать PDF»
    $useConverter($stubs['ok']);
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$plain->id]);
    $stand->check(mb_strpos($card, 'data-sx-contract-pdf="none"') !== false && mb_strpos($card, 'data-sx-contract-pdf-make') !== false && $pdfService->can($fresh($plain), $admin),
        'Д2-4: конвертер появился — у прежнего договора с DOCX карточка предлагает «Сформировать PDF»');
    $callsWas = $calls();
    $getRefused = $refusal(static fn() => $request('cms/admin-cms-contract/pdf', ['pk' => (int)$plain->id]));
    $stand->check($getRefused !== null && $pdfRows($plain) === [] && $calls() === $callsWas, 'Д2-4: «Сформировать PDF» запросом GET — отказ, программа не вызывается ('.$getRefused.')');
    $docxFile = $docxRows($plain)[0];
    [$code, $answer] = $request('cms/admin-cms-contract/pdf', ['pk' => (int)$plain->id], []);
    $pair = $pdfRows($plain);
    $stand->check($code === '200' && mb_strpos($answer, '"success":true') !== false && count($pair) === 1 && (int)$pair[0]->source_storage_file_id === (int)$docxFile->storage_file_id
        && (int)$pair[0]->template_version_id === (int)$docxFile->template_version_id && $pair[0]->role === CmsContractFile::ROLE_DRAFT && $pair[0]->isConvertedPdf && !$docxFile->isConvertedPdf
        && count($docxRows($plain)) === 1 && (int)$docxRows($plain)[0]->storage_file_id === (int)$docxFile->storage_file_id,
        'Д2-4: «Сформировать PDF» — PDF прикреплён парой к сформированному DOCX (связь по файлу), вид «текст договора»; DOCX не перегенерирован');
    $pdfStored = CmsStorageFile::findOne((int)$pair[0]->storage_file_id);
    $stand->check($pdfStored && mb_substr((string)$pdfStored->original_name, -4) === '.pdf' && mb_strpos((string)$pdfStored->original_name, 'Проверка шаблонов') === 0
        && strpos((string)file_get_contents($pathOf((int)$pdfStored->id)), '%PDF-') === 0, 'Д2-4: файл PDF назван как договор, с расширением .pdf, и лежит в хранилище');
    [$code, $answer] = $request('cms/admin-cms-contract/pdf', ['pk' => (int)$plain->id], []);
    $stand->check(mb_strpos($answer, '"success":false') !== false && count($pdfRows($plain)) === 1 && $pdfService->denyReason($fresh($plain), $admin) === \skeeks\cms\contract\template\ContractPdf::ALREADY_ERROR,
        'Д2-4: второе нажатие подряд второго PDF не создаёт');
    $stand->check($fresh($plain)->defaultSentFileId() === (int)$pair[0]->storage_file_id && $fresh($plain)->hasContractFile(),
        'Д2-4: пара DOCX и PDF — один текст договора: отправляемым по умолчанию предлагается PDF, шаг «сформируйте файл» засчитан');

    // --- the card: the preview and the downloads; the inline answer
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$plain->id]);
    $inlineUrl = 'file='.(int)$pair[0]->storage_file_id.'&amp;inline=1';
    $stand->check($code === '200' && mb_strpos($card, 'data-sx-contract-pdf="ready"') !== false && (bool)preg_match('~<iframe[^>]*'.preg_quote($inlineUrl, '~').'[^>]*data-sx-contract-pdf-preview~u', $card)
        && mb_strpos($card, 'data-sx-contract-pdf-download="pdf"') !== false && mb_strpos($card, 'data-sx-contract-pdf-download="docx"') !== false
        && mb_strpos($card, 'data-sx-contract-pdf-open') !== false && mb_strpos($card, 'data-sx-contract-pdf-make') === false && mb_strpos($card, (string)$pdfStored->src) === false,
        'Д2-4: карточка — предпросмотр PDF по адресу действия договора, «Скачать PDF», «Скачать DOCX», запасная ссылка «Открыть PDF»; публичного адреса файла нет');
    $headersOf = static function () {
        $headers = Yii::$app->response->headers;

        return [(string)$headers->get('Content-Type'), (string)$headers->get('Content-Disposition'), (string)$headers->get('X-Content-Type-Options'), (string)$headers->get('Content-Security-Policy')];
    };
    [$code] = $request('cms/admin-cms-contract/file', ['pk' => (int)$plain->id, 'file' => (int)$pair[0]->storage_file_id, 'inline' => 1]);
    [$contentType, $disposition, $sniff, $csp] = $headersOf();
    $stand->check($code === '200' && strpos($contentType, 'application/pdf') === 0 && strpos($disposition, 'inline') === 0 && $sniff === 'nosniff' && strpos($csp, "default-src 'none'") === 0,
        'Д2-4: предпросмотр — PDF отдаётся для просмотра в браузере (inline, application/pdf, nosniff, запрет на исполнение содержимого)');
    [$code] = $request('cms/admin-cms-contract/file', ['pk' => (int)$plain->id, 'file' => (int)$pair[0]->storage_file_id]);
    [$contentType, $disposition] = $headersOf();
    $stand->check($code === '200' && strpos($disposition, 'attachment') === 0 && strpos($contentType, 'application/octet-stream') === 0, 'Д2-4: «Скачать PDF» — скачивание, как любой файл договора');
    [$code] = $request('cms/admin-cms-contract/file', ['pk' => (int)$plain->id, 'file' => (int)$docxFile->storage_file_id, 'inline' => 1]);
    [$contentType, $disposition] = $headersOf();
    $stand->check($code === '200' && strpos($disposition, 'attachment') === 0 && strpos($contentType, 'application/octet-stream') === 0, 'Д2-4: DOCX и с параметром inline отдаётся только скачиванием');
    // A file a person attached is never shown inline, whatever it is.
    $manualPdf = (int)$fresh($plain)->attachFiles([$stand->token('manual.pdf')], CmsContractFile::ROLE_OTHER)[0]->storage_file_id;
    [$code] = $request('cms/admin-cms-contract/file', ['pk' => (int)$plain->id, 'file' => $manualPdf, 'inline' => 1]);
    [$contentType, $disposition] = $headersOf();
    $stand->check($code === '200' && strpos($disposition, 'attachment') === 0, 'Д2-4: PDF, прикреплённый человеком, в браузере не открывается — только скачивание');
    // A converted file whose bytes are not a PDF any more is not shown inline either.
    file_put_contents($pathOf((int)$pdfStored->id), '<html><script>alert(1)</script></html>');
    [$code] = $request('cms/admin-cms-contract/file', ['pk' => (int)$plain->id, 'file' => (int)$pdfStored->id, 'inline' => 1]);
    [$contentType, $disposition] = $headersOf();
    $stand->check(strpos($disposition, 'attachment') === 0 && strpos($contentType, 'application/pdf') !== 0, 'Д2-4: файл пары, содержимое которого не PDF, для просмотра не отдаётся');
    file_put_contents($pathOf((int)$pdfStored->id), "%PDF-1.4 stub\n");

    // --- a regeneration replaces the pair; a refusal keeps the DOCX
    $oldDocx = (int)$docxFile->storage_file_id;
    $oldPdf = (int)$pdfStored->id;
    $oldPdfPath = $pathOf($oldPdf);
    $edited = $fresh($plain);
    $edited->subject = 'Предмет после PDF';
    $edited->save();
    $stand->check($generator->isOutdated($fresh($plain)), 'Д2-4: данные договора изменились — «сформируйте заново» относится к паре');
    $generator->request($fresh($plain), $v1, $admin);
    $newDocx = $docxRows($plain);
    $newPdf = $pdfRows($plain);
    $stand->check(count($newDocx) === 1 && count($newPdf) === 1 && (int)$newDocx[0]->storage_file_id !== $oldDocx && (int)$newPdf[0]->storage_file_id !== $oldPdf
        && (int)$newPdf[0]->source_storage_file_id === (int)$newDocx[0]->storage_file_id && !CmsStorageFile::find()->andWhere(['id' => [$oldDocx, $oldPdf]])->exists() && !is_file($oldPdfPath)
        && \skeeks\cms\contract\template\ContractGenerator::statusOf($fresh($plain)) === ContractGenerator::STATUS_DONE && !$generator->isOutdated($fresh($plain)),
        'Д2-4: перегенерация заменяет оба файла — новая пара связана между собой, прежние DOCX и PDF удалены из хранилища');
    $useConverter($stubs['fail']);
    $pairBefore = [(int)$newDocx[0]->storage_file_id, (int)$newPdf[0]->storage_file_id];
    $generator->request($fresh($plain), $v1, $admin);
    $afterFail = $docxRows($plain);
    $stand->check(count($afterFail) === 1 && !in_array((int)$afterFail[0]->storage_file_id, $pairBefore, true) && $pdfRows($plain) === []
        && $pdfError($plain) === \skeeks\cms\contract\template\PdfConverter::FAILED && \skeeks\cms\contract\template\ContractGenerator::statusOf($fresh($plain)) === ContractGenerator::STATUS_DONE
        && !CmsStorageFile::find()->andWhere(['id' => $pairBefore])->exists(),
        'Д2-4: отказ конвертации не отменяет договор и DOCX — файл сформирован, PDF прежнего текста убран вместе с ним, причина сохранена');
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$plain->id]);
    $stand->check(mb_strpos($card, 'data-sx-contract-pdf="error"') !== false && mb_strpos($card, 'PDF не сформирован: '.\skeeks\cms\contract\template\PdfConverter::FAILED) !== false
        && mb_strpos($card, 'data-sx-contract-pdf-make') !== false && mb_strpos($card, '/secret/path') === false && mb_strpos($card, 'data-sx-contract-generation="error"') === false,
        'Д2-4: карточка — «PDF не сформирован: причина» с действием «Сформировать PDF»; технического текста нет, формирование файла ошибкой не считается');
    [$code, $answer] = $request('cms/admin-cms-contract/pdf', ['pk' => (int)$plain->id], []);
    $stand->check(mb_strpos($answer, '"success":false') !== false && mb_strpos($answer, 'PDF не сформирован') !== false && mb_strpos($answer, '/secret/path') === false && $pdfRows($plain) === [],
        'Д2-4: повтор при том же отказе — ответ словами, без технического текста');
    $useConverter($stubs['ok']);
    $docxKept = (int)$afterFail[0]->storage_file_id;
    [$code, $answer] = $request('cms/admin-cms-contract/pdf', ['pk' => (int)$plain->id], []);
    $stand->check(mb_strpos($answer, '"success":true') !== false && count($pdfRows($plain)) === 1 && (int)$docxRows($plain)[0]->storage_file_id === $docxKept && $pdfError($plain) === null,
        'Д2-4: повтор после отказа делает только PDF — DOCX тот же, причина отказа снята');
    // The reason belongs to the file it was about: a new file starts without it, whatever happens to the converter.
    $useConverter($stubs['fail']);
    $generator->request($fresh($plain), $v1, $admin);
    $hadReason = $pdfError($plain);
    $useConverter(null);
    $generator->request($fresh($plain), $v1, $admin);
    $stand->check($hadReason === \skeeks\cms\contract\template\PdfConverter::FAILED && $pdfError($plain) === null && $pdfRows($plain) === [],
        'Д2-4: формирование заново снимает причину отказа прежнего файла (и когда конвертера уже нет)');
    $useConverter($stubs['ok']);
    $stand->check($generator->request($fresh($plain), $v1, $admin) === ContractGenerator::STATUS_DONE && $pdfError($plain) === null && count($pdfRows($plain)) === 1,
        'Д2-4: следующее формирование с конвертером делает пару');

    // --- a removal in the form: the PDF goes with its DOCX
    $formDocx = $docxRows($plain)[0];
    $formPdf = $pdfRows($plain)[0];
    $formContract = $fresh($plain);
    $formContract->fileRoles = [(int)$formDocx->storage_file_id => CmsContract::FILE_DELETE];
    $stand->check($formContract->save() && $docxRows($plain) === [] && $pdfRows($plain) === [] && !CmsStorageFile::find()->andWhere(['id' => (int)$formPdf->storage_file_id])->exists(),
        'Д2-4: DOCX удалён в форме договора — его PDF удалён вместе с ним (PDF без своего документа не остаётся)');

    // --- a contract without a generated file; an employee without the access
    $noFile = $newContract();
    $stand->check($pdfService->denyReason($noFile, $admin) === \skeeks\cms\contract\template\ContractPdf::NO_DOCX_ERROR, 'Д2-4: у договора нет сформированного файла — «Сформировать PDF» отказано словами');
    $noFile->attachFiles([$stand->token('manual.docx')], CmsContractFile::ROLE_DRAFT);
    $callsWas = $calls();
    [$code, $answer] = $request('cms/admin-cms-contract/pdf', ['pk' => (int)$noFile->id], []);
    $stand->check(mb_strpos($answer, '"success":false') !== false && $pdfRows($noFile) === [] && $calls() === $callsWas,
        'Д2-4: текст договора, прикреплённый вручную, не конвертируется — программа не вызывается');
    $sentPdf = $newContract();
    $generator->request($sentPdf, $v1, $admin);
    $sentPair = [(int)$docxRows($sentPdf)[0]->storage_file_id, (int)$pdfRows($sentPdf)[0]->storage_file_id];
    $stand->actAs($worker);
    foreach (['file' => ['file' => $sentPair[1], 'inline' => 1], 'file ' => ['file' => $sentPair[1]]] as $action => $more) {
        [$code, $page] = $request('cms/admin-cms-contract/'.trim($action), ['pk' => (int)$sentPdf->id] + $more);
        $stand->check($code === '404', 'Д2-4: сотрудник без доступа к договору — '.(isset($more['inline']) ? 'предпросмотр' : 'скачивание').' PDF: 404');
    }
    $callsWas = $calls();
    [$code] = $request('cms/admin-cms-contract/pdf', ['pk' => (int)$sentPdf->id], []);
    $stand->check($code === '404' && $calls() === $callsWas, 'Д2-4: и «Сформировать PDF» чужого договора — 404, программа не вызывается');
    $stand->check(CmsContractFile::storageFileDenied($sentPair[1], $worker) && !CmsContractFile::storageFileDenied($sentPair[1], $admin)
        && !CmsStorageFile::find()->andWhere(['id' => $sentPair[1]])->andWhere(CmsContractFile::storageListCondition(CmsStorageFile::tableName().'.id', $worker))->exists(),
        'Д2-4: PDF — файл договора: общее скачивание и общий список хранилища закрыты тому, кто не видит договор');
    $stand->actAs($admin);

    // --- after a sending the pair is fixed; a return to work and a new generation keep what was sent
    ContractService::instance()->markSent($fresh($sentPdf), ['sent_at' => CmsContract::today(), 'method' => CmsContractSend::METHOD_EMAIL, 'storage_file_id' => $sentPair[1]]);
    $callsWas = $calls();
    $stand->check($pdfService->denyReason($fresh($sentPdf), $admin) === ContractGenerator::SENT_ERROR && $refusal(static fn() => $generator->request($fresh($sentPdf), $v1, $admin)) !== null
        && [(int)$docxRows($sentPdf)[0]->storage_file_id, (int)$pdfRows($sentPdf)[0]->storage_file_id] === $sentPair && $calls() === $callsWas,
        'Д2-4: после отправки пара неизменна — ни формирование заново, ни «Сформировать PDF» не выполняются');
    [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$sentPdf->id]);
    $stand->check(mb_strpos($card, 'data-sx-contract-pdf="ready"') !== false && mb_strpos($card, 'data-sx-contract-pdf-make') === false, 'Д2-4: карточка отправленного договора показывает предпросмотр и скачивание пары');
    $sentNoPdf = $newContract();
    $useConverter(null);
    $generator->request($sentNoPdf, $v1, $admin);
    $useConverter($stubs['ok']);
    ContractService::instance()->markSent($fresh($sentNoPdf), ['sent_at' => CmsContract::today(), 'method' => CmsContractSend::METHOD_EMAIL, 'storage_file_id' => (int)$docxRows($sentNoPdf)[0]->storage_file_id]);
    $callsWas = $calls();
    [, $answer] = $request('cms/admin-cms-contract/pdf', ['pk' => (int)$sentNoPdf->id], []);
    [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$sentNoPdf->id]);
    $stand->check(mb_strpos($answer, '"success":false') !== false && $pdfRows($sentNoPdf) === [] && $calls() === $callsWas && mb_strpos($card, 'data-sx-contract-pdf-make') === false,
        'Д2-4: договор отправлен с одним DOCX — «Сформировать PDF» после отправки не предлагается и не выполняется');
    ContractService::instance()->reopen($fresh($sentPdf));
    $generator->request($fresh($sentPdf), $v1, $admin);
    $keptPdf = CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$sentPdf->id, 'storage_file_id' => $sentPair[1]])->one();
    $pairNow = [(int)$docxRows($sentPdf)[0]->storage_file_id, (int)$pdfRows($sentPdf)[0]->storage_file_id];
    $stand->check($keptPdf && $keptPdf->role === CmsContractFile::ROLE_SENT && !$keptPdf->isConvertedPdf && !$keptPdf->isGenerated && is_file($pathOf($sentPair[1]))
        && !CmsStorageFile::find()->andWhere(['id' => $sentPair[0]])->exists() && !array_intersect($pairNow, $sentPair) && count($pdfRows($sentPdf)) === 1,
        'Д2-4: возврат в работу и формирование заново — отправленный PDF остаётся в истории как отправленный файл (уже не пара), его DOCX убран, новая пара — своя');

    // --- with the background jobs: the direct run of the job makes the pair; the state covers the conversion
    if ($hadJobs) {
        Yii::$container->set(ContractGenerator::class, ContractGenerator::class);
        try {
            $jobsGenerator = ContractGenerator::instance();
            $queuedPdf = $newContract();
            $callsWas = $calls();
            $stand->check($jobsGenerator->request($queuedPdf, $v1, $admin) === ContractGenerator::STATUS_QUEUED && $docxRows($queuedPdf) === [] && $calls() === $callsWas,
                'Д2-4: с фоновыми задачами запрос только ставит задание — ни DOCX, ни PDF в запросе не делаются');
            $useConverter($stubs['ok']);
            $stand->check($jobsGenerator->runQueued((int)$queuedPdf->id, (int)$admin->id) === ContractGenerator::STATUS_DONE && count($docxRows($queuedPdf)) === 1 && count($pdfRows($queuedPdf)) === 1
                && \skeeks\cms\contract\template\ContractGenerator::statusOf($fresh($queuedPdf)) === ContractGenerator::STATUS_DONE,
                'Д2-4: задание (прямое выполнение) делает и DOCX, и PDF; после него состояние — «сформирован»');
            $stand->check($jobsGenerator->runQueued((int)$queuedPdf->id, (int)$admin->id) === ContractGenerator::STATUS_NONE && count($pdfRows($queuedPdf)) === 1, 'Д2-4: повторный запуск задания второй пары не делает');
        } finally {
            Yii::$container->set(ContractGenerator::class, SyncContractGenerator::class);
        }
    }
    // The state while the PDF is being made (asked from inside a converter): «Файл формируется…».
    $during = $newContract();
    $duringFile = $stubDir.'/during.txt';
    // (the converter runs with an environment of its own: the stub is given what it needs through a file)
    file_put_contents($stubDir.'/during.env', json_encode(['dsn' => $db->dsn, 'user' => $db->username, 'pass' => $db->password, 'id' => (int)$during->id, 'out' => $duringFile]));
    $duringStub = $stub('during', "printf '%%PDF-1.4 stub\\n' > \"\$out/\$name.pdf\"\nphp -r '\$e = json_decode(file_get_contents(\"".$stubDir."/during.env\"), true); \$c = new PDO(\$e[\"dsn\"], \$e[\"user\"], \$e[\"pass\"]); "
        ."file_put_contents(\$e[\"out\"], (string)\$c->query(\"SELECT generation_status FROM cms_contract WHERE id = \".(int)\$e[\"id\"])->fetchColumn());'");
    $useConverter($duringStub);
    $generator->request($during, $v1, $admin);
    $stand->check(is_file($duringFile) && trim((string)file_get_contents($duringFile)) === ContractGenerator::STATUS_QUEUED
        && \skeeks\cms\contract\template\ContractGenerator::statusOf($fresh($during)) === ContractGenerator::STATUS_DONE && count($pdfRows($during)) === 1,
        'Д2-4: пока идёт конвертация, состояние договора — «Файл формируется…»; после неё — «сформирован»');

    // --- a real LibreOffice, when the stand has one: a table, Cyrillic, a multi-line value
    $real = getenv('TEST_SOFFICE') ?: '/usr/bin/soffice';
    if (is_executable($real)) {
        $useConverter($real, 120);
        $realDocx = $docx->make([['Договор № ${contract.number} от ${contract.date_text}'], ['${our.intro}, и ${party.intro}, заключили договор.'], ['Предмет: ${contract.subject}.'], ['${party.requisites}']],
            ['table' => [['Тариф', 'Цена, ₽'], ['Базовый', '1 000']]]);
        [$rv] = CmsContractTemplateVersion::upload($template, $token($realDocx), 'Для настоящего конвертера');
        $realContract = $newContract(['subject' => "Оказание услуг.\nВторая строка предмета"]);
        $startedReal = microtime(true);
        $generator->request($realContract, $rv, $admin);
        $realPdf = $pdfRows($realContract)[0] ?? null;
        $realPath = $realPdf ? $pathOf((int)$realPdf->storage_file_id) : '';
        $stand->check($realPdf && is_file($realPath) && filesize($realPath) > 3000 && strpos((string)file_get_contents($realPath, false, null, 0, 5), '%PDF-') === 0 && $pdfError($realContract) === null
            && $workDirs() === $before, 'Д2-4: настоящий LibreOffice — PDF сформирован из DOCX с таблицей и кириллицей ('.($realPdf ? filesize($realPath) : 0).' байт, '
            .round(microtime(true) - $startedReal, 1).' с), рабочих каталогов не осталось');
        CmsContractTemplateVersion::findOne((int)$v1->id)->makeCurrent();
    } else {
        echo "skip  LibreOffice на стенде нет: настоящий конвертер не проверялся\n";
    }
    $useConverter(null);
    array_map('unlink', glob($stubDir.'/*') ?: []);
    @rmdir($stubDir);
} catch (\Throwable $e) {
    $failed = $e;
} finally {
    while (($open = $db->getTransaction()) && $open->isActive) {
        $open->rollBack();
    }
    // The stub converters of the PDF section (a failed check leaves the section before its own cleanup).
    if (!empty($stubDir) && is_dir($stubDir)) {
        array_map('unlink', glob($stubDir.'/*') ?: []);
        @rmdir($stubDir);
    }
    if (Yii::$app->has('skeeks')) {
        Yii::$app->skeeks->contractPdfConverter = null;
    }
    Yii::$container->set(ContractGenerator::class, ContractGenerator::class);
    DocxTemplate::$libraryClass = 'PhpOffice\\PhpWord\\TemplateProcessor';
    DocxTemplate::$zipClass = 'ZipArchive';
    $stand->actAs($admin);
    // Own records only: the kinds of this run with their templates and contracts, the companies and their requisites.
    $typeIds = array_filter([$type ? (int)$type->id : 0, $otherType ? (int)$otherType->id : 0]);
    $companyIds = array_map(static fn($company) => (int)$company->id, $companies);
    $contractIds = $companyIds ? array_map('intval', $db->createCommand('SELECT id FROM cms_contract WHERE cms_company_id IN ('.implode(',', $companyIds).')')->queryColumn()) : [];
    $files = [];
    if ($contractIds) {
        $in = implode(',', $contractIds);
        $files = array_map('intval', $db->createCommand('SELECT storage_file_id FROM cms_contract_file WHERE cms_contract_id IN ('.$in.')')->queryColumn());
        $files = array_merge($files, array_map('intval', $db->createCommand('SELECT storage_file_id FROM cms_contract_send WHERE cms_contract_id IN ('.$in.') AND storage_file_id IS NOT NULL')->queryColumn()));
        $db->createCommand('DELETE FROM cms_contract_file WHERE cms_contract_id IN ('.$in.')')->execute();
        $db->createCommand('DELETE FROM cms_contract_send WHERE cms_contract_id IN ('.$in.')')->execute();
        $db->createCommand('DELETE FROM cms_contract WHERE parent_id IN ('.$in.')')->execute();
        $db->createCommand('DELETE FROM cms_contract WHERE id IN ('.$in.')')->execute();
    }
    // The journal: only the entries of the records of this run.
    $ownLog = static function (string $class, array $ids, bool $sub = false) use ($db, $logsBefore) {
        if ($ids) {
            $db->createCommand()->delete('{{%cms_log}}', ['and', ['>', 'id', $logsBefore], [$sub ? 'sub_model_code' : 'model_code' => $class], [$sub ? 'sub_model_id' : 'model_id' => $ids]])->execute();
        }
    };
    $ownLog(CmsContract::class, $contractIds);
    $ownLog(CmsContract::class, $contractIds, true);
    $ownLog(CmsContractType::class, $typeIds);
    if ($typeIds) {
        $in = implode(',', $typeIds);
        $ownLog(CmsContractTemplate::class, array_map('intval', $db->createCommand('SELECT id FROM cms_contract_template WHERE cms_contract_type_id IN ('.$in.')')->queryColumn()));
        $db->createCommand('UPDATE cms_contract_type SET default_template_id = NULL WHERE id IN ('.$in.')')->execute();
        $files = array_merge($files, array_map('intval', $db->createCommand('SELECT v.storage_file_id FROM cms_contract_template_version v
            JOIN cms_contract_template t ON t.id = v.cms_contract_template_id WHERE t.cms_contract_type_id IN ('.$in.')')->queryColumn()));
        $db->createCommand('DELETE v FROM cms_contract_template_version v JOIN cms_contract_template t ON t.id = v.cms_contract_template_id WHERE t.cms_contract_type_id IN ('.$in.')')->execute();
        $db->createCommand('DELETE FROM cms_contract_template WHERE cms_contract_type_id IN ('.$in.')')->execute();
        $db->createCommand('DELETE FROM cms_contract_type WHERE id IN ('.$in.')')->execute();
    }
    // The stored files of this run: those of its contracts and editions, and whatever a rolled back step left.
    $ownFiles = ['and', ['>', 'id', $storageBefore], ['or', ['id' => array_unique($files) ?: [0]],
        // …by the names only this run gives: the generated files of its kinds and the uploads of its forms.
        ['like', 'original_name', 'Проверка шаблонов%'.$suffix.'%', false], ['like', 'original_name', 'Приложение №%', false],
        ['original_name' => ['template.docx', 'template.pdf', 'manual.docx', 'fixture-text.docx']]]];
    foreach (CmsStorageFile::find()->andWhere($ownFiles)->all() as $file) {
        try {
            $file->delete();
        } catch (\Throwable $e) {
            echo 'cleanup: файл #'.(int)$file->id.' не удалён: '.$e->getMessage()."\n";
        }
    }
    if ($companyIds) {
        $in = implode(',', $companyIds);
        $db->createCommand('DELETE FROM cms_log WHERE id > :id AND (cms_company_id IN ('.$in.') OR (model_code = :code AND model_id IN ('.$in.')))',
            [':id' => $logsBefore, ':code' => \skeeks\cms\models\CmsCompany::class])->execute();
        $db->createCommand('DELETE FROM cms_company2contractor WHERE cms_company_id IN ('.$in.')')->execute();
        $db->createCommand('DELETE FROM cms_company WHERE id IN ('.$in.')')->execute();
    }
    $db->createCommand('DELETE FROM cms_contractor_bank WHERE cms_contractor_id > :id', [':id' => $contractorsBefore])->execute();
    $db->createCommand('DELETE FROM cms_log WHERE id > :id AND model_code = :code AND model_id > :contractor', [':id' => $logsBefore, ':code' => CmsContractor::class, ':contractor' => $contractorsBefore])->execute();
    $db->createCommand('DELETE FROM cms_contractor WHERE id > :id AND inn LIKE :inn', [':id' => $contractorsBefore, ':inn' => '77001000%'])->execute();
    $docx->cleanup();
    $residue = (int)$db->createCommand('SELECT COUNT(*) FROM cms_contract_type WHERE name LIKE :name', [':name' => '%'.$suffix])->queryScalar()
        + (int)$db->createCommand('SELECT COUNT(*) FROM cms_company WHERE name LIKE :name', [':name' => '%шаблоны%'.$suffix])->queryScalar()
        + (int)$db->createCommand('SELECT COUNT(*) FROM cms_contract_template WHERE name LIKE :name', [':name' => '%'.$suffix])->queryScalar()
        + (int)CmsStorageFile::find()->andWhere($ownFiles)->count();
    echo 'cleanup: '.($residue ? 'ОСТАЛОСЬ записей: '.$residue : 'свои записи убраны')."\n";
}
if ($failed) {
    echo $failed->getMessage()."\n".$failed->getFile().':'.$failed->getLine()."\n";
    exit(1);
}
echo 'OK contract-generation-stand: '.$stand->checks." checks\n";
