<?php

namespace skeeks\cms\auth;

use skeeks\cms\assets\AuthProtectionAsset;
use skeeks\cms\rbac\CmsManager;
use yii\base\BootstrapInterface;
use yii\base\Component;
use yii\base\Event;
use yii\base\InvalidConfigException;
use yii\base\Widget;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\IntegrityException;
use yii\db\Query;
use yii\helpers\Url;
use yii\web\Request;

/**
 * Protection of login codes: every SMS, call or email with a code is reserved here before it is sent.
 *
 * - `requireProof()` — the browser check of a request (AuthProof); the script comes with the login widgets by itself;
 * - `start()` / `requireStarted()` — a repeated code goes only to the recipient of the first step of this session;
 * - `reserve()` — limits by the recipient, the IP and the whole site; call it outside a transaction: other requests
 *   must see the row, and a rollback of the login must not free the limit;
 * - `useAttempt()` — an atomic counter of the attempts to enter a code.
 *
 * Tables: `cms_auth_code_send` (allowed sendings, kept 30 days), `cms_auth_code_block` (refusals counted by the hour,
 * so an attack does not grow the table). Before the migration only the checks without tables work.
 */
class AuthCodeGuard extends Component implements BootstrapInterface
{
    const CHANNEL_SMS = 'sms';
    const CHANNEL_CALL = 'callcheck';
    const CHANNEL_EMAIL = 'email';

    const REASON_PROOF = 'proof';
    const REASON_REPLAY = 'replay';
    const REASON_NOT_STARTED = 'not_started';
    const REASON_RECIPIENT = 'recipient';
    const REASON_IP = 'ip';
    const REASON_SITE = 'site';

    const STATUS_SENT = 'sent';
    const STATUS_ERROR = 'error';

    const TABLE_SEND = '{{%cms_auth_code_send}}';
    const TABLE_BLOCK = '{{%cms_auth_code_block}}';

    const SESSION_STARTED = 'auth_code_started';
    const PROOF_PARAM = 'auth_protect';
    const NOTIFY_KIND = 'auth.code_limit';

    const KEEP_DAYS = 30;

    /** @var string[] login widgets that need the browser script; subclasses in projects are covered too */
    public $widgetClasses = [
        'skeeks\cms\themes\unify\widgets\auth\AuthWidget',
        'skeeks\cms\admin\widgets\auth\AuthWidget',
    ];

    private $_ready;

    public function bootstrap($app)
    {
        foreach ($this->widgetClasses as $class) {
            Event::on($class, Widget::EVENT_BEFORE_RUN, function (Event $event) {
                $this->registerScript($event->sender->getView());
            });
        }
    }

    public static function reasonLabels(): array
    {
        return [
            self::REASON_PROOF => 'Не пройдена проверка на бота',
            self::REASON_REPLAY => 'Повтор уже использованной проверки',
            self::REASON_NOT_STARTED => 'Прямой запрос в обход формы входа',
            self::REASON_RECIPIENT => 'Лимит на один телефон или email',
            self::REASON_IP => 'Лимит на один IP-адрес',
            self::REASON_SITE => 'Общий лимит сайта',
        ];
    }

    public static function channelLabels(): array
    {
        return [self::CHANNEL_SMS => 'SMS', self::CHANNEL_CALL => 'Звонки', self::CHANNEL_EMAIL => 'Email'];
    }

    public function settings(): AuthCodeSettings
    {
        return AuthCodeSettings::forSite($this->siteId());
    }

    public function registerScript($view): void
    {
        if (!$this->settings()->botCheck) {
            return;
        }
        $urls = [];
        foreach (['auth-by-phone', 'auth-by-callcheck-phone', 'auth-by-email', 'generate-phone-code', 'generate-callcheck-phone-code',
            'generate-email-code'] as $action) {
            $urls[] = Url::to(['/cms/auth/'.$action]);
        }
        $view->registerJsVar('sxAuthProtection', [
            'challengeUrl' => Url::to(['/cms/auth/challenge']),
            'param' => self::PROOF_PARAM,
            'urls' => $urls,
        ]);
        AuthProtectionAsset::register($view);
    }

