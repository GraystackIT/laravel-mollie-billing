<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Support;

use GraystackIT\MollieBilling\Contracts\FeatureCountryCatalogInterface;
use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;

/**
 * One reading of "is this feature unlocked in that country", for the gate and for every list a
 * customer reads.
 *
 * Unlike a plan or an addon ({@see PlanCountries}, {@see AddonCountries}) a feature is not
 * booked, so there is nothing held to protect: the country the billable has now decides.
 */
final class FeatureCountries
{
    /**
     * The countries the feature is unlocked in; empty for "all".
     *
     * @return array<int, string>
     */
    public static function of(SubscriptionCatalogInterface $catalog, string $featureKey): array
    {
        return $catalog instanceof FeatureCountryCatalogInterface ? $catalog->featureCountries($featureKey) : [];
    }

    /**
     * The features of the list that are unlocked in the country, in the list's order.
     *
     * @param  array<int, string>  $featureKeys
     * @return array<int, string>
     */
    public static function unlocked(SubscriptionCatalogInterface $catalog, array $featureKeys, ?string $country): array
    {
        return array_values(array_filter(
            $featureKeys,
            static fn (mixed $key): bool => CountryResolver::listCovers(self::of($catalog, (string) $key), $country),
        ));
    }
}
