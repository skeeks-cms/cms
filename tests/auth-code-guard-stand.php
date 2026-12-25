<?php
/**
 * Protection of login codes (auth\AuthCodeGuard) on the stand application and database, after the migration.
 * No real SMS or letters: the provider is replaced. Own rows are removed, the counters of refusals are restored.
 *
 * Usage: AUTH_CODE_GUARD_TEST=local php tests/auth-code-guard-stand.php
 */

if (getenv('AUTH_CODE_GUARD_TEST') !== 'local') {
    throw new RuntimeException('Set AUTH_CODE_GUARD_TEST=local.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev');
define('YII_DEBUG', true);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$_SERVER['SERVER_NAME'] = 'localhost';
ob_start();
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['request']['hostInfo'] = 'http://localhost';
$c['components']['request']['enableCsrfValidation'] = false;
$c['components']['user']['enableSession'] = false;
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();

use skeeks\cms\auth\AuthCodeException;
use skeeks\cms\auth\AuthCodeGuard;
use skeeks\cms\auth\AuthCodeSettings;
use skeeks\cms\auth\AuthProof;
use skeeks\cms\controllers\AuthController;
use skeeks\cms\models\CmsSmsMessage;
use skeeks\cms\models\CmsSmsProvider;
use skeeks\cms\models\CmsUser;
use yii\db\Query;

/** The session in memory: no files and headers. */
class TestSession extends yii\web\Session
{
    public $data = [];
    public function init() {}
    public function open() {}
    public function getIsActive() { return true; }
    public function get($key, $defaultValue = null) { return $this->data[$key] ?? $defaultValue; }
    public function set($key, $value) { $this->data[$key] = $value; }
    public function remove($key) { $v = $this->data[$key] ?? null; unset($this->data[$key]); return $v; }
}

class TestSmsProvider extends CmsSmsProvider
{
    public static $sent = [];
    public static $fail = false;
    public function send($phone, $text)
    {
        self::$sent[] = [$phone, $text];
        return new CmsSmsMessage(['status' => self::$fail ? CmsSmsMessage::STATUS_ERROR : CmsSmsMessage::STATUS_NEW, 'error_message' => 'test']);
    }
}

$checks = 0;
$check = static function ($condition, string $message) use (&$checks) {
    $checks++;
    if (!$condition) {
        throw new RuntimeException('FAIL: '.$message);
    }
};
$db = Yii::$app->db;
$guard = Yii::$app->authCodeGuard;
$check($guard instanceof AuthCodeGuard && $guard->isReady(), 'the component is configured and the migration is applied');
$siteId = (int)Yii::$app->skeeks->site->id;
$settings = AuthCodeSettings::forSite($siteId);
foreach (['botCheck' => 1, 'recipientPerHour' => 3, 'recipientPerDay' => 5, 'ipPerHour' => 5, 'ipPerDay' => 15, 'sitePhonePerHour' => 0,
    'sitePhonePerDay' => 0, 'siteEmailPerHour' => 0, 'siteEmailPerDay' => 0, 'codeMinutes' => 10, 'codeAttempts' => 5] as $k => $v) {
    $settings->$k = $v;
}
$startId = (int)(new Query())->from(AuthCodeGuard::TABLE_SEND)->max('id');
$blocksBefore = (new Query())->from(AuthCodeGuard::TABLE_BLOCK)->all();
$blocked = static function (string $reason) {
    return (int)(new Query())->from(AuthCodeGuard::TABLE_BLOCK)->where(['reason' => $reason])->sum('[[count]]');
};
$reason = static function (callable $fn): ?string {
    try {
        $fn();
    } catch (AuthCodeException $e) {
        return $e->reason;
    }
    return null;
};
$solve = static function (?array $task = null) use ($guard): string {
    $task = $task ?: $guard->proof()->issue();
    for ($i = 0; $i <= $task['max']; $i++) {
        if (hash('sha256', $task['nonce'].'.'.$i) === $task['challenge']) {
            break;
        }
    }
    return json_encode(['nonce' => $task['nonce'], 'time' => $task['time'], 'challenge' => $task['challenge'], 'signature' => $task['signature'], 'number' => $i]);
};

try {
    // The browser check.
    $proof = new AuthProof('secret', 1);
    $task = $proof->issue();
    $answer = $solve($task);
    $check($proof->verify($answer) === $task['nonce'], 'a correct answer gives the one-time key');
    $check($proof->verify(null) === null && $proof->verify(['x']) === null && $proof->verify('{}') === null, 'no answer');
    $check((new AuthProof('secret', 2))->verify($answer) === null, 'an answer of another site');
    $check($proof->verify($answer, time() + 1801) === null, 'an old answer');
    $wrong = json_decode($answer, true);
    $wrong['number']++;
    $check($proof->verify(json_encode($wrong)) === null, 'a wrong number');
    $forged = json_decode($answer, true);
    $forged['challenge'] = hash('sha256', $forged['nonce'].'.1');
    $forged['number'] = 1;
    $check($proof->verify(json_encode($forged)) === null, 'a forged task');

    // Limits.
    $sms = AuthCodeGuard::CHANNEL_SMS;
    $before = $blocked(AuthCodeGuard::REASON_RECIPIENT);
    for ($i = 1; $i <= 3; $i++) {
        $check($guard->reserve($sms, '+7 900 000-00-01', null, "198.51.100.$i") > 0, "sending $i of 3 is allowed");
    }
    $check($reason(fn() => $guard->reserve($sms, '+7 900 000-00-01', null, '198.51.100.9')) === 'recipient', 'the fourth code to a phone within an hour');
    $check($reason(fn() => $guard->reserve(AuthCodeGuard::CHANNEL_CALL, '+7 900 000-00-01', null, '198.51.100.9')) === 'recipient', 'calls share the limit with SMS');
    $check($blocked(AuthCodeGuard::REASON_RECIPIENT) === $before + 2, 'refusals are counted');
    $db->createCommand()->update(AuthCodeGuard::TABLE_SEND, ['created_at' => time() - 7200], ['>', 'id', $startId])->execute();
    $check($guard->reserve($sms, '+7 900 000-00-01', null, '198.51.100.9') > 0, 'an hour later a code is allowed again');
    $check($guard->reserve($sms, '+7 900 000-00-01', null, '198.51.100.9') > 0, 'the fifth of the day');
    $check($reason(fn() => $guard->reserve($sms, '+7 900 000-00-01', null, '198.51.100.9')) === 'recipient', 'the sixth of the day');
    for ($i = 1; $i <= 5; $i++) {
        $guard->reserve($sms, "+7 900 000-01-0$i", null, '198.51.100.50');
    }
    $check($reason(fn() => $guard->reserve($sms, '+7 900 000-01-06', null, '198.51.100.50')) === 'ip', 'the sixth from one IP');
    $check(AuthCodeGuard::ipKey('2001:db8:1:2:3::5') === AuthCodeGuard::ipKey('2001:db8:1:2:9::1'), 'IPv6 is counted by /64');
    $key = bin2hex(random_bytes(16));
    $guard->reserve($sms, '+7 900 000-02-01', $key, '198.51.100.60');
    $check($reason(fn() => $guard->reserve($sms, '+7 900 000-02-02', $key, '198.51.100.61')) === 'replay', 'one answer of the browser is one code');

    $count = (int)(new Query())->from(AuthCodeGuard::TABLE_SEND)->where(['cms_site_id' => $siteId, 'channel' => ['sms', 'callcheck']])
        ->andWhere(['>', 'created_at', time() - 3600])->count();
    $settings->sitePhonePerHour = $count + 1;
    $notified = [];
    Yii::$app->set('notifications', new class($notified) extends skeeks\cms\notify\Notifications {
        public $calls = [];
        public function __construct($x) { parent::__construct(); }
        public function notify($userIds, string $kind, array $data): array { $this->calls[] = [$userIds, $kind, $data]; return []; }
    });
    $check($guard->reserve($sms, '+7 900 000-03-01', null, '198.51.100.71') > 0, 'the last code within the site limit');
    $check($reason(fn() => $guard->reserve($sms, '+7 900 000-03-02', null, '198.51.100.72')) === 'site', 'the limit of the site');
    $check($guard->reserve(AuthCodeGuard::CHANNEL_EMAIL, 'a@example.test', null, '198.51.100.73') > 0, 'email works when phones are closed');
    $calls = Yii::$app->notifications->calls;
    $check(count($calls) === 1 && $calls[0][0] && $calls[0][1] === 'auth.code_limit' && strpos($calls[0][2]['url'], 'admin-auth-protection') !== false,
        'administrators are notified with a link to the settings: '.json_encode($calls, JSON_UNESCAPED_UNICODE));
    $settings->sitePhonePerHour = 0;

    // Attempts.
    $data = ['send_id' => $guard->reserve($sms, '+7 900 000-04-01', null, '198.51.100.80')];
    for ($i = 1; $i <= 5; $i++) {
        $copy = $data; // parallel requests read the same session
        $check($guard->useAttempt($copy), "attempt $i");
    }
    $copy = $data;
    $check(!$guard->useAttempt($copy), 'the sixth attempt is refused even with an old copy of the session');

    // The controller as a browser and as a bot.
    $settings->ipPerHour = $settings->ipPerDay = 0;
    Yii::$app->cms->smsProvider = new TestSmsProvider();
    $session = new TestSession();
    Yii::$app->set('session', $session);
    $call = static function (string $action, array $post) use ($session) {
        Yii::$app->request->setBodyParams($post);
        $_POST = $post;
        $controller = new AuthController('auth', Yii::$app->getModule('cms'));
        return $controller->{'action'.$action}();
    };
    $phone = '+7 900 000-05-01';
    $param = AuthCodeGuard::PROOF_PARAM;

    $rr = $call('GeneratePhoneCode', ['phone' => $phone]);
    $check(!$rr->success && !TestSmsProvider::$sent, 'the request of the bot (repeat without a check) sends nothing');
    $rr = $call('GeneratePhoneCode', ['phone' => $phone, $param => $solve()]);
    $check(!$rr->success && !TestSmsProvider::$sent, 'a repeat without the first step sends nothing even with the check');
    $rr = $call('AuthByPhone', ['phone' => $phone]);
    $check(!$rr->success && !TestSmsProvider::$sent, 'the first step without the check sends nothing');

    TestSmsProvider::$fail = true;
    $rr = $call('AuthByPhone', ['phone' => $phone, $param => $solve()]);
    $check(!$rr->success && count(TestSmsProvider::$sent) === 1, 'an error of the provider');
    $check(!CmsUser::find()->cmsSite()->phone($phone)->exists(), 'a user is not left after an error');
    $row = (new Query())->from(AuthCodeGuard::TABLE_SEND)->orderBy(['id' => SORT_DESC])->one();
    $check($row['status'] === 'error' && $row['recipient'] === $phone, 'the place in the limits survives the rollback');
    TestSmsProvider::$fail = false;

    $user = CmsUser::find()->cmsSite()->innerJoinWith('cmsUserPhones phones')->andWhere(['phones.is_approved' => 1])->one();
    if (!$user) {
        throw new RuntimeException('The stand needs a user with an approved phone.');
    }
    $phone = $user->cmsUserPhones[0]->value;
    foreach ($user->cmsUserPhones as $p) {
        $phone = $p->is_approved ? $p->value : $phone;
    }
    TestSmsProvider::$sent = [];
    $rr = $call('AuthByPhone', ['phone' => $phone, 'auth_submit_code_always' => 1, $param => $solve()]);
    $check($rr->success && $rr->data['type'] === 'tmp-phone-code' && count(TestSmsProvider::$sent) === 1, 'an ordinary visitor gets a code: '.$rr->message);
    $rr = $call('GeneratePhoneCode', ['phone' => $rr->data['phone'], $param => $solve()]);
    $check($rr->success && count(TestSmsProvider::$sent) === 1, 'a repeat within the pause sends nothing');
    $data = $session->get(AuthController::SESSION_AUTH_SMS_DATA);
    $data['created_at'] -= 181;
    $session->set(AuthController::SESSION_AUTH_SMS_DATA, $data);
    $rr = $call('GeneratePhoneCode', ['phone' => $data['phone'], $param => $solve()]);
    $check($rr->success && count(TestSmsProvider::$sent) === 2, 'a repeat after the pause sends a new code: '.$rr->message);
    $check($session->get(AuthController::SESSION_AUTH_SMS_DATA)['phone'] === $data['phone'], 'the recipient has the same form');

    $method = new ReflectionMethod(AuthController::class, '_checkCode');
    $method->setAccessible(true);
    $enter = static function ($code) use ($method) {
        return $method->invoke(new AuthController('auth', Yii::$app->getModule('cms')), AuthController::SESSION_AUTH_SMS_DATA, $code);
    };
    $data = $session->get(AuthController::SESSION_AUTH_SMS_DATA);
    $check($enter(null) === null && $enter(['x']) === null && $enter('') === null, 'an empty code');
    $old = $data;
    $old['created_at'] -= 601;
    $session->set(AuthController::SESSION_AUTH_SMS_DATA, $old);
    $check($enter($data['phone_code']) === null, 'an expired code');
    $session->set(AuthController::SESSION_AUTH_SMS_DATA, $data);
    $check($enter('wrong') === null, 'a wrong code');
    $check($enter(' '.$data['phone_code'].' ') === $data['phone'], 'the correct code');
    $check($enter($data['phone_code']) === null, 'a code works once');
    $session->set(AuthController::SESSION_AUTH_SMS_DATA, ['send_id' => $guard->reserve($sms, '+7 900 000-06-01')] + $data);
    for ($i = 0; $i < 5; $i++) {
        $enter('0000');
    }
    $check($enter($data['phone_code']) === null, 'after five wrong attempts the correct code does not work');

    $daily = $guard->daily();
    $today = $daily[date('Y-m-d')] ?? [];
    $check($today && $today['sent'] > 0 && $today['error'] >= 1 && $today['blocked'] > 0 && !empty($today['reasons']['not_started']), 'the summary by day');
} finally {
    $db->createCommand()->delete(AuthCodeGuard::TABLE_SEND, ['>', 'id', $startId])->execute();
    $db->createCommand()->delete(AuthCodeGuard::TABLE_BLOCK)->execute();
    foreach ($blocksBefore as $row) {
        $db->createCommand()->insert(AuthCodeGuard::TABLE_BLOCK, $row)->execute();
    }
}
ob_end_clean();
echo "OK, checks: $checks\n";
