<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Exceptions;

use GraystackIT\MollieBilling\Exceptions\Concerns\CarriesTranslation;
use GraystackIT\MollieBilling\Support\CountryResolver;
use RuntimeException;

/**
 * Thrown when an addon is booked — or more units of it — by a customer in a country its
 * catalog entry does not list under `countries`, or by one whose country is not known.
 *
 * An addon already held is not judged: it was sold under the rules of its time and stays
 * when the customer moves or the list is narrowed.
 */
class AddonNotSoldInCountryException extends RuntimeException implements TranslatableException
{
    use CarriesTranslation;

    protected function defaultTranslationKey(): ?string
    {
        return $this->countryKnown()
            ? 'billing::exceptions.addon_not_sold_in_country'
            : 'billing::exceptions.addon_country_unknown';
    }

    /** @return array<string, string|int|float> */
    protected function defaultTranslationParameters(): array
    {
        return [
            'addon' => $this->addonName ?? $this->addonCode,
            'country' => $this->countryKnown() ? (string) CountryResolver::name($this->country) : '',
        ];
    }

    public function __construct(
        public readonly string $addonCode,
        public readonly ?string $country,
        public readonly ?string $addonName = null,
    ) {
        parent::__construct($this->countryKnown()
            ? "The addon '{$addonCode}' is not sold in '{$country}'."
            : "The addon '{$addonCode}' is sold in certain countries only and the billing country is not known.");
    }

    private function countryKnown(): bool
    {
        return trim((string) $this->country) !== '';
    }
}
