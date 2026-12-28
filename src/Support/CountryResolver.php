<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Support;

class CountryResolver
{
    /** @var array<string, string> ISO alpha-2 => English short name */
    private const EU_COUNTRIES = [
        'AT' => 'Austria',
        'BE' => 'Belgium',
        'BG' => 'Bulgaria',
        'HR' => 'Croatia',
        'CY' => 'Cyprus',
        'CZ' => 'Czechia',
        'DK' => 'Denmark',
        'EE' => 'Estonia',
        'FI' => 'Finland',
        'FR' => 'France',
        'DE' => 'Germany',
        'GR' => 'Greece',
        'HU' => 'Hungary',
        'IE' => 'Ireland',
        'IT' => 'Italy',
        'LV' => 'Latvia',
        'LT' => 'Lithuania',
        'LU' => 'Luxembourg',
        'MT' => 'Malta',
        'NL' => 'Netherlands',
        'PL' => 'Poland',
        'PT' => 'Portugal',
        'RO' => 'Romania',
        'SK' => 'Slovakia',
        'SI' => 'Slovenia',
        'ES' => 'Spain',
        'SE' => 'Sweden',
    ];

    /**
     * Resolve the configured country list to a [iso => localised name] map.
     *
     * Sources (in order):
     *  1. checkout_countries.regions (currently only 'EU')
     *  2. checkout_countries.include (individual ISO codes — EU members, or codes that
     *     also have an `additional_countries` entry; anything else cannot be invoiced
     *     and is left out)
     *  3. additional_countries from config (auto-included)
     *  4. checkout_countries.exclude (removed)
     *
     * Names are translated via billing::countries.XX lang keys with the
     * English short name as fallback.
     *
     * @return array<string, string> Sorted by localised name.
     */
    public static function resolve(): array
    {
        $config = config('mollie-billing.checkout_countries', ['regions' => ['EU']]);
        $countries = [];

        // 1. Resolve built-in regions
        foreach ($config['regions'] ?? ['EU'] as $region) {
            if ($region === 'EU') {
                $countries = array_merge($countries, self::EU_COUNTRIES);
            }
        }

        // 2. Add individual ISO codes from 'include' — but only ones that can be priced.
        //    `include` feeds a selector; whether a country can be invoiced is decided
        //    elsewhere (EU member, or declared with its rate under `additional_countries`).
        //    A code that is neither used to be offered anyway: the checkout priced it at
        //    0 %, collected the payment, and the webhook then threw on every delivery
        //    because it could not write the invoice. `billing:check-config` reports the
        //    entry; here it is simply not offered.
        $additional = (array) config('mollie-billing.additional_countries', []);

        foreach ($config['include'] ?? [] as $iso) {
            if (! is_string($iso) || (! self::isEuMember($iso) && ! isset($additional[$iso]))) {
                continue;
            }

            if (! isset($countries[$iso])) {
                $countries[$iso] = self::EU_COUNTRIES[$iso] ?? $iso;
            }
        }

        // 3. Auto-include countries from 'additional_countries' config
        foreach (config('mollie-billing.additional_countries', []) as $iso => $data) {
            if (! isset($countries[$iso])) {
                $countries[$iso] = $data['name'] ?? $iso;
            }
        }

        // 4. Remove excluded countries
        foreach ($config['exclude'] ?? [] as $iso) {
            unset($countries[$iso]);
        }

        // 5. Translate via package lang files
        foreach ($countries as $iso => $fallback) {
            $key = "billing::countries.{$iso}";
            $translated = __($key);
            $countries[$iso] = $translated !== $key ? $translated : $fallback;
        }

        asort($countries, SORT_NATURAL | SORT_FLAG_CASE);

        return $countries;
    }

    /**
     * ISO 3166-1 alpha-2 => VIES/VAT-number prefix, for the codes where the two
     * registries disagree. Greece files VAT numbers under `EL` but is `GR`
     * everywhere else (ISO, our country select, `billing_country`, invoices).
     *
     * @var array<string, string>
     */
    private const VAT_PREFIX_OVERRIDES = [
        'GR' => 'EL',
    ];

