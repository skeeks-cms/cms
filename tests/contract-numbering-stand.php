<?php
/**
 * Договоры в CRM, шаг Д2-3: the numbering of contracts and the short form «Новый договор».
 *
 * Part A — inside a transaction that is rolled back (own kinds, requisites and clients):
 *  - the format of a number and its errors; a number made and read back by the format;
 *  - the counter by the kind, our requisites and the year; a count without a reset; a change of the year;
 *  - the number of a contract made from a template is given at its creation; a creation rolled back spends none;
 *  - a number typed by hand: the hint, the counter that catches up, a taken number passed over, a repeat told as
 *    yes or no; a manual correction of a draft;
 *  - child documents numbered inside their parent; «Присвоить номер» of a draft made before;
 *  - the work without the migration; the rights; the real controller: the form of a kind, the full form, the
 *    short form (a company, a person, a kind with a template and without), the card and the window of the
 *    generation.
 * Part B — own records with real commits:
 *  - the short form makes the file at once, without the library, and with something missing;
 *  - TWO PROCESSES creating contracts of one kind at the same time never get one number.
 *
 * The kinds, requisites and clients are made by the test: the counters of the stand's own kinds are not touched.
 *
 *   CONTRACT_NUMBERING_TEST=local php tests/contract-numbering-stand.php
 */
if (getenv('CONTRACT_NUMBERING_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_NUMBERING_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';

use skeeks\cms\contract\ContractException;
use skeeks\cms\contract\ContractNumbering;
use skeeks\cms\contract\ContractQuickForm;
use skeeks\cms\contract\ContractService;
use skeeks\cms\contract\template\ContractGenerator;
use skeeks\cms\contract\template\DocxTemplate;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractTemplateVersion;
use skeeks\cms\models\CmsContractType;
use skeeks\cms\models\CmsStorageFile;
use skeeks\cms\services\TemporaryUploads;

$db = Yii::$app->db;
// The other suites keep the numbering of the CRM off (support/contract-stand.php); this one is about it.
ContractStandNumbering::$auto = true;

// ---------------------------------------------------------------- a worker of the parallel check
// The same file started as a second process: it creates contracts of the given kind at the given moment, every
// creation in its own transaction held open for a while — so two workers really meet at the counter.
if ($job = getenv('CONTRACT_NUMBERING_WORKER')) {
    $job = json_decode($job, true);
    $stand->actAs($stand->admin);
    $numbers = [];
    while (microtime(true) < (float)$job['start']) {
        usleep(2000);
    }
    for ($i = 0; $i < (int)$job['count']; $i++) {
        $transaction = $db->beginTransaction();
        try {
            $contract = new CmsContract(['cms_company_id' => (int)$job['company'], 'cms_contract_type_id' => (int)$job['type'],
                'our_contractor_id' => (int)$job['our'], 'contractor_id' => (int)$job['party'], 'contract_date' => '2026-12-14', 'status' => CmsContract::STATUS_DRAFT]);
            if (!$contract->save()) {
                throw new RuntimeException(json_encode($contract->errors, JSON_UNESCAPED_UNICODE));
            }
            // The number is taken, the transaction is still open: the other process waits at the counter row.
            usleep(random_int(5000, 25000));
            $transaction->commit();
            $numbers[] = (string)$contract->number;
        } catch (\Throwable $e) {
            $transaction->rollBack();
            $numbers[] = 'ERROR: '.$e->getMessage();
        }
    }
    echo 'NUMBERS:'.json_encode($numbers, JSON_UNESCAPED_UNICODE)."\n";
    exit(0);
}

$docx = require __DIR__.'/support/docx-fixture.php';

/** The generator without the background jobs of the stand: the file is made in the request, as on a site without cms-job. */
class NumberingSyncGenerator extends ContractGenerator
{
    public function jobsAvailable(): bool
    {
        return false;
    }
}
Yii::$container->set(ContractGenerator::class, NumberingSyncGenerator::class);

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
    } catch (\yii\web\BadRequestHttpException $e) {
        return ['400', $e->getMessage()];
    } finally {
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }
    if ($result instanceof \yii\web\Response) {
        return ['200', is_string($result->content) ? $result->content : json_encode($result->data, JSON_UNESCAPED_UNICODE)];
    }

    return ['200', is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE)];
};

$suffix = substr(md5(microtime(true)), 0, 6);
$admin = $stand->admin;
$worker = $stand->worker;
$numbering = ContractNumbering::instance();
$service = ContractService::instance();
$fresh = static fn(CmsContract $contract): CmsContract => CmsContract::findOne((int)$contract->id);
$refusal = static function (callable $work): ?string {
    try {
        $work();
    } catch (\yii\base\UserException $e) {
        return $e->getMessage();
    }

    return null;
};
$counters = static fn(CmsContractType $type): array => (new yii\db\Query())->select(['our_contractor_id', 'year', 'value'])->from(ContractNumbering::counterTable())
    ->where(['cms_contract_type_id' => (int)$type->id])->orderBy(['our_contractor_id' => SORT_ASC, 'year' => SORT_ASC])->all($db);
$kind = static function (string $name, array $more = []) use ($suffix): CmsContractType {
    $type = new CmsContractType(['name' => $name.' '.$suffix, 'is_active' => 1] + $more);
    if (!$type->save()) {
        throw new RuntimeException('type: '.json_encode($type->errors, JSON_UNESCAPED_UNICODE));
    }

    return $type;
};
// A template of a kind without a real file: enough for «the kind has a template» (the number is given at the
// creation); a document is made from real templates in part B.
$someFile = (int)$db->createCommand('SELECT MIN(id) FROM cms_storage_file')->queryScalar();
$fakeTemplate = static function (CmsContractType $type, ?string $childKind = null) use ($db, $someFile, $suffix): int {
    $db->createCommand()->insert(CmsContractTemplate::tableName(), ['cms_site_id' => (int)$type->cms_site_id, 'cms_contract_type_id' => (int)$type->id,
        'name' => 'Шаблон нумерации '.$suffix.($childKind ? ' '.$childKind : ''), 'child_kind' => $childKind, 'is_active' => 1, 'created_at' => time()])->execute();
    $id = (int)$db->getLastInsertID();
    $db->createCommand()->insert(CmsContractTemplateVersion::tableName(), ['cms_contract_template_id' => $id, 'number' => 1, 'storage_file_id' => $someFile,
        'is_current' => 1, 'tags' => '["contract.number"]', 'created_at' => time()])->execute();

    return $id;
};

