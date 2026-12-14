<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract;

use skeeks\cms\contract\template\ContractGenerator;
use skeeks\cms\crm\CrmAccess;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractType;
use skeeks\cms\models\CmsUser;
use yii\base\Model;

/**
 * The short form «Новый договор» of a company or a client card (step Д2-3):
 * the kind, the requisites of the side and our requisites — the rest comes
 * from the kind (the term, the prolongation, the template), the date is
 * today, the responsible is the acting employee.
 *
 * create() saves a draft through the model of a contract, so every rule of
 * the full form of Д1 is asked (the side, the requisites, what the employee
 * may choose) and the number is given by the CRM in the transaction of that
 * save when the kind has a template; without a template the form shows the
 * next number as a value the person may correct. Then the file is made from
 * the template of the kind when nothing blocks it — a refusal of that
 * («чего не хватает») never cancels the creation: the card opens with the
 * window of the generation, where the missing is corrected.
 */
class ContractQuickForm extends Model
{
    public $cms_company_id;
    public $cms_user_id;
    public $cms_contract_type_id;
    public $contractor_id;
    public $our_contractor_id;
    /** @var string|null typed by the person; asked only when the CRM does not number the contract itself */
    public $number;

    /** @var CmsContract|null the contract made by create() */
    public $contract;
    /** @var string|null ContractGenerator::STATUS_* after create(): the file was made or queued; null — not made */
    public $generated;
    /** @var string|null why the file was not made at once (for the card) */
    public $generationNote;

    public function formName()
    {
        return 'ContractQuickForm';
    }

    public function rules()
    {
        return [
            [['cms_company_id', 'cms_user_id', 'cms_contract_type_id', 'contractor_id', 'our_contractor_id'], 'integer'],
            [['cms_company_id', 'cms_user_id', 'contractor_id', 'our_contractor_id', 'number'], 'default', 'value' => null],
            [['cms_contract_type_id'], 'required', 'message' => 'Выберите вид договора.'],
            [['cms_contract_type_id'], 'in', 'range' => array_keys(CmsContractType::options()), 'message' => 'Выберите вид договора из списка.'],
            [['number'], 'trim'],
            [['number'], 'string', 'max' => 64],
            [['cms_company_id'], 'validateClient', 'skipOnEmpty' => false],
        ];
    }

    public function attributeLabels()
    {
        return [
            'cms_contract_type_id' => 'Вид договора',
            'contractor_id' => 'Контрагент стороны',
            'our_contractor_id' => 'Наши реквизиты',
            'number' => 'Номер',
        ];
    }

    /** The client is one the employee sees: a company or a person given in the address but hidden is not carried. */
    public function validateClient($attribute)
    {
        if (!$this->client()) {
            $this->addError('cms_contract_type_id', 'Короткая форма открывается из карточки компании или клиента: клиент не найден или недоступен.');
        }
    }

    /** @return CmsCompany|CmsUser|null the client of the form as the acting employee sees it */
    public function client()
    {
        if ($this->cms_company_id) {
            return CmsCompany::find()->forManager()->andWhere([CmsCompany::tableName().'.id' => (int)$this->cms_company_id])->one();
        }
        if ($this->cms_user_id) {
            return CmsUser::find()->forManager()->andWhere([CmsUser::tableName().'.id' => (int)$this->cms_user_id])->one();
        }

        return null;
    }

    /**
     * The defaults of an opened form: the kind the employee used last (else
     * the first active one), our requisites as in the full form, the only
     * requisites of the side.
     */
    public function applyDefaults(): void
    {
        $types = CmsContractType::options();
        if (!$this->cms_contract_type_id || !isset($types[(int)$this->cms_contract_type_id])) {
            $this->cms_contract_type_id = $this->lastUsedTypeId($types) ?: ($types ? (int)array_key_first($types) : null);
        }
        if (!$this->our_contractor_id) {
            $this->our_contractor_id = CmsContract::defaultOurContractorId();
        }
        $ids = $this->draft()->partyContractorIds();
        if (!$this->contractor_id && count($ids) === 1) {
            $this->contractor_id = (int)$ids[0];
        }
    }

    /** The kind of the latest main contract this employee created, when it is still offered. */
    private function lastUsedTypeId(array $types): ?int
    {
        $userId = (int)\Yii::$app->user->id;
        if (!$userId || !$types) {
            return null;
        }
        $id = CmsContract::find()->select('cms_contract_type_id')
            ->andWhere(['created_by' => $userId, 'parent_id' => null, 'cms_contract_type_id' => array_keys($types)])
            ->orderBy(['id' => SORT_DESC])->limit(1)->scalar();

        return $id ? (int)$id : null;
    }

