<?php
/**
 * The code of a service type (CmsDealType) on a SEPARATE MySQL database: the migration m261222_100000 resumes after
 * a run stopped at any statement, a rollback while a type has a code is refused before the first DDL; the model —
 * a type without a code, an own code, a duplicate, a bad code, findByCode() after the type was renamed, and the code
 * running before its migration (no column: no rule, no search).
 *
 * The database (TEST_DB_NAME, skeeks_deal_type_code by default) gets an empty copy of the tables from the stand database
 * (TEST_DB_SOURCE, skeeks_local) and is dropped at the end. The stand database is never changed.
 *
 * DEAL_TYPE_CODE_TEST=local php tests/deal-type-code-stand.php
 *   TEST_DB_HOST (db), TEST_DB_USER (root), TEST_DB_PASSWORD (root)
 */
use skeeks\cms\models\CmsDealType;

if (getenv('DEAL_TYPE_CODE_TEST') !== 'local') {
    throw new RuntimeException('Set DEAL_TYPE_CODE_TEST=local.');
}
$root = getenv('TEST_APP_ROOT') ?: '/app';
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
$harness = require __DIR__.'/support/migration-interrupt.php';
$host = getenv('TEST_DB_HOST') ?: 'db';
$user = getenv('TEST_DB_USER') ?: 'root';
$password = getenv('TEST_DB_PASSWORD') ?: 'root';
$name = getenv('TEST_DB_NAME') ?: 'skeeks_deal_type_code';
$source = getenv('TEST_DB_SOURCE') ?: 'skeeks_local';
if ($name === $source) {
    throw new RuntimeException('The test database must not be the stand database.');
}
$class = 'm261222_100000__alter_table__cms_deal_type_code';
$tables = ['cms_deal_type'];

$server = new PDO('mysql:host='.$host, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `$name`; CREATE DATABASE `$name` CHARACTER SET utf8mb4");
$fail = 0;
$expect = static function (bool $ok, string $what) use (&$fail) { $fail += $ok ? 0 : 1; echo ($ok ? 'ok    ' : 'FAIL  ').$what."\n"; };
try {
    foreach (['cms_user', 'cms_deal_type'] as $table) {
        $server->exec("CREATE TABLE `$name`.`$table` LIKE `$source`.`$table`");
    }
    new yii\console\Application(['id' => 'deal-type-code', 'basePath' => $root, 'components' => [
        'db' => ['class' => yii\db\Connection::class, 'dsn' => 'mysql:host='.$host.';dbname='.$name, 'username' => $user, 'password' => $password, 'charset' => 'utf8mb4'],
        'cache' => ['class' => yii\caching\ArrayCache::class],
        'i18n' => ['translations' => ['*' => ['class' => yii\i18n\PhpMessageSource::class]]],
    ]]);
    $db = Yii::$app->db;
    require_once dirname(__DIR__).'/src/migrations/'.$class.'.php';
    // The stand may already have the column: the test starts from the table without it.
    if ($db->getTableSchema('cms_deal_type', true)->getColumn('code')) {
        $db->createCommand('ALTER TABLE cms_deal_type DROP INDEX cms_deal_type__code, DROP COLUMN code')->execute();
        $db->getSchema()->refresh();
    }

    // The code runs before the migration.
    $type = new CmsDealType(['name' => 'Обычный тип', 'is_periodic' => 0]);
    $expect($type->save() && !CmsDealType::hasCodeColumn() && CmsDealType::findByCode('any') === null, 'до миграции: тип сохраняется, поиск по коду ничего не находит');
    $db->createCommand()->delete('cms_deal_type')->execute();

    $harness->check($db, $class, $tables, $expect);
    $db->getSchema()->refresh();
    $schema = $harness->snapshot($db, $tables);

    $make = static function (string $name, $code): CmsDealType {
        $type = new CmsDealType(['name' => $name, 'is_periodic' => 0]);
        $type->code = $code;
        $type->save();

        return $type;
    };
    $first = $make('Обычный тип', '');
    $second = $make('Ещё один', null);
    $expect(!$first->hasErrors() && !$second->hasErrors() && $first->code === null && $second->code === null, 'код необязателен: у нескольких типов его нет');
    $own = $make('Помощник', ' own-service ');
    $expect(!$own->hasErrors() && $own->code === 'own-service', 'код сохраняется без пробелов по краям');
    $expect($make('Другой', 'own-service')->getErrors('code') === ['Тип услуги с таким кодом уже есть.'], 'второй тип с тем же кодом не сохраняется');
    $bad = array_filter(['Код', '1abc', 'a b', 'ABC', "abc\n;"], static fn(string $code) => !$make('Плохой', $code)->hasErrors('code'));
    $expect($bad === [], 'неподходящий код отклоняется');
    $own->name = 'Переименованный помощник';
    $expect($own->save() && ($found = CmsDealType::findByCode('own-service')) && (int)$found->id === (int)$own->id && CmsDealType::findByCode('') === null
        && CmsDealType::findByCode('missing') === null, 'переименованный тип находится по коду; пустой и чужой код не находят ничего');

    $error = $harness->run($db, $class, 'safeDown');
    $expect($error !== null && strpos($error, 'коды типов услуг: 1') !== false && $harness->snapshot($db, $tables) === $schema, 'откат при заданном коде отклонён, схема не изменена');
    $db->createCommand()->update('cms_deal_type', ['code' => null])->execute();
    $error = $harness->run($db, $class, 'safeDown');
    $expect($error === null && $db->getTableSchema('cms_deal_type', true)->getColumn('code') === null, 'без кодов откат убирает столбец'.($error ? ' — '.$error : ''));
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$name`");
}
echo $fail ? "FAILED: $fail\n" : "OK\n";
exit($fail ? 1 : 0);
