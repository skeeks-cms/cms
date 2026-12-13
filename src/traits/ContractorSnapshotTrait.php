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
        return array_merge(['type', 'name', 'full_name', 'inn', 'kpp', 'ogrn', 'registration_date', 'address', 'mailing_postcode'],
            static::contractorSnapshotHasSigner() ? static::contractorSnapshotSignerFields() : []);
    }

    /**
     * The signer and the e-mails for documents (step Д2-1): fixed with the
     * rest of the requisites. They came later than the snapshot itself — a
     * snapshot written before has them empty and is read as before.
     *
     * @return string[]
     */
    public static function contractorSnapshotSignerFields(): array
    {
        return array_merge(static::contractorSnapshotSignerBaseFields(), static::contractorSnapshotHasSignerGender() ? ['signer_gender'] : []);
    }

    /** @return string[] the fields of step Д2-1: they are there or not all together */
    public static function contractorSnapshotSignerBaseFields(): array
    {
        return ['signer_name', 'signer_name_genitive', 'signer_position', 'signer_position_genitive', 'signer_basis', 'doc_emails'];
    }

    /**
     * The gender of the signer (step Д2-2а) came later than the signer: an
     * owner whose table may lack its column overrides. A snapshot written
     * before has it empty — «не указан».
     */
    public static function contractorSnapshotHasSignerGender(): bool
    {
        return true;
    }

    /** The owner has the columns of the signer for every prefix it keeps; an owner whose table may lack them overrides. */
    public static function contractorSnapshotHasSigner(): bool
    {
        return true;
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
        ] + (static::contractorSnapshotHasSigner() ? static::contractorSnapshotSignerValues($contractor) : []);
    }

    /** The signer and the e-mails of a contractor: field => value; a contractor without the columns gives nulls. */
    public static function contractorSnapshotSignerValues(CmsContractor $contractor): array
    {
        $values = [];
        foreach (static::contractorSnapshotSignerFields() as $field) {
            $values[$field] = $contractor->hasAttribute($field) ? $contractor->{$field} : null;
        }

        return $values;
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
