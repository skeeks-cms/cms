<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\widgets\admin;

use skeeks\cms\backend\widgets\FormButtonsBackendWidget;
use yii\helpers\Html;

/**
 * The buttons of an action window whose main button does something else than
 * «Сохранить»: «Сформировать файл» of the window «Сформировать по шаблону»
 * (owner's decision 14.12.2026).
 *
 * The standard buttons of the backend name the submit «Сохранить» with no
 * setting for the label, so an action that needs its own word gives the form
 * this class and the label:
 *
 *     'activeFormConfig' => [
 *         'buttonsClass' => ActionSubmitButtonsWidget::class,
 *         'buttonsConfig' => ['submitLabel' => 'Сформировать файл'],
 *     ],
 *
 * Only the text and the hint of the button differ: its classes are the
 * standard ones, so the form submits, shows the result and closes the window
 * as with the standard buttons.
 */
class ActionSubmitButtonsWidget extends FormButtonsBackendWidget
{
    /** @var string the text of the main button; empty — the standard «Сохранить» */
    public $submitLabel = '';

    /** @var string the hint of the main button; empty — the label */
    public $submitTitle = '';

    protected function _renderSaveAndClose()
    {
        parent::_renderSaveAndClose();
        if ($this->isSaveAndClose && trim((string)$this->submitLabel) !== '') {
            $this->parts['{saveAndClose}'] = Html::submitButton(Html::encode($this->submitLabel), [
                'title' => trim((string)$this->submitTitle) !== '' ? $this->submitTitle : $this->submitLabel,
                'class' => 'btn btn-primary sx-btn-save-and-close',
                'data-sx-action-submit' => 1,
            ]);
        }

        return $this;
    }
}
