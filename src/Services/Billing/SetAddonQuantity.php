<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Services\Billing;

use GraystackIT\MollieBilling\Contracts\Billable;
use GraystackIT\MollieBilling\Support\AddonQuantities;

/**
 * Book an addon at a given quantity — e.g. 5 extra registers instead of 2.
 *
 * Enables the addon when it is not active yet, disables it at quantity 0, and otherwise
 * moves the quantity: the difference is prorated like any addon change (charged up, credited
 * down) and Mollie's recurring amount follows. Every other addon keeps its own quantity.
 *
 * Same critical section as {@see EnableAddon}: `update()` takes the absolute addon set, so the
 * read of the current set and the write of the new one share the change lock via a closure —
 * never a `DB::transaction` around the Mollie pipeline.
 */
class SetAddonQuantity
{
    public function __construct(
        private readonly UpdateSubscription $updateSubscription,
    ) {
    }

    /**
     * @param  array<int, string>|null  $couponCodes
     * @return array<string, mixed>  the result of `UpdateSubscription::update()`
     */
    public function handle(Billable $billable, string $addonCode, int $quantity, ?string $couponCode = null, ?array $couponCodes = null): array
    {
        return $this->updateSubscription->update($billable, function (Billable $locked) use ($addonCode, $quantity, $couponCode, $couponCodes): array {
            $next = AddonQuantities::resolve($locked, $locked->getActiveBillingAddonCodes());

            if ($quantity <= 0) {
                unset($next[$addonCode]);
            } else {
                $next[$addonCode] = $quantity;
            }

            // An empty set is sent as the empty list: `[]` is both, and it means "none".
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
