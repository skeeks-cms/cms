<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract\template;

use skeeks\cms\contract\ContractException;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractTemplateVersion;
use yii\base\Model;

/**
 * The window «Сформировать по шаблону» of the contract card: the template
 * (the default one of the kind is chosen) and what the contract lacks.
 * validate() says everything ContractGenerator would refuse, apply() asks for
 * the file. A later API tool is meant to use the same form.
 */
class ContractGenerateForm extends Model
{
    /** @var CmsContract */
    public $contract;

    /** @var int|string|null the chosen template */
    public $template_id;

    /** @var string|null the state after apply(): ContractGenerator::STATUS_QUEUED or STATUS_DONE */
    public $result;

    /** @var CmsContractTemplate[]|null */
    private $_templates;

    public function init()
    {
        parent::init();
        if ($this->template_id === null && $this->contract && ($template = $this->defaultTemplate())) {
            $this->template_id = (int)$template->id;
        }
    }

    public function formName()
    {
        return 'ContractGenerateForm';
    }

    /** `contract` is never loaded from a request. */
    public function rules()
    {
        return [
            [['template_id'], 'filter', 'filter' => static fn($value) => $value === '' || $value === null ? null : (int)$value],
            [['template_id'], 'validateAllowed', 'skipOnEmpty' => false],
        ];
    }

    public function attributeLabels()
    {
        return ['template_id' => 'Шаблон'];
    }

    /** @return CmsContractTemplate[] the templates the file of this contract may be generated from */
    public function templates(): array
    {
        if ($this->_templates === null) {
            $this->_templates = $this->contract ? CmsContractTemplate::forContract($this->contract) : [];
        }

        return $this->_templates;
    }

    /**
     * The template offered first: the one the present file was generated from
     * (while it is still offered), then the default one of the kind.
     */
    public function defaultTemplate(): ?CmsContractTemplate
    {
        $state = ContractGenerator::instance()->state($this->contract);
        if ($state['version']) {
            foreach ($this->templates() as $template) {
                if ((int)$template->id === (int)$state['version']->cms_contract_template_id) {
                    return $template;
                }
            }
        }

        return CmsContractTemplate::defaultFor($this->contract);
    }

    /** @return array id => name with the number of the current edition */
    public function templateOptions(): array
    {
        $options = [];
        foreach ($this->templates() as $template) {
            $version = $template->currentVersion;
            $options[(int)$template->id] = $template->name.($version ? ' — редакция '.(int)$version->number : '');
        }

        return $options;
    }

    /** The current edition of the chosen template; null without a suitable choice. */
    public function version(): ?CmsContractTemplateVersion
    {
        foreach ($this->templates() as $template) {
            if ((int)$template->id === (int)$this->template_id) {
                return $template->currentVersion;
            }
        }

        return null;
    }

    /** What the contract lacks for the edition of a template (ContractGenerator::missing()). */
    public function missing(?CmsContractTemplate $template): array
    {
        return ContractGenerator::instance()->missing($this->contract, $template ? $template->currentVersion : null, \skeeks\cms\crm\CrmAccess::actingWorker());
    }

    public function validateAllowed($attribute)
    {
        $generator = ContractGenerator::instance();
        $user = \skeeks\cms\crm\CrmAccess::actingWorker();
        if ($reason = $generator->denyReason($this->contract, $user)) {
            $this->addError($attribute, $reason);

            return;
        }
        $version = $this->version();
        if (!$version) {
            $this->addError($attribute, $this->templates() ? ContractGenerator::NO_TEMPLATE_ERROR
                : (string)$generator->blockingError($this->contract, null, $user));

            return;
        }
        if ($reason = $generator->blockingError($this->contract, $version, $user)) {
            $this->addError($attribute, $reason);
        }
    }

    /** Asks for the file; a refusal of the generator becomes the error of the field. */
    public function apply(): bool
    {
        if (!$this->validate()) {
            return false;
        }
        try {
            $this->result = ContractGenerator::instance()->request($this->contract, $this->version(), \skeeks\cms\crm\CrmAccess::actingWorker());
        } catch (ContractException $e) {
            $this->addError('template_id', $e->getMessage());

            return false;
        }

        return true;
    }
}
