<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Support;

use GraystackIT\MollieBilling\Contracts\Billable;
use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;
use GraystackIT\MollieBilling\Contracts\UsagePricePerQuantityCatalogInterface;

/**
 * What a unit of overage costs: `price` minor units for `per` units.
 *
 * An ordinary price is `per = 1`. A price below one cent is stated for a quantity (10 ct per
 * 100,000 = 0.0001 ct each) and stays two integers throughout: a line is multiplied out
 * first and rounded once, so nothing is lost per unit and no float touches an amount.
 *
 * On a line item the pair is `unit_price_net` + `unit_price_per`; the latter is only present
 * when it is not 1, so lines of ordinary prices look exactly as they always did.
 */
final readonly class UsagePrice
{
    /**
     * One unit of a type whose display name nobody changed. In code, not in the shipped
     * translations: those are merged under an app's own file, so an app that calls its
     * tokens "Credits" would have read "1,000 Credits … €0.10/Token".
     */
    private const SINGULARS = ['Tokens' => 'Token'];

    /** Line-item key naming the quantity `unit_price_net` is for. Absent = 1. */
    public const PER_KEY = 'unit_price_per';

    public function __construct(
        public int $price,
        public int $per = 1,
    ) {
        if ($per < 1) {
            throw new \InvalidArgumentException('A usage price must be for at least one unit.');
        }
    }

    /** THE overage price of a (plan, interval, type), or null when none can be charged. */
    public static function of(SubscriptionCatalogInterface $catalog, string $planCode, ?string $interval, string $usageType): ?self
    {
        if ($catalog instanceof UsagePricePerQuantityCatalogInterface) {
            $stated = $catalog->usageOveragePricePerQuantity($planCode, $interval, $usageType);

            if ($stated !== null) {
                return $stated['price'] > 0 && $stated['per'] > 0
                    ? new self($stated['price'], $stated['per'])
                    : null;
            }
        }

        $price = $catalog->usageOveragePrice($planCode, $interval, $usageType);

        return $price !== null && $price > 0 ? new self($price) : null;
    }

    /**
     * The overage price on the plan the billable is on.
     *
     * `billingOveragePrice()` is asked first: an app may override it on its model, and it is
     * what the gate and the renewal have always asked. Null and 0 both mean "no overage" —
     * except that 0 is also what it answers for a price below one minor unit per unit. So a
     * 0 only stands aside for a price the catalog states per quantity; against an ordinary
     * one it is the app switching overage off, and the hard cap stays.
     */
    public static function forBillable(Billable $billable, string $usageType): ?self
    {
        $perUnit = $billable->billingOveragePrice($usageType);

        if ($perUnit === null) {
            return null;
        }

        $stated = self::of(
            app(SubscriptionCatalogInterface::class),
            $billable->getBillingSubscriptionPlanCode() ?? '',
            $billable->getBillingSubscriptionInterval(),
            $usageType,
        );

        if ($perUnit <= 0) {
            return $stated !== null && $stated->per > 1 ? $stated : null;
        }

        return $stated ?? new self($perUnit);
    }

    /**
     * The price recorded on a line item or a deferred-overage entry.
     *
     * @param  array<string, mixed>  $line
     */
    public static function fromLine(array $line): self
    {
        return new self(
            (int) ($line['unit_price_net'] ?? $line['unit_price'] ?? 0),
            max(1, (int) ($line[self::PER_KEY] ?? 1)),
        );
    }

    /** Net total for `$quantity` units, rounded once, half up. */
    public function total(int $quantity): int
    {
        return $this->per === 1
            ? $quantity * $this->price
            : intdiv(2 * $quantity * $this->price + $this->per, 2 * $this->per);
    }

    /** @return array{unit_price_net:int, unit_price_per?:int} */
    public function toLine(): array
    {
        return ['unit_price_net' => $this->price]
            + ($this->per === 1 ? [] : [self::PER_KEY => $this->per]);
    }

    public function equals(self $other): bool
    {
        return $this->price === $other->price && $this->per === $other->per;
    }

    /**
     * What a price is for: one "Token", or "100.000 Tokens" for a price per quantity.
     *
     * @param  string  $name  the type's display name (`usageTypeName()`), a plural
     */
    public static function unitLabel(string $usageType, string $name, int $per = 1): string
    {
        return $per > 1 ? BillingMoney::count($per).' '.$name : self::singular($usageType, $name);
    }

    /**
     * `billing::usages.<type>_unit`, any casing, or the display name where there is none —
     * not every type has another singular ("SMS"), and guessing one makes it "SM". Only
     * "Tokens" is known here, see {@see SINGULARS}.
     */
    private static function singular(string $usageType, string $name): string
    {
        $names = trans('billing::usages');

        foreach (is_array($names) ? $names : [] as $key => $value) {
            if (strcasecmp((string) $key, $usageType.'_unit') === 0 && is_string($value) && $value !== '') {
                return $value;
            }
        }

        return self::SINGULARS[$name] ?? $name;
    }

    /**
     * How a line priced per quantity came to its total ("1.234.567 × €0,10 / 100.000"), or
     * null for any other line. An invoice prints such a line as one unit at its total — a
     * price below a cent does not fit the unit-price column — so the quantity and the price
     * have to be said in words.
     *
     * @param  array<string, mixed>  $line
     */
    public static function describeLine(array $line, ?string $currency = null): ?string
    {
        $price = self::fromLine($line);

        return $price->per === 1
            ? null
            : $price->describe((int) ($line['quantity'] ?? 0), $currency);
    }

    /** "3× €0.15" or "1,234,567× €0.10 / 100,000". */
    public function describe(int $quantity, ?string $currency = null): string
    {
        return $this->per === 1
            ? $quantity.'× '.BillingMoney::format($this->price, $currency)
            : BillingMoney::count($quantity).'× '.BillingMoney::format($this->price, $currency).' / '.BillingMoney::count($this->per);
    }
}
