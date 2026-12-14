<?php
/**
 * Договоры в CRM, шаг Д2-1: the signer of a contractor and the e-mails documents are exchanged through
 * (m261213_100000) — the data a template of a contract is filled with.
 *
 *  - the fields are saved and read; the genitive is typed by the manager and never produced by code;
 *  - the e-mails: several, separators, repeats, the case, a wrong address;
 *  - DaData: the head of an organisation fills only empty fields, nothing for a sole proprietor, a signer named
 *    by the manager is never replaced and gets no position or basis of the head;
 *  - the form and the card through the real controller: an organisation, a sole proprietor, our requisites.
 *
 * The work without the columns (every interruption point of the migration) is checked on a separate database by
 * contract-migrations-repeat-stand.php; the snapshot of a contract — by contract-snapshot.php.
 *
 *   CONTRACTOR_SIGNER_TEST=local php tests/contractor-signer.php
 *
 * The stand database; every write inside a transaction that is rolled back.
 */
if (getenv('CONTRACTOR_SIGNER_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACTOR_SIGNER_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';

use skeeks\cms\contractor\SignerFields;
use skeeks\cms\models\CmsContractor;
use skeeks\yii2\dadataClient\models\PartyModel;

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
        return ['200', is_string($result->content) ? $result->content : json_encode($result->data, JSON_UNESCAPED_UNICODE)];
    }

    return ['200', is_string($result) ? $result : json_encode($result, JSON_UNESCAPED_UNICODE)];
};

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
try {
    $stand->actAs($stand->admin);
    $fresh = static fn(CmsContractor $one): CmsContractor => CmsContractor::findOne((int)$one->id);
    $json = static fn($value): string => json_encode($value, JSON_UNESCAPED_UNICODE);

    // 1. The columns and the model.
    $stand->check(CmsContractor::hasSignerColumns(), 'колонки подписанта и почт для документов есть (миграция m261213_100000)');
    $stand->check(CmsContractor::signerAttributes() === ['signer_name', 'signer_name_genitive', 'signer_position', 'signer_position_genitive', 'signer_basis'],
        'поля подписанта: ФИО и должность в двух падежах и основание');
    $legal = $stand->contractor(['name' => 'ООО «Подписант»', 'inn' => '7792000001']);
    $legal->load(['CmsContractor' => ['signer_name' => '  Иванов Иван Иванович ', 'signer_name_genitive' => 'Иванова Ивана Ивановича', 'signer_position' => 'Генеральный директор',
        'signer_position_genitive' => 'генерального директора', 'signer_basis' => 'Устава', 'doc_emails' => 'docs@example.test']]);
    $stand->check($legal->save(), 'поля подписанта сохраняются формой ('.$json($legal->errors).')');
    $legal = $fresh($legal);
    $stand->check($legal->signer_name === 'Иванов Иван Иванович' && $legal->signer_name_genitive === 'Иванова Ивана Ивановича' && $legal->signer_position === 'Генеральный директор'
        && $legal->signer_position_genitive === 'генерального директора' && $legal->signer_basis === 'Устава' && $legal->doc_emails === 'docs@example.test',
        'поля читаются как сохранены, пробелы по краям убраны');
    // The CRM does not decline: the genitive is exactly what was typed, and an empty genitive stays empty.
    $legal->load(['CmsContractor' => ['signer_name' => 'Петров Пётр Петрович', 'signer_name_genitive' => '', 'signer_position_genitive' => '']]);
    $stand->check($legal->save() && $fresh($legal)->signer_name_genitive === null && $fresh($legal)->signer_position_genitive === null && $fresh($legal)->signer_name === 'Петров Пётр Петрович',
        'родительный падеж CRM не склоняет: пустое поле остаётся пустым, из именительного ничего не выводится');
    $long = $fresh($legal);
    $long->signer_basis = str_repeat('д', 256);
    $stand->check(!$long->validate(['signer_basis']) && $long->hasErrors('signer_basis'), 'поле подписанта длиннее 255 символов не принимается');
    foreach (['signer_name' => 'Подписант (ФИО)', 'signer_name_genitive' => 'Подписант в родительном падеже', 'doc_emails' => 'Почты для документов'] as $attribute => $label) {
        $stand->check($legal->getAttributeLabel($attribute) === $label && trim((string)($legal->attributeHints()[$attribute] ?? '')) !== '', 'у поля «'.$label.'» есть подпись и подсказка');
    }

    // 2. The e-mails for documents.
    $emails = $fresh($legal);
    $emails->load(['CmsContractor' => ['doc_emails' => " Docs@Example.TEST, buh@example.test;\n\nlaw@example.test docs@example.test "]]);
    $stand->check($emails->save() && $fresh($legal)->doc_emails === "docs@example.test\nbuh@example.test\nlaw@example.test"
        && $fresh($legal)->getDocEmailList() === ['docs@example.test', 'buh@example.test', 'law@example.test'],
        'несколько почт: запятая, точка с запятой, пробел и новая строка — разделители; регистр приведён, повторы убраны, порядок сохранён ('.$json($emails->errors).')');
    foreach (['не почта', 'docs@example.test, wrong@', 'a@b.test;@c.test'] as $wrong) {
        $bad = $fresh($legal);
        $bad->load(['CmsContractor' => ['doc_emails' => $wrong]]);
        $stand->check(!$bad->save() && $bad->hasErrors('doc_emails') && $fresh($legal)->doc_emails === "docs@example.test\nbuh@example.test\nlaw@example.test",
            'неверный адрес «'.$wrong.'» не сохраняется, прежние почты на месте');
    }
    $cleared = $fresh($legal);
    $cleared->load(['CmsContractor' => ['doc_emails' => "  \n , "]]);
    $stand->check($cleared->save() && $fresh($legal)->doc_emails === null && $fresh($legal)->getDocEmailList() === [], 'пустой перечень почт сохраняется как пустой');
    $stand->check(CmsContractor::parseEmails(['A@b.test', 'a@b.test', '', ' c@d.test ']) === ['a@b.test', 'c@d.test'], 'перечень почт принимается и массивом');
    // The single «Email» of the contractor is another field: it is not touched.
    $stand->check($fresh($legal)->email === $legal->email, 'поле «Email» контрагента этими почтами не меняется');

    // 3. DaData.
    $party = static fn(string $type, array $data = []): PartyModel => new PartyModel(['value' => 'ООО «Из DaData»', 'unrestricted_value' => 'ООО «Из DaData»',
        'data' => $data + ['type' => $type, 'inn' => '7792000002', 'kpp' => '770201001', 'ogrn' => '1027700000002', 'name' => ['full' => 'Сергеев Сергей Сергеевич'],
            'address' => ['unrestricted_value' => 'г. Москва', 'data' => ['postal_code' => '101000']]]]);
    $head = ['management' => ['name' => 'СИДОРОВ СИДОР СИДОРОВИЧ', 'post' => 'ГЕНЕРАЛЬНЫЙ ДИРЕКТОР']];
    $stand->check(CmsContractor::signerFromDadata($party('LEGAL', $head)) === ['signer_name' => 'Сидоров Сидор Сидорович', 'signer_position' => 'Генеральный директор', 'signer_basis' => 'Устава'],
        'DaData, организация: руководитель и должность (прописные буквы приведены), основание — «Устава»');
    $stand->check(CmsContractor::signerFromDadata($party('LEGAL', ['management' => ['name' => 'Орлова Анна Викторовна', 'post' => 'Директор']]))
        === ['signer_name' => 'Орлова Анна Викторовна', 'signer_position' => 'Директор', 'signer_basis' => 'Устава'], 'DaData: ФИО и должность в обычном регистре не меняются');
    $stand->check(CmsContractor::signerFromDadata($party('LEGAL', ['management' => null])) === [] && CmsContractor::signerFromDadata($party('LEGAL')) === [],
        'DaData без руководителя: подписант не заполняется');
    $stand->check(CmsContractor::signerFromDadata($party('INDIVIDUAL', $head)) === [], 'DaData, ИП: подписант не заполняется');
    $signerKeys = array_keys(CmsContractor::signerFromDadata($party('LEGAL', $head)));
    $stand->check(!array_intersect($signerKeys, ['signer_name_genitive', 'signer_position_genitive']), 'DaData родительный падеж не заполняет');
    // At the creation: the empty fields are filled.
    $created = new CmsContractor();
    $created->setAttributesFromDadata($party('LEGAL', $head));
    $stand->check($created->contractor_type === CmsContractor::TYPE_LEGAL && $created->signer_name === 'Сидоров Сидор Сидорович' && $created->signer_position === 'Генеральный директор'
        && $created->signer_basis === 'Устава' && $created->signer_name_genitive === null && $created->signer_position_genitive === null,
        'создание из DaData: подписант, должность и основание заполнены, родительный падеж пуст');
    $ip = new CmsContractor();
    $ip->setAttributesFromDadata($party('INDIVIDUAL', $head));
    $stand->check($ip->contractor_type === CmsContractor::TYPE_INDIVIDUAL && $ip->signer_name === null && $ip->signer_position === null && $ip->signer_basis === null && $ip->signsHimself(),
        'создание ИП из DaData: подписант не заполняется — ИП подписывает сам');
    // «Актуализировать»: only empty fields, a filled one is never replaced.
    $same = $stand->contractor(['name' => 'ООО «Актуализация»', 'inn' => '7792000003', 'signer_name' => 'Сидоров Сидор Сидорович', 'signer_position' => 'Директор по развитию']);
    $same->setAttributesFromDadata($party('LEGAL', $head), true);
    $stand->check($same->signer_name === 'Сидоров Сидор Сидорович' && $same->signer_position === 'Директор по развитию' && $same->signer_basis === 'Устава',
        '«актуализировать»: заполненные ФИО и должность не затёрты, пустое основание заполнено (подписант тот же)');
    $other = $stand->contractor(['name' => 'ООО «Другой подписант»', 'inn' => '7792000004', 'signer_name' => 'Кузнецов Кузьма Кузьмич', 'signer_basis' => 'доверенности № 7 от 01.03.2026']);
    $other->setAttributesFromDadata($party('LEGAL', $head), true);
    $stand->check($other->signer_name === 'Кузнецов Кузьма Кузьмич' && $other->signer_position === null && $other->signer_basis === 'доверенности № 7 от 01.03.2026',
        '«актуализировать»: менеджер указал другого подписанта — ни ФИО, ни должность руководителя, ни «Устава» к нему не подставляются');
    $otherNoBasis = $stand->contractor(['name' => 'ООО «Другой без основания»', 'inn' => '7792000005', 'signer_name' => 'Кузнецов Кузьма Кузьмич']);
    $otherNoBasis->setAttributesFromDadata($party('LEGAL', $head), true);
    $stand->check($otherNoBasis->signer_basis === null && $otherNoBasis->signer_position === null, 'другому подписанту «Устава» и должность руководителя не приписываются и при пустых полях');
    $empty = $stand->contractor(['name' => 'ООО «Пустой подписант»', 'inn' => '7792000006']);
    $empty->setAttributesFromDadata($party('LEGAL', $head), true);
    $stand->check($empty->signer_name === 'Сидоров Сидор Сидорович' && $empty->signer_position === 'Генеральный директор' && $empty->signer_basis === 'Устава'
        && $empty->save(false) && $fresh($empty)->signer_name === 'Сидоров Сидор Сидорович', '«актуализировать»: пустые поля подписанта заполняются и сохраняются');
    $emptyHead = $stand->contractor(['name' => 'ООО «Нет руководителя»', 'inn' => '7792000007', 'signer_name' => 'Сидоров Сидор Сидорович']);
    $emptyHead->setAttributesFromDadata($party('LEGAL', ['management' => null]), true);
    $stand->check($emptyHead->signer_name === 'Сидоров Сидор Сидорович', 'DaData без руководителя заполненного подписанта не стирает');

    // 4. The card rows.
    $full = $stand->contractor(['name' => 'ООО «Карточка»', 'inn' => '7792000008', 'signer_name' => 'Иванов Иван Иванович', 'signer_name_genitive' => 'Иванова Ивана Ивановича',
        'signer_position' => 'Генеральный директор', 'signer_position_genitive' => 'генерального директора', 'signer_basis' => 'Устава', 'doc_emails' => "docs@card.test\nbuh@card.test"]);
    $stand->check(SignerFields::cardRows($full) === ['Подписант' => 'Генеральный директор, Иванов Иван Иванович',
        'В договоре' => 'в лице генерального директора Иванова Ивана Ивановича, действующего на основании Устава', 'Почты для документов' => 'docs@card.test, buh@card.test'],
        'карточка: подписант, как он будет назван в договоре, и почты для документов');
    $stand->check(SignerFields::cardRows($stand->contractor(['name' => 'ООО «Пусто»', 'inn' => '7792000009'])) === [], 'карточка контрагента без подписанта блок не показывает');

    // 4a. Д2-2а: the gender of the signer — a field of the contractor; the phrase follows it; DaData never fills it.
    $stand->check(CmsContractor::hasSignerGenderColumn() && CmsContractor::signerGenders() === ['male' => 'Мужской', 'female' => 'Женский']
        && !in_array('signer_gender', CmsContractor::signerAttributes(), true), 'Д2-2а: колонка рода подписанта есть (m261213_160000): мужской, женский или не указан');
    $woman = $stand->contractor(['name' => 'ООО «Род подписанта»', 'inn' => '7792000021', 'signer_name' => 'Орлова Анна Викторовна', 'signer_name_genitive' => 'Орловой Анны Викторовны',
        'signer_position' => 'Директор', 'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава']);
    $stand->check($fresh($woman)->signer_gender === null && SignerFields::cardRows($fresh($woman))['В договоре'] === 'в лице директора Орловой Анны Викторовны, действующего на основании Устава'
        && !isset(SignerFields::cardRows($fresh($woman))['Род подписанта']), 'Д2-2а: род не указан — в карточке «действующего», по отчеству род не угадывается');
    $woman->load(['CmsContractor' => ['signer_gender' => 'female']]);
    $stand->check($woman->save() && $fresh($woman)->signer_gender === CmsContractor::SIGNER_GENDER_FEMALE, 'Д2-2а: род подписанта сохраняется формой ('.$json($woman->errors).')');
    $rows = SignerFields::cardRows($fresh($woman));
    $stand->check($rows['В договоре'] === 'в лице директора Орловой Анны Викторовны, действующей на основании Устава' && ($rows['Род подписанта'] ?? null) === 'Женский',
        'Д2-2а: карточка — «действующей на основании…» и строка «Род подписанта»');
    $wrongGender = $fresh($woman);
    $wrongGender->load(['CmsContractor' => ['signer_gender' => 'другой']]);
    $stand->check(!$wrongGender->save() && $wrongGender->hasErrors('signer_gender') && $fresh($woman)->signer_gender === 'female', 'Д2-2а: значение не из списка не принимается');
    $stand->check(CmsContractor::signerActingWord(null) === 'действующего' && CmsContractor::signerActingWord('') === 'действующего'
        && CmsContractor::signerActingWord('male') === 'действующего' && CmsContractor::signerActingWord('female') === 'действующей', 'Д2-2а: слово по роду; не указан — «действующего»');
    $stand->check($woman->getAttributeLabel('signer_gender') === 'Род подписанта' && mb_strpos((string)($woman->attributeHints()['signer_gender'] ?? ''), 'действующей') !== false,
        'Д2-2а: у поля «Род подписанта» есть подпись и подсказка');
    // DaData: no reliable sign of the gender in its answer — nothing is filled and nothing is guessed from the patronymic.
    $headWoman = ['management' => ['name' => 'ОРЛОВА АННА ВИКТОРОВНА', 'post' => 'ДИРЕКТОР'], 'fio' => ['gender' => 'FEMALE']];
    $stand->check(!array_key_exists('signer_gender', CmsContractor::signerFromDadata($party('LEGAL', $headWoman))), 'Д2-2а: DaData род подписанта не даёт');
    $createdWoman = new CmsContractor();
    $createdWoman->setAttributesFromDadata($party('LEGAL', $headWoman));
    $stand->check($createdWoman->signer_name === 'Орлова Анна Викторовна' && $createdWoman->signer_gender === null, 'Д2-2а: создание из DaData — подписант заполнен, род остаётся «не указан»');
    $kept = $fresh($woman);
    $kept->setAttributesFromDadata($party('LEGAL', $headWoman), true);
    $stand->check($kept->signer_gender === 'female', 'Д2-2а: «актуализировать» указанный менеджером род не стирает');
    $cleared = $fresh($woman);
    $cleared->load(['CmsContractor' => ['signer_gender' => '']]);
    $stand->check($cleared->save() && $fresh($woman)->signer_gender === null, 'Д2-2а: род снимается — снова «не указан»');

    // 5. The form and the card through the real controller: an organisation, a sole proprietor, our requisites.
    $person = $stand->contractor(['contractor_type' => CmsContractor::TYPE_INDIVIDUAL, 'name' => null, 'full_name' => null, 'last_name' => 'Сергеев', 'first_name' => 'Сергей',
        'patronymic' => 'Сергеевич', 'inn' => '779200001011', 'kpp' => '', 'doc_emails' => 'ip@card.test']);
    $ours = $stand->contractor(['is_our' => 1, 'name' => 'ООО «Наши реквизиты»', 'inn' => '7792000011', 'signer_name' => 'Наш Подписант Иванович', 'signer_name_genitive' => 'Нашего Подписанта Ивановича',
        'signer_position' => 'Директор', 'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава']);
    $fields = ['signer_name', 'signer_name_genitive', 'signer_position', 'signer_position_genitive', 'signer_basis', 'doc_emails'];
    $hasFields = static function (string $form) use ($fields): bool {
        foreach ($fields as $field) {
            if (mb_strpos($form, 'name="CmsContractor['.$field.']"') === false) {
                return false;
            }
        }

        return true;
    };
    foreach (['организация' => [$full, 'cms/admin-cms-contractor'], 'ИП' => [$person, 'cms/admin-cms-contractor'], 'наши реквизиты' => [$ours, 'cms/admin-cms-contractor'],
                 'наши реквизиты (раздел «Наши»)' => [$ours, 'cms/admin-cms-contractor-our']] as $what => [$contractor, $controller]) {
        [$code, $form] = $request($controller.'/update', ['pk' => (int)$contractor->id]);
        if ($code !== '200') {
            echo "skip  форма недоступна ($what): $code\n";
            continue;
        }
        $stand->check($hasFields($form) && mb_strpos($form, 'Подписант и обмен документами') !== false && mb_strpos($form, 'data-sx-genitive-of="signer_name"') !== false
            && mb_strpos($form, 'data-sx-genitive-of="signer_position"') !== false, 'форма ('.$what.'): блок «Подписант и обмен документами» со всеми полями, у родительного падежа — заготовка из именительного');
        $himself = $contractor->signsHimself();
        $stand->check((bool)preg_match('~data-sx-signer-note="himself"(?![^>]*hidden)[^>]*>~u', $form) === $himself
            && (bool)preg_match('~data-sx-signer-note="legal"(?![^>]*hidden)[^>]*>~u', $form) === !$himself && mb_strpos($form, 'ИП подписывает договор сам') !== false
            && mb_strpos($form, 'CRM не склоняет') !== false,
            'форма ('.$what.'): подсказка — '.($himself ? 'ИП подписывает сам, подписант не обязателен' : 'родительный падеж вписывает менеджер'));
        // Д2-2а: the gender is a select of the same block, next to the signer.
        $block = mb_substr($form, (int)mb_strpos($form, 'Подписант и обмен документами'));
        $stand->check(mb_strpos($block, 'name="CmsContractor[signer_gender]"') !== false && mb_strpos($block, 'Не указан') !== false
            && mb_strpos($block, '>Мужской<') !== false && mb_strpos($block, '>Женский<') !== false
            && mb_strpos($block, 'name="CmsContractor[signer_gender]"') < mb_strpos($block, 'name="CmsContractor[doc_emails]"'),
            'форма ('.$what.'): род подписанта — список «Не указан / Мужской / Женский» в блоке подписанта');
    }
    // A POST of the form saves the block; for a sole proprietor the signer may stay empty.
    [$code] = $request('cms/admin-cms-contractor/update', ['pk' => (int)$person->id], ['CmsContractor' => ['contractor_type' => CmsContractor::TYPE_INDIVIDUAL, 'inn' => $person->inn,
        'first_name' => 'Сергей', 'last_name' => 'Сергеев', 'patronymic' => 'Сергеевич', 'signer_name' => '', 'signer_basis' => '', 'doc_emails' => 'ip@card.test, second@card.test']]);
    $stand->check($code === '200' && $fresh($person)->doc_emails === "ip@card.test\nsecond@card.test" && $fresh($person)->signer_name === null,
        'POST формы ИП: почты сохранены, подписант не обязателен ('.$code.')');
    [$code] = $request('cms/admin-cms-contractor/update', ['pk' => (int)$full->id], ['CmsContractor' => ['contractor_type' => CmsContractor::TYPE_LEGAL, 'name' => 'ООО «Карточка»',
        'signer_name' => 'Новиков Николай Николаевич', 'signer_name_genitive' => 'Новикова Николая Николаевича', 'signer_position' => 'Директор', 'signer_position_genitive' => 'директора',
        'signer_basis' => 'доверенности № 9 от 01.04.2026', 'doc_emails' => 'docs@card.test']]);
    $saved = $fresh($full);
    $stand->check($code === '200' && $saved->signer_name === 'Новиков Николай Николаевич' && $saved->signer_name_genitive === 'Новикова Николая Николаевича'
        && $saved->signer_position_genitive === 'директора' && $saved->signer_basis === 'доверенности № 9 от 01.04.2026' && $saved->doc_emails === 'docs@card.test',
        'POST формы организации: подписант в двух падежах, основание и почты сохранены как введены ('.$code.')');
    $stand->check($saved->signer_gender === null, 'POST формы без рода: род остаётся «не указан»');
    [$code] = $request('cms/admin-cms-contractor/update', ['pk' => (int)$full->id], ['CmsContractor' => ['contractor_type' => CmsContractor::TYPE_LEGAL, 'name' => 'ООО «Карточка»',
        'signer_gender' => 'female']]);
    $stand->check($code === '200' && $fresh($full)->signer_gender === 'female' && $fresh($full)->signer_name === 'Новиков Николай Николаевич',
        'Д2-2а: POST формы с родом подписанта — сохранён, остальные поля не тронуты ('.$code.')');
    [, $genderCard] = $request('cms/admin-cms-contractor/view', ['pk' => (int)$full->id]);
    $stand->check(mb_strpos($genderCard, 'действующей на основании доверенности № 9 от 01.04.2026') !== false && mb_strpos($genderCard, 'Род подписанта') !== false,
        'Д2-2а: карточка контрагента показывает «действующей на основании…» и род');
    [, $genderForm] = $request('cms/admin-cms-contractor/update', ['pk' => (int)$full->id]);
    $stand->check((bool)preg_match('~<option value="female" selected[^>]*>Женский</option>~u', $genderForm), 'Д2-2а: форма показывает сохранённый род выбранным');
    foreach (['организация' => $full, 'ИП' => $person, 'наши реквизиты' => $ours] as $what => $contractor) {
        [$code, $card] = $request('cms/admin-cms-contractor/view', ['pk' => (int)$contractor->id]);
        if ($code !== '200') {
            echo "skip  карточка недоступна ($what): $code\n";
            continue;
        }
        $rows = SignerFields::cardRows($fresh($contractor));
        $shown = mb_strpos($card, 'data-sx-contractor-signer') !== false;
        $all = true;
        foreach ($rows as $label => $value) {
            $all = $all && mb_strpos($card, \yii\helpers\Html::encode($value)) !== false;
        }
        $stand->check($shown && $rows && $all, 'карточка ('.$what.'): блок «Подписант и обмен документами» показывает заполненное');
    }
    [, $card] = $request('cms/admin-cms-contractor/view', ['pk' => (int)$stand->contractor(['name' => 'ООО «Без блока»', 'inn' => '7792000012'])->id]);
    $stand->check(mb_strpos($card, 'data-sx-contractor-signer') === false, 'карточка контрагента без подписанта и почт блок не показывает');

    // 6. The existing API tools of a contractor (skeeks/cms-mcp, the general CRUD) are not broken by the columns: they
    // give and take the new fields by themselves, through the same rules of the model.
    if (class_exists('\skeeks\cms\mcp\services\CmsContractorService')) {
        $api = Yii::createObject(\skeeks\cms\mcp\services\CmsContractorService::class);
        $got = $api->contractorGet(['id' => (int)$full->id]);
        $stand->check(($got['signer_name'] ?? null) === 'Новиков Николай Николаевич' && ($got['doc_emails'] ?? null) === 'docs@card.test' && (int)$got['id'] === (int)$full->id,
            'cms_contractor_get отдаёт контрагента с новыми полями');
        $updated = $api->contractorUpdate(['id' => (int)$full->id, 'signer_position' => 'Управляющий', 'doc_emails' => 'API@card.test, docs@card.test']);
        $stand->check(($updated['signer_position'] ?? null) === 'Управляющий' && $fresh($full)->doc_emails === "api@card.test\ndocs@card.test" && $fresh($full)->signer_name === 'Новиков Николай Николаевич',
            'cms_contractor_update принимает новые поля по тем же правилам модели (почты проверены и приведены)');
        $refusedBad = false;
        try {
            $api->contractorUpdate(['id' => (int)$full->id, 'doc_emails' => 'не почта']);
        } catch (\yii\base\Exception $e) {
            $refusedBad = true;
        }
        $stand->check($refusedBad && $fresh($full)->doc_emails === "api@card.test\ndocs@card.test", 'cms_contractor_update с неверным адресом отклонён');
        $stand->check(($api->contractorGet(['id' => (int)$full->id])['signer_gender'] ?? null) === 'female', 'Д2-2а: cms_contractor_get отдаёт род подписанта');
        $api->contractorUpdate(['id' => (int)$full->id, 'signer_gender' => 'male']);
        $refusedGender = false;
        try {
            $api->contractorUpdate(['id' => (int)$full->id, 'signer_gender' => 'unknown']);
        } catch (\yii\base\Exception $e) {
            $refusedGender = true;
        }
        $stand->check($refusedGender && $fresh($full)->signer_gender === 'male', 'Д2-2а: cms_contractor_update принимает род по правилу модели, значение не из списка отклоняет');
    } else {
        echo "skip  skeeks/cms-mcp не установлен: инструменты контрагента не проверялись\n";
    }

    // 7. Д2-2в: «Актуализировать данные» — the empty fields are filled from DaData by the INN; one action for the
    // requisites of clients and for our own ones. DaData is replaced: no request leaves the stand.
    $stand->actAs($stand->admin);
    $answer = static fn(string $inn, string $type = 'LEGAL', array $data = []): array => ['value' => 'ООО «Ответ DaData»', 'unrestricted_value' => 'ООО «Ответ DaData»',
        'data' => $data + ['type' => $type, 'inn' => $inn, 'kpp' => '779201001', 'ogrn' => '1027792000000', 'okpo' => '12345678', 'name' => ['full' => 'Сергеев Сергей Сергеевич'],
            'address' => ['unrestricted_value' => 'г. Тверь, ул. Из DaData, д. 2', 'data' => ['postal_code' => '170000']],
            'management' => ['name' => 'СИДОРОВ СИДОР СИДОРОВИЧ', 'post' => 'ГЕНЕРАЛЬНЫЙ ДИРЕКТОР']]];
    $dadata = new ContractStandDadata();
    Yii::$app->set('dadataClient', $dadata);
    $refresh = static function (CmsContractor $contractor, string $controller = 'cms/admin-cms-contractor', bool $post = true) use ($request): array {
        [$code, $body] = $request($controller.'/refresh-dadata', ['pk' => (int)$contractor->id], $post ? [] : null);
        $data = json_decode($body, true);

        return [$code, is_array($data) ? (bool)($data['success'] ?? false) : null, is_array($data) ? (string)($data['message'] ?? '') : $body, is_array($data) ? ($data['data'] ?? null) : null];
    };
    // The button: in the card header (the partial of both controllers) and in the form of the requisites itself.
    $button = static function (CmsContractor $contractor, string $controller = 'cms/admin-cms-contractor') use ($request): ?bool {
        // The form as «Исправить» of the window of a contract opens it: without the card header.
        [$code, $form] = $request($controller.'/update', ['pk' => (int)$contractor->id, '_sxb' => ['el' => 1, 'noa' => 1, 'noma' => 1]]);
        if ($code !== '200') {
            return null;
        }
        [, $tab] = $request($controller.'/update', ['pk' => (int)$contractor->id]);
        if (mb_strpos($tab, 'data-sx-contractor-dadata-block') !== false) {
            throw new RuntimeException('FAIL: the form on the page with the card header repeats the button of the header');
        }
        $instance = Yii::$app->createController($controller)[0];
        $instance->model = CmsContractor::findOne((int)$contractor->id);
        $header = (string)$instance->modelHeader;
        $inHeader = mb_strpos($header, 'Актуализировать данные') !== false && mb_strpos($header, 'refresh-dadata') !== false;
        $inForm = mb_strpos($form, 'data-sx-contractor-dadata-block') !== false && mb_strpos($form, 'Актуализировать данные') !== false && mb_strpos($form, 'refresh-dadata') !== false;
        if ($inHeader !== $inForm) {
            throw new RuntimeException('FAIL: the header and the form disagree about «Актуализировать данные»: '.var_export([$inHeader, $inForm], true));
        }

        return $inHeader;
    };
    $row = static fn(CmsContractor $one): array => (array)$db->createCommand('SELECT * FROM {{%cms_contractor}} WHERE id = :id', [':id' => (int)$one->id])->queryOne();

    // The owner's case: an organisation made before the signer fields — the signer is empty, the rest is typed.
    $old = $stand->contractor(['name' => 'ООО «До подписанта»', 'full_name' => 'Общество «До подписанта»', 'inn' => '7792000031', 'kpp' => '', 'ogrn' => '',
        'address' => 'г. Москва, ул. Своя, д. 5', 'mailing_address' => 'г. Москва, а/я 5', 'mailing_postcode' => '101000']);
    $dadata->answers['7792000031'] = $answer('7792000031');
    $stand->check($button($old) === true, 'Д2-2в: «Актуализировать данные» есть в шапке карточки реквизитов клиента и в форме, открытой без шапки (окно «Исправить»); на странице с шапкой форма кнопку не повторяет');
    [$code, $success, $message, $answerData] = $refresh($old);
    $got = $fresh($old);
    $stand->check(($answerData['filled'] ?? null) === ['kpp' => '779201001', 'ogrn' => '1027792000000', 'okpo' => '12345678', 'signer_name' => 'Сидоров Сидор Сидорович',
            'signer_position' => 'Генеральный директор', 'signer_basis' => 'Устава'],
        'Д2-2в: ответ несёт заполненные значения — открытая форма реквизитов ставит их в свои поля ('.$json($answerData).')');
    $stand->check($code === '200' && $success === true && $got->signer_name === 'Сидоров Сидор Сидорович' && $got->signer_position === 'Генеральный директор' && $got->signer_basis === 'Устава'
        && $got->signer_name_genitive === null && $got->signer_position_genitive === null && $got->signer_gender === null,
        'Д2-2в: пустой подписант клиентского контрагента заполнен руководителем из DaData; родительный падеж и род не заполняются ('.$code.': '.$message.')');
    $stand->check($got->name === 'ООО «До подписанта»' && $got->full_name === 'Общество «До подписанта»' && $got->address === 'г. Москва, ул. Своя, д. 5'
        && $got->mailing_address === 'г. Москва, а/я 5' && (string)$got->mailing_postcode === '101000' && $got->contractor_type === CmsContractor::TYPE_LEGAL,
        'Д2-2в: заполненные человеком название, адреса и индекс не заменены значениями DaData');
    $stand->check($got->kpp === '779201001' && $got->ogrn === '1027792000000' && $got->okpo === '12345678', 'Д2-2в: пустые КПП, ОГРН и ОКПО заполнены');
    $named = true;
    foreach (['Подписант (ФИО)', 'Должность подписанта', 'Действует на основании', 'КПП', 'ОГРН', 'ОКПО'] as $label) {
        $named = $named && mb_strpos($message, $label) !== false;
    }
    $stand->check($named && mb_strpos($message, 'Заполнено из DaData') === 0 && mb_strpos($message, 'Название') === false && mb_strpos($message, 'Адрес') === false
        && mb_strpos($message, 'падеже') === false, 'Д2-2в: ответ перечисляет заполненные поля по-человечески и не называет нетронутые ('.$message.')');
    $before = $row($old);
    [$code, $success, $message] = $refresh($old);
    $stand->check($success === true && $message === \skeeks\cms\contractor\DadataRefresh::NOTHING && $row($old) === $before, 'Д2-2в: повтор — «Изменений нет: все поля уже заполнены», запись не тронута');

    // A signer named by the manager (by a power of attorney): kept, without the position of the head and «Устава».
    $proxy = $stand->contractor(['name' => 'ООО «По доверенности»', 'inn' => '7792000032', 'okpo' => '87654321', 'mailing_address' => 'г. Москва', 'registration_date' => '2001-02-03',
        'signer_name' => 'Кузнецов Кузьма Кузьмич', 'signer_basis' => 'доверенности № 7 от 01.03.2026']);
    $dadata->answers['7792000032'] = $answer('7792000032');
    $before = $row($proxy);
    [$code, $success, $message] = $refresh($proxy);
    $stand->check($success === true && $row($proxy) === $before && $fresh($proxy)->signer_position === null && mb_strpos($message, 'Изменений нет') === 0
        && mb_strpos($message, 'другого подписанта') !== false,
        'Д2-2в: подписант по доверенности сохранён, должность руководителя и «Устава» к нему не подставлены; ответ объясняет почему ('.$message.')');

    // A sole proprietor: his empty name parts are filled, no signer.
    $soleInn = '779200003311';
    $sole = $stand->contractor(['contractor_type' => CmsContractor::TYPE_INDIVIDUAL, 'name' => null, 'full_name' => null, 'last_name' => 'Сергеев', 'first_name' => 'Сергей', 'patronymic' => '',
        'inn' => $soleInn, 'kpp' => '']);
    $dadata->answers[$soleInn] = $answer($soleInn, 'INDIVIDUAL', ['kpp' => null]);
    [$code, $success, $message] = $refresh($sole);
    $got = $fresh($sole);
    $stand->check($success === true && $got->patronymic === 'Сергеевич' && $got->last_name === 'Сергеев' && $got->signer_name === null && mb_strpos($message, 'Отчество') !== false,
        'Д2-2в: ИП — пустое отчество заполнено, подписант не заполняется ('.$message.')');
    $stand->check($got->name === null && mb_strpos($message, 'Название') === false, 'Д2-2в: ИП — «Название» (поле организации) не заполняется и в ответе не названо');

    // An old record with a value the form would refuse today (nobody touches it here): the empty fields are still filled.
    $oldPhone = $stand->contractor(['name' => 'ООО «Старый телефон»', 'inn' => '7792000040', 'kpp' => '', 'phone' => 'добавочный 12']);
    $dadata->answers['7792000040'] = $answer('7792000040');
    [, $success, $message] = $refresh($oldPhone);
    $stand->check(!$fresh($oldPhone)->validate() && $success === true && $fresh($oldPhone)->kpp === '779201001' && $fresh($oldPhone)->phone === 'добавочный 12',
        'Д2-2в: прежнее значение другого поля, которое форма сегодня не приняла бы, заполнению не мешает и не меняется ('.$message.')');

    // A person and a record without an INN: no button, a direct request is refused, DaData is not asked.
    $human = $stand->contractor(['contractor_type' => CmsContractor::TYPE_HUMAN, 'name' => null, 'full_name' => null, 'last_name' => 'Петров', 'first_name' => 'Пётр', 'inn' => '779200003412', 'kpp' => '']);
    $noInn = $stand->contractor(['name' => 'ООО «Без ИНН»', 'inn' => '', 'kpp' => '']);
    $dadata->answers['779200003412'] = $answer('779200003412', 'INDIVIDUAL');
    $dadata->calls = [];
    $beforeHuman = $row($human);
    $beforeNoInn = $row($noInn);
    [, $successHuman, $messageHuman] = $refresh($human);
    [, $successNoInn, $messageNoInn] = $refresh($noInn);
    $stand->check($button($human) === false && $successHuman === false && $messageHuman === \skeeks\cms\contractor\DadataRefresh::WRONG_TYPE && $row($human) === $beforeHuman,
        'Д2-2в: физлицо — кнопки нет, прямой запрос отклонён словами, запись не изменена');
    $stand->check($button($noInn) === false && $successNoInn === false && $messageNoInn === \skeeks\cms\contractor\DadataRefresh::NO_INN && $row($noInn) === $beforeNoInn,
        'Д2-2в: запись без ИНН — кнопки нет, прямой запрос отклонён словами, запись не изменена');
    $stand->check($dadata->calls === [], 'Д2-2в: для физлица и записи без ИНН DaData не запрашивается');

    // GET: nothing is asked and nothing is changed.
    $viaGet = $stand->contractor(['name' => 'ООО «Только POST»', 'inn' => '7792000035', 'kpp' => '']);
    $dadata->answers['7792000035'] = $answer('7792000035');
    $before = $row($viaGet);
    [$code, $success, $message] = $refresh($viaGet, 'cms/admin-cms-contractor', false);
    $stand->check($success !== true && $row($viaGet) === $before && $dadata->calls === [], 'Д2-2в: GET отклонён — DaData не запрошена, запись не изменена ('.$code.': '.mb_substr($message, 0, 80).')');

    // DaData answers nothing, another type, an error, a value the model refuses: a refusal in words, the record as it was.
    $dadata->answers['7792000035'] = null;
    [, $success, $message] = $refresh($viaGet);
    $stand->check($success === false && $message === \skeeks\cms\contractor\DadataRefresh::NOT_FOUND && $row($viaGet) === $before, 'Д2-2в: DaData не нашла ИНН — причина словами, запись не изменена');
    $dadata->answers['7792000035'] = $answer('7792000035', 'INDIVIDUAL');
    [, $success, $message] = $refresh($viaGet);
    $stand->check($success === false && $message === \skeeks\cms\contractor\DadataRefresh::OTHER_TYPE && $row($viaGet) === $before,
        'Д2-2в: по ИНН организации DaData вернула ИП — отказ, тип и поля записи не изменены');
    $dadata->answers['7792000035'] = $answer('7792000035');
    $dadata->fail = true;
    [$code, $success, $message] = $refresh($viaGet);
    $dadata->fail = false;
    $stand->check($code === '200' && $success === false && $message === \skeeks\cms\contractor\DadataRefresh::SERVICE_FAILED && $row($viaGet) === $before,
        'Д2-2в: ошибка DaData — понятный отказ без текста ошибки, запись не изменена');
    $dadata->answers['7792000035'] = $answer('7792000035', 'LEGAL', ['kpp' => str_repeat('9', 300)]);
    [, $success, $message] = $refresh($viaGet);
    $stand->check($success === false && mb_strpos($message, 'КПП') !== false && $row($viaGet) === $before,
        'Д2-2в: значение, которое модель не принимает, — запись не сохранена и наполовину (подписант тоже не записан): '.mb_substr($message, 0, 90));

    // Without DaData on the site: no button and a refusal in words — at both controllers.
    $oursEmpty = $stand->contractor(['is_our' => 1, 'name' => 'ООО «Наши без подписанта»', 'inn' => '7792000036', 'kpp' => '']);
    $dadata->answers['7792000036'] = $answer('7792000036');
    $dadata->answers['7792000035'] = $answer('7792000035');
    $stand->check($button($viaGet) === true && $button($oursEmpty, 'cms/admin-cms-contractor-our') === true, 'Д2-2в: при подключённой DaData кнопка есть и у клиентских, и у наших реквизитов');
    Yii::$app->clear('dadataClient');
    $dadata->calls = [];
    $beforeOurs = $row($oursEmpty);
    [$codeClient, $successClient, $messageClient] = $refresh($viaGet);
    [$codeOurs, $successOurs, $messageOurs] = $refresh($oursEmpty, 'cms/admin-cms-contractor-our');
    $stand->check(!Yii::$app->has('dadataClient') && $button($viaGet) === false && $button($oursEmpty, 'cms/admin-cms-contractor-our') === false,
        'Д2-2в: без DaData на сайте кнопки нет ни у клиентских, ни у наших реквизитов');
    $stand->check($codeClient === '200' && $successClient === false && $messageClient === \skeeks\cms\contractor\DadataRefresh::NO_SERVICE && $row($viaGet) === $before
        && $codeOurs === '200' && $successOurs === false && $messageOurs === \skeeks\cms\contractor\DadataRefresh::NO_SERVICE && $row($oursEmpty) === $beforeOurs && $dadata->calls === [],
        'Д2-2в: без DaData прямой запрос у обоих контроллеров отвечает понятным отказом, а не ошибкой; записи не изменены');
    Yii::$app->set('dadataClient', $dadata);

    // Our requisites: the same code — only the empty fields (before this step the action replaced the filled ones).
    [$code, $success, $message] = $refresh($oursEmpty, 'cms/admin-cms-contractor-our');
    $got = $fresh($oursEmpty);
    $stand->check($success === true && $got->name === 'ООО «Наши без подписанта»' && $got->address === 'г. Москва, ул. Проверочная, д. 1' && $got->kpp === '779201001'
        && $got->signer_name === 'Сидоров Сидор Сидорович' && mb_strpos($message, 'Название') === false,
        'Д2-2в: наши реквизиты — тем же действием заполнены только пустые поля, название и адрес не заменены ('.$message.')');

    // The contracts: a fixed one keeps its snapshot; a draft follows its contractor as after a manual edit.
    $snapCompany = $stand->company('снимок и DaData');
    $snapParty = $stand->contractor(['name' => 'ООО «Снимок»', 'inn' => '7792000037', 'ogrn' => ''], $snapCompany);
    $dadata->answers['7792000037'] = $answer('7792000037');
    $fixed = $stand->contract(['cms_company_id' => (int)$snapCompany->id, 'contractor_id' => (int)$snapParty->id, 'worker_id' => (int)$stand->admin->id, 'number' => 'DADATA-1',
        'status' => \skeeks\cms\models\CmsContract::STATUS_ACTIVE]);
    $draft = $stand->contract(['cms_company_id' => (int)$snapCompany->id, 'contractor_id' => (int)$snapParty->id, 'worker_id' => (int)$stand->admin->id, 'number' => 'DADATA-2']);
    $fixedBefore = \skeeks\cms\models\CmsContract::findOne((int)$fixed->id)->getPartyRequisites();
    [, $success] = $refresh($snapParty);
    $fixedAfter = \skeeks\cms\models\CmsContract::findOne((int)$fixed->id)->getPartyRequisites();
    $draftAfter = \skeeks\cms\models\CmsContract::findOne((int)$draft->id)->getPartyRequisites();
    $stand->check($success === true && $fresh($snapParty)->signer_name === 'Сидоров Сидор Сидорович' && $fixedAfter === $fixedBefore && trim((string)($fixedAfter['signer_name'] ?? '')) === ''
        && ($draftAfter['signer_name'] ?? null) === 'Сидоров Сидор Сидорович' && ($draftAfter['ogrn'] ?? null) === '1027792000000',
        'Д2-2в: снимок сторон закреплённого договора действием не меняется, черновик берёт заполненные реквизиты — как после ручной правки');

    // The right: an employee who may not edit the contractor is refused, nothing is asked and nothing is changed.
    $closedCompany = $stand->company('чужой клиент DaData');
    $closed = $stand->contractor(['name' => 'ООО «Чужой»', 'inn' => '7792000038', 'kpp' => ''], $closedCompany);
    $free = $stand->contractor(['name' => 'ООО «Ничей»', 'inn' => '7792000039', 'kpp' => '']);
    $dadata->answers['7792000038'] = $answer('7792000038');
    $dadata->answers['7792000039'] = $answer('7792000039');
    $access = \skeeks\cms\crm\CrmAccess::instance();
    $stand->actAs($stand->worker);
    $section = Yii::$app->user->can('cms/admin-company');
    $stand->check(!$access->canEditContractor((int)$stand->worker->id, $closed) && !Yii::$app->user->can(\skeeks\cms\rbac\CmsManager::PERMISSION_ROLE_ADMIN_ACCESS),
        'Д2-2в (условие проверки): сотрудник не администратор и не может править реквизиты чужого клиента');
    $dadata->calls = [];
    $before = $row($closed);
    $beforeOurs = $row($oursEmpty);
    [$code, $success, $message] = $refresh($closed);
    $stand->check($success !== true && $row($closed) === $before && $dadata->calls === [], 'Д2-2в: сотрудник без права на контрагента — отказ ('.$code.'), DaData не запрошена, запись не изменена');
    $closedController = Yii::$app->createController('cms/admin-cms-contractor')[0];
    $stand->check($button($closed) !== true && !$closedController->isRefreshDadataOffered($closed) && $closedController->isRefreshDadataOffered($free) === $section,
        'Д2-2в: сотруднику без права на контрагента кнопка не предлагается (а на доступного ему — предлагается)');
    [$code, $success] = $refresh($oursEmpty, 'cms/admin-cms-contractor-our');
    $stand->check($success !== true && $row($oursEmpty) === $beforeOurs && $dadata->calls === [], 'Д2-2в: наши реквизиты не администратору — отказ ('.$code.'), запись не изменена');
    if ($section) {
        [$code, $success, $message] = $refresh($free);
        $stand->check($success === true && $fresh($free)->signer_name === 'Сидоров Сидор Сидорович' && $button($free) === true,
            'Д2-2в: сотрудник с правом раздела и правом на контрагента заполняет его из DaData ('.$message.')');
    } else {
        echo "skip  у сотрудника нет права раздела «Компании»: успешное действие сотрудника не проверялось\n";
    }
    $stand->actAs($stand->admin);

    echo 'OK contractor-signer: '.$stand->checks." checks\n";
} catch (\Throwable $e) {
    echo get_class($e).': '.$e->getMessage().' ('.$e->getFile().':'.$e->getLine().")\n";
    $transaction->rollBack();
    exit(1);
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
