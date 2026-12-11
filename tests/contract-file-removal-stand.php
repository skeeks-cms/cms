<?php
/**
 * Договоры в CRM, шаг Д1-13: a file of a contract leaves the storage only after the outermost transaction is
 * committed and only when no contract links to it (contract\ContractFileRemoval).
 *
 *  - a file removed in the form and the outer transaction rolled back: the link is back, the bytes are there;
 *  - the regular refusal «последний подписанный экземпляр» never touches the file;
 *  - a successful removal: the file is there until the commit and gone after it;
 *  - a nested transaction rolled back inside a committed outer one: the file stays;
 *  - a draft contract deleted: the same for all its files.
 *
 * Unlike the other contract tests this one needs real commits, so it works on its own records only and removes
 * them at the end (also when it fails): a company «Проверка договоров: удаление файлов …», its contracts, files,
 * requisites and feed entries.
 *
 *   CONTRACT_FILE_REMOVAL_TEST=local php tests/contract-file-removal-stand.php
 */
if (getenv('CONTRACT_FILE_REMOVAL_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_FILE_REMOVAL_TEST=local.');
}
$stand = require __DIR__.'/support/contract-stand.php';

use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsStorageFile;

$db = Yii::$app->db;
$stand->actAs($stand->admin);
$contractorsBefore = (int)$db->createCommand('SELECT COALESCE(MAX(id), 0) FROM cms_contractor')->queryScalar();
$company = null;
$contractIds = [];
$storageIds = [];
$failed = null;

/** A contract with one file: [contract, storage file id, the path of its bytes]. */
$make = static function (string $number, string $role, bool $active = false) use ($stand, &$company, &$contractIds, &$storageIds): array {
    $contract = $stand->contract(['cms_company_id' => $company->id, 'number' => $number] + ($active ? ['status' => CmsContract::STATUS_ACTIVE, 'start_at' => CmsContract::today()] : []));
    $contractIds[] = (int)$contract->id;
    $file = $contract->attachFiles([$stand->token($number.'.pdf')], $role)[0];
    $storageIds[] = (int)$file->storage_file_id;
    $stored = CmsStorageFile::findOne((int)$file->storage_file_id);

    return [CmsContract::findOne((int)$contract->id), (int)$stored->id, (string)$stored->rootSrc];
};
$linked = static fn(int $contractId, int $storageId): bool => CmsContractFile::find()->andWhere(['cms_contract_id' => $contractId, 'storage_file_id' => $storageId])->exists();
$onDisk = static fn(string $path): bool => is_file($path) && strpos((string)file_get_contents($path), '%PDF-1.4 contract test') === 0;
$stored = static fn(int $storageId): bool => CmsStorageFile::find()->andWhere(['id' => $storageId])->exists();
/** The form of the contract with the command «удалить» for a file. */
$remove = static function (CmsContract $contract, int $storageId, bool $validate = true) {
    $model = CmsContract::findOne((int)$contract->id);
    $model->load(['CmsContract' => ['fileRoles' => [$storageId => CmsContract::FILE_DELETE]]]);

    return $model->save($validate) ? true : $model->errors;
};

