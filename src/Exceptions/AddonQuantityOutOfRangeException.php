<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Exceptions;

use GraystackIT\MollieBilling\Exceptions\Concerns\CarriesTranslation;
use RuntimeException;

/**
 * Thrown when an addon is requested at a quantity its catalog entry does not allow — more
 * than one of an addon that is not quantifiable, or outside `quantity.min` / `quantity.max`.
 *
 * Only a quantity the change *moves* is judged: an addon held at a quantity a later catalog
 * edit no longer allows was sold under the rules of its time and keeps it.
 */
class AddonQuantityOutOfRangeException extends RuntimeException implements TranslatableException
{
    use CarriesTranslation;

    protected function defaultTranslationKey(): ?string
    {
        return $this->max === null
            ? 'billing::exceptions.addon_quantity_below_min'
            : 'billing::exceptions.addon_quantity_out_of_range';
    }

    /** @return array<string, string|int|float> */
    protected function defaultTranslationParameters(): array
    {
        return [
            'addon' => $this->addonCode,
            'quantity' => $this->quantity,
            'min' => $this->min,
            'max' => $this->max ?? '∞',
        ];
    }

    public function __construct(
        public readonly string $addonCode,
        public readonly int $quantity,
        public readonly int $min,
        public readonly ?int $max,
    ) {
        $range = $max === null ? "at least {$min}" : "between {$min} and {$max}";
        parent::__construct("The add-on '{$addonCode}' cannot be booked {$quantity} times; the quantity must be {$range}.");
    }
}
