<?php
/**
 * Договоры (Д1-2): the contract of a service — `cms_deal.cms_contract_id`.
 *
 * - CmsDeal::validateContract(): a main contract of the same company (of the same person for a
 *   service without a company); a contract of another client or an appendix is refused; a
 *   service moved to another client loses the right to its contract;
 * - what an employee may choose (CmsDeal::availableContracts()): a contract he sees
 *   (CmsContractQuery::forManager()), someone else's draft is not offered; a hidden contract
 *   is refused without being named; a colleague can still edit a service linked by someone else;
 * - the control selections of services (CmsDealQuery::contractControl()) and of clients (the
 *   company filter «Есть услуги без договора», the count of acting contracts);
 * - a contract with services is not deleted; a contract removed from the table leaves the
 *   service without one (the foreign key).
 *
 * The stand database, rolled back.
 *
 * CONTRACT_DEAL_LINK_TEST=local php tests/contract-deal-link-stand.php
 */
if (getenv('CONTRACT_DEAL_LINK_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_DEAL_LINK_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';

use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\queries\CmsDealQuery;

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
try {
    $stand->check(CmsDeal::hasContractColumn(), 'cms_deal.cms_contract_id exists (migration m261210_120000)');
    $access = CrmAccess::instance();
    $admin = $stand->admin;
    $worker = $stand->worker;
    $typeId = (int)\skeeks\cms\models\CmsDealType::find()->select('id')->orderBy(['id' => SORT_ASC])->scalar();
    $today = CmsContract::today();
    $day = CmsContract::DAY;
    $now = time();

    $deal = static function (array $attributes) use ($typeId): CmsDeal {
        $model = new CmsDeal(['cms_deal_type_id' => $typeId, 'name' => 'Проверка договора услуги', 'is_active' => 1, 'description' => '']);
        $model->setAttributes($attributes, false);

        return $model;
    };
    $saved = static function (array $attributes) use ($deal): CmsDeal {
        $model = $deal($attributes);
        if (!$model->save()) {
            throw new RuntimeException('deal: '.json_encode($model->errors, JSON_UNESCAPED_UNICODE));
        }

        return CmsDeal::findOne((int)$model->id);
    };
    $error = static fn(CmsDeal $model): string => $model->validate() ? '' : (string)$model->getFirstError('cms_contract_id');

    // ---------------------------------------------------------------- the rule of the link
    $stand->actAs($admin);
    $A = $stand->company('услуги А');
    $B = $stand->company('услуги Б');
    $contractA = $stand->contract(['cms_company_id' => $A->id, 'number' => 'УСЛ-А', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day]);
    $contractB = $stand->contract(['cms_company_id' => $B->id, 'number' => 'УСЛ-Б', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day]);
    $appendix = $stand->contract(['parent_id' => $contractA->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => '1']);
    $personal = $stand->contract(['cms_user_id' => $worker->id, 'number' => 'УСЛ-ЛИЧНЫЙ', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day]);

    $linked = $saved(['cms_company_id' => $A->id, 'cms_contract_id' => $contractA->id]);
    $stand->check((int)$linked->cms_contract_id === (int)$contractA->id && $linked->contract && $linked->contract->number === 'УСЛ-А',
        'услуга компании А сохраняется с договором компании А');
    $stand->check(in_array((int)$linked->id, array_map('intval', $contractA->getDeals()->select('id')->column()), true), 'договор знает свои услуги (getDeals)');
    $stand->check($error($deal(['cms_company_id' => $A->id])) === '' && $error($deal(['cms_company_id' => $A->id, 'cms_contract_id' => ''])) === '',
        'услуга без договора допустима');
    $stand->check(mb_strpos($error($deal(['cms_company_id' => $A->id, 'cms_contract_id' => $contractB->id])), 'другим клиентом') !== false,
        'договор другой компании не выбирается');
    $stand->check(mb_strpos($error($deal(['cms_company_id' => $A->id, 'cms_contract_id' => $appendix->id])), 'основному договору') !== false,
        'приложение к договору не выбирается');
    $stand->check(mb_strpos($error($deal(['cms_company_id' => $A->id, 'cms_contract_id' => 999999999])), 'не найден') !== false, 'несуществующий договор не выбирается');
    $stand->check(mb_strpos($error($deal(['cms_user_id' => $worker->id, 'cms_contract_id' => $contractA->id])), 'другим клиентом') !== false,
        'личная услуга клиента: договор компании не выбирается');
    $stand->check($error($deal(['cms_user_id' => $worker->id, 'cms_contract_id' => $personal->id])) === '', 'личная услуга клиента: его личный договор выбирается');
    $stand->check(mb_strpos($error($deal(['cms_company_id' => $A->id, 'cms_user_id' => $worker->id, 'cms_contract_id' => $personal->id])), 'другим клиентом') !== false,
        'услуга компании с контактом: личный договор контакта не выбирается');

    $linked->cms_company_id = $B->id;
    $stand->check(mb_strpos($error($linked), 'другим клиентом') !== false, 'услуга с договором не переводится на другого клиента молча');
    $linked->cms_contract_id = $contractB->id;
    $stand->check($error($linked) === '', 'с договором нового клиента перевод услуги проходит правило договора');
    $linked->refresh();

    // ---------------------------------------------------------------- what an employee may choose
    $full = $stand->company('услуги: полный доступ');
    $own = $stand->company('услуги: свои сделки');
    $access->grantLink('company', (int)$full->id, (int)$worker->id, CrmAccess::LEVEL_FULL);
    $access->grantLink('company', (int)$own->id, (int)$worker->id, CrmAccess::LEVEL_DEAL);
    $access->resetMemo();
    $fullActive = $stand->contract(['cms_company_id' => $full->id, 'number' => 'ПОЛНЫЙ-ДЕЙСТВУЕТ', 'worker_id' => $admin->id, 'status' => CmsContract::STATUS_ACTIVE]);
    $fullDraft = $stand->contract(['cms_company_id' => $full->id, 'number' => 'ПОЛНЫЙ-ЧУЖОЙ-ЧЕРНОВИК', 'worker_id' => $admin->id]);
    $ownForeign = $stand->contract(['cms_company_id' => $own->id, 'number' => 'СВОИ-ЧУЖОЙ', 'worker_id' => $admin->id, 'status' => CmsContract::STATUS_ACTIVE]);
    $adminDeal = $saved(['cms_company_id' => $full->id, 'cms_contract_id' => $fullDraft->id, 'description' => 'связал администратор']);
    $stand->check((int)$adminDeal->cms_contract_id === (int)$fullDraft->id, 'администратор привязывает услугу к любому договору клиента, в том числе к чужому черновику');

    $stand->actAs($worker);
    $ownDraft = $stand->contract(['cms_company_id' => $full->id, 'number' => 'ПОЛНЫЙ-СВОЙ-ЧЕРНОВИК']);
    $choices = static fn(CmsDeal $model): array => array_map('intval', $model->availableContracts()->select(CmsContract::tableName().'.id')->column());
    $fullChoices = $choices($deal(['cms_company_id' => $full->id]));
    sort($fullChoices);
    $expected = [(int)$fullActive->id, (int)$ownDraft->id];
    sort($expected);
    $stand->check($fullChoices === $expected, 'сотрудник с полным доступом: действующий договор клиента и свой черновик, чужой черновик не предлагается');
    $stand->check($choices($deal(['cms_company_id' => $own->id])) === [], '«Свои сделки»: чужой договор клиента не предлагается');
    $stand->check($choices($deal([])) === [], 'пока клиент не выбран, договоров в списке нет');

    $hiddenError = $error($deal(['cms_company_id' => $own->id, 'cms_contract_id' => $ownForeign->id]));
    $stand->check(mb_strpos($hiddenError, 'недоступен') !== false && mb_strpos($hiddenError, 'СВОИ-ЧУЖОЙ') === false, 'скрытый договор не выбирается и не называется в ошибке');
    $stand->check(mb_strpos($error($deal(['cms_company_id' => $full->id, 'cms_contract_id' => $fullDraft->id])), 'недоступен') !== false, 'чужой черновик не выбирается');
    $stand->check($error($deal(['cms_company_id' => $full->id, 'cms_contract_id' => $fullActive->id])) === ''
        && $error($deal(['cms_company_id' => $full->id, 'cms_contract_id' => $ownDraft->id])) === '', 'видимый договор и свой черновик выбираются');

    // A colleague edits a service linked by the administrator to a draft he may not choose: the link stays valid.
    $colleague = CmsDeal::findOne((int)$adminDeal->id);
    $colleague->description = 'правит коллега';
    $stand->check($colleague->save() && (int)CmsDeal::findOne((int)$adminDeal->id)->cms_contract_id === (int)$fullDraft->id,
        'коллега правит услугу, привязанную другим: связь с договором не мешает и остаётся');
    $stand->check(in_array((int)$fullDraft->id, $choices($colleague), true), 'уже привязанный договор остаётся в списке выбора этой услуги');
    $colleague->cms_contract_id = $fullActive->id;
    $stand->check($colleague->save(), 'коллега меняет договор услуги на доступный ему');
    $colleague->cms_contract_id = $fullDraft->id;
    $stand->check(mb_strpos($error($colleague), 'недоступен') !== false, 'вернуть чужой черновик после смены нельзя');

    // ---------------------------------------------------------------- control selections
    $stand->actAs($admin);
    $C = $stand->company('контроль услуг');
    $expired = $stand->contract(['cms_company_id' => $C->id, 'number' => 'КОНТРОЛЬ-ИСТЁК', 'status' => CmsContract::STATUS_ACTIVE,
        'start_at' => $today - 400 * $day, 'end_at' => $today - 2 * $day]);
    $terminated = $stand->contract(['cms_company_id' => $C->id, 'number' => 'КОНТРОЛЬ-РАСТОРГНУТ', 'status' => CmsContract::STATUS_ACTIVE]);
    \skeeks\cms\contract\ContractService::instance()->terminate($terminated, $today, 'проверка');
    $acting = $stand->contract(['cms_company_id' => $C->id, 'number' => 'КОНТРОЛЬ-ДЕЙСТВУЕТ', 'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $today - 30 * $day]);
    $draftC = $stand->contract(['cms_company_id' => $C->id, 'number' => 'КОНТРОЛЬ-ЧЕРНОВИК']);

    $deals = [
        'active_none' => $saved(['cms_company_id' => $C->id]),
        'future_end_none' => $saved(['cms_company_id' => $C->id, 'end_at' => $now + 30 * $day]),
        'off_none' => $saved(['cms_company_id' => $C->id, 'is_active' => 0]),
        'ended_none' => $saved(['cms_company_id' => $C->id, 'end_at' => $now - 5 * $day]),
        'active_acting' => $saved(['cms_company_id' => $C->id, 'cms_contract_id' => $acting->id]),
        'active_draft' => $saved(['cms_company_id' => $C->id, 'cms_contract_id' => $draftC->id]),
        'active_expired' => $saved(['cms_company_id' => $C->id, 'cms_contract_id' => $expired->id]),
        'active_terminated' => $saved(['cms_company_id' => $C->id, 'cms_contract_id' => $terminated->id]),
        'off_expired' => $saved(['cms_company_id' => $C->id, 'cms_contract_id' => $expired->id, 'is_active' => 0]),
    ];
    $ids = array_map(static fn(CmsDeal $model) => (int)$model->id, $deals);
    $select = static function (string $control) use ($ids): array {
        $found = array_map('intval', CmsDeal::find()->contractControl($control)->andWhere([CmsDeal::tableName().'.id' => array_values($ids)])
            ->select(CmsDeal::tableName().'.id')->column());
        $keys = array_keys(array_intersect($ids, $found));
        sort($keys);

        return $keys;
    };
    $stand->check($select(CmsDealQuery::CONTRACT_NONE) === ['active_none', 'ended_none', 'future_end_none', 'off_none'], '«Без договора»: все услуги без договора');
    $stand->check($select(CmsDealQuery::CONTRACT_ACTIVE_NONE) === ['active_none', 'future_end_none'], '«Действующие без договора»: выключенные и закончившиеся не попадают');
    $stand->check($select(CmsDealQuery::CONTRACT_ENDED) === ['active_expired', 'active_terminated'],
        '«Договор истёк или расторгнут»: действующие услуги с истёкшим или расторгнутым договором; черновик и действующий — нет');
    $stand->check($select(CmsDealQuery::CONTRACT_HAS) === ['active_acting', 'active_draft', 'active_expired', 'active_terminated', 'off_expired'], '«С договором»');
    $stand->check($select('unknown') === [], 'неизвестная выборка ничего не показывает');

    // The lists of clients: the same selection as a correlated EXISTS, the number of acting main contracts.
    $companyHas = static fn($company) => \skeeks\cms\models\CmsCompany::find()->andWhere([\skeeks\cms\models\CmsCompany::tableName().'.id' => (int)$company->id])
        ->andWhere(['exists', CmsDeal::find()->forManager()->contractControl(CmsDealQuery::CONTRACT_ACTIVE_NONE)->select([CmsDeal::tableName().'.id'])
            ->andWhere([CmsDeal::tableName().'.cms_company_id' => new \yii\db\Expression(\skeeks\cms\models\CmsCompany::tableName().'.id')])])->exists();
    $stand->check($companyHas($C) && !$companyHas($B), 'компании: «Есть услуги без договора» находит компанию с такой услугой и не находит без неё');
    $countActing = static fn($company) => (int)CmsContract::find()->forManager()->main()->state(CmsContract::STATE_ACTIVE)->andWhere(['cms_company_id' => (int)$company->id])->count();
    $stand->check($countActing($C) === 1 && $countActing($A) === 1, 'компании: «Договоры» считает действующие основные (истёкший, расторгнутый, черновик и приложение не в счёт)');

    // ---------------------------------------------------------------- delete
    $stand->check($draftC->deleteError() === 'По договору оказываются услуги.', 'черновик с услугой не удаляется');
    $free = $stand->contract(['cms_company_id' => $C->id, 'number' => 'КОНТРОЛЬ-СВОБОДНЫЙ']);
    $freeDeal = $saved(['cms_company_id' => $C->id, 'cms_contract_id' => $free->id]);
    $db->createCommand()->delete(CmsContract::tableName(), ['id' => (int)$free->id])->execute();
    $stand->check(CmsDeal::findOne((int)$freeDeal->id)->cms_contract_id === null, 'договор убран из таблицы: услуга остаётся без договора (внешний ключ)');

    // The change of the contract is in the feed of the service by the id: the feed is read by employees who may not see the contract.
    $log = \skeeks\cms\models\CmsLog::find()->andWhere(['model_code' => $colleague->skeeksModelCode, 'model_id' => (int)$adminDeal->id])
        ->orderBy(['id' => SORT_DESC])->limit(5)->all();
    $texts = json_encode(array_map(static fn($row) => [$row->comment, $row->data], $log), JSON_UNESCAPED_UNICODE);
    // Д1-14: neither the number nor the id — the change is told as a fact.
    $stand->check(mb_strpos($texts, '"contract"') !== false && mb_strpos($texts, 'указан') !== false && mb_strpos($texts, 'cms_contract_id') === false
        && !preg_match('~"(value|old_value)":"?'.(int)$fullActive->id.'(?!\d)~', $texts) && mb_strpos($texts, 'ПОЛНЫЙ-') === false,
        'смена договора услуги записана в её ленту фактом — без номера и без id договора');
    // Entries written before: the migration turns the id into the same fact and takes the related contracts out of
    // the journal of a contract.
    $oldDeal = new \skeeks\cms\models\CmsLog(['log_type' => \skeeks\cms\models\CmsLog::LOG_TYPE_UPDATE, 'model_code' => $colleague->skeeksModelCode, 'model_id' => (int)$adminDeal->id]);
    $oldDeal->data = ['name' => ['name' => 'Название', 'value' => 'новое', 'as_text' => 'новое', 'old_value' => 'старое', 'old_as_text' => 'старое'],
        'cms_contract_id' => ['name' => 'Договор', 'value' => 987654321, 'as_text' => 987654321, 'old_value' => 987654320, 'old_as_text' => 987654320]];
    $oldDeal->save(false);
    $oldContract = new \skeeks\cms\models\CmsLog(['log_type' => \skeeks\cms\models\CmsLog::LOG_TYPE_UPDATE, 'model_code' => $fullActive->skeeksModelCode, 'model_id' => (int)$fullActive->id]);
    $oldContract->data = ['subject' => ['name' => 'Предмет', 'value' => 'новый', 'as_text' => 'новый', 'old_value' => '', 'old_as_text' => ''],
        'replaces_contract_id' => ['name' => 'Заменяет договор', 'value' => 987654322, 'as_text' => 987654322, 'old_value' => null, 'old_as_text' => null],
        'parent_id' => ['name' => 'Основной договор', 'value' => 987654323, 'as_text' => 987654323, 'old_value' => null, 'old_as_text' => null]];
    $oldContract->save(false);
    require_once Yii::getAlias('@skeeks/cms/migrations/m261211_200000__update_cms_log__contract_ids.php');
    $idsMigration = new m261211_200000__update_cms_log__contract_ids(['db' => Yii::$app->db, 'compact' => true]);
    $idsMigration->safeUp();
    $idsMigration->safeUp();
    $dealData = \skeeks\cms\models\CmsLog::findOne((int)$oldDeal->id)->data;
    $contractData = \skeeks\cms\models\CmsLog::findOne((int)$oldContract->id)->data;
    $stand->check(!isset($dealData['cms_contract_id']) && $dealData['contract']['value'] === 'указан другой' && $dealData['contract']['old_value'] === 'указан'
        && $dealData['name']['old_value'] === 'старое' && mb_strpos(json_encode($dealData), '98765432') === false,
        'Д1-14: миграция — накопленная запись ленты услуги хранит факт смены договора без id, остальные поля на месте');
    $stand->check(!isset($contractData['replaces_contract_id']) && !isset($contractData['parent_id']) && $contractData['subject']['value'] === 'новый'
        && mb_strpos(json_encode($contractData), '98765432') === false, 'Д1-14: миграция — из прежних записей журнала договора убраны основной и заменяемый договор (повтор ничего не меняет)');
    $stand->check(in_array('cms_contract_id', (new CmsDeal())->gridAutoColumnsExcluded(), true) && (new CmsContract())->gridAutoColumnsExcluded() === array_merge(['parent_id', 'replaces_contract_id'], CmsContract::generationAttributes()),
        'Д1-14: id договора услуги и связанные договоры не становятся автоматическими колонками списка (Д2-2: и служебные поля генерации по шаблону)');
} finally {
    $transaction->rollBack();
}
echo 'OK contract-deal-link-stand ('.$stand->checks." checks)\n";
