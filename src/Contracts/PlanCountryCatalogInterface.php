<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Contracts;

/**
 * The countries a plan is sold in.
 *
 * A separate interface for the reason {@see AddonCountryCatalogInterface} is one: a catalog of
 * the app's own keeps compiling on upgrade, and without it every plan is sold everywhere, as
 * before. Read it through {@see \GraystackIT\MollieBilling\Support\PlanCountries} instead of an
 * `instanceof` at every call site.
 *
 * Config shape (`config/mollie-billing-plans.php`):
 *
 *     'plans' => ['austria' => ['countries' => ['AT'], …]]   // missing or [] = everywhere
 */
interface PlanCountryCatalogInterface
{
    /**
     * ISO 3166-1 alpha-2 codes of the countries the plan is sold in; empty for "all".
     *
     * @return array<int, string>
     */
    public function planCountries(string $planCode): array;
}
