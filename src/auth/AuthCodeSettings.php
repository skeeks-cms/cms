<?php

namespace skeeks\cms\auth;

use skeeks\cms\base\Component;
use skeeks\cms\models\CmsSite;
use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\NumberField;

/**
 * «Настройки → Защита входа»: limits of login codes (SMS, calls, email) of a site. 0 switches a limit off.
 * Stored as component settings: the default site edits the default record, another site its site record.
 */
class AuthCodeSettings extends Component
{
    /** The invisible browser check before a code is sent. */
    public $botCheck = 1;

    public $recipientPerHour = 3;
    public $recipientPerDay = 5;
    public $ipPerHour = 5;
    public $ipPerDay = 15;

    /** All codes of the site to phones (SMS and calls together): the last barrier when addresses and numbers change. */
    public $sitePhonePerHour = 30;
    public $sitePhonePerDay = 100;

    /** All codes of the site to email. */
    public $siteEmailPerHour = 100;
    public $siteEmailPerDay = 500;

    public $codeMinutes = 10;
    public $codeAttempts = 5;

    const LIMITS = ['recipientPerHour', 'recipientPerDay', 'ipPerHour', 'ipPerDay', 'sitePhonePerHour', 'sitePhonePerDay',
        'siteEmailPerHour', 'siteEmailPerDay'];

    private static $_cache = [];

    public function rules()
    {
        return array_merge(parent::rules(), [
            [array_merge(self::LIMITS, ['codeMinutes', 'codeAttempts']), 'required'],
            [self::LIMITS, 'integer', 'min' => 0, 'max' => 1000000],
            ['codeMinutes', 'integer', 'min' => 3, 'max' => 60],
            ['codeAttempts', 'integer', 'min' => 1, 'max' => 20],
            ['botCheck', 'integer'],
        ]);
    }

    public function attributeLabels()
    {
        return array_merge(parent::attributeLabels(), [
            'botCheck' => 'Невидимая проверка на бота',
            'recipientPerHour' => 'На один телефон или email — кодов в час',
            'recipientPerDay' => 'На один телефон или email — кодов в сутки',
            'ipPerHour' => 'С одного IP-адреса — кодов в час',
            'ipPerDay' => 'С одного IP-адреса — кодов в сутки',
            'sitePhonePerHour' => 'Весь сайт, SMS и звонки — в час',
            'sitePhonePerDay' => 'Весь сайт, SMS и звонки — в сутки',
            'siteEmailPerHour' => 'Весь сайт, коды на email — в час',
            'siteEmailPerDay' => 'Весь сайт, коды на email — в сутки',
            'codeMinutes' => 'Сколько минут действует код',
            'codeAttempts' => 'Сколько раз можно ошибиться при вводе кода',
        ]);
    }

    public function attributeHints()
    {
        return array_merge(parent::attributeHints(), [
            'botCheck' => 'Браузер посетителя сам решает небольшую задачу перед отправкой кода. Посетитель ничего не замечает.',
            'recipientPerDay' => '0 — без ограничения.',
            'ipPerHour' => 'С одного адреса могут входить несколько человек (офис, мобильный оператор), поэтому не делайте лимит слишком строгим. 0 — без ограничения.',
            'sitePhonePerHour' => 'Предохранитель от расхода денег. Поставьте с запасом к обычному числу входов: сверх лимита вход по коду на телефон временно закрывается для всех, вход по паролю и email работает. 0 — без ограничения.',
            'sitePhonePerDay' => 'При срабатывании администраторы получают уведомление. 0 — без ограничения.',
        ]);
    }

    /** Own form id: the work timer form in the admin header is also «w0». */
    public function beginConfigForm()
    {
        return \skeeks\cms\modules\admin\widgets\form\ActiveFormUseTab::begin([
            'id' => 'sx-auth-protection-settings',
            'enableAjaxValidation' => false,
            'enableClientValidation' => false,
        ]);
    }

    public function getConfigFormFields()
    {
        $fields = ['botCheck' => ['class' => BoolField::class, 'allowNull' => false]];
        foreach (array_merge(self::LIMITS, ['codeMinutes', 'codeAttempts']) as $name) {
            $fields[$name] = ['class' => NumberField::class];
        }

        return $fields;
    }

    /** The effective settings of a site as its administration sees them. Cached within a request. */
    public static function forSite(?int $siteId): self
    {
        $key = (int)$siteId;
        if (!isset(self::$_cache[$key])) {
            $settings = new self();
            $site = $siteId ? CmsSite::findOne($siteId) : null;
            if ($site && !$site->is_default) {
                $settings->overridePath = [self::OVERRIDE_DEFAULT, self::OVERRIDE_SITE];
                $settings->cmsSite = $site;
            } else {
                $settings->overridePath = [self::OVERRIDE_DEFAULT];
            }
            $settings->refresh();
            self::$_cache[$key] = $settings;
        }

        return self::$_cache[$key];
    }

    public static function reset(): void
    {
        self::$_cache = [];
    }
}
