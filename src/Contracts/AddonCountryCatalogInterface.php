<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Contracts;

/**
 * The countries an addon is sold in.
 *
 * A separate interface for the reason {@see AddonQuantityCatalogInterface} is one: a catalog of
 * the app's own keeps compiling on upgrade, and without it every addon is sold everywhere, as
 * before. Read it through {@see \GraystackIT\MollieBilling\Support\AddonCountries} instead of an
 * `instanceof` at every call site.
 *
 * Config shape (`config/mollie-billing-plans.php`):
 *
 *     'addons' => ['fiscal-signature' => ['countries' => ['AT'], …]]   // missing or [] = everywhere
 */
interface AddonCountryCatalogInterface
{
    /**
     * ISO 3166-1 alpha-2 codes of the countries the addon is sold in; empty for "all".
     *
     * @return array<int, string>
     */
    public function addonCountries(string $addonCode): array;
}
