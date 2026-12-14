<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract\template;

use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractor;
use skeeks\cms\models\CmsContractTypeProperty;

/**
 * The marks of a template of a contract (`${name}`) and their values for a
 * contract — the one class both the memo of the templates section and the
 * generation read (step Д2-2).
 *
 * The values of a side come from the snapshot of the requisites when the
 * contract has one, otherwise from the live contractor (before the first
 * sending there is no snapshot). The snapshot does not keep the bank, the
 * mailing address and our ЭДО operator: these are read from the contractor.
 * An empty value is an empty string. Nothing is declined: the genitive of a
 * signer is what the manager typed, and «действующего» / «действующей» follows
 * the gender he chose (never guessed from the name).
 */
class ContractTags
{
    const SIDE_OUR = 'our';
    const SIDE_PARTY = 'party';

    /** A mark name: latin letters, digits, `_`, `.` (and `#N` of a repeated table row). */
    const NAME_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)*$/';

    /** The group of the memo with the additional fields of a kind (step Д2-3а). */
    const FIELDS_GROUP = 'Дополнительные поля вида';

    /**
     * @param CmsContractTypeProperty[] $properties the additional fields of the kind and the document of a template
     *                                              (CmsContractTypeProperty::forTemplate()): their marks `field.<code>`
     * @return array group title => [mark name => description]
     */
    public static function catalog(?ContractDataProviderInterface $provider = null, array $properties = []): array
    {
        $side = static function (string $prefix, string $whose) {
            return [
                $prefix.'.name' => 'Краткое название '.$whose.' («ООО «Ромашка», «ИП Иванов Иван Иванович»)',
                $prefix.'.full_name' => 'Полное название '.$whose,
                $prefix.'.inn' => 'ИНН',
                $prefix.'.kpp' => 'КПП',
                $prefix.'.ogrn' => 'ОГРН или ОГРНИП',
                $prefix.'.address' => 'Юридический адрес',
                $prefix.'.mailing_address' => 'Почтовый адрес',
                $prefix.'.signer' => 'Подписант: ФИО в именительном падеже («Иванов Иван Иванович»)',
                $prefix.'.signer_short' => 'Подписант: фамилия и инициалы для подписи («Иванов И. И.»)',
                $prefix.'.signer_genitive' => 'Подписант: ФИО в родительном падеже («Иванова Ивана Ивановича»)',
                $prefix.'.position' => 'Должность подписанта в именительном падеже',
                $prefix.'.position_genitive' => 'Должность подписанта в родительном падеже',
                $prefix.'.basis' => 'Основание полномочий в родительном падеже («Устава»)',
                $prefix.'.acting' => 'Слово «действующего» или «действующей» — по роду подписанта (не указан — «действующего»), для фразы «в лице …, действующего на основании …», собранной в шаблоне вручную',
                $prefix.'.emails' => 'Почты для обмена документами, через запятую',
                $prefix.'.bank_name' => 'Банк',
                $prefix.'.bik' => 'БИК',
                $prefix.'.account' => 'Расчётный счёт',
                $prefix.'.corr_account' => 'Корреспондентский счёт',
                $prefix.'.intro' => 'Готовая фраза преамбулы: название, ОГРН, ИНН, «в лице … действующего (действующей — по роду подписанта) на основании …» (у ИП — без «в лице»)',
                $prefix.'.requisites' => 'Блок реквизитов для раздела «Реквизиты сторон», несколько строк',
            ];
        };
        $catalog = [
            'Договор' => [
                'contract.number' => 'Номер договора',
                'contract.date' => 'Дата договора («10.12.2026»)',
                'contract.date_text' => 'Дата договора словами («10 декабря 2026 г.»)',
                'contract.start' => 'Начало действия',
                'contract.end' => 'Окончание действия (последний день)',
                'contract.subject' => 'Предмет договора',
                'parent.number' => 'Номер основного договора (в приложении и соглашении)',
                'parent.date' => 'Дата основного договора',
                'parent.date_text' => 'Дата основного договора словами',
            ],
            'Наша сторона' => $side(self::SIDE_OUR, 'нашей организации') + ['our.edo' => 'Наш оператор ЭДО'],
            'Контрагент' => $side(self::SIDE_PARTY, 'контрагента'),
        ];
        if ($properties) {
            $catalog[self::FIELDS_GROUP] = [];
            foreach ($properties as $property) {
                $catalog[self::FIELDS_GROUP][$property->tag] = trim((string)$property->name).(trim((string)$property->hint) !== '' ? ' — '.trim((string)$property->hint) : '');
            }
        }
        if ($provider && ($tags = $provider->tags())) {
            $catalog[$provider->name()] = $tags;
        }

        return $catalog;
    }

    /** @return string[] every mark name the core (the fields of the kind, the provider) knows */
    public static function names(?ContractDataProviderInterface $provider = null, array $properties = []): array
    {
        $names = [];
        foreach (self::catalog($provider, $properties) as $tags) {
            $names = array_merge($names, array_keys($tags));
        }

        return $names;
    }

    /**
     * The values of the common marks of a contract.
     *
     * @param \skeeks\cms\models\User|null $user the acting employee: the number and the date of the main
     *                                           contract are given only to who sees it
     * @return array mark name => string (every common mark is present)
     */
    public static function values(CmsContract $contract, $user = null): array
    {
        $values = [
            'contract.number' => trim((string)$contract->number),
            'contract.date' => self::date($contract->contract_date),
            'contract.date_text' => self::dateText($contract->contract_date),
            'contract.start' => CmsContract::formatDay($contract->start_at ? (int)$contract->start_at : null),
            'contract.end' => CmsContract::formatDay($contract->end_at ? (int)$contract->end_at : null),
            'contract.subject' => trim((string)$contract->subject),
            'parent.number' => '',
            'parent.date' => '',
            'parent.date_text' => '',
        ];
        if ($contract->parent_id && ($parent = self::parentOf($contract, $user))) {
            $values['parent.number'] = trim((string)$parent->number);
            $values['parent.date'] = self::date($parent->contract_date);
            $values['parent.date_text'] = self::dateText($parent->contract_date);
        }
        $values += self::sideValues(self::SIDE_OUR, $contract->getOurRequisites(), $contract->ourContractor);
        $values += self::sideValues(self::SIDE_PARTY, $contract->getPartyRequisites(), $contract->contractor);
        $our = $contract->ourContractor;
        $values['our.edo'] = $our && $our->hasAttribute('edo_operator') ? \skeeks\cms\edo\EdoOperators::name($our->edo_operator) : '';
        // Д2-3а: the additional fields of the kind — `field.<code>`, the value as its form element gives a text.
        foreach ($contract->getTypePropertyTexts() as $code => $text) {
            $values[CmsContractTypeProperty::TAG_PREFIX.$code] = $text;
        }

        return array_map(static fn($value) => (string)$value, $values);
    }

    /** The main contract of a child document as the acting employee may read it (system work reads any). */
    public static function parentOf(CmsContract $contract, $user = null): ?CmsContract
    {
        if (!$contract->parent_id) {
            return null;
        }

        return $user ? $contract->visibleParent($user) : CmsContract::findOne((int)$contract->parent_id);
    }

    /**
     * @param array              $requisites CmsContract::getOurRequisites() / getPartyRequisites()
     * @param CmsContractor|null $live       the contractor itself: the bank and the mailing address are not in the snapshot
     */
    public static function sideValues(string $prefix, array $requisites, ?CmsContractor $live = null): array
    {
        $get = static fn(string $field) => trim((string)($requisites[$field] ?? ''));
        $bank = self::bank($live);
        $emails = array_values(array_filter(preg_split('/[\s,;]+/u', $get('doc_emails')) ?: []));
        $mailing = $live ? trim(implode(', ', array_filter([trim((string)$live->mailing_postcode), trim((string)$live->mailing_address)]))) : '';
        $values = [
            'name' => $get('name'),
            'full_name' => $get('full_name') ?: $get('name'),
            'inn' => $get('inn'),
            'kpp' => $get('kpp'),
            'ogrn' => $get('ogrn'),
            'address' => $get('address'),
            'mailing_address' => $mailing,
            'signer' => $get('signer_name'),
            'signer_short' => self::shortName($get('signer_name')),
            'signer_genitive' => $get('signer_name_genitive'),
            'position' => $get('signer_position'),
            'position_genitive' => $get('signer_position_genitive'),
            'basis' => $get('signer_basis'),
            // The gender is not told (and in a snapshot written before the field) — «действующего».
            'acting' => CmsContractor::signerActingWord($get('signer_gender')),
            'emails' => implode(', ', $emails),
            'bank_name' => $bank ? trim((string)$bank->bank_name) : '',
            'bik' => $bank ? trim((string)$bank->bic) : '',
            'account' => $bank ? trim((string)$bank->checking_account) : '',
            'corr_account' => $bank ? trim((string)$bank->correspondent_account) : '',
        ];
        $type = $get('type');
        $values['intro'] = self::intro($type, $values);
        $values['requisites'] = self::requisites($type, $values);
        $result = [];
        foreach ($values as $name => $value) {
            $result[$prefix.'.'.$name] = $value;
        }

        return $result;
    }

    /**
     * The phrase of the preamble. An organisation: «<полное название>, ОГРН …,
     * ИНН …, в лице <должность> <ФИО>, действующего на основании <основание>»
     * («действующей» for a signer whose gender is «женский» — `acting`);
     * a sole proprietor signs himself — no «в лице» unless a signer is named
     * (a representative). Empty parts are left out. The genitive is the
     * manager's text; with an empty one the phrase has no «в лице».
     */
    public static function intro(string $type, array $v): string
    {
        $isLegal = $type === CmsContractor::TYPE_LEGAL;
        $name = $v['full_name'] ?: $v['name'];
        if ($type === CmsContractor::TYPE_INDIVIDUAL) {
            $name = preg_replace('/^ИП\s+/u', 'Индивидуальный предприниматель ', $name);
        }
        $parts = [$name];
        if ($v['ogrn'] !== '') {
            $parts[] = ($type === CmsContractor::TYPE_INDIVIDUAL ? 'ОГРНИП ' : 'ОГРН ').$v['ogrn'];
        }
        if ($v['inn'] !== '') {
            $parts[] = 'ИНН '.$v['inn'];
        }
        $person = trim($v['position_genitive'].' '.$v['signer_genitive']);
        // A sole proprietor named as his own signer is still «сам»: only another person is «в лице».
        if ($person !== '' && ($isLegal || $v['position_genitive'] !== '' || $v['basis'] !== '')) {
            $parts[] = 'в лице '.$person.($v['basis'] !== '' ? ', '.($v['acting'] ?? CmsContractor::signerActingWord(null)).' на основании '.$v['basis'] : '');
        }

        return implode(', ', array_filter($parts, static fn($part) => trim((string)$part) !== ''));
    }

    /** The block of the requisites: lines without the empty ones. */
    public static function requisites(string $type, array $v): string
    {
        $isLegal = $type === CmsContractor::TYPE_LEGAL;
        $lines = [$v['full_name'] ?: $v['name']];
        $ids = array_filter([
            $v['inn'] !== '' ? 'ИНН '.$v['inn'] : '',
            $isLegal && $v['kpp'] !== '' ? 'КПП '.$v['kpp'] : '',
        ]);
        $lines[] = implode(', ', $ids);
        $lines[] = $v['ogrn'] !== '' ? ($type === CmsContractor::TYPE_INDIVIDUAL ? 'ОГРНИП ' : 'ОГРН ').$v['ogrn'] : '';
        $lines[] = $v['address'] !== '' ? 'Адрес: '.$v['address'] : '';
        $lines[] = $v['mailing_address'] !== '' && $v['mailing_address'] !== $v['address'] ? 'Почтовый адрес: '.$v['mailing_address'] : '';
        $lines[] = $v['account'] !== '' ? 'Р/с '.$v['account'].($v['bank_name'] !== '' ? ' в '.$v['bank_name'] : '') : '';
        $lines[] = $v['corr_account'] !== '' ? 'К/с '.$v['corr_account'] : '';
        $lines[] = $v['bik'] !== '' ? 'БИК '.$v['bik'] : '';
        $lines[] = $v['emails'] !== '' ? 'E-mail: '.$v['emails'] : '';

        return implode("\n", array_filter($lines, static fn($line) => trim((string)$line) !== ''));
    }

    /** «Иванов Иван Иванович» → «Иванов И. И.»; anything else is kept as typed. */
    public static function shortName(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) < 2 || count($parts) > 3) {
            return trim($name);
        }
        $short = array_shift($parts);
        foreach ($parts as $part) {
            $short .= ' '.mb_strtoupper(mb_substr($part, 0, 1)).'.';
        }

        return $short;
    }

    /** The bank of the requisites: the first active one. */
    private static function bank(?CmsContractor $contractor)
    {
        if (!$contractor || $contractor->isNewRecord) {
            return null;
        }

        return $contractor->getBanks()->andWhere(['is_active' => 1])->limit(1)->one();
    }

    /** `Y-m-d` → «10.12.2026». */
    public static function date($value): string
    {
        $date = self::parse($value);

        return $date ? $date->format('d.m.Y') : '';
    }

    /** `Y-m-d` → «10 декабря 2026 г.». */
    public static function dateText($value): string
    {
        $date = self::parse($value);
        if (!$date) {
            return '';
        }
        $months = [1 => 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'];

        return (int)$date->format('j').' '.$months[(int)$date->format('n')].' '.$date->format('Y').' г.';
    }

    private static function parse($value): ?\DateTimeImmutable
    {
        $value = trim((string)$value);
        if ($value === '' || strpos($value, '0000') === 0) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));

        return $date ?: null;
    }
}
