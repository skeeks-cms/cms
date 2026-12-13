<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract;

use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsStorageFile;
use yii\db\Connection;

/**
 * The bytes of a file of a contract leave the storage only when the removal
 * is final (step Д1-13).
 *
 * A link of a contract to a file is a row of the database: a rollback brings
 * it back. The file in the storage is not — once deleted it is gone, and a
 * restored link would point to nothing. So the code that removes a link
 * (the form of a contract, a deleted draft) does not delete the storage file
 * itself: it calls {@see schedule()}, and the file is deleted
 *
 * - after the commit of the outermost transaction — Yii raises
 *   Connection::EVENT_COMMIT_TRANSACTION only there, never for a savepoint;
 * - and only if no contract links to it at that moment: a nested transaction
 *   rolled back inside a committed outer one restores its link without any
 *   event, and its file stays;
 * - never after a rollback of the outermost transaction: the list is dropped.
 *
 * Without an active transaction the file is deleted at once, by the same
 * check. A failure of the storage after the commit is logged, not thrown:
 * the removal of the link is already stored.
 */
class ContractFileRemoval
{
    /** @var int[] storage file id => id, waiting for the commit */
    private static $pending = [];

    /** @var bool the handlers of the connection are attached */
    private static $attached = false;

    /**
     * The link to the file has been removed: delete the file when it is final.
     *
     * @param int $storageFileId
     */
    public static function schedule(int $storageFileId): void
    {
        if ($storageFileId <= 0) {
            return;
        }
        $db = CmsContract::getDb();
        $transaction = $db->getTransaction();
        if (!$transaction || !$transaction->isActive) {
            static::remove([$storageFileId]);

            return;
        }
        if (!static::$attached) {
            $db->on(Connection::EVENT_COMMIT_TRANSACTION, [static::class, 'flush']);
            $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, [static::class, 'forget']);
            static::$attached = true;
        }
        static::$pending[$storageFileId] = $storageFileId;
    }

    /** @return int[] the files waiting for the commit */
    public static function pending(): array
    {
        return array_values(static::$pending);
    }

    /** The outermost transaction is committed. */
    public static function flush($event = null): void
    {
        $ids = static::pending();
        static::detach();
        static::remove($ids);
    }

    /** The outermost transaction is rolled back: the links are back, nothing is deleted. */
    public static function forget($event = null): void
    {
        static::detach();
    }

    private static function detach(): void
    {
        static::$pending = [];
        if (static::$attached) {
            $db = CmsContract::getDb();
            $db->off(Connection::EVENT_COMMIT_TRANSACTION, [static::class, 'flush']);
            $db->off(Connection::EVENT_ROLLBACK_TRANSACTION, [static::class, 'forget']);
            static::$attached = false;
        }
    }

    /**
     * @param int[] $ids
     */
    private static function remove(array $ids): void
    {
        if (!$ids) {
            return;
        }
        $linked = array_map('intval', CmsContractFile::find()->select('storage_file_id')->andWhere(['storage_file_id' => $ids])->column());
        // A file an edition of a template still names stays too (the removal of an edition comes here as well).
        if (\skeeks\cms\models\CmsContractTemplate::ready()) {
            $linked = array_merge($linked, array_map('intval', \skeeks\cms\models\CmsContractTemplateVersion::find()
                ->select('storage_file_id')->andWhere(['storage_file_id' => $ids])->column()));
        }
        foreach (CmsStorageFile::findAll(array_diff($ids, $linked)) as $file) {
            try {
                $file->delete();
            } catch (\Throwable $e) {
                \Yii::error('Файл договора #'.(int)$file->id.' не удалён из хранилища: '.$e->getMessage(), __METHOD__);
            }
        }
    }
}
