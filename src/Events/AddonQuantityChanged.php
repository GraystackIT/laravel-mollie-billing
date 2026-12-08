<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Events;

use GraystackIT\MollieBilling\Contracts\Billable;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An active addon is now booked at a different quantity — e.g. 2 → 5 extra registers.
 *
 * Not dispatched when the addon is enabled or disabled; those are `AddonEnabled` /
 * `AddonDisabled`, whatever quantity they come with.
 */
class AddonQuantityChanged
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly Billable $billable,
        public readonly string $addonCode,
        public readonly int $previousQuantity,
        public readonly int $newQuantity,
    ) {
    }
}
