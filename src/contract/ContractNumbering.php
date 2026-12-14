<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract;

use skeeks\cms\models\CmsContract;
use skeeks\cms\models\CmsContractTemplate;
use skeeks\cms\models\CmsContractType;

/**
 * The numbers of contracts (step Д2-3).
 *
 * - The format and the reset are set at the kind (`number_format`,
 *   `number_prefix`, `number_reset`); by default `{prefix}-{year}-{n}` with
 *   the count started anew every year.
 * - A main contract: the counter `cms_contract_counter` — one row per kind,
 *   our requisites and year (0 for a count that is not reset). The year is
 *   the one of the date of the contract, not of the day the record is made.
 * - A child document (an appendix, an agreement): 1, 2, 3… inside its parent
 *   by its `child_kind` — no counter row, the row of the parent is locked.
 * - assign() gives the next free number inside the transaction of its caller:
 *   the counter row (the parent row for a child) stays locked until the
 *   commit, so two creations made at once never get one number, and a
 *   creation rolled back spends none. A number already taken (typed by hand
 *   earlier) is passed over. A removed draft does not give its number back.
 * - peek() is a hint: nothing is reserved and nothing is spent.
 * - A number typed by hand that reads as a number of the format moves the
 *   counter up to it (catchUp()), never down.
 *
 * The values of the counter are not a part of any record: no column of a
 * list, no journal entry. What a person learns is the next number of a kind
 * (who may create contracts of it) and «есть / нет» of a repeat.
 */
class ContractNumbering
{
    const FORMAT_DEFAULT = '{prefix}-{year}-{n}';
    const RESET_YEAR = 'year';
    const RESET_NONE = 'none';

    const NOT_MIGRATED_ERROR = 'Нумерация договоров появится после обновления базы данных (миграции CRM).';
    const NO_NUMBER_ERROR = 'Номер присваивается черновику без номера.';

    /** A number already taken is passed over; a guard against an endless walk. */
    const SKIP_LIMIT = 10000;

    /** @var bool|null */
    private static $_ready;

    public static function instance(): self
    {
        // Through the container: a project may replace the class.
        return \Yii::$container->get(self::class);
    }

    /** The columns of the kind and the table of the counters are all there (m261214_100000). */
    public static function ready(): bool
    {
        if (self::$_ready === null) {
            $db = \Yii::$app->db;
            $type = CmsContract::ready() ? $db->getTableSchema(CmsContractType::tableName()) : null;
            $counter = $db->getTableSchema(self::counterTable());
            self::$_ready = $type !== null && $counter !== null
                && !array_diff(['number_format', 'number_prefix', 'number_reset'], array_keys($type->columns))
                && !array_diff(['cms_contract_type_id', 'our_contractor_id', 'year', 'value'], array_keys($counter->columns));
        }

        return self::$_ready;
    }

    public static function resetReady(): void
    {
        self::$_ready = null;
    }

    public static function counterTable(): string
    {
        return '{{%cms_contract_counter}}';
    }

    /** @return array `number_reset` => label */
    public static function resets(): array
    {
        return [self::RESET_YEAR => 'Каждый год с начала', self::RESET_NONE => 'Сквозная, без сброса'];
    }

    /** @return array placeholder => what it is (the memo of the form of a kind) */
    public static function placeholders(): array
    {
        return [
            '{prefix}' => 'префикс вида (поле «Префикс»); пустой префикс пропускается вместе с разделителем после него',
            '{year}' => 'год договора четырьмя цифрами — 2026',
            '{yy}' => 'год договора двумя цифрами — 26',
            '{n}' => 'порядковый номер — 1, 2, 3…',
            '{n:4}' => 'порядковый номер, дополненный нулями до указанной длины — 0001',
        ];
    }

    /** Why the format is wrong; null — it may be used. An empty one is the default. */
    public static function formatError(?string $format): ?string
    {
        $format = trim((string)$format);
        if ($format === '') {
            return null;
        }
        if (mb_strlen($format) > 64) {
            return 'Формат номера не длиннее 64 знаков.';
        }
        preg_match_all('~\{([^{}]*)\}~u', $format, $found);
        $numbers = 0;
        foreach ($found[1] as $name) {
            if (preg_match('~^n(?::([1-9]))?$~', $name)) {
                $numbers++;
            } elseif (!in_array($name, ['prefix', 'year', 'yy'], true)) {
                return 'В формате неизвестная подстановка {'.$name.'}. Можно: {prefix}, {year}, {yy}, {n} и {n:4} (число — длина с нулями, от 1 до 9).';
            }
        }
        if (strpbrk(preg_replace('~\{[^{}]*\}~u', '', $format), '{}') !== false) {
            return 'В формате лишняя фигурная скобка: подстановки пишутся как {prefix}, {year}, {n}.';
        }
        if ($numbers !== 1) {
            return $numbers ? 'Подстановка порядкового номера {n} в формате должна быть одна.' : 'В формате нет порядкового номера: добавьте {n}.';
        }

        return null;
    }

