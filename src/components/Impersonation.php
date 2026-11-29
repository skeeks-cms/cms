<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\components;

use skeeks\cms\models\CmsLog;
use skeeks\cms\models\CmsUser;
use skeeks\cms\models\CmsUserEmail;
use skeeks\cms\models\CmsUserImpersonation;
use skeeks\cms\models\CmsUserPhone;
use skeeks\cms\models\CmsUserSession;
use skeeks\cms\models\User;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\web\SessionUser;
use Yii;
use yii\base\BootstrapInterface;
use yii\base\Component;
use yii\base\Event;
use yii\base\ModelEvent;
use yii\db\BaseActiveRecord;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\ForbiddenHttpException;

/**
 * «Войти как пользователь»: an administrator with the permission
 * `cms/impersonate` issues a one-time link (5 minutes, one use, only the
 * sha256 of the token in the database), opens it in a private window and
 * works as the user in a short session (1 hour, no remember-me) of the
 * session registry marked with `impersonator_id`.
 *
 * Everything is decided by that server-side record of the current login:
 * the bar «Вы вошли как …» on every page, denied routes and protected user
 * data, the mark «администратор X от имени Y» of cms_log entries. The journal
 * (log type `impersonation`) keeps issue, login, logout and refusals.
 *
 * Requires the session registry (SessionUser::$trackSessions) and the
 * migration m261129_100000; without them the feature is unavailable.
 */
class Impersonation extends Component implements BootstrapInterface
{
    const PERMISSION = 'cms/impersonate';
    const LOG_TYPE = 'impersonation';

    const EVENT_ISSUE = 'issue';
    const EVENT_LOGIN = 'login';
    const EVENT_LOGOUT = 'logout';
    const EVENT_DENY = 'deny';

    /** @var int seconds a link lives */
    public $linkLifetime = 300;

    /** @var int seconds an impersonated login lives (absolute, not extended by activity) */
    public $sessionLifetime = 3600;

    /** @var int seconds between rechecks of the administrator during an impersonated login */
    public $recheckInterval = 60;

    /**
     * @var string[] routes (fnmatch patterns over Action::$uniqueId) denied in
     * an impersonated login: passwords, OAuth and API tokens, deleting users,
     * a second factor when a site has one. Packages and sites add their own.
     */
    public $deniedRoutes = [
        'cms/admin-profile/password',
        'cms/upa-personal/password',
        'cms/admin-user/change-password',
        'cms/admin-worker/change-password',
        'cms/admin-user/delete',
        'cms/admin-user/delete-multi',
        'cms/admin-worker/delete',
        'cms/admin-user/impersonate',
        'cms/admin-worker/impersonate',
        'cms/admin-profile/revoke-*',
        'cms/oauth/authorize',
        'cms/oauth/register',
        'authclient/*',
        '*/two-factor*',
        '*/2fa*',
    ];

    /** @var string[] models of linked external accounts (social profiles): no new link, change or removal */
    public $authClientClasses = [
        'skeeks\cms\authclient\models\UserAuthClient',
        'skeeks\cms\models\UserAuthClient',
    ];

    /** @var string[] attributes of the impersonated user that may not be changed */
    public $protectedUserAttributes = ['password_hash', 'auth_key', 'password_reset_token', 'email', 'phone'];

    /** @var string[] activity attributes not touched by an impersonated login («в сети», last login) */
    public $activityUserAttributes = ['logged_at', 'last_activity_at', 'last_admin_activity_at'];

    private const SESSION_CHECKED = '__skeeks_impersonation_checked';

    /** @var bool|null */
    private static $_ready;

    /**
     * Whether new links can be issued and used on this site: the session registry,
     * the link table and the journal column. An existing login is recognised without it.
     */
    public function isReady(): bool
    {
        if (self::$_ready !== null) {
            return self::$_ready;
        }
        $user = Yii::$app->has('user') ? Yii::$app->user : null;
        if (!$user instanceof SessionUser || !$user->trackSessions || !$user->enableSession) {
            return self::$_ready = false;
        }
        $db = Yii::$app->db;
        $cache = Yii::$app->has('cache') ? Yii::$app->getCache() : null;
        $key = [__METHOD__, $db->dsn, $db->tablePrefix];
        // A positive answer is cached for a day (as SessionUser does): no schema reads on every page.
        if ($cache && $cache->get($key)) {
            return self::$_ready = true;
        }
        try {
            $sessions = $db->getTableSchema(CmsUserSession::tableName(), true);
            $logs = $db->getTableSchema(CmsLog::tableName(), true);
            self::$_ready = $sessions !== null && isset($sessions->columns['impersonator_id'])
                && $logs !== null && isset($logs->columns['impersonated_by'])
                && $db->getTableSchema(CmsUserImpersonation::tableName(), true) !== null;
        } catch (\Throwable $e) {
            self::$_ready = false;
        }
        if (self::$_ready && $cache) {
            $cache->set($key, true, 86400);
        }

        return self::$_ready;
    }

