<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Support;

use GraystackIT\MollieBilling\Contracts\AddonQuantityCatalogInterface;
use GraystackIT\MollieBilling\Contracts\Billable;
use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;

/**
 * One reading of "which addons, how many of each" for every caller.
 *
 * Addons travel through the package in two shapes: a list of codes (`['softdrinks']`, every
 * path that existed before quantities) and a `code => quantity` map (`PlanChangeIntent`, a
 * quantity change). A list means "these addons, at the quantity the billable holds now"; a
 * map names the quantity itself. {@see resolve()} turns either into the map, so pricing never
 * has to know which one it was given.
 *
 * The stored quantity lives in `subscription_meta.addon_quantities` (see
 * {@see META_KEY}) and only matters while the code is in `active_addon_codes` — the list stays
 * the single answer to "is it active", which FeatureAccess, coupons and the admin read.
 */
final class AddonQuantities
{
    public const META_KEY = 'addon_quantities';

    /**
     * @param  array<int|string, mixed>  $addons  list of codes, or code => quantity
     * @return array<string, int>  code => quantity ≥ 1, only addons with a positive quantity
     */
    public static function resolve(?Billable $billable, array $addons): array
    {
        $out = [];

        if (array_is_list($addons)) {
            foreach ($addons as $code) {
                $code = (string) $code;
                if ($code === '') {
                    continue;
                }
                $out[$code] = $billable !== null ? max(1, $billable->getBillingAddonQuantity($code)) : 1;
            }

            return $out;
        }

        foreach ($addons as $code => $quantity) {
            $quantity = (int) $quantity;
            if ($quantity > 0 && (string) $code !== '') {
                $out[(string) $code] = $quantity;
            }
        }

        return $out;
    }

    /**
     * The codes of a list or a map, in order.
     *
     * @param  array<int|string, mixed>  $addons
     * @return array<int, string>
     */
    public static function codes(array $addons): array
    {
        return array_map('strval', array_keys(self::resolve(null, $addons)));
    }

    /**
     * Codes plus the quantities a checkout carried next to them (`addon_quantities` in a
     * payment's metadata or a subscription spec), as `code => quantity`.
     *
     * Always the map, also when every quantity is 1. A list would be read back through
     * {@see resolve()} at the quantity the billable still has stored — and a billable that
     * held five registers on a subscription that expired, and now checks out with one, was
     * priced, invoiced and subscribed at five. What was ordered is named, never inferred.
     *
     * @param  array<int|string, mixed>  $codes
     * @return array<string, int>
     */
    public static function withQuantities(array $codes, mixed $quantities): array
    {
        // A map already names its quantities; the separate ones only add to a list.
        $base = array_is_list($codes)
            ? array_fill_keys(array_values(array_filter(array_map('strval', $codes), static fn (string $c): bool => $c !== '')), 1)
            : self::resolve(null, $codes);
        $named = is_array($quantities) && ! array_is_list($quantities) ? self::resolve(null, $quantities) : [];

        foreach (array_intersect_key($named, $base) as $code => $quantity) {
            $base[$code] = $quantity;
        }

        return $base;
    }

    /**
     * Only the quantities above 1 — what a payment's metadata carries.
     *
     * @param  array<int|string, mixed>  $addons
     * @return array<string, int>
     */
    public static function aboveOne(array $addons): array
    {
        return array_filter(self::resolve(null, array_is_list($addons) ? [] : $addons), static fn (int $q): bool => $q > 1);
    }

    /**
     * Quantities as stored on the billable. Only quantities above 1 are stored
     * ({@see writeToMeta()}); an active addon that is not listed holds one unit.
     *
     * @return array<string, int>
     */
    public static function stored(Billable $billable): array
    {
        $raw = $billable->getBillingSubscriptionMeta()[self::META_KEY] ?? [];

        return is_array($raw) ? self::resolve(null, array_is_list($raw) ? [] : $raw) : [];
    }

    /**
     * The `subscription_meta` with the quantities of `$addons` written — and every code that
     * is not in `$addons` dropped, so a removed addon does not come back at its old quantity.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<int|string, mixed>  $addons  the new active set: a map names the quantities;
     *                                         a list keeps the quantities `$billable` holds — and
     *                                         without a billable means one unit each, so every
     *                                         stored quantity is dropped
     * @return array<string, mixed>
     */
    public static function writeToMeta(array $meta, array $addons, ?Billable $billable = null): array
    {
        $quantities = self::resolve($billable, $addons);
        $quantities = array_filter($quantities, static fn (int $q): bool => $q > 1);

        if ($quantities === []) {
            unset($meta[self::META_KEY]);

            return $meta;
        }

        ksort($quantities);
        $meta[self::META_KEY] = $quantities;

        return $meta;
    }

