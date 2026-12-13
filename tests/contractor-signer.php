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