    /**
     * The registry record of the current login when it is an impersonated one.
     */
    public function currentSession(): ?CmsUserSession
    {
        // Recognising a login on behalf depends only on its registry record, never on isReady():
        // a login that exists keeps its bar, limits and rechecks whatever else the site lacks
        // (code updated before a later migration, a table missing for new links).
        $user = Yii::$app->has('user') ? Yii::$app->user : null;
        if (!$user instanceof SessionUser || $user->isGuest) {
            return null;
        }
        $row = $user->getCurrentSession();

        return $row && $row->hasAttribute('impersonator_id') && $row->getAttribute('impersonator_id') ? $row : null;
    }

    public function isActive(): bool
    {
        return $this->currentSession() !== null;
    }

    /** The administrator behind the current login, null for an ordinary login. */
    public function impersonator(): ?CmsUser
    {
        $row = $this->currentSession();

        return $row ? CmsUser::findOne((int)$row->impersonator_id) : null;
    }

    /**
     * Whether $admin may log in as $target; $reason gets the refusal for people.
     */
    public function canImpersonate($admin, $target, &$reason = null): bool
    {
        $reason = null;
        if (!$this->isReady()) {
            $reason = 'Вход под пользователем недоступен на этом сайте.';
            return false;
        }
        if (!$admin || !$target || !$admin->is_active) {
            $reason = 'Пользователь не найден.';
            return false;
        }
        if ((int)$admin->id === (int)$target->id) {
            $reason = 'Нельзя войти под самим собой.';
            return false;
        }
        if (!$target->is_active) {
            $reason = 'Пользователь отключён.';
            return false;
        }
        $am = Yii::$app->authManager;
        if (!$am->checkAccess($admin->id, self::PERMISSION)) {
            $reason = 'Нет права входить под другими пользователями.';
            return false;
        }
        if (isset($target->cms_site_id, Yii::$app->skeeks->site) && $target->cms_site_id && (int)$target->cms_site_id !== (int)Yii::$app->skeeks->site->id) {
            $reason = 'Пользователь другого сайта.';
            return false;
        }
        $targetRoles = array_keys($am->getRolesByUser($target->id));
        if (array_intersect($targetRoles, [CmsManager::ROLE_ROOT, CmsManager::ROLE_ADMIN])
            || $am->checkAccess($target->id, self::PERMISSION)
            || $am->checkAccess($target->id, CmsManager::PERMISSION_ROLE_ADMIN_ACCESS)
            || $am->checkAccess($target->id, CmsManager::PERMISSION_ROOT_ACCESS)
        ) {
            $reason = 'Нельзя войти под администратором.';
            return false;
        }
        // Not above own rights: every role and permission the user holds — assigned directly or
        // through roles — must be in the administrator's own set too.
        $extra = array_diff($this->itemsOf((int)$target->id), $this->itemsOf((int)$admin->id));
        if ($extra) {
            $reason = 'У пользователя есть права, которых нет у вас.';
            return false;
        }

        return true;
    }

    /**
     * All RBAC items (roles and permissions) of a user: the assignments, the
     * default roles and every descendant. getPermissionsByUser() is not enough:
     * it leaves out a directly assigned permission and every role.
     *
     * Items with a rule are compared by name: a rule (an author or an «own»
     * rule, the client's deal areas) narrows the item to the user's own
     * records, and seeing exactly those is what the login on behalf is for.
     *
     * @return string[]
     */
    protected function itemsOf(int $userId): array
    {
        $am = Yii::$app->authManager;
        $queue = (array)$am->defaultRoles;
        foreach ($am->getAssignments($userId) as $key => $assignment) {
            $queue[] = is_object($assignment) ? (string)$assignment->roleName : (is_string($assignment) ? $assignment : (string)$key);
        }
        $items = [];
        while ($queue) {
            $name = (string)array_pop($queue);
            if ($name === '' || isset($items[$name])) {
                continue;
            }
            $items[$name] = true;
            foreach (array_keys($am->getChildren($name)) as $child) {
                $queue[] = $child;
            }
        }

        return array_keys($items);
    }

