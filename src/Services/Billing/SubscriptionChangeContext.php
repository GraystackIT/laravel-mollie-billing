<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Services\Billing;

use GraystackIT\MollieBilling\Support\BillingTime;

/**
 * Value object that holds all computed values for a subscription change.
 *
 * Built once during UpdateSubscription::update() and passed to
 * ValidateSubscriptionChange for validation. When a deferred upgrade
 * is stored as pending_plan_change, the context is serialized into
 * subscription_meta so that applyPendingPlanChange() can reconstruct it.
 */
class SubscriptionChangeContext
{
    public function __construct(
        public readonly string $currentPlan,
        public readonly string $currentInterval,
        public readonly int $currentSeats,
        /** @var array<int, string> */
        public readonly array $currentAddons,
        public readonly int $currentNet,

        public readonly string $newPlan,
        public readonly string $newInterval,
        public int $newSeats,
        /** @var array<int, string> */
        public array $newAddons,
        public readonly int $newNet,

        public readonly bool $planChanged,
        public readonly bool $intervalChanged,

        public readonly int $prorataChargeNet,
        public readonly int $prorataCreditNet,

        public readonly bool $isMollie,
        public readonly ?string $couponCode = null,
        public readonly bool $seatsExplicit = false,
        /**
         * Carries SubscriptionUpdateRequest::$allowHiddenPlan so
         * ValidateSubscriptionChange can waive the hidden-plan target check for
         * deliberate programmatic moves. Never true for user-initiated changes.
         */
        public readonly bool $allowHiddenPlan = false,
        /**
         * True only for the Phase 2 re-validation of a change that is already pending.
         *
         * That path has to be exempt from the one-pending-change rule — its own marker is
         * by definition present. It used to be recognised by both prorata amounts being 0,
         * which is also true of a switch between two equally priced plans, so exactly that
         * switch walked past the guard while another change's payment was in flight.
         */
        public readonly bool $isPendingReapply = false,
        /**
         * Quantity per active addon before the change (code => quantity). Codes missing
         * here count as 1 — every addon that is not quantifiable.
         *
         * @var array<string, int>
         */
        public readonly array $currentAddonQuantities = [],
        /**
         * Requested quantity per addon (code => quantity). Read through
         * {@see newQuantities()}: `$newAddons` stays the list of codes the validator may
         * still filter, and only the codes that survive it carry a quantity.
         *
         * @var array<string, int>
         */
        public array $newAddonQuantities = [],
    ) {}

    /**
     * Active addons before the change, with their quantities.
     *
     * @return array<string, int>
     */
    public function currentQuantities(): array
    {
        return self::quantitiesFor($this->currentAddons, $this->currentAddonQuantities);
    }

    /**
     * Addons after the change, with their quantities.
     *
     * @return array<string, int>
     */
    public function newQuantities(): array
    {
        return self::quantitiesFor($this->newAddons, $this->newAddonQuantities);
    }

    /**
     * Addons that stay active at a different quantity: code => [from, to].
     *
     * @return array<string, array{0: int, 1: int}>
     */
    public function changedQuantities(): array
    {
        $current = $this->currentQuantities();
        $out = [];

        foreach ($this->newQuantities() as $code => $quantity) {
            if (isset($current[$code]) && $current[$code] !== $quantity) {
                $out[$code] = [$current[$code], $quantity];
            }
        }

        return $out;
    }

    /**
     * @param  array<int, string>  $codes
     * @param  array<string, int>  $quantities
     * @return array<string, int>
     */
    private static function quantitiesFor(array $codes, array $quantities): array
    {
        $out = [];
        foreach ($codes as $code) {
            $out[(string) $code] = max(1, (int) ($quantities[(string) $code] ?? 1));
        }

        return $out;
    }

    /**
     * Serialize the context for storage in subscription_meta['pending_plan_change'].
     *
     * @return array<string, mixed>
     */
    public function toPendingArray(): array
    {
        return [
            'current_plan' => $this->currentPlan,
            'current_interval' => $this->currentInterval,
            'current_seats' => $this->currentSeats,
            'current_addons' => $this->currentAddons,
            'plan_code' => $this->newPlan,
            'interval' => $this->newInterval,
            'seats' => $this->newSeats,
            'addons' => $this->newAddons,
            'current_addon_quantities' => $this->currentQuantities(),
            'addon_quantities' => $this->newQuantities(),
            'new_net' => $this->newNet,
            'prorata_charge_net' => $this->prorataChargeNet,
            'coupon_code' => $this->couponCode,
            // Preserved so the Phase 2 re-validation (after the prorata payment
            // settled) does not reject a move that Phase 1 deliberately allowed.
            'allow_hidden_plan' => $this->allowHiddenPlan,
            'requested_at' => BillingTime::nowUtc()->toIso8601String(),
        ];
    }

    /**
     * Reconstruct a context from a stored pending_plan_change array.
     */
    public static function fromPendingArray(array $data, bool $isMollie): self
    {
        return new self(
            currentPlan: (string) ($data['current_plan'] ?? ''),
            currentInterval: (string) ($data['current_interval'] ?? 'monthly'),
            currentSeats: (int) ($data['current_seats'] ?? 0),
            currentAddons: (array) ($data['current_addons'] ?? []),
            currentNet: 0, // Not needed for apply phase

            newPlan: (string) ($data['plan_code'] ?? ''),
            newInterval: (string) ($data['interval'] ?? 'monthly'),
            newSeats: (int) ($data['seats'] ?? 0),
            newAddons: (array) ($data['addons'] ?? []),
            newNet: (int) ($data['new_net'] ?? 0),

            planChanged: ($data['current_plan'] ?? '') !== ($data['plan_code'] ?? ''),
            intervalChanged: ($data['current_interval'] ?? '') !== ($data['interval'] ?? ''),

            prorataChargeNet: 0, // Already charged in Phase 1 — no Mollie readiness check needed
            prorataCreditNet: 0,

            isMollie: $isMollie,
            couponCode: $data['coupon_code'] ?? null,
            seatsExplicit: true, // Seats were pre-computed in Phase 1
            allowHiddenPlan: (bool) ($data['allow_hidden_plan'] ?? false),
            isPendingReapply: true,
            currentAddonQuantities: (array) ($data['current_addon_quantities'] ?? []),
            newAddonQuantities: (array) ($data['addon_quantities'] ?? []),
        );
    }
}