    /**
     * Refuse a quantity the catalog does not sell: below `min`, above `max`, or more than
     * one of an addon that is not quantifiable. A quantity that stays as `$current` holds
     * it is not judged again — a later change to the range does not lock a customer out.
     *
     * The one rule for every path that sets a quantity: an immediate change, one scheduled
     * for the period end, and a gifted tenant's purchase.
     *
     * @param  array<string, int>  $new  code => quantity
     * @param  array<string, int>  $current  code => quantity held now
     *
     * @throws \GraystackIT\MollieBilling\Exceptions\AddonQuantityOutOfRangeException
     */
    public static function assertSellable(SubscriptionCatalogInterface $catalog, array $new, array $current = []): void
    {
        foreach ($new as $code => $quantity) {
            $code = (string) $code;

            if (($current[$code] ?? null) === $quantity) {
                continue;
            }

            $quantifiable = self::isQuantifiable($catalog, $code);
            $min = $quantifiable ? self::min($catalog, $code) : 1;
            $max = $quantifiable ? self::max($catalog, $code) : 1;

            if ($quantity < $min || ($max !== null && $quantity > $max)) {
                throw new \GraystackIT\MollieBilling\Exceptions\AddonQuantityOutOfRangeException($code, $quantity, $min, $max);
            }
        }
    }

    /**
     * The addons a change expands: added, or kept at a higher quantity. What a past-due or
     * ended subscription may not take on — one rule for the change now, the one scheduled
     * for the period end and the preview that quotes either.
     *
     * @param  array<string, int>  $current  code => quantity held
     * @param  array<string, int>  $new  code => quantity after the change
     * @return array<int, string>
     */
    public static function expanded(array $current, array $new): array
    {
        $out = [];

        foreach ($new as $code => $quantity) {
            if ((int) $quantity > (int) ($current[$code] ?? 0)) {
                $out[] = (string) $code;
            }
        }

        return $out;
    }

    public static function isQuantifiable(SubscriptionCatalogInterface $catalog, string $addonCode): bool
    {
        return $catalog instanceof AddonQuantityCatalogInterface && $catalog->addonIsQuantifiable($addonCode);
    }

    public static function min(SubscriptionCatalogInterface $catalog, string $addonCode): int
    {
        return $catalog instanceof AddonQuantityCatalogInterface ? $catalog->addonMinQuantity($addonCode) : 1;
    }

    public static function max(SubscriptionCatalogInterface $catalog, string $addonCode): ?int
    {
        return $catalog instanceof AddonQuantityCatalogInterface ? $catalog->addonMaxQuantity($addonCode) : 1;
    }

    /**
     * @return array<string, int>
     */
    public static function grantedCapacities(SubscriptionCatalogInterface $catalog, string $addonCode): array
    {
        return $catalog instanceof AddonQuantityCatalogInterface ? $catalog->addonGrantedCapacities($addonCode) : [];
    }

    /**
     * @return array<string, int>
     */
    public static function planCapacities(SubscriptionCatalogInterface $catalog, string $planCode): array
    {
        return $catalog instanceof AddonQuantityCatalogInterface && $planCode !== ''
            ? $catalog->planIncludedCapacities($planCode)
            : [];
    }

    public static function capacityName(SubscriptionCatalogInterface $catalog, string $capacityKey): string
    {
        return $catalog instanceof AddonQuantityCatalogInterface ? $catalog->capacityName($capacityKey) : $capacityKey;
    }

    /**
     * Total of one capacity for a configuration: what the plan includes plus what every
     * addon grants per unit times its quantity.
     *
     * @param  array<int|string, mixed>  $addons
     */
    public static function capacity(SubscriptionCatalogInterface $catalog, ?Billable $billable, string $planCode, array $addons, string $capacityKey): int
    {
        return self::breakdown($catalog, $billable, $planCode, $addons, $capacityKey)['total'];
    }

    /**
     * @param  array<int|string, mixed>  $addons
     * @return array{included: int, addons: array<string, int>, total: int}
     */
    public static function breakdown(SubscriptionCatalogInterface $catalog, ?Billable $billable, string $planCode, array $addons, string $capacityKey): array
    {
        $included = (int) (self::planCapacities($catalog, $planCode)[$capacityKey] ?? 0);
        $fromAddons = [];

        foreach (self::resolve($billable, $addons) as $code => $quantity) {
            $perUnit = (int) (self::grantedCapacities($catalog, $code)[$capacityKey] ?? 0);
            if ($perUnit > 0) {
                $fromAddons[$code] = $perUnit * $quantity;
            }
        }

        return [
            'included' => $included,
            'addons' => $fromAddons,
            'total' => $included + array_sum($fromAddons),
        ];
    }

    /**
     * Every capacity a billable holds now — none without a plan. Read through the
     * `Billable` contract, so it also serves a billable that does not use `HasBilling`.
     *
     * @return array<string, array{included: int, addons: array<string, int>, total: int}>
     */
    public static function capacitiesOf(SubscriptionCatalogInterface $catalog, Billable $billable): array
    {
        $plan = (string) ($billable->getBillingSubscriptionPlanCode() ?? '');

        return $plan === '' ? [] : self::all($catalog, $billable, $plan, $billable->getActiveBillingAddonCodes());
    }

    /**
     * Every capacity the configuration has anything of.
     *
     * @param  array<int|string, mixed>  $addons
     * @return array<string, array{included: int, addons: array<string, int>, total: int}>
     */
    public static function all(SubscriptionCatalogInterface $catalog, ?Billable $billable, string $planCode, array $addons): array
    {
        if (! $catalog instanceof AddonQuantityCatalogInterface) {
            return [];
        }

        $out = [];
        foreach ($catalog->allCapacities() as $key) {
            $row = self::breakdown($catalog, $billable, $planCode, $addons, $key);
            if ($row['total'] > 0 || $row['included'] > 0) {
                $out[$key] = $row;
            }
        }

        return $out;
    }
}
