<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Services\Billing;

use GraystackIT\MollieBilling\Contracts\Billable;

class EnableAddon
{
    public function __construct(
        private readonly UpdateSubscription $updateSubscription,
        private readonly ?\GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface $catalog = null,
    ) {
    }

    /**
     * Add one addon to whatever is active *at the time of the write*.
     *
     * `UpdateSubscription::update()` takes an absolute addon list, so the read of the
     * current codes and the write of the new list have to sit inside one critical
     * section. Computing the list from the caller's model first cannot be repaired by
     * the row lock inside `update()`: two admins enabling A and B near simultaneously
     * would both read `[]`, one writes `[A]` and the other overwrites it with `[B]`,
     * silently disabling an addon that was just paid for, complete with an
     * `AddonDisabled` event and a Mollie amount patched without it.
     *
     * That critical section is the change lock `update()` already holds, entered by
     * handing it a closure — NOT a `DB::transaction` around the call, which is what
     * this service used to do. `update()` posts payments, refunds and PATCHes to Mollie
     * between its phases, and wrapping it made all of them run inside a transaction a
     * later throw rolls back: the customer was refunded while `refunded_net` went back
     * to 0 (so the retry refunded again), or charged for an addon whose
     * `pending_prorata_change` marker no longer existed when the payment settled.
     *
     * @param  array<int, string>|null  $couponCodes
     * @param  ?int  $quantity  for a quantifiable addon; null keeps the active quantity (or the catalog's minimum)
     */
    public function handle(Billable $billable, string $addonCode, ?string $couponCode = null, ?array $couponCodes = null, ?int $quantity = null): void
    {
        $this->updateSubscription->update($billable, function (Billable $locked) use ($addonCode, $couponCode, $couponCodes, $quantity): array {
            // As a map, so every active addon keeps its quantity and this one gets the
            // requested one (or keeps its own when it is already active).
            $next = \GraystackIT\MollieBilling\Support\AddonQuantities::resolve($locked, $locked->getActiveBillingAddonCodes());
            // A newly enabled addon without a quantity starts at the smallest one the
            // catalog sells — 1 would be refused for an addon sold from two units up.
            $next[$addonCode] = max(1, $quantity ?? ($next[$addonCode] ?? \GraystackIT\MollieBilling\Support\AddonQuantities::min($this->catalog ?? app(\GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface::class), $addonCode)));

            $payload = ['addons' => $next];

            if ($couponCodes !== null && $couponCodes !== []) {
                $payload['coupon_codes'] = $couponCodes;
            } elseif ($couponCode !== null && $couponCode !== '') {
                $payload['coupon_code'] = $couponCode;
            }

            return $payload;
        });
    }
}
