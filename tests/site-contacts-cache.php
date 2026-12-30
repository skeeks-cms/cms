<?php
// php tests/site-contacts-cache.php <vendor/autoload.php>: the contacts of a site in one read, the same models as without the cache.
defined('YII_ENABLE_ERROR_HANDLER') or define('YII_ENABLE_ERROR_HANDLER', false);
require $argv[1];
require dirname($argv[1]).'/yiisoft/yii2/Yii.php';
Yii::$classMap['skeeks\cms\caching\FixedTagDependency'] = dirname(__DIR__).'/src/caching/FixedTagDependency.php';
require dirname(__DIR__).'/src/models/CmsSite.php';
use skeeks\cms\models\{CmsSite, CmsSiteAddress, CmsSiteEmail, CmsSitePhone, CmsSiteSocial};
use yii\caching\TagDependency;

$app = new yii\console\Application(['id' => 'site-contacts-test', 'basePath' => __DIR__, 'components' => ['cache' => ['class' => yii\caching\ArrayCache::class], 'db' => ['class' => yii\db\Connection::class, 'dsn' => 'sqlite::memory:']]]);
$db = $app->db;
$db->createCommand('CREATE TABLE cms_site (id INTEGER PRIMARY KEY, name TEXT)')->execute();
foreach (['cms_site_phone', 'cms_site_email', 'cms_site_social', 'cms_site_address'] as $table) {
    $db->createCommand("CREATE TABLE $table (id INTEGER PRIMARY KEY, cms_site_id INTEGER, priority INTEGER, value TEXT, name TEXT, is_active INTEGER DEFAULT 1)")->execute();
    $db->createCommand()->batchInsert($table, ['cms_site_id', 'priority', 'value', 'is_active'], [[1, 20, "second $table", 1], [1, 10, "first $table", 1], [1, 5, 'hidden', 0], [2, 1, 'foreign', 1]])->execute();
}
$check = function ($ok, string $what) { if (!$ok) { throw new RuntimeException($what); } };
$site = function (string $class = CmsSite::class) { $model = new $class(); $class::populateRecord($model, ['id' => 1, 'name' => 'one']); return $model; };
$count = function (callable $read): int { Yii::getLogger()->messages = []; $read(); return count(array_filter(Yii::getLogger()->messages, fn ($m) => $m[1] === yii\log\Logger::LEVEL_PROFILE_BEGIN && $m[2] === 'yii\db\Command::query' && !preg_match('~PRAGMA|sqlite_master~', $m[0]))); };
$flat = fn ($value) => json_encode(array_map(fn ($m) => [get_class($m), $m->attributes, $m->isNewRecord], is_array($value) ? $value : array_filter([$value])));
$same = function (string $what) use ($site, $check, $flat) {
    foreach ([CmsSite::CONTACT_RELATIONS, array_reverse(CmsSite::CONTACT_RELATIONS)] as $names) {
        $a = $site();
        foreach ($names as $name) { $query = $site()->{'get'.ucfirst($name)}(); $check($flat($a->$name) === $flat($query->multiple ? $query->all() : $query->one()), "$what: $name"); }
    }
};
foreach ([CmsSitePhone::class, CmsSiteEmail::class, CmsSiteSocial::class, CmsSiteAddress::class] as $class) { $class::getTableSchema(); }
$all = function () use ($site) { $model = $site(); foreach (CmsSite::CONTACT_RELATIONS as $name) { $model->$name; } };
$same('the first read');
$check($count($all) === 0, 'the second read asks nothing');
$check(count($site()->cmsSitePhones) === 2 && $site()->cmsSitePhone->value === 'first cms_site_phone', 'own and shown ones only');
foreach ([CmsSitePhone::class, CmsSiteEmail::class, CmsSiteSocial::class, CmsSiteAddress::class] as $class) {
    $db->createCommand()->update($class::tableName(), ['value' => 'changed'], ['priority' => 10])->execute();
    TagDependency::invalidate($app->cache, (new $class())->getTableCacheTag());
    $same("$class is saved");
}
// Changed while the cache is being filled: the tags are older than the change, so the next read is fresh.
$app->cache->flush();
class LateCommand extends yii\db\Command { public static $hook; protected function queryInternal($method, $mode = null) { $result = parent::queryInternal($method, $mode); if ($hook = self::$hook) { self::$hook = null; $hook(); } return $result; } }
$db->commandMap['sqlite'] = LateCommand::class;
LateCommand::$hook = function () use ($db, $app) { $db->createCommand()->update('cms_site_phone', ['value' => 'late'], ['priority' => 10])->execute(); TagDependency::invalidate($app->cache, (new CmsSitePhone())->getTableCacheTag()); };
$all();
$check($site()->cmsSitePhone->value === 'late', 'a change in the middle does not stay');
// A project may give its own contacts, by the city of the visitor for example: they are never shared.
class OwnContactsSite extends CmsSite { public static $city = 'a'; public function getCmsSitePhones() { return parent::getCmsSitePhones()->andWhere(self::$city === 'a' ? '1=1' : '1=0'); } }
$check(count($site(OwnContactsSite::class)->cmsSitePhones) === 2, 'own relation');
OwnContactsSite::$city = 'b';
$check($site(OwnContactsSite::class)->cmsSitePhones === [], 'own relation is read each time');
$db->enableQueryCache = false;
$check($count($all) === 6, 'the query cache is off');
echo "site-contacts-cache: OK\n";
