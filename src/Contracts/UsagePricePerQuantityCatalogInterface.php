<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Contracts;

/**
 * A catalog that can price overage per quantity — "10 cents per 100,000 tokens" — and so
 * below one minor unit each, which {@see SubscriptionCatalogInterface::usageOveragePrice()}
 * cannot express: it answers in whole minor units per unit.
 *
 * Separate from SubscriptionCatalogInterface so a catalog of your own keeps compiling;
 * without it every price is per unit, as before.
 */
interface UsagePricePerQuantityCatalogInterface
{
    /**
     * The price in minor units for `per` units, or null when this (plan, interval, type)
     * states no price per quantity — `usageOveragePrice()` answers for it then.
     *
     * @return array{price:int, per:int}|null
     */
    public function usageOveragePricePerQuantity(string $planCode, ?string $interval, string $usageType): ?array;
}