try {
    $company = $stand->company('удаление файлов '.substr(md5(microtime(true)), 0, 6));

    // 1. The outer transaction is rolled back after a removal in the form.
    [$contract, $fileId, $path] = $make('УФ-ОТКАТ', CmsContractFile::ROLE_DRAFT);
    $stand->check($onDisk($path) && $linked($contract->id, $fileId), 'заготовка: файл прикреплён, содержимое на диске');
    $outer = $db->beginTransaction();
    $stand->check($remove($contract, $fileId) === true && !$linked($contract->id, $fileId), 'форма: связь с файлом удалена внутри транзакции');
    $stand->check($onDisk($path), 'до фиксации внешней транзакции содержимое файла на месте');
    $outer->rollBack();
    $stand->check($linked($contract->id, $fileId) && $stored($fileId) && $onDisk($path), 'откат внешней транзакции: связь вернулась, файл на диске с прежним содержимым');

    // 2. The regular refusal: the last signed copy of a signed contract.
    [$signed, $signedId, $signedPath] = $make('УФ-ПОДТВЕРЖДЕНИЕ', CmsContractFile::ROLE_SIGNED_BOTH, true);
    $db->createCommand()->update(CmsContract::tableName(), ['signed_our_at' => CmsContract::today(), 'signed_party_at' => CmsContract::today()], ['id' => $signed->id])->execute();
    $signed = CmsContract::findOne((int)$signed->id);
    $stand->check($signed->hasSignProof(), 'заготовка: подписанный договор с единственным подписанным экземпляром');
    $errors = $remove($signed, $signedId);
    $stand->check($errors !== true && $linked($signed->id, $signedId) && $onDisk($signedPath), 'штатный отказ формы «последнее подтверждение»: файл цел');
    $thrown = null;
    try {
        $remove($signed, $signedId, false);
    } catch (\yii\base\UserException $e) {
        $thrown = $e->getMessage();
    }
    $stand->check($thrown === CmsContract::SIGN_PROOF_KEEP_ERROR && $linked($signed->id, $signedId) && $stored($signedId) && $onDisk($signedPath),
        'тот же отказ мимо правил формы (после записи): сохранение откатилось, связь на месте, файл цел');

    // 3. A successful removal: the bytes go after the commit of the outermost transaction.
    [$contract, $fileId, $path] = $make('УФ-УСПЕХ', CmsContractFile::ROLE_DRAFT);
    $outer = $db->beginTransaction();
    $stand->check($remove($contract, $fileId) === true && $onDisk($path) && $stored($fileId), 'успешное удаление во внешней транзакции: до её фиксации файл ещё на диске');
    $outer->commit();
    $stand->check(!$linked($contract->id, $fileId) && !$stored($fileId) && !is_file($path), 'после фиксации внешней транзакции файл удалён из хранилища');
    [$contract, $fileId, $path] = $make('УФ-БЕЗ-ТРАНЗАКЦИИ', CmsContractFile::ROLE_DRAFT);
    $stand->check($remove($contract, $fileId) === true && !$stored($fileId) && !is_file($path), 'удаление без внешней транзакции: файл удалён сразу после сохранения формы');

    // 4. A nested transaction rolled back inside an outer one that is committed.
    [$contract, $fileId, $path] = $make('УФ-ВЛОЖЕННАЯ', CmsContractFile::ROLE_DRAFT);
    [$other, $otherId, $otherPath] = $make('УФ-ВЛОЖЕННАЯ-2', CmsContractFile::ROLE_DRAFT);
    $outer = $db->beginTransaction();
    $inner = $db->beginTransaction();
    $stand->check($remove($contract, $fileId) === true && !$linked($contract->id, $fileId), 'вложенная транзакция: связь удалена');
    $inner->rollBack();
    $stand->check($remove($other, $otherId) === true, 'во внешней транзакции удалён файл другого договора');
    $outer->commit();
    $stand->check($linked($contract->id, $fileId) && $stored($fileId) && $onDisk($path), 'вложенная транзакция откатилась, внешняя зафиксирована: файл с восстановленной связью остался');
    $stand->check(!$stored($otherId) && !is_file($otherPath), '…а файл, удалённый во внешней транзакции, после её фиксации удалён');

    // 5. A draft contract deleted with its files.
    [$draft, $draftFileId, $draftPath] = $make('УФ-ЧЕРНОВИК', CmsContractFile::ROLE_DRAFT);
    $outer = $db->beginTransaction();
    $stand->check(CmsContract::findOne((int)$draft->id)->delete() !== false && $onDisk($draftPath), 'удаление черновика договора в транзакции: до фиксации файл на диске');
    $outer->rollBack();
    $stand->check(CmsContract::find()->andWhere(['id' => $draft->id])->exists() && $linked($draft->id, $draftFileId) && $onDisk($draftPath), 'откат: договор, связь и файл на месте');
    $stand->check(CmsContract::findOne((int)$draft->id)->delete() !== false && !$stored($draftFileId) && !is_file($draftPath), 'удаление черновика без внешней транзакции: файл удалён');

    echo 'OK contract-file-removal-stand: '.$stand->checks." checks\n";
} catch (\Throwable $e) {
    $failed = $e;
    echo get_class($e).': '.$e->getMessage().' ('.$e->getFile().':'.$e->getLine().")\n";
} finally {
    while (($open = $db->getTransaction()) && $open->isActive) {
        $open->rollBack();
    }
    // Own records only: the contracts of this run, their files and feed, the company and its requisites.
    $left = $contractIds ? array_map('intval', CmsContractFile::find()->select('storage_file_id')->andWhere(['cms_contract_id' => $contractIds])->column()) : [];
    if ($contractIds) {
        $db->createCommand()->delete(CmsContractFile::tableName(), ['cms_contract_id' => $contractIds])->execute();
        $db->createCommand()->delete('{{%cms_log}}', ['or',
            ['and', ['model_code' => CmsContract::class], ['model_id' => $contractIds]],
            ['and', ['sub_model_code' => CmsContract::class], ['sub_model_id' => $contractIds]]])->execute();
        $db->createCommand()->delete(CmsContract::tableName(), ['id' => $contractIds])->execute();
    }
    foreach ($left ? CmsStorageFile::findAll(array_intersect($left, $storageIds)) : [] as $file) {
        $file->delete();
    }
    if ($company) {
        $contractors = array_map('intval', $db->createCommand('SELECT cms_contractor_id FROM {{%cms_company2contractor}} WHERE cms_company_id = :id', [':id' => (int)$company->id])->queryColumn());
        $db->createCommand()->delete('{{%cms_company2contractor}}', ['cms_company_id' => (int)$company->id])->execute();
        $own = array_filter($contractors, static fn($id) => $id > $contractorsBefore);
        if ($own) {
            $db->createCommand()->delete('{{%cms_contractor}}', ['id' => $own])->execute();
        }
        $db->createCommand()->delete('{{%cms_log}}', ['or', ['cms_company_id' => (int)$company->id],
            ['and', ['model_code' => \skeeks\cms\models\CmsCompany::class], ['model_id' => (int)$company->id]]])->execute();
        $db->createCommand()->delete('{{%cms_company2manager}}', ['cms_company_id' => (int)$company->id])->execute();
        $db->createCommand()->delete('{{%cms_company}}', ['id' => (int)$company->id])->execute();
    }
    $residue = ($contractIds ? (int)CmsContract::find()->andWhere(['id' => $contractIds])->count() : 0)
        + ($storageIds ? (int)CmsStorageFile::find()->andWhere(['id' => $storageIds])->count() : 0)
        + ($company ? (int)\skeeks\cms\models\CmsCompany::find()->andWhere(['id' => $company->id])->count() : 0);
    echo 'cleanup: '.($residue ? 'ОСТАЛОСЬ записей: '.$residue : 'свои записи убраны')."\n";
}
exit($failed ? 1 : 0);
