<?php

use skeeks\cms\db\RepeatableMigrationTrait;
use yii\db\Migration;
use yii\db\Query;

/**
 * Договоры в CRM, этап Д1 (owner's decision 10.12.2026): a contract of a
 * company or a person client with its child documents, files and the history
 * of sendings.
 *
 * - `cms_contract_type` — the kind of a contract with the defaults of a new
 *   one; every site gets one kind «Договор» (only a site without kinds, so a
 *   repeated or interrupted run adds nothing twice).
 * - `cms_contract` — a contract; `parent_id` + `child_kind` make an appendix,
 *   an additional agreement or a termination agreement of it (one level).
 * - `cms_contract_file` — files with a role (`role` is a string: packages and
 *   later stages add their own roles).
 * - `cms_contract_send` — every sending is a row; the last one is the summary
 *   `sent_at` / `send_method` of the contract.
 *
 * Rollback is refused while contracts exist or people changed the kinds: the
 * site restores its backup instead.
 */
class m261210_100000__create_tables__cms_contract extends Migration
{
    use RepeatableMigrationTrait;

    public function safeUp()
    {
        // The table comment is part of CREATE TABLE: a run stopped right after it loses nothing.
        $options = fn(string $comment) => $this->db->driverName === 'mysql'
            ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB COMMENT='.$this->db->quoteValue($comment) : null;
        $authors = static function (Migration $m): array {
            return [
                'id' => $m->primaryKey(),
                'created_by' => $m->integer()->null(),
                'updated_by' => $m->integer()->null(),
                'created_at' => $m->integer()->null(),
                'updated_at' => $m->integer()->null(),
            ];
        };
        $authorKeys = function (string $name, string $table): void {
            foreach (['created_by', 'updated_by'] as $column) {
                $this->addForeignKeyIfMissing($name.'__'.$column, $table, $column, '{{%cms_user}}', 'id', 'SET NULL', 'SET NULL');
            }
        };

        // Kinds.
        $type = '{{%cms_contract_type}}';
        $this->createTableIfMissing($type, $authors($this) + [
            'cms_site_id' => $this->integer()->notNull(),
            'name' => $this->string(255)->notNull(),
            'sort' => $this->integer()->notNull()->defaultValue(100),
            'is_active' => $this->boolean()->notNull()->defaultValue(1),
            'term_months' => $this->integer()->null()->comment('Срок нового договора, месяцев; пусто — бессрочно'),
            'is_auto_prolong' => $this->boolean()->notNull()->defaultValue(0)->comment('Автопродление у нового договора'),
            'prolong_months' => $this->integer()->null()->comment('На сколько месяцев продлевается'),
            'notice_days' => $this->integer()->null()->comment('За сколько дней заявляется отказ от продления'),
            'remind_days' => $this->integer()->null()->comment('За сколько дней до срока отказа напоминать'),
        ], $options('Виды договоров'));
        // The starting kind goes before the last object of the table: a run that already made it skips the seed.
        if (!$this->hasForeignKey($type, 'cms_contract_type__cms_site_id')) {
            $now = time();
            foreach ((new Query())->select('id')->from('{{%cms_site}}')->column($this->db) as $siteId) {
                if ((new Query())->from($type)->where(['cms_site_id' => (int)$siteId])->exists($this->db)) {
                    continue;
                }
                $this->insert($type, ['cms_site_id' => (int)$siteId, 'name' => 'Договор', 'sort' => 100, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
        $this->createIndexIfMissing('cms_contract_type__site_name', $type, ['cms_site_id', 'name'], true);
        $this->createIndexIfMissing('cms_contract_type__site_sort', $type, ['cms_site_id', 'sort']);
        $authorKeys('cms_contract_type', $type);
        $this->addForeignKeyIfMissing('cms_contract_type__cms_site_id', $type, 'cms_site_id', '{{%cms_site}}', 'id', 'CASCADE', 'CASCADE');

        // Contracts.
        $contract = '{{%cms_contract}}';
        $columns = $authors($this) + [
            'cms_site_id' => $this->integer()->notNull(),
            'cms_company_id' => $this->integer()->null()->comment('Компания (ровно одно: компания или клиент)'),
            'cms_user_id' => $this->integer()->null()->comment('Клиент'),
            'worker_id' => $this->integer()->null()->comment('Ответственный'),
            'cms_contract_type_id' => $this->integer()->notNull()->comment('Вид договора'),
            'parent_id' => $this->integer()->null()->comment('Основной договор (у дочернего документа)'),
            'child_kind' => $this->string(16)->null()->comment('appendix, addendum, termination'),
            'replaces_contract_id' => $this->integer()->null()->comment('Заменяет договор'),
            'our_contractor_id' => $this->integer()->null()->comment('Наш контрагент'),
            'contractor_id' => $this->integer()->null()->comment('Контрагент стороны'),
        ];
        foreach (['our_contractor' => 'наша сторона', 'contractor' => 'контрагент'] as $prefix => $label) {
            $columns += [
                $prefix.'_type' => $this->string(32)->null()->comment('Снимок реквизитов: '.$label),
                $prefix.'_name' => $this->string(255)->null(),
                $prefix.'_full_name' => $this->string(255)->null(),
                $prefix.'_inn' => $this->string(32)->null(),
                $prefix.'_kpp' => $this->string(32)->null(),
                $prefix.'_ogrn' => $this->string(32)->null(),
                $prefix.'_registration_date' => $this->date()->null(),
                $prefix.'_address' => $this->string(255)->null(),
                $prefix.'_mailing_postcode' => $this->string(32)->null(),
            ];
        }
        $columns += [
            'snapshot_at' => $this->integer()->null()->comment('Когда зафиксирован снимок реквизитов'),
            'number' => $this->string(64)->null()->comment('Номер'),
            'contract_date' => $this->date()->null()->comment('Дата договора'),
            'subject' => $this->text()->null()->comment('Предмет'),
            'comment' => $this->text()->null()->comment('Комментарий'),
            'start_at' => $this->integer()->null()->comment('Начало действия'),
            'end_at' => $this->integer()->null()->comment('Последний день действия; пусто — бессрочно'),
            'is_auto_prolong' => $this->boolean()->notNull()->defaultValue(0)->comment('Автопродление'),
            'prolong_months' => $this->integer()->null(),
            'notice_days' => $this->integer()->null(),
            'remind_days' => $this->integer()->null(),
            'status' => $this->string(16)->notNull()->defaultValue('draft')->comment('draft, active, refusal, terminated'),
            'refusal_at' => $this->integer()->null()->comment('Когда заявлен отказ'),
            'refusal_side' => $this->string(8)->null()->comment('our, party'),
            'ends_at_planned' => $this->integer()->null()->comment('Последний день действия после отказа'),
            'terminated_at' => $this->integer()->null(),
            'termination_reason' => $this->text()->null(),
            'signed_our_at' => $this->integer()->null()->comment('Подписан нами'),
            'signed_party_at' => $this->integer()->null()->comment('Подписан контрагентом'),
            'sent_at' => $this->integer()->null()->comment('Последняя отправка'),
            'send_method' => $this->string(16)->null()->comment('email, edo, paper'),
        ];
        $this->createTableIfMissing($contract, $columns, $options('Договоры'));
        foreach (['cms_site_id', 'cms_company_id', 'cms_user_id', 'worker_id', 'cms_contract_type_id', 'parent_id', 'replaces_contract_id',
                     'our_contractor_id', 'contractor_id', 'number'] as $column) {
            $this->createIndexIfMissing('cms_contract__'.$column, $contract, $column);
        }
        $this->createIndexIfMissing('cms_contract__status_end_at', $contract, ['status', 'end_at']);
        $authorKeys('cms_contract', $contract);
        $this->addForeignKeyIfMissing('cms_contract__cms_site_id', $contract, 'cms_site_id', '{{%cms_site}}', 'id', 'CASCADE', 'CASCADE');
        // A client with contracts is not deleted silently (as with services).
        $this->addForeignKeyIfMissing('cms_contract__cms_company_id', $contract, 'cms_company_id', '{{%cms_company}}', 'id', 'RESTRICT', 'CASCADE');
        $this->addForeignKeyIfMissing('cms_contract__cms_user_id', $contract, 'cms_user_id', '{{%cms_user}}', 'id', 'RESTRICT', 'CASCADE');
        $this->addForeignKeyIfMissing('cms_contract__worker_id', $contract, 'worker_id', '{{%cms_user}}', 'id', 'SET NULL', 'CASCADE');
        $this->addForeignKeyIfMissing('cms_contract__cms_contract_type_id', $contract, 'cms_contract_type_id', $type, 'id', 'RESTRICT', 'CASCADE');
        $this->addForeignKeyIfMissing('cms_contract__parent_id', $contract, 'parent_id', $contract, 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKeyIfMissing('cms_contract__replaces_contract_id', $contract, 'replaces_contract_id', $contract, 'id', 'SET NULL', 'CASCADE');
        // The snapshot keeps the requisites when a contractor is removed.
        $this->addForeignKeyIfMissing('cms_contract__our_contractor_id', $contract, 'our_contractor_id', '{{%cms_contractor}}', 'id', 'SET NULL', 'CASCADE');
        $this->addForeignKeyIfMissing('cms_contract__contractor_id', $contract, 'contractor_id', '{{%cms_contractor}}', 'id', 'SET NULL', 'CASCADE');

        // Files with a role.
        $file = '{{%cms_contract_file}}';
        $this->createTableIfMissing($file, $authors($this) + [
            'cms_contract_id' => $this->integer()->notNull(),
            'storage_file_id' => $this->integer()->notNull(),
            'role' => $this->string(32)->notNull()->defaultValue('other')->comment('draft, sent, signed_our, signed_both, scan, other'),
            'priority' => $this->integer()->notNull()->defaultValue(100),
        ], $options('Файлы договоров'));
        $this->createIndexIfMissing('cms_contract_file__uniq', $file, ['storage_file_id', 'cms_contract_id'], true);
        $this->createIndexIfMissing('cms_contract_file__contract_role', $file, ['cms_contract_id', 'role']);
        $authorKeys('cms_contract_file', $file);
        $this->addForeignKeyIfMissing('cms_contract_file__cms_contract_id', $file, 'cms_contract_id', $contract, 'id', 'CASCADE', 'CASCADE');
        // RESTRICT: the link row is the confirmation of the signatures, a file removed through the storage must not take it away
        // (the model removes the link first). A database where the key was created as CASCADE is corrected by m261210_140000.
        $this->addForeignKeyIfMissing('cms_contract_file__storage_file_id', $file, 'storage_file_id', '{{%cms_storage_file}}', 'id', 'RESTRICT', 'CASCADE');

        // The history of sendings.
        $send = '{{%cms_contract_send}}';
        $this->createTableIfMissing($send, $authors($this) + [
            'cms_contract_id' => $this->integer()->notNull(),
            'sent_at' => $this->integer()->notNull()->comment('Когда отправлен'),
            'method' => $this->string(16)->notNull()->comment('email, edo, paper'),
            'edo_operator' => $this->string(255)->null(),
            'edo_external_id' => $this->string(255)->null()->comment('Номер документа у оператора ЭДО'),
            'recipient' => $this->string(255)->null()->comment('Кому'),
            'storage_file_id' => $this->integer()->null()->comment('Какой файл отправлен'),
            'comment' => $this->text()->null(),
        ], $options('История отправок договоров'));
        $this->createIndexIfMissing('cms_contract_send__contract_sent', $send, ['cms_contract_id', 'sent_at']);
        $this->createIndexIfMissing('cms_contract_send__storage_file_id', $send, 'storage_file_id');
        $authorKeys('cms_contract_send', $send);
        $this->addForeignKeyIfMissing('cms_contract_send__cms_contract_id', $send, 'cms_contract_id', $contract, 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKeyIfMissing('cms_contract_send__storage_file_id', $send, 'storage_file_id', '{{%cms_storage_file}}', 'id', 'SET NULL', 'CASCADE');

        return true;
    }

    public function safeDown()
    {
        $rows = fn(string $table, $where = null) => $this->hasTable($table)
            ? ($where ? (new Query())->from($table)->where($where) : (new Query())->from($table))
            : null;
        // The starting kind has no author; a kind a person added or changed has one.
        $this->refuseRollbackWithData([
            'договоры' => $rows('{{%cms_contract}}'),
            'файлы договоров' => $rows('{{%cms_contract_file}}'),
            'отправки договоров' => $rows('{{%cms_contract_send}}'),
            'виды договоров, добавленные или изменённые людьми' => $rows('{{%cms_contract_type}}', ['or', ['not', ['created_by' => null]], ['not', ['updated_by' => null]]]),
        ]);

        $this->dropTableIfExists('{{%cms_contract_send}}');
        $this->dropTableIfExists('{{%cms_contract_file}}');
        $this->dropTableIfExists('{{%cms_contract}}');
        $this->dropTableIfExists('{{%cms_contract_type}}');

        return true;
    }
}