    /**
     * Whether the current user sees «Войти как…» for $target.
     */
    public function canIssueFor($target): bool
    {
        if (!$this->isReady() || Yii::$app->user->isGuest || $this->isActive()) {
            return false;
        }
        if (!Yii::$app->user->can(self::PERMISSION)) {
            return false;
        }

        return $this->canImpersonate(Yii::$app->user->identity, $target);
    }

    /**
     * Issues a one-time link for the current administrator.
     *
     * @return array [CmsUserImpersonation $record, string $url] — the url is shown once
     * @throws ForbiddenHttpException
     */
    public function issue(CmsUser $target): array
    {
        $admin = Yii::$app->user->identity;
        if ($this->isActive() || !$this->canImpersonate($admin, $target, $reason)) {
            $reason = $reason ?: 'Выпуск ссылки недоступен при входе от имени пользователя.';
            $this->logRefusal($admin, $target, 'Отказ в выпуске ссылки: '.$reason, ['reason' => $reason]);
            throw new ForbiddenHttpException($reason);
        }

        $token = Yii::$app->security->generateRandomString(48);
        // The link exists only together with its journal entry.
        $transaction = CmsUserImpersonation::getDb()->beginTransaction();
        try {
            $row = new CmsUserImpersonation();
            $row->setAttributes([
                'token_hash'     => hash('sha256', $token),
                'admin_user_id'  => (int)$admin->id,
                'target_user_id' => (int)$target->id,
                'created_at'     => time(),
                'expires_at'     => time() + (int)$this->linkLifetime,
                'created_ip'     => $this->ip(),
            ], false);
            if (!$row->save(false) || !$this->log(self::EVENT_ISSUE, $admin, $target,
                    'Выпущена ссылка входа под пользователем (действует '.round($this->linkLifetime / 60).' мин., один раз)',
                    ['impersonation_id' => (int)$row->id])) {
                throw new \RuntimeException('The impersonation link or its journal entry was not saved.');
            }
            $transaction->commit();
        } catch (\Throwable $e) {
            $transaction->rollBack();
            Yii::error('Impersonation issue: '.$e->getMessage(), __METHOD__);
            throw new ForbiddenHttpException('Не удалось выпустить ссылку: запись в журнал не сохранилась.');
        }

        // The token travels in the fragment: never in server logs, referrers or link previews.
        return [$row, Url::to(['/cms/impersonate/index'], true).'#'.$token];
    }

    /**
     * Uses a link: checks it, marks it used atomically and logs in as its user.
     *
     * @throws ForbiddenHttpException with a refusal for people
     */
    public function consume(string $token): CmsUser
    {
        if (!$this->isReady()) {
            throw new ForbiddenHttpException('Вход под пользователем недоступен на этом сайте.');
        }
        $token = trim($token);
        $row = $token !== '' && strlen($token) <= 128 ? CmsUserImpersonation::findOne(['token_hash' => hash('sha256', $token)]) : null;
        if (!$row) {
            Yii::warning('Unknown impersonation link from '.$this->ip(), __METHOD__);
            throw new ForbiddenHttpException('Ссылка недействительна.');
        }
        $admin = $row->adminUser;
        $target = $row->targetUser;
        $deny = function (string $reason) use ($admin, $target, $row) {
            $this->logRefusal($admin, $target, 'Отказ во входе: '.$reason, ['reason' => $reason, 'impersonation_id' => (int)$row->id], (int)$row->admin_user_id);
            throw new ForbiddenHttpException('Вход не выполнен: '.$reason);
        };

        if ($row->used_at) {
            $deny('ссылка уже использована.');
        }
        if ((int)$row->expires_at <= time()) {
            $deny('срок ссылки истёк.');
        }
        if (!$this->canImpersonate($admin, $target, $reason)) {
            $deny(mb_strtolower(mb_substr($reason, 0, 1)).mb_substr($reason, 1));
        }
        // One use and the time limit in the same write: only the request that marks a live link wins.
        $now = time();
        if (CmsUserImpersonation::updateAll(['used_at' => $now, 'used_ip' => $this->ip()],
                ['and', ['id' => $row->id, 'used_at' => null], ['>', 'expires_at', $now]]) !== 1) {
            $row->refresh();
            $deny($row->used_at ? 'ссылка уже использована.' : 'срок ссылки истёк.');
        }

        $session = Yii::$app->user->loginImpersonated($target, (int)$admin->id, (int)$this->sessionLifetime);
        if (!$session) {
            $deny('не удалось начать сеанс.');
        }
        CmsUserImpersonation::updateAll(['cms_user_session_id' => (int)$session->id], ['id' => $row->id]);

        // No journal entry — no login.
        if (!$this->log(self::EVENT_LOGIN, $admin, $target, 'Вход под пользователем по ссылке администратора',
            ['impersonation_id' => (int)$row->id, 'session_id' => (int)$session->id], (int)$admin->id)) {
            $this->endLogin();
            throw new ForbiddenHttpException('Вход не выполнен: запись в журнал не сохранилась.');
        }

        return $target;
    }

