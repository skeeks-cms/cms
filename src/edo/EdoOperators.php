<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\edo;

/**
 * The operators of electronic document exchange (ЭДО) — one list for the
 * whole CRM: contracts use it today, acts, УПД, bills and the integration
 * with operators will use the same codes. A list in code, not a table: the
 * set changes rarely and an integration is bound to a code.
 *
 * A stored value is either a code of this list or a free text — the name of
 * an operator that is not in the list («Другой»). Values typed before the
 * list existed («диадок», «Контур», «saby») are matched to a code when they
 * are read (resolve()), so nothing needs to be rewritten and nothing is lost;
 * what is written now goes through normalize() and is stored as a code.
 */
class EdoOperators
{
    const DIADOC = 'diadoc';
    const SBIS = 'sbis';
    const ASTRAL = 'astral';
    const TAXCOM = 'taxcom';
    const ONE_C = '1c-edo';
    /** «Другой»: an operator outside the list — the stored value is its name. */
    const OTHER = 'other';

    /** @return array code => name: the operators of the list, without «Другой» */
    public static function names(): array
    {
        return [
            self::DIADOC => 'Контур.Диадок',
            self::SBIS => 'СБИС (Saby)',
            self::ASTRAL => 'Калуга Астрал',
            self::TAXCOM => 'Такском',
            self::ONE_C => '1С-ЭДО',
        ];
    }

    /** @return array code => name for a select, «Другой» last */
    public static function options(): array
    {
        return self::names() + [self::OTHER => 'Другой'];
    }

    /**
     * The spellings an operator is recognized by, compared without case,
     * spaces and punctuation («ё» as «е»).
     *
     * @return array code => string[]
     */
    protected static function aliases(): array
    {
        return [
            self::DIADOC => ['диадок', 'diadoc', 'diadok', 'контур', 'kontur'],
            self::SBIS => ['сбис', 'sbis', 'saby', 'сабы', 'саби', 'тензор', 'tensor'],
            self::ASTRAL => ['астрал', 'astral'],
            self::TAXCOM => ['такском', 'taxcom', 'takskom'],
            // «1С» in both alphabets, with «ЭДО» or alone.
            self::ONE_C => ['1сэдо', '1cэдо', '1cedo', '1сedo', '1с', '1c'],
        ];
    }

    private static function key(string $value): string
    {
        return (string)preg_replace('~[^\p{L}\p{N}]+~u', '', str_replace('ё', 'е', mb_strtolower($value)));
    }

    /**
     * The code a stored or typed value means: a code of the list, OTHER for
     * any other text, null for an empty value. The word «other» alone is no
     * operator — «Другой» needs a name.
     */
    public static function code($value): ?string
    {
        $value = trim((string)$value);
        if ($value === '' || $value === self::OTHER) {
            return null;
        }
        if (isset(self::names()[$value])) {
            return $value;
        }
        $key = self::key($value);
        if ($key === '') {
            return null;
        }
        foreach (self::names() as $code => $name) {
            if ($key === self::key($name)) {
                return $code;
            }
        }
        foreach (self::aliases() as $code => $aliases) {
            foreach ($aliases as $alias) {
                if (mb_strpos($key, $alias) !== false) {
                    return $code;
                }
            }
        }

        return self::OTHER;
    }

    /**
     * What is stored: the code of a recognized operator, the trimmed name of
     * another one, null for an empty value.
     */
    public static function normalize($value): ?string
    {
        $code = self::code($value);
        if ($code === null) {
            return null;
        }

        return $code === self::OTHER ? trim((string)$value) : $code;
    }

    /** The name shown to a person: of the list, or the stored text of another operator; '' for an empty value. */
    public static function name($value): string
    {
        $code = self::code($value);
        if ($code === null) {
            return '';
        }

        return $code === self::OTHER ? trim((string)$value) : self::names()[$code];
    }

    /**
     * A value as an answer of an API or a form: the code and the name.
     *
     * @return array{code: string|null, name: string}
     */
    public static function resolve($value): array
    {
        return ['code' => self::code($value), 'name' => self::name($value)];
    }

    /**
     * The value of a form that has a select of options() and a name field
     * for «Другой»: what to store. «Другой» without a name is no operator.
     *
     * @param string|null $choice a code, OTHER, or a free text (an API passes one)
     * @param string|null $otherName the name typed for «Другой»
     */
    public static function fromForm($choice, $otherName = null): ?string
    {
        return trim((string)$choice) === self::OTHER ? self::normalize($otherName) : self::normalize($choice);
    }
}
