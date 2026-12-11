<?php

namespace skeeks\cms\models;

use skeeks\cms\base\ActiveRecord;
use skeeks\cms\behaviors\CmsLogBehavior;
use skeeks\cms\models\behaviors\traits\HasLogTrait;
use skeeks\cms\models\queries\CmsDealQuery;
use skeeks\cms\money\models\MoneyCurrency;
use skeeks\cms\money\Money;
use skeeks\cms\shop\models\ShopBill;
use skeeks\cms\shop\models\ShopPayment;
use yii\helpers\ArrayHelper;
/**
 * This is the model class for table "{{%cms_deal}}".
 *
 * @property int           $id
 * @property int           $created_by
 * @property int           $created_at
 * @property int           $start_at Дата начала сделки
 * @property int           $end_at Дата завершения сделки
 * @property int           $cms_deal_type_id Тип сделки
 * @property int           $cms_company_id Компания
 * @property int           $cms_user_id Контакт
 * @property int|null      $cms_lead_id Сделка (продажа), по которой оказывается услуга
 * @property int|null      $cms_contract_id Договор, по которому оказывается услуга
 * @property string        $name Название
 * @property string        $description
 * @property string        $amount Значение цены
 * @property string        $currency_code Валюта
 * @property string        $period Период действия для периодического договора
 * @property int           $is_active Активность
 * @property int           $is_periodic Конечная или периодичная услуга?
 * @property int           $is_auto Авто продление + уведомления
 *
 * @property MoneyCurrency $currencyCode
 * @property CmsDealType   $dealType
 * @property CmsCompany    $company
 * @property CmsUser       $user
 * @property CmsContract|null $contract
 * @property Money         $money
 *
 * @property string        $moneyAsText
 * @property string        $asShortText
 *
 * @property ShopPayment[] $payments
 * @property ShopBill[]    $bills
 *
 * @property bool          $isEnded
 */
class CmsDeal extends ActiveRecord
{
    use HasLogTrait;
    /**
     * @return string
     */
    public function getAsShortText()
    {
        return "Услуга №{$this->id} «".$this->name."»";
    }

    /**
     * Уведомить после создания?
     * @var bool
     */
    public $isCreateNotify = 0;

    /**
     * {@inheritdoc}
     */
    public static function tableName()
    {
        return '{{%cms_deal}}';
    }

    public function init()
    {
        parent::init();

        $this->on(self::EVENT_AFTER_FIND, [$this, '_normalizeData']);
        $this->on(self::EVENT_AFTER_INSERT, [$this, '_notifyCreate']);

        $this->on(self::EVENT_BEFORE_DELETE, [$this, '_beforeDelete']);
    }

    public function _beforeDelete()
    {
        return true;
        //TODO::доработать
        if ($this->getCmsDeal2bills()->joinWith('bill as bill')->andWhere(['is not', 'bill.paid_at', null])->exists()) {
            throw new Exception("Нельзя удалить эту услугу, потому что по ней есть оплаченные счета");
        }

        if ($bill2Deals = $this->getCmsDeal2bills()->all()) {
            foreach ($bill2Deals as $bill2Deal) {
                $bill2Deal->delete();
            }
        }
    }

    public function _normalizeData()
    {
        $this->amount = (float)$this->amount;
    }


    /**
     * Уведомление о создании счета на оплату заказчику услуги
     */
    public function _notifyCreate()
    {
        return true;
        //TODO::доработать
        if (!$this->isCreateNotify) {
            return false;
        }

        $emails = [];

        if ($this->executorCrmContractor->email) {
            $emails[] = $this->executorCrmContractor->email;
        }

        if ($this->customerCrmContractor->email) {
            $emails[] = $this->customerCrmContractor->email;
        }

        if ($emails) {

            \Yii::$app->mailer->view->theme->pathMap['@app/mail'][] = '@skeeks/cms/mail';

            \Yii::$app->mailer->compose('pact/created', [
                'model' => $this,
            ])
                ->setFrom([\Yii::$app->cms->adminEmail => \Yii::$app->cms->appName.''])
                ->setTo($emails)
                ->setSubject('Услуга №'.$this->id." от ".\Yii::$app->formatter->asDate($this->created_at)." «{$this->name}»")
                ->send();
        }
    }


