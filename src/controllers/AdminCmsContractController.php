<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\controllers;

use skeeks\cms\backend\actions\BackendModelAction;
use skeeks\cms\backend\actions\BackendModelUpdateAction;
use skeeks\cms\backend\actions\BackendModelViewAction;
use skeeks\cms\backend\controllers\BackendModelStandartController;
use skeeks\cms\backend\widgets\BackendEntityLink;
use skeeks\cms\backend\widgets\BackendEntityMedia;
use skeeks\cms\contract\ContractActionForm;
use skeeks\cms\contract\ContractService;
use skeeks\cms\contract\template\ContractGenerateForm;
use skeeks\cms\contract\template\ContractGenerator;
use skeeks\cms\crm\WorkerVisibilityFilter;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\models\CmsCompany;
use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractFile;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractSend;
use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractTemplateVersion;
use skeeks\cms\models\CmsContractType;
use skeeks\cms\models\CmsUser;
use skeeks\cms\models\queries\CmsContractQuery;
use skeeks\cms\queryfilters\QueryFiltersEvent;
use skeeks\cms\rbac\CmsManager;
use skeeks\cms\widgets\AjaxSelectModel;
use skeeks\cms\widgets\formInputs\attachments\AttachmentsInputWidget;
use skeeks\cms\widgets\formInputs\daterange\DaterangeInputWidget;
use skeeks\cms\widgets\formInputs\datetime\DateTimeInputWidget;
use skeeks\yii2\form\fields\BoolField;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\NumberField;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\TextareaField;
use skeeks\yii2\form\fields\WidgetField;
use yii\base\Event;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;
use yii\helpers\Json;

/**
 * «Договоры»: contracts of companies and person clients with their child
 * documents, files, marks of sending and signatures.
 *
 * The section is open to every employee; the data follow
 * CmsContractQuery::forManager() — the list, and the card with every model
 * action through ManagerScopedModel (a hidden contract is 404). The actions of
 * a record are hidden BackendModelUpdateAction windows over
 * contract\ContractActionForm and contract\ContractService.
 */
class AdminCmsContractController extends BackendModelStandartController
{
    // A card opens only a record the employee sees (forManager()), otherwise 404.
    use \skeeks\cms\controllers\traits\ManagerScopedModel;

    /** The filter of the list: «Показывать приложения и соглашения». */
    const FILTER_CHILDREN = 'with_children';

    public function init()
    {
        $this->name = 'Договоры';
        $this->modelShowAttribute = 'asText';
        $this->modelClassName = CmsContract::class;
        // Every employee: the data are limited by forManager(), not by a section permission.
        $this->permissionNames = [CmsManager::PERMISSION_ADMIN_ACCESS => 'Доступ к системе администрирования'];
        $this->generateAccessActions = false;

        $this->modelHeader = function () {
            return $this->renderPartial('@skeeks/cms/views/admin-cms-contract/_model_header', [
                'model' => $this->model,
            ]);
        };

        parent::init();
    }

    public function actions()
    {
        $can = fn(string $action) => fn() => $this->model && ContractService::instance()->can($action, $this->model);

        $actions = ArrayHelper::merge(parent::actions(), [
            'index' => [
                'emptyState' => [
                    'title' => 'Договоров пока нет',
                    'description' => 'Ведите договоры с клиентами в одном месте: файлы, отметки отправки и подписи, сроки, приложения и доп. соглашения.',
                    'icon' => 'fas fa-file-signature',
                    'action' => ['backendAction' => 'create', 'label' => 'Новый договор'],
                ],
                'noResultsState' => [
                    'title' => 'Договоры не найдены',
                    'description' => 'Измените запрос или выбранные фильтры.',
                    'icon' => 'fa fa-search',
                ],
                'filters' => $this->indexFilters(),
                'grid' => $this->indexGrid(),
            ],

            'create' => [
                'fields' => [$this, 'updateFields'],
            ],

            'view' => [
                'class' => BackendModelViewAction::class,
                'name' => 'Договор',
                'icon' => 'fas fa-file-signature',
                'priority' => 1,
                'defaultView' => '@skeeks/cms/views/admin-cms-contract/view',
            ],

            'update' => [
                'fields' => [$this, 'updateFields'],
                'priority' => 10,
                'accessCallback' => $can(ContractService::ACTION_UPDATE),
            ],

            'delete' => [
                'accessCallback' => $can(ContractService::ACTION_DELETE),
            ],
        ]);
        // Contracts are removed one by one, by their rules.
        ArrayHelper::remove($actions, 'delete-multi');

        // GET pk, file (a storage file id): a file of the contract, after the access check of the contract.
        $actions['file'] = [
            'class' => BackendModelAction::class,
            'name' => 'Файл договора',
            'isVisible' => false,
            'callback' => [$this, 'file'],
        ];

        // The actions of a record: hidden windows over ContractActionForm.
        foreach ([
            ContractService::ACTION_SENT => ['Отметить отправку', 'Отправка отмечена'],
            ContractService::ACTION_SIGN_OUR => ['Подписан нами', 'Подпись отмечена'],
            ContractService::ACTION_SIGN_PARTY => ['Подписан контрагентом', 'Подпись отмечена'],
            ContractService::ACTION_REFUSE => ['Заявлен отказ', 'Отказ отмечен'],
            ContractService::ACTION_TERMINATE => ['Расторгнуть', 'Договор расторгнут'],
            ContractService::ACTION_REOPEN => ['Вернуть в работу', 'Договор возвращён в работу'],
            ContractService::ACTION_UNREPLACE => ['Отменить замену', 'Замена отменена'],
            ContractService::ACTION_ATTACH => ['Прикрепить файл', 'Файл прикреплён'],
            ContractService::ACTION_ATTACH_SIGNED => ['Подписанный экземпляр', 'Подписанный экземпляр прикреплён'],
        ] as $id => [$name, $message]) {
            $actions[$id] = [
                'class' => BackendModelUpdateAction::class,
                'name' => $name,
                'isVisible' => false,
                'size' => BackendModelUpdateAction::SIZE_SMALL,
                'buttons' => ['save'],
                'successMessage' => $message,
                'accessCallback' => $can($id),
                'fields' => function ($action) use ($id) {
                    return $this->actionFields($id, $action->formModels['act']);
                },
                'on initFormModels' => function (Event $event) use ($id) {
                    // Only the form of the action is validated: unrelated fields of the contract cannot block it.
                    $form = new ContractActionForm(['contract' => $this->model, 'action' => $id]);
                    // «Подписан нами при отправке» is on in the window (a POST brings its own value); the form
                    // itself keeps it off, so an API call signs only when it asks to.
                    if ($id === ContractService::ACTION_SENT && $form->canSignWithSend()) {
                        $form->sign_our = 1;
                    }
                    // The ЭДО operator of our requisites (or of the latest sending) is offered by the window.
                    if (in_array($id, [ContractService::ACTION_SENT, ContractService::ACTION_SIGN_OUR, ContractService::ACTION_SIGN_PARTY], true)) {
                        $form->applyEdoDefault();
                    }
                    $event->sender->formModels = ['act' => $form];
                },
                'on beforeSave' => function (Event $event) {
                    $event->sender->isSaveFormModels = false;
                    $event->sender->formModels['act']->apply();
                },
            ];
        }

        // «Сформировать по шаблону» / «Сформировать заново» (Д2-2): the template and what the contract lacks.
        $actions['generate'] = [
            'class' => BackendModelUpdateAction::class,
            'name' => 'Сформировать по шаблону',
            'isVisible' => false,
            'size' => BackendModelUpdateAction::SIZE_SMALL,
            'buttons' => ['save'],
            // The main button says what it does (owner's decision 14.12.2026): the standard buttons have no setting
            // for the label, the form gets a buttons class of the package.
            'activeFormConfig' => [
                'buttonsClass' => \skeeks\cms\widgets\admin\ActionSubmitButtonsWidget::class,
                'buttonsConfig' => ['submitLabel' => 'Сформировать файл', 'submitTitle' => 'Сформировать файл договора по выбранному шаблону'],
            ],
            'successMessage' => 'Файл сформирован',
            'accessCallback' => fn() => $this->model && ContractGenerator::instance()->can($this->model),
            'fields' => function ($action) {
                return $this->generateFields($action->formModels['gen']);
            },
            'on initFormModels' => function (Event $event) {
                $event->sender->formModels = ['gen' => new ContractGenerateForm(['contract' => $this->model])];
            },
            'on beforeSave' => function (Event $event) {
                $event->sender->isSaveFormModels = false;
                /** @var ContractGenerateForm $form */
                $form = $event->sender->formModels['gen'];
                if (!$form->apply()) {
                    throw new \yii\base\UserException(implode(' ', $form->getFirstErrors()) ?: 'Файл не сформирован.');
                }
                $event->sender->successMessage = $form->result === ContractGenerator::STATUS_QUEUED ? 'Файл формируется…' : 'Файл сформирован';
            },
        ];
        // «Присвоить номер» (Д2-3): POST pk — a draft without a number gets the next one of its counter. No window:
        // the card and the window of the generation call it by the standard ajax request of an action.
        $actions[ContractService::ACTION_ASSIGN_NUMBER] = [
            'class' => BackendModelAction::class,
            'name' => 'Присвоить номер',
            'isVisible' => false,
            'accessCallback' => $can(ContractService::ACTION_ASSIGN_NUMBER),
            'callback' => [$this, 'assignNumber'],
        ];
        // «Сформировать PDF» (Д2-4): POST pk — the conversion alone. The right is the one of editing the contract; the
        // rest (a converter, a generated file, a sent contract) is answered in words by the service.
        $actions['pdf'] = [
            'class' => BackendModelAction::class,
            'name' => 'Сформировать PDF',
            'isVisible' => false,
            'accessCallback' => $can(ContractService::ACTION_UPDATE),
            'callback' => [$this, 'pdf'],
        ];
        // «Новый договор» of a company or a client card (Д2-3): the short form. The rights are those of `create`.
        $actions['quick'] = [
            'class' => \skeeks\cms\backend\actions\BackendModelCreateAction::class,
            'name' => 'Новый договор',
            'isVisible' => false,
            'size' => BackendModelUpdateAction::SIZE_SMALL,
            'buttons' => ['save'],
            'successMessage' => 'Договор создан',
            'fields' => function ($action) {
                return $this->quickFields($action->formModels['quick']);
            },
            'on initFormModels' => function (Event $event) {
                $form = new \skeeks\cms\contract\ContractQuickForm();
                $form->load(\Yii::$app->request->get());
                if (!\Yii::$app->request->isPost) {
                    $form->applyDefaults();
                }
                $event->sender->formModels = ['quick' => $form];
            },
            'on beforeSave' => function (Event $event) {
                $event->sender->isSaveFormModels = false;
                /** @var \skeeks\cms\contract\ContractQuickForm $form */
                $form = $event->sender->formModels['quick'];
                if (!$form->create()) {
                    throw new \yii\base\UserException(implode(' ', $form->getFirstErrors()) ?: 'Договор не создан.');
                }
                // The window goes on to the card of the new contract; when its file was not made at once, the card
                // opens the window of the generation, where the missing is corrected.
                $event->sender->afterSaveUrl = (string)\skeeks\cms\backend\helpers\BackendUrlHelper::createByParams(array_filter([
                    '/cms/admin-cms-contract/view', 'pk' => (int)$form->contract->id, 'sx-generate' => $form->generated === null && $form->generationNote !== null ? 1 : null,
                ]))->enableEmptyLayout()->url;
            },
        ];
        // GET pk: the state of the generation, asked by the card while the file is being made.
        $actions['generation-state'] = [
            'class' => BackendModelAction::class,
            'name' => 'Состояние файла',
            'isVisible' => false,
            'callback' => [$this, 'generationState'],
        ];

        // «Доступны сотруднику»: the contracts the chosen employee sees (administrator only).
        $actions['index'] = WorkerVisibilityFilter::apply($actions['index']);

        return $actions;
    }

