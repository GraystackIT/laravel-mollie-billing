<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Support;

use Illuminate\Support\Carbon;

/**
 * Overage lines before they are charged.
 *
 * A price per quantity rounds ({@see UsagePrice::total()}), so units at one price belong on
 * one line: 6,000 + 6,000 tokens at 10 ct per 100,000 are 1.2 ct, not 1 ct twice, and
 * 4,000 + 4,000 are not nothing.
 */
final class OverageLines
{
    /**
     * Units of a line that came from a wallet's deferred-overage record: those marked
     * `deferred_price`, all of them unless `deferred_quantity` says how many.
     *
     * @param  array<string, mixed>  $line
     */
    public static function recordedUnits(array $line): int
    {
        if (($line['deferred_price'] ?? false) !== true) {
            return 0;
        }

        $quantity = max(0, (int) ($line['quantity'] ?? 0));

        return min($quantity, max(0, (int) ($line['deferred_quantity'] ?? $quantity)));
    }

    /**
     * The line for another number of units, `$recorded` of them from the wallet's record.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    public static function withUnits(array $line, int $quantity, int $recorded): array
    {
        unset($line['deferred_price'], $line['deferred_quantity']);

        return [
            ...$line,
            'quantity' => $quantity,
            'total_net' => UsagePrice::fromLine($line)->total($quantity),
            ...($recorded > 0 ? ['deferred_price' => true] : []),
            ...($recorded > 0 && $recorded < $quantity ? ['deferred_quantity' => $recorded] : []),
        ];
    }

    /**
     * One line per price, for lines of ONE usage type. `total_net` is worked out here.
     *
     * A merged line covers the periods of all its units; those without one were used in the
     * current period, which is what the two arguments are.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public static function merge(array $lines, ?string $periodStart = null, ?string $periodEnd = null): array
    {
        $current = self::periodOf(['period_start' => $periodStart, 'period_end' => $periodEnd]);
        $merged = [];

        foreach ($lines as $line) {
            foreach ($merged as $index => $other) {
                if (! UsagePrice::fromLine($other)->equals(UsagePrice::fromLine($line))) {
                    continue;
                }

                $periods = [self::periodOf($other), self::periodOf($line)];
                $merged[$index] = [
                    ...self::withUnits(
                        $other,
                        (int) $other['quantity'] + (int) $line['quantity'],
                        self::recordedUnits($other) + self::recordedUnits($line),
                    ),
                    ...($periods === [[], []] ? [] : self::span($periods[0] ?: $current, $periods[1] ?: $current)),
                ];

                continue 2;
            }

            $merged[] = self::withUnits($line, (int) $line['quantity'], self::recordedUnits($line));
        }

        return $merged;
    }

    /**
     * The usage period of a line or a record, or [] when it has none (or only half of one).
     *
     * @param  array<string, mixed>  $line
     * @return array{period_start?:string, period_end?:string}
     */
    public static function periodOf(array $line): array
    {
        return ! empty($line['period_start']) && ! empty($line['period_end'])
            ? ['period_start' => (string) $line['period_start'], 'period_end' => (string) $line['period_end']]
            : [];
    }

    /**
     * @param  array{period_start?:string, period_end?:string}  $a
     * @param  array{period_start?:string, period_end?:string}  $b
     * @return array{period_start?:string, period_end?:string}
     */
    public static function span(array $a, array $b): array
    {
        if ($a === [] || $b === []) {
            return $a ?: $b;
        }

        return [
            'period_start' => Carbon::parse($b['period_start'])->lessThan(Carbon::parse($a['period_start'])) ? $b['period_start'] : $a['period_start'],
            'period_end' => Carbon::parse($b['period_end'])->greaterThan(Carbon::parse($a['period_end'])) ? $b['period_end'] : $a['period_end'],
        ];
    }
}
