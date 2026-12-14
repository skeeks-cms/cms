<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contractor;

use skeeks\cms\models\CmsContractor;
use skeeks\yii2\dadataClient\models\PartyModel;
use yii\base\UserException;

/**
 * «Актуализировать данные» of a contractor (step Д2-2в): the empty fields of
 * the requisites are filled from DaData by the INN. A field a person has
 * filled is never replaced — the name, the address and the signer he typed
 * stay his; the signer goes by CmsContractor::fillSignerFromDadata().
 *
 * One code for the requisites of a client and for our own ones: the
 * controllers declare the action through
 * controllers\traits\ContractorDadataRefreshAction and answer only the
 * question «who may edit this contractor».
 */
class DadataRefresh
{
    const NO_SERVICE = 'Заполнение по ИНН недоступно: сервис данных о компаниях (DaData) не подключён на сайте.';
    const NO_INN = 'Нельзя заполнить данные: у контрагента не указан ИНН.';
    const WRONG_TYPE = 'Заполнение по ИНН работает только для организаций и ИП.';
    const SERVICE_FAILED = 'Сервис данных о компаниях сейчас недоступен. Попробуйте позже или заполните поля вручную.';
    const NOT_FOUND = 'По указанному ИНН DaData не нашла организацию или ИП.';
    const OTHER_TYPE = 'По этому ИНН DaData нашла запись другого типа (организация вместо ИП или наоборот). Проверьте ИНН и тип реквизитов.';
    const NOTHING = 'Изменений нет: все поля уже заполнены.';

    /** The requisites DaData gives besides the signer; each is taken only into an empty field. */
    const ATTRIBUTES = ['name', 'full_name', 'kpp', 'ogrn', 'registration_date', 'okpo', 'address', 'mailing_address', 'mailing_postcode',
        'last_name', 'first_name', 'patronymic'];

    /** DaData is connected on the site. */
    public static function available(): bool
    {
        return \Yii::$app->has('dadataClient');
    }

    /**
     * Why the action is not offered for this contractor; null — it is.
     * The right of the employee is another question, asked by the controller.
     */
    public static function denyReason(CmsContractor $contractor): ?string
    {
        if (!static::available()) {
            return static::NO_SERVICE;
        }
        if (!in_array($contractor->contractor_type, [CmsContractor::TYPE_LEGAL, CmsContractor::TYPE_INDIVIDUAL], true)) {
            return static::WRONG_TYPE;
        }
        if (trim((string)$contractor->inn) === '') {
            return static::NO_INN;
        }

        return null;
    }

    public static function isOffered(CmsContractor $contractor): bool
    {
        return static::denyReason($contractor) === null;
    }

    /**
     * Puts the values of DaData into the empty fields of the contractor (not saved).
     *
     * @return string[] the attributes that got a value
     */
    public static function fill(CmsContractor $contractor, PartyModel $party): array
    {
        $type = $party->type === 'LEGAL' ? CmsContractor::TYPE_LEGAL : ($party->type === 'INDIVIDUAL' ? CmsContractor::TYPE_INDIVIDUAL : null);
        if ($type === null || $type !== $contractor->contractor_type) {
            throw new UserException(static::OTHER_TYPE);
        }
        // The mapping of an answer to the fields is the one of the creation; here it is read from a blank record,
        // so nothing of the stored one is replaced.
        $blank = new CmsContractor();
        $blank->setAttributesFromDadata($party, true);
        // The rules of the model: a sole proprietor has no «Название», an organisation has no name parts of a person.
        $foreign = $type === CmsContractor::TYPE_LEGAL ? ['last_name', 'first_name', 'patronymic'] : ['name'];
        $filled = [];
        foreach (array_diff(static::ATTRIBUTES, $foreign) as $attribute) {
            if (!$contractor->hasAttribute($attribute) || trim((string)$contractor->{$attribute}) !== '' || trim((string)$blank->{$attribute}) === '') {
                continue;
            }
            $contractor->{$attribute} = $blank->{$attribute};
            $filled[] = $attribute;
        }
        $signer = CmsContractor::hasSignerColumns() ? CmsContractor::signerAttributes() : [];
        $before = $contractor->getAttributes($signer);
        $contractor->fillSignerFromDadata($party);
        foreach ($signer as $attribute) {
            if ((string)$contractor->{$attribute} !== (string)$before[$attribute]) {
                $filled[] = $attribute;
            }
        }

        return $filled;
    }

    /**
     * Asks DaData and saves what it filled — in one save: an error leaves the record as it was.
     *
     * @return string[] the attributes that were filled; empty — nothing to fill
     * @throws UserException a refusal with a text for the person
     */
    public static function run(CmsContractor $contractor): array
    {
        if ($reason = static::denyReason($contractor)) {
            throw new UserException($reason);
        }
        try {
            $found = \Yii::$app->dadataClient->suggest->findByIdParty(trim((string)$contractor->inn));
        } catch (\Throwable $e) {
            \Yii::warning('DaData: '.$e->getMessage(), __METHOD__);
            throw new UserException(static::SERVICE_FAILED);
        }
        if (!isset($found[0]) || !$found[0]) {
            throw new UserException(static::NOT_FOUND);
        }
        $filled = static::fill($contractor, new PartyModel($found[0]));
        if (!$filled) {
            return [];
        }
        // Only the filled fields are validated: an old record is not refused for a value nobody touched here.
        if (!$contractor->save(true, $filled)) {
            $errors = [];
            foreach ($contractor->getFirstErrors() as $attribute => $error) {
                $errors[] = $contractor->getAttributeLabel($attribute).': '.$error;
            }
            throw new UserException('Не удалось сохранить данные из DaData. '.implode('; ', $errors));
        }

        return $filled;
    }

    /** The answer of the action for the person: the filled fields by their labels, or why nothing changed. */
    public static function message(CmsContractor $contractor, array $filled): string
    {
        if ($filled) {
            return 'Заполнено из DaData: '.implode(', ', array_map(static fn($attribute) => $contractor->getAttributeLabel($attribute), $filled)).'.';
        }
        // A signer of the manager's own (by a power of attorney) keeps the empty position and basis: say why.
        $signer = CmsContractor::hasSignerColumns() && trim((string)$contractor->signer_name) !== ''
            && (trim((string)$contractor->signer_position) === '' || trim((string)$contractor->signer_basis) === '');

        return static::NOTHING.($signer ? ' Должность и основание подписанта DaData даёт только для руководителя — у другого подписанта их нужно вписать вручную.' : '');
    }
}
