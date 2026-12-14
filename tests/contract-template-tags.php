<?php
/**
 * Договоры в CRM, шаг Д2-2: the marks of a contract template and a document made from a template.
 *
 *  - the composite phrases (the preamble, the block of requisites) for an organisation and a sole proprietor;
 *  - the values of a contract: from the live contractor before the first sending, from the snapshot after it;
 *    an empty value is an empty string; the main contract of a child only for who sees it;
 *  - the check of an uploaded file: found, unknown, torn, unclosed and wrongly written marks, a file that is not
 *    a DOCX, marks in footnotes;
 *  - the document: values in the body, the header and the footer, line breaks, characters of XML, a value that
 *    itself looks like a mark, rows of a table repeated and removed, an unknown mark left in the text;
 *  - the work without the library: a clear refusal, the check of a file still works.
 *
 * The documents are made by code (tests/support/docx-fixture.php): nobody's real requisites.
 *
 *   CONTRACT_TEMPLATE_TAGS_TEST=local php tests/contract-template-tags.php
 *
 * The stand database; every write inside a transaction that is rolled back.
 */
if (getenv('CONTRACT_TEMPLATE_TAGS_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_TEMPLATE_TAGS_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';
$docx = require __DIR__.'/support/docx-fixture.php';

use skeeks\cms\contract\ContractService;
use skeeks\cms\contract\template\ContractDataProviderInterface;
use skeeks\cms\contract\template\ContractDataProviders;
use skeeks\cms\contract\template\ContractTags;
use skeeks\cms\contract\template\DocxTemplate;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractSend;

/** A conditional provider of a kind: two own marks and a table. */
class TagsTestProvider implements ContractDataProviderInterface
{
    public static $rows = [];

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
        return ['demo.tariff' => 'Базовый'];
    }

    public function rows(CmsContract $contract, $user = null): array
    {
        return ['item' => self::$rows];
    }

    public function missing(CmsContract $contract, $user = null): array
    {
        return [];
    }
}

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
$failed = null;
try {
    $stand->actAs($stand->admin);

    // ------------------------------------------------------------ 1. the composite phrases
    $org = [
        'type' => CmsContractor::TYPE_LEGAL, 'name' => 'ООО «Ромашка»', 'full_name' => 'Общество с ограниченной ответственностью «Ромашка»',
        'inn' => '7700000001', 'kpp' => '770001001', 'ogrn' => '1027700000001', 'address' => 'г. Москва, ул. Полевая, д. 1',
        'signer_name' => 'Иванов Иван Иванович', 'signer_name_genitive' => 'Иванова Ивана Ивановича',
        'signer_position' => 'Генеральный директор', 'signer_position_genitive' => 'генерального директора', 'signer_basis' => 'Устава',
        'doc_emails' => "docs@romashka.test\nbuh@romashka.test",
    ];
    $v = ContractTags::sideValues('party', $org);
    $stand->check($v['party.intro'] === 'Общество с ограниченной ответственностью «Ромашка», ОГРН 1027700000001, ИНН 7700000001, '
        .'в лице генерального директора Иванова Ивана Ивановича, действующего на основании Устава',
        'организация: фраза преамбулы — полное название, ОГРН, ИНН, «в лице … действующего на основании …»');
    $stand->check($v['party.requisites'] === "Общество с ограниченной ответственностью «Ромашка»\nИНН 7700000001, КПП 770001001\nОГРН 1027700000001\n"
        ."Адрес: г. Москва, ул. Полевая, д. 1\nE-mail: docs@romashka.test, buh@romashka.test",
        'организация: блок реквизитов — строки без пустых, почты через запятую');
    $stand->check($v['party.signer'] === 'Иванов Иван Иванович' && $v['party.signer_short'] === 'Иванов И. И.' && $v['party.signer_genitive'] === 'Иванова Ивана Ивановича'
        && $v['party.position'] === 'Генеральный директор' && $v['party.position_genitive'] === 'генерального директора' && $v['party.basis'] === 'Устава'
        && $v['party.emails'] === 'docs@romashka.test, buh@romashka.test' && $v['party.kpp'] === '770001001',
        'организация: подписант и должность в двух падежах, основание, почты — отдельными метками');

    // Д2-2а: «действующего» / «действующей» by the gender of the signer; nothing is guessed from the name.
    $woman = ['signer_name' => 'Орлова Анна Викторовна', 'signer_name_genitive' => 'Орловой Анны Викторовны'];
    $female = ContractTags::sideValues('party', array_merge($org, $woman, ['signer_gender' => CmsContractor::SIGNER_GENDER_FEMALE]));
    $stand->check($female['party.intro'] === 'Общество с ограниченной ответственностью «Ромашка», ОГРН 1027700000001, ИНН 7700000001, '
        .'в лице генерального директора Орловой Анны Викторовны, действующей на основании Устава' && $female['party.acting'] === 'действующей',
        'Д2-2а: род подписанта «женский» — во фразе преамбулы «действующей», метка слова — «действующей»');
    $male = ContractTags::sideValues('party', array_merge($org, ['signer_gender' => CmsContractor::SIGNER_GENDER_MALE]));
    $stand->check($male['party.acting'] === 'действующего' && mb_strpos($male['party.intro'], ', действующего на основании Устава') !== false,
        'Д2-2а: род «мужской» — «действующего»');
    $untold = ContractTags::sideValues('party', array_merge($org, $woman));
    $stand->check($v['party.acting'] === 'действующего' && $untold['party.acting'] === 'действующего' && mb_strpos($untold['party.intro'], 'Викторовны, действующего на основании') !== false
        && ContractTags::sideValues('party', array_merge($org, ['signer_gender' => 'иное']))['party.acting'] === 'действующего',
        'Д2-2а: род не указан — «действующего», по отчеству род не угадывается; неизвестное значение — тоже «действующего»');
    $stand->check(in_array('party.acting', ContractTags::names(), true) && in_array('our.acting', ContractTags::names(), true)
        && mb_strpos(ContractTags::catalog()['Контрагент']['party.acting'], '«действующей»') !== false
        && mb_strpos(ContractTags::catalog()['Контрагент']['party.intro'], 'действующей') !== false,
        'Д2-2а: метка слова есть у обеих сторон и описана в памятке; описание фразы преамбулы говорит о роде');

    $noSigner = ContractTags::sideValues('party', array_merge($org, ['signer_name' => '', 'signer_name_genitive' => '', 'signer_position' => '',
        'signer_position_genitive' => '', 'signer_basis' => '']));
    $stand->check($noSigner['party.intro'] === 'Общество с ограниченной ответственностью «Ромашка», ОГРН 1027700000001, ИНН 7700000001'
        && $noSigner['party.signer_genitive'] === '', 'организация без подписанта: фраза без «в лице», пустое значение — пустая строка');
    $noGenitive = ContractTags::sideValues('party', array_merge($org, ['signer_name_genitive' => '', 'signer_position_genitive' => '']));
    $stand->check(mb_strpos($noGenitive['party.intro'], 'в лице') === false && mb_strpos($noGenitive['party.intro'], 'Иванов Иван') === false,
        'родительный падеж не вписан: CRM не склоняет — именительный в «в лице» не подставляется');

    $ip = [
        'type' => CmsContractor::TYPE_INDIVIDUAL, 'name' => 'ИП Петров Пётр Петрович', 'full_name' => 'ИП Петров Пётр Петрович',
        'inn' => '770000000002', 'kpp' => '', 'ogrn' => '304770000000002', 'address' => 'г. Тула, ул. Садовая, д. 2',
        'signer_name' => '', 'signer_name_genitive' => '', 'signer_position' => '', 'signer_position_genitive' => '', 'signer_basis' => '', 'doc_emails' => '',
    ];
    $v = ContractTags::sideValues('party', $ip);
    $stand->check($v['party.intro'] === 'Индивидуальный предприниматель Петров Пётр Петрович, ОГРНИП 304770000000002, ИНН 770000000002',
        'ИП: фраза преамбулы без «в лице», ОГРНИП');
    $stand->check($v['party.requisites'] === "ИП Петров Пётр Петрович\nИНН 770000000002\nОГРНИП 304770000000002\nАдрес: г. Тула, ул. Садовая, д. 2",
        'ИП: блок реквизитов без КПП, ОГРНИП');
    $own = ContractTags::sideValues('party', array_merge($ip, ['signer_name' => 'Петров Пётр Петрович', 'signer_name_genitive' => 'Петрова Петра Петровича']));
    $stand->check(mb_strpos($own['party.intro'], 'в лице') === false, 'ИП, указанный своим же подписантом: всё равно без «в лице»');
    $agent = ContractTags::sideValues('party', array_merge($ip, ['signer_name' => 'Сидоров Сидор Сидорович', 'signer_name_genitive' => 'Сидорова Сидора Сидоровича',
        'signer_position_genitive' => 'представителя', 'signer_basis' => 'доверенности № 5 от 01.02.2026']));
    $stand->check(mb_strpos($agent['party.intro'], 'в лице представителя Сидорова Сидора Сидоровича, действующего на основании доверенности № 5 от 01.02.2026') !== false,
        'ИП с представителем по доверенности: «в лице …» есть');
    $agentWoman = ContractTags::sideValues('party', array_merge($ip, ['signer_name' => 'Орлова Анна Викторовна', 'signer_name_genitive' => 'Орловой Анны Викторовны',
        'signer_position_genitive' => 'представителя', 'signer_basis' => 'доверенности № 5 от 01.02.2026', 'signer_gender' => CmsContractor::SIGNER_GENDER_FEMALE]));
    $stand->check(mb_strpos($agentWoman['party.intro'], 'в лице представителя Орловой Анны Викторовны, действующей на основании доверенности № 5 от 01.02.2026') !== false
        && mb_strpos(ContractTags::sideValues('party', array_merge($ip, ['signer_gender' => CmsContractor::SIGNER_GENDER_FEMALE]))['party.intro'], 'действующ') === false,
        'Д2-2а: представитель ИП — женщина: «действующей»; ИП без представителя слова «действующ…» в преамбуле не имеет');

    $stand->check(ContractTags::dateText('2026-12-10') === '10 декабря 2026 г.' && ContractTags::date('2026-12-10') === '10.12.2026'
        && ContractTags::dateText(null) === '' && ContractTags::date('') === '', 'дата: «10.12.2026» и «10 декабря 2026 г.», пустая — пустая строка');
    $stand->check(ContractTags::shortName('Иванов Иван Иванович') === 'Иванов И. И.' && ContractTags::shortName('Иванов Иван') === 'Иванов И.'
        && ContractTags::shortName('ООО Ромашка и партнёры Плюс') === 'ООО Ромашка и партнёры Плюс', 'фамилия с инициалами — только из двух-трёх слов');
    $stand->check(CmsContractor::postalLine('101000', '101000, г Москва, ул Тестовая, д 1') === '101000, г Москва, ул Тестовая, д 1'
        && CmsContractor::postalLine('101000', 'г Москва, ул Тестовая, д 1') === '101000, г Москва, ул Тестовая, д 1'
        && CmsContractor::postalLine('10100', '101000, г Москва') === '10100, 101000, г Москва'
        && CmsContractor::postalLine('', 'г Москва') === 'г Москва' && CmsContractor::postalLine('101000', '') === '101000'
        && CmsContractor::postalLine(null, null) === '', 'почтовый адрес: индекс, с которого адрес уже начинается (так пишет DaData), не повторяется');

    // ------------------------------------------------------------ 2. the values of a contract
    $company = $stand->company('метки шаблона');
    $party = $stand->contractor(['name' => 'ООО «Метка»', 'full_name' => 'Общество с ограниченной ответственностью «Метка»', 'inn' => '7700000011',
        'signer_name' => 'Орлов Олег Олегович', 'signer_name_genitive' => 'Орлова Олега Олеговича', 'signer_position' => 'Директор',
        'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава', 'doc_emails' => 'docs@metka.test', 'mailing_address' => 'г. Москва, а/я 7'], $company);
    $db->createCommand()->insert('{{%cms_contractor_bank}}', ['cms_contractor_id' => (int)$party->id, 'bank_name' => 'АО «Проверочный банк»', 'bic' => '044525000',
        'correspondent_account' => '30101810000000000000', 'checking_account' => '40702810000000000011', 'is_active' => 1, 'sort' => 100])->execute();
    $our = $stand->contractor(['name' => 'ООО «Наша сторона»', 'full_name' => 'Общество с ограниченной ответственностью «Наша сторона»', 'inn' => '7700000012',
        'is_our' => 1, 'signer_name' => 'Наш Николай Николаевич', 'signer_name_genitive' => 'Нашего Николая Николаевича', 'signer_position' => 'Директор',
        'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава', 'edo_operator' => 'diadoc']);
    $contract = $stand->contract(['cms_company_id' => $company->id, 'contractor_id' => $party->id, 'our_contractor_id' => $our->id,
        'number' => 'М-15', 'contract_date' => '2026-12-10', 'subject' => 'Оказание услуг', 'start_at' => CmsContract::today()]);
    $values = ContractTags::values($contract, $stand->admin);
    $stand->check(array_diff(ContractTags::names(), array_keys($values)) === [] && !array_filter($values, static fn($value) => !is_string($value)),
        'значения договора: есть каждая общая метка памятки, все — строки');
    $stand->check($values['contract.number'] === 'М-15' && $values['contract.date'] === '10.12.2026' && $values['contract.date_text'] === '10 декабря 2026 г.'
        && $values['contract.subject'] === 'Оказание услуг' && $values['contract.start'] === CmsContract::formatDay(CmsContract::today())
        && $values['contract.end'] === '' && $values['parent.number'] === '', 'договор: номер, дата, предмет, начало; срока и основного договора нет — пустые строки');
    $stand->check($values['party.name'] === 'ООО «Метка»' && $values['party.inn'] === '7700000011' && $values['party.signer_genitive'] === 'Орлова Олега Олеговича'
        && $values['party.emails'] === 'docs@metka.test' && $values['party.bank_name'] === 'АО «Проверочный банк»' && $values['party.bik'] === '044525000'
        && $values['party.account'] === '40702810000000000011' && $values['party.corr_account'] === '30101810000000000000'
        && mb_strpos($values['party.mailing_address'], 'а/я 7') !== false && mb_strpos($values['party.requisites'], 'Р/с 40702810000000000011 в АО «Проверочный банк»') !== false,
        'контрагент до отправки — из текущих реквизитов: название, подписант, почта, банк, почтовый адрес');
    $stand->check($values['our.name'] === 'ООО «Наша сторона»' && $values['our.signer'] === 'Наш Николай Николаевич' && $values['our.edo'] !== ''
        && $values['our.edo'] === \skeeks\cms\edo\EdoOperators::name('diadoc'), 'наша сторона: реквизиты, подписант, оператор ЭДО из справочника ('.$values['our.edo'].')');

    // Before the first sending there is no snapshot: a change of the contractor is seen at once.
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_name_genitive' => 'Орлова О. О.'], ['id' => (int)$party->id])->execute();
    $contract = CmsContract::findOne((int)$contract->id);
    $stand->check(empty($contract->getPartyRequisites()['is_snapshot']) && ContractTags::values($contract)['party.signer_genitive'] === 'Орлова О. О.',
        'без снимка: исправленный подписант контрагента сразу в значениях');
    // Д2-2а: the gender is read with the rest of the signer — from the live contractor before the first sending.
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_gender' => CmsContractor::SIGNER_GENDER_FEMALE], ['id' => (int)$party->id])->execute();
    $contract = CmsContract::findOne((int)$contract->id);
    $values = ContractTags::values($contract);
    $stand->check($values['party.acting'] === 'действующей' && mb_strpos($values['party.intro'], ', действующей на основании Устава') !== false
        && $values['our.acting'] === 'действующего' && mb_strpos($values['our.intro'], ', действующего на основании Устава') !== false,
        'Д2-2а: значения договора — род подписанта контрагента из текущих реквизитов, у нашей стороны род не указан');
    // The sending fixes the snapshot: a later change of the contractor does not reach the values.
    ContractService::instance()->markSent($contract, ['sent_at' => CmsContract::today(), 'method' => CmsContractSend::METHOD_PAPER]);
    $db->createCommand()->update('{{%cms_contractor}}', ['name' => 'ООО «Переименована»', 'signer_name_genitive' => 'Другого Человека', 'doc_emails' => 'new@metka.test'],
        ['id' => (int)$party->id])->execute();
    $contract = CmsContract::findOne((int)$contract->id);
    $values = ContractTags::values($contract);
    $stand->check(!empty($contract->getPartyRequisites()['is_snapshot']) && $values['party.name'] === 'ООО «Метка»' && $values['party.signer_genitive'] === 'Орлова О. О.'
        && $values['party.emails'] === 'docs@metka.test' && mb_strpos($values['party.intro'], 'Орлова О. О.') !== false,
        'после отправки значения сторон — из снимка: переименование и новый подписант контрагента в них не попадают');
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_gender' => CmsContractor::SIGNER_GENDER_MALE], ['id' => (int)$party->id])->execute();
    $db->createCommand()->update('{{%cms_contractor}}', ['signer_gender' => CmsContractor::SIGNER_GENDER_FEMALE], ['id' => (int)$our->id])->execute();
    $values = ContractTags::values(CmsContract::findOne((int)$contract->id));
    $stand->check($values['party.acting'] === 'действующей' && $values['our.acting'] === 'действующего',
        'Д2-2а: после отправки род подписанта — из снимка: смена рода у контрагентов в значения не попадает');

    // A child document: the number of the main contract only for who sees the main contract.
    $child = $stand->contract(['parent_id' => $contract->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => '1', 'contract_date' => '2026-12-11',
        'worker_id' => $stand->worker->id]);
    $forAdmin = ContractTags::values($child, $stand->admin);
    $stand->check($forAdmin['parent.number'] === 'М-15' && $forAdmin['parent.date'] === '10.12.2026' && $forAdmin['parent.date_text'] === '10 декабря 2026 г.'
        && $forAdmin['contract.number'] === '1', 'приложение: метки основного договора — номер и дата родителя');
    $stand->check($child->visibleParent($stand->worker) === null, 'заготовка: сотрудник основного договора не видит');
    $forWorker = ContractTags::values($child, $stand->worker);
    $stand->check($forWorker['parent.number'] === '' && $forWorker['parent.date'] === '' && $forWorker['parent.date_text'] === '',
        'сотруднику, который не видит основной договор, его номер и дата не подставляются');

    // ------------------------------------------------------------ 3. the check of an uploaded file
    $known = ContractTags::names();
    $good = $docx->make([
        ['Договор № ${contract.number} от ${contract.date_text}'],
        ['${our.intro}, и ${party.intro}, заключили договор.'],
        ['Предмет: ${contract.subject}. Скидка: ${discount.percent}. Ещё раз номер: ${contract.number}.'],
    ], ['header' => [['Договор ${contract.number}']], 'footer' => [['${our.name} / ${party.name}']], 'footnotes' => [['Сноска с меткой ${party.inn}']]]);
    $found = DocxTemplate::inspect($good, $known);
    $stand->check($found['error'] === null && $found['broken'] === []
        && $found['tags'] === ['contract.number', 'contract.date_text', 'our.intro', 'party.intro', 'contract.subject', 'discount.percent', 'our.name', 'party.name'],
        'проверка файла: найдены метки тела и колонтитулов, каждая один раз ('.implode(', ', $found['tags']).')');
    $stand->check($found['unknown'] === ['discount.percent'], 'неизвестная метка — отдельным списком (предупреждение), файл принимается');
    $stand->check($found['outside'] === ['party.inn'] && !in_array('party.inn', $found['tags'], true), 'метка в сноске: не заполняется — названа отдельно');

    $torn = $docx->make([['Заказчик: ', '${party.', 'name}', ' и ещё ${our.name}']]);
    $found = DocxTemplate::inspect($torn, $known);
    $stand->check($found['error'] === null && count($found['broken']) === 1 && $found['broken'][0]['tag'] === 'party.name'
        && mb_strpos($found['broken'][0]['text'], '${party.name}') !== false && mb_strpos($found['broken'][0]['text'], 'разорвана') !== false
        && mb_strpos($found['broken'][0]['text'], 'наберите её заново') !== false && $found['tags'] === ['our.name'],
        'разорванная оформлением метка — ошибка с её названием и пояснением, как исправить; целая метка рядом найдена');
    $whole = $docx->make([['Заказчик: ', '${party.name}', ' и ещё ${our.name}']]);
    $stand->check(DocxTemplate::inspect($whole, $known)['broken'] === [] && DocxTemplate::inspect($whole, $known)['tags'] === ['party.name', 'our.name'],
        'та же метка в одном куске текста (пусть и другим шрифтом, чем соседи) — не разорвана');
    $unclosed = DocxTemplate::inspect($docx->make([['Номер ${contract.number и дальше текст']]), $known);
    $stand->check(count($unclosed['broken']) === 1 && mb_strpos($unclosed['broken'][0]['text'], 'не закрыта') !== false, 'метка без закрывающей скобки — ошибка «не закрыта»');
    $wrong = DocxTemplate::inspect($docx->make([['Сторона ${Название стороны}']]), $known);
    $stand->check(count($wrong['broken']) === 1 && mb_strpos($wrong['broken'][0]['text'], 'записана неверно') !== false && $wrong['tags'] === [],
        'метка с пробелами и русскими буквами — ошибка «записана неверно»');
    $stand->check(DocxTemplate::inspect($docx->make([], ['raw' => 'Это просто текст, не документ Word']), $known)['error'] === DocxTemplate::NOT_DOCX_ERROR,
        'файл не DOCX — понятный отказ');
    $notWord = $docx->make([], ['raw' => '']);
    $zip = new ZipArchive();
    $zip->open($notWord, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('readme.txt', 'архив без документа');
    $zip->close();
    $stand->check(DocxTemplate::inspect($notWord, $known)['error'] === DocxTemplate::NOT_DOCX_ERROR, 'архив без документа Word — тот же отказ');
    $corrupt = $docx->make([['Текст ${contract.number}']]);
    $zip->open($corrupt);
    $zip->addFromString('word/document.xml', '<w:document><w:body><w:p>оборванный');
    $zip->close();
    $stand->check(DocxTemplate::inspect($corrupt, $known)['error'] === DocxTemplate::NOT_DOCX_ERROR, 'повреждённый документ — тот же отказ');
    $stand->check(DocxTemplate::inspect('/no/such/file.docx', $known)['error'] === DocxTemplate::NOT_DOCX_ERROR, 'файла нет — отказ, не исключение');

    // The provider of a kind makes its marks known.
    Yii::$app->skeeks->contractDataProviders['tags-test'] = TagsTestProvider::class;
    ContractDataProviders::reset();
    $provider = ContractDataProviders::get('tags-test');
    $withTable = $docx->make([['Тариф: ${demo.tariff}. Договор ${contract.number}.']], ['table' => [['${item.n}', '${item.name}']]]);
    $stand->check($provider instanceof TagsTestProvider && ContractDataProviders::options() === ['tags-test' => 'Проверочный поставщик']
        && ContractDataProviders::get('нет-такого') === null && ContractDataProviders::get('') === null,
        'поставщик данных вида: регистрируется по коду в конфигурации, неизвестный код — нет поставщика');
    $stand->check(DocxTemplate::inspect($withTable, ContractTags::names())['unknown'] === ['demo.tariff', 'item.n', 'item.name']
        && DocxTemplate::inspect($withTable, ContractTags::names($provider))['unknown'] === [],
        'метки поставщика неизвестны без него и известны с ним');
    $stand->check(isset(ContractTags::catalog($provider)['Проверочный поставщик']['item.name']) && count(ContractTags::catalog()) === 3,
        'памятка меток: три общие группы и группа поставщика');

    // ------------------------------------------------------------ 4. the document
    $stand->check(DocxTemplate::available(), 'библиотека документов Word на стенде установлена');
    $target = $docx->make([], ['raw' => '']);
    $left = DocxTemplate::render($good, [
        'contract.number' => 'М-15', 'contract.date_text' => '10 декабря 2026 г.',
        'our.intro' => 'ООО «Наша сторона», в лице директора', 'party.intro' => 'ООО «Метка» <& "партнёры">',
        'contract.subject' => '${contract.number}', 'our.name' => 'ООО «Наша сторона»', 'party.name' => '',
    ], [], $target);
    $text = $docx->text($target);
    $stand->check($docx->isReadable($target), 'сформированный документ открывается: архив, все части — корректный XML');
    $stand->check(mb_strpos($text, 'Договор № М-15 от 10 декабря 2026 г.') !== false && substr_count($text, 'М-15') === 2,
        'значения подставлены; метка, встречающаяся дважды, заменена дважды');
    $stand->check(mb_strpos($text, 'ООО «Метка» <& "партнёры">') !== false, 'знаки < & " в значении попадают в текст как есть, документ не ломается');
    $stand->check(mb_strpos($text, 'Предмет: ${contract.number}.') !== false,
        'значение, которое само похоже на метку, подставлено как текст и повторно не заменяется');
    $stand->check($left === ['discount.percent'] && mb_strpos($text, '${discount.percent}') !== false, 'метка без значения остаётся в тексте как есть и названа в ответе');
    $stand->check($docx->text($target, 'word/header1.xml') === 'Договор М-15' && $docx->text($target, 'word/footer1.xml') === 'ООО «Наша сторона» / ',
        'колонтитулы заполнены; пустое значение — пустая строка');
    $stand->check(mb_strpos($docx->text($target, 'word/footnotes.xml'), '${party.inn}') !== false, 'сноска не тронута (о ней предупреждает проверка файла)');

    $block = $docx->make([['Реквизиты:'], ['${party.requisites}']]);
    DocxTemplate::render($block, ['party.requisites' => "ООО «Метка»\nИНН 7700000011\nАдрес: г. Москва"], [], $target);
    $stand->check($docx->isReadable($target) && mb_strpos($docx->text($target), "ООО «Метка»\nИНН 7700000011\nАдрес: г. Москва") !== false,
        'многострочное значение: строки разделены разрывами Word внутри одного абзаца');

    $bare = $docx->make([['Договор ${contract.number}']], ['no_settings' => true]);
    DocxTemplate::render($bare, ['contract.number' => 'М-15'], [], $target);
    $zip->open($target);
    $hasSettings = $zip->locateName('word/settings.xml') !== false;
    $zip->close();
    $stand->check($docx->isReadable($target) && !$hasSettings && $docx->text($target) === 'Договор М-15',
        'шаблон без части настроек (сделан не в Word): пустой файл настроек в документ не дописывается');

    // Rows of a table: the row with the marks is repeated; without rows it is removed.
    $rows = ['item' => [['item.n' => '1', 'item.name' => 'Первая услуга'], ['item.n' => '2', 'item.name' => 'Вторая <услуга>'], ['item.n' => '3', 'item.name' => 'Третья услуга']]];
    $columns = ['item' => ['item.n', 'item.name']];
    $left = DocxTemplate::render($withTable, ['demo.tariff' => 'Базовый', 'contract.number' => 'М-15'], $rows, $target, $columns);
    $text = $docx->text($target);
    $stand->check($left === [] && $docx->isReadable($target) && mb_strpos($text, "1\nПервая услуга\n2\nВторая <услуга>\n3\nТретья услуга") !== false
        && mb_strpos($text, 'Тариф: Базовый. Договор М-15.') !== false && mb_strpos($text, '${') === false,
        'строка таблицы размножена по числу строк данных, значения каждой строки на месте');
    $left = DocxTemplate::render($withTable, ['demo.tariff' => 'Базовый', 'contract.number' => 'М-15'], ['item' => []], $target, $columns);
    $text = $docx->text($target);
    $stand->check($left === [] && $docx->isReadable($target) && mb_strpos($text, 'Наименование') !== false && mb_strpos($text, '${item') === false,
        'без строк данных строка с метками убрана, шапка таблицы остаётся');

    // ------------------------------------------------------------ 5. without the library
    $library = DocxTemplate::$libraryClass;
    DocxTemplate::$libraryClass = 'Missing\\Docx\\Library';
    try {
        $refused = null;
        try {
            DocxTemplate::render($good, ['contract.number' => 'М-15'], [], $target);
        } catch (\yii\base\UserException $e) {
            $refused = $e->getMessage();
        }
        $stand->check(!DocxTemplate::available() && $refused === DocxTemplate::NO_LIBRARY_ERROR && mb_strpos($refused, 'phpoffice/phpword') !== false
            && mb_strpos($refused, 'прикрепить вручную') !== false, 'без библиотеки: формирование отвечает понятным отказом с названием пакета');
        $stand->check(DocxTemplate::inspect($good, $known)['tags'] !== [] && DocxTemplate::inspect($torn, $known)['broken'] !== [],
            'без библиотеки: проверка загружаемого файла работает — ей хватает zip и dom');
    } finally {
        DocxTemplate::$libraryClass = $library;
    }

    // Д2-2а: the library is optional (`suggest`), and the check of a file does not break without the `zip` extension.
    $composer = json_decode((string)file_get_contents(dirname(__DIR__).'/composer.json'), true);
    $suggest = (string)($composer['suggest']['phpoffice/phpword'] ?? '');
    $stand->check(is_array($composer) && !isset($composer['require']['phpoffice/phpword']) && mb_strpos($suggest, 'шаблонам DOCX') !== false
        && mb_strpos($suggest, 'zip') !== false && mb_strpos($suggest, 'gd') !== false,
        'Д2-2а: phpoffice/phpword — в suggest пакета с пояснением (договоры по шаблонам DOCX; zip и gd), не в require');
    $stand->check(mb_strpos(DocxTemplate::NO_LIBRARY_NOTICE, 'phpoffice/phpword') !== false && mb_strpos(DocxTemplate::NO_LIBRARY_NOTICE, 'выключено') !== false
        && mb_strpos(DocxTemplate::NO_LIBRARY_NOTICE, 'zip') !== false, 'Д2-2а: предупреждение раздела шаблонов называет пакет, расширения и то, что формирование выключено');
    $zipClass = DocxTemplate::$zipClass;
    DocxTemplate::$zipClass = 'Missing\\ZipArchive';
    try {
        $noZip = DocxTemplate::inspect($good, $known);
        $refused = null;
        try {
            DocxTemplate::render($good, ['contract.number' => 'М-15'], [], $target);
        } catch (\yii\base\UserException $e) {
            $refused = $e->getMessage();
        }
        $stand->check(!DocxTemplate::zipAvailable() && !DocxTemplate::available() && $noZip['error'] === DocxTemplate::NO_ZIP_ERROR && $noZip['tags'] === []
            && $noZip['broken'] === [] && $refused === DocxTemplate::NO_LIBRARY_ERROR,
            'Д2-2а: без расширения zip проверка файла отвечает понятным отказом (не фатальной ошибкой), формирование — отказом «нет библиотеки»');
    } finally {
        DocxTemplate::$zipClass = $zipClass;
    }
    $stand->check(DocxTemplate::zipAvailable() && DocxTemplate::inspect($good, $known)['error'] === null, 'Д2-2а: с расширением zip проверка файла работает как прежде');
} catch (\Throwable $e) {
    $failed = $e;
} finally {
    $transaction->rollBack();
    $docx->cleanup();
}
if ($failed) {
    echo $failed->getMessage()."\n".$failed->getFile().':'.$failed->getLine()."\n";
    exit(1);
}
echo 'OK contract-template-tags: '.$stand->checks." checks\n";
