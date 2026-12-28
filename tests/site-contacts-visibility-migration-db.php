<?php
/**
 * m261228_200000__alter_tables__cms_site_contacts_visibility on a SEPARATE database with a copy of the contacts of the stand: a run stopped
 * at any statement is resumed, a repeated one changes nothing, every existing record stays shown and keeps its point, a rollback
 * with hidden records or with addresses without a point is refused. The database is dropped at the end.
 *
 * SITE_CONTACTS_MIGRATION_TEST=local php tests/site-contacts-visibility-migration-db.php
 *   TEST_DB_HOST (db), TEST_DB_USER (root), TEST_DB_PASSWORD (root), TEST_DB_SOURCE (skeeks_local), TEST_DB_NAME (skeeks_contacts)
 */
if (getenv('SITE_CONTACTS_MIGRATION_TEST') !== 'local') {
    throw new RuntimeException('Set SITE_CONTACTS_MIGRATION_TEST=local.');
}
$root = getenv('TEST_APP_ROOT') ?: '/app';
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
$harness = require __DIR__.'/support/migration-interrupt.php';
$host = getenv('TEST_DB_HOST') ?: 'db';
$user = getenv('TEST_DB_USER') ?: 'root';
$password = getenv('TEST_DB_PASSWORD') ?: 'root';
$source = getenv('TEST_DB_SOURCE') ?: 'skeeks_local';
$name = getenv('TEST_DB_NAME') ?: 'skeeks_contacts';
if ($name === $source) {
    throw new RuntimeException('The test database must not be the stand database.');
}
$class = 'm261228_200000__alter_tables__cms_site_contacts_visibility';
$tables = ['cms_site_phone', 'cms_site_email', 'cms_site_address', 'cms_site_social'];
$server = new PDO('mysql:host='.$host, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$server->exec("DROP DATABASE IF EXISTS `$name`; CREATE DATABASE `$name` CHARACTER SET utf8");
$fail = 0;
$expect = static function (bool $ok, string $what) use (&$fail) { $fail += $ok ? 0 : 1; echo ($ok ? 'ok    ' : 'FAIL  ').$what."\n"; };
try {
    foreach ($tables as $table) {
        $server->exec("CREATE TABLE `$name`.`$table` LIKE `$source`.`$table`");
        // The stand may be updated already: the copy goes back to the state before the migration.
        if ($server->query("SHOW COLUMNS FROM `$name`.`$table` LIKE 'is_active'")->fetch()) {
            $server->exec("ALTER TABLE `$name`.`$table` DROP COLUMN is_active");
        }
    }
    $server->exec("ALTER TABLE `$name`.cms_site_address MODIFY latitude double NOT NULL COMMENT 'Широта', MODIFY longitude double NOT NULL COMMENT 'Долгота'");
    for ($i = 1; $i <= 3; $i++) {
        $server->exec("INSERT INTO `$name`.cms_site_phone (cms_site_id, value) VALUES (1, '+7 900 000-00-0$i')");
        $server->exec("INSERT INTO `$name`.cms_site_email (cms_site_id, value) VALUES (1, 'a$i@example.com')");
        $server->exec("INSERT INTO `$name`.cms_site_social (cms_site_id, social_type, url) VALUES (1, 'vk', 'https://vk.com/a$i')");
        $server->exec("INSERT INTO `$name`.cms_site_address (cms_site_id, value, latitude, longitude) VALUES (1, 'Москва, $i', 55.75$i, 37.61$i)");
    }
    new yii\console\Application(['id' => 'contacts', 'basePath' => $root, 'components' => ['db' => [
        'class' => yii\db\Connection::class, 'dsn' => 'mysql:host='.$host.';dbname='.$name, 'username' => $user, 'password' => $password, 'charset' => 'utf8mb4']]]);
    $db = Yii::$app->db;
    require_once dirname(__DIR__).'/src/migrations/'.$class.'.php';
    $rows = static function () use ($db, $tables) {
        $result = [];
        foreach ($tables as $table) {
            $result[$table] = array_map(static function (array $row) { unset($row['is_active']); return $row; }, $db->createCommand("SELECT * FROM $table ORDER BY id")->queryAll());
        }
        return $result;
    };
    $before = $rows();
    $harness->check($db, $class, $tables, $expect);
    $expect($rows() == $before, 'the records and their points are the same after every run, stop and rollback');
    foreach ($tables as $table) {
        $expect((int) $db->createCommand("SELECT COUNT(*) FROM $table WHERE is_active = 1")->queryScalar() === 3, "$table: every record is shown");
    }
    $db->createCommand()->update('cms_site_phone', ['is_active' => 0], ['id' => $before['cms_site_phone'][0]['id']])->execute();
    $db->createCommand()->insert('cms_site_address', ['cms_site_id' => 1, 'value' => 'Без точки'])->execute();
    $error = $harness->run($db, $class, 'safeDown');
    $expect($error !== null && strpos($error, 'cms_site_phone: 1') !== false && strpos($error, 'адреса без координат: 1') !== false, 'a rollback with hidden records and addresses without a point is refused: '.$error);
    $expect($harness->run($db, $class, 'safeUp') === null && (int) $db->createCommand('SELECT COUNT(*) FROM cms_site_phone WHERE is_active = 0')->queryScalar() === 1, 'up again shows nothing hidden');
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$name`");
}
echo $fail ? "FAILED: $fail\n" : "OK\n";
exit($fail ? 1 : 0);
