<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Support;

use GraystackIT\MollieBilling\Contracts\PlanCountryCatalogInterface;
use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;
use GraystackIT\MollieBilling\Exceptions\PlanNotSoldInCountryException;

/**
 * One reading of "is this plan sold to a customer in that country" for every caller — the
 * counterpart of {@see AddonCountries}, by the same rules.
 *
 * Only moving *onto* a plan is judged: the plan a billable is on stays, also after the country
 * moved or the catalog narrowed.
 */
final class PlanCountries
{
    /**
     * The countries the plan is sold in; empty for "all".
     *
     * @return array<int, string>
     */
    public static function of(SubscriptionCatalogInterface $catalog, string $planCode): array
    {
        return $catalog instanceof PlanCountryCatalogInterface ? $catalog->planCountries($planCode) : [];
    }

    /** Whether the plan is sold in the country; a restricted one is not where the country is unknown. */
    public static function sells(SubscriptionCatalogInterface $catalog, string $planCode, ?string $country): bool
    {
        return CountryResolver::listCovers(self::of($catalog, $planCode), $country);
    }

    /**
     * Refuse a plan that is not sold in the country, unless it is the one already held.
     *
     * @throws PlanNotSoldInCountryException
     */
    public static function assertSold(SubscriptionCatalogInterface $catalog, string $planCode, ?string $country, ?string $heldPlanCode = null): void
    {
        if ($planCode !== $heldPlanCode && ! self::sells($catalog, $planCode, $country)) {
            throw new PlanNotSoldInCountryException($planCode, $country, $catalog->planName($planCode));
        }
    }
}
