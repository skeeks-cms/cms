<?php
/**
 * Договоры (Д1-1): who sees a contract — CmsContractQuery::forManager() by the levels of the
 * access to a client (owner's decision 10.12.2026, as services and bills): the client seen in
 * full — all its contracts; «Свои сделки» — only «свои» (created by him or he is the
 * responsible); no link — nothing; an administrator — everything. The explicit user goes all
 * the way down. The card of a hidden contract is 404, a contract cannot be created for a hidden
 * client or attached to a hidden contract, and only its author or an administrator deletes it.
 * The stand database, rolled back.
 *
 * Not here: choosing a contract in a service (contract-deal-link-stand.php); the walk of the site by HTTP is in
 * crm-leak-audit.php.
 *
 * CONTRACT_ACCESS_STAND_TEST=local php tests/contract-access-stand.php
 */
if (getenv('CONTRACT_ACCESS_STAND_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_ACCESS_STAND_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';

use skeeks\cms\contract\ContractService;
use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\CmsContract;

$db = Yii::$app->db;
$transaction = $db->beginTransaction();
try {
    $access = CrmAccess::instance();
    $admin = $stand->admin;
    $worker = $stand->worker;
    $stand->check($admin && $worker && $access->isAdmin($admin) && !$access->isAdmin($worker), 'the stand has an administrator and an ordinary employee');

    // Clients of the administrator: «полный доступ», «Свои сделки» and no link for the employee.
    $stand->actAs($admin);
    $full = $stand->company('полный доступ');
    $deal = $stand->company('свои сделки');
    $hidden = $stand->company('без доступа');
    $access->grantLink('company', (int)$full->id, (int)$worker->id, CrmAccess::LEVEL_FULL);
    $access->grantLink('company', (int)$deal->id, (int)$worker->id, CrmAccess::LEVEL_DEAL);
    $access->resetMemo();

    $contract = static fn($company, array $more = []) => $stand->contract(['cms_company_id' => $company->id, 'number' => 'ДОСТУП-'.$company->id.'-'.count($more)] + $more);
    $fullForeign = $contract($full, ['worker_id' => $admin->id]);
    $dealForeign = $contract($deal, ['worker_id' => $admin->id]);
    $dealResponsible = $contract($deal, ['worker_id' => $worker->id, 'comment' => 'ответственный — сотрудник']);
    $hiddenForeign = $contract($hidden, ['worker_id' => $admin->id]);
    $hiddenResponsible = $contract($hidden, ['worker_id' => $worker->id, 'comment' => 'ответственный — сотрудник']);
    $appendix = $stand->contract(['parent_id' => $fullForeign->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => '1']);

    $stand->actAs($worker);
    $dealOwn = $contract($deal, ['comment' => 'создал сотрудник', 'subject' => 'свой']);
    $stand->check((int)$dealOwn->created_by === (int)$worker->id && (int)$dealOwn->worker_id === (int)$worker->id, 'новый договор: автор и ответственный — создавший сотрудник');

    $all = [$fullForeign, $dealForeign, $dealResponsible, $hiddenForeign, $hiddenResponsible, $appendix, $dealOwn];
    $allIds = array_map(static fn($model) => (int)$model->id, $all);
    $seen = static function (?\skeeks\cms\models\User $user) use ($allIds): array {
        $ids = array_map('intval', CmsContract::find()->forManager($user)->andWhere([CmsContract::tableName().'.id' => $allIds])
            ->select(CmsContract::tableName().'.id')->orderBy([CmsContract::tableName().'.id' => SORT_ASC])->column());

        return $ids;
    };
    $ids = static function (array $models): array {
        $ids = array_map(static fn($model) => (int)$model->id, $models);
        sort($ids);

        return $ids;
    };

    // 1. The scope by levels.
    $expected = $ids([$fullForeign, $appendix, $dealResponsible, $dealOwn, $hiddenResponsible]);
    $stand->check($seen(null) === $expected, 'сотрудник: все договоры клиента с полным доступом, «свои» у остальных ('.implode(',', $seen(null)).')');
    $stand->check(!in_array((int)$dealForeign->id, $seen(null), true), '«Свои сделки»: чужой договор клиента скрыт');
    $stand->check(!in_array((int)$hiddenForeign->id, $seen(null), true), 'клиент без доступа: чужой договор скрыт');
    $stand->check(in_array((int)$hiddenResponsible->id, $seen(null), true), 'ответственный видит свой договор даже без связи с клиентом');
    $stand->actAs($admin);
    $stand->check($seen(null) === $ids($all), 'администратор видит все договоры');
    $stand->check($seen($worker) === $expected, 'явный сотрудник: то же множество, что видит он сам (не текущий администратор)');
    $stand->check($seen($admin) === $ids($all), 'явный администратор: все');
    $total = (int)CmsContract::find()->forManager($worker)->andWhere([CmsContract::tableName().'.id' => $allIds])->count();
    $stand->check($total === count($expected), 'число строк равно числу записей: область не размножает договоры');

    // 2. The card: a hidden contract is 404, a visible one opens.
    $stand->actAs($worker);
    $open = static function (int $id): string {
        Yii::$app->request->setQueryParams(['pk' => $id]);
        Yii::$app->request->setUrl('/~sxx/cms/admin-cms-contract/view?pk='.$id);
        try {
            Yii::$app->runAction('cms/admin-cms-contract/view', ['pk' => $id]);

            return 'ok';
        } catch (\yii\web\NotFoundHttpException $e) {
            return '404';
        } catch (\yii\web\ForbiddenHttpException $e) {
            return '403';
        }
    };
    $stand->check($open((int)$dealForeign->id) === '404', 'карточка чужого договора: 404');
    $stand->check($open((int)$hiddenForeign->id) === '404', 'карточка договора скрытого клиента: 404');
    $stand->check($open((int)$dealOwn->id) === 'ok', 'карточка своего договора открывается');

    // 3. Writing: a hidden client, a hidden parent, a hidden contract to replace.
    $attempt = new CmsContract(['cms_company_id' => $hidden->id, 'cms_contract_type_id' => $stand->type()->id, 'number' => 'ЧУЖОЙ']);
    $stand->check(!$attempt->validate() && $attempt->hasErrors('cms_company_id')
        && strpos(json_encode($attempt->errors, JSON_UNESCAPED_UNICODE), $hidden->name) === false,
        'договор для недоступного клиента не создаётся, имя клиента в ошибке не названо');
    $child = new CmsContract(['parent_id' => $dealForeign->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'cms_contract_type_id' => $stand->type()->id]);
    $stand->check(!$child->validate() && $child->hasErrors('parent_id'), 'приложение к скрытому договору не создаётся');
    $replace = new CmsContract(['cms_company_id' => $deal->id, 'cms_contract_type_id' => $stand->type()->id, 'replaces_contract_id' => $dealForeign->id]);
    $stand->check(!$replace->validate() && $replace->hasErrors('replaces_contract_id'), 'заменить скрытый договор нельзя');
    $replace->replaces_contract_id = $dealOwn->id;
    $replace->clearErrors();
    $stand->check($replace->validate(), 'заменить свой договор этого клиента можно ('.json_encode($replace->errors, JSON_UNESCAPED_UNICODE).')');
    $other = new CmsContract(['cms_company_id' => $full->id, 'cms_contract_type_id' => $stand->type()->id, 'replaces_contract_id' => $dealOwn->id]);
    $stand->check(!$other->validate() && $other->hasErrors('replaces_contract_id'), 'заменить договор другого клиента нельзя');

    // 4. Deleting: the author or an administrator; «Вернуть в работу» — an administrator.
    $service = ContractService::instance();
    $stand->check($service->can(ContractService::ACTION_DELETE, $dealOwn), 'автор удаляет свой черновик');
    $stand->check(!$service->can(ContractService::ACTION_DELETE, $dealResponsible), 'ответственный, но не автор: удалить нельзя');
    $stand->check(!$service->can(ContractService::ACTION_DELETE, $fullForeign), 'договор с приложением не удаляется');
    $stand->actAs($admin);
    $stand->check($service->can(ContractService::ACTION_DELETE, $dealResponsible), 'администратор удаляет чужой черновик');

    // 5. The marks in a limited client feed: only of the contracts the employee sees.
    $service->markSent($dealForeign, ['sent_at' => strtotime('today'), 'method' => 'email', 'files' => [$stand->token('sent.pdf')]]);
    $service->markSent($dealOwn, ['sent_at' => strtotime('today'), 'method' => 'paper', 'files' => [$stand->token('sent.pdf')]]);
    $stand->actAs($worker);
    $renderer = Yii::$app->skeeks->getLogRenderer(\skeeks\cms\contract\ContractFeed::TYPE_SENT);
    $table = \skeeks\cms\models\CmsLog::tableName();
    $visible = array_map('intval', \skeeks\cms\models\CmsLog::find()->select('sub_model_id')
        ->andWhere(['log_type' => \skeeks\cms\contract\ContractFeed::TYPE_SENT, 'sub_model_id' => [(int)$dealForeign->id, (int)$dealOwn->id]])
        ->andWhere($renderer->feedVisibleCondition($worker, $table))->column());
    $stand->check($renderer instanceof \skeeks\cms\log\CmsLogFeedVisibilityInterface && $visible === [(int)$dealOwn->id],
        'ограниченная лента клиента: отметки только своих договоров');

    echo 'OK contract-access-stand: '.$stand->checks." checks\n";
} catch (\Throwable $e) {
    echo get_class($e).': '.$e->getMessage().' ('.$e->getFile().':'.$e->getLine().")\n";
    $transaction->rollBack();
    exit(1);
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
