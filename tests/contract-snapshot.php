<?php
/**
 * Договоры (Д1-1): the snapshot of the requisites (traits\ContractorSnapshotTrait) is written at
 * the first sending or signature and does not change when the contractor is edited afterwards;
 * before it the contract shows the live contractor; «Вернуть в работу» drops it and the next
 * mark fixes the current requisites. The stand database, rolled back.
 *
 * CONTRACT_SNAPSHOT_TEST=local php tests/contract-snapshot.php
 */
if (getenv('CONTRACT_SNAPSHOT_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_SNAPSHOT_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';

use skeeks\cms\contract\ContractService;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractor;

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
try {
    $stand->actAs($stand->admin);
    $service = ContractService::instance();
    $company = $stand->company('снимок');
    $our = $stand->contractor(['is_our' => 1, 'name' => 'ООО «Мы до»', 'full_name' => 'Общество «Мы до»', 'inn' => '7791000001', 'kpp' => '770001001']);
    $party = $stand->contractor(['name' => 'ООО «Клиент до»', 'full_name' => 'Общество «Клиент до»', 'inn' => '7791000002', 'address' => 'Старый адрес'], $company);
    $contract = $stand->contract(['cms_company_id' => $company->id, 'our_contractor_id' => $our->id, 'contractor_id' => $party->id, 'number' => 'СНИМОК-1']);

    // The set of fields is the one of ShopDocument::fillContractorSnapshot().
    $baseFields = ['type', 'name', 'full_name', 'inn', 'kpp', 'ogrn', 'registration_date', 'address', 'mailing_postcode'];
    $signerFields = ['signer_name', 'signer_name_genitive', 'signer_position', 'signer_position_genitive', 'signer_basis', 'doc_emails'];
    $stand->check(array_slice(CmsContract::contractorSnapshotFields(), 0, count($baseFields)) === $baseFields, 'набор реквизитов снимка — как у документов');
    // Д2-1: the signer and the e-mails for documents are fixed with the rest (the columns of m261213_100000).
    // Д2-2а: the gender of the signer is one more field of the same snapshot (the columns of m261213_160000).
    $stand->check(CmsContract::contractorSnapshotHasSigner() && CmsContract::contractorSnapshotSignerBaseFields() === $signerFields
        && CmsContract::contractorSnapshotFields() === array_merge($baseFields, $signerFields, ['signer_gender'])
        && CmsContract::contractorSnapshotSignerFields() === array_merge($signerFields, ['signer_gender']), 'Д2-1: снимок дополнен подписантом и почтами для документов');
    $stand->check(CmsContract::contractorSnapshotHasSignerGender() && $contract->hasAttribute('contractor_signer_gender') && $contract->hasAttribute('our_contractor_signer_gender'),
        'Д2-2а: снимок дополнен родом подписанта обеих сторон');
    foreach ([CmsContract::SNAPSHOT_OUR, CmsContract::SNAPSHOT_PARTY] as $prefix) {
        foreach (CmsContract::contractorSnapshotAttributes($prefix) as $attribute) {
            if (!$contract->hasAttribute($attribute)) {
                throw new RuntimeException('no column '.$attribute);
            }
        }
    }
    $stand->check(true, 'у договора есть колонки снимка обеих сторон');

    // Before a mark: no snapshot, the live contractor is shown.
    $stand->check(!$contract->snapshot_at && !$contract->hasContractorSnapshot(CmsContract::SNAPSHOT_PARTY)
        && $contract->partyRequisites['name'] === 'ООО «Клиент до»' && $contract->partyRequisites['is_snapshot'] === false,
        'до отправки снимка нет: показываются живые реквизиты');
    $party->name = 'ООО «Клиент черновик»';
    $party->save(false);
    $contract = CmsContract::findOne($contract->id);
    $stand->check($contract->partyRequisites['name'] === 'ООО «Клиент черновик»', 'черновик следует за правкой контрагента');

    // The first mark fixes both sides.
    $service->signOur($contract, strtotime('today'));
    $contract = CmsContract::findOne($contract->id);
    $stand->check($contract->snapshot_at && $contract->contractor_name === 'ООО «Клиент черновик»' && $contract->contractor_inn === '7791000002'
        && $contract->contractor_address === 'Старый адрес' && $contract->contractor_type === CmsContractor::TYPE_LEGAL
        && $contract->contractor_full_name === 'Общество «Клиент до»'
        && $contract->our_contractor_name === 'ООО «Мы до»' && $contract->our_contractor_kpp === '770001001',
        'первая подпись фиксирует реквизиты обеих сторон');

    // The contractor changes: the contract keeps what was fixed.
    foreach ([[$party, ['name' => 'ООО «Клиент после»', 'full_name' => 'Общество «Клиент после»', 'inn' => '7799999999', 'address' => 'Новый адрес']],
                 [$our, ['name' => 'ООО «Мы после»', 'kpp' => '779999999']]] as [$contractor, $changes]) {
        $contractor->setAttributes($changes, false);
        $contractor->save(false);
    }
    $contract = CmsContract::findOne($contract->id);
    $requisites = $contract->partyRequisites;
    $stand->check($requisites['is_snapshot'] === true && $requisites['name'] === 'ООО «Клиент черновик»' && $requisites['inn'] === '7791000002'
        && $requisites['address'] === 'Старый адрес' && $contract->ourRequisites['name'] === 'ООО «Мы до»' && $contract->ourRequisites['kpp'] === '770001001',
        'после правки контрагентов договор показывает зафиксированные реквизиты');
    $stand->check($contract->contractor->name === 'ООО «Клиент после»', 'сам контрагент изменён');

    // Later marks and an ordinary edit do not rewrite the snapshot.
    $snapshotAt = (int)$contract->snapshot_at;
    $service->markSent($contract, ['sent_at' => strtotime('today'), 'method' => 'paper', 'files' => [$stand->token('sent.pdf')]]);
    $service->signParty($contract, strtotime('today'), [$stand->token('signed.pdf')]);
    $contract = CmsContract::findOne($contract->id);
    $contract->comment = 'правка комментария';
    $stand->check($contract->save(), 'обычная правка договора сохраняется');
    $contract = CmsContract::findOne($contract->id);
    $stand->check((int)$contract->snapshot_at === $snapshotAt && $contract->contractor_name === 'ООО «Клиент черновик»' && $contract->status === CmsContract::STATUS_ACTIVE,
        'отправка, вторая подпись и правка снимок не переписывают');

    // The sides are frozen with the snapshot.
    $second = $stand->contractor(['name' => 'ООО «Другой»'], $company);
    $contract->contractor_id = $second->id;
    $stand->check(!$contract->validate() && $contract->hasErrors('contractor_id'), 'после фиксации контрагента стороны не сменить');
    $contract = CmsContract::findOne($contract->id);

    // «Вернуть в работу»: the snapshot goes, the next mark fixes the current requisites.
    $service->reopen($contract);
    $contract = CmsContract::findOne($contract->id);
    $stand->check(!$contract->snapshot_at && !$contract->hasContractorSnapshot(CmsContract::SNAPSHOT_OUR)
        && $contract->partyRequisites['name'] === 'ООО «Клиент после»', 'возврат в работу снимает снимок: снова живые реквизиты');
    $service->signOur($contract, strtotime('today'));
    $contract = CmsContract::findOne($contract->id);
    $stand->check($contract->contractor_name === 'ООО «Клиент после»' && $contract->contractor_inn === '7799999999' && $contract->our_contractor_name === 'ООО «Мы после»',
        'новая отметка фиксирует актуальные реквизиты');

    // The trait itself: a person has no full name of an organisation; an empty value is null.
    $person = $stand->contractor(['contractor_type' => CmsContractor::TYPE_INDIVIDUAL, 'name' => null, 'full_name' => null,
        'last_name' => 'Иванов', 'first_name' => 'Иван', 'patronymic' => 'Иванович', 'kpp' => '', 'ogrn' => '']);
    $values = CmsContract::contractorSnapshotValues($person);
    $stand->check($values['name'] === $values['full_name'] && mb_strpos($values['name'], 'Иванов') !== false, 'ИП: полное название — как краткое ('.$values['name'].')');
    $probe = new CmsContract();
    $probe->fillContractorSnapshot(CmsContract::SNAPSHOT_PARTY, $person);
    $stand->check($probe->contractor_kpp === null && $probe->hasContractorSnapshot(CmsContract::SNAPSHOT_PARTY), 'пустые реквизиты в снимке — null');
    $probe->fillContractorSnapshot(CmsContract::SNAPSHOT_OUR, null);
    $stand->check(!$probe->hasContractorSnapshot(CmsContract::SNAPSHOT_OUR), 'без контрагента снимок не пишется');

    // Д2-1. The signer of both sides and the e-mails for documents in the snapshot.
    $signerOur = $stand->contractor(['is_our' => 1, 'name' => 'ООО «Мы с подписантом»', 'inn' => '7791000011', 'signer_name' => 'Петров Пётр Петрович',
        'signer_name_genitive' => 'Петрова Петра Петровича', 'signer_position' => 'Директор', 'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава',
        'doc_emails' => "docs@our.test\nbuh@our.test"]);
    $signerParty = $stand->contractor(['name' => 'ООО «Клиент с подписантом»', 'inn' => '7791000012', 'signer_name' => 'Иванов Иван Иванович',
        'signer_name_genitive' => 'Иванова Ивана Ивановича', 'signer_position' => 'Генеральный директор', 'signer_position_genitive' => 'генерального директора',
        'signer_basis' => 'доверенности № 5 от 01.02.2026', 'doc_emails' => 'docs@client.test'], $company);
    $signed = $stand->contract(['cms_company_id' => $company->id, 'our_contractor_id' => $signerOur->id, 'contractor_id' => $signerParty->id, 'number' => 'СНИМОК-ПОДПИСАНТ']);
    $stand->check($signed->partyRequisites['is_snapshot'] === false && $signed->partyRequisites['signer_name'] === 'Иванов Иван Иванович'
        && $signed->ourRequisites['doc_emails'] === "docs@our.test\nbuh@our.test", 'Д2-1: до фиксации подписант и почты читаются у живого контрагента');
    $service->markSent($signed, ['sent_at' => strtotime('today'), 'method' => 'edo', 'edo_operator' => 'diadoc']);
    $signed = CmsContract::findOne($signed->id);
    $stand->check($signed->snapshot_at && $signed->contractor_signer_name === 'Иванов Иван Иванович' && $signed->contractor_signer_name_genitive === 'Иванова Ивана Ивановича'
        && $signed->contractor_signer_position === 'Генеральный директор' && $signed->contractor_signer_position_genitive === 'генерального директора'
        && $signed->contractor_signer_basis === 'доверенности № 5 от 01.02.2026' && $signed->contractor_doc_emails === 'docs@client.test'
        && $signed->our_contractor_signer_name === 'Петров Пётр Петрович' && $signed->our_contractor_signer_name_genitive === 'Петрова Петра Петровича'
        && $signed->our_contractor_signer_position_genitive === 'директора' && $signed->our_contractor_signer_basis === 'Устава'
        && $signed->our_contractor_doc_emails === "docs@our.test\nbuh@our.test",
        'Д2-1: отправка фиксирует подписанта обеих сторон и почты для документов вместе с остальными реквизитами');
    foreach ([[$signerParty, ['signer_name' => 'Сидоров Сидор Сидорович', 'signer_name_genitive' => 'Сидорова Сидора Сидоровича', 'doc_emails' => 'new@client.test']],
                 [$signerOur, ['signer_position' => 'Управляющий', 'doc_emails' => null]]] as [$contractor, $changes]) {
        $contractor->setAttributes($changes, false);
        $contractor->save(false);
    }
    $signed = CmsContract::findOne($signed->id);
    $stand->check($signed->partyRequisites['is_snapshot'] === true && $signed->partyRequisites['signer_name'] === 'Иванов Иван Иванович'
        && $signed->partyRequisites['signer_name_genitive'] === 'Иванова Ивана Ивановича' && $signed->partyRequisites['doc_emails'] === 'docs@client.test'
        && $signed->ourRequisites['signer_position'] === 'Директор' && $signed->ourRequisites['doc_emails'] === "docs@our.test\nbuh@our.test"
        && $signed->contractor->signer_name === 'Сидоров Сидор Сидорович',
        'Д2-1: после смены подписанта и почт у контрагентов договор показывает зафиксированные');
    $stand->check(!array_diff(CmsContract::contractorSnapshotAttributes(CmsContract::SNAPSHOT_PARTY), CmsContract::serviceAttributes())
        && in_array('contractor_signer_name', CmsContract::serviceAttributes(), true) && !$signed->isAttributeSafe('contractor_signer_name')
        && !$signed->isAttributeSafe('our_contractor_doc_emails'), 'Д2-1: поля снимка подписанта пишет только служба: из запроса они не заполняются');
    // A snapshot written before the step: the requisites are fixed, the signer columns are empty — read as before.
    $older = $stand->contract(['cms_company_id' => $company->id, 'our_contractor_id' => $signerOur->id, 'contractor_id' => $signerParty->id, 'number' => 'СНИМОК-ПРЕЖНИЙ']);
    $service->signOur($older, strtotime('today'));
    $db->createCommand()->update(CmsContract::tableName(), array_fill_keys(array_merge(
        array_map(static fn($field) => 'contractor_'.$field, $signerFields), array_map(static fn($field) => 'our_contractor_'.$field, $signerFields)), null), ['id' => $older->id])->execute();
    $older = CmsContract::findOne($older->id);
    $stand->check($older->partyRequisites['is_snapshot'] === true && $older->partyRequisites['name'] === 'ООО «Клиент с подписантом»' && $older->partyRequisites['inn'] === '7791000012'
        && $older->partyRequisites['signer_name'] === null && $older->partyRequisites['doc_emails'] === null && $older->requisitesError() === null,
        'Д2-1: прежний снимок (без подписанта) читается как раньше: реквизиты зафиксированы, подписант пуст и у живого контрагента не подсматривается');
    $service->signParty($older, strtotime('today'), [$stand->token('older-both.pdf')]);
    $stand->check(CmsContract::findOne($older->id)->status === CmsContract::STATUS_ACTIVE, 'Д2-1: отметки Д1 подписанта не требуют — договор с прежним снимком подписывается');
    // «Вернуть в работу» clears the signer of the snapshot with the rest.
    $service->signOur(CmsContract::findOne($signed->id), strtotime('today'));
    $service->signParty(CmsContract::findOne($signed->id), strtotime('today'), [$stand->token('signer-both.pdf')]);
    $stand->check(CmsContract::findOne($signed->id)->status === CmsContract::STATUS_ACTIVE && CmsContract::findOne($signed->id)->contractor_signer_name === 'Иванов Иван Иванович',
        'Д2-1: подписи снимок подписанта не переписывают');
    $service->reopen(CmsContract::findOne($signed->id));
    $reopened = CmsContract::findOne($signed->id);
    $stand->check(!$reopened->snapshot_at && $reopened->contractor_signer_name === null && $reopened->our_contractor_doc_emails === null
        && $reopened->partyRequisites['signer_name'] === 'Сидоров Сидор Сидорович', 'Д2-1: возврат в работу снимает и подписанта снимка: снова живые данные');
    // Д2-2а. The gender of the signer in the snapshot, and the return to work of a sent contract nobody signed.
    $tags = \skeeks\cms\contract\template\ContractTags::class;
    $genderParty = $stand->contractor(['name' => 'ООО «Клиент с директором»', 'inn' => '7791000021', 'signer_name' => 'Орлова Анна Викторовна',
        'signer_name_genitive' => 'Орловой Анны Викторовны', 'signer_position' => 'Директор', 'signer_position_genitive' => 'директора', 'signer_basis' => 'Устава',
        'signer_gender' => CmsContractor::SIGNER_GENDER_FEMALE], $company);
    $gendered = $stand->contract(['cms_company_id' => $company->id, 'our_contractor_id' => $signerOur->id, 'contractor_id' => $genderParty->id, 'number' => 'СНИМОК-РОД']);
    $stand->check($gendered->partyRequisites['is_snapshot'] === false && $gendered->partyRequisites['signer_gender'] === 'female' && $gendered->ourRequisites['signer_gender'] === null
        && $tags::values($gendered)['party.acting'] === 'действующей', 'Д2-2а: до фиксации род подписанта читается у живого контрагента');
    $service->markSent($gendered, ['sent_at' => strtotime('today'), 'method' => 'email']);
    $gendered = CmsContract::findOne($gendered->id);
    $stand->check($gendered->snapshot_at && $gendered->contractor_signer_gender === 'female' && $gendered->our_contractor_signer_gender === null,
        'Д2-2а: отправка фиксирует род подписанта обеих сторон вместе с остальными реквизитами');
    $genderParty->signer_gender = CmsContractor::SIGNER_GENDER_MALE;
    $genderParty->save(false);
    $signerOur->signer_gender = CmsContractor::SIGNER_GENDER_FEMALE;
    $signerOur->save(false);
    $gendered = CmsContract::findOne($gendered->id);
    $values = $tags::values($gendered);
    $stand->check($gendered->partyRequisites['signer_gender'] === 'female' && $values['party.acting'] === 'действующей' && $values['our.acting'] === 'действующего'
        && mb_strpos($values['party.intro'], 'Орловой Анны Викторовны, действующей на основании Устава') !== false,
        'Д2-2а: после смены рода у контрагентов договор показывает зафиксированный род (и «не указан» нашей стороны)');
    $stand->check(in_array('contractor_signer_gender', CmsContract::serviceAttributes(), true) && in_array('our_contractor_signer_gender', CmsContract::serviceAttributes(), true)
        && !$gendered->isAttributeSafe('contractor_signer_gender'), 'Д2-2а: род в снимке пишет только служба: из запроса он не заполняется');
    // A snapshot written before the field: the gender is empty — «не указан», the live contractor is not peeked at.
    $genderParty->signer_gender = CmsContractor::SIGNER_GENDER_FEMALE;
    $genderParty->save(false);
    $db->createCommand()->update(CmsContract::tableName(), ['contractor_signer_gender' => null], ['id' => $gendered->id])->execute();
    $before = CmsContract::findOne($gendered->id);
    $stand->check($before->partyRequisites['is_snapshot'] === true && $before->partyRequisites['signer_gender'] === null && $before->partyRequisites['signer_name'] === 'Орлова Анна Викторовна'
        && $tags::values($before)['party.acting'] === 'действующего' && $before->requisitesError() === null,
        'Д2-2а: прежний снимок (без рода) читается как раньше: род «не указан» — «действующего», у живого контрагента не подсматривается');
    // Sent, nobody signed: «Вернуть в работу» recalls the sending and clears the snapshot with the gender.
    $service->reopen(CmsContract::findOne($gendered->id));
    $recalled = CmsContract::findOne($gendered->id);
    $stand->check($recalled->status === CmsContract::STATUS_DRAFT && !$recalled->snapshot_at && !$recalled->sent_at && $recalled->contractor_signer_gender === null
        && $recalled->contractor_signer_name === null && $recalled->partyRequisites['is_snapshot'] === false && $recalled->partyRequisites['signer_gender'] === 'female'
        && $tags::values($recalled)['our.acting'] === 'действующей',
        'Д2-2а: возврат в работу отправленного договора без подписей снимает снимок с родом: снова живые данные обеих сторон');
    $service->markSent($recalled, ['sent_at' => strtotime('today'), 'method' => 'email']);
    $again = CmsContract::findOne($gendered->id);
    $stand->check($again->snapshot_at && $again->contractor_signer_gender === 'female' && $again->our_contractor_signer_gender === 'female',
        'Д2-2а: новая отправка после возврата фиксирует актуальный род подписантов');

    // A contractor without a signer: the snapshot keeps nulls, nothing is required by the marks of Д1.
    $plainParty = $stand->contractor(['name' => 'ООО «Без подписанта»', 'inn' => '7791000013'], $company);
    $plain = $stand->contract(['cms_company_id' => $company->id, 'our_contractor_id' => $our->id, 'contractor_id' => $plainParty->id, 'number' => 'СНИМОК-БЕЗ']);
    $service->signOur($plain, strtotime('today'));
    $plain = CmsContract::findOne($plain->id);
    $stand->check($plain->signed_our_at && $plain->contractor_signer_name === null && $plain->contractor_doc_emails === null && $plain->contractor_name === 'ООО «Без подписанта»',
        'Д2-1: у контрагента без подписанта отметка ставится, в снимке подписант пуст');

    echo 'OK contract-snapshot: '.$stand->checks." checks\n";
} catch (\Throwable $e) {
    echo get_class($e).': '.$e->getMessage().' ('.$e->getFile().':'.$e->getLine().")\n";
    $transaction->rollBack();
    exit(1);
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
