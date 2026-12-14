<?php
/**
 * Договоры (Д1-5): the scenarios of the independent review — access through related contracts,
 * the marks only through ContractService, the files of a contract, replacements, the snapshot of
 * a contract entered as active, two signatures at once. Requests of the forms go through the real
 * controller actions (a POST of the update form, the card, the download) as an employee with a
 * limited level, not only through validate(). The stand database, rolled back.
 *
 * Every section is run even when an earlier one failed: the output lists all failures.
 *
 * CONTRACT_REVIEW_TEST=local php tests/contract-review-stand.php
 */
if (getenv('CONTRACT_REVIEW_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_REVIEW_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';

use skeeks\cms\contract\ContractException;
use skeeks\cms\contract\ContractService;
use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\models\CmsDeal;
use skeeks\cms\models\CmsStorageFile;
use skeeks\cms\services\TemporaryUploads;

/**
 * The first step of a draft card: «Прикрепите текст договора», or «Сформируйте файл договора» when the kind of the
 * contract has a template on this stand (step Д2-2). The checks of Д1 are about the steps, not about the templates
 * somebody keeps on the stand, so they ask the same rule as the card.
 */
function contractReviewFirstStep(CmsContract $contract): string
{
    $contract = CmsContract::findOne((int)$contract->id);
    $offered = \skeeks\cms\models\CmsContractTemplate::ready() && \skeeks\cms\contract\template\ContractGenerator::instance()->isOffered($contract)
        && \skeeks\cms\models\CmsContractTemplate::forContract($contract);

    return $offered ? 'Сформируйте файл договора' : 'Прикрепите текст договора';
}

$fails = [];
$checks = 0;
$expect = static function (bool $condition, string $message) use (&$fails, &$checks): void {
    $checks++;
    echo ($condition ? 'ok    ' : 'FAIL  ').$message."\n";
    if (!$condition) {
        $fails[] = $message;
    }
};
$section = static function (string $name, callable $work) use (&$fails): void {
    echo "--- $name\n";
    try {
        $work();
    } catch (\Throwable $e) {
        $fails[] = $name.': '.get_class($e).': '.$e->getMessage();
        echo 'FAIL  '.$name.' — '.get_class($e).': '.$e->getMessage().' ('.basename($e->getFile()).':'.$e->getLine().")\n";
    }
};

/**
 * A request to a backend action as the acting employee: the real controller, its access rules,
 * the load of the form and the save.
 *
 * @return array{0: string, 1: string} the answer code («200», «404», «403») and the body
 */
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
    $access = CrmAccess::instance();
    $service = ContractService::instance();
    $admin = $stand->admin;
    $worker = $stand->worker;
    $uniq = strtoupper(bin2hex(random_bytes(3)));
    $row = static fn(CmsContract $contract) => CmsContract::findOne((int)$contract->id);
    $day = CmsContract::today();

    $stand->actAs($admin);
    $full = $stand->company('полный доступ '.$uniq);
    $deal = $stand->company('свои сделки '.$uniq);
    $hidden = $stand->company('без доступа '.$uniq);
    $access->grantLink('company', (int)$full->id, (int)$worker->id, CrmAccess::LEVEL_FULL);
    $access->grantLink('company', (int)$deal->id, (int)$worker->id, CrmAccess::LEVEL_DEAL);
    $access->resetMemo();

    // The main contract of the administrator (hidden with «Свои сделки») and its addendum the employee is responsible for.
    $main = $stand->contract(['cms_company_id' => $deal->id, 'worker_id' => $admin->id, 'number' => 'ОСН-'.$uniq, 'status' => CmsContract::STATUS_ACTIVE,
        'start_at' => $day - 30 * 86400, 'end_at' => $day + 300 * 86400]);
    $addendum = $stand->contract(['parent_id' => $main->id, 'child_kind' => CmsContract::CHILD_ADDENDUM, 'worker_id' => $worker->id, 'number' => 'ДС-'.$uniq]);
    $stand->actAs($worker);
    $sees = static fn(CmsContract $contract) => CmsContract::find()->forManager()->andWhere([CmsContract::tableName().'.id' => (int)$contract->id])->exists();
    $expect(!$sees($main) && $sees($addendum), 'заготовка: сотрудник видит своё доп. соглашение и не видит основной договор');

    // ------------------------------------------------------------------ 1
    $section('1. срок недоступного основного договора', function () use ($expect, $request, $service, $row, $main, $addendum, $admin, $worker, $stand, $day) {
        $endBefore = (int)$main->end_at;
        $newEnd = $day + 600 * 86400;

        $model = $row($addendum);
        $model->parentEndAt = $newEnd;
        $expect(!$model->validate() && $model->hasErrors('parentEndAt'), 'модель: соглашение не меняет срок основного договора, недоступного сотруднику');

        $refused = false;
        try {
            $service->changeParentTerm($row($addendum), null, $newEnd);
        } catch (ContractException $e) {
            $refused = true;
        }
        $expect($refused && (int)$row($main)->end_at === $endBefore, 'служба: changeParentTerm() отказывает и срок не меняется');

        $request('cms/admin-cms-contract/update', ['pk' => (int)$addendum->id], ['CmsContract' => ['parentEndAt' => $newEnd, 'number' => $addendum->number]]);
        $expect((int)$row($main)->end_at === $endBefore, 'форма: POST правки соглашения с parentEndAt не меняет срок чужого договора');

        [, $form] = $request('cms/admin-cms-contract/update', ['pk' => (int)$addendum->id]);
        $expect(mb_strpos($form, (string)$main->number) === false && mb_strpos($form, CmsContract::formatDay($endBefore)) === false,
            'форма соглашения не показывает номер и срок недоступного основного договора');

        $stand->actAs($admin);
        $request('cms/admin-cms-contract/update', ['pk' => (int)$addendum->id], ['CmsContract' => ['parentEndAt' => $newEnd, 'number' => $addendum->number]]);
        $expect((int)$row($main)->end_at === $newEnd, 'администратор той же формой срок основного договора меняет');
        $stand->actAs($worker);
    });

    // ------------------------------------------------------------------ 2
    $section('2. связанные договоры в карточке', function () use ($expect, $request, $stand, $admin, $worker, $deal, $main, $addendum, $uniq) {
        // The employee's own contract; the administrator's appendix to it, and a replacement in both directions.
        $own = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'СВОЙ-'.$uniq]);
        $replaced = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'СВОЙ-СТАРЫЙ-'.$uniq]);
        $stand->actAs($admin);
        $foreignChild = $stand->contract(['parent_id' => $own->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'worker_id' => $admin->id, 'number' => 'ЧУЖОЕ-ПРИЛ-'.$uniq]);
        CmsContract::updateAll(['created_by' => (int)$admin->id], ['id' => (int)$foreignChild->id]);
        $newer = $stand->contract(['cms_company_id' => $deal->id, 'worker_id' => $admin->id, 'number' => 'ЧУЖОЙ-НОВЫЙ-'.$uniq, 'replaces_contract_id' => $replaced->id]);
        CmsContract::updateAll(['replaces_contract_id' => (int)$main->id], ['id' => (int)$own->id]);
        $stand->actAs($worker);

        [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$addendum->id]);
        $expect($code === '200' && mb_strpos($card, (string)$main->number) === false, 'карточка соглашения не называет недоступный основной договор');
        $expect(mb_strpos($card, 'недоступ') !== false, 'карточка соглашения говорит, что основной договор есть и недоступен');

        [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$own->id]);
        $expect($code === '200' && mb_strpos($card, (string)$foreignChild->number) === false, 'карточка договора не называет чужое приложение');
        $expect(mb_strpos($card, (string)$main->number) === false, 'карточка договора не называет недоступный заменяемый договор');
        $expect(!preg_match('~admin-cms-contract/view[^"\']*pk(=|%3D)('.(int)$main->id.'|'.(int)$foreignChild->id.')(?!\d)~', $card), 'в карточке нет ссылок на скрытые договоры');
        $expect(mb_substr_count($card, 'недоступ') >= 2, 'карточка говорит о наличии скрытого приложения и скрытого заменяемого договора');

        [$code, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$replaced->id]);
        $expect($code === '200' && mb_strpos($card, (string)$newer->number) === false && mb_strpos($card, 'недоступ') !== false,
            'карточка заменённого договора не называет недоступный новый договор, но говорит о замене');

        $stand->actAs($admin);
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$own->id]);
        $expect(mb_strpos($card, (string)$foreignChild->number) !== false && mb_strpos($card, (string)$main->number) !== false, 'администратор видит в карточке и приложение, и заменяемый договор');
        $stand->actAs($worker);
    });

    // ------------------------------------------------------------- 3, 8, 21
    $section('3. служебные отметки только через службу', function () use ($expect, $request, $service, $stand, $row, $deal, $admin, $worker, $uniq, $day) {
        $own = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'ОТМ-'.$uniq]);
        $otherSite = (int)\skeeks\cms\models\CmsSite::find()->andWhere(['!=', 'id', (int)$own->cms_site_id])->select('id')->scalar();
        $marks = ['signed_party_at' => $day, 'signed_our_at' => $day, 'sent_at' => $day, 'send_method' => 'email', 'refusal_at' => $day, 'refusal_side' => 'our',
            'ends_at_planned' => $day, 'terminated_at' => $day, 'termination_reason' => 'из формы', 'snapshot_at' => $day, 'contractor_name' => 'подмена'];
        $foreign = $marks + ['created_by' => (int)$admin->id, 'cms_site_id' => $otherSite ?: 999999];

        $model = $row($own);
        $model->load(['CmsContract' => $foreign]);
        $loaded = array_keys(array_filter($foreign, static fn($value, $key) => (string)$model->{$key} === (string)$value, ARRAY_FILTER_USE_BOTH));
        $expect(!$loaded, 'load() не принимает служебные отметки, автора и сайт'.($loaded ? ' (приняты: '.implode(', ', $loaded).')' : ''));

        $request('cms/admin-cms-contract/update', ['pk' => (int)$own->id], ['CmsContract' => $foreign + ['number' => $own->number, 'comment' => 'правка формы']]);
        $after = $row($own);
        $changed = array_keys(array_filter($foreign, static fn($value, $key) => (string)$after->{$key} === (string)$value, ARRAY_FILTER_USE_BOTH));
        $expect(!$changed, 'форма: POST с отметками, автором и сайтом их не меняет'.($changed ? ' (изменены: '.implode(', ', $changed).')' : ''));
        $expect((string)$after->comment === 'правка формы', 'форма: обычные поля тем же запросом сохраняются');

        $model = $row($own);
        $model->signed_party_at = $day;
        $expect(!$model->save() && (int)$row($own)->signed_party_at === 0, 'проверяемое сохранение модели с отметкой подписи отклоняется');
        $thrown = false;
        try {
            $model = $row($own);
            $model->signed_party_at = $day;
            $model->save(false);
        } catch (\Throwable $e) {
            $thrown = true;
        }
        $expect($thrown && (int)$row($own)->signed_party_at === 0, 'сохранение без проверки с отметкой подписи мимо службы — отказ');

        // Finding 8: the permission of the service is for one save.
        $signed = $row($own);
        $service->signParty($signed, $day, [$stand->token('scan.pdf')]);
        $expect((int)$row($own)->signed_party_at === $day, 'служба отметку ставит');
        $signed->status = CmsContract::STATUS_TERMINATED;
        $expect(!$signed->validate(['status']), 'после действия службы тот же объект не меняет статус обычным сохранением');
        $removed = $row($own);
        $removed->load(['CmsContract' => ['signed_party_at' => '']]);
        $removed->save();
        $expect((int)$row($own)->signed_party_at === $day, 'обычная правка не снимает подпись контрагента');
    });

    // ------------------------------------------------------------------ 4
    $section('4. номер недоступного договора', function () use ($expect, $request, $stand, $admin, $worker, $hidden, $deal, $uniq) {
        $stand->actAs($admin);
        $secret = $stand->contract(['cms_company_id' => $hidden->id, 'worker_id' => $admin->id, 'number' => 'СЕКРЕТ-'.$uniq]);
        $draft = new CmsContract(['cms_contract_type_id' => (int)$secret->cms_contract_type_id, 'cms_site_id' => (int)$secret->cms_site_id]);
        $expect($draft->lastNumberOfType() === 'СЕКРЕТ-'.$uniq, 'администратору подсказан последний номер вида');
        $stand->actAs($worker);
        $draft = new CmsContract(['cms_contract_type_id' => (int)$secret->cms_contract_type_id, 'cms_site_id' => (int)$secret->cms_site_id]);
        $expect($draft->lastNumberOfType() !== 'СЕКРЕТ-'.$uniq, 'сотруднику не подсказывается номер недоступного договора');
        [, $form] = $request('cms/admin-cms-contract/create', ['CmsContract' => ['cms_company_id' => (int)$deal->id, 'cms_contract_type_id' => (int)$secret->cms_contract_type_id]]);
        $expect(mb_strpos($form, 'СЕКРЕТ-'.$uniq) === false, 'форма нового договора не показывает номер недоступного договора');
        $same = new CmsContract(['cms_contract_type_id' => (int)$secret->cms_contract_type_id, 'cms_site_id' => (int)$secret->cms_site_id,
            'our_contractor_id' => $secret->our_contractor_id, 'cms_company_id' => (int)$deal->id, 'number' => 'СЕКРЕТ-'.$uniq]);
        [, $form] = $request('cms/admin-cms-contract/create', ['CmsContract' => ['cms_company_id' => (int)$deal->id, 'number' => 'СЕКРЕТ-'.$uniq,
            'cms_contract_type_id' => (int)$secret->cms_contract_type_id]]);
        $expect($same->hasNumberDuplicate() && mb_strpos($form, $hidden->name) === false && !preg_match('~pk(=|%3D)'.(int)$secret->id.'(?!\d)~', $form),
            'повтор номера — предупреждение без клиента и ссылки на чужой договор');
    });

    // ------------------------------------------------------------------ 5
    $section('5. файлы договора', function () use ($expect, $request, $stand, $admin, $worker, $deal, $hidden, $uniq) {
        $stand->actAs($admin);
        $foreign = $stand->contract(['cms_company_id' => $hidden->id, 'worker_id' => $admin->id, 'number' => 'Ф-ЧУЖОЙ-'.$uniq]);
        $foreignFile = (int)$foreign->attachFiles([$stand->token('foreign.pdf')], CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
        $mine = $stand->contract(['cms_company_id' => $hidden->id, 'worker_id' => $worker->id, 'number' => 'Ф-СВОЙ-'.$uniq]);
        $mineFile = (int)$mine->attachFiles([$stand->token('mine.pdf')], CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
        $stand->actAs($worker);

        [$code] = $request('cms/admin-cms-contract/file', ['pk' => (int)$mine->id, 'file' => $mineFile]);
        $expect($code === '200' && Yii::$app->response->stream !== null, 'файл своего договора скачивается действием договора');
        [$code] = $request('cms/admin-cms-contract/file', ['pk' => (int)$foreign->id, 'file' => $foreignFile]);
        $expect($code === '404', 'файл чужого договора: 404');
        [$code] = $request('cms/admin-cms-contract/file', ['pk' => (int)$mine->id, 'file' => $foreignFile]);
        $expect($code === '404', 'файл другого договора под номером своего: 404');
        // Д1-11 (В11): the common list of files gives an address and a preview — it follows the same rule.
        $listed = static fn($user) => array_map('intval', CmsStorageFile::find()->andWhere(['id' => [$mineFile, $foreignFile]])
            ->andWhere(CmsContractFile::storageListCondition(CmsStorageFile::tableName().'.id', $user))->select('id')->orderBy(['id' => SORT_ASC])->column());
        $both = [$mineFile, $foreignFile];
        sort($both);
        $expect($listed($worker) === [$mineFile] && $listed($admin) === $both && $listed(null) === [$mineFile],
            'В11: общий список файлов — файл своего договора есть, файла чужого договора нет (администратору видны оба)');
        // A file of its own that belongs to no contract: the check must not depend on what the stand happens to
        // store last (a file of a template edition is hidden from this employee by the rule of the templates).
        $plainPath = tempnam(sys_get_temp_dir(), 'sx-plain-');
        file_put_contents($plainPath, 'not a contract file');
        $plainStored = Yii::$app->storage->upload($plainPath, ['original_name' => 'review-plain.txt']);
        @unlink($plainPath);
        $plainFile = $plainStored ? (int)$plainStored->id : 0;
        $plainSeen = $plainFile > 0 && !CmsContractFile::find()->andWhere(['storage_file_id' => $plainFile])->exists()
            && CmsStorageFile::find()->andWhere(['id' => $plainFile])->andWhere(CmsContractFile::storageListCondition(CmsStorageFile::tableName().'.id', $worker))->exists()
            && !CmsContractFile::storageFileDenied($plainFile);
        if ($plainStored) {
            $plainStored->delete();
        }
        $expect($plainSeen, 'В11: файлы, не относящиеся к договорам, правило не задевает (свой посторонний файл)');
        $expect(CmsContractFile::storageFileDenied($foreignFile) && !CmsContractFile::storageFileDenied($mineFile),
            'общее скачивание хранилища: файл чужого договора закрыт, своего — нет');

        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$mine->id]);
        $expect(mb_strpos($card, 'admin-cms-contract/file') !== false && mb_strpos($card, 'admin-storage-files/download') === false,
            'карточка ведёт на защищённое скачивание, а не на общий обработчик хранилища');
        $public = (string)CmsStorageFile::findOne($mineFile)->src;
        $expect($public !== '' && mb_strpos($card, $public) === false, 'карточка не показывает постоянный публичный адрес файла');

        // The access is taken away: the employee is no longer the responsible.
        CmsContract::updateAll(['worker_id' => (int)$admin->id, 'created_by' => (int)$admin->id], ['id' => (int)$mine->id]);
        CrmAccess::instance()->resetMemo();
        [$code] = $request('cms/admin-cms-contract/file', ['pk' => (int)$mine->id, 'file' => $mineFile]);
        $expect($code === '404' && CmsContractFile::storageFileDenied($mineFile), 'после отзыва доступа файл не скачивается');
    });

    // ------------------------------------------------------------------ 6
    $section('6. подтверждение подписи не теряется', function () use ($expect, $stand, $row, $admin, $worker, $full, $uniq) {
        $stand->actAs($admin);
        $signed = $stand->contract(['cms_company_id' => $full->id, 'number' => 'СКАН-'.$uniq, 'status' => CmsContract::STATUS_ACTIVE, 'text_file' => false]);
        $scan = (int)$signed->attachFiles([$stand->token('scan.pdf')], CmsContractFile::ROLE_SCAN)[0]->storage_file_id;
        $linked = static fn() => CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$signed->id, 'storage_file_id' => $scan])->exists();

        // Д1-11 (Б3): a new file of the form with a role in the request is the text of the contract, not a scan —
        // the last confirming copy is not let go by it.
        $model = $row($signed);
        $model->load(['CmsContract' => ['fileRoles' => [$scan => CmsContract::FILE_DELETE], 'newFiles' => [$stand->token('fake-scan.pdf')], 'newFilesRole' => CmsContractFile::ROLE_SCAN]]);
        $expect(!$model->save() && $linked() && $row($signed)->hasSignProof() && count($row($signed)->contractFiles) === 1,
            'форма: новый файл с ролью «Скан» в запросе не заменяет последний подтверждающий экземпляр');

        // The removal passes the check (a signed copy attached by the card stays), and the upload of a new file
        // fails in the storage: the save is one transaction — the old scan must stay.
        \skeeks\cms\contract\ContractService::instance()->attachSigned($row($signed), [$stand->token('second-copy.pdf')]);
        $model = $row($signed);
        $token = $stand->token('new-text.pdf');
        $model->load(['CmsContract' => ['fileRoles' => [$scan => CmsContract::FILE_DELETE], 'newFiles' => [$token]]]);
        $valid = $model->validate();
        @unlink((string)TemporaryUploads::path($token));
        $failed = false;
        try {
            $model->save(false);
        } catch (\Throwable $e) {
            $failed = true;
        }
        $expect($valid && $failed, 'заготовка: удаление скана прошло проверку, а загрузка нового файла сорвалась');
        $expect($linked() && $row($signed)->hasSignProof(), 'сорванное сохранение не удаляет скан');
        // Back to one confirming file for the checks below.
        CmsContractFile::deleteAll(['and', ['cms_contract_id' => (int)$signed->id], ['<>', 'storage_file_id', $scan]]);

        // Through the storage: the last confirmation is not removed.
        $refused = false;
        try {
            $refused = CmsStorageFile::findOne($scan)->delete() === false;
        } catch (\Throwable $e) {
            $refused = true;
        }
        $expect($refused && $linked() && CmsStorageFile::find()->andWhere(['id' => $scan])->exists() && $row($signed)->hasSignProof(),
            'удаление файла через хранилище не снимает последнее подтверждение');
        $rule = (string)Yii::$app->db->createCommand('SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = :name',
            [':name' => 'cms_contract_file__storage_file_id'])->queryScalar();
        $expect(in_array($rule, ['RESTRICT', 'NO ACTION'], true), 'внешний ключ файла договора на хранилище запрещает удаление (сейчас: '.$rule.')');

        // A good replacement: the new copy by «Подписанный экземпляр» of the card, then the old one is removed by the form.
        \skeeks\cms\contract\ContractService::instance()->attachSigned($row($signed), [$stand->token('scan-2.pdf')]);
        $model = $row($signed);
        $model->load(['CmsContract' => ['fileRoles' => [$scan => CmsContract::FILE_DELETE], 'newFiles' => '']]);
        $expect($model->save() && !$linked() && $row($signed)->hasSignProof(), 'исправная замена: новый экземпляр кнопкой карточки, прежний удалён формой');
        $stand->actAs($worker);
    });

    // ------------------------------------------------------------- 9, 10
    $section('9–10. смена стороны', function () use ($expect, $stand, $row, $admin, $worker, $full, $deal, $uniq) {
        $stand->actAs($admin);
        $partyA = $stand->contractor(['name' => 'ООО «Сторона А»'], $full);
        $partyB = $stand->contractor(['name' => 'ООО «Сторона Б»'], $deal);
        $draft = $stand->contract(['cms_company_id' => $full->id, 'contractor_id' => $partyA->id, 'number' => 'СТОР-'.$uniq]);

        $model = $row($draft);
        $model->cms_company_id = (int)$deal->id;
        $expect(!$model->validate() && $model->hasErrors('contractor_id'), 'смена компании с прежним контрагентом стороны отклоняется (реквизиты чужой компании)');
        $model->contractor_id = (int)$partyB->id;
        $model->clearErrors();
        $expect($model->validate(), 'смена компании вместе с её контрагентом проходит ('.json_encode($model->errors, JSON_UNESCAPED_UNICODE).')');

        if (CmsDeal::hasContractColumn()) {
            $service = new CmsDeal(['cms_company_id' => (int)$full->id, 'name' => 'Проверка договоров: услуга '.$uniq, 'description' => '',
                'cms_deal_type_id' => (int)\skeeks\cms\models\CmsDealType::find()->select('id')->orderBy(['id' => SORT_ASC])->scalar()]);
            $service->cms_contract_id = (int)$draft->id;
            if (!$service->save()) {
                throw new RuntimeException('service: '.json_encode($service->errors, JSON_UNESCAPED_UNICODE));
            }
            $model = $row($draft);
            $model->cms_company_id = (int)$deal->id;
            $model->contractor_id = (int)$partyB->id;
            $expect(!$model->validate() && $model->hasErrors('cms_company_id'), 'черновик с привязанной услугой не переходит к другой компании');
        }
        $stand->actAs($worker);
    });

    // ------------------------------------------------------------------ 11
    $section('11. цепочки и циклы замен', function () use ($expect, $stand, $row, $admin, $worker, $full, $uniq) {
        $stand->actAs($admin);
        $a = $stand->contract(['cms_company_id' => $full->id, 'number' => 'ЦЕПЬ-А-'.$uniq]);
        $b = $stand->contract(['cms_company_id' => $full->id, 'number' => 'ЦЕПЬ-Б-'.$uniq, 'replaces_contract_id' => $a->id]);
        $c = $stand->contract(['cms_company_id' => $full->id, 'number' => 'ЦЕПЬ-В-'.$uniq, 'replaces_contract_id' => $b->id]);

        $model = $row($a);
        $model->replaces_contract_id = (int)$b->id;
        $expect(!$model->validate(['replaces_contract_id']), 'цикл А → Б → А отклоняется');
        $model = $row($a);
        $model->replaces_contract_id = (int)$c->id;
        $expect(!$model->validate(['replaces_contract_id']), 'длинный цикл А → В → Б → А отклоняется');
        $model = $row($a);
        $model->replaces_contract_id = (int)$a->id;
        $expect(!$model->validate(['replaces_contract_id']), 'договор не заменяет сам себя');
        $second = new CmsContract(['cms_company_id' => (int)$full->id, 'cms_contract_type_id' => (int)$a->cms_contract_type_id, 'replaces_contract_id' => (int)$a->id]);
        $expect(!$second->validate(['replaces_contract_id']), 'договор, уже заменённый другим, второй раз не заменяется');
        $tail = new CmsContract(['cms_company_id' => (int)$full->id, 'cms_contract_type_id' => (int)$a->cms_contract_type_id, 'replaces_contract_id' => (int)$c->id]);
        $expect($tail->validate(['replaces_contract_id']), 'последний договор цепочки заменить можно ('.json_encode($tail->errors, JSON_UNESCAPED_UNICODE).')');
        $stand->actAs($worker);
    });

    // ------------------------------------------------------------------ 12
    $section('12. снимок договора, внесённого действующим', function () use ($expect, $stand, $row, $admin, $worker, $full, $uniq) {
        $stand->actAs($admin);
        $party = $stand->contractor(['name' => 'ООО «Действующий»', 'inn' => '7701234567'], $full);
        $model = new CmsContract();
        $model->load(['CmsContract' => ['cms_company_id' => (int)$full->id, 'cms_contract_type_id' => (int)$stand->type()->id, 'contractor_id' => (int)$party->id,
            'our_contractor_id' => CmsContract::defaultOurContractorId(), 'number' => 'ДЕЙСТВ-'.$uniq, 'status' => CmsContract::STATUS_ACTIVE,
            'newFiles' => [$stand->token('old-scan.pdf')], 'newFilesRole' => CmsContractFile::ROLE_SCAN]]);
        $saved = $model->save();
        $stored = $saved ? $row($model) : null;
        $expect($saved && $stored->status === CmsContract::STATUS_ACTIVE && $stored->snapshot_at && $stored->contractor_inn === '7701234567',
            'договор, внесённый формой сразу действующим со сканом, получает снимок реквизитов'.($saved ? '' : ' — '.json_encode($model->errors, JSON_UNESCAPED_UNICODE)));
        if ($stored) {
            $party->inn = '7709999999';
            $party->save(false);
            $expect((string)$row($stored)->getPartyRequisites()['inn'] === '7701234567', 'правка контрагента не меняет реквизиты действующего договора');
        }
        $stand->actAs($worker);
    });

    // ------------------------------------------------------------------ 13
    $section('13. две первые подписи одновременно', function () use ($expect, $stand, $service, $row, $admin, $worker, $full, $uniq, $day) {
        $stand->actAs($admin);
        $draft = $stand->contract(['cms_company_id' => $full->id, 'number' => 'ДВЕ-'.$uniq]);
        // Two requests read the unsigned contract before either saved.
        $first = $row($draft);
        $second = $row($draft);
        $service->signOur($first, $day);
        $refused = false;
        try {
            $service->signParty($second, $day);
        } catch (ContractException $e) {
            $refused = true;
        }
        $stored = $row($draft);
        $expect($refused && $stored->signed_our_at && !$stored->signed_party_at && $stored->status === CmsContract::STATUS_DRAFT,
            'вторая подпись по устаревшему объекту проверяется по строке базы: без подтверждения отказ');
        $again = false;
        try {
            $service->signOur($row($draft), $day);
        } catch (ContractException $e) {
            $again = true;
        }
        $stale = $row($draft);
        $stale->signed_our_at = null;
        $stale->setOldAttribute('signed_our_at', null);
        $repeat = false;
        try {
            $service->signOur($stale, $day + 86400);
        } catch (ContractException $e) {
            $repeat = true;
        }
        $expect($again && $repeat && (int)$row($draft)->signed_our_at === $day, 'повтор той же подписи по устаревшему объекту отклоняется');
        $stand->actAs($worker);
    });

    // ------------------------------------------------------------------ 14
    $section('14. договор услуги: один ответ на отсутствующий и недоступный', function () use ($expect, $stand, $admin, $worker, $deal, $main, $addendum, $uniq) {
        if (!CmsDeal::hasContractColumn()) {
            return;
        }
        $stand->actAs($worker);
        $text = static function ($contractId) use ($deal, $uniq): string {
            $service = new CmsDeal(['cms_company_id' => (int)$deal->id, 'name' => 'Проверка договоров: услуга '.$uniq, 'cms_contract_id' => $contractId]);
            $service->validate(['cms_contract_id']);

            return (string)$service->getFirstError('cms_contract_id');
        };
        $missing = $text(2000000000);
        $expect($missing !== '' && $text((int)$main->id) === $missing, 'недоступный договор клиента — тот же ответ, что на несуществующий');
        // A contract of another client of its own (not «the last contract of the stand», which may be anybody's).
        $stand->actAs($admin);
        $otherCompany = $stand->company('другой клиент '.$uniq);
        $otherClient = (int)$stand->contract(['cms_company_id' => (int)$otherCompany->id, 'worker_id' => (int)$admin->id, 'number' => 'ДРУГОЙ-'.$uniq,
            'status' => CmsContract::STATUS_ACTIVE])->id;
        $stand->actAs($worker);
        $expect($otherClient > 0 && $text($otherClient) === $missing, 'договор другого клиента — тот же ответ');
    });

    // ------------------------------------------------------------------ 20
    $section('20. готовность раздела', function () use ($expect) {
        $source = (string)file_get_contents((new ReflectionClass(CmsContract::class))->getFileName());
        $expect(CmsContract::ready() && preg_match('~function ready\(\).*?CmsContractFile.*?CmsContractSend~s', $source) === 1,
            'ready() проверяет и таблицы файлов и отправок, а не только договоров');
    });

    // ------------------------------------------------------------------ 21
    $section('21. вид договора своего сайта', function () use ($expect, $stand, $admin, $worker, $full) {
        $stand->actAs($admin);
        $otherSite = (int)\skeeks\cms\models\CmsSite::find()->andWhere(['!=', 'id', (int)Yii::$app->skeeks->site->id])->select('id')->scalar();
        $foreignType = $otherSite ? (int)\skeeks\cms\models\CmsContractType::find()->andWhere(['cms_site_id' => $otherSite])->select('id')->scalar() : 0;
        if ($foreignType) {
            $model = new CmsContract(['cms_company_id' => (int)$full->id, 'cms_contract_type_id' => $foreignType]);
            $expect(!$model->validate(['cms_contract_type_id']), 'вид договора другого сайта не принимается');
        } else {
            echo "skip  на стенде нет вида договора другого сайта\n";
        }
        $stand->actAs($worker);
    });

    // ------------------------------------------------------------------ 27
    $section('27. поиск по ФИО клиента без реквизитов', function () use ($expect, $stand, $admin, $worker, $uniq) {
        $stand->actAs($admin);
        // A person of the stand as the client (the employee of the tests has a name).
        $person = $worker;
        $personal = $stand->contract(['cms_user_id' => $person->id, 'number' => 'ЛИЧН-'.$uniq]);
        $found = static fn(string $word) => CmsContract::find()->search($word)->andWhere([CmsContract::tableName().'.id' => (int)$personal->id])->exists();
        $expect(trim((string)$person->last_name) !== '' && $found((string)$person->last_name), 'договор клиента-человека без контрагента находится по его фамилии');
        $expect($found(trim($person->first_name.' '.$person->last_name)) && !$found($person->last_name.' Нетакогослова'.$uniq), 'каждое слово запроса должно совпасть');
        $stand->actAs($worker);
    });

    // ------------------------------------------------------------------ 29
    $section('29. файл другого договора в отправке', function () use ($expect, $stand, $service, $admin, $worker, $full, $uniq, $day) {
        $stand->actAs($admin);
        $one = $stand->contract(['cms_company_id' => $full->id, 'number' => 'ОТПР-1-'.$uniq]);
        $two = $stand->contract(['cms_company_id' => $full->id, 'number' => 'ОТПР-2-'.$uniq]);
        $foreignFile = (int)$two->attachFiles([$stand->token('two.pdf')], CmsContractFile::ROLE_DRAFT)[0]->storage_file_id;
        $refused = false;
        try {
            $service->markSent($one, ['sent_at' => $day, 'method' => CmsContractSend::METHOD_EMAIL, 'storage_file_id' => $foreignFile]);
        } catch (ContractException $e) {
            $refused = true;
        }
        $expect($refused && !CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$one->id])->exists(), 'отправка с файлом другого договора не записывается');
        $form = new \skeeks\cms\contract\ContractActionForm(['contract' => $one, 'action' => ContractService::ACTION_SENT]);
        $form->setAttributes(['date' => $day, 'method' => CmsContractSend::METHOD_EMAIL, 'storage_file_id' => $foreignFile]);
        $expect(!$form->validate() && $form->hasErrors('storage_file_id'), 'окно «Отметить отправку»: файл другого договора — ошибка поля');
        $stand->actAs($worker);
    });

    // --------------------------------------------------------------- Д1-6
    $section('Д1-6. понятность карточки: отметка отправки с файлом, шаги черновика, файл из карточки', function () use ($expect, $request, $stand, $admin, $worker, $deal, $hidden, $main, $row, $uniq, $day) {
        $own = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'ШАГИ-'.$uniq, 'text_file' => false]);
        $pk = ['pk' => (int)$own->id];
        [$code, $card] = $request('cms/admin-cms-contract/view', $pk);
        $expect($code === '200' && mb_strpos($card, '<ol class="sx-contract-steps"') !== false && mb_strpos($card, contractReviewFirstStep($own)) !== false
            && mb_strpos($card, 'sx-contract-step sx-contract-step--done') === false,
            'карточка черновика показывает три шага, первый — «'.contractReviewFirstStep($own).'», ни один не выполнен');
        $expect(mb_strpos($card, 'admin-cms-contract/attach') !== false && mb_strpos($card, 'в форме договора') === false,
            'блок «Файлы»: кнопка «Прикрепить файл», пустое состояние не отсылает в форму');
        $expect(mb_strpos($card, 'fa-clipboard-check') !== false && mb_strpos($card, 'fa-paper-plane') === false, 'кнопка «Отметить отправку» без значка «самолётик»');
        [, $window] = $request('cms/admin-cms-contract/sent', $pk);
        $expect(mb_strpos($window, 'CRM письмо не отправляет') !== false, 'окно отметки прямо говорит, что письмо не уходит');

        $send = ['date' => (string)$day, 'method' => CmsContractSend::METHOD_EMAIL, 'recipient' => 'client@example.test', 'files' => ''];
        $request('cms/admin-cms-contract/sent', $pk, ['ContractAction' => $send]);
        $expect(!CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$own->id])->exists() && !$row($own)->sent_at, 'POST отметки отправки без файла: ничего не записано');

        $request('cms/admin-cms-contract/attach', $pk, ['ContractAction' => ['files' => [$stand->token('project.docx')]]]);
        $projectIds = $row($own)->roleFileIds(CmsContractFile::ROLE_DRAFT);
        $expect(count($projectIds) === 1, 'POST «Прикрепить файл» из карточки: файл с ролью «Проект»');
        $request('cms/admin-cms-contract/attach', $pk, ['ContractAction' => ['files' => '']]);
        $expect((int)$row($own)->getContractFiles()->count() === 1, 'POST прикрепления без файла ничего не добавляет');

        $request('cms/admin-cms-contract/sent', $pk, ['ContractAction' => $send + ['storage_file_id' => (string)$projectIds[0]]]);
        $sent = CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$own->id])->one();
        $expect($sent && (int)$sent->storage_file_id === $projectIds[0] && $row($own)->sent_at, 'POST отметки с уже приложенным файлом: принята, файл назван в отправке');
        [, $card] = $request('cms/admin-cms-contract/view', $pk);
        $expect(mb_substr_count($card, 'sx-contract-step sx-contract-step--done') === 2, 'после файла и отметки два шага из трёх выполнены');

        // Through ЭДО the document lies at the operator: the operator and the number, no file (owner's decision 11.12.2026).
        $edo = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'ШАГИ-ЭДО-'.$uniq, 'text_file' => false]);
        $edoPk = ['pk' => (int)$edo->id];
        $byEdo = ['date' => (string)$day, 'method' => CmsContractSend::METHOD_EDO, 'files' => ''];
        foreach ([CmsContractSend::METHOD_EMAIL => 'почта', CmsContractSend::METHOD_PAPER => 'бумага'] as $method => $label) {
            $request('cms/admin-cms-contract/sent', $edoPk, ['ContractAction' => ['method' => $method, 'edo_operator' => 'Диадок', 'edo_external_id' => 'D-1'] + $byEdo]);
            $expect(!CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$edo->id])->exists(), 'POST отметки без файла, '.$label.': отказ, даже с полями ЭДО в запросе');
        }
        $request('cms/admin-cms-contract/sent', $edoPk, ['ContractAction' => $byEdo + ['edo_operator' => '', 'edo_external_id' => 'D-1']]);
        $expect(!CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$edo->id])->exists(), 'POST отметки ЭДО без оператора и без файла: отказ');
        // Д1-15: no signature without the contract itself; with its text the first signature needs no signed copy.
        $request('cms/admin-cms-contract/sign-our', $edoPk, ['ContractAction' => ['date' => (string)$day, 'files' => '']]);
        $expect(!$row($edo)->signed_our_at, 'Д1-15: POST первой подписи без файла договора — отказ');
        $request('cms/admin-cms-contract/sent', $edoPk, ['ContractAction' => $byEdo + ['edo_operator' => 'Диадок', 'edo_external_id' => 'D-1', 'sign_our' => '1']]);
        $expect(!$row($edo)->sent_at && !$row($edo)->signed_our_at && !CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$edo->id])->exists(),
            'Д1-15: POST отметки ЭДО с оператором и подписью при отправке без файла договора — отказ, ничего не записано');
        [, $window] = $request('cms/admin-cms-contract/sign-our', $edoPk);
        $expect(mb_strpos($window, 'Обязательно: у договора нет файла') !== false && mb_strpos($window, 'ContractAction[proof]') === false,
            'Д1-15: окно подписи без файла договора просит файл');
        $request('cms/admin-cms-contract/attach', $edoPk, ['ContractAction' => ['files' => [$stand->token('edo-text.docx')]]]);
        $request('cms/admin-cms-contract/sign-our', $edoPk, ['ContractAction' => ['date' => (string)$day, 'files' => '']]);
        $expect((bool)$row($edo)->signed_our_at, 'с текстом договора первая подпись отмечается без подписанного экземпляра');
        [, $window] = $request('cms/admin-cms-contract/sign-party', $edoPk);
        $expect(mb_strpos($window, 'ContractAction[proof]') !== false && mb_strpos($window, 'ContractAction[edo_external_id]') !== false
            && mb_strpos($window, 'Обязательно: подпись обеих сторон') === false, 'окно второй подписи: выбор «Чем подтверждается» и поля ЭДО, длинной подсказки нет');
        $expect(mb_strpos($window, 'Номер или ссылка на документ') !== false && mb_strpos($window, 'Номер документа в ЭДО') === false
            && mb_strpos($window, 'Необязательно. Если есть — ссылка на документ у оператора или его идентификатор.') !== false,
            'окно второй подписи: поле «Номер или ссылка на документ» с подсказкой «Необязательно…»');
        $request('cms/admin-cms-contract/sign-party', $edoPk, ['ContractAction' => ['date' => (string)$day, 'files' => '', 'proof' => 'edo', 'edo_operator' => '', 'edo_external_id' => 'D-0']]);
        $expect(!$row($edo)->signed_party_at, 'POST второй подписи с ЭДО без оператора: отказ');
        $request('cms/admin-cms-contract/sign-party', $edoPk, ['ContractAction' => ['date' => (string)$day, 'files' => '']]);
        $expect(!$row($edo)->signed_party_at, 'POST второй подписи без подтверждения: отказ');
        $docUrl = 'https://diadoc.kontur.ru/Document/Show?letterId=77&documentId=D-77';
        $request('cms/admin-cms-contract/sign-party', $edoPk, ['ContractAction' => ['date' => (string)$day, 'files' => '', 'proof' => 'edo', 'edo_operator' => 'Диадок', 'edo_external_id' => $docUrl]]);
        $signed = $row($edo);
        $edoSend = $signed->edoDocument();
        $expect($signed->status === CmsContract::STATUS_ACTIVE && $signed->signed_party_at && $edoSend && $edoSend->edo_external_id === $docUrl
            && (int)CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$edo->id])->count() === 1 && !$signed->getContractFiles()->andWhere(['role' => \skeeks\cms\models\CmsContractFile::SIGNED_ROLES])->exists(),
            'POST второй подписи с ЭДО в окне: договор действует, отправка через ЭДО записана, подписанного экземпляра нет');
        [, $card] = $request('cms/admin-cms-contract/view', $edoPk);
        $expect(preg_match('~<a [^>]*href="'.preg_quote(\yii\helpers\Html::encode($docUrl), '~').'"[^>]*>~u', $card, $anchor) === 1 && mb_strpos($anchor[0], 'target="_blank"') !== false, 'карточка: ссылка на документ ЭДО в истории отправок — ссылкой в новом окне');
        // The number is optional: the second signature with ЭДО and the operator alone makes the contract active.
        $bareEdo = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'ЭДО-БЕЗ-НОМЕРА-'.$uniq]);
        $barePk = ['pk' => (int)$bareEdo->id];
        $request('cms/admin-cms-contract/sign-our', $barePk, ['ContractAction' => ['date' => (string)$day, 'files' => '']]);
        $request('cms/admin-cms-contract/sign-party', $barePk, ['ContractAction' => ['date' => (string)$day, 'files' => '', 'proof' => 'edo', 'edo_operator' => 'diadoc', 'edo_external_id' => '']]);
        $expect($row($bareEdo)->status === CmsContract::STATUS_ACTIVE && $row($bareEdo)->edoDocument() && $row($bareEdo)->edoDocument()->edo_external_id === null,
            'POST второй подписи с ЭДО и оператором без номера: договор действует');
        $edoDraft = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'ШАГИ-ЭДО-2-'.$uniq, 'text_file' => false]);
        [, $window] = $request('cms/admin-cms-contract/sent', ['pk' => (int)$edoDraft->id]);
        $expect(mb_strpos($window, 'data-sx-send-need="edo"') !== false && mb_strpos($window, 'data-sx-send-need="file"') !== false
            && mb_strpos($window, 'приложите текст договора — подписанный экземпляр не нужен') !== false && mb_strpos($window, 'файл прикладывать не обязательно') === false,
            'Д1-15: окно отправки без файла договора — файл обязателен при любом способе, при ЭДО сказано, что подписанный экземпляр не нужен');
        // Д1-15: through ЭДО too the contract itself must be in the CRM — the mark is refused, the steps are not done.
        $request('cms/admin-cms-contract/sent', ['pk' => (int)$edoDraft->id], ['ContractAction' => $byEdo + ['edo_operator' => 'СБИС', 'edo_external_id' => 'S-5']]);
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$edoDraft->id]);
        $expect(!$row($edoDraft)->sent_at && mb_strpos($card, contractReviewFirstStep($edoDraft)) !== false && mb_strpos($card, 'Документ в ЭДО:') === false
            && mb_substr_count($card, 'sx-contract-step sx-contract-step--done') === 0,
            'Д1-15: POST отметки ЭДО с номером без файла договора — отказ; в карточке первый шаг «'.contractReviewFirstStep($edoDraft).'», выполненных шагов нет');
        $request('cms/admin-cms-contract/sent', ['pk' => (int)$edoDraft->id], ['ContractAction' => ['files' => [$stand->token('edo-sent.docx')], 'edo_operator' => 'СБИС', 'edo_external_id' => 'S-5'] + $byEdo]);
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$edoDraft->id]);
        $expect($row($edoDraft)->sent_at && mb_substr_count($card, 'sx-contract-step sx-contract-step--done') === 2 && !$row($edoDraft)->roleFileIds(CmsContractFile::ROLE_SIGNED_BOTH),
            'Д1-15: с файлом договора, приложенным в окне, отметка ЭДО принята — два шага выполнены, подписанный экземпляр не понадобился');
        // A contract marked before the rule (sent and signed without its file): the card warns, the steps are not done.
        $legacy = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'БЕЗ-ФАЙЛА-'.$uniq, 'text_file' => false]);
        \Yii::$app->db->createCommand()->update(CmsContract::tableName(), ['sent_at' => $day, 'send_method' => CmsContractSend::METHOD_EDO, 'signed_our_at' => $day], ['id' => $legacy->id])->execute();
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$legacy->id]);
        $expect(mb_strpos($card, 'data-sx-contract-no-file') !== false && mb_strpos($card, 'нет файла') !== false && mb_substr_count($card, 'sx-contract-step sx-contract-step--done') === 0,
            'Д1-15: прежний договор с отметками без файла — в карточке предупреждение «нет файла», шаги выполненными не показаны');
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$edoDraft->id]);
        $expect(mb_strpos($card, 'data-sx-contract-no-file') === false, 'Д1-15: у договора с файлом предупреждения нет');
        // The operator is chosen from the common list (step Д1-9): a select in the windows, the name in the card.
        [, $window] = $request('cms/admin-cms-contract/sent', ['pk' => (int)$edoDraft->id]);
        $expect(preg_match('~<select[^>]*name="ContractAction\[edo_operator\]"~u', $window) === 1 && mb_strpos($window, '<option value="diadoc"') !== false
            && mb_strpos($window, '<option value="other"') !== false && mb_strpos($window, 'name="ContractAction[edo_operator_name]"') !== false
            && preg_match('~<option value="sbis" selected~u', $window) === 1,
            'окно отправки: оператор — выпадающий список со справочником и «Другой», подставлен оператор последней отправки');
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$edoDraft->id]);
        $expect(mb_strpos($card, 'СБИС (Saby) № S-5') !== false && $row($edoDraft)->getSends()->one()->edo_operator === 'sbis', 'история отправок показывает название, хранится код');

        // A hidden contract: the window and the POST answer as for a missing one, nothing is attached.
        $stand->actAs($admin);
        $foreign = $stand->contract(['cms_company_id' => $hidden->id, 'worker_id' => $admin->id, 'number' => 'ШАГИ-ЧУЖОЙ-'.$uniq, 'text_file' => false]);
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$main->id]);
        $expect(mb_strpos($card, '<ol class="sx-contract-steps"') === false, 'у действующего договора подсказки шагов нет');
        $child = $stand->contract(['parent_id' => $main->id, 'child_kind' => CmsContract::CHILD_APPENDIX, 'number' => 'ШАГИ-ПРИЛ-'.$uniq, 'text_file' => false]);
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$child->id]);
        $expect(mb_strpos($card, 'Прикрепите текст документа') !== false && mb_strpos($card, 'Прикрепите текст договора') === false, 'у приложения шаги говорят «документ»');
        $stand->actAs($worker);
        [$code] = $request('cms/admin-cms-contract/attach', ['pk' => (int)$foreign->id], ['ContractAction' => ['files' => [$stand->token('foreign.docx')]]]);
        $expect($code === '404' && !$foreign->getContractFiles()->exists(), 'прикрепление к недоступному договору: 404, файла нет');
    });

    // --------------------------------------------------------------- Д1-7
    $section('Д1-7. файлы без выбора вида: форма, карточка, окна', function () use ($expect, $request, $stand, $admin, $worker, $deal, $row, $uniq, $day) {
        $own = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'ВИД-'.$uniq, 'text_file' => false]);
        $pk = ['pk' => (int)$own->id];
        $request('cms/admin-cms-contract/update', $pk, ['CmsContract' => ['number' => $own->number, 'newFiles' => [$stand->token('text.docx')]]]);
        $textIds = $row($own)->roleFileIds(CmsContractFile::ROLE_DRAFT);
        $expect(count($textIds) === 1, 'POST формы с файлом без вида: текст договора');
        $request('cms/admin-cms-contract/update', $pk, ['CmsContract' => ['number' => $own->number, 'newFiles' => [$stand->token('letter.pdf')], 'newFilesOther' => '1']]);
        $otherIds = $row($own)->roleFileIds(CmsContractFile::ROLE_OTHER);
        $expect(count($otherIds) === 1 && count($row($own)->roleFileIds(CmsContractFile::ROLE_DRAFT)) === 1, 'POST формы с галочкой «Это не текст договора»: «Другое»');

        [, $form] = $request('cms/admin-cms-contract/update', $pk);
        $expect(mb_strpos($form, 'CmsContract[newFilesRole]') === false && mb_strpos($form, 'удалить файл —') === false && mb_strpos($form, '<select name="CmsContract[fileRoles]') === false,
            'форма: нет поля «Что это за файлы» и списков вида у файлов');
        $expect(mb_strpos($form, 'CmsContract[newFilesOther]') !== false && mb_substr_count($form, 'data-sx-contract-file-remove') >= 2
            && mb_strpos($form, 'name="CmsContract[fileRoles]['.$textIds[0].']" value=""') !== false, 'форма: галочка, кнопка удаления у каждого файла, пустая отметка по умолчанию');
        $expect(mb_strpos($form, 'sx-contract-form-file__kind" data-kind="Договор"') !== false && mb_strpos($form, 'data-kind="Другое"') !== false, 'форма: подписи «Договор» и «Другое»');

        [, $card] = $request('cms/admin-cms-contract/view', $pk);
        $expect(mb_strpos($card, '<div class="sx-contract-label">Договор</div>') !== false && mb_strpos($card, '<div class="sx-contract-label">Другое</div>') !== false
            && mb_strpos($card, '<div class="sx-contract-label">Проект</div>') === false, 'карточка: файлы под подписями «Договор» и «Другое», слова «Проект» нет');
        $expect(mb_strpos($card, 'admin-cms-contract/attach-signed') === false, 'карточка черновика: кнопки «Подписанный экземпляр» нет');
        [, $window] = $request('cms/admin-cms-contract/attach', $pk);
        $expect(mb_strpos($window, 'ContractAction[role]') === false && mb_strpos($window, 'ContractAction[other]') !== false, 'окно «Прикрепить файл»: выбора вида нет, есть галочка');
        [, $window] = $request('cms/admin-cms-contract/sent', $pk);
        $expect(mb_strpos($window, 'letter.pdf') === false && mb_strpos($window, 'text.docx') !== false, 'окно отправки: файл «Другое» не предлагается');
        [$code] = $request('cms/admin-cms-contract/attach-signed', $pk, ['ContractAction' => ['files' => [$stand->token('early.pdf')]]]);
        $expect($code !== '200' || !$row($own)->roleFileIds(CmsContractFile::ROLE_SIGNED_BOTH), 'POST «Подписанный экземпляр» черновику: не принят');

        // The removal button posts the mark for its file only.
        $request('cms/admin-cms-contract/update', $pk, ['CmsContract' => ['number' => $own->number, 'newFiles' => '', 'fileRoles' => [$otherIds[0] => CmsContract::FILE_DELETE, $textIds[0] => '']]]);
        $expect(!$row($own)->roleFileIds(CmsContractFile::ROLE_OTHER) && $row($own)->roleFileIds(CmsContractFile::ROLE_DRAFT) === $textIds
            && CmsStorageFile::findOne($otherIds[0]) && in_array((int)$otherIds[0], \skeeks\cms\contract\ContractFileRemoval::pending(), true),
            // Д1-13: the test runs inside a transaction — the file itself leaves the storage after the commit.
            'POST формы с отметкой удаления: связь с файлом убрана (сам файл ждёт фиксации транзакции), соседний остался');

        // A contract signed by both sides: the card button, and the last signed copy stays.
        $stand->actAs($admin);
        $signed = $stand->contract(['cms_company_id' => $deal->id, 'worker_id' => $worker->id, 'number' => 'ВИД-ПОДП-'.$uniq, 'status' => CmsContract::STATUS_ACTIVE]);
        $stand->actAs($worker);
        $signedPk = ['pk' => (int)$signed->id];
        [, $card] = $request('cms/admin-cms-contract/view', $signedPk);
        $expect(mb_strpos($card, 'admin-cms-contract/attach-signed') !== false, 'карточка действующего договора: кнопка «Подписанный экземпляр»');
        $request('cms/admin-cms-contract/attach-signed', $signedPk, ['ContractAction' => ['files' => [$stand->token('both.pdf')]]]);
        $bothIds = $row($signed)->roleFileIds(CmsContractFile::ROLE_SIGNED_BOTH);
        $expect(count($bothIds) === 1 && $row($signed)->hasSignProof(), 'POST «Подписанный экземпляр»: файл подписанный обеими, подтверждение есть');
        $request('cms/admin-cms-contract/update', $signedPk, ['CmsContract' => ['number' => $signed->number, 'newFiles' => '', 'fileRoles' => [$bothIds[0] => CmsContract::FILE_DELETE]]]);
        $expect($row($signed)->roleFileIds(CmsContractFile::ROLE_SIGNED_BOTH) === $bothIds, 'POST удаления последнего подписанного экземпляра: файл остался');
        [, $card] = $request('cms/admin-cms-contract/view', $signedPk);
        $expect(mb_strpos($card, '<div class="sx-contract-label">Подписанный экземпляр</div>') !== false, 'карточка: подпись «Подписанный экземпляр»');
    });

    // --------------------------------------------------------------- Д1-8
    $section('Д1-8. ЭДО: отправка и наша подпись одним действием', function () use ($expect, $request, $stand, $admin, $worker, $deal, $row, $uniq, $day) {
        $own = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'ЭДО-РАЗ-'.$uniq]);
        $pk = ['pk' => (int)$own->id];
        [, $card] = $request('cms/admin-cms-contract/view', $pk);
        $expect(mb_strpos($card, 'Через ЭДО: подпишите и отправьте у оператора') !== false && mb_strpos($card, 'печать и скан не нужны') !== false
            && mb_strpos($card, 'Почтой или на бумаге: подпишите, приложите скан') !== false, 'шаги черновика называют оба пути и говорят, что при ЭДО печать и скан не нужны');
        [, $window] = $request('cms/admin-cms-contract/sent', $pk);
        $expect(preg_match('~<input type="checkbox"[^>]*name="ContractAction\[sign_our\]"[^>]*checked~u', $window) === 1
            || preg_match('~name="ContractAction\[sign_our\]"[^>]*checked~u', $window) === 1, 'окно отправки: галочка «Подписан нами при отправке» есть и включена');
        $edo = ['date' => (string)$day, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'R-1', 'files' => ''];
        $request('cms/admin-cms-contract/sent', $pk, ['ContractAction' => $edo + ['sign_our' => '1']]);
        $saved = $row($own);
        $expect((int)$saved->sent_at === $day && (int)$saved->signed_our_at === $day && !$saved->signed_party_at && $saved->status === CmsContract::STATUS_DRAFT
            && (int)CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$own->id])->count() === 1 && !$saved->getContractFiles()->andWhere(['role' => \skeeks\cms\models\CmsContractFile::SIGNED_ROLES])->exists(),
            'POST отправки через ЭДО с галочкой: отправка и наша подпись, без файла');
        [, $card] = $request('cms/admin-cms-contract/view', $pk);
        $expect(mb_strpos($card, 'Дождитесь подписи контрагента в ЭДО и отметьте её') !== false, 'после этого третий шаг — «Дождитесь подписи контрагента в ЭДО и отметьте её»');
        [, $window] = $request('cms/admin-cms-contract/sent', $pk);
        $expect(mb_strpos($window, 'ContractAction[sign_our]') === false, 'у подписанного нами договора галочки в окне отправки нет');
        [, $window] = $request('cms/admin-cms-contract/sign-party', $pk);
        $expect(mb_strpos($window, 'ContractAction[proof]') === false && mb_strpos($window, 'подписанный экземпляр лежит у оператора') !== false,
            'окно подписи контрагента после отправки через ЭДО: файл не нужен, выбора подтверждения нет');

        $plain = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'ЭДО-РАЗ-2-'.$uniq]);
        $request('cms/admin-cms-contract/sent', ['pk' => (int)$plain->id], ['ContractAction' => ['edo_external_id' => 'R-2', 'sign_our' => '0'] + $edo]);
        $expect($row($plain)->sent_at && !$row($plain)->signed_our_at, 'POST отправки через ЭДО без галочки: только отправка');
        [, $window] = $request('cms/admin-cms-contract/sign-our', ['pk' => (int)$plain->id]);
        $expect(mb_strpos($window, 'Прикладывать не нужно') !== false, 'окно «Подписан нами» после отправки через ЭДО: подсказка, что файл не нужен');
        $mail = $stand->contract(['cms_company_id' => $deal->id, 'number' => 'ЭДО-РАЗ-3-'.$uniq]);
        $request('cms/admin-cms-contract/sent', ['pk' => (int)$mail->id], ['ContractAction' => ['date' => (string)$day, 'method' => CmsContractSend::METHOD_EMAIL, 'sign_our' => '1',
            'files' => [$stand->token('mail.pdf')]]]);
        $expect($row($mail)->sent_at && !$row($mail)->signed_our_at, 'POST отправки почтой с оставшейся галочкой: подпись не отмечена');
    });

    // ----------------------------------------------------- Д1-8, addition
    $section('Д1-8. реквизиты сторон и место блока «Файлы»', function () use ($expect, $request, $stand, $admin, $worker, $access, $row, $uniq, $day) {
        $stand->actAs($admin);
        $bare = $stand->company('без реквизитов '.$uniq);
        $access->grantLink('company', (int)$bare->id, (int)$worker->id, CrmAccess::LEVEL_DEAL);
        $access->resetMemo();
        $stand->actAs($worker);
        [, $form] = $request('cms/admin-cms-contract/create', ['CmsContract' => ['cms_company_id' => (int)$bare->id]]);
        $expect(mb_strpos($form, 'У стороны нет реквизитов') !== false && mb_strpos($form, 'admin-cms-company/view') !== false, 'форма: у стороны нет реквизитов — заметное предупреждение со ссылкой на карточку компании');
        $files = mb_strpos($form, 'CmsContract[newFiles]');
        $term = mb_strpos($form, 'name="CmsContract[start_at]"');
        $subject = mb_strpos($form, 'name="CmsContract[subject]"');
        $side = mb_strpos($form, 'name="CmsContract[contractor_id]"');
        $expect($files !== false && $term !== false && $subject < $files && $side < $files && $files < $term, 'форма: блок «Файлы» — сразу под сторонами и предметом, выше срока');
        $request('cms/admin-cms-contract/create', [], ['CmsContract' => ['cms_company_id' => (int)$bare->id, 'cms_contract_type_id' => (int)$stand->type()->id, 'number' => 'РЕКВ-'.$uniq]]);
        $draft = CmsContract::find()->andWhere(['number' => 'РЕКВ-'.$uniq])->one();
        $expect($draft && !$draft->contractor_id && $draft->our_contractor_id && !$draft->getContractFiles()->exists(), 'POST создания без реквизитов и без файла: черновик сохранён, наши реквизиты подставлены');
        if (!$draft) {
            return;
        }
        $pk = ['pk' => (int)$draft->id];
        [, $card] = $request('cms/admin-cms-contract/view', $pk);
        $expect(mb_strpos($card, 'class="sx-contract-warning"') !== false && mb_strpos($card, 'Укажите реквизиты контрагента в договоре') !== false
            && mb_strpos($card, 'admin-cms-contract/sent') !== false, 'карточка: предупреждение о реквизитах, кнопки отметок на месте');
        [, $window] = $request('cms/admin-cms-contract/sent', $pk);
        $expect(mb_strpos($window, 'Укажите реквизиты контрагента в договоре') !== false, 'окно отправки сразу объясняет отказ');
        $request('cms/admin-cms-contract/sent', $pk, ['ContractAction' => ['date' => (string)$day, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'Q-1', 'sign_our' => '1', 'files' => '']]);
        $request('cms/admin-cms-contract/sign-our', $pk, ['ContractAction' => ['date' => (string)$day, 'files' => '']]);
        $expect(!$row($draft)->sent_at && !$row($draft)->signed_our_at && !CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$draft->id])->exists(), 'POST отправки и подписи без реквизитов: ничего не записано');

        // Requisites appear at the side: the only ones are chosen by the form itself; then the marks pass.
        $stand->actAs($admin);
        $first = $stand->contractor(['name' => 'ООО «Появились»'], $bare);
        $stand->actAs($worker);
        [, $form] = $request('cms/admin-cms-contract/update', $pk);
        $expect(preg_match('~<option value="'.(int)$first->id.'" selected~u', $form) === 1 && mb_strpos($form, 'У стороны нет реквизитов') === false, 'форма: единственные реквизиты показаны выбранными, предупреждения нет');
        $request('cms/admin-cms-contract/update', $pk, ['CmsContract' => ['number' => $draft->number, 'newFiles' => '']]);
        $expect((int)$row($draft)->contractor_id === (int)$first->id, 'POST формы без поля реквизитов: единственные подставлены');
        $request('cms/admin-cms-contract/sent', $pk, ['ContractAction' => ['date' => (string)$day, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'Диадок', 'edo_external_id' => 'Q-1', 'files' => [$stand->token('rekv-text.docx')]]]);
        $expect((bool)$row($draft)->sent_at && $row($draft)->contractor_name === 'ООО «Появились»', 'с реквизитами и файлом договора отправка отмечается, стороны зафиксированы');
        // Several requisites: a new contract of this side asks to choose.
        $stand->actAs($admin);
        $stand->contractor(['name' => 'ООО «Ещё одни»'], $bare);
        $stand->actAs($worker);
        $request('cms/admin-cms-contract/create', [], ['CmsContract' => ['cms_company_id' => (int)$bare->id, 'cms_contract_type_id' => (int)$stand->type()->id, 'number' => 'РЕКВ-2-'.$uniq]]);
        $expect(!CmsContract::find()->andWhere(['number' => 'РЕКВ-2-'.$uniq])->exists(), 'POST создания при нескольких реквизитах без выбора: не сохранён');
        [, $form] = $request('cms/admin-cms-contract/update', $pk);
        $expect(mb_strpos($form, 'Стороны зафиксированы') !== false && preg_match('~name="CmsContract\[contractor_id\]"[^>]*disabled~u', $form) === 1, 'форма зафиксированного договора: заполненные реквизиты закрыты');
    });

    // --------------------------------------------------------------- Д1-10
    $section('Д1-10. замена договора, смена сторон, основание счёта', function () use ($expect, $request, $stand, $admin, $worker, $access, $service, $row, $uniq, $day, $db) {
        $stand->actAs($admin);
        $company = $stand->company('замена '.$uniq);
        $party = $stand->contractor(['name' => 'ООО «Замена '.$uniq.'»'], $company);
        $access->grantLink('company', (int)$company->id, (int)$worker->id, CrmAccess::LEVEL_DEAL);
        $access->resetMemo();
        // The old contract is the administrator's (hidden with «Свои сделки»), the new one is the employee's.
        $old = $stand->contract(['cms_company_id' => $company->id, 'contractor_id' => $party->id, 'worker_id' => $admin->id, 'number' => 'СТАР-'.$uniq,
            'status' => CmsContract::STATUS_ACTIVE, 'start_at' => $day - 100 * 86400]);
        $new = $stand->contract(['cms_company_id' => $company->id, 'contractor_id' => $party->id, 'worker_id' => $worker->id, 'number' => 'НОВ-'.$uniq,
            'replaces_contract_id' => $old->id]);
        [, $form] = $request('cms/admin-cms-contract/update', ['pk' => (int)$new->id]);
        $expect(mb_strpos($form, 'прежний прекратится днём раньше его начала') !== false, 'форма: подсказка у «Заменяет договор» говорит, когда прекратится прежний');
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$old->id]);
        $expect(mb_strpos($card, 'действует как прежде') !== false && mb_strpos($card, 'admin-cms-contract/unreplace') === false,
            'карточка старого, пока новый — черновик: действует как прежде, кнопки «Отменить замену» нет');
        $service->signOur($new, $day, [$stand->token('new-our.pdf')]);
        $stand->actAs($worker);
        $expect(!CmsContract::find()->forManager()->andWhere([CmsContract::tableName().'.id' => (int)$old->id])->exists(), 'заготовка: сотрудник не видит старый договор');
        $request('cms/admin-cms-contract/sign-party', ['pk' => (int)$new->id], ['ContractAction' => ['date' => (string)$day, 'files' => [$stand->token('new-both.pdf')]]]);
        $expect($row($new)->status === CmsContract::STATUS_ACTIVE && (int)$row($old)->replaced_end_at === CmsContract::dayBefore($day),
            'POST второй подписи сотрудником без доступа к старому: новый действует, старый прекращён днём раньше');
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$new->id]);
        $expect(mb_strpos($card, 'СТАР-'.$uniq) === false && mb_strpos($card, 'Заменяет договор, который вам недоступен') !== false,
            'карточка нового у сотрудника: старый договор не назван');
        [$code] = $request('cms/admin-cms-contract/view', ['pk' => (int)$old->id]);
        $expect($code !== '200', 'карточка старого сотруднику по-прежнему недоступна ('.$code.')');
        [$code] = $request('cms/admin-cms-contract/unreplace', ['pk' => (int)$old->id]);
        $expect($code !== '200', 'окно «Отменить замену» чужого договора сотруднику недоступно ('.$code.')');

        $stand->actAs($admin);
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$old->id]);
        $expect(mb_strpos($card, '>Заменён<') !== false && mb_strpos($card, 'НОВ-'.$uniq) !== false && mb_strpos($card, 'другим договором с '.CmsContract::formatDay($day)) !== false
            && mb_strpos($card, 'admin-cms-contract/unreplace') === false,
            'карточка старого: состояние «Заменён», дата, ссылка на новый; «Отменить замену» нет, пока новый действует');
        $request('cms/admin-cms-contract/unreplace', ['pk' => (int)$old->id], ['ContractAction' => ['comment' => '']]);
        $expect($row($old)->replaced_end_at !== null, 'POST «Отменить замену», пока новый действует: отклонён');
        // A replaced contract has no «Заявлен отказ» and «Расторгнуть»: no buttons, no windows, no POST.
        $expect(mb_strpos($card, 'admin-cms-contract/refuse') === false && mb_strpos($card, 'admin-cms-contract/terminate') === false,
            'карточка заменённого договора: кнопок «Заявлен отказ» и «Расторгнуть» нет');
        [$refuseCode] = $request('cms/admin-cms-contract/refuse', ['pk' => (int)$old->id]);
        [$terminateCode] = $request('cms/admin-cms-contract/terminate', ['pk' => (int)$old->id]);
        $expect($refuseCode !== '200' && $terminateCode !== '200', 'окна отказа и расторжения заменённого договора не открываются ('.$refuseCode.', '.$terminateCode.')');
        $request('cms/admin-cms-contract/refuse', ['pk' => (int)$old->id], ['ContractAction' => ['date' => (string)$day, 'side' => 'our', 'ends_at' => (string)($day + 30 * 86400)]]);
        $request('cms/admin-cms-contract/terminate', ['pk' => (int)$old->id], ['ContractAction' => ['date' => (string)$day, 'reason' => 'проверка']]);
        $expect($row($old)->status === CmsContract::STATUS_ACTIVE && !$row($old)->refusal_at && !$row($old)->terminated_at, 'POST отказа и расторжения заменённого договора: отклонены');
        [, $window] = $request('cms/admin-cms-contract/reopen', ['pk' => (int)$new->id]);
        $expect(mb_strpos($window, 'сам не восстановится') !== false && mb_strpos($window, 'подтверждать перестанут') !== false && mb_strpos($window, 'СТАР-'.$uniq) === false,
            'окно «Вернуть в работу» нового: предупреждает о старом договоре (не называя его) и о подтверждениях');
        $request('cms/admin-cms-contract/reopen', ['pk' => (int)$new->id], ['ContractAction' => ['comment' => '']]);
        $expect($row($new)->status === CmsContract::STATUS_DRAFT && $row($old)->replaced_end_at !== null, 'POST возврата нового в работу: старый сам не восстановлен');
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$old->id]);
        $expect(mb_strpos($card, 'admin-cms-contract/unreplace') !== false && mb_strpos($card, 'Заменивший договор сейчас не действует') !== false,
            'карточка старого после возврата нового: подсказка и кнопка «Отменить замену»');
        [, $window] = $request('cms/admin-cms-contract/unreplace', ['pk' => (int)$old->id]);
        $expect(mb_strpos($window, 'Отметка о замене будет снята') !== false, 'окно «Отменить замену» говорит, что произойдёт');
        $request('cms/admin-cms-contract/unreplace', ['pk' => (int)$old->id], ['ContractAction' => ['comment' => '']]);
        $expect($row($old)->replaced_end_at === null && $row($old)->getState() === CmsContract::STATE_ACTIVE, 'POST «Отменить замену»: договор снова действует');
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$old->id]);
        $expect(mb_strpos($card, 'admin-cms-contract/refuse') !== false && mb_strpos($card, 'admin-cms-contract/terminate') !== false,
            'после отмены замены кнопки «Заявлен отказ» и «Расторгнуть» снова есть');

        // The sides of the reopened contract are changed through the form: the earlier copies are marked.
        $other = $stand->contractor(['name' => 'ООО «Другие реквизиты '.$uniq.'»'], $company);
        $request('cms/admin-cms-contract/update', ['pk' => (int)$new->id], ['CmsContract' => ['number' => 'НОВ-'.$uniq, 'contractor_id' => (string)$other->id, 'newFiles' => '']]);
        $expect((int)$row($new)->contractor_id === (int)$other->id && !$row($new)->hasSignProof(), 'POST формы со сменой реквизитов стороны: подтверждение подписи снято');
        [, $card] = $request('cms/admin-cms-contract/view', ['pk' => (int)$new->id]);
        $expect(mb_substr_count($card, 'до смены сторон') >= 2, 'карточка: прежние подписанные экземпляры помечены «до смены сторон»');
        $request('cms/admin-cms-contract/sign-our', ['pk' => (int)$new->id], ['ContractAction' => ['date' => (string)$day, 'files' => '']]);
        $request('cms/admin-cms-contract/sign-party', ['pk' => (int)$new->id], ['ContractAction' => ['date' => (string)$day, 'files' => '']]);
        $expect((bool)$row($new)->signed_our_at && !$row($new)->signed_party_at, 'POST второй подписи без нового экземпляра после смены сторон: отклонён');

        // The basis of a bill: written when the bill is issued, shown in its card, «Обновить основание».
        if (!class_exists('\skeeks\cms\shop\contract\BillContracts') || !\skeeks\cms\shop\contract\BillContracts::hasRecordColumn()) {
            echo "skip  cms-shop без записи основания счёта\n";

            return;
        }
        $basisContract = $stand->contract(['cms_company_id' => $company->id, 'contractor_id' => $party->id, 'number' => 'ОСН-СЧ-'.$uniq, 'contract_date' => '2026-08-01']);
        $db->createCommand()->insert('cms_deal', [
            'created_at' => time(), 'start_at' => time(), 'cms_deal_type_id' => (int)$db->createCommand('SELECT id FROM cms_deal_type ORDER BY id LIMIT 1')->queryScalar(),
            'cms_company_id' => $company->id, 'name' => 'Услуга '.$uniq, 'description' => '', 'amount' => 1000, 'currency_code' => 'RUB', 'is_periodic' => 0,
            'is_active' => 1, 'is_auto' => 0, 'cms_contract_id' => $basisContract->id,
        ])->execute();
        $dealId = (int)$db->getLastInsertID();
        $bill = new \skeeks\cms\shop\models\ShopBill();
        $bill->shop_pay_system_id = (int)$db->createCommand('SELECT shop_pay_system_id FROM shop_bill ORDER BY id DESC LIMIT 1')->queryScalar();
        $bill->cms_company_id = $company->id;
        $bill->currency_code = 'RUB';
        $bill->amount = 1000;
        $bill->description = 'Проверка основания '.$uniq;
        $seller = \skeeks\cms\models\CmsContractor::find()->our()->one();
        $bill->receiver_contractor_id = $seller ? $seller->id : null;
        $bill->sender_contractor_id = $party->id;
        $bill->deals = [$dealId];
        $bill->billItemsData = [['name' => 'Строка', 'price' => 1000, 'quantity' => 1, 'amount' => 1000]];
        if (!$bill->save()) {
            throw new RuntimeException('bill: '.json_encode($bill->errors, JSON_UNESCAPED_UNICODE));
        }
        [, $card] = $request('cms/admin-cms-bill/view', ['pk' => (int)$bill->id]);
        $expect(mb_strpos($card, 'Основание в счёте:') !== false && mb_strpos($card, 'счёт печатается без основания') !== false
            && mb_strpos($card, 'admin-cms-bill/contract-basis') !== false && mb_strpos($card, 'записано при выставлении') !== false,
            'карточка счёта, выставленного до подписания договора: основания-договора нет, запись и кнопка «Обновить основание»');
        // The contract is signed later.
        $service->markSent($basisContract, ['sent_at' => $day, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'edo_external_id' => 'B-'.$uniq, 'sign_our' => true]);
        $service->signParty($basisContract, $day);
        [, $card] = $request('cms/admin-cms-bill/view', ['pk' => (int)$bill->id]);
        $expect(mb_strpos($card, 'счёт печатается без основания') !== false && mb_strpos($card, 'Нажмите «Обновить основание»') !== false,
            'договор подписан позже: счёт остаётся без основания-договора, у договора подсказка');
        $logs = static fn() => (int)\skeeks\cms\models\CmsLog::find()->andWhere(['model_code' => $bill->skeeksModelCode, 'model_id' => (int)$bill->id])
            ->andWhere(['like', 'comment', 'Основание счёта обновлено'])->count();
        $request('cms/admin-cms-bill/contract-basis', ['pk' => (int)$bill->id]);
        $expect(\skeeks\cms\shop\contract\BillContracts::billText(\skeeks\cms\shop\models\ShopBill::findOne((int)$bill->id)) === '' && $logs() === 0,
            'GET «Обновить основание» ничего не меняет');
        $request('cms/admin-cms-bill/contract-basis', ['pk' => (int)$bill->id], []);
        $text = \skeeks\cms\shop\contract\BillContracts::billText(\skeeks\cms\shop\models\ShopBill::findOne((int)$bill->id));
        $expect($text === 'Договор №ОСН-СЧ-'.$uniq.' от 01.08.2026' && $logs() === 1, 'POST «Обновить основание»: основание записано заново ('.$text.'), запись в ленте счёта');
        $log = \skeeks\cms\models\CmsLog::find()->andWhere(['model_code' => $bill->skeeksModelCode, 'model_id' => (int)$bill->id])->andWhere(['like', 'comment', 'Основание счёта обновлено'])->one();
        $expect($log && mb_strpos($log->comment, 'ОСН-СЧ-') === false, 'запись в ленте счёта номер договора не называет');
        [, $card] = $request('cms/admin-cms-bill/view', ['pk' => (int)$bill->id]);
        $expect(mb_strpos($card, 'Договор №ОСН-СЧ-'.$uniq.' от 01.08.2026') !== false, 'карточка счёта называет записанное основание');
        $service->terminate($row($basisContract), $day, 'проверка');
        [, $card] = $request('cms/admin-cms-bill/view', ['pk' => (int)$bill->id]);
        $expect(mb_strpos($card, 'Договор №ОСН-СЧ-'.$uniq.' от 01.08.2026') !== false && mb_strpos($card, 'Основание записано при выставлении счёта и печатается') !== false,
            'договор расторгнут: карточка счёта показывает прежнее записанное основание и говорит, что оно печатается');
    });

    // --------------------------------------------------------------- Д1-11
    $section('Д1-11. скрытые ID в формах, чужие реквизиты, номер договора в форме документа', function () use ($expect, $request, $stand, $admin, $worker, $access, $service, $row, $main, $addendum, $deal, $hidden, $uniq, $day, $db) {
        $stand->actAs($worker);
        $mainId = (int)$main->id;
        $hasId = static fn(string $html, int $id): bool => (bool)preg_match('~value=(?:"|\\\\")'.$id.'(?:"|\\\\")~', $html);
        // Б5. The form of his agreement to a contract he does not see does not carry the id of that contract.
        [$code, $form] = $request('cms/admin-cms-contract/update', ['pk' => (int)$addendum->id]);
        $expect($code === '200' && !$hasId($form, $mainId) && mb_strpos($form, 'CmsContract[parent_id]') === false,
            'Б5: форма своего соглашения к недоступному договору не содержит его ID');
        $request('cms/admin-cms-contract/update', ['pk' => (int)$addendum->id], ['CmsContract' => ['number' => 'ДС-'.$uniq, 'subject' => 'правка без parent_id', 'newFiles' => '']]);
        $expect((int)$row($addendum)->parent_id === $mainId && $row($addendum)->subject === 'правка без parent_id', 'Б5: сохранение такой формы оставляет документ при своём договоре');
        $stand->actAs($admin);
        [, $newChild] = $request('cms/admin-cms-contract/create', ['CmsContract' => ['parent_id' => $mainId, 'child_kind' => CmsContract::CHILD_APPENDIX]]);
        $expect($hasId($newChild, $mainId), 'Б5: новый документ, открытый из карточки договора сотрудником, который договор видит, свой договор называет');

        // Б5. The window «Договор услуги»: a hidden current contract is «оставить текущий», never its id.
        if (CmsDeal::hasContractColumn()) {
            $db->createCommand()->insert('cms_deal', [
                'created_at' => time(), 'start_at' => time(), 'cms_deal_type_id' => (int)$db->createCommand('SELECT id FROM cms_deal_type ORDER BY id LIMIT 1')->queryScalar(),
                'cms_company_id' => $deal->id, 'name' => 'Услуга под скрытым договором '.$uniq, 'description' => '', 'amount' => 1000, 'currency_code' => 'RUB', 'is_periodic' => 0,
                'is_active' => 1, 'is_auto' => 0, 'cms_contract_id' => $mainId, 'created_by' => (int)$worker->id,
            ])->execute();
            $serviceId = (int)$db->getLastInsertID();
            $stand->actAs($worker);
            [$code, $window] = $request('cms/admin-cms-deal/contract', ['pk' => $serviceId]);
            $expect($code === '200' && !$hasId($window, $mainId) && mb_strpos($window, 'Текущий договор (вам недоступен)') !== false && $hasId(str_replace('keep', '999999001', $window), 999999001),
                'Б5: окно «Договор услуги» — недоступный текущий договор без ID, значением «оставить текущий» ('.$code.')');
            $request('cms/admin-cms-deal/contract', ['pk' => $serviceId], ['DynamicModel' => ['cms_contract_id' => 'keep']]);
            $expect((int)$db->createCommand('SELECT cms_contract_id FROM cms_deal WHERE id = '.$serviceId)->queryScalar() === $mainId, 'Б5: POST «оставить текущий» договор услуги не меняет');
            // «Оставить текущий» is resolved on the server: a service without a hidden contract does not take it.
            $db->createCommand()->insert('cms_deal', [
                'created_at' => time(), 'start_at' => time(), 'cms_deal_type_id' => (int)$db->createCommand('SELECT id FROM cms_deal_type ORDER BY id LIMIT 1')->queryScalar(),
                'cms_company_id' => $deal->id, 'name' => 'Услуга без договора '.$uniq, 'description' => '', 'amount' => 1000, 'currency_code' => 'RUB', 'is_periodic' => 0,
                'is_active' => 1, 'is_auto' => 0, 'created_by' => (int)$worker->id,
            ])->execute();
            $freeId = (int)$db->getLastInsertID();
            [, $window] = $request('cms/admin-cms-deal/contract', ['pk' => $freeId]);
            $expect(mb_strpos($window, 'Текущий договор (вам недоступен)') === false, 'Б5: у услуги без скрытого договора варианта «оставить текущий» нет');
            $request('cms/admin-cms-deal/contract', ['pk' => $freeId], ['DynamicModel' => ['cms_contract_id' => 'keep']]);
            $request('cms/admin-cms-deal/contract', ['pk' => $freeId], ['DynamicModel' => ['cms_contract_id' => (string)$mainId]]);
            $expect(!$db->createCommand('SELECT cms_contract_id FROM cms_deal WHERE id = '.$freeId)->queryScalar(), 'Б5: POST «оставить текущий» и POST с ID скрытого договора услуге без договора ничего не дают');
        }

        // В10. A contractor of another client named in the request is not shown by the form, on a dynamic reload too.
        $stand->actAs($admin);
        $alien = $stand->contractor(['name' => 'ООО «Чужой контрагент '.$uniq.'»'], $hidden);
        $stand->actAs($worker);
        [, $form] = $request('cms/admin-cms-contract/create', ['CmsContract' => ['cms_company_id' => (int)$deal->id, 'contractor_id' => (int)$alien->id]]);
        $expect(mb_strpos($form, 'Чужой контрагент '.$uniq) === false && !$hasId($form, (int)$alien->id), 'В10: форма создания не называет контрагента другого клиента, указанного в адресе');
        [, $form] = $request('cms/admin-cms-contract/create', [], ['CmsContract' => ['cms_company_id' => (int)$deal->id, 'contractor_id' => (int)$alien->id, 'cms_contract_type_id' => (int)$stand->type()->id],
            \skeeks\cms\helpers\RequestResponse::DYNAMIC_RELOAD_NOT_SUBMIT => '1']);
        $expect(mb_strpos($form, 'Чужой контрагент '.$uniq) === false, 'В10: то же при динамической POST-перезагрузке формы');
        [, $form] = $request('cms/admin-cms-contract/create', [], ['CmsContract' => ['cms_company_id' => (int)$hidden->id, 'cms_contract_type_id' => (int)$stand->type()->id],
            \skeeks\cms\helpers\RequestResponse::DYNAMIC_RELOAD_NOT_SUBMIT => '1']);
        $expect(mb_strpos($form, $hidden->name) === false && mb_strpos($form, 'Чужой контрагент '.$uniq) === false,
            'В10: клиент, недоступный сотруднику, при POST-перезагрузке формой не подхватывается — его реквизиты не показаны');

        // Б1. The form of a document does not put the number of a hidden contract into its fields, and saving keeps the basis.
        if (!class_exists('\skeeks\cms\shop\contract\BillContracts') || !method_exists('\skeeks\cms\shop\contract\BillContracts', 'documentDataFor') || !CmsDeal::hasContractColumn()) {
            echo "skip  cms-shop без правила основания документа\n";

            return;
        }
        $stand->actAs($admin);
        $party = \skeeks\cms\models\CmsContractor::findOne((int)$main->contractor_id);
        $basis = $stand->contract(['cms_company_id' => $deal->id, 'worker_id' => $admin->id, 'number' => 'СКРЫТ-ОСН-'.$uniq, 'contract_date' => '2026-10-05']);
        $service->markSent($basis, ['sent_at' => $day, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'sign_our' => true]);
        $service->signParty($row($basis), $day);
        $db->createCommand()->insert('cms_deal', [
            'created_at' => time(), 'start_at' => time(), 'cms_deal_type_id' => (int)$db->createCommand('SELECT id FROM cms_deal_type ORDER BY id LIMIT 1')->queryScalar(),
            'cms_company_id' => $deal->id, 'name' => 'Услуга для УПД '.$uniq, 'description' => '', 'amount' => 1000, 'currency_code' => 'RUB', 'is_periodic' => 0,
            'is_active' => 1, 'is_auto' => 0, 'cms_contract_id' => $basis->id, 'created_by' => (int)$worker->id,
        ])->execute();
        $updDeal = (int)$db->getLastInsertID();
        $bill = new \skeeks\cms\shop\models\ShopBill();
        $bill->shop_pay_system_id = (int)$db->createCommand('SELECT shop_pay_system_id FROM shop_bill ORDER BY id DESC LIMIT 1')->queryScalar();
        $bill->cms_company_id = $deal->id;
        $bill->currency_code = 'RUB';
        $bill->amount = 1000;
        $bill->description = 'Счёт для УПД '.$uniq;
        $seller = \skeeks\cms\models\CmsContractor::find()->our()->one();
        $bill->receiver_contractor_id = $seller ? $seller->id : null;
        $bill->sender_contractor_id = $party ? $party->id : null;
        $bill->deals = [$updDeal];
        $bill->billItemsData = [['name' => 'Строка', 'price' => 1000, 'quantity' => 1, 'amount' => 1000]];
        if (!$bill->save()) {
            throw new RuntimeException('bill: '.json_encode($bill->errors, JSON_UNESCAPED_UNICODE));
        }
        $upd = \skeeks\cms\shop\models\ShopDocument::createFromBill(\skeeks\cms\shop\models\ShopBill::findOne((int)$bill->id), \skeeks\cms\shop\models\ShopDocument::TYPE_UPD);
        $upd->status = \skeeks\cms\shop\models\ShopDocument::STATUS_ISSUED;
        if (!$upd->save()) {
            throw new RuntimeException('upd: '.json_encode($upd->errors, JSON_UNESCAPED_UNICODE));
        }
        $db->createCommand()->update('shop_document', ['created_by' => (int)$worker->id], ['id' => $upd->id])->execute();
        $db->createCommand()->update('shop_bill', ['created_by' => (int)$worker->id], ['id' => $bill->id])->execute();
        $number = 'СКРЫТ-ОСН-'.$uniq;
        $stored = static fn() => (array)\skeeks\cms\shop\models\ShopDocument::findOne((int)$upd->id)->document_data;
        $expect($stored()['upd']['base_document_number'] === $number, 'заготовка: УПД из счёта хранит основанием договор администратора');
        [$code, $form] = $request('cms/admin-cms-document/update', ['pk' => (int)$upd->id]);
        $expect($code === '200' && mb_strpos($form, $number) !== false, 'Б1: администратору форма документа показывает основание ('.$code.')');
        $stand->actAs($worker);
        [$code, $form] = $request('cms/admin-cms-document/update', ['pk' => (int)$upd->id]);
        if ($code !== '200') {
            echo "skip  сотруднику форма документа недоступна ($code): проверка формы пропущена\n";
        } else {
            $expect(mb_strpos($form, $number) === false && mb_strpos($form, 'Договор, который вам недоступен') !== false, 'Б1: сотруднику без доступа к договору форма документа номер договора не называет');
        }
        [$data, $hiddenFlag] = \skeeks\cms\shop\contract\BillContracts::documentDataFor(\skeeks\cms\shop\models\ShopDocument::findOne((int)$upd->id), $stored());
        $expect($hiddenFlag && mb_strpos(json_encode($data, JSON_UNESCAPED_UNICODE), $number) === false, 'Б1: данные документа для сотрудника — без номера договора');
        if (class_exists('\skeeks\cms\mcp\services\ShopBillService')) {
            $answer = json_encode(Yii::createObject(\skeeks\cms\mcp\services\ShopBillService::class)->billData(\skeeks\cms\shop\models\ShopBill::findOne((int)$bill->id), true), JSON_UNESCAPED_UNICODE);
            $expect(mb_strpos($answer, '"documents"') !== false && mb_strpos($answer, $number) === false, 'Б1: shop_bill_get — весь ответ со вложенным УПД без номера скрытого договора');
            $answer = json_encode(Yii::createObject(\skeeks\cms\mcp\services\ShopDocumentService::class)->documentData(\skeeks\cms\shop\models\ShopDocument::findOne((int)$upd->id), true), JSON_UNESCAPED_UNICODE);
            $expect(mb_strpos($answer, $number) === false && mb_strpos($answer, '"contract_basis_hidden":true') !== false, 'Б1: shop_document_get — без номера, с пометкой, что основание скрыто');
            $stand->actAs($admin);
            $answer = json_encode(Yii::createObject(\skeeks\cms\mcp\services\ShopBillService::class)->billData(\skeeks\cms\shop\models\ShopBill::findOne((int)$bill->id), true), JSON_UNESCAPED_UNICODE);
            $expect(mb_strpos($answer, $number) !== false, 'Б1: администратору тот же ответ основание называет');
        }

        // Д1-13 (п. 1). A new document prefilled from the bill: the form of an employee who does not see the contract
        // does not name it either.
        $stand->actAs($admin);
        [$code, $form] = $request('cms/admin-cms-document/create', ['bill_id' => (int)$bill->id, 'type' => \skeeks\cms\shop\models\ShopDocument::TYPE_UPD]);
        $expect($code === '200' && mb_strpos($form, $number) !== false, 'Д1-13: администратору форма нового документа из счёта показывает основание ('.$code.')');
        $stand->actAs($worker);
        [$code, $form] = $request('cms/admin-cms-document/create', ['bill_id' => (int)$bill->id, 'type' => \skeeks\cms\shop\models\ShopDocument::TYPE_UPD]);
        if ($code !== '200') {
            echo "skip  сотруднику форма нового документа недоступна ($code): проверка формы пропущена
";
        } else {
            $expect(mb_strpos($form, $number) === false && mb_strpos($form, 'Договор, который вам недоступен') !== false,
                'Д1-13: сотруднику без доступа к договору форма нового документа из счёта номер договора не называет');
        }
        // The service is moved to work without a contract and the basis of the bill is refreshed: the links of the
        // document no longer lead to the contract, its stored number is still of that contract.
        $stand->actAs($admin);
        $db->createCommand()->update('cms_deal', ['cms_contract_id' => null], ['id' => $updDeal])->execute();
        \skeeks\cms\shop\contract\BillContracts::refresh(\skeeks\cms\shop\models\ShopBill::findOne((int)$bill->id));
        $expect(\skeeks\cms\shop\contract\BillContracts::documentContractIds(\skeeks\cms\shop\models\ShopDocument::findOne((int)$upd->id)) === []
            && $stored()['upd']['base_document_number'] === $number, 'заготовка: после пересчёта счёта по нынешним связям договоров у УПД нет, номер в УПД прежний');
        [$code, $form] = $request('cms/admin-cms-document/update', ['pk' => (int)$upd->id]);
        $expect($code === '200' && mb_strpos($form, $number) !== false, 'Д1-13: администратору форма документа после пересчёта показывает основание');
        $stand->actAs($worker);
        [$code, $form] = $request('cms/admin-cms-document/update', ['pk' => (int)$upd->id]);
        if ($code !== '200') {
            echo "skip  сотруднику форма документа недоступна ($code): проверка формы пропущена
";
        } else {
            $expect(mb_strpos($form, $number) === false && mb_strpos($form, 'Договор, который вам недоступен') !== false,
                'Д1-13: после пересчёта счёта форма документа сотруднику без доступа номер договора не называет');
        }
        [$code, $card] = $request('cms/admin-cms-document/view', ['pk' => (int)$upd->id]);
        $expect($code !== '200' || mb_strpos($card, $number) === false, 'Д1-13: карточка документа после пересчёта номер договора сотруднику не называет ('.$code.')');
        if (class_exists('\skeeks\cms\mcp\services\ShopBillService')) {
            $answer = json_encode(Yii::createObject(\skeeks\cms\mcp\services\ShopBillService::class)->billData(\skeeks\cms\shop\models\ShopBill::findOne((int)$bill->id), true), JSON_UNESCAPED_UNICODE);
            $expect(mb_strpos($answer, '"documents"') !== false && mb_strpos($answer, $number) === false, 'Д1-13: shop_bill_get после пересчёта — весь ответ со вложенным УПД без номера исходного договора');
            $answer = json_encode(Yii::createObject(\skeeks\cms\mcp\services\ShopDocumentService::class)->documentData(\skeeks\cms\shop\models\ShopDocument::findOne((int)$upd->id), true), JSON_UNESCAPED_UNICODE);
            $expect(mb_strpos($answer, $number) === false && mb_strpos($answer, '"contract_basis_hidden":true') !== false && mb_strpos($answer, 'basis_source') === false,
                'Д1-13: shop_document_get после пересчёта — без номера, с пометкой, без служебных источников');
            $stand->actAs($admin);
            $answer = json_encode(Yii::createObject(\skeeks\cms\mcp\services\ShopDocumentService::class)->documentData(\skeeks\cms\shop\models\ShopDocument::findOne((int)$upd->id), true), JSON_UNESCAPED_UNICODE);
            $expect(mb_strpos($answer, $number) !== false && mb_strpos($answer, 'basis_source') === false, 'Д1-13: администратору основание отдаётся, служебных источников в ответе нет');
        }

        // Д1-14 (п. 1). The journal of the document: an edit of the УПД leaves no number, date or service sources
        // there — read by a limited employee through the card and the API of the journal.
        $docClass = \skeeks\cms\shop\models\ShopDocument::class;
        $stand->actAs($admin);
        $edited = $docClass::findOne((int)$upd->id);
        $changed = (array)$edited->document_data;
        $changed['upd']['status'] = '1';
        $edited->document_data = $changed;
        $edited->comment_after = 'правка УПД для журнала '.$uniq;
        $expect($edited->save(), 'заготовка: УПД с договорным основанием изменён ('.json_encode($edited->errors, JSON_UNESCAPED_UNICODE).')');
        // An entry written before the fix: the whole document data with the basis and the sources.
        $before = new \skeeks\cms\models\CmsLog(['log_type' => \skeeks\cms\models\CmsLog::LOG_TYPE_UPDATE, 'model_code' => $edited->skeeksModelCode, 'model_id' => (int)$upd->id, 'model_as_text' => (string)$edited->asText]);
        $before->data = ['document_data' => ['name' => 'Специфичные данные документа', 'value' => $stored(), 'as_text' => $stored(), 'old_value' => $stored(), 'old_as_text' => $stored()]];
        $before->save(false);
        $journal = class_exists('\skeeks\cms\mcp\services\CmsActivityService') ? Yii::createObject(\skeeks\cms\mcp\services\CmsActivityService::class) : null;
        $entries = static fn() => $journal ? json_encode($journal->logList(['model_code' => $edited->skeeksModelCode, 'model_id' => (int)$upd->id, 'limit' => 100]), JSON_UNESCAPED_UNICODE) : '';
        if ($journal) {
            $expect(mb_strpos($entries(), $number) !== false && mb_strpos($entries(), 'basis_source') !== false,
                'заготовка (проверка не пустая): накопленная запись журнала отдаёт администратору номер основания и служебные источники');
            require_once Yii::getAlias('@skeeks/cms/shop/migrations/m261211_190000__update_cms_log__document_basis.php');
            (new m261211_190000__update_cms_log__document_basis(['db' => $db, 'compact' => true]))->safeUp();
            $expect(mb_strpos($entries(), $number) === false && mb_strpos($entries(), '2026-10-05') === false && mb_strpos($entries(), 'basis_source') === false
                && mb_strpos($entries(), 'правка УПД для журнала') !== false,
                'Д1-14: после миграции и для новых записей журнал УПД не хранит номер, дату и источники основания; остальная правка в журнале есть');
            $stand->actAs($worker);
            $list = $entries();
            $expect(mb_strpos($list, 'правка УПД для журнала') !== false, 'заготовка: сотрудник журнал своего УПД через cms_log_list получает');
            $expect(mb_strpos($list, $number) === false && mb_strpos($list, '2026-10-05') === false && mb_strpos($list, '05.10.2026') === false && mb_strpos($list, 'basis_source') === false
                && !preg_match('~"ids":\\[~', $list), 'Д1-14: cms_log_list под сотрудником без доступа к договору — без номера, даты, id и служебного ключа');
            $leaked = false;
            foreach (\skeeks\cms\models\CmsLog::find()->andWhere(['model_code' => $edited->skeeksModelCode, 'model_id' => (int)$upd->id])->all() as $entry) {
                $one = json_encode($journal->logGet(['id' => (int)$entry->id]), JSON_UNESCAPED_UNICODE);
                $leaked = $leaked || mb_strpos($one, $number) !== false || mb_strpos($one, '2026-10-05') !== false || mb_strpos($one, 'basis_source') !== false;
            }
            $expect(!$leaked, 'Д1-14: cms_log_get каждой записи журнала УПД под сотрудником — без номера, даты и служебного ключа');
            $timeline = json_encode($journal->companyTimeline(['id' => (int)$deal->id, 'limit' => 100]), JSON_UNESCAPED_UNICODE);
            $expect(mb_strpos($timeline, $number) === false, 'Д1-14: лента клиента (cms_company_timeline_get) под сотрудником — без номера основания');
        }
        $stand->actAs($worker);
        [$code, $card] = $request('cms/admin-cms-document/view', ['pk' => (int)$upd->id]);
        $expect($code !== '200' || (mb_strpos($card, $number) === false && mb_strpos($card, 'basis_source') === false), 'Д1-14: карточка УПД с лентой под сотрудником — без номера основания ('.$code.')');

        // Д1-14 (п. 2). An УПД by a contract without a number: the date of the contract follows the same rule.
        $stand->actAs($admin);
        $bare = $stand->contract(['cms_company_id' => $deal->id, 'worker_id' => $admin->id, 'number' => '', 'contract_date' => '2026-10-07']);
        $service->markSent($bare, ['sent_at' => $day, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'sign_our' => true]);
        $service->signParty($row($bare), $day);
        $db->createCommand()->insert('cms_deal', [
            'created_at' => time(), 'start_at' => time(), 'cms_deal_type_id' => (int)$db->createCommand('SELECT id FROM cms_deal_type ORDER BY id LIMIT 1')->queryScalar(),
            'cms_company_id' => $deal->id, 'name' => 'Услуга по договору без номера '.$uniq, 'description' => '', 'amount' => 1000, 'currency_code' => 'RUB', 'is_periodic' => 0,
            'is_active' => 1, 'is_auto' => 0, 'cms_contract_id' => $bare->id, 'created_by' => (int)$worker->id,
        ])->execute();
        $bareDeal = (int)$db->getLastInsertID();
        $bareBill = new \skeeks\cms\shop\models\ShopBill();
        $bareBill->shop_pay_system_id = $bill->shop_pay_system_id;
        $bareBill->cms_company_id = $deal->id;
        $bareBill->currency_code = 'RUB';
        $bareBill->amount = 1000;
        $bareBill->description = 'Счёт по договору без номера '.$uniq;
        $bareBill->receiver_contractor_id = $bill->receiver_contractor_id;
        $bareBill->sender_contractor_id = $bill->sender_contractor_id;
        $bareBill->deals = [$bareDeal];
        $bareBill->billItemsData = [['name' => 'Строка', 'price' => 1000, 'quantity' => 1, 'amount' => 1000]];
        if (!$bareBill->save()) {
            throw new RuntimeException('bill: '.json_encode($bareBill->errors, JSON_UNESCAPED_UNICODE));
        }
        $bareUpd = $docClass::createFromBill(\skeeks\cms\shop\models\ShopBill::findOne((int)$bareBill->id), $docClass::TYPE_UPD);
        $bareUpd->status = $docClass::STATUS_ISSUED;
        if (!$bareUpd->save()) {
            throw new RuntimeException('upd: '.json_encode($bareUpd->errors, JSON_UNESCAPED_UNICODE));
        }
        $db->createCommand()->update('shop_document', ['created_by' => (int)$worker->id], ['id' => $bareUpd->id])->execute();
        $db->createCommand()->update('shop_bill', ['created_by' => (int)$worker->id], ['id' => $bareBill->id])->execute();
        $bareData = (array)$docClass::findOne((int)$bareUpd->id)->document_data;
        $expect($bareData['upd']['base_document_number'] === '' && $bareData['upd']['base_document_date'] === '2026-10-07', 'заготовка: УПД по договору без номера хранит дату договора');
        $dated = static fn(string $body): bool => mb_strpos($body, '2026-10-07') !== false || mb_strpos($body, '07.10.2026') !== false;
        [$code, $form] = $request('cms/admin-cms-document/update', ['pk' => (int)$bareUpd->id]);
        $expect($code === '200' && $dated($form), 'Д1-14: администратору форма УПД по договору без номера показывает дату основания ('.$code.')');
        $stand->actAs($worker);
        foreach (['форма' => 'cms/admin-cms-document/update', 'карточка' => 'cms/admin-cms-document/view'] as $what => $route) {
            [$code, $body] = $request($route, ['pk' => (int)$bareUpd->id]);
            if ($code !== '200') {
                echo "skip  сотруднику $what УПД недоступна ($code)\n";
            } else {
                $expect(!$dated($body), 'Д1-14: '.$what.' УПД по договору без номера сотруднику без доступа дату договора не называет');
            }
        }
        if (class_exists('\skeeks\cms\mcp\services\ShopBillService')) {
            $documents = Yii::createObject(\skeeks\cms\mcp\services\ShopDocumentService::class);
            $bills = Yii::createObject(\skeeks\cms\mcp\services\ShopBillService::class);
            $answers = [
                'shop_document_get' => $documents->documentGet(['id' => (int)$bareUpd->id]),
                'shop_document_list' => $documents->documentList(['cms_company_id' => (int)$deal->id, 'limit' => 100]),
                'shop_bill_get' => $bills->billGet(['id' => (int)$bareBill->id]),
            ];
            foreach ($answers as $tool => $answer) {
                $answer = json_encode($answer, JSON_UNESCAPED_UNICODE);
                $expect(!$dated($answer) && mb_strpos($answer, 'basis_source') === false, 'Д1-14: '.$tool.' под сотрудником без доступа — без даты договора без номера и без служебного ключа');
            }
            $stand->actAs($admin);
            $expect($dated(json_encode($documents->documentGet(['id' => (int)$bareUpd->id]), JSON_UNESCAPED_UNICODE)), 'Д1-14: администратору shop_document_get дату основания отдаёт');

            // The fourth review: an УПД of step Д1-13 by two contracts — two rows of the basis and one stored id (the
            // contract without a number was not matched). The employee sees only the contract of the stored id.
            $stand->actAs($admin);
            $seenContract = $stand->contract(['cms_company_id' => $deal->id, 'worker_id' => $worker->id, 'number' => 'ВИДИМ-ОСН-'.$uniq, 'contract_date' => '2026-10-09']);
            $service->markSent($seenContract, ['sent_at' => $day, 'method' => CmsContractSend::METHOD_EDO, 'edo_operator' => 'diadoc', 'sign_our' => true]);
            $service->signParty($row($seenContract), $day);
            $db->createCommand()->insert('cms_deal', [
                'created_at' => time(), 'start_at' => time(), 'cms_deal_type_id' => (int)$db->createCommand('SELECT id FROM cms_deal_type ORDER BY id LIMIT 1')->queryScalar(),
                'cms_company_id' => $deal->id, 'name' => 'Услуга по видимому договору '.$uniq, 'description' => '', 'amount' => 1000, 'currency_code' => 'RUB', 'is_periodic' => 0,
                'is_active' => 1, 'is_auto' => 0, 'cms_contract_id' => $seenContract->id, 'created_by' => (int)$worker->id,
            ])->execute();
            $seenDeal = (int)$db->getLastInsertID();
            $mixBill = new \skeeks\cms\shop\models\ShopBill();
            $mixBill->shop_pay_system_id = $bill->shop_pay_system_id;
            $mixBill->cms_company_id = $deal->id;
            $mixBill->currency_code = 'RUB';
            $mixBill->amount = 2000;
            $mixBill->description = 'Счёт по двум договорам '.$uniq;
            $mixBill->receiver_contractor_id = $bill->receiver_contractor_id;
            $mixBill->sender_contractor_id = $bill->sender_contractor_id;
            $mixBill->deals = [$bareDeal, $seenDeal];
            $mixBill->billItemsData = [['name' => 'Строка 1', 'price' => 1000, 'quantity' => 1, 'amount' => 1000, 'cms_deal_id' => $bareDeal],
                ['name' => 'Строка 2', 'price' => 1000, 'quantity' => 1, 'amount' => 1000, 'cms_deal_id' => $seenDeal]];
            if (!$mixBill->save()) {
                throw new RuntimeException('bill: '.json_encode($mixBill->errors, JSON_UNESCAPED_UNICODE));
            }
            $mixUpd = $docClass::createFromBill(\skeeks\cms\shop\models\ShopBill::findOne((int)$mixBill->id), $docClass::TYPE_UPD);
            $mixUpd->status = $docClass::STATUS_ISSUED;
            if (!$mixUpd->save()) {
                throw new RuntimeException('upd: '.json_encode($mixUpd->errors, JSON_UNESCAPED_UNICODE));
            }
            $db->createCommand()->update('shop_document', ['created_by' => (int)$worker->id], ['id' => $mixUpd->id])->execute();
            $db->createCommand()->update('shop_bill', ['created_by' => (int)$worker->id], ['id' => $mixBill->id])->execute();
            $mixData = (array)$docClass::findOne((int)$mixUpd->id)->document_data;
            $expect(count($mixData['upd']['base_documents'] ?? []) === 2, 'заготовка: УПД по двум договорам хранит две строки основания');
            $mixData['basis_source'] = ['ids' => [(int)$seenContract->id]];
            $db->createCommand()->update('shop_document', ['document_data' => json_encode($mixData, JSON_UNESCAPED_UNICODE)], ['id' => $mixUpd->id])->execute();
            require_once Yii::getAlias('@skeeks/cms/shop/migrations/m261211_180000__update_shop_document__basis_source_state.php');
            (new m261211_180000__update_shop_document__basis_source_state(['db' => $db, 'compact' => true]))->safeUp();
            $after = (array)$docClass::findOne((int)$mixUpd->id)->document_data;
            $ids = (array)($after['basis_source']['ids'] ?? []);
            sort($ids);
            $both = [(int)$bare->id, (int)$seenContract->id];
            sort($both);
            $expect(($after['basis_source']['state'] ?? '') === 'known' && $ids === $both, 'четвёртая проверка: миграция записала оба источника исторического УПД, а не один прежний id');
            $stand->actAs($worker);
            $expect(CmsContract::find()->forManager($worker)->andWhere([CmsContract::tableName().'.id' => (int)$seenContract->id])->exists()
                && !CmsContract::find()->forManager($worker)->andWhere([CmsContract::tableName().'.id' => (int)$bare->id])->exists(), 'заготовка: сотруднику доступен только один из двух договоров');
            foreach (['форма' => 'cms/admin-cms-document/update', 'карточка' => 'cms/admin-cms-document/view'] as $what => $route) {
                [$code, $body] = $request($route, ['pk' => (int)$mixUpd->id]);
                if ($code !== '200') {
                    echo "skip  сотруднику $what исторического УПД недоступна ($code)\n";
                } else {
                    $expect(!$dated($body), 'четвёртая проверка: '.$what.' исторического УПД по двум договорам дату недоступного договора сотруднику не называет');
                }
            }
            $answer = json_encode($documents->documentGet(['id' => (int)$mixUpd->id]), JSON_UNESCAPED_UNICODE);
            $expect(!$dated($answer) && mb_strpos($answer, 'ВИДИМ-ОСН-') === false && mb_strpos($answer, '"contract_basis_hidden":true') !== false,
                'четвёртая проверка: shop_document_get исторического УПД — сотруднику, который видит один из двух договоров, не отдаётся ни одна строка основания');
            $answer = json_encode($bills->billGet(['id' => (int)$mixBill->id]), JSON_UNESCAPED_UNICODE);
            $expect(!$dated($answer), 'четвёртая проверка: УПД внутри shop_bill_get — без даты недоступного договора');

            // Д1-16: the basis of a stored document is corrected — the source follows the text, as at the creation.
            // An УПД issued when there was no contract (the basis is the bill) gets «Договор № …» of a contract the
            // employee does not see, through the API as the administrator.
            $stand->actAs($admin);
            $hiddenContract = $stand->contract(['cms_company_id' => $deal->id, 'worker_id' => $admin->id, 'number' => 'Д16-СКРЫТ-'.$uniq, 'contract_date' => '2026-10-11']);
            $db->createCommand()->insert('cms_deal', [
                'created_at' => time(), 'start_at' => time(), 'cms_deal_type_id' => (int)$db->createCommand('SELECT id FROM cms_deal_type ORDER BY id LIMIT 1')->queryScalar(),
                'cms_company_id' => $deal->id, 'name' => 'Услуга без договора '.$uniq, 'description' => '', 'amount' => 1000, 'currency_code' => 'RUB', 'is_periodic' => 0,
                'is_active' => 1, 'is_auto' => 0, 'created_by' => (int)$worker->id,
            ])->execute();
            $freeDeal = (int)$db->getLastInsertID();
            $freeBill = new \skeeks\cms\shop\models\ShopBill();
            $freeBill->shop_pay_system_id = $bill->shop_pay_system_id;
            $freeBill->cms_company_id = $deal->id;
            $freeBill->currency_code = 'RUB';
            $freeBill->amount = 1000;
            $freeBill->description = 'Счёт без договора '.$uniq;
            $freeBill->receiver_contractor_id = $bill->receiver_contractor_id;
            $freeBill->sender_contractor_id = $bill->sender_contractor_id;
            $freeBill->deals = [$freeDeal];
            $freeBill->billItemsData = [['name' => 'Строка', 'price' => 1000, 'quantity' => 1, 'amount' => 1000]];
            if (!$freeBill->save()) {
                throw new RuntimeException('bill: '.json_encode($freeBill->errors, JSON_UNESCAPED_UNICODE));
            }
            $freeUpd = $docClass::createFromBill(\skeeks\cms\shop\models\ShopBill::findOne((int)$freeBill->id), $docClass::TYPE_UPD);
            $freeUpd->status = $docClass::STATUS_ISSUED;
            if (!$freeUpd->save()) {
                throw new RuntimeException('upd: '.json_encode($freeUpd->errors, JSON_UNESCAPED_UNICODE));
            }
            $db->createCommand()->update('shop_document', ['created_by' => (int)$worker->id], ['id' => $freeUpd->id])->execute();
            $db->createCommand()->update('shop_bill', ['created_by' => (int)$worker->id], ['id' => $freeBill->id])->execute();
            $current = static fn(): array => (array)$docClass::findOne((int)$freeUpd->id)->document_data;
            $expect($current()['upd']['base_document_name'] === 'Счет' && ($current()['basis_source']['state'] ?? '') === 'manual', 'заготовка: УПД без договора — основание «Счёт», источников нет');
            $withBasis = static function (string $number, string $date) use ($current): array {
                $data = $current();
                unset($data['basis_source']);
                $data['upd'] = ['base_document_name' => 'Договор', 'base_document_number' => $number, 'base_document_date' => $date] + $data['upd'];
                $data['waybill']['base_document'] = 'Договор №'.$number.' от '.date('d.m.Y', strtotime($date));

                return $data;
            };
            $hiddenNumber = 'Д16-СКРЫТ-'.$uniq;
            $documents->documentUpdate(['id' => (int)$freeUpd->id, 'document_data' => $withBasis($hiddenNumber, '2026-10-11')]);
            $expect($current()['upd']['base_document_number'] === $hiddenNumber && ($current()['basis_source'] ?? null) === ['state' => 'known', 'ids' => [(int)$hiddenContract->id]],
                'Д1-16: shop_document_update исправил основание «Счёт» на договор клиента — источник пересчитан');
            $expect(mb_strpos(json_encode($documents->documentGet(['id' => (int)$freeUpd->id]), JSON_UNESCAPED_UNICODE), $hiddenNumber) !== false,
                'Д1-16 (проверка не пустая): администратору shop_document_get вписанный номер отдаёт');
            $stand->actAs($worker);
            foreach (['форма' => 'cms/admin-cms-document/update', 'карточка' => 'cms/admin-cms-document/view'] as $what => $route) {
                [$code, $body] = $request($route, ['pk' => (int)$freeUpd->id]);
                if ($code !== '200') {
                    echo "skip  сотруднику $what УПД с исправленным основанием недоступна ($code)\n";
                } else {
                    $expect(mb_strpos($body, $hiddenNumber) === false && mb_strpos($body, '11.10.2026') === false && mb_strpos($body, '2026-10-11') === false,
                        'Д1-16: '.$what.' УПД — номер и дата договора, вписанного правкой, сотруднику без доступа не называются');
                }
            }
            foreach (['shop_document_get' => $documents->documentGet(['id' => (int)$freeUpd->id]), 'shop_document_list' => $documents->documentList(['cms_company_id' => (int)$deal->id, 'limit' => 100]),
                         'shop_bill_get' => $bills->billGet(['id' => (int)$freeBill->id])] as $tool => $answer) {
                $answer = json_encode($answer, JSON_UNESCAPED_UNICODE);
                $expect(mb_strpos($answer, $hiddenNumber) === false && mb_strpos($answer, '2026-10-11') === false && mb_strpos($answer, 'basis_source') === false,
                    'Д1-16: '.$tool.' под сотрудником — без номера и даты договора, вписанного правкой');
            }
            // The basis is hidden from him: what he sends for it is not applied — neither the basis nor its source change.
            $documents->documentUpdate(['id' => (int)$freeUpd->id, 'document_data' => $withBasis('ВИДИМ-ОСН-'.$uniq, '2026-10-09')]);
            $expect($current()['upd']['base_document_number'] === $hiddenNumber && ($current()['basis_source'] ?? null) === ['state' => 'known', 'ids' => [(int)$hiddenContract->id]],
                'Д1-16: основание скрыто от сотрудника — его правка основания через API не применяется, основание и источник прежние');
            // A second УПД of the same bill, its basis is still the bill: he corrects it to his own contract.
            $stand->actAs($admin);
            $secondUpd = $docClass::createFromBill(\skeeks\cms\shop\models\ShopBill::findOne((int)$freeBill->id), $docClass::TYPE_UPD);
            $secondUpd->status = $docClass::STATUS_ISSUED;
            if (!$secondUpd->save()) {
                throw new RuntimeException('upd: '.json_encode($secondUpd->errors, JSON_UNESCAPED_UNICODE));
            }
            $db->createCommand()->update('shop_document', ['created_by' => (int)$worker->id], ['id' => $secondUpd->id])->execute();
            $stand->actAs($worker);
            $second = static fn(): array => (array)$docClass::findOne((int)$secondUpd->id)->document_data;
            $basisOf = static function (string $number, string $date) use ($second): array {
                $data = $second();
                unset($data['basis_source']);
                $data['upd'] = ['base_document_name' => 'Договор', 'base_document_number' => $number, 'base_document_date' => $date] + $data['upd'];
                $data['waybill']['base_document'] = 'Договор №'.$number.' от '.date('d.m.Y', strtotime($date));

                return $data;
            };
            $documents->documentUpdate(['id' => (int)$secondUpd->id, 'document_data' => $basisOf('ВИДИМ-ОСН-'.$uniq, '2026-10-09')]);
            $answer = json_encode($documents->documentGet(['id' => (int)$secondUpd->id]), JSON_UNESCAPED_UNICODE);
            $expect(($second()['basis_source'] ?? null) === ['state' => 'known', 'ids' => [(int)$seenContract->id]] && mb_strpos($answer, 'ВИДИМ-ОСН-'.$uniq) !== false,
                'Д1-16: сотрудник исправил основание «Счёт» на договор, который видит, — источник этот договор, основание ему видно');
            // С5: he types the number of a contract he does not see — nothing is confirmed, it stays his text.
            $documents->documentUpdate(['id' => (int)$secondUpd->id, 'document_data' => $basisOf($hiddenNumber, '2026-10-11')]);
            $answer = json_encode($documents->documentGet(['id' => (int)$secondUpd->id]), JSON_UNESCAPED_UNICODE);
            $expect(($second()['basis_source'] ?? null) === ['state' => 'manual', 'ids' => []] && mb_strpos($answer, '"contract_basis_hidden":false') !== false,
                'Д1-16 (С5): сотрудник вписал номер договора, которого не видит, — совпадение не записано и не подтверждено, это его ручной текст');
        }
        $stand->actAs($worker);
    });

    // ------------------------------------------------------------------ 15
    $section('15. расписание договоров и cms-job', function () use ($expect) {
        $agents = Yii::$app->get('cmsAgent', false);
        if (!$agents || !class_exists(\skeeks\cms\agent\models\CmsAgentModel::class)) {
            echo "skip  cms-agent не установлен\n";

            return;
        }
        $command = $agents->commands['cms/contract/daily'] ?? null;
        $jobType = is_array($command) ? ($command['jobType'] ?? null) : ($command->jobType ?? null);
        $expect($jobType === 'cms.contract-daily', 'расписание cms/contract/daily объявлено с типом задания cms.contract-daily');
        $schedule = static function (): \skeeks\cms\agent\models\CmsAgentModel {
            $agent = new \skeeks\cms\agent\models\CmsAgentModel(['name' => 'cms/contract/daily', 'agent_interval' => 86400]);
            $agent->scenario = \skeeks\cms\agent\models\CmsAgentModel::SCENARIO_CONFIG;

            return $agent;
        };
        if (Yii::$app->has('jobs')) {
            $agent = $schedule();
            $agent->validate(['job_type']);
            $expect($agent->isJobBased && !$agent->hasErrors('job_type') && Yii::$app->jobs->getRegistry()->has('cms.contract-daily'),
                'с cms-job: расписание ставит задание зарегистрированного типа ('.json_encode($agent->getErrors('job_type'), JSON_UNESCAPED_UNICODE).')');
        }
        // Without the `jobs` component cms-agent refuses the schedule: it never runs the name as a console command.
        $definition = Yii::$app->getComponents()['jobs'] ?? null;
        $instance = Yii::$app->has('jobs', true) ? Yii::$app->get('jobs') : null;
        Yii::$app->set('jobs', null);
        try {
            $agent = $schedule();
            $agent->validate(['job_type']);
            $expect($agent->isJobBased && mb_strpos((string)$agent->getFirstError('job_type'), 'cms-job') !== false,
                'без cms-job: расписание с типом задания отклоняется, запуска команды вместо задания нет');
        } finally {
            if ($instance) {
                Yii::$app->set('jobs', $instance);
            } elseif ($definition) {
                Yii::$app->set('jobs', $definition);
            }
        }
        $expect(method_exists(\skeeks\cms\console\controllers\ContractController::class, 'actionDaily'),
            'консольная команда cms/contract/daily есть — для своего расписания на установке без cms-job');
    });

    // ------------------------------------------------- department head, P1
    $section('руководитель отдела, подчинённый, соседний отдел', function () use ($expect, $stand, $access, $admin, $worker, $hidden, $uniq) {
        $candidates = array_map('intval', \skeeks\cms\models\CmsUser::find()->isWorker()->andWhere(['is_active' => 1])
            ->andWhere(['not in', 'id', [(int)$admin->id, (int)$worker->id]])->select('id')->orderBy(['id' => SORT_ASC])->column());
        $candidates = array_values(array_filter($candidates, static fn(int $id) => !$access->isAdmin($id)));
        // The neighbour: neither the head nor a subordinate of the employee on the stand.
        $neighbours = array_values(array_filter($candidates, static fn(int $id) => !in_array((int)$worker->id, $access->ownerIds($id), true)));
        if (count($neighbours) < 2) {
            echo "skip  на стенде нет двух сотрудников вне подчинения\n";

            return;
        }
        [$headId, $neighbourId] = $neighbours;
        $head = \skeeks\cms\models\CmsUser::findOne($headId);
        $neighbour = \skeeks\cms\models\CmsUser::findOne($neighbourId);
        // A department of the test with its head and the employee in it (the tree model needs a parent node: a plain row is enough here).
        Yii::$app->db->createCommand()->insert(\skeeks\cms\models\CmsDepartment::tableName(), ['name' => 'Проверка договоров '.$uniq, 'worker_id' => $headId])->execute();
        $departmentId = (int)Yii::$app->db->getLastInsertID();
        Yii::$app->db->createCommand()->insert(\skeeks\cms\models\CmsDepartment2worker::tableName(), ['cms_department_id' => $departmentId, 'worker_id' => (int)$worker->id])->execute();
        $access->resetMemo();

        $stand->actAs($admin);
        $contract = $stand->contract(['cms_company_id' => $hidden->id, 'worker_id' => $worker->id, 'number' => 'ОТДЕЛ-'.$uniq]);
        $sees = static fn($user) => CmsContract::find()->forManager($user)->andWhere([CmsContract::tableName().'.id' => (int)$contract->id])->exists();
        $expect($sees($worker), 'подчинённый видит договор, где он ответственный');
        $expect($sees($head), 'руководитель отдела видит договор подчинённого');
        $expect(!$sees($neighbour), 'сотрудник соседнего отдела договор не видит');
        $stand->actAs($worker);
    });

    echo ($fails ? 'FAILED' : 'OK').' contract-review-stand: '.$checks.' checks'.($fails ? ', failures: '.count($fails) : '')."\n";
    foreach ($fails as $fail) {
        echo '  - '.$fail."\n";
    }
} catch (\Throwable $e) {
    echo get_class($e).': '.$e->getMessage().' ('.$e->getFile().':'.$e->getLine().")\n";
    $fails[] = 'fatal';
} finally {
    if ($transaction->isActive) {
        $transaction->rollBack();
    }
}
exit($fails ? 1 : 0);