    public function formatOf(?CmsContractType $type): string
    {
        $format = $type && self::ready() ? trim((string)$type->number_format) : '';

        return $format !== '' && self::formatError($format) === null ? $format : self::FORMAT_DEFAULT;
    }

    public function resetOf(?CmsContractType $type): string
    {
        return $type && self::ready() && (string)$type->number_reset === self::RESET_NONE ? self::RESET_NONE : self::RESET_YEAR;
    }

    /** The year of a contract: of its date; a contract without a date — of today. */
    public function yearOf(CmsContract $contract): int
    {
        $date = trim((string)$contract->contract_date);
        if (preg_match('~^(\d{4})-\d{2}-\d{2}~', $date, $m) && (int)$m[1] > 0) {
            return (int)$m[1];
        }

        return (int)(new \DateTimeImmutable('now', CmsContract::dayTimeZone()))->format('Y');
    }

    /** The year of the counter row: 0 when the count of the kind is not reset. */
    public function counterYear(CmsContract $contract): int
    {
        return $this->resetOf($contract->contractType) === self::RESET_NONE ? 0 : $this->yearOf($contract);
    }

    /** The number №$n of a kind for a contract of the year $year. */
    public function format(?CmsContractType $type, int $year, int $n): string
    {
        [$format, $prefix] = $this->resolved($type);
        $number = strtr($format, ['{prefix}' => $prefix, '{year}' => sprintf('%04d', $year), '{yy}' => sprintf('%02d', $year % 100)]);

        return trim(preg_replace_callback('~\{n(?::([1-9]))?\}~', static fn($m) => isset($m[1]) ? str_pad((string)$n, (int)$m[1], '0', STR_PAD_LEFT) : (string)$n, $number));
    }