    /**
     * The address of the protected download of a contract file (the action
     * `file`): the card, the form and the API give this one, never the
     * permanent public address of the storage.
     */
    public static function fileUrl(CmsContract $contract, int $storageFileId, bool $absolute = false): string
    {
        return \yii\helpers\Url::to(['/cms/admin-cms-contract/file', 'pk' => (int)$contract->id, 'file' => $storageFileId], $absolute);
    }

    /**
     * A file of the contract of `pk` (getModel() has checked the access to the
     * contract): it must be attached to this contract or named by one of its
     * sendings. Everything is a download; the stored type is not trusted for
     * an inline view.
     */
    public function file()
    {
        $contract = $this->model;
        $fileId = (int)\Yii::$app->request->get('file');
        $owned = $contract && $fileId > 0 && ($contract->ownsStorageFile($fileId)
                || CmsContractSend::find()->andWhere(['cms_contract_id' => (int)$contract->id, 'storage_file_id' => $fileId])->exists());
        $stored = $owned ? \skeeks\cms\models\CmsStorageFile::findOne($fileId) : null;
        $path = $stored && $stored->cluster ? (string)$stored->rootSrc : '';
        if ($path === '' || !is_readable($path)) {
            throw new \yii\web\NotFoundHttpException('Файл не найден или у вас нет к нему доступа.');
        }
        \Yii::$app->response->headers->set('X-Content-Type-Options', 'nosniff');
        \Yii::$app->response->headers->set('Cache-Control', 'private, no-store');
        // Д2-4: the preview of the card. Only a PDF the CRM itself made from the generated file is shown in the
        // browser, and only when its bytes begin as a PDF; a file a person uploaded is a download whatever it says.
        if (\Yii::$app->request->get('inline') && $this->isPreviewPdf($contract, $fileId, $path)) {
            // The page that embeds the preview is this backend: no other site may frame it, nothing in it runs.
            \Yii::$app->response->headers->set('X-Frame-Options', 'SAMEORIGIN');
            \Yii::$app->response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; object-src 'self'; frame-ancestors 'self'");

            return \Yii::$app->response->sendFile($path, (string)($stored->downloadName ?: 'contract.pdf'), ['mimeType' => 'application/pdf', 'inline' => true]);
        }

        return \Yii::$app->response->sendFile($path, (string)($stored->downloadName ?: 'file'), ['mimeType' => 'application/octet-stream']);
    }

    /** The storage file is the PDF the CRM made from the generated DOCX of this contract, and it is a PDF. */
    protected function isPreviewPdf(CmsContract $contract, int $storageFileId, string $path): bool
    {
        $pdf = \skeeks\cms\contract\template\ContractPdf::ready()
            ? CmsContractFile::find()->andWhere(['cms_contract_id' => (int)$contract->id, 'storage_file_id' => $storageFileId])->andWhere(['not', ['source_storage_file_id' => null]])->exists()
            : false;

        return $pdf && (string)@file_get_contents($path, false, null, 0, 5) === '%PDF-';
    }

    /** POST pk: «Сформировать PDF» — the conversion alone, for the generated file the contract has (Д2-4). */
    public function pdf()
    {
        $rr = new RequestResponse();
        if (!\Yii::$app->request->isPost) {
            throw new \yii\web\BadRequestHttpException('PDF формируется запросом POST.');
        }
        try {
            \skeeks\cms\contract\template\ContractPdf::instance()->request($this->model);
            $rr->success = true;
            $rr->message = 'PDF сформирован';
        } catch (\yii\base\UserException $e) {
            $rr->success = false;
            $rr->message = $e->getMessage();
        }

        return $rr;
    }

    /** The state of the generation of the file of the contract of `pk` (JSON): the card reloads when it changes. */
    /** POST pk: «Присвоить номер». The answer is the standard one of an ajax action: success and a message. */
    public function assignNumber()
    {
        $rr = new RequestResponse();
        if (!\Yii::$app->request->isPost) {
            throw new \yii\web\BadRequestHttpException('Номер присваивается запросом POST.');
        }
        try {
            $number = ContractService::instance()->assignNumber($this->model);
            $rr->success = true;
            $rr->message = 'Присвоен номер '.$number;
            $rr->data = ['number' => $number];
        } catch (\yii\base\UserException $e) {
            $rr->success = false;
            $rr->message = $e->getMessage();
        }

        return $rr;
    }

    /** The fields of the short form «Новый договор» (the action `quick`). */
    public function quickFields(\skeeks\cms\contract\ContractQuickForm $form): array
    {
        $request = \Yii::$app->request;
        $isReload = (bool)$request->post(RequestResponse::DYNAMIC_RELOAD_NOT_SUBMIT);
        $byCrm = $form->isNumberedByCrm();
        $next = $form->nextNumber();
        // The kind was changed (or the form is opened): the number shown is the hint of the chosen kind.
        if (!$byCrm && (!$request->isPost || $isReload)) {
            $form->number = $next;
        }
        $client = $form->client();
        $contractors = $form->contractorOptions();
        $ours = $form->ourOptions();
        $draft = $form->draft();
        $template = CmsContractTemplate::ready() ? CmsContractTemplate::defaultFor($draft) : null;
        $version = $template ? $template->currentVersion : null;
        $library = \skeeks\cms\contract\template\DocxTemplate::available();
        $lines = [];
        if ($byCrm) {
            $lines[] = 'Номер будет присвоен: '.Html::tag('strong', Html::encode((string)$next), ['data-sx-contract-next-number' => 1])
                .' — следующий по счётчику вида; после создания его можно исправить.';
            $lines[] = $version && $library
                ? 'Файл договора будет сформирован по шаблону «'.Html::encode($template->name).'», редакция '.(int)$version->number.'.'
                : ($library ? 'У вида несколько шаблонов: шаблон выбирается после создания, в окне «Сформировать по шаблону».'
                    : 'Файл по шаблону не формируется (на сайте нет библиотеки документов Word): прикрепите текст договора в карточке.');
        } else {
            $lines[] = 'У этого вида нет шаблона: текст договора прикрепляется в карточке.';
        }
        $type = $draft->contractType;
        $term = $draft->end_at ? 'срок — по '.CmsContract::formatDay((int)$draft->end_at) : 'бессрочный';
        $lines[] = 'Дата договора — сегодня, '.$term.($type && $type->is_auto_prolong ? ', с автопродлением' : '').'; ответственный — вы. Всё это правится в карточке.';
        $manual = (string)\skeeks\cms\backend\helpers\BackendUrlHelper::createByParams(['/cms/admin-cms-contract/create'])->enableEmptyLayout()->enableNoActions()->url;
        $typeId = Html::getInputId($form, 'cms_contract_type_id');
        $partyId = Html::getInputId($form, 'contractor_id');
        $ourId = Html::getInputId($form, 'our_contractor_id');
        $clientParams = Json::encode(array_filter(['cms_company_id' => $form->cms_company_id ? (int)$form->cms_company_id : null,
            'cms_user_id' => $form->cms_user_id ? (int)$form->cms_user_id : null]));
        $manualJson = Json::encode($manual);
        $this->view->registerJs(<<<JS
(function () {
    // «Заполнить вручную»: the full form with what is chosen here.
    $('body').off('click.sxContractQuickManual').on('click.sxContractQuickManual', '[data-sx-contract-quick-manual]', function (e) {
        e.preventDefault();
        var values = $.extend({}, {$clientParams}, {
            cms_contract_type_id: $('#{$typeId}').val() || '',
            contractor_id: $('#{$partyId}').val() || '',
            our_contractor_id: $('#{$ourId}').val() || ''
        });
        var query = $.map(values, function (value, name) { return value ? 'CmsContract[' + name + ']=' + encodeURIComponent(value) : null; }).join('&');
        var url = {$manualJson};
        window.location.href = url + (url.indexOf('?') === -1 ? '?' : '&') + query;
    });
    // After «Создать» the window goes on to the card of the new contract; the page under it is told to refresh
    // when this window closes (the standard event of a created record, without closing the window).
    $(document).off('ajaxSuccess.sxContractQuick').on('ajaxSuccess.sxContractQuick', function (e, xhr) {
        var response = xhr && xhr.responseJSON;
        if (response && response.success && response.data && response.data.type === 'create' && response.data.afterSaveUrl) {
            if (sx.Window && sx.Window.openerWidgetTriggerEvent) {
                sx.Window.openerWidgetTriggerEvent('model-create', {});
            }
            window.location.href = response.data.afterSaveUrl;
        }
    });
})();
JS
        );

        return array_filter([
            ['class' => HtmlBlock::class, 'content' => Html::activeHiddenInput($form, 'cms_company_id').Html::activeHiddenInput($form, 'cms_user_id')
                .Html::tag('div', Html::tag('p', $client
                    ? 'Договор с клиентом: '.Html::tag('strong', Html::encode((string)$client->asText))
                    : Html::tag('span', 'Клиент не найден или недоступен: откройте форму из карточки компании или клиента.', ['class' => 'sx-text--danger'])),
                    ['class' => 'col-12'])],
            'quick.cms_contract_type_id' => ['class' => SelectField::class, 'allowNull' => false, 'items' => CmsContractType::options(),
                'elementOptions' => ['data' => ['form-reload' => 'true']]],
            'quick.contractor_id' => $contractors ? ['class' => SelectField::class, 'items' => $contractors] : [
                'class' => HtmlBlock::class,
                'content' => Html::tag('div', Html::tag('p', 'У клиента нет реквизитов: договор будет создан без них, добавить можно в карточке клиента.',
                    ['class' => 'sx-collection-cell__secondary']), ['class' => 'col-12']),
            ],
            'quick.our_contractor_id' => $ours ? ['class' => SelectField::class, 'items' => $ours, 'elementOptions' => ['data' => ['form-reload' => 'true']]] : null,
            'quick.number' => $byCrm ? null : [
                'elementOptions' => ['placeholder' => 'Без номера'],
                'hint' => $next !== null ? 'Подставлен следующий номер этого вида; его можно исправить или стереть.' : null,
            ],
            ['class' => HtmlBlock::class, 'content' => Html::tag('div',
                Html::tag('ul', implode('', array_map(static fn($line) => Html::tag('li', $line), $lines)), ['class' => 'sx-contract-quick__notes'])
                .Html::tag('p', Html::a('Заполнить вручную', $manual, ['data-sx-contract-quick-manual' => 1, 'data-pjax' => 0])
                    .Html::tag('span', ' — полная форма договора: срок, предмет, файлы, уже подписанный договор.', ['class' => 'sx-collection-cell__secondary'])),
                ['class' => 'col-12', 'data-sx-contract-quick' => $byCrm ? 'auto' : 'manual'])],
        ]);
    }

    public function generationState()
    {
        \Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $state = ContractGenerator::instance()->state($this->model);

        return ['status' => $state['status'], 'stale' => $state['stale']];
    }

    /** The address of the download of the file of a template edition (the action `template-file`). */
    public static function templateFileUrl(CmsContractTemplateVersion $version, bool $absolute = false): string
    {
        return \yii\helpers\Url::to(['/cms/admin-cms-contract/template-file', 'version' => (int)$version->id], $absolute);
    }

