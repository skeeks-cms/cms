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
    $stand->check(CmsContract::contractorSnapshotFields() === ['type', 'name', 'full_name', 'inn', 'kpp', 'ogrn', 'registration_date', 'address', 'mailing_postcode'],
        'набор полей снимка — как у документов');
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
