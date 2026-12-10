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