    public function proof(): AuthProof
    {
        $key = (string)\Yii::$app->request->cookieValidationKey;
        if ($key === '') {
            throw new InvalidConfigException('Protection of login codes needs request->cookieValidationKey.');
        }

        return new AuthProof(hash_hmac('sha256', 'skeeks-auth-code', $key), $this->siteId());
    }

    /**
     * @return string|null the one-time key for reserve(); null — the check is switched off
     * @throws AuthCodeException
     */
    public function requireProof(string $channel, Request $request): ?string
    {
        if (!$this->settings()->botCheck) {
            return null;
        }
        $key = $this->proof()->verify($request->post(self::PROOF_PARAM));
        if ($key === null) {
            $this->refuse($channel, self::REASON_PROOF, 'Не удалось проверить браузер. Обновите страницу и попробуйте ещё раз.');
        }

        return $key;
    }

    /** The first step of the login form passed for this recipient. */
    public function start(string $channel, string $recipient): void
    {
        $started = (array)\Yii::$app->session->get(self::SESSION_STARTED);
        $started[$channel] = self::recipientKey($recipient);
        \Yii::$app->session->set(self::SESSION_STARTED, $started);
    }

    public function requireStarted(string $channel, string $recipient): void
    {
        $started = (array)\Yii::$app->session->get(self::SESSION_STARTED);
        if (($started[$channel] ?? null) !== self::recipientKey($recipient)) {
            $this->refuse($channel, self::REASON_NOT_STARTED, 'Начните вход заново: обновите страницу и укажите телефон или email.');
        }
    }

    /**
     * Reserves one sending. The row is written first and then counted together with the earlier ones, so requests sent
     * at the same moment can not pass a limit together.
     *
     * @return int|null id of the row; null before the migration
     * @throws AuthCodeException
     */
    public function reserve(string $channel, string $recipient, ?string $proofKey = null, ?string $ip = null): ?int
    {
        if (!$this->isReady()) {
            \Yii::warning('Limits of login codes do not work until the migrations of skeeks/cms are applied.', __METHOD__);
            return null;
        }
        $db = \Yii::$app->db;
        $now = time();
        $siteId = $this->siteId();
        $recipient = self::recipientKey($recipient);
        $ip = self::ipKey($ip ?? (string)\Yii::$app->request->userIP);

        try {
            $db->createCommand()->insert(self::TABLE_SEND, [
                'created_at' => $now,
                'cms_site_id' => $siteId,
                'channel' => $channel,
                'recipient' => $recipient,
                'ip' => $ip,
                'proof_key' => $proofKey,
                'status' => self::STATUS_SENT,
            ])->execute();
        } catch (IntegrityException $e) {
            $this->refuse($channel, self::REASON_REPLAY, 'Не удалось проверить браузер. Обновите страницу и попробуйте ещё раз.');
        }
        $id = (int)$db->getLastInsertID();

        $s = $this->settings();
        $isEmail = $channel === self::CHANNEL_EMAIL;
        $channels = $isEmail ? [self::CHANNEL_EMAIL] : [self::CHANNEL_SMS, self::CHANNEL_CALL];
        $rules = [
            self::REASON_RECIPIENT => [['recipient' => $recipient], $s->recipientPerHour, $s->recipientPerDay],
            self::REASON_IP => [['ip' => $ip], $s->ipPerHour, $s->ipPerDay],
            self::REASON_SITE => [[], $isEmail ? $s->siteEmailPerHour : $s->sitePhonePerHour, $isEmail ? $s->siteEmailPerDay : $s->sitePhonePerDay],
        ];
        foreach ($rules as $reason => [$where, $perHour, $perDay]) {
            if ($reason === self::REASON_IP && $ip === '') {
                continue;
            }
            foreach ([3600 => (int)$perHour, 86400 => (int)$perDay] as $seconds => $max) {
                if ($max <= 0) {
                    continue;
                }
                $count = (int)(new Query())->from(self::TABLE_SEND)
                    ->where(['cms_site_id' => $siteId, 'channel' => $channels] + $where)
                    ->andWhere(['>', 'created_at', $now - $seconds])
                    ->andWhere(['<=', 'id', $id])
                    ->count('*', $db);
                if ($count > $max) {
                    // A refused request does not take a place in the limits.
                    $db->createCommand()->delete(self::TABLE_SEND, ['id' => $id])->execute();
                    if ($reason === self::REASON_SITE) {
                        $this->notifyAdmins($isEmail, $seconds === 3600 ? 'в час' : 'в сутки', $max);
                    }
                    $this->refuse($channel, $reason, $this->limitMessage($reason, $isEmail));
                }
            }
        }

        if (random_int(1, 100) === 1) {
            $this->cleanup();
        }

        return $id;
    }