    /**
     * The count of a number typed by hand when it reads as a number of the
     * format of the kind (with its prefix; with the year of the contract when
     * the count is reset every year); null — it is some other number.
     */
    public function parse(?CmsContractType $type, string $number, int $year): ?int
    {
        [$format, $prefix] = $this->resolved($type);
        $byYear = $this->resetOf($type) === self::RESET_YEAR;
        $pattern = '';
        foreach (preg_split('~(\{[^{}]*\})~u', $format, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $part) {
            if ($part === '{prefix}') {
                $pattern .= preg_quote($prefix, '~');
            } elseif ($part === '{year}') {
                $pattern .= $byYear ? sprintf('%04d', $year) : '\d{4}';
            } elseif ($part === '{yy}') {
                $pattern .= $byYear ? sprintf('%02d', $year % 100) : '\d{2}';
            } elseif (preg_match('~^\{n(?::([1-9]))?\}$~', $part, $m)) {
                $pattern .= isset($m[1]) ? '(\d{'.(int)$m[1].',9})' : '(\d{1,9})';
            } else {
                $pattern .= preg_quote($part, '~');
            }
        }

        return preg_match('~^'.$pattern.'$~u', trim($number), $m) && (int)$m[1] > 0 ? (int)$m[1] : null;
    }

    /** [the format with an empty prefix taken out, the prefix] */
    private function resolved(?CmsContractType $type): array
    {
        $format = $this->formatOf($type);
        $prefix = $type && self::ready() ? trim((string)$type->number_prefix) : '';
        if ($prefix === '') {
            // «{prefix}-{year}-{n}» of a kind without a prefix is «2026-1», not «-2026-1».
            $format = preg_replace('~\{prefix\}[-/_. ]?~u', '', $format);
        }

        return [$format, $prefix];
    }

    /**
     * The CRM numbers this contract itself when it is created: a contract
     * made from a template — its kind (and its `child_kind`) has a template
     * offered to it. Without one the number is typed by a person and the form
     * only hints the next one.
     */
    public function isAuto(CmsContract $contract): bool
    {
        return self::ready() && $contract->cms_contract_type_id && CmsContractTemplate::ready() && (bool)CmsContractTemplate::forContract($contract);
    }

    /** The next free number as a hint: nothing is reserved; null — the numbering is off or the contract has no kind. */
    public function peek(CmsContract $contract): ?string
    {
        if (!self::ready() || !$contract->cms_contract_type_id) {
            return null;
        }
        if ($contract->parent_id) {
            return (string)$this->freeChildNumber($contract);
        }
        $year = $this->yearOf($contract);

        return $this->freeNumber($contract, (int)$this->counterValue($contract) + 1, $year)[1];
    }

    /**
     * The next free number, taken: the counter is moved and its row stays
     * locked until the transaction of the caller ends (the method opens its
     * own when there is none). The contract itself is not saved here.
     */
    public function assign(CmsContract $contract): string
    {
        if (!self::ready()) {
            throw new ContractException(self::NOT_MIGRATED_ERROR);
        }
        if (!$contract->cms_contract_type_id) {
            throw new ContractException('Выберите вид договора.');
        }
        $db = \Yii::$app->db;
        if (!$db->getTransaction()) {
            $transaction = $db->beginTransaction();
            try {
                $number = $this->assign($contract);
                $transaction->commit();

                return $number;
            } catch (\Throwable $e) {
                $transaction->rollBack();
                throw $e;
            }
        }
        if ($contract->parent_id) {
            // The documents of one contract are numbered one after another: the row of the parent is the lock.
            $db->createCommand('SELECT id FROM '.$db->quoteTableName(CmsContract::tableName()).' WHERE id = :id FOR UPDATE', [':id' => (int)$contract->parent_id])->queryScalar();

            return (string)$this->freeChildNumber($contract);
        }
        $key = $this->counterKey($contract);
        $table = $db->quoteTableName(self::counterTable());
        // One statement makes the row or moves it, and leaves it locked: a second creation waits here.
        $db->createCommand('INSERT INTO '.$table.' (cms_contract_type_id, our_contractor_id, year, value) VALUES (:type, :our, :year, 1)'
            .' ON DUPLICATE KEY UPDATE value = value + 1', $key)->execute();
        $value = (int)$db->createCommand('SELECT value FROM '.$table.' WHERE cms_contract_type_id = :type AND our_contractor_id = :our AND year = :year', $key)->queryScalar();
        [$n, $number] = $this->freeNumber($contract, $value, $this->yearOf($contract));
        if ($n !== $value) {
            $db->createCommand('UPDATE '.$table.' SET value = :value WHERE cms_contract_type_id = :type AND our_contractor_id = :our AND year = :year',
                $key + [':value' => $n])->execute();
        }

        return $number;
    }

    /**
     * The number of the contract was typed by hand: when it reads as a number
     * of the format and its count is above the counter, the counter follows —
     * the next number given by the CRM comes after it. Never moves it back.
     */
    public function catchUp(CmsContract $contract): void
    {
        $number = trim((string)$contract->number);
        if (!self::ready() || $contract->parent_id || $number === '' || !$contract->cms_contract_type_id) {
            return;
        }
        $n = $this->parse($contract->contractType, $number, $this->yearOf($contract));
        if ($n === null) {
            return;
        }
        $db = \Yii::$app->db;
        $db->createCommand('INSERT INTO '.$db->quoteTableName(self::counterTable()).' (cms_contract_type_id, our_contractor_id, year, value) VALUES (:type, :our, :year, :value)'
            .' ON DUPLICATE KEY UPDATE value = GREATEST(value, :again)', $this->counterKey($contract) + [':value' => $n, ':again' => $n])->execute();
    }

    /** The stored value of the counter of the contract's kind, requisites and year; 0 without a row. */
    public function counterValue(CmsContract $contract): int
    {
        if (!self::ready() || $contract->parent_id || !$contract->cms_contract_type_id) {
            return 0;
        }

        return (int)(new \yii\db\Query())->select('value')->from(self::counterTable())->where([
            'cms_contract_type_id' => (int)$contract->cms_contract_type_id,
            'our_contractor_id' => (int)$contract->our_contractor_id,
            'year' => $this->counterYear($contract),
        ])->scalar();
    }

    private function counterKey(CmsContract $contract): array
    {
        return [':type' => (int)$contract->cms_contract_type_id, ':our' => (int)$contract->our_contractor_id, ':year' => $this->counterYear($contract)];
    }

    /** From $n up: the first count whose number no other contract of the kind and requisites has. @return array [int, string] */
    private function freeNumber(CmsContract $contract, int $n, int $year): array
    {
        $type = $contract->contractType;
        for ($i = 0; $i < self::SKIP_LIMIT; $i++, $n++) {
            $number = $this->format($type, $year, $n);
            if (!$this->isTaken($contract, $number)) {
                return [$n, $number];
            }
        }
        throw new ContractException('Не удалось подобрать свободный номер договора: проверьте формат номера у вида.');
    }

    /** Another main contract of the same kind, our requisites and site has this number (all contracts are asked, the answer is yes or no). */
    public function isTaken(CmsContract $contract, string $number): bool
    {
        $query = CmsContract::find()->andWhere(['parent_id' => null, 'cms_contract_type_id' => (int)$contract->cms_contract_type_id, 'number' => $number])
            ->andWhere(['our_contractor_id' => $contract->our_contractor_id ?: null])
            ->andFilterWhere(['cms_site_id' => $contract->cms_site_id ?: null]);
        if (!$contract->isNewRecord) {
            $query->andWhere(['!=', 'id', (int)$contract->id]);
        }

        return $query->exists();
    }

    /** The next number of a child document inside its parent: above the largest plain number of its kind, and free. */
    private function freeChildNumber(CmsContract $contract): int
    {
        $query = CmsContract::find()->select('number')->andWhere(['parent_id' => (int)$contract->parent_id, 'child_kind' => $contract->child_kind]);
        if (!$contract->isNewRecord) {
            $query->andWhere(['!=', 'id', (int)$contract->id]);
        }
        $max = 0;
        foreach ($query->column() as $number) {
            $number = trim((string)$number);
            if (preg_match('~^\d{1,9}$~', $number)) {
                $max = max($max, (int)$number);
            }
        }

        return $max + 1;
    }
}