    /** A new contract with the values of the form and the defaults of its kind — not saved; the hints are asked of it. */
    public function draft(): CmsContract
    {
        $contract = new CmsContract();
        $client = $this->client();
        $contract->cms_company_id = $client instanceof CmsCompany ? (int)$client->id : null;
        $contract->cms_user_id = $client instanceof CmsUser ? (int)$client->id : null;
        $contract->cms_contract_type_id = $this->cms_contract_type_id ? (int)$this->cms_contract_type_id : null;
        $contract->our_contractor_id = $this->our_contractor_id ? (int)$this->our_contractor_id : null;
        $contract->contractor_id = $this->contractor_id ? (int)$this->contractor_id : null;
        $contract->status = CmsContract::STATUS_DRAFT;
        $contract->contract_date = (new \DateTimeImmutable('today', CmsContract::dayTimeZone()))->format('Y-m-d');
        $contract->worker_id = (int)\Yii::$app->user->id ?: null;
        if (\Yii::$app->has('skeeks') && \Yii::$app->skeeks->site) {
            $contract->cms_site_id = (int)\Yii::$app->skeeks->site->id;
        }
        $contract->applyTypeDefaults();

        return $contract;
    }

    /** The CRM numbers the contract itself (its kind has a template): the form shows «будет присвоен …». */
    public function isNumberedByCrm(): bool
    {
        return $this->draft()->isNumberedByCrm();
    }

    /** The next number of the kind — a hint, nothing is reserved. */
    public function nextNumber(): ?string
    {
        return $this->draft()->nextNumber();
    }

    /** @return array id => name: the requisites of the side the form may offer */
    public function contractorOptions(): array
    {
        $ids = $this->draft()->partyContractorIds();
        $options = [];
        foreach ($ids ? CmsContractor::find()->andWhere(['id' => $ids])->all() : [] as $contractor) {
            $options[(int)$contractor->id] = (string)$contractor->asShortText.($contractor->inn ? ', ИНН '.$contractor->inn : '');
        }

        return $options;
    }

    /** @return array id => name: our requisites of the site */
    public function ourOptions(): array
    {
        $query = CmsContractor::find()->andWhere(['is_our' => 1]);
        if (\Yii::$app->has('skeeks') && \Yii::$app->skeeks->site) {
            $query->andWhere(['cms_site_id' => (int)\Yii::$app->skeeks->site->id]);
        }
        $options = [];
        foreach ($query->orderBy(['id' => SORT_ASC])->all() as $contractor) {
            $options[(int)$contractor->id] = (string)$contractor->asShortText;
        }

        return $options;
    }

    /**
     * Creates the draft and, when nothing blocks it, its file.
     *
     * @return bool false — the errors are in the form
     */
    public function create(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        $contract = $this->draft();
        // The number of a contract the CRM numbers itself is given in the transaction of the save; a typed one is
        // kept as typed (and a hint the person left as it was is taken as his number).
        $contract->number = $contract->isNumberedByCrm() ? null : (trim((string)$this->number) !== '' ? trim((string)$this->number) : null);
        if (!$contract->save()) {
            foreach ($contract->getFirstErrors() as $attribute => $error) {
                $this->addError($this->hasProperty($attribute) ? $attribute : 'cms_contract_type_id', $error);
            }

            return false;
        }
        $this->contract = $contract;
        $this->generate($contract);

        return true;
    }

    /** The file from the template of the kind; a refusal is a note for the card, never an error of the creation. */
    private function generate(CmsContract $contract): void
    {
        $generator = ContractGenerator::instance();
        $user = CrmAccess::actingWorker();
        if (!CmsContractTemplate::ready() || !$generator->isOffered($contract, $user)) {
            return;
        }
        $template = CmsContractTemplate::defaultFor($contract);
        $version = $template ? $template->currentVersion : null;
        if (!$version) {
            // Several templates and none by default: the person chooses in the window of the generation.
            $this->generationNote = CmsContractTemplate::forContract($contract) ? 'Выберите шаблон и сформируйте файл договора.' : null;

            return;
        }
        try {
            $this->generated = $generator->request($contract, $version, $user);
        } catch (\yii\base\UserException $e) {
            $this->generationNote = $e->getMessage();
        } catch (\Throwable $e) {
            \Yii::error('ContractQuickForm: contract #'.(int)$contract->id.': '.$e->getMessage(), __METHOD__);
            $this->generationNote = ContractGenerator::FAILED_ERROR;
        }
    }
}
