<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\helpers;

use yii\base\Model;
use yii\helpers\Html;
use yii\web\View;

/**
 * A form opened at one of its inputs: `…/update?pk=5#cmscontractor-doc_emails`.
 *
 * A link «Исправить» that leads to a long form names the input to correct as
 * the anchor of the address (anchor() — the id Yii gives the input), and the
 * form that calls register() shows that input and puts the cursor into it. The
 * browser's own jump to an anchor does not hold in a backend form (the page is
 * laid out after it), so the form does it itself once it is ready. A form that
 * does not call register() is simply opened from its top.
 */
class FormFieldAnchor
{
    /** `#<id of the input>` for an address of the form of $model; '' without an attribute. */
    public static function anchor(Model $model, ?string $attribute): string
    {
        $attribute = trim((string)$attribute);

        return $attribute !== '' && preg_match('/^[a-z0-9_]+$/i', $attribute) ? '#'.Html::getInputId($model, $attribute) : '';
    }

    /** The form shows the input its address names; nothing happens without an anchor or with an unknown one. */
    public static function register(View $view): void
    {
        $view->registerJs(<<<JS
(function () {
    var id = String(window.location.hash || '').replace(/^#/, '');
    if (!/^[a-z0-9_-]+$/i.test(id)) {
        return;
    }
    $(function () {
        setTimeout(function () {
            var input = document.getElementById(id);
            if (!input) {
                return;
            }
            // A select replaced by a widget is hidden itself: its field is what is seen.
            var box = $(input).closest('.form-group')[0] || input;
            box.scrollIntoView({block: 'center'});
            try {
                input.focus({preventScroll: true});
            } catch (e) {
            }
        }, 200);
    });
})();
JS
            , View::POS_READY, 'sx-form-field-anchor');
    }
}
