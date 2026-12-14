<?php
/**
 * Договоры (Д1-1) on a SEPARATE MySQL database: the migration of the contract tables resumes
 * after a run stopped at any statement (MySQL does not roll DDL back, the history row is written
 * after safeUp), a repeated up changes nothing and adds no second kind «Договор», a rollback
 * with contracts, files, sendings or kinds changed by people is refused before the first DDL,
 * and an empty one is reverted and applied again. The ready tabs of the list are added once.
 *
 * The database (TEST_DB_NAME, skeeks_contract by default) gets empty copies of the tables the
 * migrations refer to from the stand database (TEST_DB_SOURCE, skeeks_local) and is dropped at
 * the end. The stand database is never changed.
 *
 * CONTRACT_MIGRATIONS_TEST=local php tests/contract-migrations-repeat-stand.php
 *   TEST_DB_HOST (db), TEST_DB_USER (root), TEST_DB_PASSWORD (root)
 */
if (getenv('CONTRACT_MIGRATIONS_TEST') !== 'local') {
    throw new RuntimeException('Set CONTRACT_MIGRATIONS_TEST=local.');
}
$root = getenv('TEST_APP_ROOT') ?: '/app';
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
$harness = require __DIR__.'/support/migration-interrupt.php';
$host = getenv('TEST_DB_HOST') ?: 'db';
$user = getenv('TEST_DB_USER') ?: 'root';
$password = getenv('TEST_DB_PASSWORD') ?: 'root';
$name = getenv('TEST_DB_NAME') ?: 'skeeks_contract';
$source = getenv('TEST_DB_SOURCE') ?: 'skeeks_local';
if ($name === $source) {
    throw new RuntimeException('The test database must not be the stand database.');
}

$class = 'm261210_100000__create_tables__cms_contract';
$showings = 'm261210_110000__insert_backend_showing__cms_contract';
$tables = ['cms_contract_type', 'cms_contract', 'cms_contract_file', 'cms_contract_send'];
// The tables the foreign keys point to.
$copy = ['cms_site', 'cms_user', 'cms_company', 'cms_contractor', 'cms_storage_file', 'backend_showing'];