    /**
     * GET version: the DOCX of an edition of a contract template. The file of
     * a template is not a file of a contract and is not given by the generic
     * download of the storage: here it is given to who may create contracts
     * of its kind — an employee of the section on the site of the template
     * (an active template of an active kind), and to who manages templates.
     */
    public function actionTemplateFile()
    {
        $version = CmsContractTemplate::ready() ? CmsContractTemplateVersion::findOne((int)\Yii::$app->request->get('version')) : null;
        $template = $version ? $version->template : null;
        $site = \Yii::$app->skeeks->site;
        $allowed = $template && $site && (int)$template->cms_site_id === (int)$site->id
            && (CmsContractTemplate::canManage() || ($template->is_active && $template->contractType && $template->contractType->is_active));
        $path = $allowed ? $version->getFilePath() : '';
        if ($path === '') {
            throw new \yii\web\NotFoundHttpException('Файл не найден или у вас нет к нему доступа.');
        }
        \Yii::$app->response->headers->set('X-Content-Type-Options', 'nosniff');
        \Yii::$app->response->headers->set('Cache-Control', 'private, no-store');

        return \Yii::$app->response->sendFile($path, $version->getDownloadName(), ['mimeType' => 'application/octet-stream']);
    }

    /**
     * Where «Исправить» of a line of «чего не хватает» leads and whether the acting employee may open it — by
     * the rules of the target itself (the access of its controller and of its action).
     *
     * @return array [route|null, allowed, whom to ask when it is not allowed]
     */
    protected function generateFixTarget(string $target, int $id, CmsContract $contract): array
    {
        $user = \Yii::$app->user;
        switch ($target) {
            case ContractGenerator::TARGET_CONTRACT:
                // The window itself is open only to who may edit the contract.
                return [['/cms/admin-cms-contract/update', 'pk' => (int)$contract->id], true, ''];
            case ContractGenerator::TARGET_CONTRACTOR:
                return [$id ? ['/cms/admin-cms-contractor/update', 'pk' => $id] : null,
                    $id && $user->can('cms/admin-company') && \skeeks\cms\crm\CrmAccess::instance()->canEditContractor((int)$user->id, $id),
                    'исправит ответственный за клиента или администратор'];
            case ContractGenerator::TARGET_OUR_CONTRACTOR:
                return [$id ? ['/cms/admin-cms-contractor-our/update', 'pk' => $id] : null,
                    $id && $user->can(CmsManager::PERMISSION_ROLE_ADMIN_ACCESS), 'наши реквизиты исправит администратор'];
            case ContractGenerator::TARGET_TEMPLATES:
                // A known template — its card (the editions are uploaded there); otherwise the list of the section.
                return [$id ? ['/cms/admin-cms-contract-template/view', 'pk' => $id] : ['/cms/admin-cms-contract-template/index'],
                    CmsContractTemplate::canManage(), 'шаблоны ведёт сотрудник с правом «Шаблоны договоров»'];
        }

        return [null, false, ''];
    }

