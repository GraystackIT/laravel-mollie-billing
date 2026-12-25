<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Support;

use GraystackIT\MollieBilling\Contracts\AddonCountryCatalogInterface;
use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;
use GraystackIT\MollieBilling\Exceptions\AddonNotSoldInCountryException;

/**
 * One reading of "is this addon sold to a customer in that country" for every caller.
 *
 * The country is the billable's `billing_country` — where the customer is established, not
 * where the tax falls or the browser sits. Only what is *booked* is judged: an addon the
 * billable holds stays, also after the country moved or the catalog narrowed.
 */
final class AddonCountries
{
    /**
     * The countries the addon is sold in; empty for "all".
     *
     * @return array<int, string>
     */
    public static function of(SubscriptionCatalogInterface $catalog, string $addonCode): array
    {
        return $catalog instanceof AddonCountryCatalogInterface ? $catalog->addonCountries($addonCode) : [];
    }

    /**
     * Whether the addon is sold in the country. A restricted addon is not sold to a customer
     * whose country is unknown: "we do not know" is not "Austria".
     */
    public static function sells(SubscriptionCatalogInterface $catalog, string $addonCode, ?string $country): bool
    {
        $countries = self::of($catalog, $addonCode);

        if ($countries === []) {
            return true;
        }

        foreach ($countries as $sold) {
            if (CountryResolver::sameCountry($sold, $country)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refuse the addons a change adds, or books more units of, that are not sold in the country.
     *
     * @param  array<string, int>  $new  code => quantity after the change
     * @param  array<string, int>  $current  code => quantity held
     *
     * @throws AddonNotSoldInCountryException
     */
    public static function assertSold(SubscriptionCatalogInterface $catalog, array $new, array $current, ?string $country): void
    {
        foreach (AddonQuantities::expanded($current, $new) as $code) {
            if (! self::sells($catalog, $code, $country)) {
                throw new AddonNotSoldInCountryException($code, $country, $catalog->addonName($code));
            }
        }
    }
}