$server = new PDO('mysql:host='.$host, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `$name`; CREATE DATABASE `$name` CHARACTER SET utf8mb4");
$fail = 0;
$expect = static function (bool $ok, string $what) use (&$fail) { $fail += $ok ? 0 : 1; echo ($ok ? 'ok    ' : 'FAIL  ').$what."\n"; };
try {
    $server->exec("SET FOREIGN_KEY_CHECKS = 0");
    foreach ($copy as $table) {
        $server->exec("CREATE TABLE `$name`.`$table` LIKE `$source`.`$table`");
    }
    new yii\console\Application(['id' => 'contract-migrations', 'basePath' => $root, 'components' => ['db' => [
        'class' => yii\db\Connection::class, 'dsn' => 'mysql:host='.$host.';dbname='.$name, 'username' => $user, 'password' => $password, 'charset' => 'utf8mb4']]]);
    $db = Yii::$app->db;
    require_once dirname(__DIR__).'/src/migrations/'.$class.'.php';
    require_once dirname(__DIR__).'/src/migrations/'.$showings.'.php';
    $db->createCommand('SET FOREIGN_KEY_CHECKS = 0')->execute();
    // Two sites: each gets its own starting kind.
    $db->createCommand()->batchInsert('cms_site', ['id', 'name'], [[1, 'Первый'], [2, 'Второй']])->execute();
    $count = static fn(string $table, $where = []) => (int)(new yii\db\Query())->from($table)->andWhere($where)->count('*', $db);
    $exists = static fn(string $table) => $db->getTableSchema($table, true) !== null;

    // Every interruption point of the migration: up resumes to one schema, down returns the schema before it.
    $harness->check($db, $class, $tables, $expect);
    $expect($count('cms_contract_type') === 2 && $count('cms_contract_type', ['name' => 'Договор', 'cms_site_id' => 1]) === 1,
        'виды: по одному «Договор» на сайт после всех прерываний и повторов ('.$count('cms_contract_type').')');
    $schema = $harness->snapshot($db, $tables);

    // A repeated up keeps what people changed: a renamed kind is not added again.
    $db->createCommand()->update('cms_contract_type', ['name' => 'Договор оказания услуг'], ['cms_site_id' => 1])->execute();
    $error = $harness->run($db, $class, 'safeUp');
    $expect($error === null && $count('cms_contract_type', ['cms_site_id' => 1]) === 1 && $harness->snapshot($db, $tables) === $schema,
        'повторный up: переименованный вид остаётся один, схема та же'.($error ? ' — '.$error : ''));
    $db->createCommand()->update('cms_contract_type', ['name' => 'Договор'], ['cms_site_id' => 1])->execute();

    // The rollback is refused with every kind of data, before the first DDL.
    $refused = static function (string $what, string $label) use ($harness, $db, $class, $tables, $schema, $expect) {
        $error = $harness->run($db, $class, 'safeDown');
        $expect($error !== null && strpos($error, 'Откат невозможен') !== false && strpos($error, $label) !== false && $harness->snapshot($db, $tables) === $schema,
            $what.': откат отклонён, схема не изменена'.($error ? ' — '.mb_substr($error, 0, 90) : ' — отката не было отказа'));
    };
    $typeId = (int)(new yii\db\Query())->select('id')->from('cms_contract_type')->where(['cms_site_id' => 1])->scalar($db);
    $db->createCommand()->insert('cms_contract', ['id' => 900001, 'cms_site_id' => 1, 'cms_contract_type_id' => $typeId, 'cms_company_id' => 900001, 'number' => 'Проверка'])->execute();
    $refused('договор', 'договоры: 1');
    $db->createCommand()->insert('cms_contract_file', ['cms_contract_id' => 900001, 'storage_file_id' => 900001, 'role' => 'scan'])->execute();
    $db->createCommand()->insert('cms_contract_send', ['cms_contract_id' => 900001, 'sent_at' => time(), 'method' => 'email'])->execute();
    $refused('договор с файлом и отправкой', 'файлы договоров: 1');
    $refused('договор с файлом и отправкой', 'отправки договоров: 1');
    $db->createCommand()->delete('cms_contract_send')->execute();
    $db->createCommand()->delete('cms_contract_file')->execute();
    $db->createCommand()->delete('cms_contract')->execute();
    $db->createCommand()->update('cms_contract_type', ['updated_by' => 900001], ['cms_site_id' => 1])->execute();
    $refused('вид, изменённый человеком', 'виды договоров, добавленные или изменённые людьми: 1');
    $db->createCommand()->update('cms_contract_type', ['updated_by' => null], ['cms_site_id' => 1])->execute();

    // Without data: down drops the four tables, a repeated down is safe, up brings the same schema back.
    $error = $harness->run($db, $class, 'safeDown');
    $expect($error === null && !array_filter($tables, $exists), 'без данных: откат убирает таблицы'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $class, 'safeDown');
    $expect($error === null, 'повторный откат безопасен'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $class, 'safeUp');
    $expect($error === null && $harness->snapshot($db, $tables) === $schema && $count('cms_contract_type') === 2, 'up возвращает ту же схему и виды'.($error ? ' — '.$error : ''));

    // The ready tabs of the list: once per site; a first-opening unnamed tab becomes «Все»; named ones stay.
    $key = 'cms/admin-cms-contract/index';
    $db->createCommand()->insert('backend_showing', ['cms_site_id' => 2, 'key' => $key, 'is_default' => 1, 'name' => null, 'priority' => 100])->execute();
    $error = $harness->run($db, $showings, 'safeUp');
    $names = static fn(int $site) => (new yii\db\Query())->select('name')->from('backend_showing')->where(['key' => $key, 'cms_site_id' => $site])->orderBy(['priority' => SORT_ASC])->column($db);
    $expected = ['Все', 'Черновики', 'Отправлены, не подписаны', 'Нет нашего экземпляра', 'Нет подписи контрагента', 'Срок отказа близко', 'Истекли'];
    $expect($error === null && $names(1) === $expected && $names(2) === $expected, 'вкладки списка: семь на каждом сайте'.($error ? ' — '.$error : ''));
    $expect($count('backend_showing', ['key' => $key, 'is_default' => 1]) === 2 && $count('backend_showing', ['key' => $key, 'cms_site_id' => 2]) === 7,
        'безымянная вкладка первого открытия стала «Все», вкладка по умолчанию одна на сайт');
    $db->createCommand()->update('backend_showing', ['name' => 'Мои'], ['key' => $key, 'cms_site_id' => 1, 'name' => 'Черновики'])->execute();
    $error = $harness->run($db, $showings, 'safeUp');
    $expect($error === null && $count('backend_showing', ['key' => $key]) === 14 && $count('backend_showing', ['key' => $key, 'name' => 'Мои']) === 1,
        'повтор: вкладки не дублируются, переименованная остаётся');
    $config = json_decode((string)(new yii\db\Query())->select('config_jsoned')->from('backend_showing')->where(['key' => $key, 'cms_site_id' => 2, 'name' => 'Истекли'])->scalar($db), true);
    $expect(($config['skeeks\\cms\\backend\\widgets\\FiltersWidget'][$key]['filterValues']['state'] ?? null) === 'expired', 'вкладка «Истекли» хранит фильтр состояния');

    // Д1-5 (review 19): the rollback removes only the tabs of the migration, on every site. A public tab a person
    // made under the same name (it has an author) stays — on a site the migration skipped and on a site it filled.
    $db->createCommand()->batchInsert('cms_site', ['id', 'name'], [[3, 'Третий']])->execute();
    $db->createCommand()->batchInsert('backend_showing', ['id', 'cms_site_id', 'key', 'is_default', 'name', 'priority', 'created_by'], [
        [920001, 3, $key, 0, 'Черновики', 100, 7],   // before the migration: the site keeps its own tabs
        [920002, 2, $key, 0, 'Истекли', 500, 7],      // after the migration, by a person
    ])->execute();
    $error = $harness->run($db, $showings, 'safeUp');
    $expect($error === null && $names(3) === ['Черновики'], 'вкладки: сайт со своей именованной вкладкой миграция не трогает'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $showings, 'safeDown');
    $left = static fn(int $site) => array_map('intval', (new yii\db\Query())->select('id')->from('backend_showing')->where(['key' => $key, 'cms_site_id' => $site])->orderBy(['id' => SORT_ASC])->column($db));
    $expect($error === null && $left(3) === [920001], 'откат вкладок: вкладка человека на пропущенном сайте остаётся'.($error ? ' — '.$error : ''));
    $expect($left(2) === [920002], 'откат вкладок: на втором сайте убраны вкладки миграции, вкладка человека с тем же именем остаётся ('.implode(',', $left(2)).')');
    $expect($names(1) === ['Мои'], 'откат вкладок: на первом сайте остаётся только переименованная человеком ('.implode(',', $names(1)).')');
    $db->createCommand()->delete('backend_showing', ['key' => $key])->execute();
    $db->createCommand()->delete('cms_site', ['id' => 3])->execute();

    // Д1-5 (review 6): the key of a contract file to the storage is RESTRICT — on a new installation at once, and
    // m261210_140000 corrects a database where it was created as CASCADE.
    $fileKeyClass = 'm261210_140000__alter_fk__cms_contract_file_storage';
    require_once dirname(__DIR__).'/src/migrations/'.$fileKeyClass.'.php';
    $fileRule = static fn() => (string)$db->createCommand("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'cms_contract_file__storage_file_id'")->queryScalar();
    // With the foreign key checks off (this test) MariaDB reports a RESTRICT key as NO ACTION: InnoDB refuses at once with both.
    $restricts = static fn() => in_array($fileRule(), ['RESTRICT', 'NO ACTION'], true);
    $expect($restricts(), 'файл договора: на новой установке ключ на хранилище запрещает удаление ('.$fileRule().')');
    $db->createCommand('ALTER TABLE cms_contract_file DROP FOREIGN KEY cms_contract_file__storage_file_id')->execute();
    $db->createCommand('ALTER TABLE cms_contract_file ADD CONSTRAINT cms_contract_file__storage_file_id FOREIGN KEY (storage_file_id) REFERENCES cms_storage_file (id) ON DELETE CASCADE ON UPDATE CASCADE')->execute();
    $db->getSchema()->refresh();
    $expect($fileRule() === 'CASCADE', 'заготовка: ключ создан каскадным, как в базе до исправления');
    $error = $harness->run($db, $fileKeyClass, 'safeUp');
    $expect($error === null && $restricts(), 'файл договора: миграция исправляет ключ CASCADE на запрет ('.$fileRule().')'.($error ? ' — '.$error : ''));
    $fileSchema = $harness->snapshot($db, ['cms_contract_file']);
    $error = $harness->run($db, $fileKeyClass, 'safeUp');
    $expect($error === null && $harness->snapshot($db, ['cms_contract_file']) === $fileSchema, 'файл договора: повтор миграции ничего не меняет'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $fileKeyClass, 'safeDown');
    $expect($error === null && $restricts(), 'файл договора: откат оставляет запрет'.($error ? ' — '.$error : ''));

    // ============ Д1-2: `cms_deal.cms_contract_id` — every interruption point, the rollback guard, the foreign key rule.
    $dealClass = 'm261210_120000__alter_table__cms_deal_contract';
    $controlClass = 'm261210_130000__update_backend_showing__contract_control';
    require_once dirname(__DIR__).'/src/migrations/'.$dealClass.'.php';
    require_once dirname(__DIR__).'/src/migrations/'.$controlClass.'.php';
    // The stand table may already have the column: the copy starts without it, as a site before the migration.
    $db->createCommand("CREATE TABLE `cms_deal` LIKE `$source`.`cms_deal`")->execute();
    if ($db->getTableSchema('cms_deal', true)->getColumn('cms_contract_id')) {
        $db->createCommand('ALTER TABLE `cms_deal` DROP COLUMN `cms_contract_id`')->execute();
    }
    $hasColumn = static fn() => $db->getTableSchema('cms_deal', true)->getColumn('cms_contract_id') !== null;
    $expect(!$hasColumn(), 'услуги: копия таблицы без колонки договора');
    $harness->check($db, $dealClass, ['cms_deal'], $expect);
    $error = $harness->run($db, $dealClass, 'safeUp');
    $dealSchema = $harness->snapshot($db, ['cms_deal']);
    $rule = (new yii\db\Query())->select('DELETE_RULE')->from('information_schema.REFERENTIAL_CONSTRAINTS')
        ->where(['CONSTRAINT_SCHEMA' => $name, 'TABLE_NAME' => 'cms_deal', 'CONSTRAINT_NAME' => 'cms_deal__cms_contract_id'])->scalar($db);
    $expect($error === null && $hasColumn() && $rule === 'SET NULL', 'услуги: колонка договора с внешним ключом, удаление договора — пусто ('.var_export($rule, true).')'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $dealClass, 'safeUp');
    $expect($error === null && $harness->snapshot($db, ['cms_deal']) === $dealSchema, 'услуги: повторный up ничего не меняет'.($error ? ' — '.$error : ''));

    // A service linked to a contract: the rollback is refused before the first DDL (own rows of the test).
    $db->createCommand()->insert('cms_contract', ['id' => 900002, 'cms_site_id' => 1, 'cms_contract_type_id' => $typeId, 'cms_company_id' => 900001, 'number' => 'Услуга'])->execute();
    $db->createCommand("SET SESSION sql_mode = ''")->execute();
    $db->createCommand()->insert('cms_deal', ['id' => 900001, 'name' => 'Проверка', 'cms_company_id' => 900001, 'cms_contract_id' => 900002])->execute();
    $error = $harness->run($db, $dealClass, 'safeDown');
    $expect($error !== null && strpos($error, 'Откат невозможен') !== false && strpos($error, 'услуги с договором: 1') !== false && $harness->snapshot($db, ['cms_deal']) === $dealSchema,
        'услуга с договором: откат отклонён, схема не изменена'.($error ? ' — '.mb_substr($error, 0, 90) : ' — отказа не было'));
    $db->createCommand()->update('cms_deal', ['cms_contract_id' => null], ['id' => 900001])->execute();
    $error = $harness->run($db, $dealClass, 'safeDown');
    $expect($error === null && !$hasColumn() && $count('cms_deal') === 1, 'услуги без договоров: откат убирает колонку, услуги остаются'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $dealClass, 'safeDown');
    $expect($error === null, 'услуги: повторный откат безопасен'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $dealClass, 'safeUp');
    $expect($error === null && $harness->snapshot($db, ['cms_deal']) === $dealSchema, 'услуги: up возвращает ту же схему'.($error ? ' — '.$error : ''));
    $db->createCommand()->delete('cms_deal')->execute();
    $db->createCommand()->delete('cms_contract')->execute();

    // ============ Д1-2: the control tabs of «Услуги» and the columns and filters of the saved views.
    $grid = 'skeeks\\cms\\backend\\widgets\\GridViewWidget';
    $filters = 'skeeks\\cms\\backend\\widgets\\FiltersWidget';
    $dealKey = 'cms/admin-cms-deal/index';
    $companyKey = 'cms/admin-cms-company/index';
    $clientKey = 'cms/admin-user/index';
    $view = static function (int $id, int $site, string $viewKey, ?string $viewName, array $config, ?int $userId = null) use ($db) {
        $db->createCommand()->insert('backend_showing', ['id' => $id, 'cms_site_id' => $site, 'cms_user_id' => $userId, 'key' => $viewKey, 'name' => $viewName,
            'is_default' => $viewName === null ? 1 : 0, 'priority' => 100, 'config_jsoned' => json_encode($config)])->execute();
    };
    $view(910001, 1, $dealKey, null, [$grid => [$dealKey => ['visibleColumns' => ['checkbox', 'actions', 'customName', 'amount', 'client']]],
        $filters => [$dealKey => ['visibleFilters' => ['id', 'name'], 'filterValues' => ['name' => 'сайт']]]]);
    // An export view of one column and a personal view without the anchor column: no column is forced in.
    $view(910002, 1, $dealKey, 'Выгрузка', [$grid => [$dealKey => ['visibleColumns' => ['customName']]]], 900001);
    $view(910003, 1, $companyKey, 'Клиенты', [$grid => [$companyKey => ['visibleColumns' => ['custom', 'countDeals', 'countNotPaidBills']]],
        $filters => [$companyKey => ['visibleFilters' => ['q', 'custom']]]]);
    $view(910004, 2, $clientKey, null, [$filters => [$clientKey => ['visibleFilters' => ['q', 'is_active']]]]);
    $view(910005, 2, $dealKey, 'Действующие без договора', [], null);
    // A public tab of a person has an author; the tabs of the migration have none.
    $db->createCommand()->update('backend_showing', ['created_by' => 7], ['id' => 910005])->execute();
    $stored = static fn(int $id) => json_decode((string)(new yii\db\Query())->select('config_jsoned')->from('backend_showing')->where(['id' => $id])->scalar($db), true);
    $tabs = static fn(int $site) => (new yii\db\Query())->select('name')->from('backend_showing')
        ->where(['key' => $dealKey, 'cms_site_id' => $site, 'cms_user_id' => null])->andWhere(['not', ['name' => null]])->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])->column($db);

    $error = $harness->run($db, $controlClass, 'safeUp');
    $expect($error === null && $tabs(1) === ['Действующие без договора', 'Договор истёк или расторгнут'], 'услуги: две готовые вкладки контроля на сайте'.($error ? ' — '.$error : ''));
    $expect($tabs(2) === ['Действующие без договора', 'Договор истёк или расторгнут'] && $count('backend_showing', ['key' => $dealKey, 'cms_site_id' => 2, 'name' => 'Действующие без договора']) === 1,
        'услуги: вкладка с таким именем уже есть — вторая не добавляется');
    $tab = json_decode((string)(new yii\db\Query())->select('config_jsoned')->from('backend_showing')
        ->where(['key' => $dealKey, 'cms_site_id' => 1, 'name' => 'Договор истёк или расторгнут'])->scalar($db), true);
    $expect(($tab[$filters][$dealKey]['filterValues']['contract_control'] ?? null) === 'ended' && in_array('contract_control', $tab[$filters][$dealKey]['visibleFilters'], true),
        'услуги: вкладка хранит значение фильтра «Договор»');
    $expect($stored(910001)[$grid][$dealKey]['visibleColumns'] === ['checkbox', 'actions', 'customName', 'amount', 'client', 'contract']
        && $stored(910001)[$filters][$dealKey]['visibleFilters'] === ['id', 'name', 'contract_control'] && $stored(910001)[$filters][$dealKey]['filterValues'] === ['name' => 'сайт'],
        'услуги: сохранённый вид получил колонку «Договор» после клиента и фильтр, остальные настройки на месте');
    $expect($stored(910002)[$grid][$dealKey]['visibleColumns'] === ['customName'], 'услуги: вид без колонки клиента (выгрузка) не меняется');
    $expect($stored(910003)[$grid][$companyKey]['visibleColumns'] === ['custom', 'countDeals', 'countContracts', 'countNotPaidBills']
        && $stored(910003)[$filters][$companyKey]['visibleFilters'] === ['q', 'custom'], 'компании: колонка «Договоры» после просроченных услуг, фильтры не тронуты');
    $expect($stored(910004)[$filters][$clientKey]['visibleFilters'] === ['q', 'is_active', 'deals_no_contract'], 'клиенты: фильтр «Есть услуги без договора» добавлен в сохранённый вид');

    $before = (new yii\db\Query())->select(['id', 'name', 'config_jsoned'])->from('backend_showing')->orderBy(['id' => SORT_ASC])->all($db);
    $error = $harness->run($db, $controlClass, 'safeUp');
    $expect($error === null && (new yii\db\Query())->select(['id', 'name', 'config_jsoned'])->from('backend_showing')->orderBy(['id' => SORT_ASC])->all($db) === $before,
        'контроль: повтор миграции ничего не добавляет дважды'.($error ? ' — '.$error : ''));

    $error = $harness->run($db, $controlClass, 'safeDown');
    $expect($tabs(2) === ['Действующие без договора'] && $count('backend_showing', ['id' => 910005]) === 1,
        'контроль: откат на втором сайте убирает вкладку миграции и оставляет вкладку человека с именем готовой ('.implode(', ', $tabs(2)).')');
    $expect($error === null && $tabs(1) === [] && $stored(910001)[$grid][$dealKey]['visibleColumns'] === ['checkbox', 'actions', 'customName', 'amount', 'client']
        && $stored(910001)[$filters][$dealKey]['visibleFilters'] === ['id', 'name'] && $stored(910003)[$grid][$companyKey]['visibleColumns'] === ['custom', 'countDeals', 'countNotPaidBills']
        && $stored(910004)[$filters][$clientKey]['visibleFilters'] === ['q', 'is_active'], 'контроль: откат убирает вкладки, колонки и фильтры'.($error ? ' — '.$error : ''));

    // ============ Д1-10 / Д1-11: the columns and the index of 11.12 — every interruption point, a rollback with
    // data, and the readiness of the code on the real schema between two statements of a migration.
    $marksClass = 'm261211_110000__alter_tables__cms_contract_replaced_stale';
    $edoClass = 'm261211_130000__alter_table__cms_contract_send_edo_document';
    $uniqueClass = 'm261211_140000__create_index__cms_contract_replaces_uniq';
    $termLogClass = 'm261211_150000__update_cms_log__contract_term_changed';
    foreach ([$marksClass, $edoClass, $uniqueClass, $termLogClass] as $one) {
        require_once dirname(__DIR__).'/src/migrations/'.$one.'.php';
    }
    $contractTables = ['cms_contract', 'cms_contract_file', 'cms_contract_send'];
    $typeId = (int)(new yii\db\Query())->select('id')->from('cms_contract_type')->where(['cms_site_id' => 1])->scalar($db);
    $newContract = static function (array $more = []) use ($db, $typeId): int {
        $db->createCommand()->insert('cms_contract', $more + ['cms_site_id' => 1, 'cms_company_id' => 1, 'cms_contract_type_id' => $typeId, 'status' => 'draft', 'is_auto_prolong' => 0])->execute();

        return (int)$db->getLastInsertID();
    };
    $columnsCache = new ReflectionProperty(\skeeks\cms\models\CmsContract::class, '_columns');
    $columnsCache->setAccessible(true);
    $ready = static function () use ($db, $columnsCache): array {
        $db->getSchema()->refresh();
        $columnsCache->setValue(null, []);

        return [\skeeks\cms\models\CmsContract::hasColumn('replaced_end_at'), \skeeks\cms\models\CmsContract::proofColumnsReady()];
    };

    $expect($ready() === [false, false], 'готовность до миграции 110000: колонок нет — замена и смена сторон не готовы');
    $harness->check($db, $marksClass, $contractTables, $expect);
    // The real schema after each statement of the migration: the code sees exactly what is there.
    $harness->run($db, $marksClass, 'safeDown');
    $harness->run($db, $marksClass, 'safeUp', 2);
    $expect($ready() === [true, false], 'готовность на промежуточной схеме (добавлена только колонка замены): замена готова, смена сторон — нет');
    $harness->run($db, $marksClass, 'safeUp', 3);
    $expect($ready() === [true, false], 'готовность на промежуточной схеме (есть stale_at файлов, нет у отправок): смена сторон не готова');
    $error = $harness->run($db, $marksClass, 'safeUp');
    $expect($error === null && $ready() === [true, true], 'после полного up всё готово'.($error ? ' — '.$error : ''));
    // A rollback with stored marks is refused before the first DDL: the meaning would be lost for good.
    $marksSchema = $harness->snapshot($db, $contractTables);
    $replacedId = $newContract(['status' => 'active', 'replaced_end_at' => 1797000000]);
    $error = $harness->run($db, $marksClass, 'safeDown');
    $expect($error !== null && mb_strpos($error, 'заменённые другими: 1') !== false && $harness->snapshot($db, $contractTables) === $marksSchema,
        'откат 110000 с заменённым договором отклонён, схема не тронута');
    $db->createCommand()->update('cms_contract', ['replaced_end_at' => null], ['id' => $replacedId])->execute();
    $db->createCommand()->insert('cms_contract_send', ['cms_contract_id' => $replacedId, 'sent_at' => 1797000000, 'method' => 'edo', 'stale_at' => 1797000001])->execute();
    $error = $harness->run($db, $marksClass, 'safeDown');
    $expect($error !== null && mb_strpos($error, 'отправки договоров') !== false && $count('cms_contract_send', ['not', ['stale_at' => null]]) === 1,
        'откат 110000 с отправкой «до смены сторон» отклонён, пометка на месте');
    $error = $harness->run($db, $marksClass, 'safeUp');
    $expect($error === null && $count('cms_contract_send', ['not', ['stale_at' => null]]) === 1 && $harness->snapshot($db, $contractTables) === $marksSchema,
        'повторный up после отказа отката ничего не меняет и не теряет'.($error ? ' — '.$error : ''));

    // m261211_130000: the ЭДО document field holds a link; a rollback with a long value is refused.
    $harness->check($db, $edoClass, ['cms_contract_send'], $expect);
    $long = 'https://edo.example.test/'.str_repeat('d', 600);
    $db->createCommand()->update('cms_contract_send', ['edo_external_id' => $long], ['cms_contract_id' => $replacedId])->execute();
    $error = $harness->run($db, $edoClass, 'safeDown');
    $expect($error !== null && (string)(new yii\db\Query())->select('edo_external_id')->from('cms_contract_send')->where(['cms_contract_id' => $replacedId])->scalar($db) === $long,
        'откат 130000 со ссылкой длиннее 255 символов отклонён, ссылка цела');
    $db->createCommand()->update('cms_contract_send', ['edo_external_id' => 'D-1'], ['cms_contract_id' => $replacedId])->execute();
    $error = $harness->run($db, $edoClass, 'safeDown');
    $expect($error === null && (int)$db->getTableSchema('cms_contract_send', true)->getColumn('edo_external_id')->size === 255, 'откат 130000 с короткими значениями проходит'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $edoClass, 'safeUp');
    $expect($error === null && (int)$db->getTableSchema('cms_contract_send', true)->getColumn('edo_external_id')->size === 2000, '130000 применяется снова'.($error ? ' — '.$error : ''));

    // m261211_140000 (В7): one replacer per contract — conflicts in the data are counted and refused, then the index holds.
    $harness->check($db, $uniqueClass, ['cms_contract'], $expect);
    $harness->run($db, $uniqueClass, 'safeDown');
    $oldId = $newContract(['status' => 'active']);
    $firstId = $newContract(['replaces_contract_id' => $oldId]);
    $secondId = $newContract(['replaces_contract_id' => $oldId]);
    $error = $harness->run($db, $uniqueClass, 'safeUp');
    $hasUnique = static fn() => (bool)$db->createCommand("SHOW INDEX FROM cms_contract WHERE Key_name = 'cms_contract__replaces_uniq'")->queryOne();
    $expect($error !== null && mb_strpos($error, 'несколькими договорами: 1') !== false && !$hasUnique(), '140000 с двумя заменами одного договора отклонена и называет число конфликтов');
    $db->createCommand()->update('cms_contract', ['replaces_contract_id' => null], ['id' => $secondId])->execute();
    $error = $harness->run($db, $uniqueClass, 'safeUp');
    $expect($error === null && $hasUnique(), '140000 после исправления данных применяется'.($error ? ' — '.$error : ''));
    $refusedDuplicate = false;
    try {
        $db->createCommand()->update('cms_contract', ['replaces_contract_id' => $oldId], ['id' => $secondId])->execute();
    } catch (\yii\db\IntegrityException $e) {
        $refusedDuplicate = true;
    }
    $expect($refusedDuplicate && $count('cms_contract', ['replaces_contract_id' => null]) >= 2, 'после 140000 база не принимает вторую замену того же договора; договоров без замены сколько угодно');
    $error = $harness->run($db, $uniqueClass, 'safeUp');
    $expect($error === null && $hasUnique(), '140000: повтор ничего не меняет'.($error ? ' — '.$error : ''));

    // m261211_150000 (Б4): the number of an agreement leaves the stored feed texts; a repeat changes nothing.
    if (!$exists('cms_log')) {
        $db->createCommand("CREATE TABLE `cms_log` LIKE `$source`.`cms_log`")->execute();
        $db->getSchema()->refresh();
    }
    $db->createCommand()->batchInsert('cms_log', ['log_type', 'comment'], [
        ['contract_term_changed', 'Срок изменён доп. соглашением № ДС-7: было с 01.01.2026 по 31.12.2026, стало с 01.01.2026 по 31.12.2027'],
        ['contract_term_changed', 'Срок изменён доп. соглашением: было с 01.01.2026, бессрочно, стало с 01.01.2026 по 31.12.2027'],
        ['comment', 'Срок изменён доп. соглашением № ДС-8: было так, стало так'],
    ])->execute();
    $comments = static fn() => (new yii\db\Query())->select('comment')->from('cms_log')->orderBy(['id' => SORT_ASC])->column($db);
    $error = $harness->run($db, $termLogClass, 'safeUp');
    $after = $comments();
    $expect($error === null && $after[0] === 'Срок изменён доп. соглашением: было с 01.01.2026 по 31.12.2026, стало с 01.01.2026 по 31.12.2027'
        && $after[1] === 'Срок изменён доп. соглашением: было с 01.01.2026, бессрочно, стало с 01.01.2026 по 31.12.2027' && mb_strpos($after[2], '№ ДС-8') !== false,
        '150000: номер соглашения убран из записей о смене срока, чужие записи не тронуты'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $termLogClass, 'safeUp');
    $expect($error === null && $comments() === $after, '150000: повтор ничего не меняет'.($error ? ' — '.$error : ''));

    // ============ Д2-1: the signer of a contractor, the e-mails for documents and their place in the snapshot of a
    // contract (m261213_100000) — every interruption point, the readiness on the real schema between two statements,
    // a rollback with data.
    $signerClass = 'm261213_100000__alter_tables__cms_contractor_signer';
    require_once dirname(__DIR__).'/src/migrations/'.$signerClass.'.php';
    $signerTables = ['cms_contractor', 'cms_contract'];
    $signerFields = ['signer_name', 'signer_name_genitive', 'signer_position', 'signer_position_genitive', 'signer_basis', 'doc_emails'];
    // The copy of `cms_contractor` is made LIKE the stand table, which may have the columns already: the test starts
    // from the schema before the migration.
    foreach ($signerFields as $field) {
        if ($db->getTableSchema('cms_contractor', true)->getColumn($field)) {
            $db->createCommand()->dropColumn('cms_contractor', $field)->execute();
        }
    }
    $contractorClass = \skeeks\cms\models\CmsContractor::class;
    $contractClass = \skeeks\cms\models\CmsContract::class;
    $signerCaches = [new ReflectionProperty($contractorClass, '_signerColumns'), new ReflectionProperty($contractClass, '_snapshotSigner')];
    foreach ($signerCaches as $cache) {
        $cache->setAccessible(true);
    }
    $signerReady = static function () use ($db, $signerCaches, $contractorClass, $contractClass): array {
        $db->getSchema()->refresh();
        foreach ($signerCaches as $cache) {
            $cache->setValue(null, null);
        }

        return [$contractorClass::hasSignerColumns(), $contractClass::contractorSnapshotHasSigner(), in_array('signer_name', $contractClass::contractorSnapshotFields(), true)];
    };
    $expect($signerReady() === [false, false, false], 'Д2-1: до миграции колонок подписанта нет — поля контрагента и снимка не готовы');
    $harness->check($db, $signerClass, $signerTables, $expect);
    // The real schema after each statement of the migration (the statements are counted by the harness, not assumed):
    // the fields of the contractor are ready only with all six columns, the snapshot only with all twelve.
    $present = static function (string $table, array $columns) use ($db): int {
        $schema = $db->getTableSchema($table, true);

        return count(array_filter($columns, static fn($column) => $schema->getColumn($column) !== null));
    };
    $snapshotColumns = [];
    foreach (['our_contractor', 'contractor'] as $prefix) {
        foreach ($signerFields as $field) {
            $snapshotColumns[] = $prefix.'_'.$field;
        }
    }
    $seen = ['partial contractor' => false, 'contractor only' => false, 'partial snapshot' => false];
    $consistent = true;
    $partialChecked = false;
    for ($limit = 2; $limit < 60; $limit++) {
        $harness->run($db, $signerClass, 'safeDown');
        if ($harness->run($db, $signerClass, 'safeUp', $limit) === null) {
            break;
        }
        $contractorColumns = $present('cms_contractor', $signerFields);
        $contractColumns = $present('cms_contract', $snapshotColumns);
        $state = $signerReady();
        $consistent = $consistent && $state === [$contractorColumns === 6, $contractColumns === 12, $contractColumns === 12];
        $seen['partial contractor'] = $seen['partial contractor'] || ($contractorColumns > 0 && $contractorColumns < 6);
        $seen['contractor only'] = $seen['contractor only'] || ($contractorColumns === 6 && $contractColumns === 0);
        $seen['partial snapshot'] = $seen['partial snapshot'] || ($contractColumns > 0 && $contractColumns < 12);
        if (!$partialChecked && $contractorColumns > 0 && $contractorColumns < 6) {
            // The code on that schema: the rules do not name the new fields, DaData fills nothing, the snapshot is the one of Д1.
            $partialChecked = true;
            $partial = new $contractorClass();
            $ruleAttributes = array_merge(...array_map(static fn($rule) => (array)$rule[0], $partial->rules()));
            $party = new \skeeks\yii2\dadataClient\models\PartyModel(['value' => 'ООО «Проверка»', 'unrestricted_value' => 'ООО «Проверка»',
                'data' => ['type' => 'LEGAL', 'inn' => '7700000001', 'management' => ['name' => 'Иванов Иван Иванович', 'post' => 'ГЕНЕРАЛЬНЫЙ ДИРЕКТОР']]]);
            $partial->fillSignerFromDadata($party);
            $expect(!array_intersect($signerFields, $ruleAttributes) && !$partial->getDirtyAttributes($signerFields) && $partial->getDocEmailList() === []
                && !array_key_exists('signer_name', $contractClass::contractorSnapshotValues($partial)),
                'Д2-1: на промежуточной схеме (часть колонок контрагента) правила формы новых полей не называют, DaData их не заполняет, снимок договора — прежний');
        }
    }
    $expect($consistent && !in_array(false, $seen, true) && $partialChecked,
        'Д2-1: на каждой промежуточной схеме готовность равна тому, что есть в базе: поля контрагента — с шестью колонками, снимок — только с двенадцатью ('
        .json_encode($seen).')');
    $error = $harness->run($db, $signerClass, 'safeUp');
    $expect($error === null && $signerReady() === [true, true, true], 'Д2-1: после полного up поля контрагента и снимка готовы'.($error ? ' — '.$error : ''));
    $signerSchema = $harness->snapshot($db, $signerTables);
    // A rollback with stored values is refused before the first DDL.
    $db->createCommand()->insert('cms_contractor', ['cms_site_id' => 1, 'contractor_type' => 'legal', 'name' => 'ООО «Откат»', 'inn' => '7700000002', 'is_our' => 0,
        'signer_name_genitive' => 'Иванова Ивана Ивановича'])->execute();
    $signerContractorId = (int)$db->getLastInsertID();
    $error = $harness->run($db, $signerClass, 'safeDown');
    $expect($error !== null && mb_strpos($error, 'родительном падеже') !== false && $harness->snapshot($db, $signerTables) === $signerSchema,
        'Д2-1: откат с заполненным подписантом контрагента отклонён, схема не тронута');
    $db->createCommand()->update('cms_contractor', ['signer_name_genitive' => null], ['id' => $signerContractorId])->execute();
    $snapshotId = $newContract(['contractor_doc_emails' => 'docs@example.test']);
    $error = $harness->run($db, $signerClass, 'safeDown');
    $expect($error !== null && mb_strpos($error, 'Снимок реквизитов контрагента') !== false && $harness->snapshot($db, $signerTables) === $signerSchema,
        'Д2-1: откат со снимком почт в договоре отклонён, схема не тронута');
    $db->createCommand()->update('cms_contract', ['contractor_doc_emails' => null], ['id' => $snapshotId])->execute();
    $error = $harness->run($db, $signerClass, 'safeDown');
    $expect($error === null && $signerReady() === [false, false, false], 'Д2-1: откат без данных убирает колонки'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $signerClass, 'safeUp');
    $expect($error === null && $harness->snapshot($db, $signerTables) === $signerSchema, 'Д2-1: миграция применяется снова к той же схеме'.($error ? ' — '.$error : ''));

    // ============ Д2-2: templates of contracts, their editions and the columns of the generation (m261213_120000) —
    // every interruption point, the readiness on the real schema between two statements, a rollback with data.
    $templateClass = 'm261213_120000__create_tables__cms_contract_template';
    require_once dirname(__DIR__).'/src/migrations/'.$templateClass.'.php';
    $templateTables = ['cms_contract_template', 'cms_contract_template_version', 'cms_contract_type', 'cms_contract', 'cms_contract_file'];
    $templateModel = \skeeks\cms\models\CmsContractTemplate::class;
    $templateNeeds = [
        'cms_contract_template' => ['id', 'cms_contract_type_id', 'child_kind', 'our_contractor_id', 'is_active'],
        'cms_contract_template_version' => ['id', 'cms_contract_template_id', 'number', 'storage_file_id', 'is_current', 'tags'],
        'cms_contract_type' => ['default_template_id', 'data_provider'],
        'cms_contract' => ['template_version_id', 'template_data', 'generated_at', 'generation_status', 'generation_error'],
        'cms_contract_file' => ['template_version_id'],
    ];
    // What the database really has of the step: [present, needed].
    $templateHas = static function () use ($db, $templateNeeds): array {
        $present = $needed = 0;
        foreach ($templateNeeds as $table => $columns) {
            $schema = $db->getTableSchema($table, true);
            foreach ($columns as $column) {
                $needed++;
                $present += $schema && $schema->getColumn($column) ? 1 : 0;
            }
        }

        return [$present, $needed];
    };
    $templateReady = static function () use ($db, $templateModel): bool {
        $db->getSchema()->refresh();
        $templateModel::resetReady();

        return $templateModel::ready();
    };
    $expect($templateReady() === false, 'Д2-2: до миграции шаблоны не готовы');
    $harness->check($db, $templateClass, $templateTables, $expect);
    $consistent = true;
    $seenPartial = $partialChecked = false;
    $generator = new \skeeks\cms\contract\template\ContractGenerator();
    for ($limit = 2; $limit < 120; $limit++) {
        $harness->run($db, $templateClass, 'safeDown');
        if ($harness->run($db, $templateClass, 'safeUp', $limit) === null) {
            break;
        }
        [$present, $needed] = $templateHas();
        $ready = $templateReady();
        $consistent = $consistent && $ready === ($present === $needed);
        if ($present > 0 && $present < $needed) {
            $seenPartial = true;
            if (!$partialChecked && $db->getTableSchema('cms_contract_template', true) && !$db->getTableSchema('cms_contract', true)->getColumn('generation_status')) {
                // The code on that schema: nothing of the templates is offered or asked, the rest of a contract is as before.
                $partialChecked = true;
                $partialContract = \skeeks\cms\models\CmsContract::findOne($snapshotId);
                $partialType = new \skeeks\cms\models\CmsContractType();
                $typeRules = array_merge(...array_map(static fn($rule) => (array)$rule[0], $partialType->rules()));
                $expect($partialContract !== null && $templateModel::forContract($partialContract) === [] && $templateModel::defaultFor($partialContract) === null
                    && $generator->denyReason($partialContract) === $templateModel::NOT_MIGRATED_ERROR && $generator->generatedFiles($partialContract) === []
                    && \skeeks\cms\contract\template\ContractGenerator::statusOf($partialContract) === 'none'
                    && \skeeks\cms\models\CmsContractFile::storageFileDenied(900001) === false
                    && \skeeks\cms\models\CmsContractTemplateVersion::storageListCondition('id') === '1=1'
                    && !array_intersect(['default_template_id', 'data_provider'], $typeRules),
                    'Д2-2: на промежуточной схеме (таблица шаблонов есть, колонок генерации нет) шаблоны не предлагаются, генерация отвечает «база не обновлена», '
                    .'правила хранилища и формы вида — прежние');
            }
        }
    }
    $expect($consistent && $seenPartial && $partialChecked, 'Д2-2: на каждой промежуточной схеме готовность шаблонов равна тому, что есть в базе (готово только при всех таблицах и колонках)');
    $error = $harness->run($db, $templateClass, 'safeUp');
    $expect($error === null && $templateReady() === true, 'Д2-2: после полного up шаблоны готовы'.($error ? ' — '.$error : ''));
    $templateSchema = $harness->snapshot($db, $templateTables);
    $keys = [];
    foreach ($templateSchema['foreignKeys'] as $row) {
        $parts = explode('|', $row);
        $keys[$parts[1]] = $parts[6];
    }
    // MariaDB tells RESTRICT of InnoDB as RESTRICT or as NO ACTION: both refuse the removal.
    $keeps = static fn(string $key) => in_array($keys[$key] ?? null, ['RESTRICT', 'NO ACTION'], true);
    $expect($keeps('cms_contract_template_version__file') && $keeps('cms_contract__template_version')
        && $keeps('cms_contract_file__template_version') && ($keys['cms_contract_type__default_template'] ?? null) === 'SET NULL',
        'Д2-2: файл редакции и редакция выпущенного договора не удаляются каскадом (RESTRICT), шаблон по умолчанию у вида — SET NULL');
    // A rollback with data is refused before the first DDL, whatever the data are.
    $templateRefused = static function (string $what, string $label) use ($harness, $db, $templateClass, $templateTables, $templateSchema, $expect) {
        $error = $harness->run($db, $templateClass, 'safeDown');
        $expect($error !== null && mb_strpos($error, 'Откат невозможен') !== false && mb_strpos($error, $label) !== false
            && $harness->snapshot($db, $templateTables) === $templateSchema, 'Д2-2: '.$what.' — откат отклонён, схема не тронута'.($error ? '' : ' (отказа не было)'));
    };
    $db->createCommand()->insert('cms_contract_template', ['id' => 930001, 'cms_site_id' => 1, 'cms_contract_type_id' => $typeId, 'name' => 'Проверка'])->execute();
    $templateRefused('шаблон', 'шаблоны договоров: 1');
    $db->createCommand()->insert('cms_contract_template_version', ['id' => 930001, 'cms_contract_template_id' => 930001, 'number' => 1, 'storage_file_id' => 900001])->execute();
    $templateRefused('редакция', 'редакции шаблонов: 1');
    $db->createCommand()->insert('cms_contract_file', ['cms_contract_id' => $snapshotId, 'storage_file_id' => 900002, 'role' => 'draft', 'template_version_id' => 930001])->execute();
    $templateRefused('сформированный файл', 'сформированные файлы договоров: 1');
    $db->createCommand()->delete('cms_contract_file', ['storage_file_id' => 900002])->execute();
    $db->createCommand()->delete('cms_contract_template_version')->execute();
    $db->createCommand()->delete('cms_contract_template')->execute();
    $db->createCommand()->update('cms_contract', ['template_data' => '{"values":{}}'], ['id' => $snapshotId])->execute();
    $templateRefused('значения меток в договоре', 'значения меток в договорах: 1');
    $db->createCommand()->update('cms_contract', ['template_data' => null], ['id' => $snapshotId])->execute();
    $db->createCommand()->update('cms_contract_type', ['data_provider' => 'demo'], ['id' => $typeId])->execute();
    $templateRefused('поставщик данных у вида', 'поставщик данных у видов договоров: 1');
    $db->createCommand()->update('cms_contract_type', ['data_provider' => null], ['id' => $typeId])->execute();
    $error = $harness->run($db, $templateClass, 'safeDown');
    $expect($error === null && $templateReady() === false && !$db->getTableSchema('cms_contract_template', true),
        'Д2-2: откат без данных убирает таблицы и колонки'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $templateClass, 'safeUp');
    $expect($error === null && $harness->snapshot($db, $templateTables) === $templateSchema && $templateReady() === true,
        'Д2-2: миграция применяется снова к той же схеме'.($error ? ' — '.$error : ''));

    // ============ Д2-2а: the gender of the signer (a contractor and both sides of the snapshot) and the mark of a
    // recalled sending (m261213_160000) — every interruption point, the readiness on each intermediate schema, a
    // rollback with data.
    $stepClass = 'm261213_160000__alter_tables__cms_contract_signer_gender_send_recall';
    require_once dirname(__DIR__).'/src/migrations/'.$stepClass.'.php';
    $stepTables = ['cms_contractor', 'cms_contract', 'cms_contract_send'];
    // The copy of `cms_contractor` is made LIKE the stand table, which may have the column already.
    if ($db->getTableSchema('cms_contractor', true)->getColumn('signer_gender')) {
        $db->createCommand()->dropColumn('cms_contractor', 'signer_gender')->execute();
    }
    $sendClass = \skeeks\cms\models\CmsContractSend::class;
    $stepCaches = [[new ReflectionProperty($contractorClass, '_signerGenderColumn'), null], [new ReflectionProperty($contractClass, '_snapshotSignerGender'), null],
        [new ReflectionProperty($contractClass, '_columns'), []]];
    foreach ($stepCaches as [$cache]) {
        $cache->setAccessible(true);
    }
    // [the field of a contractor, the snapshot keeps it, it is a field of the snapshot, a sending may be recalled]
    $stepReady = static function () use ($db, $stepCaches, $signerCaches, $contractorClass, $contractClass, $sendClass): array {
        $db->getSchema()->refresh();
        foreach ($signerCaches as $cache) {
            $cache->setValue(null, null);
        }
        foreach ($stepCaches as [$cache, $empty]) {
            $cache->setValue(null, $empty);
        }

        return [$contractorClass::hasSignerGenderColumn(), $contractClass::contractorSnapshotHasSignerGender(),
            in_array('signer_gender', $contractClass::contractorSnapshotFields(), true), $sendClass::hasRecallColumn()];
    };
    $stepHas = static function () use ($db): array {
        $contract = $db->getTableSchema('cms_contract', true);

        return [(int)(bool)$db->getTableSchema('cms_contractor', true)->getColumn('signer_gender'),
            (int)(bool)$contract->getColumn('our_contractor_signer_gender') + (int)(bool)$contract->getColumn('contractor_signer_gender'),
            (int)(bool)$db->getTableSchema('cms_contract_send', true)->getColumn('recalled_at')];
    };
    $expect($stepReady() === [false, false, false, false] && $signerReady() === [true, true, true],
        'Д2-2а: до миграции рода подписанта и отметки отзыва нет — поля не готовы; подписант Д2-1 при этом готов');
    $harness->check($db, $stepClass, $stepTables, $expect);
    $service = new \skeeks\cms\contract\ContractService();
    $seen = ['contractor only' => false, 'half snapshot' => false, 'no recall' => false];
    $consistent = true;
    $partialChecked = false;
    for ($limit = 2; $limit < 40; $limit++) {
        $harness->run($db, $stepClass, 'safeDown');
        if ($harness->run($db, $stepClass, 'safeUp', $limit) === null) {
            break;
        }
        [$contractorColumn, $snapshotColumns, $recallColumn] = $stepHas();
        $state = $stepReady();
        $consistent = $consistent && $state === [$contractorColumn === 1, $snapshotColumns === 2, $snapshotColumns === 2, $recallColumn === 1];
        $seen['contractor only'] = $seen['contractor only'] || ($contractorColumn === 1 && $snapshotColumns === 0);
        $seen['half snapshot'] = $seen['half snapshot'] || $snapshotColumns === 1;
        $seen['no recall'] = $seen['no recall'] || ($snapshotColumns === 2 && $recallColumn === 0);
        if (!$partialChecked && $snapshotColumns === 1) {
            // The code on that schema: the contractor has the field, the snapshot is the one of Д2-1, and a sent
            // draft is not returned to work — the sendings are read as before.
            $partialChecked = true;
            $partial = new $contractorClass(['signer_gender' => 'female']);
            $ruleAttributes = array_merge(...array_map(static fn($rule) => (array)$rule[0], $partial->rules()));
            $statusBefore = (new yii\db\Query())->select('status')->from('cms_contract')->where(['id' => $snapshotId])->scalar($db);
            $db->createCommand()->update('cms_contract', ['status' => 'draft', 'sent_at' => 1765324800], ['id' => $snapshotId])->execute();
            $partialContract = $contractClass::findOne($snapshotId);
            $expect(in_array('signer_gender', $ruleAttributes, true) && !array_key_exists('signer_gender', $contractClass::contractorSnapshotValues($partial))
                && $contractClass::contractorSnapshotSignerFields() === $signerFields && $partialContract !== null && !$service->recallsSend($partialContract)
                && $service->denyReason('reopen', $partialContract) === 'Договор уже в работе.' && !array_key_exists('recalled_at', $sendClass::actualCondition())
                && \skeeks\cms\contract\template\ContractTags::sideValues('party', $partialContract->getPartyRequisites())['party.acting'] === 'действующего',
                'Д2-2а: на промежуточной схеме (род есть у контрагента, в снимке — одна колонка из двух, отметки отзыва нет) снимок — прежний, '
                .'отправленный черновик в работу не возвращается, слово во фразе — «действующего»');
            $db->createCommand()->update('cms_contract', ['status' => $statusBefore, 'sent_at' => null], ['id' => $snapshotId])->execute();
        }
    }
    $expect($consistent && !in_array(false, $seen, true) && $partialChecked,
        'Д2-2а: на каждой промежуточной схеме готовность равна тому, что есть в базе: род в снимке — только с обеими колонками, отзыв — только со своей ('
        .json_encode($seen).')');
    $error = $harness->run($db, $stepClass, 'safeUp');
    $expect($error === null && $stepReady() === [true, true, true, true], 'Д2-2а: после полного up род подписанта и отзыв отправки готовы'.($error ? ' — '.$error : ''));
    $stepSchema = $harness->snapshot($db, $stepTables);
    $stepRefused = static function (string $what, string $label) use ($harness, $db, $stepClass, $stepTables, $stepSchema, $expect) {
        $error = $harness->run($db, $stepClass, 'safeDown');
        $expect($error !== null && mb_strpos($error, 'Откат невозможен') !== false && mb_strpos($error, $label) !== false
            && $harness->snapshot($db, $stepTables) === $stepSchema, 'Д2-2а: '.$what.' — откат отклонён, схема не тронута'.($error ? '' : ' (отказа не было)'));
    };
    $db->createCommand()->update('cms_contractor', ['signer_gender' => 'female'], ['id' => $signerContractorId])->execute();
    $stepRefused('род подписанта у контрагента', 'cms_contractor.signer_gender');
    $db->createCommand()->update('cms_contractor', ['signer_gender' => null], ['id' => $signerContractorId])->execute();
    $db->createCommand()->update('cms_contract', ['our_contractor_signer_gender' => 'male'], ['id' => $snapshotId])->execute();
    $stepRefused('род подписанта в снимке договора', 'cms_contract.our_contractor_signer_gender');
    $db->createCommand()->update('cms_contract', ['our_contractor_signer_gender' => null], ['id' => $snapshotId])->execute();
    $db->createCommand()->insert('cms_contract_send', ['cms_contract_id' => $snapshotId, 'sent_at' => 1765324800, 'method' => 'email', 'recalled_at' => 1765411200])->execute();
    $stepRefused('отозванная отправка', 'cms_contract_send.recalled_at');
    $db->createCommand()->delete('cms_contract_send', ['cms_contract_id' => $snapshotId])->execute();
    $error = $harness->run($db, $stepClass, 'safeDown');
    $expect($error === null && $stepReady() === [false, false, false, false] && $signerReady() === [true, true, true],
        'Д2-2а: откат без данных убирает колонки; подписант Д2-1 остаётся'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $stepClass, 'safeUp');
    $expect($error === null && $harness->snapshot($db, $stepTables) === $stepSchema && $stepReady() === [true, true, true, true],
        'Д2-2а: миграция применяется снова к той же схеме'.($error ? ' — '.$error : ''));

    // ============ Д2-3: the numbering — the format of a kind and the table of the counters (m261214_100000): every
    // interruption point, the readiness on each intermediate schema, a rollback with data.
    $numberClass = 'm261214_100000__create_table__cms_contract_counter';
    require_once dirname(__DIR__).'/src/migrations/'.$numberClass.'.php';
    $numberTables = ['cms_contract_type', 'cms_contract_counter'];
    $numberingClass = \skeeks\cms\contract\ContractNumbering::class;
    $numberReady = static function () use ($db, $numberingClass): bool {
        $db->getSchema()->refresh();
        $numberingClass::resetReady();

        return $numberingClass::ready();
    };
    $numberHas = static function () use ($db): array {
        $type = $db->getTableSchema('cms_contract_type', true);
        $counter = $db->getTableSchema('cms_contract_counter', true);

        return [count(array_filter(['number_format', 'number_prefix', 'number_reset'], static fn($column) => $type->getColumn($column) !== null)), $counter !== null];
    };
    $expect($numberReady() === false, 'Д2-3: до миграции нумерация не готова');
    $harness->check($db, $numberClass, $numberTables, $expect);
    $seen = ['part of the kind' => false, 'the kind without the table' => false];
    $consistent = true;
    $partialChecked = false;
    $numbering = new $numberingClass();
    for ($limit = 2; $limit < 40; $limit++) {
        $harness->run($db, $numberClass, 'safeDown');
        if ($harness->run($db, $numberClass, 'safeUp', $limit) === null) {
            break;
        }
        [$typeColumns, $hasCounter] = $numberHas();
        $ready = $numberReady();
        $consistent = $consistent && $ready === ($typeColumns === 3 && $hasCounter);
        $seen['part of the kind'] = $seen['part of the kind'] || ($typeColumns > 0 && $typeColumns < 3);
        $seen['the kind without the table'] = $seen['the kind without the table'] || ($typeColumns === 3 && !$hasCounter);
        if (!$partialChecked && $typeColumns === 3 && !$hasCounter) {
            // The code on that schema: no number is given or hinted, a kind does not name the fields of the numbering.
            $partialChecked = true;
            $partialContract = \skeeks\cms\models\CmsContract::findOne($snapshotId);
            $typeRules = array_merge(...array_map(static fn($rule) => (array)$rule[0], (new \skeeks\cms\models\CmsContractType())->rules()));
            $refused = null;
            try {
                $numbering->assign($partialContract);
            } catch (\yii\base\UserException $e) {
                $refused = $e->getMessage();
            }
            $expect($partialContract !== null && !$numbering->isAuto($partialContract) && $numbering->peek($partialContract) === null && $refused === $numberingClass::NOT_MIGRATED_ERROR
                && !array_intersect(['number_format', 'number_prefix', 'number_reset'], $typeRules) && $numbering->counterValue($partialContract) === 0,
                'Д2-3: на промежуточной схеме (колонки вида есть, таблицы счётчиков нет) номер не присваивается и не подсказывается, форма вида полей нумерации не называет');
        }
    }
    $expect($consistent && !in_array(false, $seen, true) && $partialChecked,
        'Д2-3: на каждой промежуточной схеме готовность равна тому, что есть в базе: нумерация — только со всеми колонками вида и таблицей счётчиков ('.json_encode($seen).')');
    $error = $harness->run($db, $numberClass, 'safeUp');
    $expect($error === null && $numberReady() === true, 'Д2-3: после полного up нумерация готова'.($error ? ' — '.$error : ''));
    $numberSchema = $harness->snapshot($db, $numberTables);
    $primary = $db->getTableSchema('cms_contract_counter', true)->primaryKey;
    $expect($primary === ['cms_contract_type_id', 'our_contractor_id', 'year'], 'Д2-3: ключ счётчика — вид, наши реквизиты и год: строка одна на тройку');
    $numberRefused = static function (string $what, string $label) use ($harness, $db, $numberClass, $numberTables, $numberSchema, $expect) {
        $error = $harness->run($db, $numberClass, 'safeDown');
        $expect($error !== null && mb_strpos($error, 'Откат невозможен') !== false && mb_strpos($error, $label) !== false
            && $harness->snapshot($db, $numberTables) === $numberSchema, 'Д2-3: '.$what.' — откат отклонён, схема не тронута'.($error ? '' : ' (отказа не было)'));
    };
    $db->createCommand()->update('cms_contract_type', ['number_prefix' => 'ДГ'], ['id' => $typeId])->execute();
    $numberRefused('префикс у вида', 'cms_contract_type.number_prefix');
    $db->createCommand()->update('cms_contract_type', ['number_prefix' => null, 'number_reset' => 'none'], ['id' => $typeId])->execute();
    $numberRefused('сквозная нумерация у вида', 'cms_contract_type.number_reset');
    // «year» is the default a form writes: it is not a setting to keep.
    $db->createCommand()->update('cms_contract_type', ['number_reset' => 'year'], ['id' => $typeId])->execute();
    $db->createCommand()->insert('cms_contract_counter', ['cms_contract_type_id' => $typeId, 'our_contractor_id' => 0, 'year' => 2026, 'value' => 3])->execute();
    $numberRefused('выданные номера', 'cms_contract_counter');
    $db->createCommand()->delete('cms_contract_counter')->execute();
    $error = $harness->run($db, $numberClass, 'safeDown');
    $expect($error === null && $numberReady() === false && !$db->getTableSchema('cms_contract_counter', true),
        'Д2-3: откат без данных (сброс «по году» — значение по умолчанию) убирает колонки и таблицу'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $numberClass, 'safeUp');
    $expect($error === null && $harness->snapshot($db, $numberTables) === $numberSchema && $numberReady() === true,
        'Д2-3: миграция применяется снова к той же схеме'.($error ? ' — '.$error : ''));

    // ============ Д2-3а: the additional fields of a kind — the standard related properties in two tables
    // (m261214_150000): every interruption point, the work without the tables, a rollback with data.
    $fieldClass = 'm261214_150000__create_table__cms_contract_type_property';
    require_once dirname(__DIR__).'/src/migrations/'.$fieldClass.'.php';
    $fieldTables = ['cms_contract_type_property', 'cms_contract_property'];
    $propertyClass = \skeeks\cms\models\CmsContractTypeProperty::class;
    $fieldReady = static function () use ($db, $propertyClass): bool {
        $db->getSchema()->refresh();
        $propertyClass::resetReady();

        return $propertyClass::ready();
    };
    $fieldHas = static fn(): array => [$db->getTableSchema('cms_contract_type_property', true) !== null, $db->getTableSchema('cms_contract_property', true) !== null];
    // The code without the fields: a contract has none, the marks know none, the contract takes a form and is read.
    // (A save of a contract needs the services of a whole application; with and without the fields it is saved by
    // the stand suites — contract-generation-stand.php.)
    $worksWithoutFields = static function () use ($snapshotId): bool {
        $one = \skeeks\cms\models\CmsContract::findOne($snapshotId);
        $loaded = $one->load(['CmsContract' => ['comment' => 'без полей'], 'RelatedPropertiesModel' => ['anything' => 'x']]);
        $one->setTypePropertyValues(['anything' => 'x']);

        return $loaded && !\skeeks\cms\models\CmsContract::hasTypeProperties() && $one->getBehavior(\skeeks\cms\models\behaviors\HasRelatedProperties::class) === null
            && $one->getTypePropertiesModel() === null && $one->getTypeProperties() === [] && $one->getTypePropertyTexts() === []
            && !array_filter(array_keys(\skeeks\cms\contract\template\ContractTags::values($one)), static fn($name) => strpos($name, 'field.') === 0)
            && \skeeks\cms\models\CmsContractTypeProperty::forDocument((int)$one->cms_contract_type_id) === []
            && $one->comment === 'без полей';
    };
    $expect($fieldReady() === false && $worksWithoutFields(), 'Д2-3а: до миграции полей нет — договор читается и принимает форму как прежде, меток полей нет');
    $harness->check($db, $fieldClass, $fieldTables, $expect);
    $seen = ['the fields without the values' => false];
    $consistent = true;
    $partialChecked = false;
    for ($limit = 2; $limit < 40; $limit++) {
        $harness->run($db, $fieldClass, 'safeDown');
        if ($harness->run($db, $fieldClass, 'safeUp', $limit) === null) {
            break;
        }
        [$hasFields, $hasValues] = $fieldHas();
        $ready = $fieldReady();
        $consistent = $consistent && $ready === ($hasFields && $hasValues);
        $seen['the fields without the values'] = $seen['the fields without the values'] || ($hasFields && !$hasValues);
        if (!$partialChecked && $hasFields && !$hasValues) {
            $partialChecked = true;
            $expect($worksWithoutFields(), 'Д2-3а: на промежуточной схеме (таблица полей есть, таблицы значений нет) договор работает без полей');
        }
    }
    $expect($consistent && !in_array(false, $seen, true) && $partialChecked,
        'Д2-3а: на каждой промежуточной схеме готовность равна тому, что есть в базе: поля — только с обеими таблицами ('.json_encode($seen).')');
    $error = $harness->run($db, $fieldClass, 'safeUp');
    $expect($error === null && $fieldReady() === true, 'Д2-3а: после полного up поля готовы'.($error ? ' — '.$error : ''));
    $fieldSchema = $harness->snapshot($db, $fieldTables);
    // A form element of a property names itself through the translations of the package: this bare application gets a source.
    if (!isset(Yii::$app->i18n->translations['skeeks/cms']) && !isset(Yii::$app->i18n->translations['skeeks/*'])) {
        Yii::$app->i18n->translations['skeeks/cms'] = ['class' => \yii\i18n\PhpMessageSource::class, 'basePath' => dirname(__DIR__).'/src/messages'];
    }
    $db->createCommand()->insert('cms_contract_type_property', ['cms_contract_type_id' => $typeId, 'name' => 'Условия', 'code' => 'terms',
        'component' => \skeeks\cms\relatedProperties\propertyTypes\PropertyTypeText::class])->execute();
    $fieldId = (int)$db->getLastInsertID();
    $db->createCommand()->insert('cms_contract_property', ['property_id' => $fieldId, 'element_id' => $snapshotId, 'value' => 'Значение поля'])->execute();
    $withField = \skeeks\cms\models\CmsContract::findOne($snapshotId);
    $expect(array_keys($withField->getTypeProperties()) === ['terms'] && $withField->getTypePropertyTexts() === ['terms' => 'Значение поля']
        && \skeeks\cms\contract\template\ContractTags::values($withField)['field.terms'] === 'Значение поля',
        'Д2-3а: после миграции договор читает поле своего вида и его значение, метка ${field.terms} получает значение');
    foreach (['значение поля договора' => 'cms_contract_property', 'поле вида' => 'cms_contract_type_property'] as $what => $label) {
        $error = $harness->run($db, $fieldClass, 'safeDown');
        $expect($error !== null && mb_strpos($error, 'Откат невозможен') !== false && mb_strpos($error, $label) !== false && $harness->snapshot($db, $fieldTables) === $fieldSchema,
            'Д2-3а: '.$what.' — откат отклонён, схема не тронута'.($error ? '' : ' (отказа не было)'));
        if ($label === 'cms_contract_property') {
            $db->createCommand()->delete('cms_contract_property')->execute();
        }
    }
    $db->createCommand()->delete('cms_contract_type_property', ['id' => $fieldId])->execute();
    $error = $harness->run($db, $fieldClass, 'safeDown');
    $expect($error === null && $fieldReady() === false && $fieldHas() === [false, false], 'Д2-3а: откат без данных убирает обе таблицы'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $fieldClass, 'safeUp');
    $expect($error === null && $harness->snapshot($db, $fieldTables) === $fieldSchema && $fieldReady() === true,
        'Д2-3а: миграция применяется снова к той же схеме'.($error ? ' — '.$error : ''));

    // ============ Д2-4: the PDF of a generated file — the link of a PDF to its DOCX and the reason of a refusal
    // (m261214_170000): every interruption point, the work without the columns, a rollback with data.
    $pdfClass = 'm261214_170000__alter_tables__cms_contract_pdf';
    require_once dirname(__DIR__).'/src/migrations/'.$pdfClass.'.php';
    $pdfTables = ['cms_contract', 'cms_contract_file'];
    $pdfServiceClass = \skeeks\cms\contract\template\ContractPdf::class;
    $columnsCache = new ReflectionProperty(\skeeks\cms\models\CmsContract::class, '_columns');
    $columnsCache->setAccessible(true);
    $pdfReady = static function () use ($db, $pdfServiceClass, $columnsCache): bool {
        $db->getSchema()->refresh();
        $columnsCache->setValue(null, []);
        $pdfServiceClass::resetReady();

        return $pdfServiceClass::ready();
    };
    $pdfHas = static fn(): array => [$db->getTableSchema('cms_contract_file', true)->getColumn('source_storage_file_id') !== null,
        $db->getTableSchema('cms_contract', true)->getColumn('pdf_error') !== null];
    // The code without the columns: no PDF is offered or made, the generated file is told as before.
    Yii::$app->set('skeeks', new class extends \yii\base\Component {
        public $contractPdfConverter = '/nonexistent/soffice';
        public $contractPdfTimeout = 5;
        public $contractDataProviders = [];
        public $site;
    });
    $worksWithoutPdf = static function () use ($snapshotId, $pdfServiceClass): bool {
        $one = \skeeks\cms\models\CmsContract::findOne($snapshotId);
        $pdf = new $pdfServiceClass();
        $state = $pdf->state($one);

        return !$pdf->isAvailable() && $pdf->pdfOf($one) === null && $pdf->make($one) === null && $state['pdf'] === null && $state['error'] === null && $state['available'] === false
            && $pdf->denyReason($one) === \skeeks\cms\models\CmsContractTemplate::NOT_MIGRATED_ERROR
            && !in_array('pdf_error', \skeeks\cms\models\CmsContract::generationAttributes(), true) && !(new \skeeks\cms\models\CmsContractFile())->isConvertedPdf;
    };
    $expect($pdfReady() === false && $worksWithoutPdf(), 'Д2-4: до миграции PDF нет — конвертер (даже настроенный) не используется, договор и его файлы как прежде');
    $harness->check($db, $pdfClass, $pdfTables, $expect);
    $seen = ['the link without the reason' => false];
    $consistent = true;
    $partialChecked = false;
    for ($limit = 2; $limit < 20; $limit++) {
        $harness->run($db, $pdfClass, 'safeDown');
        if ($harness->run($db, $pdfClass, 'safeUp', $limit) === null) {
            break;
        }
        [$hasLink, $hasReason] = $pdfHas();
        $ready = $pdfReady();
        $consistent = $consistent && $ready === ($hasLink && $hasReason);
        $seen['the link without the reason'] = $seen['the link without the reason'] || ($hasLink && !$hasReason);
        if (!$partialChecked && $hasLink && !$hasReason) {
            $partialChecked = true;
            $expect($worksWithoutPdf(), 'Д2-4: на промежуточной схеме (связь файла есть, колонки причины нет) PDF не делается и не предлагается');
        }
    }
    $expect($consistent && !in_array(false, $seen, true) && $partialChecked,
        'Д2-4: на каждой промежуточной схеме готовность равна тому, что есть в базе: PDF — только с обеими колонками ('.json_encode($seen).')');
    $error = $harness->run($db, $pdfClass, 'safeUp');
    $expect($error === null && $pdfReady() === true, 'Д2-4: после полного up колонки готовы'.($error ? ' — '.$error : ''));
    $pdfSchema = $harness->snapshot($db, $pdfTables);
    $db->createCommand()->insert('cms_contract_file', ['cms_contract_id' => $snapshotId, 'storage_file_id' => 900002, 'role' => 'draft', 'source_storage_file_id' => 900001])->execute();
    $error = $harness->run($db, $pdfClass, 'safeDown');
    $expect($error !== null && mb_strpos($error, 'Откат невозможен') !== false && mb_strpos($error, 'source_storage_file_id') !== false && $harness->snapshot($db, $pdfTables) === $pdfSchema,
        'Д2-4: PDF, сделанный из файла договора, — откат отклонён, схема не тронута'.($error ? '' : ' (отказа не было)'));
    $db->createCommand()->delete('cms_contract_file', ['storage_file_id' => 900002])->execute();
    $db->createCommand()->update('cms_contract', ['pdf_error' => 'конвертер PDF не запустился'], ['id' => $snapshotId])->execute();
    $error = $harness->run($db, $pdfClass, 'safeDown');
    $expect($error === null && $pdfReady() === false && $pdfHas() === [false, false], 'Д2-4: откат без PDF убирает колонки (причина отказа — не данные человека)'.($error ? ' — '.$error : ''));
    $error = $harness->run($db, $pdfClass, 'safeUp');
    $expect($error === null && $harness->snapshot($db, $pdfTables) === $pdfSchema && $pdfReady() === true, 'Д2-4: миграция применяется снова к той же схеме'.($error ? ' — '.$error : ''));
} finally {
    if (isset($db)) {
        $db->close();
    }
    $server->exec("DROP DATABASE IF EXISTS `$name`");
}
if ($fail) {
    echo "FAIL: $fail\n";
    exit(1);
}
echo "OK contract-migrations-repeat-stand\n";