    /**
     * Where an impersonated login starts: the administration for an employee,
     * the client cabinet for a client, otherwise the site.
     */
    public function homeUrl(CmsUser $target): string
    {
        $am = Yii::$app->authManager;
        // The administration cabinet of skeeks/cms-backend-admin (its url prefix is set by the site: ~sx, ~sxx).
        if ($am->checkAccess($target->id, CmsManager::PERMISSION_ADMIN_ACCESS) && Yii::$app->has('backendAdmin')) {
            $prefix = Yii::$app->backendAdmin->urlRule['urlPrefix'] ?? null;
            if ($prefix) {
                return '/'.trim($prefix, '/').'/';
            }
        }
        if ($am->checkAccess($target->id, Cms::UPA_PERMISSION) && Yii::$app->has('upaBackend')) {
            $prefix = Yii::$app->upaBackend->urlRule['urlPrefix'] ?? null;
            if ($prefix) {
                // The cabinet has no index route of its own: its home page when the site has one
                // (the UPA theme links its logo to /upa-home), otherwise the personal data.
                $home = Yii::$app->createController('upa-home') ? 'upa-home' : 'cms/upa-personal/view';
                return '/'.trim($prefix, '/').'/'.$home;
            }
        }

        return Yii::$app->homeUrl;
    }

    /**
     * Writes an event to the CMS journal: who, as whom, when, IP.
     */
    public function log(string $event, $admin, $target, string $comment, array $data = [], ?int $authorId = null): bool
    {
        try {
            $log = new CmsLog();
            $log->log_type = self::LOG_TYPE;
            $log->comment = $comment;
            if ($target) {
                $log->model_code = $target->skeeksModelCode ?? CmsUser::class;
                $log->model_id = (int)$target->id;
                $log->model_as_text = (string)$target->shortDisplayName;
                $log->cms_user_id = (int)$target->id;
            }
            $log->data = array_merge([
                'event'       => $event,
                'admin_id'    => $admin ? (int)$admin->id : null,
                'admin_name'  => $admin ? (string)$admin->shortDisplayName : null,
                'target_id'   => $target ? (int)$target->id : null,
                'target_name' => $target ? (string)$target->shortDisplayName : null,
                'ip'          => $this->ip(),
            ], $data);
            if (!$log->save(false)) {
                return false;
            }
            // The journal names the administrator as the author, not the user of the login.
            $authorId = $authorId ?? ($admin ? (int)$admin->id : null);
            if ($authorId) {
                CmsLog::updateAll(['created_by' => $authorId, 'updated_by' => $authorId], ['id' => $log->id]);
            }

            return true;
        } catch (\Throwable $e) {
            Yii::error('Impersonation journal: '.$e->getMessage(), __METHOD__);
            return false;
        }
    }

    /**
     * A refusal: written once a minute per the same text, so a page that keeps
     * redirecting to a denied one, or a repeated click, cannot flood the journal.
     */
    public function logRefusal($admin, $target, string $comment, array $data = [], ?int $authorId = null): void
    {
        $session = Yii::$app->has('session') ? Yii::$app->session : null;
        if ($session) {
            $key = '__skeeks_impersonation_deny';
            $hash = md5(($target ? $target->id : '').$comment.json_encode($data));
            $last = (array)$session->get($key, []);
            if (($last[$hash] ?? 0) > time() - 60) {
                return;
            }
            $last = array_filter($last, static fn($at) => $at > time() - 60);
            $last[$hash] = time();
            $session->set($key, $last);
        }
        $this->log(self::EVENT_DENY, $admin, $target, $comment, $data, $authorId);
    }

    /**
     * Ends the current login even when a beforeLogout handler vetoes it.
     */
    public function endLogin(): void
    {
        $user = Yii::$app->user;
        if (!$user->logout() && !$user->isGuest) {
            $user->switchIdentity(null);
        }
    }

