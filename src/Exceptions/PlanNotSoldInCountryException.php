<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Exceptions;

use GraystackIT\MollieBilling\Exceptions\Concerns\CarriesTranslation;
use GraystackIT\MollieBilling\Support\CountryResolver;
use RuntimeException;

/**
 * Thrown when a plan is booked, or changed to, by a customer in a country its catalog entry
 * does not list under `countries`, or by one whose country is not known.
 *
 * The plan already held is not judged: it was sold under the rules of its time and stays
 * when the customer moves or the list is narrowed.
 */
class PlanNotSoldInCountryException extends RuntimeException implements TranslatableException
{
    use CarriesTranslation;

    protected function defaultTranslationKey(): ?string
    {
        return $this->countryKnown()
            ? 'billing::exceptions.plan_not_sold_in_country'
            : 'billing::exceptions.plan_country_unknown';
    }

    /** @return array<string, string|int|float> */
    protected function defaultTranslationParameters(): array
    {
        return [
            'plan' => $this->planName ?? $this->planCode,
            'country' => $this->countryKnown() ? (string) CountryResolver::name($this->country) : '',
        ];
    }

    public function __construct(
        public readonly string $planCode,
        public readonly ?string $country,
        public readonly ?string $planName = null,
    ) {
        parent::__construct($this->countryKnown()
            ? "The plan '{$planCode}' is not sold in '{$country}'."
            : "The plan '{$planCode}' is sold in certain countries only and the billing country is not known.");
    }

    private function countryKnown(): bool
    {
        return trim((string) $this->country) !== '';
    }
}