    /** The provider refused the sending; the place in the limits stays taken, so an outage is not hammered. */
    public function markError(?int $id): void
    {
        if (!$id || !$this->isReady()) {
            return;
        }
        $db = \Yii::$app->db;
        $mark = static function () use ($db, $id) {
            $db->createCommand()->update(self::TABLE_SEND, ['status' => self::STATUS_ERROR], ['id' => $id])->execute();
        };
        $mark();
        if ($db->getTransaction()) {
            // The registration of a new visitor is rolled back together with this mark: put it again after that.
            $again = static function () use ($db, $mark, &$again) {
                $db->off(Connection::EVENT_ROLLBACK_TRANSACTION, $again);
                $mark();
            };
            $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, $again);
        }
    }

    /**
     * Takes one attempt to enter the code. Atomic in the database: parallel requests of one session do not get extra
     * attempts even when the session storage has no lock.
     *
     * @param array $data the session data of the code: `send_id`, `attempts`
     */
    public function useAttempt(array &$data): bool
    {
        $max = (int)$this->settings()->codeAttempts;
        $data['attempts'] = (int)($data['attempts'] ?? 0) + 1;
        if ($data['attempts'] > $max) {
            return false;
        }
        if (empty($data['send_id']) || !$this->isReady()) {
            return true;
        }

        return \Yii::$app->db->createCommand()->update(
            self::TABLE_SEND,
            ['attempts' => new Expression('[[attempts]] + 1')],
            ['and', ['id' => (int)$data['send_id']], ['<', 'attempts', $max]]
        )->execute() === 1;
    }

    public function isReady(): bool
    {
        if ($this->_ready === null) {
            $schema = \Yii::$app->db->schema;
            $this->_ready = $schema->getTableSchema(self::TABLE_SEND) !== null && $schema->getTableSchema(self::TABLE_BLOCK) !== null;
        }

        return $this->_ready;
    }

    /** Sendings and refusals by day for the page of the administration, newest first. */
    public function daily(int $days = 30): array
    {
        $result = [];
        if (!$this->isReady()) {
            return $result;
        }
        $from = strtotime('today') - ($days - 1) * 86400;
        $add = static function (int $time, string $key, int $count) use (&$result) {
            $day = date('Y-m-d', $time);
            $result[$day] = ($result[$day] ?? []) + ['sent' => 0, 'error' => 0, 'blocked' => 0, 'reasons' => []];
            if (in_array($key, [self::STATUS_SENT, self::STATUS_ERROR], true)) {
                $result[$day][$key] += $count;
            } else {
                $result[$day]['blocked'] += $count;
                $result[$day]['reasons'][$key] = ($result[$day]['reasons'][$key] ?? 0) + $count;
            }
        };
        $hour = new Expression('FLOOR([[created_at]] / 3600) * 3600');
        $sends = (new Query())->select(['hour' => $hour, 'status', 'n' => new Expression('COUNT(*)')])->from(self::TABLE_SEND)
            ->where(['cms_site_id' => $this->siteId()])->andWhere(['>=', 'created_at', $from])
            ->groupBy([$hour, 'status'])->all();
        foreach ($sends as $row) {
            $add((int)$row['hour'], $row['status'], (int)$row['n']);
        }
        $blocks = (new Query())->from(self::TABLE_BLOCK)->where(['cms_site_id' => $this->siteId()])->andWhere(['>=', 'hour', $from])->all();
        foreach ($blocks as $row) {
            $add((int)$row['hour'], $row['reason'], (int)$row['count']);
        }
        krsort($result);

        return $result;
    }

    public function cleanup(): void
    {
        $before = time() - self::KEEP_DAYS * 86400;
        \Yii::$app->db->createCommand()->delete(self::TABLE_SEND, ['<', 'created_at', $before])->execute();
        \Yii::$app->db->createCommand()->delete(self::TABLE_BLOCK, ['<', 'hour', $before])->execute();
    }

    public static function recipientKey(string $recipient): string
    {
        return mb_substr(mb_strtolower(trim($recipient)), 0, 190);
    }

    /** One IPv6 visitor owns a whole /64 network, so it is counted as one address. */
    public static function ipKey(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return inet_ntop(substr(inet_pton($ip), 0, 8).str_repeat("\0", 8)).'/64';
        }

        return mb_substr($ip, 0, 64);
    }

    /** @throws AuthCodeException */
    private function refuse(string $channel, string $reason, string $message): void
    {
        if ($this->isReady()) {
            \Yii::$app->db->createCommand()->upsert(self::TABLE_BLOCK, [
                'cms_site_id' => $this->siteId(),
                'hour' => intdiv(time(), 3600) * 3600,
                'channel' => $channel,
                'reason' => $reason,
                'count' => 1,
            ], ['count' => new Expression(self::TABLE_BLOCK.'.[[count]] + 1')])->execute();
        }
        throw new AuthCodeException($reason, $message);
    }

    private function limitMessage(string $reason, bool $isEmail): string
    {
        if ($reason === self::REASON_RECIPIENT) {
            return $isEmail
                ? 'На этот email уже отправлено несколько кодов. Используйте последний или попробуйте позже.'
                : 'На этот номер уже отправлено несколько кодов. Используйте последний или попробуйте позже.';
        }
        if ($reason === self::REASON_IP) {
            return 'Слишком много запросов кода. Попробуйте позже.';
        }

        return $isEmail
            ? 'Вход по коду на email временно недоступен. Попробуйте позже или войдите с паролем.'
            : 'Вход по коду на телефон временно недоступен. Попробуйте позже или войдите другим способом.';
    }

    /** Once a day per kind of codes; a failure here must not change the answer to the visitor. */
    private function notifyAdmins(bool $isEmail, string $period, int $max): void
    {
        try {
            // CmsManager keeps assignments in cms_user_id; the inherited getUserIdsByRole() reads user_id.
            $ids = (new Query())->select('cms_user_id')->from(\Yii::$app->authManager->assignmentTable)
                ->where(['item_name' => [CmsManager::ROLE_ROOT, CmsManager::ROLE_ADMIN]])->column();
            \Yii::$app->notifications->notify($ids, self::NOTIFY_KIND, [
                'name' => ($isEmail ? 'Вход по коду на email' : 'Вход по SMS и звонку').' временно ограничен: достигнут общий лимит сайта — '
                    .$max.' '.$period.'. Возможно, это атака ботов.',
                'url' => Url::to(['/cms/admin-auth-protection/index']),
                'eventKey' => implode('-', ['auth-code-limit', $this->siteId(), $isEmail ? 'email' : 'phone', date('Ymd')]),
            ]);
        } catch (\Throwable $e) {
            \Yii::error('Notification about the limit of login codes failed: '.$e->getMessage(), __METHOD__);
        }
    }

    private function siteId(): int
    {
        return \Yii::$app->skeeks->site ? (int)\Yii::$app->skeeks->site->id : 0;
    }
}