    /** The fields of the window «Сформировать по шаблону»: the template and what the contract lacks for each one. */
    public function generateFields(ContractGenerateForm $form): array
    {
        $contract = $form->contract;
        $templates = $form->templates();
        $generator = ContractGenerator::instance();
        $selectId = Html::getInputId($form, 'template_id');
        // «Исправить» opens the standard action window of the backend (a drawer over this one) right on the form
        // of the target (owner's remark, step Д2-2б); after a save there the list is asked again (the script below).
        // The link is given only to who may open the target; otherwise the line says whom to ask.
        $link = function (array $item) use ($contract): string {
            $target = (string)($item['target'] ?? '');
            $id = (int)($item['id'] ?? 0);
            [$route, $allowed, $whom] = $this->generateFixTarget($target, $id, $contract);
            if (!empty($item['url'])) {
                // A remark of the provider of the kind with its own address: the provider answers for the access.
                $url = $windowUrl = (string)$item['url'];
            } elseif ($route && $allowed) {
                $url = \yii\helpers\Url::to($route);
                $helper = \skeeks\cms\backend\helpers\BackendUrlHelper::createByParams($route)->enableEmptyLayout();
                // A form is shown without the tabs of its record; a section (the templates) keeps its own buttons.
                $windowUrl = (string)($target === ContractGenerator::TARGET_TEMPLATES ? $helper : $helper->enableNoActions()->enableNoModelActions())->url;
                // The window opens at the input to correct (helpers\FormFieldAnchor: the form shows the input its address names).
                if ($target !== ContractGenerator::TARGET_TEMPLATES) {
                    // An additional field of the kind (Д2-3а) names the id of its input itself.
                    $windowUrl .= !empty($item['anchor']) && preg_match('/^#[a-z0-9_-]+$/i', (string)$item['anchor']) ? $item['anchor']
                        : \skeeks\cms\helpers\FormFieldAnchor::anchor($target === ContractGenerator::TARGET_CONTRACT ? $contract : new CmsContractor(), $item['field'] ?? null);
                }
            } else {
                return $route && $whom !== '' ? ' '.Html::tag('span', '— '.$whom, ['class' => 'sx-contract-muted', 'data-sx-generate-fix-none' => $target]) : '';
            }

            $fix = ' '.Html::a('Исправить', $url, ['data-sx-generate-fix' => $windowUrl, 'data-sx-generate-fix-target' => $target ?: 'provider', 'data-pjax' => 0]);
            // Д2-3: the number is given by the counter in one click — «Исправить» stays for a number of one's own.
            if ($target === ContractGenerator::TARGET_CONTRACT && ($item['field'] ?? null) === 'number'
                && ContractService::instance()->can(ContractService::ACTION_ASSIGN_NUMBER, $contract)) {
                $next = $contract->nextNumber();
                $fix = ' '.Html::a('Присвоить номер'.($next !== null ? ' '.Html::encode($next) : ''), '#', ['data-sx-generate-assign' => \yii\helpers\Url::to(
                    ['/cms/admin-cms-contract/'.ContractService::ACTION_ASSIGN_NUMBER, 'pk' => (int)$contract->id]), 'data-pjax' => 0]).' или'.$fix;
            }

            return $fix;
        };
        $list = static function (array $items) use ($link): string {
            if (!$items) {
                return Html::tag('p', '<i class="fas fa-check" aria-hidden="true"></i> Всё заполнено: файл можно формировать.', ['class' => 'sx-contract-generate__ok']);
            }
            $rows = '';
            foreach ($items as $item) {
                $rows .= Html::tag('li',
                    Html::tag('span', $item['blocking'] ? 'нужно' : 'желательно', ['class' => 'sx-status '.($item['blocking'] ? 'sx-status--danger' : 'sx-status--warning')])
                    .' '.Html::encode($item['text']).$link($item),
                    ['data-sx-missing' => $item['blocking'] ? 'blocking' : 'warning']);
            }

            return Html::tag('ul', $rows, ['class' => 'sx-contract-generate__list']);
        };
        $this->view->registerCss(<<<CSS
.sx-backend-form > .error-summary ~ .error-summary { display: none !important; }
.sx-contract-generate__list { margin: 0; padding: 0; list-style: none; display: grid; gap: 8px; }
.sx-contract-generate__list a { text-decoration: underline; white-space: nowrap; }
.sx-contract-generate__list .sx-contract-muted { color: var(--sx-color-text-muted, #6b7280); }
[data-sx-generate-check][aria-busy="true"] { opacity: .6; }
.sx-contract-generate__ok { margin: 0; color: var(--sx-color-success-on-soft, var(--sx-color-text)); }
CSS
        );
        // The standard action window (sx.classes.backend.widgets.Action): this window is a custom view of a hidden action.
        \skeeks\cms\backend\widgets\assets\ControllerActionsWidgetAsset::register($this->view);
        $this->view->registerJs(<<<JS
(function () {
    var toggle = function () {
        var id = String($('#{$selectId}').val() || '');
        $('[data-sx-generate-missing]').each(function () { $(this).prop('hidden', String($(this).data('sx-generate-missing')) !== id); });
    };
    $('body').off('change.sxContractGenerate').on('change.sxContractGenerate', '#{$selectId}', toggle);
    toggle();
    // The templates offered: when a correction changed them, the whole window is read again.
    var offered = function (root) {
        return root.find('#{$selectId} option').map(function () { return String($(this).val()); }).get().join(',');
    };
    // After a save in the window of «Исправить» the list is asked again by the address of this very window: the same
    // action, the same rights, no other place of output. The chosen template stays.
    var refresh = function () {
        var box = $('[data-sx-generate-check]');
        box.attr('aria-busy', 'true');
        $.get(window.location.href).done(function (html) {
            var page = $('<div>').append($.parseHTML(String(html)));
            var fresh = page.find('[data-sx-generate-check]');
            if (!fresh.length || offered(page) !== offered($(document))) {
                window.location.reload();
                return;
            }
            box.html(fresh.html());
            toggle();
        }).always(function () { box.removeAttr('aria-busy'); });
    };
    $('body').off('click.sxContractGenerateFix').on('click.sxContractGenerateFix', '[data-sx-generate-fix]', function (e) {
        // A click with a modifier is the choice of the person: the ordinary address of the link.
        if (e.ctrlKey || e.metaKey || e.shiftKey || e.which === 2 || typeof sx.classes.backend.widgets.Action !== 'function') {
            return;
        }
        e.preventDefault();
        // `updateSuccessCallback` — the standard answer of the action to «something was saved there», called when
        // its window closes. A form that stays open after «Сохранить» tells about the save at once (`model-update`):
        // the list is asked then too, so it is already right when the person looks back.
        var action = new sx.classes.backend.widgets.Action({isOpenNewWindow: true, url: String($(this).data('sx-generate-fix')), updateSuccessCallback: refresh});
        action.getWindow().on('model-update', refresh);
        action.getWindow().on('model-create', refresh);
        action.go();
    });
    // «Присвоить номер»: the standard ajax request of an action; the list is asked again after it.
    $('body').off('click.sxContractGenerateAssign').on('click.sxContractGenerateAssign', '[data-sx-generate-assign]', function (e) {
        e.preventDefault();
        new sx.classes.backend.widgets.Action({url: String($(this).data('sx-generate-assign')), request: 'ajax', method: 'post', updateSuccessCallback: refresh}).go();
    });
})();
JS
        );
        $blocks = '';
        if (!$templates) {
            $blocks = Html::tag('div', $list($form->missing(null)), ['data-sx-generate-missing' => '']);
        }
        foreach ($templates as $template) {
            $blocks .= Html::tag('div', $list($form->missing($template)), ['data-sx-generate-missing' => (int)$template->id, 'hidden' => (int)$template->id !== (int)$form->template_id]);
        }
        $regenerate = (bool)$generator->generatedFiles($contract);
        $word = $contract->parent_id ? 'документа' : 'договора';

        return array_filter([
            [
                'class' => HtmlBlock::class,
                'content' => Html::tag('div', Html::tag('p', Html::encode($regenerate
                    ? 'Файл '.$word.' будет сформирован заново: прежний сформированный файл заменится новым. Файлы, прикреплённые вручную, не затрагиваются.'
                    : 'CRM подставит в шаблон стороны, реквизиты и данные '.$word.' и прикрепит готовый файл Word к '.($contract->parent_id ? 'документу' : 'договору').'.')),
                    ['class' => 'col-12']),
            ],
            'gen.template_id' => $templates ? ['class' => SelectField::class, 'items' => $form->templateOptions(), 'allowNull' => false] : null,
            [
                'class' => HtmlBlock::class,
                'content' => Html::tag('div',
                    Html::tag('label', 'Чего не хватает', ['class' => 'control-label']).$blocks,
                    ['class' => 'col-12 form-group', 'data-sx-generate-check' => 1]),
            ],
        ]);
    }

    /**
     * The tab «Договоры» of a company or a client card (a related grid of this
     * section, in its `on gridInit`): the button «Новый договор» of the card
     * block, main contracts only, no filters and saved views.
     *
     * @param \skeeks\cms\backend\actions\BackendGridModelRelatedAction $action
     * @param CmsCompany|\skeeks\cms\models\User $record the card record
     */
    public static function cardTab($action, $record): void
    {
        \skeeks\cms\crm\CrmCardTabs::createOver($action, $record, 'contract', 'Новый договор');
        $index = $action->relatedIndexAction;
        $index->backendShowings = false;
        $index->filters = false;
        $init = $index->grid['on init'] ?? null;
        $index->grid['on init'] = static function ($e) use ($init) {
            if ($init) {
                $init($e);
            }
            $e->sender->dataProvider->query->main();
        };
        $index->grid['visibleColumns'] = array_values(array_diff((array)$index->grid['visibleColumns'], ['client', 'checkbox']));
    }

    // ------------------------------------------------------------------ list

    protected function indexFilters(): array
    {
        $table = CmsContract::tableName();
        $select = static function (string $label, array $items, callable $apply): array {
            return [
                'class' => SelectField::class,
                'label' => $label,
                'items' => $items,
                'on apply' => static function (QueryFiltersEvent $e) use ($apply) {
                    if ($e->field->value !== null && $e->field->value !== '' && $e->field->value !== []) {
                        $apply($e->dataProvider->query, $e->field->value);
                    }
                },
            ];
        };
        $client = static function (string $label, string $attribute, string $modelClass): array {
            return [
                'class' => WidgetField::class,
                'label' => $label,
                'widgetClass' => AjaxSelectModel::class,
                'widgetConfig' => [
                    'modelClass' => $modelClass,
                    'searchQuery' => static function ($word = '') use ($modelClass) {
                        $query = $modelClass::find()->forManager();
                        if ($word) {
                            $query->search($word);
                        }

                        return $query;
                    },
                ],
                'on apply' => static function (QueryFiltersEvent $e) use ($attribute) {
                    if ((int)$e->field->value > 0) {
                        $e->dataProvider->query->andWhere([CmsContract::tableName().'.'.$attribute => (int)$e->field->value]);
                    }
                },
            ];
        };

        return [
            // Appendices and agreements are hidden unless asked for; the rule holds for a view saved without the field too.
            'on apply' => function (QueryFiltersEvent $e) {
                $model = $e->widget ? $e->widget->filtersModel : null;
                if (!$model || !$model->{self::FILTER_CHILDREN}) {
                    $e->dataProvider->query->main();
                }
            },
            'visibleFilters' => ['q', 'state', 'cms_contract_type_id', 'sign', 'control', 'send_method', 'company', 'client', 'worker', 'end', 'our_contractor', self::FILTER_CHILDREN],
            'filtersModel' => [
                'rules' => [
                    [['q', 'state', 'cms_contract_type_id', 'sign', 'control', 'send_method', 'company', 'client', 'worker', 'end', 'our_contractor', self::FILTER_CHILDREN], 'safe'],
                ],
                'attributeDefines' => ['q', 'state', 'cms_contract_type_id', 'sign', 'control', 'send_method', 'company', 'client', 'worker', 'end', 'our_contractor', self::FILTER_CHILDREN],
                'fields' => [
                    'q' => [
                        'label' => 'Поиск',
                        'elementOptions' => ['placeholder' => 'Номер, сторона или ИНН'],
                        'on apply' => static function (QueryFiltersEvent $e) {
                            if ($e->field->value) {
                                $e->dataProvider->query->search($e->field->value);
                            }
                        },
                    ],
                    'state' => $select('Состояние', CmsContract::states(), static fn($query, $value) => $query->state((string)$value)),
                    'cms_contract_type_id' => $select('Вид договора', CmsContractType::ready() ? CmsContractType::options() : [],
                        static fn($query, $value) => $query->andWhere([$table.'.cms_contract_type_id' => (int)$value])),
                    'sign' => $select('Подпись', CmsContract::signStates(), static fn($query, $value) => $query->signed((string)$value)),
                    'control' => $select('Контроль', CmsContractQuery::controls(), static fn($query, $value) => $query->control((string)$value)),
                    'send_method' => $select('Способ отправки', CmsContractSend::methods(),
                        static fn($query, $value) => $query->andWhere([$table.'.send_method' => (string)$value])),
                    'company' => $client('Компания', 'cms_company_id', CmsCompany::class),
                    'client' => $client('Клиент', 'cms_user_id', CmsUser::class),
                    'worker' => $select('Ответственный', ArrayHelper::map(CmsUser::find()->isWorker()->andWhere([CmsUser::tableName().'.is_active' => 1])->all(), 'id', 'asText'),
                        static fn($query, $value) => $query->andWhere([$table.'.worker_id' => (int)$value])),
                    'end' => [
                        'class' => WidgetField::class,
                        'label' => 'Срок окончания',
                        'widgetClass' => DaterangeInputWidget::class,
                        'widgetConfig' => ['options' => ['placeholder' => 'Диапазон дат']],
                        'on apply' => static function (QueryFiltersEvent $e) use ($table) {
                            if ($e->field->value && ($range = DaterangeInputWidget::parseRange($e->field->value))) {
                                $e->dataProvider->query->andWhere(['between', $table.'.end_at', (int)$range[0], (int)$range[1]]);
                            }
                        },
                    ],
                    'our_contractor' => $select('Наш контрагент', $this->ourContractorOptions(),
                        static fn($query, $value) => $query->andWhere([$table.'.our_contractor_id' => (int)$value])),
                    self::FILTER_CHILDREN => [
                        'class' => BoolField::class,
                        'label' => 'Показывать приложения и соглашения',
                    ],
                ],
            ],
        ];
    }

    protected function indexGrid(): array
    {
        $muted = static fn(string $text) => Html::tag('span', Html::encode($text), ['class' => 'sx-collection-cell__secondary']);
        $date = static fn($time) => CmsContract::formatDay((int)$time);

        return [
            'on init' => function (Event $e) {
                /** @var CmsContractQuery $query */
                $query = $e->sender->dataProvider->query;
                $query->forManager()->cmsSite();
                $query->with(['company', 'user', 'worker', 'contractType', 'contractor']);
            },
            'rowOptions' => static function (CmsContract $model) {
                $state = $model->state;
                if ($state === CmsContract::STATE_EXPIRED) {
                    return ['class' => 'sx-collection-item--danger'];
                }
                if ($state === CmsContract::STATE_REPLACED) {
                    return ['class' => 'sx-collection-item--disabled'];
                }
                if ($state === CmsContract::STATE_REFUSAL) {
                    return ['class' => 'sx-collection-item--warning'];
                }

                return [];
            },
            'defaultOrder' => ['id' => SORT_DESC],
            'visibleColumns' => ['checkbox', 'actions', 'number', 'client', 'state', 'sign', 'sent', 'term', 'deals', 'worker_id'],
            'columns' => [
                'number' => [
                    'label' => 'Договор',
                    'attribute' => 'number',
                    'format' => 'raw',
                    'value' => static function (CmsContract $model) {
                        $link = BackendEntityLink::widget([
                            'controllerId' => '/cms/admin-cms-contract',
                            'modelId' => $model->id,
                            'label' => $model->asText,
                            'options' => ['class' => 'sx-collection-cell__primary', 'aria-label' => (string)$model->asText],
                        ]);
                        // The contract of a child document is named only to an employee who sees it.
                        $kind = $model->parent_id
                            ? (($parent = $model->visibleParent()) ? 'к: '.$parent->asText : 'к договору, недоступному вам')
                            : ($model->contractType ? $model->contractType->name : '');
                        $media = BackendEntityLink::widget([
                            'controllerId' => '/cms/admin-cms-contract',
                            'modelId' => $model->id,
                            'content' => BackendEntityMedia::widget([
                                'image' => $model->company ? $model->company->cmsImage : null,
                                'icon' => 'file',
                            ]),
                            'options' => ['class' => 'sx-preview-card__media-link', 'aria-label' => (string)$model->asText],
                        ]);

                        return Html::tag('div',
                            Html::tag('div', $media, ['class' => 'sx-preview-card__media'])
                            .Html::tag('div',
                                ($kind !== '' ? Html::tag('small', Html::encode($kind), ['class' => 'sx-collection-cell__subtle']) : '').$link,
                                ['class' => 'sx-preview-card__content sx-collection-cell sx-collection-cell--stack']),
                            ['class' => 'sx-preview-card']
                        );
                    },
                ],
                'cms_contract_type_id' => [
                    'label' => 'Вид',
                    'value' => static fn(CmsContract $model) => $model->contractType ? $model->contractType->name : '',
                ],
                'client' => [
                    'label' => 'Сторона',
                    'format' => 'raw',
                    'value' => static function (CmsContract $model) use ($muted) {
                        $lines = [];
                        if ($model->company) {
                            $lines[] = BackendEntityLink::widget([
                                'controllerId' => '/cms/admin-cms-company',
                                'modelId' => $model->company->id,
                                'content' => '<i class="fas fa-users"></i> '.Html::encode($model->company->asText),
                                'options' => ['class' => 'sx-preview-card__related', 'aria-label' => (string)$model->company->asText],
                            ]);
                        } elseif ($model->user) {
                            $lines[] = BackendEntityLink::widget([
                                'controllerId' => '/cms/admin-user',
                                'modelId' => $model->user->id,
                                'content' => '<i class="fas fa-user"></i> '.Html::encode($model->user->asText),
                                'options' => ['class' => 'sx-preview-card__related', 'aria-label' => (string)$model->user->asText],
                            ]);
                        }
                        $party = $model->partyRequisites;
                        if (!empty($party['name'])) {
                            $lines[] = $muted($party['name'].(!empty($party['inn']) ? ', ИНН '.$party['inn'] : ''));
                        }

                        return Html::tag('div', implode('', $lines), ['class' => 'sx-collection-cell sx-collection-cell--stack']);
                    },
                ],
                'state' => [
                    'label' => 'Состояние',
                    'format' => 'raw',
                    'value' => static function (CmsContract $model) {
                        $state = $model->state;
                        $tone = CmsContract::stateTone($state);

                        return Html::tag('span', Html::encode(CmsContract::stateName($state)), ['class' => trim('sx-status '.($tone ? 'sx-status--'.$tone : ''))]);
                    },
                ],
                'sign' => [
                    'label' => 'Подпись',
                    'format' => 'raw',
                    'value' => static function (CmsContract $model) use ($muted, $date) {
                        $mark = static fn(string $who, $at) => $at
                            ? Html::tag('span', '<i class="fas fa-check sx-text--success" aria-hidden="true"></i> '.Html::encode($who.' '.$date($at)))
                            : $muted($who.' — нет');

                        return Html::tag('div', $mark('Мы', $model->signed_our_at).$mark('Контрагент', $model->signed_party_at),
                            ['class' => 'sx-collection-cell sx-collection-cell--stack']);
                    },
                ],
                'sent' => [
                    'label' => 'Отправка',
                    'attribute' => 'sent_at',
                    'format' => 'raw',
                    'value' => static function (CmsContract $model) use ($muted, $date) {
                        if (!$model->sent_at) {
                            return $muted('Не отправлен');
                        }

                        return Html::tag('div',
                            Html::tag('span', Html::encode($date($model->sent_at)))
                            .$muted((string)(CmsContractSend::methodShortNames()[$model->send_method] ?? $model->send_method)),
                            ['class' => 'sx-collection-cell sx-collection-cell--stack']);
                    },
                ],
                'term' => [
                    'label' => 'Срок',
                    'attribute' => 'end_at',
                    'format' => 'raw',
                    'value' => static function (CmsContract $model) use ($muted, $date) {
                        if ($model->parent_id) {
                            return '';
                        }
                        $lastDay = $model->lastDay;
                        if (!$lastDay) {
                            return $muted($model->start_at ? 'с '.$date($model->start_at).', бессрочно' : 'Бессрочно');
                        }
                        $lines = Html::tag('span', Html::encode('по '.$date($lastDay)));
                        if ($model->is_auto_prolong && $model->status === CmsContract::STATUS_ACTIVE) {
                            $lines .= $muted('автопродление');
                        }

                        return Html::tag('div', $lines, ['class' => 'sx-collection-cell sx-collection-cell--stack']);
                    },
                ],
                'worker_id' => [
                    'label' => 'Ответственный',
                    'value' => static fn(CmsContract $model) => $model->worker ? $model->worker->shortDisplayName : '',
                ],
                // The number of services under the contract (Д1-2); the column is counted only when shown.
                'deals' => [
                    'label' => 'Услуги',
                    'attribute' => 'countDeals',
                    'format' => 'raw',
                    'value' => static function (CmsContract $model) use ($muted) {
                        $count = (int)($model->raw_row['countDeals'] ?? 0);

                        return $count ? Html::tag('span', Html::encode($count.' шт.'), ['class' => 'sx-collection-cell sx-collection-cell--metric']) : $muted('нет');
                    },
                    'beforeCreateCallback' => static function ($gridView) {
                        if (!\skeeks\cms\models\CmsDeal::hasContractColumn()) {
                            return;
                        }
                        $query = $gridView->dataProvider->query;
                        if ($query->select === null) {
                            $query->select([CmsContract::tableName().'.*']);
                        }
                        $query->addSelect(['countDeals' => \skeeks\cms\models\CmsDeal::find()->select(['count(*)'])
                            ->andWhere(['cms_contract_id' => new \yii\db\Expression(CmsContract::tableName().'.id')])]);
                        $gridView->sortAttributes['countDeals'] = [
                            'asc' => ['countDeals' => SORT_ASC],
                            'desc' => ['countDeals' => SORT_DESC],
                            'label' => '',
                            'default' => SORT_DESC,
                        ];
                    },
                ],
            ],
        ];
    }

    // ------------------------------------------------------------------ form

    /** @return array id => name of our contractors of the site */
    protected function ourContractorOptions(): array
    {
        $options = [];
        foreach (CmsContractor::find()->our()->cmsSite()->orderBy(['name' => SORT_ASC])->all() as $contractor) {
            $options[(int)$contractor->id] = $contractor->asShortText;
        }

        return $options;
    }

    public function updateFields($action)
    {
        /** @var CmsContract $model */
        $model = $action->model;
        $request = \Yii::$app->request;
        // A link «Исправить» opens the form at the input to correct (`#cmscontract-number`).
        \skeeks\cms\helpers\FormFieldAnchor::register($this->view);
        $isReload = (bool)$request->post(RequestResponse::DYNAMIC_RELOAD_NOT_SUBMIT);
        if ($model->isNewRecord) {
            $model->load($request->get());
            // A child document: the side and the kind are those of its contract.
            if ($model->parent_id && ($parent = CmsContract::find()->forManager()->andWhere([CmsContract::tableName().'.id' => (int)$model->parent_id])->one())) {
                foreach (['cms_company_id', 'cms_user_id', 'our_contractor_id', 'contractor_id', 'cms_contract_type_id'] as $attribute) {
                    $model->{$attribute} = $parent->{$attribute};
                }
            } elseif ($model->parent_id) {
                $model->parent_id = null;
            }
            // A client given in the address or in the request but hidden from the employee is not carried by the
            // form — on a dynamic POST reload too (В10): the fields below are built from this client.
            if (!$model->parent_id) {
                if ($model->cms_company_id && !CmsCompany::find()->forManager()->andWhere([CmsCompany::tableName().'.id' => (int)$model->cms_company_id])->exists()) {
                    $model->cms_company_id = null;
                }
                if ($model->cms_user_id && !CmsUser::find()->forManager()->andWhere([CmsUser::tableName().'.id' => (int)$model->cms_user_id])->exists()) {
                    $model->cms_user_id = null;
                }
            }
            if (!$request->isPost) {
                if (!$model->cms_contract_type_id && ($types = CmsContractType::options())) {
                    $model->cms_contract_type_id = (int)array_key_first($types);
                }
                if (!$model->our_contractor_id) {
                    $model->our_contractor_id = CmsContract::defaultOurContractorId();
                }
                if (!$model->parent_id) {
                    $model->applyTypeDefaults();
                }
                if (!$model->contract_date) {
                    $model->contract_date = (new \DateTimeImmutable('today', CmsContract::dayTimeZone()))->format('Y-m-d');
                }
                if (!$model->worker_id) {
                    $model->worker_id = (int)\Yii::$app->user->id;
                }
            } elseif ($isReload && !$model->parent_id && $request->post('sx-contract-type-changed')) {
                // The kind was changed in the form: its term and prolongation replace the shown ones.
                $model->applyTypeDefaults();
            }
        }

        $dateField = static fn(array $config = []) => [
            'class' => WidgetField::class,
            'widgetClass' => DateTimeInputWidget::class,
            'widgetConfig' => ['type' => DateTimeInputWidget::TYPE_DATE] + $config,
        ];
        $reload = ['data' => ['form-reload' => 'true']];
        $isChild = (bool)$model->parent_id;
        // The only requisites of the chosen side are shown chosen (the model puts them on save as well).
        $partyIds = $isChild ? [] : $model->partyContractorIds();
        if (!$isChild && !$model->contractor_id && count($partyIds) === 1 && (!$request->isPost || $isReload)) {
            $model->contractor_id = $partyIds[0];
        }
        $statusField = $model->isNewRecord ? [
            'class' => SelectField::class,
            'allowNull' => false,
            'items' => [
                CmsContract::STATUS_DRAFT => 'Черновик — ещё не подписан',
                CmsContract::STATUS_ACTIVE => $isChild ? 'Действует — уже подписан обеими сторонами' : 'Действует — уже подписанный договор',
            ],
            'hint' => ($isChild
                ? 'Уже подписанный документ можно внести сразу действующим.'
                : 'Старый договор, который уже действует, можно внести сразу действующим.')
                .' Для этого прикрепите ниже подписанный экземпляр или скан: файл такого договора сохранится как подписанный экземпляр.',
        ] : null;

        // The number is typed by hand: the last one of the kind is a hint, a repeated one is a warning.
        $numberHints = [];
        $numberPlaceholder = null;
        // A new record gets its site by a rule at the save: the hints (the templates of the kind) need it now.
        if ($model->isNewRecord && !$model->cms_site_id && \Yii::$app->skeeks->site) {
            $model->cms_site_id = (int)\Yii::$app->skeeks->site->id;
        }
        // Д2-3: the next number of the counter (of the parent — for a child document) is a hint, nothing is
        // reserved. A new contract made from a template gets it by itself when the field is left empty.
        $nextNumber = $model->status === CmsContract::STATUS_DRAFT || $model->isNewRecord ? $model->nextNumber() : null;
        if ($nextNumber !== null && trim((string)$model->number) === '') {
            if ($model->isNewRecord && $model->isNumberedByCrm()) {
                $numberPlaceholder = 'Будет присвоен: '.$nextNumber;
                $numberHints[] = 'Оставьте пустым — CRM присвоит следующий номер: '.Html::tag('strong', Html::encode($nextNumber), ['data-sx-contract-next-number' => 1])
                    .'. Свой номер можно вписать сразу или исправить позже, пока '.($isChild ? 'документ' : 'договор').' — черновик.';
            } else {
                $numberHints[] = 'Следующий номер: '.Html::tag('strong', Html::encode($nextNumber), ['data-sx-contract-next-number' => 1])
                    .' '.Html::a('подставить', '#', ['data-sx-contract-number-fill' => $nextNumber, 'data-pjax' => 0]);
            }
        }
        if (!$isChild) {
            if ($nextNumber === null && ($last = $model->lastNumberOfType()) !== null) {
                $numberHints[] = 'Последний номер этого вида: '.Html::encode($last);
            }
            if ($model->hasNumberDuplicate()) {
                $numberHints[] = Html::tag('span', 'Такой номер уже есть у другого договора этого вида.', ['class' => 'sx-text--danger']);
            }
        }
        $numberInputId = Html::getInputId($model, 'number');
        $this->view->registerJs(<<<JS
$('body').off('click.sxContractNumberFill').on('click.sxContractNumberFill', '[data-sx-contract-number-fill]', function (e) {
    e.preventDefault();
    $('#{$numberInputId}').val(String($(this).data('sx-contract-number-fill'))).trigger('change').focus();
});
JS
        );

        $main = [
            'cms_contract_type_id' => $isChild ? null : [
                'class' => SelectField::class,
                'allowNull' => false,
                'items' => CmsContractType::options($model->cms_contract_type_id ? (int)$model->cms_contract_type_id : null),
                'elementOptions' => $model->isNewRecord ? ['data' => ['form-reload' => 'true', 'sx-contract-type' => 'true']] : [],
            ],
            'child_kind' => $isChild ? [
                'class' => SelectField::class,
                'allowNull' => false,
                'items' => CmsContract::childKinds(),
                'elementOptions' => $model->isNewRecord ? $reload : ['disabled' => true],
            ] : null,
            'number' => ['hint' => $numberHints ? implode('<br>', $numberHints) : null]
                + ($numberPlaceholder !== null ? ['elementOptions' => ['placeholder' => $numberPlaceholder]] : []),
            'contract_date' => $dateField(['saveFormat' => 'php:Y-m-d']),
            'subject' => ['class' => TextareaField::class, 'elementOptions' => ['rows' => 3]],
            'status' => $statusField,
        ];

        $result = [];
        if ($isChild) {
            // The contract of the document is named only to an employee who sees it.
            $parent = $model->visibleParent();
            $result[] = [
                'class' => HtmlBlock::class,
                'content' => Html::tag('div',
                    Html::tag('p', ($parent ? 'К договору: '.Html::tag('strong', Html::encode($parent->asText)).'.' : 'К основному договору (он вам недоступен).')
                        .' Сторона и контрагенты — как в основном договоре.'),
                    ['class' => 'col-12'])
                    // Only a new document names its contract in the form (it was opened from the card of that
                    // contract, by an employee who sees it). A stored document never moves to another contract, so
                    // its form does not carry the id: an employee who does not see the contract would read it in
                    // the page (Б5).
                    .($model->isNewRecord ? Html::activeHiddenInput($model, 'parent_id') : ''),
            ];
        }
        $result['main'] = [
            'class' => FieldSet::class,
            'name' => $isChild ? 'Документ' : 'Договор',
            'fields' => array_filter($main),
        ];
        // Д2-3а: the additional fields of the kind — each drawn by its standard form element; saved with the contract.
        if ($typeProperties = $model->getTypeProperties()) {
            $propertiesModel = $model->getTypePropertiesModel();
            $result['typeProperties'] = [
                'class' => FieldSet::class,
                'name' => 'Дополнительные поля',
                'fields' => [[
                    'class' => HtmlBlock::class,
                    'on beforeRender' => static function (\yii\base\Event $e) use ($typeProperties, $propertiesModel) {
                        $content = '';
                        foreach ($typeProperties as $property) {
                            if (!($handler = $property->handler)) {
                                continue;
                            }
                            $handler->activeForm = $e->sender->activeForm;
                            $field = $handler->renderForActiveForm($propertiesModel);
                            // The form of a contract never refuses an empty field: what is needed is asked by the generation.
                            $required = [\skeeks\cms\models\CmsContractTypeProperty::REQUIRED_BLOCK => 'Нужно, чтобы сформировать файл по шаблону.',
                                \skeeks\cms\models\CmsContractTypeProperty::REQUIRED_WARN => 'Желательно заполнить до формирования файла.'][(string)$property->required_mode] ?? '';
                            if (is_object($field) && $required !== '') {
                                $field->hint(trim(Html::encode((string)$property->hint).' '.Html::tag('span', $required, ['data-sx-contract-property-required' => (string)$property->required_mode])));
                            }
                            $content .= (string)$field;
                        }
                        $e->sender->content = Html::tag('div', $content, ['data-sx-contract-type-properties' => 1]);
                    },
                ]],
            ];
        }

        if ($isChild) {
            if ($model->child_kind === CmsContract::CHILD_ADDENDUM && $parent) {
                $term = ($parent->start_at ? 'с '.CmsContract::formatDay((int)$parent->start_at) : 'начало не указано')
                    .($parent->end_at ? ' по '.CmsContract::formatDay((int)$parent->end_at) : ', бессрочно');
                $result['parentTerm'] = [
                    'class' => FieldSet::class,
                    'name' => 'Изменить срок основного договора',
                    'fields' => [
                        [
                            'class' => HtmlBlock::class,
                            'content' => Html::tag('div', Html::tag('p',
                                'Необязательно. Сейчас договор действует '.Html::encode($term).'. Заполненные даты запишутся в основной договор, в его ленте появится запись об этом. Остальные условия соглашения в договор не переносятся.'),
                                ['class' => 'col-12']),
                        ],
                        'parentStartAt' => $dateField(),
                        'parentEndAt' => $dateField(),
                    ],
                ];
            }
        } else {
            $this->registerSideSwitcher($model);
            $frozen = !$model->isNewRecord && ($model->snapshot_at || $model->getChildren()->exists());
            $result['side'] = [
                'class' => FieldSet::class,
                'name' => 'Стороны',
                'fields' => array_filter([
                    $frozen ? [
                        'class' => HtmlBlock::class,
                        'content' => Html::tag('div', Html::tag('p', ($model->snapshot_at
                            ? 'Стороны зафиксированы при отправке или подписании. Чтобы их исправить, администратор возвращает договор в работу.'
                            : 'У договора есть приложения или соглашения: стороны не меняются.')
                            .(!$model->getOldAttribute('contractor_id') || !$model->getOldAttribute('our_contractor_id') ? ' Незаполненные реквизиты можно указать.' : '')), ['class' => 'col-12']),
                    ] : [
                        'class' => HtmlBlock::class,
                        'content' => '<div class="col-12 form-group sx-contract-side" role="group" aria-label="С кем договор">'
                            .Html::button('Компания', ['class' => 'btn btn-default sx-contract-side__btn', 'data-side' => 'cms_company_id'])
                            .Html::button('Клиент', ['class' => 'btn btn-default sx-contract-side__btn', 'data-side' => 'cms_user_id'])
                            .'</div>',
                    ],
                    // Both selects are always rendered with fixed ids: an AJAX search answers from a re-rendered page.
                    'cms_company_id' => $this->sideField(CmsCompany::class, 'sx-contract-company', $frozen),
                    'cms_user_id' => $this->sideField(CmsUser::class, 'sx-contract-client', $frozen),
                    // The side has no requisites: a draft may be saved, but nothing is sent or signed without them.
                    ($client = $model->getClient()) && !$partyIds ? [
                        'class' => HtmlBlock::class,
                        'content' => Html::tag('div', Html::tag('div',
                            '<i class="fas fa-exclamation-triangle" aria-hidden="true"></i> У стороны нет реквизитов. Черновик сохранится, но отправку и подпись без реквизитов отметить нельзя. '
                            .Html::a('Добавить реквизиты в карточке '.($client instanceof CmsCompany ? 'компании' : 'клиента'),
                                \yii\helpers\Url::to([$client instanceof CmsCompany ? '/cms/admin-cms-company/view' : '/cms/admin-user/view', 'pk' => (int)$client->id]),
                                ['target' => '_blank', 'data-pjax' => 0])
                            .', затем выберите их здесь.',
                            ['class' => 'sx-contract-warning', 'role' => 'status']), ['class' => 'col-12 form-group']),
                    ] : null,
                    // Empty requisites of a contract with fixed sides stay open: filling them is not a change of the sides.
                    'contractor_id' => [
                        'class' => SelectField::class,
                        'items' => $this->partyContractorOptions($model),
                        'elementOptions' => $frozen && $model->getOldAttribute('contractor_id') ? ['disabled' => true] : [],
                        'hint' => count($partyIds) > 1 && !$model->contractor_id
                            ? 'У стороны несколько реквизитов — выберите, с какими заключается договор.'
                            : 'Из реквизитов выбранной стороны. Единственные подставляются сами. Нет нужных — добавьте их в карточке компании или клиента.',
                    ],
                    'our_contractor_id' => [
                        'class' => SelectField::class,
                        'items' => $this->ourContractorOptions(),
                        'elementOptions' => $frozen ? ($model->getOldAttribute('our_contractor_id') ? ['disabled' => true] : []) : ($model->isNewRecord ? $reload : []),
                    ],
                    'replaces_contract_id' => ($replaceable = $this->replaceableOptions($model)) || $model->replaces_contract_id ? [
                        'class' => SelectField::class,
                        'items' => $replaceable,
                        'hint' => 'Если этот договор заключён взамен прежнего: когда он станет действующим, прежний прекратится днём раньше его начала.',
                    ] : null,
                ]),
            ];

            $result['term'] = [
                'class' => FieldSet::class,
                'name' => 'Срок',
                'fields' => [
                    'start_at' => $dateField(),
                    'end_at' => $dateField(),
                    'is_auto_prolong' => ['class' => BoolField::class, 'allowNull' => false],
                    'prolong_months' => ['class' => NumberField::class],
                    'notice_days' => ['class' => NumberField::class],
                    'remind_days' => ['class' => NumberField::class],
                ],
            ];
        }

        // A person does not choose the kind of a file (owner's decision 11.12.2026): a file of the form is the
        // text of the contract, «Это не текст договора» makes it «Другое», a signed copy comes from the windows
        // of the card. Attached files are listed with their kind and a button that removes the file on save.
        // (the styles of the side switcher are not registered for a child document)
        $this->view->registerCss('.sx-contract-form-files { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }'
            .' .sx-contract-form-file-list { display: grid; gap: 8px; }'
            .' .sx-contract-form-file { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }'
            .' .sx-contract-form-file__name { flex: 1 1 220px; overflow-wrap: anywhere; }'
            .' .sx-contract-form-file__kind { color: var(--sx-color-text-muted); font-size: 13px; }'
            .' .sx-contract-warning { padding: 10px 14px; border-radius: var(--sx-radius-md, 8px); background: var(--sx-color-warning-soft); color: var(--sx-color-warning-on-soft); }'
            .' .sx-contract-warning a { color: inherit; text-decoration: underline; }'
            .' .sx-contract-form-file--removed .sx-contract-form-file__name { text-decoration: line-through; color: var(--sx-color-text-muted); }'
            .' .sx-contract-form-file--removed .sx-contract-form-file__kind { color: var(--sx-color-danger-on-surface, var(--sx-color-danger)); }', [], 'sx-contract-form-files');
        $files = [];
        if (!$model->isNewRecord && ($attached = $model->contractFiles)) {
            $rows = '';
            $deleteValue = Json::encode(CmsContract::FILE_DELETE);
            // The button marks the file: it is removed when the form is saved (the rules of the model decide).
            $this->view->registerJs(<<<JS
$('body').off('click.sxContractFileRemove').on('click.sxContractFileRemove', '[data-sx-contract-file-remove]', function () {
    var row = $(this).closest('.sx-contract-form-file'), input = row.find('[data-sx-contract-file-mark]'), kind = row.find('.sx-contract-form-file__kind');
    var removed = input.val() !== {$deleteValue};
    input.val(removed ? {$deleteValue} : '');
    row.toggleClass('sx-contract-form-file--removed', removed);
    kind.text(removed ? 'Будет удалён при сохранении' : kind.data('kind'));
    $(this).attr('title', removed ? 'Не удалять' : 'Удалить файл').attr('aria-label', removed ? 'Не удалять' : 'Удалить файл')
        .find('i').attr('class', removed ? 'fas fa-undo' : 'fas fa-times');
    return false;
});
JS
            );
            foreach ($attached as $file) {
                if (!$file->storageFile) {
                    continue;
                }
                $rows .= Html::tag('div',
                    Html::a(Html::encode((string)($file->storageFile->original_name ?: $file->storageFile->fileName)),
                        static::fileUrl($model, (int)$file->storage_file_id),
                        ['target' => '_blank', 'data-pjax' => 0, 'class' => 'sx-contract-form-file__name'])
                    .Html::tag('span', Html::encode(CmsContractFile::kindName($file->role)),
                        ['class' => 'sx-contract-form-file__kind', 'data-kind' => CmsContractFile::kindName($file->role)])
                    // An empty value keeps the file as it is; the button writes the removal mark.
                    .Html::hiddenInput(Html::getInputName($model, 'fileRoles').'['.(int)$file->storage_file_id.']', '', ['data-sx-contract-file-mark' => 1])
                    .Html::button('<i class="fas fa-times" aria-hidden="true"></i>', ['type' => 'button', 'class' => 'sx-button sx-button--secondary sx-button--sm',
                        'title' => 'Удалить файл', 'aria-label' => 'Удалить файл', 'data-sx-contract-file-remove' => 1]),
                    ['class' => 'sx-contract-form-file']);
            }
            $files[] = [
                'class' => HtmlBlock::class,
                'content' => Html::tag('div',
                    Html::tag('label', 'Прикреплённые файлы', ['class' => 'control-label']).Html::tag('div', $rows, ['class' => 'sx-contract-form-file-list']),
                    ['class' => 'col-12 form-group']),
            ];
        }
        $files[] = [
            'class' => HtmlBlock::class,
            'content' => Html::tag('div',
                Html::tag('label', $model->isNewRecord ? 'Файлы договора' : 'Добавить файлы', ['class' => 'control-label'])
                .Html::tag('div',
                    AttachmentsInputWidget::widget(['id' => 'sx-contract-files', 'name' => Html::getInputName($model, 'newFiles')])
                    .AttachmentsInputWidget::button(['for' => 'sx-contract-files']),
                    ['class' => 'sx-contract-form-files'])
                .Html::tag('div', 'Сюда прикладывается текст договора; файлы можно перетащить на форму. '
                    .($model->isNewRecord ? 'Подписанный экземпляр черновика прикладывается в карточке кнопками «Подписан нами» и «Подписан контрагентом».'
                        : ($model->status === CmsContract::STATUS_DRAFT ? 'Подписанный экземпляр прикладывается в карточке кнопками «Подписан нами» и «Подписан контрагентом».'
                            : 'Подписанный экземпляр прикладывается в карточке кнопкой «Подписанный экземпляр».')), ['class' => 'hint-block']),
                ['class' => 'col-12 form-group']),
        ];
        $files['newFilesOther'] = [
            'class' => BoolField::class,
            'formElement' => BoolField::ELEMENT_CHECKBOX,
            'allowNull' => false,
            'hint' => 'Доверенность, переписка и другие файлы, которые не являются текстом договора.',
        ];
        $result['files'] = [
            'class' => FieldSet::class,
            'name' => 'Файлы',
            'fields' => $files,
        ];

        // «Файлы» right under the sides and the subject, above the term and the reminders (owner's decision
        // 11.12.2026); a file stays optional at creation.
        foreach (['parentTerm', 'term'] as $below) {
            if (isset($result[$below])) {
                $moved = $result[$below];
                unset($result[$below]);
                $result[$below] = $moved;
            }
        }

        $result['other'] = [
            'class' => FieldSet::class,
            'name' => 'Ответственный и комментарий',
            'fields' => [
                'worker_id' => [
                    'class' => SelectField::class,
                    'items' => ArrayHelper::map(CmsUser::find()->isWorker()->andWhere(['or', [CmsUser::tableName().'.is_active' => 1],
                        [CmsUser::tableName().'.id' => (int)$model->worker_id]])->all(), 'id', 'asText'),
                ],
                'comment' => ['class' => TextareaField::class, 'elementOptions' => ['rows' => 3]],
            ],
        ];

        return $result;
    }

    protected function sideField(string $modelClass, string $id, bool $frozen): array
    {
        return [
            'class' => WidgetField::class,
            'widgetClass' => AjaxSelectModel::class,
            'widgetConfig' => [
                'id' => $id,
                'options' => ['data' => ['form-reload' => 'true'], 'disabled' => $frozen],
                'modelClass' => $modelClass,
                'searchQuery' => static function ($word = '') use ($modelClass) {
                    $query = $modelClass::find()->forManager();
                    if ($word) {
                        $query->search($word);
                    }

                    return $query;
                },
            ],
        ];
    }

    /** @return array id => name: the requisites of the chosen side */
    protected function partyContractorOptions(CmsContract $model): array
    {
        $client = $model->getClient();
        $contractors = $client instanceof CmsCompany ? $client->contractors : ($client ? $client->cmsContractors : []);
        $options = [];
        foreach ($contractors as $contractor) {
            $options[(int)$contractor->id] = $contractor->asShortText.($contractor->inn ? ', ИНН '.$contractor->inn : '');
        }
        if ($model->contractor_id && !isset($options[(int)$model->contractor_id])) {
            // Requisites outside the chosen side: only the ones the stored contract already has are shown (an
            // older record). An id that came with the request is dropped — a contractor of another client is never
            // named by the form (В10).
            $stored = $model->isNewRecord ? 0 : (int)$model->getOldAttribute('contractor_id');
            if ($stored === (int)$model->contractor_id && $model->contractor) {
                $options[$stored] = $model->contractor->asShortText;
            } else {
                $model->contractor_id = null;
            }
        }

        return $options;
    }

    /** @return array id => name: other main contracts of the same side the employee sees */
    protected function replaceableOptions(CmsContract $model): array
    {
        if (!$model->cms_company_id && !$model->cms_user_id) {
            return [];
        }
        $table = CmsContract::tableName();
        $query = CmsContract::find()->forManager()->main()->orderBy([$table.'.id' => SORT_DESC])->limit(100)
            ->andWhere($model->cms_company_id
                ? [$table.'.cms_company_id' => (int)$model->cms_company_id]
                : [$table.'.cms_company_id' => null, $table.'.cms_user_id' => (int)$model->cms_user_id]);
        if (!$model->isNewRecord) {
            $query->andWhere(['!=', $table.'.id', (int)$model->id]);
        }

        return ArrayHelper::map($query->all(), 'id', 'asText');
    }

    /**
     * «Компания / Клиент»: one of the two selects is shown; the kind of a new
     * contract reloads the form with a mark, so its defaults replace the term.
     */
    protected function registerSideSwitcher(CmsContract $model): void
    {
        $side = $model->cms_user_id && !$model->cms_company_id ? 'cms_user_id' : 'cms_company_id';
        $this->view->registerCss(<<<CSS
.sx-contract-side { display: flex; gap: 8px; }
.sx-contract-side__btn.sx-active { border-color: var(--sx-color-accent); color: var(--sx-color-accent); font-weight: 600; }
.field-cmscontract-cms_company_id, .field-cmscontract-cms_user_id { display: none; }
.sx-contract-form-files { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.sx-contract-form-file-list { display: grid; gap: 8px; }
.sx-contract-form-file { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; }
.sx-contract-form-file__name { flex: 1 1 220px; overflow-wrap: anywhere; }
.sx-contract-form-file__role { flex: 0 1 280px; width: auto; }
CSS
        );
        $this->view->registerJs(<<<JS
(function () {
    var show = function (side, clear) {
        var other = side === 'cms_company_id' ? 'cms_user_id' : 'cms_company_id';
        $('.sx-contract-side__btn').removeClass('sx-active').filter('[data-side="' + side + '"]').addClass('sx-active');
        $('.field-cmscontract-' + side).show();
        $('.field-cmscontract-' + other).hide();
        if (clear) {
            var input = $('#cmscontract-' + other);
            if (input.val()) {
                input.val(null).trigger('change');
            }
        }
    };
    var init = function () {
        if (!$('.sx-contract-side').length) {
            show('{$side}', false);
            return;
        }
        var current = $('#cmscontract-cms_user_id').val() && !$('#cmscontract-cms_company_id').val() ? 'cms_user_id' : ($('.sx-contract-side').data('side') || '{$side}');
        show(current, false);
    };
    $('body').off('click.sxContractSide').on('click.sxContractSide', '.sx-contract-side__btn', function () {
        $('.sx-contract-side').data('side', $(this).data('side'));
        show($(this).data('side'), true);
        return false;
    });
    // The kind of a new contract: the reload carries a mark, the server then applies the defaults of the kind.
    $('body').off('change.sxContractType').on('change.sxContractType', '[data-sx-contract-type]', function () {
        var form = $(this).closest('form');
        if (!form.find('input[name="sx-contract-type-changed"]').length) {
            form.append('<input type="hidden" name="sx-contract-type-changed" value="1">');
        }
    });
    init();
    $(document).off('pjax:complete.sxContractSide').on('pjax:complete.sxContractSide', function () { setTimeout(init, 50); });
})();
JS
        );
    }

    /** The fields of an action window. */
    public function actionFields(string $id, ContractActionForm $form): array
    {
        $dateField = static fn() => [
            'class' => WidgetField::class,
            'widgetClass' => DateTimeInputWidget::class,
            'widgetConfig' => ['type' => DateTimeInputWidget::TYPE_DATE, 'allowClear' => false],
        ];
        // The windows of the actions are short: the shell (cms-backend, model-update) prints the summary of errors
        // above the fields and once more under the buttons, and its short line stands beside the button. Here the
        // second summary is not shown and the line goes under the button — one summary above, the text at the field.
        $this->view->registerCss(<<<CSS
.sx-backend-form > .error-summary ~ .error-summary { display: none !important; }
.sx-backend-form .sx-buttons-standart .sx-success-meessage { display: block; margin: 8px 0 0; }
.sx-backend-form .sx-buttons-standart .sx-form-submit-error { display: block; white-space: normal; }
CSS
        );
        // Every action window (not only the ones with files): the files field is not an ActiveField — its error of
        // a refused save is put under it. The shell repeats every error at the save button; when each one is already shown at its visible field, that line is cut to a
        // short one — a long text is read once, where it is fixed.
        $errorKey = Json::encode(Html::getInputId($form, 'files'));
        $this->view->registerJs(<<<JS
$(document).off('ajaxComplete.sxContractFiles').on('ajaxComplete.sxContractFiles', function (e, xhr) {
    var validation = ((xhr.responseJSON || {}).data || {}).validation;
    if (!validation || $.isArray(validation)) {
    validation = {};
    }
    var errors = [].concat(validation[{$errorKey}] || []);
    $('.sx-contract-action-files-error').text(errors.join(' ')).prop('hidden', !errors.length);
    var ids = $.grep(Object.keys(validation), function (id) { return [].concat(validation[id] || []).length > 0; }), shown = ids.length > 0;
    $.each(ids, function (i, id) {
    shown = shown && (id === {$errorKey} ? $('.sx-contract-action-files-error').is(':visible') : $('.field-' + id).is(':visible'));
    });
    if (shown) {
    setTimeout(function () { $('.sx-form-submit-error').text('Не удалось сохранить: исправьте отмеченное поле.'); }, 0);
    }
});
JS
        );
        // $hintHtml — a ready hint (parts shown by the chosen method) instead of the plain $hint.
        $filesField = function (string $label, string $hint = '', ?string $hintHtml = null) use ($form): array {
            $fieldId = 'sx-contract-action-files';

            return [
                'class' => HtmlBlock::class,
                'content' => Html::tag('div',
                    Html::tag('label', Html::encode($label), ['class' => 'control-label'])
                    .Html::tag('div',
                        AttachmentsInputWidget::widget(['id' => $fieldId, 'name' => Html::getInputName($form, 'files')])
                        .AttachmentsInputWidget::button(['for' => $fieldId]),
                        ['style' => 'display: flex; flex-wrap: wrap; align-items: center; gap: 8px;'])
                    .Html::tag('div', '', ['class' => 'sx-contract-action-files-error', 'role' => 'alert', 'hidden' => true,
                        'style' => 'margin-top: 4px; font-size: 13px; color: var(--sx-color-danger-on-surface, var(--sx-color-danger));'])
                    .($hintHtml !== null ? Html::tag('div', $hintHtml, ['class' => 'hint-block'])
                        : ($hint !== '' ? Html::tag('div', Html::encode($hint), ['class' => 'hint-block']) : '')),
                    ['class' => 'col-12 form-group sx-contract-action-files-group']),
            ];
        };
        $note = static fn(string $text): array => [
            'class' => HtmlBlock::class,
            'content' => Html::tag('div', Html::tag('p', Html::encode($text)), ['class' => 'col-12']),
        ];
        $word = $form->contract && $form->contract->parent_id ? 'документ' : 'договор';
        // Without the requisites of both sides the mark is refused: the window says so at once, not only on save.
        $requisites = ($requisitesError = $form->requisitesError()) ? [
            'class' => HtmlBlock::class,
            'content' => Html::tag('div', Html::tag('div',
                '<i class="fas fa-exclamation-triangle" aria-hidden="true"></i> '.Html::encode($requisitesError).' Откройте «Редактировать» в карточке договора.',
                ['role' => 'alert', 'style' => 'padding: 10px 14px; border-radius: 8px; background: var(--sx-color-warning-soft); color: var(--sx-color-warning-on-soft);']),
                ['class' => 'col-12 form-group']),
        ] : null;
        /** @var CmsContract $contract */
        $contract = $form->contract;

        switch ($id) {
            case ContractService::ACTION_SENT:
                $methodId = Html::getInputId($form, 'method');
                $edoClass = '.field-'.Html::getInputId($form, 'edo_operator').', .field-'.Html::getInputId($form, 'edo_external_id')
                    .', .field-'.Html::getInputId($form, 'sign_our');
                $edo = CmsContractSend::METHOD_EDO;
                $operatorId = Html::getInputId($form, 'edo_operator');
                $operatorName = '.field-'.Html::getInputId($form, 'edo_operator_name');
                $otherOperator = \skeeks\cms\edo\EdoOperators::OTHER;
                $this->view->registerJs(<<<JS
(function () {
    var toggle = function () {
        var isEdo = $('#{$methodId}').val() === '{$edo}';
        $('{$edoClass}').toggle(isEdo);
        // «Другой» operator: its name is typed next to the list.
        $('{$operatorName}').toggle(isEdo && $('#{$operatorId}').val() === '{$otherOperator}');
        $('[data-sx-send-need]').each(function () { $(this).prop('hidden', ($(this).data('sx-send-need') === 'edo') !== isEdo); });
    };
    $('body').off('change.sxContractSend').on('change.sxContractSend', '#{$methodId}, #{$operatorId}', toggle);
    toggle();
})();
JS
                );
                $existing = $form->contractFileOptions();

                return array_filter([
                    $requisites,
                    // Д1 sends nothing: the owner took the mark for a letter sent by the CRM.
                    $note('CRM письмо не отправляет. Это запись о том, что вы отправили '.$word.' сами: почтой, через ЭДО или на бумаге.'),
                    'act.date' => $dateField(),
                    'act.method' => ['class' => SelectField::class, 'allowNull' => false, 'items' => CmsContractSend::methods()],
                    'act.edo_operator' => ['class' => SelectField::class, 'items' => \skeeks\cms\edo\EdoOperators::options()],
                    'act.edo_operator_name' => ['elementOptions' => ['placeholder' => 'Как называется оператор']],
                    'act.edo_external_id' => ['hint' => CmsContract::EDO_DOCUMENT_HINT],
                    // Through ЭДО the signature is put when the document is sent: one action, no signed file.
                    'act.sign_our' => $form->canSignWithSend() ? ['class' => BoolField::class, 'formElement' => BoolField::ELEMENT_CHECKBOX, 'allowNull' => false,
                        'hint' => 'В ЭДО подпись ставится при отправке: печать и скан не нужны. Отметка отправки и наша подпись сохранятся вместе.'] : null,
                    'act.recipient' => ['elementOptions' => ['placeholder' => 'Почта, ФИО или должность получателя']],
                    'act.storage_file_id' => $existing ? ['class' => SelectField::class, 'items' => $existing, 'hint' => 'Или прикрепите отправленный файл ниже.'] : null,
                    // The contract itself is needed by any way of sending (Д1-15): without a file of the contract the
                    // field is required — through ЭДО too; the signed copy is what ЭДО does not need.
                    'files' => $filesField($existing ? 'Отправленный файл' : 'Файл '.($contract->parent_id ? 'документа' : 'договора'), '', trim(($existing ? ''
                            : Html::tag('span', 'Обязательно: без файла '.($contract->parent_id ? 'документа' : 'договора').' отправка не отмечается. ', ['data-sx-send-need' => 'file'])
                            .Html::tag('span', 'Обязательно: приложите текст '.($contract->parent_id ? 'документа' : 'договора')
                                .' — подписанный экземпляр не нужен, он лежит у оператора ЭДО. ', ['data-sx-send-need' => 'edo', 'hidden' => true]))
                        .($contract->snapshot_at ? '' : Html::encode('При первой отправке реквизиты сторон фиксируются в договоре.')))),
                    'act.comment' => ['class' => TextareaField::class, 'elementOptions' => ['rows' => 2]],
                ], static fn($field) => $field !== null);
            case ContractService::ACTION_SIGN_OUR:
            case ContractService::ACTION_SIGN_PARTY:
                $other = $id === ContractService::ACTION_SIGN_OUR ? $contract->signed_party_at : $contract->signed_our_at;
                $activates = $other && $contract->status === CmsContract::STATUS_DRAFT;

                $head = array_filter([$requisites]) + [1 =>
                    $note($activates
                        ? 'Это вторая подпись: '.($contract->parent_id ? 'документ' : 'договор').' станет действующим.'
                        : 'Действующим '.($contract->parent_id ? 'документ' : 'договор').' станет, когда будут отмечены обе подписи.'),
                    'act.date' => $dateField(),
                ];
                // Without a file of the contract the window asks for it first (Д1-15): the signed copy attached here is
                // the contract; nothing else of the window helps, so the choice of a confirmation is not offered yet.
                if ($form->needsContractFile()) {
                    return $head + [
                        'files' => $filesField('Файл '.($contract->parent_id ? 'документа' : 'договора'),
                            'Обязательно: у '.($contract->parent_id ? 'документа' : 'договора').' нет файла. Приложите подписанный экземпляр или скан'
                            .' — либо закройте окно и прикрепите текст кнопкой «Прикрепить файл» в карточке.'),
                    ];
                }
                if (!$form->needsProof()) {
                    return $head + [
                        'files' => $filesField('Подписанный экземпляр', $contract->hasEdoSend()
                            ? 'Прикладывать не нужно: '.($contract->parent_id ? 'документ' : 'договор').' отправлен через ЭДО, подписанный экземпляр лежит у оператора.'
                            : (!$other ? 'Необязательно.'
                                : 'Необязательно: подтверждение у договора уже есть (скан, подписанный экземпляр или отправка через ЭДО).')),
                    ];
                }
                // The second signature without a confirmation: a signed copy, or the document at the ЭДО operator
                // named right here (the service records the sending through ЭДО with the signature).
                $proofId = Html::getInputId($form, 'proof');
                $edoFields = '.field-'.Html::getInputId($form, 'edo_operator').', .field-'.Html::getInputId($form, 'edo_external_id');
                $byEdo = ContractActionForm::PROOF_EDO;
                $operatorId = Html::getInputId($form, 'edo_operator');
                $operatorName = '.field-'.Html::getInputId($form, 'edo_operator_name');
                $otherOperator = \skeeks\cms\edo\EdoOperators::OTHER;
                $this->view->registerJs(<<<JS
(function () {
    var toggle = function () {
        var isEdo = $('#{$proofId}').val() === '{$byEdo}';
        $('{$edoFields}').toggle(isEdo);
        $('{$operatorName}').toggle(isEdo && $('#{$operatorId}').val() === '{$otherOperator}');
        $('.sx-contract-action-files-group').toggle(!isEdo);
    };
    $('body').off('change.sxContractProof').on('change.sxContractProof', '#{$proofId}, #{$operatorId}', toggle);
    toggle();
})();
JS
                );

                return $head + [
                    'act.proof' => ['class' => SelectField::class, 'allowNull' => false, 'items' => ContractActionForm::proofs(),
                        'hint' => 'Подпись обеих сторон отмечается с подтверждением.'],
                    'files' => $filesField('Подписанный экземпляр или скан'),
                    'act.edo_operator' => ['class' => SelectField::class, 'items' => \skeeks\cms\edo\EdoOperators::options()],
                    'act.edo_operator_name' => ['elementOptions' => ['placeholder' => 'Как называется оператор']],
                    'act.edo_external_id' => ['hint' => CmsContract::EDO_DOCUMENT_HINT.' Вместе с подписью будет записана отправка через ЭДО.'],
                ];
            case ContractService::ACTION_REFUSE:
                return [
                    $note('Договор продолжает действовать до указанной даты, продление после неё не выполняется.'),
                    'act.date' => $dateField(),
                    'act.side' => ['class' => SelectField::class, 'allowNull' => false, 'items' => CmsContract::sides()],
                    'act.ends_at' => $dateField() + ['hint' => 'По умолчанию — конец текущего срока.'],
                ];
            case ContractService::ACTION_TERMINATE:
                $drafts = (int)$contract->getChildren()->andWhere(['status' => CmsContract::STATUS_DRAFT])->count();

                return array_filter([
                    $drafts ? $note('Неподписанные приложения и соглашения ('.$drafts.') будут закрыты вместе с договором.') : null,
                    'act.date' => $dateField(),
                    'act.reason' => ['class' => TextareaField::class, 'elementOptions' => ['rows' => 3]],
                ]);
            case ContractService::ACTION_ATTACH:
                // The text of the contract; the kind is never chosen from a list.
                return [
                    'files' => $filesField('Текст '.($contract->parent_id ? 'документа' : 'договора'), 'Можно перетащить файлы в окно. '
                        .($contract->status === CmsContract::STATUS_DRAFT
                            ? 'Подписанный экземпляр прикладывается кнопками «Подписан нами» и «Подписан контрагентом».'
                            : 'Подписанный экземпляр прикладывается кнопкой «Подписанный экземпляр».')),
                    'act.other' => ['class' => BoolField::class, 'formElement' => BoolField::ELEMENT_CHECKBOX, 'allowNull' => false,
                        'hint' => 'Доверенность, переписка и другие файлы, которые не являются текстом договора.'],
                ];
            case ContractService::ACTION_ATTACH_SIGNED:
                return [
                    'files' => $filesField('Подписанный экземпляр или скан', 'Экземпляр, подписанный обеими сторонами. Можно перетащить файлы в окно.'),
                    // The standard form needs a field of the model to submit.
                    ['class' => HtmlBlock::class, 'content' => Html::activeHiddenInput($form, 'comment')],
                ];
            case ContractService::ACTION_REOPEN:
                // The replaced contract is told about without its number: the employee may not see it.
                $replacedOld = !$contract->parent_id && $contract->replaces_contract_id && CmsContract::hasColumn('replaced_end_at')
                    && CmsContract::find()->andWhere(['id' => (int)$contract->replaces_contract_id])->andWhere(['not', ['replaced_end_at' => null]])->exists();
                // A sent draft nobody signed (Д2-2а): the return is a recall of its sending.
                if (ContractService::instance()->recallsSend($contract)) {
                    return [
                        $note('Отправка будет отмечена отозванной: запись о ней и её файл останутся в истории отправок, а '.($contract->parent_id ? 'документ' : 'договор')
                            .' снова будет считаться неотправленным. Зафиксированные реквизиты сторон будут сняты.'),
                        $note('После этого файл можно изменить или сформировать заново и отправить ещё раз — новая отправка запишется отдельной строкой. '
                            .'CRM контрагенту ничего не сообщает: если письмо или документ в ЭДО уже ушли, предупредите его сами.'),
                        ['class' => HtmlBlock::class, 'content' => Html::activeHiddenInput($form, 'comment')],
                    ];
                }

                return array_filter([
                    $note('Договор снова станет черновиком: отметки подписей, отказа и расторжения будут сняты, стороны можно будет исправить. История отправок и файлы останутся.'),
                    $note('Если после возврата изменить сторону или реквизиты, прежние подписанные экземпляры и отправки подпись подтверждать перестанут: понадобится новый экземпляр или новый документ в ЭДО. Правка срока или предмета подтверждение сохраняет.'),
                    $replacedOld ? $note('Этот договор заменил прежний. Прежний договор сам не восстановится — он останется заменённым. Чтобы он снова действовал, нажмите «Отменить замену» в его карточке.') : null,
                    // The standard form needs a field of the model to submit.
                    ['class' => HtmlBlock::class, 'content' => Html::activeHiddenInput($form, 'comment')],
                ]);
            case ContractService::ACTION_UNREPLACE:
                $ownLast = $contract->getOwnLastDay();

                return [
                    $note('Отметка о замене будет снята: договор снова действует по своему сроку — '.($ownLast ? 'по '.CmsContract::formatDay($ownLast) : 'бессрочно')
                        .'. Используйте, если заменивший его договор возвращён в работу или замена указана по ошибке.'),
                    ['class' => HtmlBlock::class, 'content' => Html::activeHiddenInput($form, 'comment')],
                ];
        }

        return [];
    }
}
