<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Contracts;

/**
 * Quantifiable addons and the capacities they grant.
 *
 * A separate interface rather than more methods on {@see SubscriptionCatalogInterface}: apps
 * that rebind the catalog to a database-driven one would otherwise stop compiling on upgrade.
 * A catalog that does not implement it has no quantifiable addon and no capacity — every addon
 * stays the on/off switch it always was. Read it through {@see \GraystackIT\MollieBilling\Support\AddonQuantities}
 * instead of an `instanceof` at every call site.
 *
 * Config shape (`config/mollie-billing-plans.php`):
 *
 *     'capacities' => ['registers' => ['name' => 'Registers']],
 *     'plans' => ['pos' => ['included_capacities' => ['registers' => 3], …]],
 *     'addons' => ['extra-register' => [
 *         'quantity' => ['min' => 1, 'max' => null],   // makes the addon quantifiable
 *         'grants_capacity' => ['registers' => 1],      // per unit
 *         …
 *     ]],
 */
interface AddonQuantityCatalogInterface
{
    /** Whether the addon can be booked more than once. */
    public function addonIsQuantifiable(string $addonCode): bool;

    /** Smallest quantity of an active addon; 1 for an addon that is not quantifiable. */
    public function addonMinQuantity(string $addonCode): int;

    /** Largest quantity, null for "no limit"; 1 for an addon that is not quantifiable. */
    public function addonMaxQuantity(string $addonCode): ?int;

    /**
     * What one unit of the addon grants, per capacity key.
     *
     * @return array<string, int>
     */
    public function addonGrantedCapacities(string $addonCode): array;

    /**
     * What the plan includes, per capacity key.
     *
     * @return array<string, int>
     */
    public function planIncludedCapacities(string $planCode): array;

    /**
     * Every declared capacity key.
     *
     * @return array<int, string>
     */
    public function allCapacities(): array;

    public function capacityName(string $capacityKey): string;
}