    public function bootstrap($app)
    {
        $skeeks = $app->has('skeeks') ? $app->skeeks : null;
        if ($skeeks) {
            $skeeks->setLogTypes([self::LOG_TYPE => 'Вход под пользователем']);
            if (!isset($skeeks->logRenderers[self::LOG_TYPE])) {
                $skeeks->logRenderers[self::LOG_TYPE] = \skeeks\cms\log\ImpersonationLogRenderer::class;
            }
            // The client card feed shows who logged in as the client (IP only to who has the permission).
            $skeeks->setActivityLogTypes([self::LOG_TYPE]);
        }
        if (!$app instanceof \yii\web\Application) {
            return;
        }

        // A user without a password is sent by the admin and client cabinets to «Сменить пароль»,
        // which is denied here: an impersonated login is never asked to set one.
        $app->on(\yii\base\Application::EVENT_BEFORE_REQUEST, function () use ($app) {
            if ($app->has('cms') && $this->isActive()) {
                $app->cms->pass_is_need_change = 0;
            }
        });
        Event::on(\yii\base\Controller::class, \yii\base\Controller::EVENT_BEFORE_ACTION, function ($event) {
            $this->beforeAction($event);
        });
        Event::on(\yii\web\View::class, \yii\web\View::EVENT_BEGIN_BODY, function ($event) {
            echo $this->renderBar($event->sender);
        });
        $app->user->on(\yii\web\User::EVENT_BEFORE_LOGOUT, function (\yii\web\UserEvent $event) {
            $row = $this->currentSession();
            if ($row) {
                $this->log(self::EVENT_LOGOUT, CmsUser::findOne((int)$row->impersonator_id), $event->identity,
                    'Выход из входа под пользователем', ['session_id' => (int)$row->id], (int)$row->impersonator_id);
            }
        });

        // Protected data of the impersonated user, whatever page or service writes it.
        Event::on(User::class, BaseActiveRecord::EVENT_BEFORE_UPDATE, function (ModelEvent $event) {
            $this->guardUser($event);
        });
        Event::on(User::class, BaseActiveRecord::EVENT_BEFORE_DELETE, function (ModelEvent $event) {
            $this->denyWrite($event, 'удаление пользователя');
        });
        foreach ([CmsUserEmail::class => 'изменение почты пользователя', CmsUserPhone::class => 'изменение телефона пользователя'] as $class => $what) {
            foreach ([BaseActiveRecord::EVENT_BEFORE_INSERT, BaseActiveRecord::EVENT_BEFORE_UPDATE, BaseActiveRecord::EVENT_BEFORE_DELETE] as $name) {
                Event::on($class, $name, function (ModelEvent $event) use ($what) {
                    $row = $this->currentSession();
                    if ($row && (int)$event->sender->cms_user_id === (int)$row->cms_user_id) {
                        $this->denyWrite($event, $what);
                    }
                });
            }
        }
        // A linked social profile (skeeks/cms-authclient, user_id) is a way to sign in that would outlive the login.
        foreach ($this->authClientClasses as $class) {
            if (!class_exists($class)) {
                continue;
            }
            foreach ([BaseActiveRecord::EVENT_BEFORE_INSERT, BaseActiveRecord::EVENT_BEFORE_UPDATE, BaseActiveRecord::EVENT_BEFORE_DELETE] as $name) {
                Event::on($class, $name, function (ModelEvent $event) {
                    if ($this->currentSession()) {
                        $this->denyWrite($event, 'привязка внешней учётной записи');
                    }
                });
            }
        }
    }

    protected function beforeAction($event): void
    {
        $row = $this->currentSession();
        if (!$row) {
            return;
        }
        $this->recheck($row);
        if (Yii::$app->user->isGuest) {
            return;
        }
        $route = $event->action->uniqueId;
        foreach ($this->deniedRoutes as $pattern) {
            if (fnmatch($pattern, $route)) {
                $this->logRefusal(CmsUser::findOne((int)$row->impersonator_id), Yii::$app->user->identity,
                    'Отказ: действие недоступно при входе от имени пользователя', ['route' => $route], (int)$row->impersonator_id);
                throw new ForbiddenHttpException('Это действие недоступно при входе от имени пользователя.');
            }
        }
    }

