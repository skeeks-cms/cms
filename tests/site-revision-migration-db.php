<?php
/**
 * m261226_100000__create_table__cms_site_revision on a SEPARATE database: a run stopped at any statement is resumed, a repeated
 * one changes nothing, a rollback with revisions is refused. The database gets empty copies of the tables of the stand and is
 * dropped at the end.
 *
 * SITE_REVISION_MIGRATION_TEST=local php tests/site-revision-migration-db.php
 *   TEST_DB_HOST (db), TEST_DB_USER (root), TEST_DB_PASSWORD (root), TEST_DB_SOURCE (skeeks_local), TEST_DB_NAME (skeeks_revision)
 */
if (getenv('SITE_REVISION_MIGRATION_TEST') !== 'local') {
    throw new RuntimeException('Set SITE_REVISION_MIGRATION_TEST=local.');
}
$root = getenv('TEST_APP_ROOT') ?: '/app';
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
$harness = require __DIR__.'/support/migration-interrupt.php';
$host = getenv('TEST_DB_HOST') ?: 'db';
$user = getenv('TEST_DB_USER') ?: 'root';
$password = getenv('TEST_DB_PASSWORD') ?: 'root';
$source = getenv('TEST_DB_SOURCE') ?: 'skeeks_local';
$name = getenv('TEST_DB_NAME') ?: 'skeeks_revision';
if ($name === $source) {
    throw new RuntimeException('The test database must not be the stand database.');
}
$class = 'm261226_100000__create_table__cms_site_revision';
$server = new PDO('mysql:host='.$host, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
// An old installation: the default character set of the database is utf8.
$server->exec("DROP DATABASE IF EXISTS `$name`; CREATE DATABASE `$name` CHARACTER SET utf8");
$fail = 0;
$expect = static function (bool $ok, string $what) use (&$fail) { $fail += $ok ? 0 : 1; echo ($ok ? 'ok    ' : 'FAIL  ').$what."\n"; };
try {
    foreach (['cms_site', 'cms_user'] as $table) {
        $server->exec("CREATE TABLE `$name`.`$table` LIKE `$source`.`$table`");
    }
    new yii\console\Application(['id' => 'revision', 'basePath' => $root, 'components' => ['db' => [
        'class' => yii\db\Connection::class, 'dsn' => 'mysql:host='.$host.';dbname='.$name, 'username' => $user, 'password' => $password, 'charset' => 'utf8mb4']]]);
    $db = Yii::$app->db;
    require_once dirname(__DIR__).'/src/migrations/'.$class.'.php';
    $harness->check($db, $class, ['cms_site_revision', 'cms_site', 'cms_user'], $expect);
    $expect($db->createCommand("SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cms_site_revision'")->queryScalar() === 'utf8mb4_unicode_ci', 'utf8mb4 whatever the database has');
    $db->createCommand()->insert('cms_site_revision', ['created_at' => 1, 'object_type' => 'cms_tree', 'object_id' => 1, 'field' => 'description_full', 'kind' => 'change', 'source' => 'site', 'hash' => 'x', 'content' => 'y'])->execute();
    $error = $harness->run($db, $class, 'safeDown');
    $expect($error !== null && strpos($error, 'редакции текстов сайта: 1') !== false && $db->getTableSchema('cms_site_revision', true) !== null, 'a rollback with revisions is refused');
    $db->createCommand()->delete('cms_site_revision')->execute();
    $expect($harness->run($db, $class, 'safeDown') === null && $db->getTableSchema('cms_site_revision', true) === null, 'without them it goes');
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$name`");
}
echo $fail ? "FAILED: $fail\n" : "OK\n";
exit($fail ? 1 : 0);