    /**
     * Get the raw EU-27 ISO codes (useful for VAT-related logic).
     *
     * @return list<string>
     */
    public static function euCountryCodes(): array
    {
        return array_keys(self::EU_COUNTRIES);
    }

    /**
     * Whether a country is one of the EU-27 member states.
     *
     * This list, and not the VAT library's rule table, is what "EU" means in this
     * package. mpociot/vat-calculator also ships rates for Switzerland, the Isle of Man
     * and Monaco; reading membership from "does the library know a rate" made those
     * three invoiceable with nothing configured and opened the reverse-charge branch
     * for them. Accepts the VIES prefix as well (`EL` is Greece).
     */
    public static function isEuMember(?string $country): bool
    {
        if ($country === null || trim($country) === '') {
            return false;
        }

        return isset(self::EU_COUNTRIES[self::isoFromVatPrefix($country)]);
    }

    /**
     * VAT-number prefix for an ISO alpha-2 country code (GR -> EL).
     *
     * Use whenever a VAT number is built, prefix-checked or sent to VIES.
     */
    public static function vatPrefixFor(?string $iso): string
    {
        $iso = strtoupper(trim((string) $iso));

        return self::VAT_PREFIX_OVERRIDES[$iso] ?? $iso;
    }

    /**
     * ISO alpha-2 country code for a VAT-number prefix (EL -> GR).
     *
     * Use whenever a country is derived *from* a VAT number, so the value lines
     * up with `billing_country` and every other country column in the schema.
     */
    public static function isoFromVatPrefix(?string $prefix): string
    {
        $prefix = strtoupper(trim((string) $prefix));
        $iso = array_search($prefix, self::VAT_PREFIX_OVERRIDES, true);

        return $iso === false ? $prefix : $iso;
    }

    /**
     * Rewrite a VAT number's leading two characters to the VIES prefix, so a
     * customer who typed the ISO form (`GR123456789`) is not rejected by VIES.
     */
    public static function normalizeVatNumber(string $vatNumber): string
    {
        $vatNumber = strtoupper(preg_replace('/\s+/', '', $vatNumber) ?? '');

        if (strlen($vatNumber) < 3) {
            return $vatNumber;
        }

        return self::vatPrefixFor(substr($vatNumber, 0, 2)).substr($vatNumber, 2);
    }

    /**
     * Whether two country references denote the same country, comparing ISO
     * codes and VAT prefixes interchangeably (`GR` === `EL`).
     */
    public static function sameCountry(?string $a, ?string $b): bool
    {
        if ($a === null || $b === null || $a === '' || $b === '') {
            return false;
        }

        return self::isoFromVatPrefix($a) === self::isoFromVatPrefix($b);
    }

    /**
     * Whether a catalog entry's `countries` covers the country. An empty list covers all; an
     * unknown country is covered by no other: "we do not know" is not "Austria".
     *
     * @param  array<int, string>  $countries
     */
    public static function listCovers(array $countries, ?string $country): bool
    {
        if ($countries === []) {
            return true;
        }

        foreach ($countries as $listed) {
            if (self::sameCountry($listed, $country)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve a single ISO alpha-2 country code to its localised name.
     *
     * Lookup chain:
     *   1. billing::countries.{ISO} translation
     *   2. additional_countries.{ISO}.name from config
     *   3. EU_COUNTRIES English short name
     *   4. The ISO code itself as last resort
     */
    public static function name(?string $iso): ?string
    {
        if ($iso === null || $iso === '') {
            return null;
        }

        $iso = strtoupper($iso);
        $key = "billing::countries.{$iso}";
        $translated = __($key);
        if ($translated !== $key && $translated !== '') {
            return $translated;
        }

        $additional = config('mollie-billing.additional_countries', []);
        if (isset($additional[$iso]['name'])) {
            return (string) $additional[$iso]['name'];
        }

        return self::EU_COUNTRIES[$iso] ?? $iso;
    }
}