    /**
     * Ends the login when its administrator lost the right, was disabled or
     * the user became an administrator. Checked at most once a minute.
     */
    protected function recheck(CmsUserSession $row): void
    {
        $session = Yii::$app->session;
        $checked = (int)$session->get(self::SESSION_CHECKED);
        if ($checked > time() - (int)$this->recheckInterval) {
            return;
        }
        $admin = CmsUser::findOne((int)$row->impersonator_id);
        $target = Yii::$app->user->identity;
        if ($this->canImpersonate($admin, $target, $reason)) {
            $session->set(self::SESSION_CHECKED, time());
            return;
        }
        $this->log(self::EVENT_DENY, $admin, $target, 'Вход под пользователем завершён: '.$reason, ['reason' => $reason], (int)$row->impersonator_id);
        $this->endLogin();
    }

    protected function guardUser(ModelEvent $event): void
    {
        $row = $this->currentSession();
        /** @var User $user */
        $user = $event->sender;
        if (!$row || (int)$user->id !== (int)$row->cms_user_id) {
            return;
        }
        // The visit of an administrator is not the user's own activity.
        foreach ($this->activityUserAttributes as $attribute) {
            if ($user->hasAttribute($attribute) && $user->isAttributeChanged($attribute)) {
                $user->setAttribute($attribute, $user->getOldAttribute($attribute));
            }
        }
        foreach ($this->protectedUserAttributes as $attribute) {
            if ($user->hasAttribute($attribute) && $user->isAttributeChanged($attribute, false)
                && (string)$user->getAttribute($attribute) !== (string)$user->getOldAttribute($attribute)) {
                $this->denyWrite($event, 'изменение данных входа пользователя');
            }
        }
    }

    protected function denyWrite(ModelEvent $event, string $what): void
    {
        $row = $this->currentSession();
        if (!$row) {
            return;
        }
        $event->isValid = false;
        $this->logRefusal(CmsUser::findOne((int)$row->impersonator_id), Yii::$app->user->identity,
            'Отказ: '.$what.' — недоступно при входе от имени пользователя', ['what' => $what], (int)$row->impersonator_id);
        throw new ForbiddenHttpException('Это действие недоступно при входе от имени пользователя.');
    }

    /**
     * The bar «Вы вошли как …» at the bottom of every full page (admin, client cabinet, site).
     */
    protected function renderBar($view): string
    {
        $request = Yii::$app->request;
        if (!$request instanceof \yii\web\Request || $request->isAjax || $request->isPjax) {
            return '';
        }
        // Windows inside a page (empty layout of backend dialogs) — the page itself shows the bar.
        $sxb = $request->get('_sxb');
        if (is_array($sxb) && !empty($sxb['el'])) {
            return '';
        }
        $row = $this->currentSession();
        if (!$row) {
            return '';
        }
        $admin = CmsUser::findOne((int)$row->impersonator_id);
        $target = Yii::$app->user->identity;
        $left = max(1, (int)ceil(((int)$row->absolute_expires_at - time()) / 60));

        $form = Html::beginForm(['/cms/impersonate/exit'], 'post', ['style' => 'display:inline;margin:0'])
            .Html::submitButton('Выйти', ['style' => 'margin-left:12px;padding:4px 14px;border:1px solid #fff;border-radius:6px;background:#fff;color:#b42318;font:600 13px/1.3 system-ui,sans-serif;cursor:pointer'])
            .Html::endForm();

        return Html::tag('div',
            Html::tag('span', 'Вы вошли как '.Html::tag('b', Html::encode($target->shortDisplayName))
                .' (вход администратора '.Html::encode($admin ? $admin->shortDisplayName : '—').')'
                .Html::tag('span', ' · осталось '.$left.' мин.', ['style' => 'opacity:.8']))
            .$form,
            [
                'class' => 'sx-impersonation-bar',
                'role'  => 'status',
                'style' => 'position:fixed;left:0;right:0;bottom:0;z-index:2147483000;display:flex;align-items:center;justify-content:center;flex-wrap:wrap;gap:4px;'
                    .'padding:8px 16px calc(8px + env(safe-area-inset-bottom,0px));background:#b42318;color:#fff;font:14px/1.3 system-ui,sans-serif;box-shadow:0 -2px 8px rgba(0,0,0,.25)',
            // The fixed save bar of backend forms stays above the bar.
            ]).Html::tag('style', 'body{padding-bottom:52px!important}.sx-fixed-buttons{bottom:48px!important}');
    }

    private function ip(): ?string
    {
        return Yii::$app->request instanceof \yii\web\Request ? Yii::$app->request->userIP : null;
    }
}