    /**
     * @return array
     */
    public function behaviors()
    {
        return array_merge(parent::behaviors(), [
            \skeeks\cms\behaviors\RelationalBehavior::class,

            CmsLogBehavior::class     => [
                'class' => CmsLogBehavior::class,
                'relation_map' => [
                    'cms_deal_type_id' => 'dealType',
                ],
                // The feed of a service is read by employees who may not see its contract
                // (CmsContractQuery::forManager()): neither the number nor the id goes into the journal — a change
                // of the contract is told as a fact (step Д1-14).
                'no_log_fields' => ['cms_contract_id'],
                'log_extra_changes' => [static::class, 'contractChangeForLog'],
            ],
        ]);
    }

    /**
     * The journal entry of a change of the contract of a service: what happened, without the contract.
     *
     * @param array $changedAttributes the former values of the changed attributes
     * @param CmsDeal $deal
     */
    public static function contractChangeForLog(array $changedAttributes, $deal): array
    {
        if (!array_key_exists('cms_contract_id', $changedAttributes) || (int)$changedAttributes['cms_contract_id'] === (int)$deal->cms_contract_id) {
            return [];
        }
        $word = static fn($id): string => (int)$id ? 'указан' : 'не указан';
        $new = (int)$changedAttributes['cms_contract_id'] && (int)$deal->cms_contract_id ? 'указан другой' : $word($deal->cms_contract_id);

        return ['contract' => ['name' => 'Договор', 'value' => $new, 'as_text' => $new,
            'old_value' => $word($changedAttributes['cms_contract_id']), 'old_as_text' => $word($changedAttributes['cms_contract_id'])]];
    }

    /** Attributes a list never shows as a column of its own (GridView): the raw id of a contract the viewer may not see. */
    public function gridAutoColumnsExcluded(): array
    {
        return ['cms_contract_id'];
    }

