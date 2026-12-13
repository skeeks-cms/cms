<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contractor;

use skeeks\cms\models\CmsContractor;
use skeeks\yii2\form\fields\FieldSet;
use skeeks\yii2\form\fields\HtmlBlock;
use skeeks\yii2\form\fields\SelectField;
use skeeks\yii2\form\fields\TextareaField;
use yii\helpers\Html;

/**
 * The block «Подписант и обмен документами» of the form of a contractor
 * (step Д2-1) — one for the requisites of a client and for our own ones: a
 * template of a contract names the signer of either side the same way.
 *
 * The genitive («в лице … Иванова Ивана Ивановича») is typed by the manager:
 * the CRM does not decline (owner's decision 13.12.2026). The button next to a
 * genitive field copies the nominative there as a blank to correct — nothing
 * is declined by code.
 */
class SignerFields
{
    /** @return array the field set of the form; empty without the columns (m261213_100000) */
    public static function fieldSet(CmsContractor $model): array
    {
        if (!CmsContractor::hasSignerColumns()) {
            return [];
        }
        $himself = $model->signsHimself();
        $note = Html::tag('div', Html::tag('p',
            Html::tag('span', 'Подписант нужен шаблону договора: «в лице генерального директора Иванова Ивана Ивановича, действующего на основании Устава». '
                .'Родительный падеж CRM не склоняет — впишите его сами; кнопка «Из именительного» подставит заготовку для правки.', ['data-sx-signer-note' => 'legal', 'hidden' => $himself])
            .Html::tag('span', 'ИП подписывает договор сам: подписанта указывать не нужно. Заполните, только если за ИП подписывает другой человек по доверенности.',
                ['data-sx-signer-note' => 'himself', 'hidden' => !$himself]),
            ['class' => 'sx-collection-cell__secondary']), ['class' => 'col-12', 'data-sx-signer-block' => 1]);
        $genitive = static function (string $from, string $placeholder): array {
            // The blank is the nominative itself: the person corrects the endings, the code declines nothing.
            return ['elementOptions' => ['placeholder' => $placeholder, 'data-sx-genitive-of' => $from]];
        };

        return [
            'signer' => [
                'class' => FieldSet::class,
                'name' => 'Подписант и обмен документами',
                'fields' => [
                    ['class' => HtmlBlock::class, 'content' => $note],
                    'signer_name' => ['elementOptions' => ['placeholder' => 'Иванов Иван Иванович']],
                    'signer_name_genitive' => $genitive('signer_name', 'Иванова Ивана Ивановича'),
                    'signer_position' => ['elementOptions' => ['placeholder' => 'Генеральный директор']],
                    'signer_position_genitive' => $genitive('signer_position', 'генерального директора'),
                    'signer_basis' => ['elementOptions' => ['placeholder' => 'Устава']],
                ] + (CmsContractor::hasSignerGenderColumn() ? [
                    // «действующего» / «действующей» of the preamble: nothing is guessed from the name.
                    'signer_gender' => ['class' => SelectField::class, 'items' => CmsContractor::signerGenders(), 'elementOptions' => ['prompt' => 'Не указан']],
                ] : []) + [
                    'doc_emails' => ['class' => TextareaField::class, 'elementOptions' => ['rows' => 2, 'placeholder' => 'docs@example.ru, buh@example.ru']],
                ],
            ],
        ];
    }

    /**
     * The script of the block: the notes follow the kind of the contractor,
     * and every genitive field gets the button «Из именительного».
     *
     * @param string $formName the form name of the model (the ids of its inputs)
     */
    public static function js(string $formName = 'cmscontractor'): string
    {
        $legal = CmsContractor::TYPE_LEGAL;

        return <<<JS
(function () {
    var prefix = '#{$formName}-';
    var notes = function () {
        var himself = $(prefix + 'contractor_type').val() !== '{$legal}';
        $('[data-sx-signer-note="legal"]').prop('hidden', himself);
        $('[data-sx-signer-note="himself"]').prop('hidden', !himself);
    };
    $('body').off('change.sxSigner').on('change.sxSigner', prefix + 'contractor_type', notes);
    notes();
    $('[data-sx-genitive-of]').each(function () {
        var field = $(this);
        if (field.data('sxGenitiveReady')) {
            return;
        }
        field.data('sxGenitiveReady', true);
        var button = $('<button type="button" class="btn btn-default btn-sm sx-signer-genitive-btn" style="margin-top: 4px;">Из именительного</button>');
        button.attr('title', 'Подставит значение из именительного падежа как заготовку: окончания поправьте сами');
        button.on('click', function () {
            var source = $.trim($(prefix + field.data('sxGenitiveOf')).val());
            if (source !== '') {
                field.val(source).trigger('change').focus();
            }
            return false;
        });
        field.after(button);
    });
})();
JS;
    }

    /**
     * Inside the handler of «Найти и заполнить» of the form (the variable
     * `companyData` is the answer): the signer found by DaData goes only into
     * empty fields.
     */
    public static function dadataJs(string $formName = 'cmscontractor'): string
    {
        return <<<JS
        if (companyData.signer) {
            $.each(companyData.signer, function (name, value) {
                var field = $('#{$formName}-' + name);
                if (field.length && $.trim(field.val()) === '') {
                    field.val(value);
                }
            });
        }
JS;
    }

    /** The rows of the card of a contractor: label => text; only what is filled. */
    public static function cardRows(CmsContractor $model): array
    {
        if (!CmsContractor::hasSignerColumns()) {
            return [];
        }
        $rows = [];
        $gender = CmsContractor::hasSignerGenderColumn() ? (string)$model->signer_gender : '';
        $acting = CmsContractor::signerActingWord($gender);
        $signer = trim(implode(', ', array_filter([trim((string)$model->signer_position), trim((string)$model->signer_name)])));
        if ($signer !== '') {
            $rows['Подписант'] = $signer;
        }
        $inFace = trim(implode(' ', array_filter([trim((string)$model->signer_position_genitive), trim((string)$model->signer_name_genitive)])));
        if ($inFace !== '') {
            $rows['В договоре'] = 'в лице '.$inFace.(trim((string)$model->signer_basis) !== '' ? ', '.$acting.' на основании '.trim((string)$model->signer_basis) : '');
        } elseif (trim((string)$model->signer_basis) !== '') {
            $rows['Действует на основании'] = trim((string)$model->signer_basis);
        }
        if ($gender !== '' && isset(CmsContractor::signerGenders()[$gender]) && ($signer !== '' || $inFace !== '')) {
            $rows['Род подписанта'] = CmsContractor::signerGenders()[$gender];
        }
        if ($emails = $model->getDocEmailList()) {
            $rows['Почты для документов'] = implode(', ', $emails);
        }

        return $rows;
    }
}
