<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Contracts;

/**
 * The countries a feature is unlocked in.
 *
 * A separate interface for the reason {@see AddonCountryCatalogInterface} is one: a catalog of
 * the app's own keeps compiling on upgrade, and without it every feature unlocks everywhere, as
 * before. Read it through {@see \GraystackIT\MollieBilling\Support\FeatureCountries}.
 *
 * Config shape (`config/mollie-billing-plans.php`):
 *
 *     'features' => ['fiscal-export' => ['countries' => ['AT'], …]]   // missing or [] = everywhere
 */
interface FeatureCountryCatalogInterface
{
    /**
     * ISO 3166-1 alpha-2 codes of the countries the feature is unlocked in; empty for "all".
     *
     * @return array<int, string>
     */
    public function featureCountries(string $featureKey): array;
}