    /**
     * {@inheritdoc}
     */
    public function rules()
    {
        return ArrayHelper::merge(parent::rules(), [
            [
                [
                    'is_periodic',
                    'is_auto',
                    'created_by',
                    'created_at',
                    'start_at',
                    'end_at',
                    'cms_deal_type_id',
                    'cms_user_id',
                    'cms_company_id',
                    'is_active',
                ],
                'integer',
            ],
            // The deal of the service (owner's decision 29.10.2026): before the client is required, it may give the client.
            [['cms_lead_id'], 'validateLead', 'skipOnEmpty' => false, 'when' => fn() => $this->hasAttribute('cms_lead_id')],
            // The contract of the service (Д1-2): a main contract of the same client, after the client is known.
            [['cms_contract_id'], 'filter', 'filter' => static fn($value) => (int)$value ?: null, 'when' => fn() => static::hasContractColumn()],
            [['cms_contract_id'], 'validateContract', 'skipOnEmpty' => false, 'when' => fn() => static::hasContractColumn()],
            [['cms_deal_type_id', 'name'], 'required'],
            [['description'], 'string'],

            [['amount'], 'number'],
            [['name'], 'string', 'max' => 255],
            [['currency_code'], 'string', 'max' => 3],
            [['period'], 'string', 'max' => 10],
            [['cms_deal_type_id'], 'exist', 'skipOnError' => true, 'targetClass' => CmsDealType::class, 'targetAttribute' => ['cms_deal_type_id' => 'id']],
            [['currency_code'], 'exist', 'skipOnError' => true, 'targetClass' => MoneyCurrency::class, 'targetAttribute' => ['currency_code' => 'code']],
            [['cms_company_id'], 'exist', 'skipOnError' => true, 'targetClass' => CmsCompany::class, 'targetAttribute' => ['cms_company_id' => 'id']],
            [['cms_user_id'], 'exist', 'skipOnError' => true, 'targetClass' => CmsUser::class, 'targetAttribute' => ['cms_user_id' => 'id']],

            [['period'], 'string'],
            [['isCreateNotify'], 'integer'],

            ['start_at', 'default', 'value' => \Yii::$app->formatter->asTimestamp(time())],

            [
                'period',
                function ($attribute) {
                    if ($this->is_periodic && !$this->period) {
                        $this->addError($attribute, 'Нужно заполнять для периодических сделок');
                    }

                    if (!$this->is_periodic && $this->period) {
                        $this->addError($attribute, 'Для разовых сделок заполнять не нужно: '.$this->period);
                    }
                },

            ],
            [
                ['cms_company_id'],
                'required',
                'when' => function () {
                    return !$this->cms_user_id;
                },
            ],
            [
                ['cms_user_id'],
                'required',
                'when' => function () {
                    return !$this->cms_company_id;
                },
            ],
            [['cms_company_id'], 'validateClientChange', 'skipOnEmpty' => false],

            [
                'is_periodic',
                'default',
                'value' => 0,
            ],

            [
                'period',
                'default',
                'value' => null,
            ],

            [
                ['period'],
                'required',
                'when' => function () {
                    return $this->is_periodic;
                },
            ],
            [['bills'], 'safe'],
            [['payments'], 'safe'],
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function attributeLabels()
    {
        return ArrayHelper::merge(parent::attributeLabels(), [
            'start_at'         => 'Дата начала услуги',
            'end_at'           => 'Дата завершения услуги',
            'cms_deal_type_id' => 'Тип услуги',
            'cms_user_id'                 => "Клиент",
            'cms_company_id'   => 'Компания',
            'cms_lead_id'      => 'Сделка',
            'cms_contract_id'  => 'Договор',
            'name'             => 'Название',
            'description'      => 'Комментарий',
            'amount'           => 'Сумма',
            'currency_code'    => 'Валюта',
            'period'           => 'Период действия для периодической услуги',
            'is_active'        => 'Активность',
            'is_periodic'      => 'Периодическая услуга?',
            'payments'         => 'Платежи',
            'bills'            => 'Счета',
            'is_auto'          => 'Авто продление + уведомления',
            'isCreateNotify'   => 'Уведомить после создания услуги?',
        ]);
    }


    /**
     * @return string
     */
    public function getPeriodAsText()
    {
        return (string)ArrayHelper::getValue(CmsDealType::optionsForPeriod(), $this->period);
    }

    /**
     * {@inheritdoc}
     */
    public function attributeHints()
    {
        return ArrayHelper::merge(parent::attributeHints(), [
            'is_periodic' => 'Услуги бывают разовые или постоянные',
            'period'      => 'Период действия услуги',
            'is_auto'     => 'Если выбрано "да", то клиент будет получать уведомления перед завершением действия услуги.',
            'start_at'    => 'Если не заполнить, то поле будет заполнено текущим временем автоматически.',
        ]);
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCurrencyCode()
    {
        return $this->hasOne(MoneyCurrency::class, ['code' => 'currency_code']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCompany()
    {
        return $this->hasOne(CmsCompany::class, ['id' => 'cms_company_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getUser()
    {
        return $this->hasOne(CmsUser::class, ['id' => 'cms_user_id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getDealType()
    {
        return $this->hasOne(CmsDealType::class, ['id' => 'cms_deal_type_id']);
    }
    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsDealType()
    {
        return $this->hasOne(CmsDealType::class, ['id' => 'cms_deal_type_id']);
    }


    /**
     * @return Money
     */
    public function getMoney()
    {
        return new Money($this->amount, $this->currency_code);
    }


    /**
     * @return string
     */
    public function asText()
    {
        $name = '';
        if ($this->company) {
            $name = $this->company->name;
        } elseif ($this->user) {
            $name = $this->user->shortDisplayName;
        }

        return $this->asShortText." ({$name})";
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCrmPayment2pacts()
    {
        return $this->getCmsDeal2payments();
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCrmPayments()
    {
        return $this->getPayments();
    }

    /**
     * Услуга закончилась?
     *
     * @return bool
     */
    public function getIsEnded()
    {
        return (\Yii::$app->formatter->asTimestamp(time()) > $this->end_at);
    }


    /**
     *
     * Создать счет для оплаты услуги
     *
     * @param null $period
     * @return ShopBill
     */
    public function createBill($period = null, $amount = null)
    {
        $bill = new ShopBill();

        //$bill->description = "Оплата по договору: «" . $this->asText . "»";

        $bill->deals = [$this->id];
        // The bill of the service belongs to its deal (owner's decision 29.10.2026, CrmAccess::validateLeadLink()).
        if ($this->hasAttribute('cms_lead_id') && $bill->hasAttribute('cms_lead_id') && $this->cms_lead_id) {
            $bill->cms_lead_id = (int)$this->cms_lead_id;
        }
        $bill->description = "Оплата услуги: «{$this->asText}»";
        $bill->currency_code = $this->currency_code;
        //$bill->sender_crm_contractor_id = $this->cms_company_id;


        //Если заказчик Физ лицо то оплата через интернет-реквайринг
        /*if ($this->customerCrmContractor->isIndividual) {
            $bill->type = CrmBill::TYPE_INTERNET_ACQUIRING;
            $bill->receiver_crm_contractor_id = CrmContractor::ID_TINKOFF;
        } else {
            throw new Exception('Не готово!');
            //Если не физ лицо тогда банковский перевод
            //$bill->type = CrmBill::TYPE_BANK_TRANSFER;
            //$bill->receiver_crm_contractor_id = CrmContractor::ID_SEMENOV_IP;


            $bill->type = CrmBill::TYPE_INTERNET_ACQUIRING;
            $bill->receiver_crm_contractor_id = CrmContractor::ID_TINKOFF;
        }*/


        //Если услуга периодичная
        if ($this->is_periodic) {
            $period = (int)$period;
            if (!$period) {
                $period = 1;
            }

            $bill->amount = $amount === null ? $this->amount * $period : $amount;

        } else {
            $bill->amount = $amount === null ? $this->amount : $amount;
        }


        return $bill;
    }


    public function notifyEnd($days = 15)
    {

    }

    /**
     * @return string
     */
    public function getMoneyAsText()
    {
        return (string)$this->money.($this->is_periodic ? "/".\skeeks\cms\helpers\StringHelper::strtolower($this->periodAsText) : "");
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getCmsDeal2bills()
    {
        return $this->hasMany(CmsDeal2bill::className(), ['cms_deal_id' => 'id']);
    }

    /**
     * Gets query for [[CmsDeal2payments]].
     *
     * @return \yii\db\ActiveQuery
     */
    public function getCmsDeal2payments()
    {
        return $this->hasMany(CmsDeal2payment::className(), ['cms_deal_id' => 'id']);
    }

    /**
     * Grants of client people on this deal only (company-wide ones: DealAccess::dealGrants()).
     * @return \yii\db\ActiveQuery
     */
    public function getClientAccesses()
    {
        return $this->hasMany(CmsClientAccess::class, ['cms_deal_id' => 'id']);
    }

    /**
     * The composition of the deal.
     * @return \yii\db\ActiveQuery
     */
    public function getItems()
    {
        return $this->hasMany(CmsDealItem::class, ['cms_deal_id' => 'id'])->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC]);
    }

    /**
     * Access areas narrowed in this deal.
     * @return \yii\db\ActiveQuery
     */
    public function getAreaRows()
    {
        return $this->hasMany(CmsDealArea::class, ['cms_deal_id' => 'id']);
    }

    /**
     * @return \skeeks\cms\models\queries\CmsTaskQuery|\yii\db\ActiveQuery
     */
    public function getTasks()
    {
        return $this->hasMany(CmsTask::class, ['cms_deal_id' => 'id']);
    }

    /** The deal of the service: CrmAccess::validateLeadLink() (available, the same client, own deal on «Свои сделки»). */
    public function validateLead($attribute)
    {
        \skeeks\cms\crm\CrmAccess::instance()->validateLeadLink($this, $attribute);
    }

    /** @return \yii\db\ActiveQuery */
    public function getCmsLead()
    {
        return $this->hasOne(CmsLead::class, ['id' => 'cms_lead_id']);
    }

    /** @var bool|null */
    private static $_hasContractColumn;

    /** `cms_deal.cms_contract_id` exists: the package code may be installed before the migration of step Д1-2. */
    public static function hasContractColumn(): bool
    {
        if (self::$_hasContractColumn === null) {
            $schema = static::getDb()->getTableSchema(static::tableName(), true);
            self::$_hasContractColumn = $schema && $schema->getColumn('cms_contract_id') !== null
                && static::getDb()->getTableSchema(CmsContract::tableName()) !== null;
        }

        return self::$_hasContractColumn;
    }

    /** The company (first) or the person the service is for: the side a contract of the service must have. */
    public function contractSide(): array
    {
        return $this->cms_company_id
            ? ['cms_company_id' => (int)$this->cms_company_id]
            : ['cms_company_id' => null, 'cms_user_id' => (int)$this->cms_user_id];
    }

    /**
     * The contracts the service may be linked to (the form, the card window,
     * the API): main contracts of its client that the employee sees
     * (CmsContractQuery::forManager()); someone else's draft is not offered —
     * it is not agreed yet. The contract already linked stays in the list.
     *
     * @param \skeeks\cms\models\User|null $user null — the current user
     * @return queries\CmsContractQuery
     */
    public function availableContracts($user = null)
    {
        $table = CmsContract::tableName();
        $query = CmsContract::find()->forManager($user)->main();
        if (!$this->cms_company_id && !$this->cms_user_id) {
            return $query->andWhere('0=1');
        }
        $side = [];
        foreach ($this->contractSide() as $attribute => $value) {
            $side[$table.'.'.$attribute] = $value;
        }
        $query->andWhere($side);

        $acting = $user ?: \skeeks\cms\crm\CrmAccess::actingWorker();
        if ($acting && !\skeeks\cms\crm\CrmAccess::instance()->isAdmin($acting)) {
            $own = \skeeks\cms\crm\CrmAccess::instance()->ownerIds($acting);
            $query->andWhere(['or',
                ['<>', $table.'.status', CmsContract::STATUS_DRAFT],
                [$table.'.created_by' => $own],
                [$table.'.worker_id' => $own],
                [$table.'.id' => (int)$this->getOldAttribute('cms_contract_id')],
            ]);
        }

        return $query;
    }

    /**
     * The contract of the service: a main contract (not an appendix or an
     * agreement) of the same company — or of the same person when the service
     * has no company. The match with the client is checked on every save (a
     * service moved to another client loses the right to its contract); what
     * the employee may choose (availableContracts()) — only when the link
     * changes, so a colleague can still edit a service linked by someone else.
     */
    /** One answer for a contract an employee may not choose, whatever the reason. */
    const CONTRACT_UNAVAILABLE_ERROR = 'Этот договор недоступен: выберите договор из списка.';

    public function validateContract($attribute)
    {
        if (!$this->cms_contract_id) {
            return;
        }
        // Availability first: an employee gets one answer for a contract that does not exist, is hidden,
        // belongs to another client or is a child document — the texts below would tell which ids exist.
        // An administrator sees every contract, so he gets the exact reason.
        $worker = \skeeks\cms\crm\CrmAccess::actingWorker();
        $changed = $this->isNewRecord || (int)$this->getOldAttribute('cms_contract_id') !== (int)$this->cms_contract_id;
        $limited = $worker && !\skeeks\cms\crm\CrmAccess::instance()->isAdmin($worker);
        if ($changed && $limited
            && !$this->availableContracts()->andWhere([CmsContract::tableName().'.id' => (int)$this->cms_contract_id])->exists()) {
            $this->addError($attribute, self::CONTRACT_UNAVAILABLE_ERROR);

            return;
        }
        $contract = CmsContract::findOne((int)$this->cms_contract_id);
        if (!$contract) {
            $this->addError($attribute, $limited ? self::CONTRACT_UNAVAILABLE_ERROR : 'Договор не найден.');

            return;
        }
        if ($contract->parent_id) {
            $this->addError($attribute, 'Услуга привязывается к основному договору, а не к приложению или соглашению.');

            return;
        }
        foreach ($this->contractSide() as $side => $value) {
            if ((int)$contract->{$side} !== (int)$value) {
                $this->addError($attribute, 'Договор заключён с другим клиентом: выберите договор клиента этой услуги.');

                return;
            }
        }
        if ($changed && $worker
            && !$this->availableContracts()->andWhere([CmsContract::tableName().'.id' => (int)$contract->id])->exists()) {
            // A hidden contract is not named.
            $this->addError($attribute, self::CONTRACT_UNAVAILABLE_ERROR);
        }
    }

    /**
     * @return queries\CmsContractQuery
     */
    public function getContract()
    {
        return $this->hasOne(CmsContract::class, ['id' => 'cms_contract_id']);
    }

    /**
     * "Сделка как услуга": a deal does not silently move to another client.
     * While it has grants of client people or tasks of the previous company, a change
     * of the company (or from a company to a person) is refused: those people would
     * keep seeing the service and the tasks would point at another client. Giving a
     * personal deal to a company is allowed when it has no grants besides the owner
     * (the owner then gets a full grant, see afterSave()).
     */
    public function validateClientChange($attribute)
    {
        if ($this->isNewRecord || !$this->isAttributeChanged('cms_company_id', false)) {
            return;
        }
        $oldCompanyId = (int)$this->getOldAttribute('cms_company_id');
        if ((int)$this->cms_company_id === $oldCompanyId || !static::getDb()->getTableSchema(CmsClientAccess::tableName())) {
            return;
        }

        $grants = (int)CmsClientAccess::find()->andWhere(['cms_deal_id' => (int)$this->id])->count();
        $tasks = 0;
        if ($oldCompanyId && \skeeks\cms\models\queries\CmsTaskQuery::hasDealColumn()) {
            $tasks = (int)CmsTask::find()
                ->andWhere([CmsTask::tableName().'.cms_deal_id' => (int)$this->id, CmsTask::tableName().'.cms_company_id' => $oldCompanyId])
                ->count();
        }
        if ($grants || $tasks) {
            $parts = [];
            if ($grants) {
                $parts[] = "доступы людей клиента ({$grants})";
            }
            if ($tasks) {
                $parts[] = "задачи прежней компании ({$tasks})";
            }
            $this->addError($attribute, 'Услугу нельзя перевести на другого клиента: у неё есть '.implode(' и ', $parts)
                .'. Уберите доступы в блоке «Доступ клиента» и перенесите или отвяжите задачи, затем смените клиента.');
        }
    }

    /**
     * The owner of a deal without a company has full access without a grant.
     * When such a deal is given to a company, the owner keeps a full grant on it.
     */
    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);

        if ($insert || !array_key_exists('cms_company_id', $changedAttributes)) {
            return;
        }
        $oldCompanyId = (int)$changedAttributes['cms_company_id'];
        if ($oldCompanyId === (int)$this->cms_company_id || !static::getDb()->getTableSchema(CmsClientAccess::tableName())) {
            return;
        }

        //Safety net for writers that skip validateClientChange(): people of the previous company lose this deal.
        if ($oldCompanyId) {
            $removed = 0;
            foreach (CmsClientAccess::find()->andWhere(['cms_deal_id' => (int)$this->id, 'cms_company_id' => $oldCompanyId])->all() as $grant) {
                $grant->delete();
                $removed++;
            }
            if ($removed) {
                \Yii::$app->get('dealAccess')->writeDealLog($this, "Услуга переведена на другого клиента: снято доступов людей прежней компании — {$removed}.");
            }
            return;
        }

        //A personal deal given to a company: its owner keeps full access.
        $ownerId = (int)($changedAttributes['cms_user_id'] ?? $this->cms_user_id);
        if (!$ownerId || CmsClientAccess::find()->andWhere(['cms_user_id' => $ownerId, 'scope_key' => 'd:'.(int)$this->id])->exists()) {
            return;
        }
        $role = CmsDealRole::find()->andWhere(['code' => CmsDealRole::CODE_FULL])->one();
        $grant = new CmsClientAccess([
            'cms_user_id'      => $ownerId,
            'cms_deal_id'      => (int)$this->id,
            'cms_deal_role_id' => $role ? $role->id : null,
            'is_full'          => 1,
        ]);
        if (!$grant->save()) {
            throw new \RuntimeException('Владелец услуги не получил доступ: '.implode('; ', $grant->getFirstErrors()));
        }
    }

    /**
     * A change of the client and the grants that follow it are written together.
     */
    public function transactions()
    {
        return [self::SCENARIO_DEFAULT => self::OP_UPDATE];
    }


    /**
     * @return \yii\db\ActiveQuery
     */
    public function getPayments()
    {
        return $this->hasMany(ShopPayment::class, ['id' => 'shop_payment_id'])
            ->viaTable(CmsDeal2payment::tableName(), ['cms_deal_id' => 'id']);
    }

    /**
     * @return \yii\db\ActiveQuery
     */
    public function getBills()
    {
        return $this->hasMany(ShopBill::class, ['id' => 'shop_bill_id'])
            ->viaTable(CmsDeal2bill::tableName(), ['cms_deal_id' => 'id']);
    }

    /**
     * @return CmsUserQuery|\skeeks\cms\query\CmsActiveQuery
     */
    public static function find()
    {
        return (new CmsDealQuery(get_called_class()));
    }


}