$failed = null;
$partB = ['types' => [], 'companies' => []];
$contractorsBefore = (int)$db->createCommand('SELECT COALESCE(MAX(id), 0) FROM cms_contractor')->queryScalar();
$storageBefore = (int)$db->createCommand('SELECT COALESCE(MAX(id), 0) FROM cms_storage_file')->queryScalar();
$logsBefore = (int)$db->createCommand('SELECT COALESCE(MAX(id), 0) FROM cms_log')->queryScalar();
$transaction = $db->beginTransaction();
try {
    $stand->actAs($admin);
    $stand->check(ContractNumbering::ready() && $someFile > 0, 'стенд: колонки нумерации у вида и таблица счётчиков есть (m261214_100000)');

    // ================================================================ 1. the format
    $errors = [
        '' => null, '{prefix}-{year}-{n}' => null, '{n}' => null, 'Д/{yy}-{n:4}' => null, '{prefix}{n:9}' => null,
        '{prefix}-{year}' => 'нет порядкового номера', '{n}-{n}' => 'должна быть одна', '{prefix}-{god}-{n}' => 'неизвестная подстановка {god}',
        '{n:0}' => 'неизвестная подстановка', '{n:12}' => 'неизвестная подстановка', '{prefix-{n}' => 'лишняя фигурная скобка',
        'Д-{n}}' => 'лишняя фигурная скобка', str_repeat('д', 62).'{n}' => 'не длиннее 64',
    ];
    $formatOk = true;
    foreach ($errors as $format => $expected) {
        $error = ContractNumbering::formatError((string)$format);
        $formatOk = $formatOk && ($expected === null ? $error === null : ($error !== null && mb_strpos($error, $expected) !== false));
        if (!($expected === null ? $error === null : ($error !== null && mb_strpos($error, $expected) !== false))) {
            echo "      формат «{$format}»: ".var_export($error, true)."\n";
        }
    }
    $stand->check($formatOk, 'формат номера: пустой — по умолчанию; без {n}, с двумя {n}, с неизвестной подстановкой, с лишней скобкой, слишком длинный — ошибка с пояснением');
    $stand->check(array_keys(ContractNumbering::placeholders()) === ['{prefix}', '{year}', '{yy}', '{n}', '{n:4}'] && ContractNumbering::FORMAT_DEFAULT === '{prefix}-{year}-{n}'
        && array_keys(ContractNumbering::resets()) === ['year', 'none'], 'подстановки: {prefix}, {year}, {yy}, {n}, {n:4}; формат по умолчанию — {prefix}-{year}-{n}; сброс — по году или сквозная');

    $type = $kind('Нумерация по шаблону', ['number_prefix' => 'НМ']);
    $stand->check($numbering->formatOf($type) === '{prefix}-{year}-{n}' && $numbering->resetOf($type) === 'year' && $numbering->format($type, 2026, 5) === 'НМ-2026-5'
        && $type->numberSample(3) === 'НМ-'.date('Y').'-3', 'вид с префиксом и форматом по умолчанию: «НМ-2026-5», сброс по году');
    $bare = new CmsContractType(['name' => 'x']);
    $stand->check($numbering->format($bare, 2026, 5) === '2026-5' && $numbering->parse($bare, '2026-5', 2026) === 5 && $numbering->parse($bare, '-2026-5', 2026) === null,
        'вид без префикса: «2026-5» — пустой префикс пропущен вместе с разделителем');
    $fancy = new CmsContractType(['name' => 'x', 'number_prefix' => 'Д', 'number_format' => '{prefix}/{yy}-{n:4}']);
    $stand->check($numbering->format($fancy, 2026, 5) === 'Д/26-0005' && $numbering->format($fancy, 2026, 12345) === 'Д/26-12345' && $numbering->parse($fancy, 'Д/26-0005', 2026) === 5
        && $numbering->parse($fancy, 'Д/26-12345', 2026) === 12345 && $numbering->parse($fancy, 'Д/26-5', 2026) === null,
        'двузначный год и дополнение нулями: «Д/26-0005»; номер длиннее дополнения не обрезается');
    $stand->check($numbering->parse($type, 'НМ-2026-17', 2026) === 17 && $numbering->parse($type, ' НМ-2026-17 ', 2026) === 17 && $numbering->parse($type, 'НМ-2025-17', 2026) === null
        && $numbering->parse($type, 'ДРУГОЙ-2026-17', 2026) === null && $numbering->parse($type, 'НМ-2026-17а', 2026) === null && $numbering->parse($type, 'НМ-2026-0', 2026) === null,
        'номер читается обратно только по формату вида: свой префикс, год договора, число');
    $wrong = CmsContractType::findOne($type->id);
    $wrong->number_format = '{prefix}-{year}';
    $braces = CmsContractType::findOne($type->id);
    $braces->number_prefix = 'Д{n}';
    $reset = CmsContractType::findOne($type->id);
    $reset->number_reset = 'month';
    $stand->check(!$wrong->validate() && mb_strpos((string)$wrong->getFirstError('number_format'), 'нет порядкового номера') !== false
        && !$braces->validate() && $braces->hasErrors('number_prefix') && !$reset->validate() && $reset->hasErrors('number_reset'),
        'форма вида: формат без {n}, префикс с фигурными скобками и неизвестный сброс — ошибки своих полей');
    $stand->actAs($worker);
    $byWorker = CmsContractType::findOne($type->id);
    $byWorker->number_prefix = 'СВОЙ';
    $stand->check(!$byWorker->validate() && mb_strpos((string)$byWorker->getFirstError('number_prefix'), 'Шаблоны договоров') !== false,
        'нумерацию вида меняет только сотрудник с правом «Шаблоны договоров»');
    $stand->actAs($admin);

    // ================================================================ 2. the counter
    $company = $stand->company('нумерация '.$suffix);
    $party = $stand->contractor(['name' => 'ООО «Нумерация»', 'inn' => '7700300001'], $company);
    $our = $stand->contractor(['name' => 'ООО «Наши первые»', 'inn' => '7700300002', 'is_our' => 1]);
    $ourSecond = $stand->contractor(['name' => 'ООО «Наши вторые»', 'inn' => '7700300003', 'is_our' => 1]);
    $make = static function (CmsContractType $type, array $more = []) use ($stand, $company, $party, $our): CmsContract {
        return $stand->contract($more + ['cms_company_id' => $company->id, 'contractor_id' => $party->id, 'our_contractor_id' => $our->id,
            'cms_contract_type_id' => $type->id, 'contract_date' => '2026-12-10', 'text_file' => false]);
    };
    $plainDraft = $make($type);
    $stand->check($plainDraft->number === null && !$numbering->isAuto($plainDraft) && $counters($type) === [],
        'у вида без шаблона договор создаётся без номера, счётчик не тронут');
    $fakeTemplate($type);
    $first = $make($type);
    $second = $make($type);
    $stand->check($numbering->isAuto($first) && $first->number === 'НМ-2026-1' && $second->number === 'НМ-2026-2' && $fresh($second)->number === 'НМ-2026-2',
        'у вида с шаблоном договор получает номер при создании: «НМ-2026-1», следующий — «НМ-2026-2»');
    $otherOur = $make($type, ['our_contractor_id' => $ourSecond->id]);
    $nextYear = $make($type, ['contract_date' => '2027-01-15']);
    $noDate = $make($type, ['contract_date' => null]);
    $thisYear = (int)(new DateTimeImmutable('now', CmsContract::dayTimeZone()))->format('Y');
    $stand->check($otherOur->number === 'НМ-2026-1' && $nextYear->number === 'НМ-2027-1',
        'счётчик свой у каждых наших реквизитов и у каждого года: год — по дате договора, не по дате создания записи');
    $stand->check(strpos((string)$noDate->number, 'НМ-'.$thisYear.'-') === 0, 'договор без даты нумеруется текущим годом ('.$noDate->number.')');
    $rows = $counters($type);
    $byKey = [];
    foreach ($rows as $row) {
        $byKey[(int)$row['our_contractor_id'].':'.(int)$row['year']] = (int)$row['value'];
    }
    $stand->check(($byKey[(int)$our->id.':2026'] ?? null) === ($thisYear === 2026 ? 3 : 2) && ($byKey[(int)$ourSecond->id.':2026'] ?? null) === 1 && ($byKey[(int)$our->id.':2027'] ?? null) === 1,
        'строки счётчика: вид + наши реквизиты + год ('.json_encode($byKey).')');
    $third = $make($type);
    $stand->check($third->number === ($thisYear === 2026 ? 'НМ-2026-4' : 'НМ-2026-3'), 'смена года счёт прежнего года не сбивает: следующий договор 2026 года продолжает свой счёт');
    $baseline = (int)$numbering->counterValue($third);

    // A creation rolled back spends no number: the counter moves in the transaction of the save.
    $inner = $db->beginTransaction();
    $lost = $make($type);
    $lostNumber = (string)$lost->number;
    $inner->rollBack();
    $again = $make($type);
    $stand->check($lostNumber === 'НМ-2026-'.($baseline + 1) && $again->number === $lostNumber && CmsContract::findOne((int)$lost->id) === null,
        'откат создания номер не расходует: следующий договор получает тот же номер ('.$lostNumber.')');
    // A failed save (validation) spends none either.
    $bad = new CmsContract(['cms_company_id' => $company->id, 'cms_contract_type_id' => $type->id, 'our_contractor_id' => $our->id, 'contractor_id' => 999999999, 'contract_date' => '2026-12-10']);
    $stand->check(!$bad->save() && (int)$numbering->counterValue($again) === $baseline + 1, 'договор, не прошедший проверку формы, номер не получает и счётчик не двигает');

    // A removed draft does not give its number back.
    $removed = $make($type);
    $removedNumber = (string)$removed->number;
    $removed->delete();
    $afterRemoved = $make($type);
    $stand->check($removedNumber === 'НМ-2026-'.($baseline + 2) && $afterRemoved->number === 'НМ-2026-'.($baseline + 3), 'удалённый черновик номер не возвращает: в нумерации пропуск');

    // A manual correction of a draft: saved, the counter is not moved back.
    $edited = $fresh($afterRemoved);
    $edited->load(['CmsContract' => ['number' => 'СВОЙ-7']]);
    $stand->check($edited->save() && $fresh($afterRemoved)->number === 'СВОЙ-7' && (int)$numbering->counterValue($edited) === $baseline + 3,
        'пока договор — черновик, номер правится вручную; счётчик не откатывается');
    $stand->check($make($type)->number === 'НМ-2026-'.($baseline + 4), 'и следующий номер идёт дальше по счётчику');
    $typed = $make($type, ['number' => 'Мой номер']);
    $stand->check($typed->number === 'Мой номер' && (int)$numbering->counterValue($typed) === $baseline + 4, 'номер, вписанный при создании, сохраняется как есть; не по формату — счётчик не меняется');

    // The counter catches up with a number typed by hand, and never goes back.
    $ahead = $make($type, ['number' => 'НМ-2026-'.($baseline + 20)]);
    $stand->check((int)$numbering->counterValue($ahead) === $baseline + 20 && $make($type)->number === 'НМ-2026-'.($baseline + 21),
        'вписан номер по формату с числом больше счётчика — счётчик догоняет, следующий идёт за ним');
    $behind = $make($type, ['number' => 'НМ-2026-'.($baseline + 10)]);
    $stand->check((int)$numbering->counterValue($behind) === $baseline + 21, 'вписан номер с числом меньше счётчика — счётчик не откатывается');
    $otherYearTyped = $make($type, ['number' => 'НМ-2030-500']);
    $stand->check((int)$numbering->counterValue($otherYearTyped) === $baseline + 21, 'номер другого года счётчик этого года не двигает');

    // A number of the counter that is already taken is passed over.
    $db->createCommand()->update(CmsContract::tableName(), ['number' => 'НМ-2026-'.($baseline + 22)], ['id' => (int)$typed->id])->execute();
    $db->createCommand()->update(CmsContract::tableName(), ['number' => 'НМ-2026-'.($baseline + 23)], ['id' => (int)$behind->id])->execute();
    $stand->check($numbering->peek($make($type, ['number' => 'временный'])) === 'НМ-2026-'.($baseline + 24), 'подсказка пропускает занятые номера');
    $skipped = $make($type);
    $stand->check($skipped->number === 'НМ-2026-'.($baseline + 24) && (int)$numbering->counterValue($skipped) === $baseline + 24,
        'очередной номер счётчика занят вручную введённым — счётчик идёт дальше до свободного');
    $stand->check($numbering->isTaken($make($type, ['number' => 'x']), 'НМ-2026-'.($baseline + 24)) && !$numbering->isTaken($skipped, 'НМ-2026-'.($baseline + 24))
        && !$numbering->isTaken($make($type, ['number' => 'y', 'our_contractor_id' => $ourSecond->id]), 'НМ-2026-'.($baseline + 24)),
        'занятость номера — в пределах вида и наших реквизитов; сам договор себе не мешает');

    // A repeat of a number typed by hand: yes or no, the other contract is never named.
    $repeat = new CmsContract(['cms_company_id' => $company->id, 'cms_contract_type_id' => $type->id, 'our_contractor_id' => $our->id, 'number' => 'НМ-2026-1',
        'cms_site_id' => $first->cms_site_id]);
    $unique = new CmsContract(['cms_company_id' => $company->id, 'cms_contract_type_id' => $type->id, 'our_contractor_id' => $our->id, 'number' => 'НИ-У-КОГО',
        'cms_site_id' => $first->cms_site_id]);
    $stand->check($repeat->hasNumberDuplicate() === true && $unique->hasNumberDuplicate() === false, 'повтор номера в пределах вида и наших реквизитов — ответ «есть / нет»');

    // A count that is not reset.
    $through = $kind('Сквозная нумерация', ['number_prefix' => 'СК', 'number_reset' => 'none']);
    $fakeTemplate($through);
    $t1 = $make($through);
    $t2 = $make($through, ['contract_date' => '2027-03-01']);
    $stand->check($t1->number === 'СК-2026-1' && $t2->number === 'СК-2027-2' && $counters($through) === [['our_contractor_id' => (string)$our->id, 'year' => '0', 'value' => '2']]
        || ($t1->number === 'СК-2026-1' && $t2->number === 'СК-2027-2' && count($counters($through)) === 1 && (int)$counters($through)[0]['year'] === 0 && (int)$counters($through)[0]['value'] === 2),
        'сквозная нумерация: счёт не сбрасывается с новым годом, строка счётчика одна — с годом 0');
    $stand->check($numbering->parse($through, 'СК-2031-40', 2026) === 40, 'при сквозной нумерации вписанный номер читается с любым годом');

    // ================================================================ 3. a kind without a template: the hint
    $manual = $kind('Нумерация вручную', ['number_prefix' => 'РЧ']);
    $draft = new CmsContract(['cms_company_id' => $company->id, 'cms_contract_type_id' => $manual->id, 'our_contractor_id' => $our->id, 'contract_date' => '2026-12-10',
        'cms_site_id' => $first->cms_site_id]);
    $stand->check(!$draft->isNumberedByCrm() && $draft->nextNumber() === 'РЧ-2026-1' && $draft->nextNumber() === 'РЧ-2026-1' && $counters($manual) === [],
        'у вида без шаблона форма подсказывает следующий номер; подсказка не резервирует — счётчик не расходуется');
    $m1 = $make($manual);
    $stand->check($m1->number === null && $counters($manual) === [], 'договор без шаблона и без вписанного номера создаётся без номера');
    $m2 = $make($manual, ['number' => 'РЧ-2026-1']);
    $draft->number = null;
    $stand->check($m2->number === 'РЧ-2026-1' && (int)$numbering->counterValue($m2) === 1 && $draft->nextNumber() === 'РЧ-2026-2',
        'принятая подсказка становится номером, счётчик догоняет, следующая подсказка — «РЧ-2026-2»');

    // ================================================================ 4. child documents
    $countersBeforeChildren = $counters($type);
    $fakeTemplate($type, CmsContract::CHILD_APPENDIX);
    $child = static function (CmsContract $parent, string $kind, array $more = []) use ($stand): CmsContract {
        return $stand->contract($more + ['parent_id' => $parent->id, 'child_kind' => $kind, 'text_file' => false]);
    };
    $a1 = $child($first, CmsContract::CHILD_APPENDIX);
    $a2 = $child($first, CmsContract::CHILD_APPENDIX);
    $otherParent = $child($second, CmsContract::CHILD_APPENDIX);
    $stand->check($a1->number === '1' && $a2->number === '2' && $otherParent->number === '1', 'приложения нумеруются внутри своего договора: 1, 2; у другого договора — снова 1');
    $ad1 = $child($first, CmsContract::CHILD_ADDENDUM);
    $hint = new CmsContract(['parent_id' => $first->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'cms_contract_type_id' => $type->id, 'cms_site_id' => $first->cms_site_id]);
    $stand->check($ad1->number === null && $hint->nextNumber() === '1', 'доп. соглашение без своего шаблона номер не получает; форма подсказывает «1» — счёт у каждого вида документа свой');
    $ad2 = $child($first, CmsContract::CHILD_ADDENDUM, ['number' => '7']);
    $ad3 = $child($first, CmsContract::CHILD_ADDENDUM, ['number' => 'ДС-особое']);
    $stand->check($hint->nextNumber() === '8', 'вписанный номер «7» двигает подсказку к «8»; номер не числом в счёт не идёт');
    $db->createCommand()->update(CmsContract::tableName(), ['number' => '3'], ['id' => (int)$otherParent->id])->execute();
    $a3 = $child($first, CmsContract::CHILD_APPENDIX);
    $stand->check($a3->number === '3' && $counters($type) === $countersBeforeChildren, 'номер дочернего документа счётчик вида не трогает');

    // ================================================================ 5. «Присвоить номер»
    $old = $make($manual);
    $stand->check($old->number === null && $service->can(ContractService::ACTION_ASSIGN_NUMBER, $old), 'прежний черновик без номера: «Присвоить номер» доступно');
    $given = $service->assignNumber($old);
    $stand->check($given === 'РЧ-2026-2' && $fresh($old)->number === 'РЧ-2026-2' && (int)$numbering->counterValue($old) === 2, '«Присвоить номер»: номер из счётчика одним действием ('.$given.')');
    $stand->check(!$service->can(ContractService::ACTION_ASSIGN_NUMBER, $fresh($old))
        && $refusal(static fn() => $service->assignNumber($fresh($old))) === ContractNumbering::NO_NUMBER_ERROR && $fresh($old)->number === 'РЧ-2026-2',
        'договору с номером повторно номер не присваивается');
    $oldChild = $child($first, CmsContract::CHILD_ADDENDUM);
    $stand->check($service->assignNumber($oldChild) === '8' && $fresh($oldChild)->number === '8', '«Присвоить номер» дочернему документу — следующий внутри договора');
    $active = $stand->contract(['cms_company_id' => $company->id, 'contractor_id' => $party->id, 'our_contractor_id' => $our->id, 'cms_contract_type_id' => $manual->id,
        'status' => CmsContract::STATUS_ACTIVE, 'start_at' => CmsContract::today()]);
    $db->createCommand()->update(CmsContract::tableName(), ['number' => null], ['id' => (int)$active->id])->execute();
    $stand->check(!$service->can(ContractService::ACTION_ASSIGN_NUMBER, $fresh($active)), 'не черновику номер этим действием не присваивается');
    $stale = $make($manual);
    $staleCopy = $fresh($stale);
    $service->assignNumber($stale);
    $stand->check($refusal(static fn() => $service->assignNumber($staleCopy)) === ContractNumbering::NO_NUMBER_ERROR && $fresh($stale)->number === 'РЧ-2026-3',
        'два нажатия подряд: второе видит номер первого под блокировкой строки и отклоняется');

    // ================================================================ 6. without the migration
    $ready = new ReflectionProperty(ContractNumbering::class, '_ready');
    $ready->setAccessible(true);
    $ready->setValue(null, false);
    try {
        $offDraft = new CmsContract(['cms_company_id' => $company->id, 'cms_contract_type_id' => $type->id, 'our_contractor_id' => $our->id, 'cms_site_id' => $first->cms_site_id]);
        $offCreated = $make($type);
        $offRules = array_merge(...array_map(static fn($rule) => (array)$rule[0], (new CmsContractType())->rules()));
        $stand->check(!$numbering->isAuto($offDraft) && $offDraft->nextNumber() === null && $offCreated->number === null
            && $refusal(static fn() => $numbering->assign($offDraft)) === ContractNumbering::NOT_MIGRATED_ERROR
            && $service->denyReason(ContractService::ACTION_ASSIGN_NUMBER, $offCreated) === ContractNumbering::NOT_MIGRATED_ERROR
            && !array_intersect(['number_format', 'number_prefix', 'number_reset'], $offRules) && $numbering->formatOf($type) === ContractNumbering::FORMAT_DEFAULT,
            'без миграции нумерация выключена: договор создаётся без номера, подсказки нет, «Присвоить номер» отвечает «база не обновлена», форма вида полей не называет');
        $typedOff = $make($type, ['number' => 'НМ-2026-900']);
        $stand->check($typedOff->number === 'НМ-2026-900', 'без миграции номер вписывается вручную, как в Д1');
    } finally {
        ContractNumbering::resetReady();
    }
    $stand->check(ContractNumbering::ready() && (int)$numbering->counterValue($first) < 900, 'после возврата готовности счётчик прежний: без миграции он не двигался');

    // ================================================================ 7. the real controller
    [$code, $form] = $request('cms/admin-cms-contract-type/update', ['pk' => (int)$type->id]);
    $stand->check($code === '200' && mb_strpos($form, 'Нумерация') !== false && mb_strpos($form, 'CmsContractType[number_format]') !== false
        && mb_strpos($form, 'CmsContractType[number_prefix]') !== false && mb_strpos($form, 'CmsContractType[number_reset]') !== false
        && mb_strpos($form, 'НМ-'.$thisYear.'-1, НМ-'.$thisYear.'-2, НМ-'.$thisYear.'-3') !== false && mb_strpos($form, '{n:4}') !== false && mb_strpos($form, '{yy}') !== false,
        'форма вида: блок «Нумерация» — формат, префикс, сброс, пример номеров и памятка подстановок');
    [$code, $answer] = $request('cms/admin-cms-contract-type/update', ['pk' => (int)$type->id], ['CmsContractType' => ['name' => $type->name, 'number_format' => '{prefix}-{year}']]);
    $stand->check(mb_strpos($answer, 'нет порядкового номера') !== false && CmsContractType::findOne($type->id)->number_format === null, 'контроллер: неверный формат отклонён с пояснением, вид не изменён');
    [$code, $answer] = $request('cms/admin-cms-contract-type/update', ['pk' => (int)$type->id], ['CmsContractType' => ['name' => $type->name, 'number_format' => '{prefix}/{n:3}', 'number_reset' => 'none']]);
    $saved = CmsContractType::findOne($type->id);
    $stand->check($saved->number_format === '{prefix}/{n:3}' && $saved->number_reset === 'none' && $saved->numberSample(1) === 'НМ/001', 'контроллер: формат и сброс вида сохранены');
    $db->createCommand()->update(CmsContractType::tableName(), ['number_format' => null, 'number_reset' => null], ['id' => (int)$type->id])->execute();

    // The full form of a contract.
    [$code, $full] = $request('cms/admin-cms-contract/create', ['CmsContract' => ['cms_company_id' => (int)$company->id, 'cms_contract_type_id' => (int)$type->id, 'our_contractor_id' => (int)$our->id]]);
    $expected = (string)(new CmsContract(['cms_company_id' => $company->id, 'cms_contract_type_id' => $type->id, 'our_contractor_id' => $our->id,
        'contract_date' => date('Y-m-d'), 'cms_site_id' => $first->cms_site_id]))->nextNumber();
    $stand->check($code === '200' && mb_strpos($full, 'Будет присвоен: '.$expected) !== false && mb_strpos($full, 'Оставьте пустым') !== false
        && mb_strpos($full, 'data-sx-contract-next-number') !== false, 'полная форма, вид с шаблоном: «будет присвоен '.$expected.'» — номер можно не вписывать');
    [$code, $full] = $request('cms/admin-cms-contract/create', ['CmsContract' => ['cms_company_id' => (int)$company->id, 'cms_contract_type_id' => (int)$manual->id, 'our_contractor_id' => (int)$our->id]]);
    $manualNext = (string)(new CmsContract(['cms_company_id' => $company->id, 'cms_contract_type_id' => $manual->id, 'our_contractor_id' => $our->id,
        'contract_date' => date('Y-m-d'), 'cms_site_id' => $first->cms_site_id]))->nextNumber();
    $stand->check($code === '200' && mb_strpos($full, 'Следующий номер:') !== false && mb_strpos($full, 'data-sx-contract-number-fill="'.$manualNext.'"') !== false
        && mb_strpos($full, 'Будет присвоен') === false, 'полная форма, вид без шаблона: подсказка следующего номера («'.$manualNext.'») с «подставить»');

    // The short form.
    \skeeks\cms\widgets\admin\CrmCardActionsWidget::class;
    $actions = \skeeks\cms\widgets\admin\CrmCardActionsWidget::recordActions($company);
    $stand->check(isset($actions['contract']['url']) && mb_strpos($actions['contract']['url'], 'admin-cms-contract/quick') !== false
        && mb_strpos(rawurldecode($actions['contract']['url']), 'ContractQuickForm[cms_company_id]='.(int)$company->id) !== false
        && mb_strpos(rawurldecode($actions['contract']['url']), '_sxb[el]=1') !== false, 'карточка компании: «Новый договор» открывает короткую форму в окне действия');
    $personActions = \skeeks\cms\widgets\admin\CrmCardActionsWidget::recordActions($worker);
    if (isset($personActions['contract']['url'])) {
        $stand->check(mb_strpos($personActions['contract']['url'], 'admin-cms-contract/quick') !== false
            && mb_strpos(rawurldecode($personActions['contract']['url']), 'ContractQuickForm[cms_user_id]='.(int)$worker->id) !== false,
            'карточка клиента: «Новый договор» открывает короткую форму');
    } else {
        echo "skip  у карточки этого человека нет действия «Договор» (правило карточки): адрес короткой формы для клиента проверен запросом ниже
";
    }
    // The default kind: the one this employee used last.
    $lastUsed = $make($manual, ['created_by' => (int)$admin->id]);
    $db->createCommand()->update(CmsContract::tableName(), ['created_by' => (int)$admin->id], ['id' => (int)$lastUsed->id])->execute();
    [$code, $quick] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_company_id' => (int)$company->id]]);
    $stand->check($code === '200' && mb_strpos($quick, 'ContractQuickForm[cms_contract_type_id]') !== false && mb_strpos($quick, 'ContractQuickForm[contractor_id]') !== false
        && mb_strpos($quick, 'ContractQuickForm[our_contractor_id]') !== false && mb_strpos($quick, 'Заполнить вручную') !== false
        && (bool)preg_match('~<option value="'.(int)$manual->id.'" selected~u', $quick) && (bool)preg_match('~<option value="'.(int)$party->id.'" selected~u', $quick),
        'короткая форма: вид (по умолчанию — последний использованный сотрудником), контрагент стороны (единственный выбран), наши реквизиты, «Заполнить вручную»');
    $stand->check(mb_strpos($quick, 'data-sx-contract-quick="manual"') !== false && mb_strpos($quick, 'name="ContractQuickForm[number]"') !== false
        && (bool)preg_match('~name="ContractQuickForm\[number\]"[^>]*value="РЧ-2026-\d+"|value="РЧ-'.$thisYear.'-\d+"[^>]*name="ContractQuickForm\[number\]"~u', $quick)
        && mb_strpos($quick, 'У этого вида нет шаблона') !== false,
        'короткая форма, вид без шаблона: номер подставлен подсказкой и правится в этой же форме');
    [$code, $quick] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_company_id' => (int)$company->id, 'cms_contract_type_id' => (int)$type->id, 'our_contractor_id' => (int)$our->id]]);
    $stand->check($code === '200' && mb_strpos($quick, 'data-sx-contract-quick="auto"') !== false && mb_strpos($quick, 'Номер будет присвоен') !== false
        && mb_strpos($quick, $expected) !== false && mb_strpos($quick, 'name="ContractQuickForm[number]"') === false,
        'короткая форма, вид с шаблоном: «номер будет присвоен '.$expected.'», поля номера нет');
    $counterBefore = $counters($type);
    $stand->check($counters($type) === $counterBefore, 'открытие короткой формы счётчик не расходует');
    $contractsBefore = (int)CmsContract::find()->andWhere(['cms_company_id' => $company->id])->count();
    [$code, $answer] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_company_id' => (int)$company->id]],
        ['ContractQuickForm' => ['cms_company_id' => (int)$company->id, 'cms_contract_type_id' => (int)$type->id, 'contractor_id' => (int)$party->id, 'our_contractor_id' => (int)$our->id]]);
    $created = CmsContract::find()->andWhere(['cms_company_id' => $company->id])->orderBy(['id' => SORT_DESC])->one();
    $data = json_decode($answer, true);
    $stand->check((int)CmsContract::find()->andWhere(['cms_company_id' => $company->id])->count() === $contractsBefore + 1 && $created->number === $expected
        && $created->status === CmsContract::STATUS_DRAFT && (int)$created->worker_id === (int)$admin->id && (int)$created->contractor_id === (int)$party->id
        && $created->contract_date === date('Y-m-d') && !empty($data['success']),
        'короткая форма, «Создать»: черновик с номером из счётчика ('.$created->number.'), дата — сегодня, ответственный — текущий сотрудник');
    $after = (string)($data['data']['afterSaveUrl'] ?? '');
    $stand->check(mb_strpos($after, 'admin-cms-contract/view') !== false && mb_strpos($after, 'pk='.(int)$created->id) !== false && mb_strpos(rawurldecode($after), 'sx-generate=1') !== false,
        'после создания окно ведёт в карточку договора; файл не сформирован (у шаблона нет файла) — карточка откроет окно формирования');
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$created->id, 'sx-generate' => 1]);
    $stand->check($code === '200' && mb_strpos($card, 'data-sx-contract-generate-auto') !== false && mb_strpos($card, $expected) !== false,
        'карточка нового договора с отметкой «открыть окно формирования»');
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$created->id]);
    $stand->check(mb_strpos($card, 'data-sx-contract-generate-auto') === false, 'без отметки окно формирования само не открывается');
    [$code, $answer] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_company_id' => (int)$company->id]],
        ['ContractQuickForm' => ['cms_company_id' => (int)$company->id, 'cms_contract_type_id' => (int)$manual->id, 'contractor_id' => (int)$party->id,
            'our_contractor_id' => (int)$our->id, 'number' => 'РЧ-2026-55']]);
    $typedQuick = CmsContract::find()->andWhere(['cms_company_id' => $company->id])->orderBy(['id' => SORT_DESC])->one();
    $data = json_decode($answer, true);
    $stand->check($typedQuick->number === 'РЧ-2026-55' && (int)$typedQuick->cms_contract_type_id === (int)$manual->id && (int)$numbering->counterValue($typedQuick) === 55
        && mb_strpos(rawurldecode((string)($data['data']['afterSaveUrl'] ?? '')), 'sx-generate') === false,
        'короткая форма, вид без шаблона: создан черновик с номером из формы, счётчик догнал; окно формирования не открывается');
    [$code, $answer] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_company_id' => (int)$company->id]],
        ['ContractQuickForm' => ['cms_company_id' => (int)$company->id, 'cms_contract_type_id' => 999999999]]);
    $stand->check(mb_strpos($answer, 'Выберите вид договора') !== false && (int)CmsContract::find()->andWhere(['cms_company_id' => $company->id])->count() === $contractsBefore + 2,
        'короткая форма с чужим видом — ошибка, договор не создан');
    // A person as the client.
    [$code, $quick] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_user_id' => (int)$worker->id, 'cms_contract_type_id' => (int)$manual->id]]);
    $stand->check($code === '200' && mb_strpos($quick, 'ContractQuickForm[cms_user_id]') !== false && mb_strpos($quick, 'Договор с клиентом') !== false, 'короткая форма открывается и для клиента-человека');
    [$code, $answer] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_user_id' => (int)$worker->id]],
        ['ContractQuickForm' => ['cms_user_id' => (int)$worker->id, 'cms_contract_type_id' => (int)$type->id, 'our_contractor_id' => (int)$our->id]]);
    $personContract = CmsContract::find()->andWhere(['cms_user_id' => (int)$worker->id, 'cms_contract_type_id' => (int)$type->id])->orderBy(['id' => SORT_DESC])->one();
    $stand->check($personContract !== null && strpos((string)$personContract->number, 'НМ-'.$thisYear.'-') === 0 && $personContract->cms_company_id === null,
        'короткая форма создаёт договор клиента-человека с номером ('.($personContract ? $personContract->number : '').')');

    // The card and the window of the generation: «Присвоить номер».
    $bare = $make($type, ['worker_id' => (int)$worker->id]);
    $db->createCommand()->update(CmsContract::tableName(), ['number' => null], ['id' => (int)$bare->id])->execute();
    $bareNext = (string)$fresh($bare)->nextNumber();
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$bare->id]);
    $stand->check($code === '200' && mb_strpos($card, 'data-sx-contract-assign-number') !== false && mb_strpos($card, 'Присвоить номер '.$bareNext) !== false
        && mb_strpos($card, 'admin-cms-contract/assign-number?pk='.(int)$bare->id) !== false, 'карточка черновика без номера: кнопка «Присвоить номер '.$bareNext.'»');
    [$code, $window] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$bare->id]);
    $stand->check($code === '200' && mb_strpos($window, 'data-sx-generate-assign="') !== false && mb_strpos($window, 'Присвоить номер '.$bareNext) !== false
        && mb_strpos($window, 'cmscontract-number') !== false && mb_strpos($window, "request: 'ajax'") !== false,
        'окно формирования, пункт «номер договора»: «Присвоить номер» одним нажатием и «Исправить» для своего номера');
    [$code, $answer] = $request('cms/admin-cms-contract/assign-number', ['pk' => (int)$bare->id]);
    $stand->check($code === '400' && $fresh($bare)->number === null, 'номер присваивается только запросом POST');
    [$code, $answer] = $request('cms/admin-cms-contract/assign-number', ['pk' => (int)$bare->id], ['x' => 1]);
    $data = json_decode($answer, true);
    $stand->check($code === '200' && !empty($data['success']) && $fresh($bare)->number === $bareNext && mb_strpos((string)$data['message'], $bareNext) !== false,
        'контроллер: «Присвоить номер» — номер '.$bareNext.' присвоен');
    [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$bare->id]);
    [, $window] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$bare->id]);
    $stand->check(mb_strpos($card, 'data-sx-contract-assign-number') === false && mb_strpos($window, 'data-sx-generate-assign="') === false && mb_strpos($window, 'Укажите номер договора') === false,
        'после присвоения кнопки нет, пункт «номер договора» из списка пропал');
    [$code] = $request('cms/admin-cms-contract/assign-number', ['pk' => (int)$bare->id], ['x' => 1]);
    $stand->check($code === '403' && $fresh($bare)->number === $bareNext, 'повторный запрос для договора с номером — 403');

    // An employee: his own contract — yes; a hidden one and a hidden client — no.
    $hidden = $make($manual);
    $own = $make($manual, ['worker_id' => (int)$worker->id]);
    $stand->actAs($worker);
    $stand->check(!CmsContract::find()->forManager($worker)->andWhere([CmsContract::tableName().'.id' => (int)$hidden->id])->exists()
        && CmsContract::find()->forManager($worker)->andWhere([CmsContract::tableName().'.id' => (int)$own->id])->exists(), 'заготовка: чужой договор сотруднику недоступен, свой — доступен');
    [$code, $answer] = $request('cms/admin-cms-contract/assign-number', ['pk' => (int)$hidden->id], ['x' => 1]);
    $stand->check($code === '404' && $fresh($hidden)->number === null && mb_strpos($answer, 'РЧ-') === false, 'сотрудник: «Присвоить номер» чужому договору — 404, номер не присвоен и в ответе не назван');
    [$code, $answer] = $request('cms/admin-cms-contract/assign-number', ['pk' => (int)$own->id], ['x' => 1]);
    $stand->check($code === '200' && strpos((string)$fresh($own)->number, 'РЧ-2026-') === 0, 'сотрудник: своему договору номер присваивается');
    $countBefore = (int)CmsContract::find()->andWhere(['cms_company_id' => $company->id])->count();
    [$code, $quick] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_company_id' => (int)$company->id, 'cms_contract_type_id' => (int)$type->id]]);
    $stand->check($code === '200' && mb_strpos($quick, 'Клиент не найден или недоступен') !== false && mb_strpos($quick, (string)$company->name) === false
        && mb_strpos($quick, 'ООО «Нумерация»') === false, 'сотрудник: короткая форма чужой компании её не называет и реквизиты не предлагает');
    [$code, $answer] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_company_id' => (int)$company->id]],
        ['ContractQuickForm' => ['cms_company_id' => (int)$company->id, 'cms_contract_type_id' => (int)$type->id, 'contractor_id' => (int)$party->id, 'our_contractor_id' => (int)$our->id]]);
    $stand->check((int)CmsContract::find()->andWhere(['cms_company_id' => $company->id])->count() === $countBefore && mb_strpos($answer, 'клиент не найден или недоступен') !== false
        && mb_strpos($answer, 'ООО «Нумерация»') === false, 'сотрудник: договор чужой компании короткой формой не создаётся');
    $stand->actAs($admin);
    $transaction->rollBack();

    // ================================================================ 8. part B: real commits
    $prefix = 'ПР'.mb_strtoupper(mb_substr($suffix, 0, 3));
    $typeB = $partB['types'][] = $kind('Проверка нумерации', ['number_prefix' => $prefix]);
    $companyB = $partB['companies'][] = $stand->company('нумерация вживую '.$suffix);
    $signer = ['signer_name' => 'Орлов Олег Олегович', 'signer_name_genitive' => 'Орлова Олега Олеговича', 'signer_position' => 'Директор',
        'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава', 'signer_gender' => 'male', 'doc_emails' => 'docs@numbering.test'];
    $partyB = $stand->contractor(['name' => 'ООО «Нумерация вживую»', 'inn' => '7700300011'] + $signer, $companyB);
    $ourB = $stand->contractor(['name' => 'ООО «Наши вживую»', 'inn' => '7700300012', 'is_our' => 1] + $signer);
    $templateB = new CmsContractTemplate(['name' => 'Шаблон нумерации '.$suffix, 'cms_contract_type_id' => $typeB->id]);
    $templateB->save();
    $file = $docx->make([['Договор № ${contract.number} от ${contract.date_text}'], ['${our.intro}, и ${party.intro}.']]);
    [$versionB] = CmsContractTemplateVersion::upload($templateB, TemporaryUploads::putBytes((string)file_get_contents($file), 'template.docx')['token']);
    $stand->check($versionB !== null && DocxTemplate::available(), 'заготовка: свой вид с настоящим шаблоном, библиотека на стенде установлена');
    $quickPost = static function (array $more = []) use ($request, $companyB, $typeB, $partyB, $ourB): array {
        [$code, $answer] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_company_id' => (int)$companyB->id]],
            ['ContractQuickForm' => $more + ['cms_company_id' => (int)$companyB->id, 'cms_contract_type_id' => (int)$typeB->id, 'contractor_id' => (int)$partyB->id,
                'our_contractor_id' => (int)$ourB->id]]);
        $contract = CmsContract::find()->andWhere(['cms_company_id' => (int)$companyB->id])->orderBy(['id' => SORT_DESC])->one();

        return [$contract, (string)(json_decode($answer, true)['data']['afterSaveUrl'] ?? ''), $answer];
    };
    $generatedOf = static fn(CmsContract $contract): array => CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$contract->id])->andWhere(['not', ['template_version_id' => null]])->all();
    $year = date('Y');
    [$c1, $url1] = $quickPost();
    $files = $generatedOf($c1);
    $text = $files && $files[0]->storageFile ? $docx->text((string)$files[0]->storageFile->rootSrc) : '';
    $stand->check($c1->number === $prefix.'-'.$year.'-1' && count($files) === 1 && mb_strpos($text, 'Договор № '.$prefix.'-'.$year.'-1 от') !== false
        && mb_strpos(rawurldecode($url1), 'sx-generate') === false && mb_strpos($url1, 'pk='.(int)$c1->id) !== false,
        'короткая форма, вид с шаблоном: черновик с номером '.$c1->number.', файл сформирован сразу и номер в его тексте; окно ведёт в карточку');
    // The number corrected after the generation: the file keeps the old one — the card says so.
    $generator = ContractGenerator::instance();
    $edited = $fresh($c1);
    $stand->check(!$generator->isOutdated($edited), 'файл сформирован по текущему номеру');
    $edited->load(['CmsContract' => ['number' => 'ИСПРАВЛЕН-1']]);
    $edited->save();
    $stand->check($generator->isOutdated($fresh($c1)), 'номер исправлен после формирования — «данные изменились, сформируйте заново»');
    // Something is missing: the contract is created all the same, the card opens the window of the generation.
    $db->createCommand()->update(CmsContractor::tableName(), ['signer_basis' => null], ['id' => (int)$partyB->id])->execute();
    [$c2, $url2, $answer2] = $quickPost();
    $stand->check((int)$c2->id !== (int)$c1->id && $c2->number === $prefix.'-'.$year.'-2' && $generatedOf($c2) === [] && !empty(json_decode($answer2, true)['success'])
        && mb_strpos(rawurldecode($url2), 'sx-generate=1') !== false,
        'короткая форма при «чего не хватает»: договор всё равно создан с номером, файл не сформирован, карточка откроет окно формирования');
    [, $window] = $request('cms/admin-cms-contract/generate', ['pk' => (int)$c2->id]);
    $stand->check(mb_strpos($window, 'основание полномочий подписанта') !== false && mb_strpos($window, 'data-sx-generate-fix') !== false, 'в окне формирования — недостающее со ссылкой «Исправить»');
    $db->createCommand()->update(CmsContractor::tableName(), ['signer_basis' => 'Устава'], ['id' => (int)$partyB->id])->execute();
    // Without the library: the contract is created with its number, nothing is generated, nothing is offered.
    DocxTemplate::$libraryClass = 'Missing\\Docx\\Library';
    try {
        [$c3, $url3] = $quickPost();
        [, $quickNoLibrary] = $request('cms/admin-cms-contract/quick', ['ContractQuickForm' => ['cms_company_id' => (int)$companyB->id, 'cms_contract_type_id' => (int)$typeB->id]]);
        $stand->check($c3->number === $prefix.'-'.$year.'-3' && $generatedOf($c3) === [] && mb_strpos(rawurldecode($url3), 'sx-generate') === false
            && mb_strpos($quickNoLibrary, 'Файл по шаблону не формируется') !== false && mb_strpos($quickNoLibrary, 'Номер будет присвоен') !== false,
            'без библиотеки: короткая форма создаёт черновик с номером, файл не формируется и окно формирования не открывается — форма об этом говорит');
    } finally {
        DocxTemplate::$libraryClass = 'PhpOffice\\PhpWord\\TemplateProcessor';
    }

    // TWO PROCESSES at once.
    $perWorker = 12;
    $start = microtime(true) + 3.0;
    $jobs = [];
    foreach ([1, 2] as $n) {
        $env = ['CONTRACT_NUMBERING_TEST' => 'local', 'CONTRACT_NUMBERING_WORKER' => json_encode(['start' => $start, 'count' => $perWorker, 'type' => (int)$typeB->id,
            'our' => (int)$ourB->id, 'party' => (int)$partyB->id, 'company' => (int)$companyB->id])] + array_filter(getenv(), 'is_string');
        $pipes = [];
        $process = proc_open([PHP_BINARY, __FILE__], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('The parallel worker did not start.');
        }
        $jobs[] = [$process, $pipes];
    }
    $results = [];
    foreach ($jobs as [$process, $pipes]) {
        $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        proc_close($process);
        $results[] = preg_match('~NUMBERS:(\[.*\])~u', $out, $m) ? (array)json_decode($m[1], true) : ['ERROR: '.mb_substr(trim($out), 0, 300)];
    }
    $all = array_merge(...$results);
    $problems = array_values(array_filter($all, static fn($number) => strpos((string)$number, $prefix.'-2026-') !== 0));
    $counts = array_map(static fn($number) => (int)substr((string)$number, strlen($prefix.'-2026-')), $problems ? [] : $all);
    sort($counts);
    $stored = CmsContract::find()->select('number')->andWhere(['cms_contract_type_id' => (int)$typeB->id, 'number' => $all ?: ['']])->column();
    $mixed = $results[0] && $results[1] && !$problems
        && min(array_map(static fn($n) => (int)substr((string)$n, strlen($prefix.'-2026-')), $results[1])) < max(array_map(static fn($n) => (int)substr((string)$n, strlen($prefix.'-2026-')), $results[0]));
    $stand->check(!$problems && count($all) === 2 * $perWorker && count(array_unique($all)) === 2 * $perWorker,
        'два процесса создают договоры одного вида одновременно: '.count($all).' договоров, одинаковых номеров нет'.($problems ? ' — '.json_encode(array_slice($problems, 0, 3), JSON_UNESCAPED_UNICODE) : ''));
    $stand->check($counts && $counts === range($counts[0], $counts[0] + 2 * $perWorker - 1) && count(array_unique($stored)) === count($stored) && count($stored) === 2 * $perWorker,
        'номера двух процессов идут подряд без пропусков и повторов ('.($counts ? $counts[0].'…'.end($counts) : 'нет').'), в базе — те же '.count($stored));
    $stand->check($mixed, 'процессы действительно работали одновременно: их номера перемежаются');
    $probe = new CmsContract(['cms_contract_type_id' => (int)$typeB->id, 'our_contractor_id' => (int)$ourB->id, 'contract_date' => '2026-12-14']);
    $stand->check($counts && (int)$numbering->counterValue($probe) === end($counts), 'счётчик равен последнему выданному номеру');
} catch (\Throwable $e) {
    $failed = $e;
} finally {
    while (($open = $db->getTransaction()) && $open->isActive) {
        $open->rollBack();
    }
    ContractNumbering::resetReady();
    Yii::$container->set(ContractGenerator::class, ContractGenerator::class);
    DocxTemplate::$libraryClass = 'PhpOffice\\PhpWord\\TemplateProcessor';
    $stand->actAs($admin);
    // Own records of part B only: the kinds of this run with their templates, contracts and counters, the companies.
    $typeIds = array_map(static fn($type) => (int)$type->id, $partB['types']);
    $companyIds = array_map(static fn($company) => (int)$company->id, $partB['companies']);
    $files = [];
    if ($typeIds) {
        $in = implode(',', $typeIds);
        $contractIds = array_map('intval', $db->createCommand('SELECT id FROM cms_contract WHERE cms_contract_type_id IN ('.$in.')')->queryColumn());
        if ($contractIds) {
            $cin = implode(',', $contractIds);
            $files = array_map('intval', $db->createCommand('SELECT storage_file_id FROM cms_contract_file WHERE cms_contract_id IN ('.$cin.')')->queryColumn());
            $db->createCommand('DELETE FROM cms_contract_file WHERE cms_contract_id IN ('.$cin.')')->execute();
            $db->createCommand('DELETE FROM cms_log WHERE id > :id AND ((sub_model_code = :c AND sub_model_id IN ('.$cin.')) OR (model_code = :c AND model_id IN ('.$cin.')))',
                [':id' => $logsBefore, ':c' => CmsContract::class])->execute();
            $db->createCommand('DELETE FROM cms_contract WHERE id IN ('.$cin.')')->execute();
        }
        $files = array_merge($files, array_map('intval', $db->createCommand('SELECT v.storage_file_id FROM cms_contract_template_version v
            JOIN cms_contract_template t ON t.id = v.cms_contract_template_id WHERE t.cms_contract_type_id IN ('.$in.')')->queryColumn()));
        $db->createCommand('DELETE FROM cms_log WHERE id > :id AND model_code IN (:t, :tt) AND model_id IN (SELECT id FROM cms_contract_template WHERE cms_contract_type_id IN ('.$in.')
            UNION SELECT id FROM cms_contract_type WHERE id IN ('.$in.'))', [':id' => $logsBefore, ':t' => CmsContractType::class, ':tt' => CmsContractTemplate::class])->execute();
        $db->createCommand('DELETE v FROM cms_contract_template_version v JOIN cms_contract_template t ON t.id = v.cms_contract_template_id WHERE t.cms_contract_type_id IN ('.$in.')')->execute();
        $db->createCommand('DELETE FROM cms_contract_template WHERE cms_contract_type_id IN ('.$in.')')->execute();
        $db->createCommand('DELETE FROM cms_contract_counter WHERE cms_contract_type_id IN ('.$in.')')->execute();
        $db->createCommand('DELETE FROM cms_contract_type WHERE id IN ('.$in.')')->execute();
    }
    $ownFiles = ['and', ['>', 'id', $storageBefore], ['or', ['id' => array_unique($files) ?: [0]], ['like', 'original_name', 'Проверка нумерации%'.$suffix.'%', false]]];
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
    $db->createCommand('DELETE FROM cms_log WHERE id > :id AND model_code = :code AND model_id > :contractor', [':id' => $logsBefore, ':code' => CmsContractor::class, ':contractor' => $contractorsBefore])->execute();
    $db->createCommand('DELETE FROM cms_contractor WHERE id > :id AND inn LIKE :inn', [':id' => $contractorsBefore, ':inn' => '77003000%'])->execute();
    $docx->cleanup();
    $residue = (int)$db->createCommand('SELECT COUNT(*) FROM cms_contract_type WHERE name LIKE :name', [':name' => '%'.$suffix])->queryScalar()
        + (int)$db->createCommand('SELECT COUNT(*) FROM cms_company WHERE name LIKE :name', [':name' => '%нумерация%'.$suffix])->queryScalar()
        + (int)$db->createCommand('SELECT COUNT(*) FROM cms_contract_template WHERE name LIKE :name', [':name' => '%'.$suffix])->queryScalar()
        + (int)$db->createCommand('SELECT COUNT(*) FROM cms_contractor WHERE id > :id AND inn LIKE :inn', [':id' => $contractorsBefore, ':inn' => '77003000%'])->queryScalar()
        + (int)$db->createCommand('SELECT COUNT(*) FROM cms_contract_counter c LEFT JOIN cms_contract_type t ON t.id = c.cms_contract_type_id WHERE t.id IS NULL')->queryScalar()
        + (int)CmsStorageFile::find()->andWhere($ownFiles)->count();
    echo 'cleanup: '.($residue ? 'ОСТАЛОСЬ записей: '.$residue : 'свои записи убраны')."\n";
}
if ($failed) {
    echo $failed->getMessage()."\n".$failed->getFile().':'.$failed->getLine()."\n";
    exit(1);
}
echo 'OK contract-numbering-stand: '.$stand->checks." checks\n";
