<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\contract\template;

use skeeks\cms\models\CmsContract;

/**
 * A provider of the data of a kind of contracts — the extension point of the
 * templates (step Д2-2). The common marks (the contract, the sides) are the
 * core's; a project or a package adds its own — a list from its tables, a
 * tariff, a price — without changing the core.
 *
 * Registered by a code in `Skeeks::$contractDataProviders`; a kind of
 * contracts chooses one of the registered (`cms_contract_type.data_provider`).
 * The core has no provider of its own.
 *
 * Every method gets the acting employee: a provider reads its records by
 * their own visibility rule and never puts into the text what that employee
 * does not see (`$user === null` — system work without a person).
 */
interface ContractDataProviderInterface
{
    /** The name shown in the form of a kind of contracts. */
    public function name(): string;

    /**
     * The marks of the provider for the memo of who prepares a template.
     *
     * @return array mark name (without `${}`) => description; a mark of a table row is `<table>.<column>`
     */
    public function tags(): array;

    /**
     * The values of the provider's own marks for the contract.
     *
     * @param \skeeks\cms\models\User|null $user the acting employee
     * @return array mark name => string
     */
    public function values(CmsContract $contract, $user = null): array;

    /**
     * Rows of tables: the table row of the template that holds the marks of a
     * row is repeated for every row given.
     *
     * @param \skeeks\cms\models\User|null $user the acting employee
     * @return array table name => list of rows, a row is `mark name => string`
     *               (`['item' => [['item.n' => '1', 'item.name' => '…'], …]]`)
     */
    public function rows(CmsContract $contract, $user = null): array;

    /**
     * What the contract lacks to be generated, in the words of the provider.
     *
     * @param \skeeks\cms\models\User|null $user the acting employee
     * @return array list of `['text' => string, 'url' => string|null, 'blocking' => bool]`
     */
    public function missing(CmsContract $contract, $user = null): array;
}
