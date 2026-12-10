<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\traits;

use skeeks\cms\models\CmsContractor;

/**
 * A snapshot of the requisites of a contractor inside a record (a contract):
 * the columns `<prefix>_type`, `_name`, `_full_name`, `_inn`, `_kpp`, `_ogrn`,
 * `_registration_date`, `_address`, `_mailing_postcode` keep what the
 * contractor was at the moment the record fixed it, so a later change of the
 * contractor never rewrites a signed document. The set is the one of
 * skeeks/cms-shop ShopDocument::fillContractorSnapshot() (its prefix there is
 * `seller_contractor` / `buyer_contractor`).
 *
 * The owner decides when to fix a snapshot (fillContractorSnapshot()) and
 * reads through contractorSnapshot(): the snapshot, otherwise the live record.
 */
trait ContractorSnapshotTrait
{
    /** @return string[] the suffixes of the snapshot columns */
    public static function contractorSnapshotFields(): array
    {
        return ['type', 'name', 'full_name', 'inn', 'kpp', 'ogrn', 'registration_date', 'address', 'mailing_postcode'];
    }

    /** @return string[] the snapshot columns of a prefix */
    public static function contractorSnapshotAttributes(string $prefix): array
    {
        return array_map(static fn(string $field) => $prefix.'_'.$field, static::contractorSnapshotFields());
    }

    /** The requisites of a contractor as the snapshot keeps them: field => value. */
    public static function contractorSnapshotValues(CmsContractor $contractor): array
    {
        $short = (string)$contractor->asShortText;

        return [
            'type' => $contractor->contractor_type,
            'name' => $short,
            'full_name' => $contractor->contractor_type === CmsContractor::TYPE_LEGAL ? ($contractor->full_name ?: $short) : $short,
            'inn' => $contractor->inn,
            'kpp' => $contractor->kpp,
            'ogrn' => $contractor->ogrn,
            'registration_date' => $contractor->hasAttribute('registration_date') ? ($contractor->registration_date ?: null) : null,
            'address' => $contractor->address,
            'mailing_postcode' => $contractor->mailing_postcode,
        ];
    }

    /** Writes the snapshot of $contractor into the `<prefix>_*` attributes; nothing without a contractor. */
    public function fillContractorSnapshot(string $prefix, ?CmsContractor $contractor = null): void
    {
        if (!$contractor) {
            return;
        }
        foreach (static::contractorSnapshotValues($contractor) as $field => $value) {
            $this->{$prefix.'_'.$field} = $value === '' ? null : $value;
        }
    }

    public function clearContractorSnapshot(string $prefix): void
    {
        foreach (static::contractorSnapshotAttributes($prefix) as $attribute) {
            $this->{$attribute} = null;
        }
    }

    /** The record keeps a snapshot of this side. */
    public function hasContractorSnapshot(string $prefix): bool
    {
        return trim((string)$this->{$prefix.'_name'}) !== '';
    }

    /**
     * The requisites to show and print: the snapshot, otherwise the live
     * contractor; an empty array without both. `is_snapshot` tells which.
     *
     * @return array field => value, plus is_snapshot
     */
    public function contractorSnapshot(string $prefix, ?CmsContractor $live = null): array
    {
        if ($this->hasContractorSnapshot($prefix)) {
            $values = ['is_snapshot' => true];
            foreach (static::contractorSnapshotFields() as $field) {
                $values[$field] = $this->{$prefix.'_'.$field};
            }

            return $values;
        }

        return $live ? ['is_snapshot' => false] + static::contractorSnapshotValues($live) : [];
    }
}
