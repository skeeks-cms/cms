<?php
/**
 * Nobody gives himself roles through a form, on the stand database, rolled back: own profile, any other
 * form without the right to assign roles, an administrator without root, root, and code that sets roles itself.
 *
 * USER_OWN_ROLES_TEST=local php tests/user-own-roles-stand.php (TEST_APP_ROOT — the application root, /app by default)
 */
if (getenv('USER_OWN_ROLES_TEST') !== 'local') {
    throw new RuntimeException('Set USER_OWN_ROLES_TEST=local.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev');
define('YII_DEBUG', true);
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['request']['hostInfo'] = 'http://localhost';
$c['components']['user']['enableSession'] = false;
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();

use skeeks\cms\models\CmsUser;
use skeeks\cms\rbac\CmsManager;

$checks = 0;
$same = static function ($expected, $actual, string $message) use (&$checks) {
    $checks++;
    if ($expected !== $actual) {
        throw new RuntimeException('FAIL: '.$message.': '.json_encode($actual, JSON_UNESCAPED_UNICODE));
    }
};
$auth = Yii::$app->authManager;
$rolesOf = static function (CmsUser $user) use ($auth): array {
    $roles = array_keys($auth->getRolesByUser($user->id));
    $roles = array_values(array_diff($roles, [CmsManager::ROLE_GUEST]));
    sort($roles);
    return $roles;
};
$create = static function (string $name, array $roles): CmsUser {
    $user = new CmsUser();
    $user->first_name = $name;
    $user->setRoleNames($roles);
    if (!$user->save()) {
        throw new RuntimeException(json_encode($user->errors, JSON_UNESCAPED_UNICODE));
    }
    return CmsUser::findOne($user->id);
};
$as = static function (?CmsUser $user) { Yii::$app->user->setIdentity($user); };

$transaction = Yii::$app->db->beginTransaction();
try {
    $as(null);
    $client = $create('client', [CmsManager::ROLE_USER]);
    $admin = $create('admin', [CmsManager::ROLE_WORKER]); // plus the right to assign roles, below
    $root = $create('root', [CmsManager::ROLE_ROOT]);
    $same([CmsManager::ROLE_USER], $rolesOf($client), 'roles set by code');
    $form = $client->formName();
    $attack = ['first_name' => 'New', 'roleNames' => [CmsManager::ROLE_ROOT], 'is_worker' => 1, 'is_active' => 0, 'cms_site_id' => 999,
        'password_hash' => 'x', 'auth_key' => 'x', 'managers' => [1], 'created_at' => 1];

    // Own profile.
    $as($client);
    $before = $client->attributes;
    $same(true, $client->loadOwnProfile([$form => $attack]), 'profile is loaded');
    $same(true, $client->save(), 'profile is saved');
    $client = CmsUser::findOne($client->id);
    $same('New', $client->first_name, 'an allowed field is changed');
    $same([CmsManager::ROLE_USER], $rolesOf($client), 'no role through the profile');
    foreach (['is_worker', 'is_active', 'cms_site_id', 'password_hash', 'auth_key', 'created_at'] as $name) {
        $same((string)$before[$name], (string)$client->$name, 'profile does not change '.$name);
    }
    $same(false, $client->loadOwnProfile(['Other' => $attack]), 'foreign form');
    $closed = ['roleNames', 'is_worker', 'is_active', 'cms_site_id', 'password_hash', 'password_reset_token', 'auth_key', 'managers',
        'created_at', 'updated_at', 'created_by', 'updated_by', 'logged_at', 'last_activity_at', 'last_admin_activity_at', 'post', 'work_shedule'];
    // A new attribute of the model is put into one of the lists on purpose.
    $same([], array_values(array_diff($client->safeAttributes(), $closed, $client->ownProfileAttributes())), 'every attribute is classified');

    // Any other form: a client, a guest who registers, a worker.
    foreach ([$client, null, $create('worker', [CmsManager::ROLE_WORKER])] as $actor) {
        $as($actor);
        $target = CmsUser::findOne($client->id);
        $target->load([$form => ['roleNames' => [CmsManager::ROLE_ROOT, CmsManager::ROLE_ADMIN]]]);
        $target->save();
        $same([CmsManager::ROLE_USER], $rolesOf($target), 'no role without the right to assign');
        $new = new CmsUser();
        $new->load([$form => ['first_name' => 'x', 'roleNames' => [CmsManager::ROLE_ROOT]]]);
        $same(true, $new->save(), 'a new person is saved');
        $same(false, in_array(CmsManager::ROLE_ROOT, $rolesOf($new), true), 'a new person is not root');
    }
    // The form "new employee" sets the role itself and then loads the data.
    $new = new CmsUser();
    $new->roleNames = [CmsManager::ROLE_WORKER];
    $new->load([$form => ['first_name' => 'x', 'roleNames' => [CmsManager::ROLE_WORKER]]]);
    $new->save();
    $same([CmsManager::ROLE_WORKER], $rolesOf($new), 'a role set by the form code is kept');

    // An administrator with the right to assign roles, but not root.
    $permission = $auth->getPermission('cms/admin-user/manage-advanced');
    if (!$permission) {
        $permission = $auth->createPermission('cms/admin-user/manage-advanced');
        $auth->add($permission);
    }
    if (!$auth->checkAccess($admin->id, $permission->name)) {
        $auth->assign($permission, $admin->id);
    }
    $as($admin);
    $same(false, Yii::$app->user->can(CmsManager::PERMISSION_ROOT_ACCESS), 'the administrator of the test is not root');
    $target = CmsUser::findOne($client->id);
    $target->load([$form => ['roleNames' => [CmsManager::ROLE_USER, CmsManager::ROLE_WORKER, CmsManager::ROLE_ROOT]]]);
    $target->save();
    $expected = [CmsManager::ROLE_USER, CmsManager::ROLE_WORKER];
    sort($expected);
    $same($expected, $rolesOf($target), 'an administrator assigns roles, but not root');
    $target = CmsUser::findOne($root->id);
    $target->load([$form => ['roleNames' => [CmsManager::ROLE_USER]]]);
    $target->save();
    $same(true, in_array(CmsManager::ROLE_ROOT, $rolesOf($target), true), 'an administrator does not take root away');

    $as($root);
    $target = CmsUser::findOne($client->id);
    $target->load([$form => ['roleNames' => [CmsManager::ROLE_ROOT]]]);
    $target->save();
    $same([CmsManager::ROLE_ROOT], $rolesOf($target), 'root assigns any role');
    $target->load([$form => ['roleNames' => '']]);
    $target->save();
    $same(false, in_array(CmsManager::ROLE_ROOT, $rolesOf(CmsUser::findOne($client->id)), true), 'root takes a role away');
} finally {
    $transaction->rollBack();
    if (method_exists($auth, 'invalidateCache')) {
        $auth->invalidateCache();
    }
}
echo "Own roles through forms: OK, $checks checks\n";
