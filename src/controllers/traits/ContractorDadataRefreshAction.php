<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\controllers\traits;

use skeeks\cms\backend\actions\BackendModelAction;
use skeeks\cms\contractor\DadataRefresh;
use skeeks\cms\helpers\RequestResponse;
use skeeks\cms\models\CmsContractor;
use yii\base\UserException;

/**
 * The action «Актуализировать данные» (`refresh-dadata`) of a controller of
 * contractors (step Д2-2в) — one for the requisites of clients and for our
 * own ones. The button of the card header
 * (views/admin-cms-contractor/_model_header.php) is shown when the action is
 * allowed.
 *
 * The action is allowed to who may edit this contractor
 * (canRefreshContractor() over the right of the section) and answers a POST
 * only. The button is offered (isRefreshDadataOffered()) when, besides that
 * right, DaData is connected and the contractor is an organisation or a sole
 * proprietor with an INN; a direct request without that is answered with the
 * reason in words, never with an error of PHP.
 */
trait ContractorDadataRefreshAction
{
    /** The acting employee may edit this contractor (the right of the section is asked by the action itself). */
    abstract protected function canRefreshContractor(CmsContractor $contractor): bool;

    /** @return array the declaration of the action for actions() */
    protected function refreshDadataAction(): array
    {
        return [
            'class'          => BackendModelAction::class,
            'name'           => 'Актуализировать данные',
            'icon'           => 'fa fa-sync-alt',
            'priority'       => 15,
            'callback'       => [$this, 'refreshDadata'],
            'confirm'        => 'Получить данные по ИНН из DaData и заполнить пустые поля реквизитов? Заполненные поля не изменятся.',
            'method'         => 'post',
            'request'        => 'ajax',
            'isVisible'      => false,
            'accessCallback' => fn() => !$this->model || $this->canRefreshContractor($this->model),
        ];
    }

    /**
     * The button is shown: the employee may edit the contractor and DaData can fill it.
     *
     * @param CmsContractor|null $contractor
     */
    public function isRefreshDadataOffered($contractor): bool
    {
        return $contractor instanceof CmsContractor && !$contractor->isNewRecord && DadataRefresh::isOffered($contractor) && $this->canRefreshContractor($contractor);
    }

    /**
     * The same button inside the form of the requisites (owner's remark 14.12.2026): the form is also opened
     * without the card header — by «Исправить» of the window of a contract (`_sxb[noma]`) — and the person looks
     * for the button there. Only in such a window: with the header on the page its button is the one. The saved
     * values go into the inputs of the open form, and the window that opened the form is told (`model-update`), so
     * its list of «чего не хватает» is asked again.
     *
     * @return array fields for the top of the form; empty — the button is not offered
     */
    protected function refreshDadataFormBlock(CmsContractor $contractor): array
    {
        // Where the card header is shown its button is enough: the form gets its own only in a window without the header.
        if (!\skeeks\cms\backend\helpers\BackendUrlHelper::createByParams()->setBackendParamsByCurrentRequest()->isNoModelActions) {
            return [];
        }
        if (!$this->isRefreshDadataOffered($contractor) || !($action = $this->createAction('refresh-dadata')) || !$action->isAllow) {
            return [];
        }
        $options = \yii\helpers\Json::htmlEncode(['url' => (string)$action->url, 'confirm' => (string)$action->confirm]);
        $prefix = \yii\helpers\Json::htmlEncode('#'.strtolower($contractor->formName()).'-');
        \Yii::$app->view->registerJs(<<<JS
$('body').off('click.sxContractorDadata').on('click.sxContractorDadata', '[data-sx-contractor-dadata]', function (e) {
    e.preventDefault();
    var options = {$options};
    sx.confirm(options.confirm, {
        'no': function () {},
        'yes': function () {
            // The standard ajax answer of the backend: it shows the message of the action itself.
            var query = sx.ajax.preparePostQuery(options.url);
            var handler = new sx.classes.AjaxHandlerStandartRespose(query);
            handler.on('success', function (e, response) {
                $.each((response.data && response.data.filled) || {}, function (attribute, value) {
                    $({$prefix} + attribute).val(value).trigger('change');
                });
                sx.Window.openerWidgetTriggerEvent('model-update', {'submitBtn': 'apply'});
            });
            query.execute();
        }
    });
});
JS
        );

        return ['refresh-dadata' => [
            'class'   => \skeeks\yii2\form\fields\HtmlBlock::class,
            'content' => \yii\helpers\Html::tag('div',
                \yii\helpers\Html::button('<i class="fas fa-sync-alt" aria-hidden="true"></i> Актуализировать данные', ['class' => 'btn btn-default', 'data-sx-contractor-dadata' => 1])
                .\yii\helpers\Html::tag('small', 'Пустые поля заполнятся по ИНН из DaData: реквизиты, адрес, руководитель как подписант. Заполненные поля не изменятся.',
                    ['class' => 'form-text text-muted']),
                ['class' => 'col-12', 'style' => 'margin-top: 15px; margin-bottom: 15px;', 'data-sx-contractor-dadata-block' => 1]),
        ]];
    }

    /**
     * Fills the empty fields of the current contractor from DaData by its INN.
     *
     * @return RequestResponse
     */
    public function refreshDadata(BackendModelAction $action)
    {
        $rr = new RequestResponse();
        try {
            if (!\Yii::$app->request->isPost) {
                throw new UserException('Заполнение из DaData выполняется только после подтверждения.');
            }
            // The right is asked before the callback: the action is refused to who may not edit the contractor (accessCallback).
            /** @var CmsContractor $model */
            $model = $action->model;
            $filled = DadataRefresh::run($model);
            $rr->message = DadataRefresh::message($model, $filled);
            // The values for an open form of these requisites (refreshDadataFormBlock()): its inputs follow the save.
            $rr->data = ['filled' => array_map(static fn($value) => $value === null ? '' : (string)$value, $model->getAttributes($filled))];
            $rr->success = true;
        } catch (UserException $e) {
            $rr->success = false;
            $rr->message = $e->getMessage();
        } catch (\Throwable $e) {
            \Yii::error('refresh-dadata: contractor #'.(int)($action->model->id ?? 0).': '.$e->getMessage(), __METHOD__);
            $rr->success = false;
            $rr->message = 'Не удалось заполнить данные из DaData. Попробуйте позже или заполните поля вручную.';
        }

        return $rr;
    }
}
