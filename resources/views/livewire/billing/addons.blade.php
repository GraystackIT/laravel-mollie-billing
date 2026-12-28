<?php

use GraystackIT\MollieBilling\Concerns\InteractsWithFluxUi;
use GraystackIT\MollieBilling\Contracts\Billable;
use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;
use GraystackIT\MollieBilling\Exceptions\InvalidCouponException;
use GraystackIT\MollieBilling\Facades\MollieBilling;
use GraystackIT\MollieBilling\Models\Coupon;
use GraystackIT\MollieBilling\Services\Billing\CouponService;
use GraystackIT\MollieBilling\Services\Billing\PreviewService;
use GraystackIT\MollieBilling\Services\Vat\VatCalculationService;
use GraystackIT\MollieBilling\Support\BillingMoney;
use Livewire\Component;

new class extends Component {
    use InteractsWithFluxUi;
    use \GraystackIT\MollieBilling\Concerns\ShowsPendingOtherOrderNotice;

    public bool $polling = false;
    public ?string $pendingAddon = null;
    public ?string $pendingAction = null;

    /** @var array<string, array<int, string>> applied coupon codes per addon */
    public array $appliedCouponCodes = [];
    /** @var array<string, array<int, array{code:string, name:string, stackable:bool}>> */
    public array $appliedCouponInfo = [];
    /** @var array<string, string> active input per addon */
    public array $couponInputs = [];
    /** @var array<string, ?string> validation error per addon */
    public array $couponErrors = [];
    /** @var array<string, int> coupon total discount net (cents) per addon */
    public array $couponDiscounts = [];
    /** @var array<string, int> the quantity chosen in the dialog, per quantifiable addon */
    public array $quantities = [];

    /** The held quantity each stepper was seeded from — a seed is dropped once it moves. */
    public array $quantitySeeds = [];
    public ?int $pendingQuantity = null;

    private function resolveBillable(): ?Billable
    {
        return MollieBilling::resolveBillable(request());
    }

    /**
     * Read gate for everything this page renders and prices.
     *
     * The portal routes do carry `billing.portal`, and AuthorizeBillingPortal is
     * registered as Livewire persistent middleware so it re-runs on
     * `/livewire/update` too. This gate is defence-in-depth behind both, because a
     * component that answers questions about a tenant must not depend on its
     * mounting being right — it decides for itself who gets to read the tenant's active addons or
     * probe coupon validity against it. Withholding the billable falls through to the
     * same empty state as "none resolved"; `enableAddon()`/`disableAddon()` keep
     * resolving it unguarded so they can still answer 403.
     */
    private function readableBillable(): ?Billable
    {
        $billable = $this->resolveBillable();

        return $billable !== null && MollieBilling::authorizes(request(), $billable)
            ? $billable
            : null;
    }

    public function applyCoupon(string $addonCode, CouponService $couponService, PreviewService $previewService): void
    {
        $this->couponErrors[$addonCode] = null;

        $code = strtoupper(trim((string) ($this->couponInputs[$addonCode] ?? '')));
        if ($code === '') {
            return;
        }

        $current = $this->appliedCouponCodes[$addonCode] ?? [];

        if (in_array($code, $current, true)) {
            $this->couponErrors[$addonCode] = __('billing::checkout.coupon_already_applied');
            return;
        }

        if (! $this->canAddMoreCouponsFor($addonCode)) {
            $this->couponErrors[$addonCode] = __('billing::checkout.coupon_not_stackable_with_current');
            return;
        }

        $billable = $this->readableBillable();
        if (! $billable) {
            return;
        }

        $catalog = app(SubscriptionCatalogInterface::class);
        // At the quantity chosen: one unit of three registers checked a 95.00 order as
        // 65.00 and refused a coupon with an 80.00 minimum.
        $next = $this->addonsAfterEnabling($billable, $addonCode);
        $planCode = $billable->getBillingSubscriptionPlanCode() ?? '';
        $interval = $billable->getBillingSubscriptionInterval() ?? 'monthly';
        $totalSeats = $planCode ? $catalog->includedSeats($planCode) + max(0, $billable->getExtraBillingSeats()) : 0;
        $newNet = $planCode
            ? \GraystackIT\MollieBilling\Support\SubscriptionAmount::net($catalog, $billable, $planCode, $interval, $totalSeats, $next)
            : 0;

        try {
            $coupon = $couponService->validate($code, $billable, [
                'planCode' => $planCode ?: null,
                'interval' => $interval,
                'addonCodes' => $next,
                'orderAmountNet' => $newNet,
                'existingCouponIds' => $this->resolveAppliedCouponIds($current),
                'allowed_types' => [
                    \GraystackIT\MollieBilling\Enums\CouponType::Recurring,
                ],
            ]);
        } catch (InvalidCouponException $e) {
            $this->couponErrors[$addonCode] = $this->translateCouponReason($e->reason());
            return;
        } catch (\Throwable $e) {
            report($e);
            $this->couponErrors[$addonCode] = __('billing::checkout.coupon_failed');
            return;
        }

        $this->appliedCouponCodes[$addonCode][] = (string) $coupon->code;
        $this->appliedCouponInfo[$addonCode][] = [
            'code' => (string) $coupon->code,
            'name' => (string) ($coupon->name ?: $coupon->code),
            'stackable' => (bool) $coupon->stackable,
        ];
        $this->couponInputs[$addonCode] = '';

        $this->refreshAddonPreview($previewService, $addonCode);
    }

    public function removeCoupon(string $addonCode, string $code, PreviewService $service): void
    {
        $code = strtoupper(trim($code));
        $this->appliedCouponCodes[$addonCode] = array_values(array_filter(
            $this->appliedCouponCodes[$addonCode] ?? [],
            fn (string $c) => $c !== $code,
        ));
        $this->appliedCouponInfo[$addonCode] = array_values(array_filter(
            $this->appliedCouponInfo[$addonCode] ?? [],
            fn (array $info) => ($info['code'] ?? null) !== $code,
        ));
        $this->couponErrors[$addonCode] = null;
        $this->refreshAddonPreview($service, $addonCode);
    }

    public function canAddMoreCouponsFor(string $addonCode): bool
    {
        $infos = $this->appliedCouponInfo[$addonCode] ?? [];
        if ($infos === []) {
            return true;
        }

        foreach ($infos as $info) {
            if (! ($info['stackable'] ?? true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, string>  $codes
     * @return array<int, int>
     */
    private function resolveAppliedCouponIds(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        $upper = array_map('strtoupper', $codes);
        $placeholders = implode(',', array_fill(0, count($upper), '?'));

        return Coupon::query()
            ->whereRaw('UPPER(code) IN ('.$placeholders.')', $upper)
            ->pluck('id')
            ->all();
    }

    private function refreshAddonPreview(PreviewService $service, string $addonCode): void
    {
        $this->couponDiscounts[$addonCode] = 0;

        $codes = $this->appliedCouponCodes[$addonCode] ?? [];
        if ($codes === []) {
            return;
        }

        $billable = $this->readableBillable();
        if (! $billable) {
            return;
        }

        $next = $this->addonsAfterEnabling($billable, $addonCode);

        $preview = $service->previewUpdate($billable, new \GraystackIT\MollieBilling\Services\Billing\SubscriptionUpdateRequest(
            addons: $next,
            couponCodes: $codes,
        ));

        $this->couponDiscounts[$addonCode] = (int) ($preview['couponDiscountNet'] ?? 0);
    }

    private function translateCouponReason(string $reason): string
    {
        return match ($reason) {
            'not_found' => __('billing::checkout.coupon_not_found'),
            'inactive' => __('billing::checkout.coupon_inactive'),
            'not_yet_valid' => __('billing::checkout.coupon_not_yet_valid'),
            'expired' => __('billing::checkout.coupon_expired'),
            'globally_exhausted' => __('billing::checkout.coupon_exhausted'),
            'plan_not_applicable' => __('billing::checkout.coupon_plan_mismatch'),
            'interval_not_applicable' => __('billing::checkout.coupon_interval_mismatch'),
            'addon_not_applicable' => __('billing::checkout.coupon_addon_mismatch'),
            'product_not_applicable' => __('billing::checkout.coupon_product_mismatch'),
            'usage_not_applicable' => __('billing::checkout.coupon_usage_mismatch'),
            'min_order_not_met' => __('billing::checkout.coupon_min_order'),
            'requires_billable' => __('billing::checkout.coupon_requires_billable'),
            'recurring_conflict' => __('billing::checkout.coupon_recurring_conflict'),
            'requires_active_subscription' => __('billing::checkout.coupon_requires_active_subscription'),
            'too_close_to_charge' => __('billing::checkout.coupon_too_close_to_charge'),
            'per_billable_limit_reached' => __('billing::checkout.coupon_per_billable_limit_reached'),
            'full_coverage_use_access_grant' => __('billing::checkout.coupon_full_coverage_use_access_grant'),
            'recurring_already_active' => __('billing::checkout.coupon_recurring_already_active'),
            'type_not_allowed_in_context' => __('billing::checkout.coupon_type_not_allowed_in_context'),
            default => __('billing::checkout.coupon_failed'),
        };
    }

    /**
     * The active set once `$addonCode` is enabled, code => quantity: every active addon at
     * the quantity held, this one at the quantity chosen in its dialog. What the order
     * is priced at — the coupon checks, the preview and the booking read the same set.
     *
     * @return array<string, int>
     */
    private function addonsAfterEnabling(Billable $billable, string $addonCode): array
    {
        $addons = \GraystackIT\MollieBilling\Support\AddonQuantities::resolve($billable, $billable->getActiveBillingAddonCodes());
        $addons[$addonCode] = \GraystackIT\MollieBilling\Support\AddonQuantities::isQuantifiable(app(SubscriptionCatalogInterface::class), $addonCode)
            ? $this->chosenQuantity($billable, $addonCode)
            : 1;

        return $addons;
    }

    /** The quantity the billable holds of an addon now; 0 when it is not active. */
    private function heldQuantity(?Billable $billable, string $addonCode): int
    {
        return $billable?->getBillingAddonQuantity($addonCode) ?? 0;
    }

    /**
     * The quantity the dialog shows: the one chosen, else the one held, else the minimum.
     *
     * Only what the customer enters is clamped to the catalog's range. A quantity held
     * outside it (the range was narrowed since) is shown as it is: clamped, the dialog
     * opened on a change nobody chose, quoted it, and "Apply" carried it out.
     */
    private function chosenQuantity(?Billable $billable, string $addonCode): int
    {
        // As stored: what the customer enters is clamped where it is entered (the stepper,
        // `updatedQuantities()`); the seed is the quantity held, and clamping it here
        // turned a held 8 into 5 on the next render of any other action — "Apply" then
        // booked a reduction nobody chose.
        if (isset($this->quantities[$addonCode])) {
            return (int) $this->quantities[$addonCode];
        }

        $held = $this->heldQuantity($billable, $addonCode);

        return $held > 0 ? $held : \GraystackIT\MollieBilling\Support\AddonQuantities::min(app(SubscriptionCatalogInterface::class), $addonCode);
    }

    /** The most units the customer can choose; what they hold where the addon is no longer sold to them. */
    private function maxQuantity(?Billable $billable, string $addonCode): ?int
    {
        $catalog = app(SubscriptionCatalogInterface::class);
        $held = $this->heldQuantity($billable, $addonCode);

        if ($held > 0 && ! \GraystackIT\MollieBilling\Support\AddonCountries::sells($catalog, $addonCode, $billable?->getBillingCountry())) {
            return $held;
        }

        return \GraystackIT\MollieBilling\Support\AddonQuantities::max($catalog, $addonCode);
    }

    private function clampQuantity(string $addonCode, int $quantity): int
    {
        $catalog = app(SubscriptionCatalogInterface::class);
        $min = \GraystackIT\MollieBilling\Support\AddonQuantities::min($catalog, $addonCode);
        $max = $this->maxQuantity($this->readableBillable(), $addonCode);

        return max($min, $max === null ? $quantity : min($max, $quantity));
    }

    public function incrementQuantity(string $addonCode): void
    {
        $this->quantities[$addonCode] = $this->clampQuantity($addonCode, $this->chosenQuantity($this->readableBillable(), $addonCode) + 1);
    }

    public function decrementQuantity(string $addonCode): void
    {
        $this->quantities[$addonCode] = $this->clampQuantity($addonCode, $this->chosenQuantity($this->readableBillable(), $addonCode) - 1);
    }

    public function updatedQuantities(mixed $value, string $addonCode): void
    {
        $this->quantities[$addonCode] = $this->clampQuantity($addonCode, (int) $value);
    }

    /** Close the dialog without a change: the stepper starts from the booked quantity again. */
    public function resetQuantity(string $addonCode): void
    {
        unset($this->quantities[$addonCode]);
    }

    /**
     * Book an active quantifiable addon at the quantity chosen in the dialog — more is
     * charged pro-rata now, fewer credited; the recurring amount follows either way.
     */
    public function applyQuantity(string $addonCode): void
    {
        $this->clearPendingOtherOrder();
        $billable = $this->resolveBillable();
        if (! $billable) return;

        abort_unless(MollieBilling::authorizes(request(), $billable), 403);

        $catalog = app(SubscriptionCatalogInterface::class);

        if (! \GraystackIT\MollieBilling\Support\AddonQuantities::isQuantifiable($catalog, $addonCode)
            || ! in_array($addonCode, $billable->getActiveBillingAddonCodes(), true)
        ) {
            $this->toast(__('billing::portal.flash.error'), 'danger');

            return;
        }

        // The quantity moved since the stepper was opened (another tab, a declined charge):
        // the choice was made against a state that is gone — 3 chosen over 2 held would now
        // take 5 down to 3. Reset and let the customer choose again.
        $held = $this->heldQuantity($billable, $addonCode);
        if (array_key_exists($addonCode, $this->quantitySeeds) && $this->quantitySeeds[$addonCode] !== $held) {
            unset($this->quantities[$addonCode]);
            $this->quantitySeeds[$addonCode] = $held;
            $this->toast(__('billing::portal.addons_quantity.changed_elsewhere'), 'warning');

            return;
        }

        $quantity = $this->chosenQuantity($billable, $addonCode);

        if ($quantity === $held) {
            $this->toast(__('billing::portal.addons_quantity.unchanged'), 'warning');

            return;
        }

        // On a gift, more units are bought like any other extra: a first payment at Mollie.
        $purchase = app(\GraystackIT\MollieBilling\Services\Billing\StartGrantExtrasPurchase::class);
        $addonsAfter = \GraystackIT\MollieBilling\Support\AddonQuantities::resolve($billable, $billable->getActiveBillingAddonCodes());
        $addonsAfter[$addonCode] = $quantity;

        if ($purchase->eligible($billable) && $purchase->needsPayment($billable, $addonsAfter, $billable->getBillingSeatCount())) {
            unset($this->quantities[$addonCode]);
            $this->startGiftPurchase($billable, $addonsAfter);

            return;
        }

        try {
            // Through the service, not the HasBilling shortcut: the page serves any Billable.
            app(\GraystackIT\MollieBilling\Services\Billing\SetAddonQuantity::class)->handle($billable, $addonCode, $quantity);
            $this->pendingAddon = $addonCode;
            $this->pendingAction = 'quantity';
            $this->pendingQuantity = $quantity;
            $this->polling = true;
            unset($this->quantities[$addonCode]);
        } catch (\GraystackIT\MollieBilling\Exceptions\PastDueExpansionNotAllowedException|\GraystackIT\MollieBilling\Exceptions\SubscriptionEndedChangeNotAllowedException|\GraystackIT\MollieBilling\Exceptions\AddonQuantityOutOfRangeException|\GraystackIT\MollieBilling\Exceptions\AddonNotSoldInCountryException $e) {
            $this->toast(\GraystackIT\MollieBilling\Support\ExceptionMessage::for($e), 'danger');
        } catch (\Throwable $e) {
            report($e);
            $this->toast(__('billing::portal.flash.error'), 'danger');
        }
    }

    public function enableAddon(string $addonCode): void
    {
        $this->clearPendingOtherOrder();
        $billable = $this->resolveBillable();
        if (! $billable) return;

        abort_unless(MollieBilling::authorizes(request(), $billable), 403);

        // The view only offers addons the plan allows, but the code arrives from the
        // client and nothing downstream re-checks it: ValidateSubscriptionChange skips
        // its addon validation unless the *plan* changed, so an addon reserved for a
        // higher tier was written into active_addon_codes — and FeatureAccess then
        // granted its features. An unknown code was accepted too and stayed forever as
        // a junk entry priced at 0.
        $catalog = app(SubscriptionCatalogInterface::class);
        $planCode = $billable->getBillingSubscriptionPlanCode();

        if ($planCode === null || ! $catalog->planAllowsAddon($planCode, $addonCode)) {
            $this->toast(__('billing::portal.flash.error'), 'danger');

            return;
        }

        if (! \GraystackIT\MollieBilling\Support\AddonCountries::sells($catalog, $addonCode, $billable->getBillingCountry())) {
            $this->toast(\GraystackIT\MollieBilling\Support\ExceptionMessage::for(
                new \GraystackIT\MollieBilling\Exceptions\AddonNotSoldInCountryException($addonCode, $billable->getBillingCountry(), $catalog->addonName($addonCode)),
            ), 'danger');

            return;
        }

        // An addon may be sold in only one interval, and `addonPriceNet()` answers 0
        // for an interval it does not define — so on the other interval the addon
        // would be enabled, feature-granting, at no charge.
        $interval = $billable->getBillingSubscriptionInterval() ?? 'monthly';

        if (! $catalog->addonOffersInterval($addonCode, $interval)) {
            $this->toast(__('billing::portal.flash.error'), 'danger');

            return;
        }

        // A tenant who was GIVEN their plan buys this addon: the gift stays, only the
        // addon is paid. That needs a payment method first, so it goes to Mollie — and
        // returns as a real subscription whose plan line is waived for as long as the
        // gift runs. Free addons, and everybody else, take the ordinary path below.
        $purchase = app(\GraystackIT\MollieBilling\Services\Billing\StartGrantExtrasPurchase::class);
        // code => quantity: a quantifiable addon is bought at the quantity chosen.
        $addonsAfter = $this->addonsAfterEnabling($billable, $addonCode);

        if ($purchase->eligible($billable) && $purchase->needsPayment($billable, $addonsAfter, $billable->getBillingSeatCount())) {
            $this->startGiftPurchase($billable, $addonsAfter);

            return;
        }

        $codes = $this->appliedCouponCodes[$addonCode] ?? [];

        // A quantifiable addon is enabled at the quantity chosen in the dialog.
        $quantity = \GraystackIT\MollieBilling\Support\AddonQuantities::isQuantifiable($catalog, $addonCode)
            ? $this->chosenQuantity($billable, $addonCode)
            : null;

        try {
            // More than one unit goes through the service: `Billable::enableBillingAddon()`
            // has no quantity, and an implementation without HasBilling booked one unit of
            // the three chosen. One unit stays on the contract method an app may override.
            if ($quantity !== null && $quantity > 1) {
                app(\GraystackIT\MollieBilling\Services\Billing\EnableAddon::class)
                    ->handle($billable, $addonCode, null, $codes !== [] ? $codes : null, $quantity);
            } else {
                $billable->enableBillingAddon($addonCode, null, $codes !== [] ? $codes : null);
            }
            unset($this->quantities[$addonCode]);
            $this->pendingAddon = $addonCode;
            $this->pendingAction = 'enabled';
            $this->polling = true;
            unset(
                $this->appliedCouponCodes[$addonCode],
                $this->appliedCouponInfo[$addonCode],
                $this->couponInputs[$addonCode],
                $this->couponErrors[$addonCode],
                $this->couponDiscounts[$addonCode],
            );
        } catch (\GraystackIT\MollieBilling\Exceptions\PastDueExpansionNotAllowedException|\GraystackIT\MollieBilling\Exceptions\SubscriptionEndedChangeNotAllowedException|\GraystackIT\MollieBilling\Exceptions\AddonNotSoldInCountryException $e) {
            // Not an error to report: the customer is told what to do first.
            $this->toast(\GraystackIT\MollieBilling\Support\ExceptionMessage::for($e), 'danger');
        } catch (\Throwable $e) {
            report($e);
            $this->toast(__('billing::portal.flash.error'), 'danger');
        }
    }

    /**
     * A tenant who was given their plan pays for extras: the gift stays, the extras go
     * to Mollie as a first payment. Shared by enabling an addon and raising a quantity.
     *
     * @param  array<string, int>  $addonsAfter  the complete addon set, code => quantity
     */
    private function startGiftPurchase(\GraystackIT\MollieBilling\Contracts\Billable $billable, array $addonsAfter): void
    {
        try {
            $url = app(\GraystackIT\MollieBilling\Services\Billing\StartGrantExtrasPurchase::class)->handle($billable, $addonsAfter, $billable->getBillingSeatCount());
        } catch (\GraystackIT\MollieBilling\Exceptions\PendingPaymentForAnotherOrderException $e) {
            // An earlier purchase of other extras is still open and Mollie would not
            // withdraw it: until when, and its link — the checkout's notice.
            $this->showPendingOtherOrder($e);

            return;
        } catch (\GraystackIT\MollieBilling\Exceptions\PastDueExpansionNotAllowedException|\GraystackIT\MollieBilling\Exceptions\SubscriptionEndedChangeNotAllowedException|\GraystackIT\MollieBilling\Exceptions\AddonQuantityOutOfRangeException|\GraystackIT\MollieBilling\Exceptions\AddonNotSoldInCountryException $e) {
            // Not an error to report: the customer is told what to do first.
            $this->toast(\GraystackIT\MollieBilling\Support\ExceptionMessage::for($e), 'danger');

            return;
        } catch (\GraystackIT\MollieBilling\Exceptions\BillingCountryRequiredException) {
            // A gifted tenant without billing details: say what is missing and where
            // to add it, instead of "something went wrong".
            $this->toast(__('billing::portal.flash.billing_details_required', [
                'page' => __('billing::portal.nav.billing_data'),
            ]), 'warning');

            return;
        } catch (\Throwable $e) {
            report($e);
            $this->toast(__('billing::portal.flash.error'), 'danger');

            return;
        }

        if ($url === null) {
            $this->toast(__('billing::portal.flash.error'), 'danger');

            return;
        }

        $this->redirect($url, navigate: false);
    }

    public function disableAddon(string $addonCode): void
    {
        $billable = $this->resolveBillable();
        if (! $billable) return;

        abort_unless(MollieBilling::authorizes(request(), $billable), 403);

        try {
            $billable->disableBillingAddon($addonCode);
            $this->pendingAddon = $addonCode;
            $this->pendingAction = 'disabled';
            $this->polling = true;
        } catch (\Throwable $e) {
            report($e);
            $this->toast(__('billing::portal.flash.error'), 'danger');
        }
    }

    public function pollForChange(): void
    {
        $billable = $this->readableBillable();
        if (! $billable) return;

        $meta = $billable->getBillingSubscriptionMeta();

        // Both markers, and the failure one.
        //
        // An addon change books its deferred charge under `pending_prorata_change`;
        // `pending_plan_change` is written only for a real plan or interval switch. Polling
        // on the latter alone meant the very first tick found it empty and announced
        // success while the payment was still open — and it announced success again when
        // the charge was later declined, because `failed()` clears the markers too. The
        // customer read "add-on enabled" for a charge that never went through.
        if (! empty($meta['pending_prorata_change']) || ! empty($meta['pending_plan_change'])) {
            return;
        }

        $this->polling = false;

        $failedAt = $meta['plan_change_failed_at'] ?? null;
        $failedRecently = $failedAt !== null
            && \GraystackIT\MollieBilling\Support\BillingTime::toUtc($failedAt)
                ->greaterThan(\GraystackIT\MollieBilling\Support\BillingTime::nowUtc()->subMinutes(30));

        $name = $this->pendingAddon
            ? (app(SubscriptionCatalogInterface::class)->addonName($this->pendingAddon) ?? $this->pendingAddon)
            : null;

        if ($failedRecently) {
            $this->toast(__('billing::portal.flash.plan_change_failed'), 'danger');
        } else {
            $message = match (true) {
                $name !== null && $this->pendingAction === 'quantity' => __('billing::portal.addons_quantity.flash', ['addon' => $name, 'quantity' => (int) $this->pendingQuantity]),
                $name !== null => __("billing::portal.addons_flash.{$this->pendingAction}", ['addon' => $name]),
                default => __('billing::portal.flash.plan_changed'),
            };
            $this->toast($message, 'success');
        }

        $this->pendingAddon = null;
        $this->pendingAction = null;
        $this->pendingQuantity = null;
    }

    /**
     * Gross amount that toggling one addon charges (positive) or credits (negative) right
     * now, from the same preview the change is priced with. 0 when nothing moves, when
     * there is no billable, or when the change would be refused.
     */
    private function dueNowFor(?\GraystackIT\MollieBilling\Contracts\Billable $billable, string $addonCode, bool $isActive, ?int $targetQuantity = null): int
    {
        if ($billable === null) {
            return 0;
        }

        // A quantity: the addon at that quantity, every other one as it is.
        if ($targetQuantity !== null) {
            $next = \GraystackIT\MollieBilling\Support\AddonQuantities::resolve($billable, $billable->getActiveBillingAddonCodes());
            $next[$addonCode] = $targetQuantity;

            if ($isActive && $targetQuantity === $this->heldQuantity($billable, $addonCode)) {
                return 0;
            }

            try {
                $preview = app(PreviewService::class)->previewUpdate($billable, [
                    'addons' => $next,
                    'coupon_codes' => $isActive ? [] : ($this->appliedCouponCodes[$addonCode] ?? []),
                ]);

                return ($preview['errors'] ?? []) === [] ? (int) ($preview['prorataTotalGross'] ?? 0) : 0;
            } catch (\Throwable) {
                return 0;
            }
        }

        $active = $billable->getActiveBillingAddonCodes();
        $codes = $isActive
            ? array_values(array_diff($active, [$addonCode]))
            : array_values(array_unique([...$active, $addonCode]));

        // A code => quantity map, at the quantity each addon is billed at — the rule
        // `UpdateSubscription::addonQuantities()` prices the change with. A list of codes
        // is read as one unit each, so an addon the app bills three times over was quoted
        // as dropping to one: switching another addon on showed a credit for a change
        // that then charged.
        $next = [];
        foreach ($codes as $code) {
            $next[(string) $code] = $billable->getBillingAddonQuantity((string) $code) ?: 1;
        }

        try {
            $preview = app(PreviewService::class)->previewUpdate($billable, [
                'addons' => $next,
                'coupon_codes' => $isActive ? [] : ($this->appliedCouponCodes[$addonCode] ?? []),
            ]);

            return ($preview['errors'] ?? []) === [] ? (int) ($preview['prorataTotalGross'] ?? 0) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    public function with(): array
    {
        $billable = $this->readableBillable();
        $catalog = app(SubscriptionCatalogInterface::class);
        $interval = $billable?->getBillingSubscriptionInterval() ?? 'monthly';
        $planCode = $billable?->getBillingSubscriptionPlanCode();
        $activeAddons = $billable?->getActiveBillingAddonCodes() ?? [];
        $currencySymbol = BillingMoney::symbol();

        $reverseCharge = $billable !== null
            && method_exists($billable, 'usesReverseCharge')
            && $billable->usesReverseCharge();
        $vatService = app(VatCalculationService::class);
        $country = (string) ($billable?->getBillingCountry() ?? 'AT');

        $addons = [];
        foreach ($catalog->allAddons() as $code) {
            // Not sold where this customer is: not shown at all, as in the checkout — unlike an
            // addon of another plan there is nothing they could do to get it. One they hold
            // stays on the page, it is running and can be switched off.
            if (! in_array($code, $activeAddons, true) && ! \GraystackIT\MollieBilling\Support\AddonCountries::sells($catalog, $code, $billable?->getBillingCountry())) {
                continue;
            }

            $allowed = $planCode ? $catalog->planAllowsAddon($planCode, $code) : false;
            $netPrice = $catalog->addonPriceNet($code, $interval);

            // Display gross to B2C, net to B2B with valid reverse-charge.
            $displayPrice = $netPrice;
            if ($netPrice > 0 && ! $reverseCharge && $billable !== null) {
                try {
                    $displayPrice = (int) $vatService->calculate($country, $netPrice, $billable)['gross'];
                } catch (\Throwable) {
                    // fall back to net
                }
            }

            // The per-seat part, shown next to the base price ("10,00 € + 2,00 €/seat").
            $seatPriceNet = $catalog->addonSeatPriceNet($code, $interval);
            $displaySeatPrice = $seatPriceNet;
            if ($seatPriceNet !== null && $seatPriceNet > 0 && ! $reverseCharge && $billable !== null) {
                try {
                    $displaySeatPrice = (int) $vatService->calculate($country, $seatPriceNet, $billable)['gross'];
                } catch (\Throwable) {
                    // fall back to net
                }
            }

            $isActive = in_array($code, $activeAddons, true);
            $quantifiable = \GraystackIT\MollieBilling\Support\AddonQuantities::isQuantifiable($catalog, $code);
            $heldQuantity = $this->heldQuantity($billable, $code);

            // The held quantity moved under an open stepper (a declined charge put 5 back
            // to 2, another tab changed it): its seed describes a state that is gone, and
            // kept it quoted a "change" back to the old quantity.
            if ($quantifiable && ($this->quantitySeeds[$code] ?? null) !== $heldQuantity) {
                unset($this->quantities[$code]);
                $this->quantitySeeds[$code] = $heldQuantity;
            }

            $chosenQuantity = $quantifiable ? $this->chosenQuantity($billable, $code) : 1;

            $grants = [];
            foreach (\GraystackIT\MollieBilling\Support\AddonQuantities::grantedCapacities($catalog, $code) as $capacity => $amount) {
                $grants[] = __('billing::portal.addons_quantity.grants', [
                    'amount' => $amount,
                    'capacity' => \GraystackIT\MollieBilling\Support\AddonQuantities::capacityName($catalog, $capacity),
                ]);
            }

            if ($quantifiable) {
                // Seeds the stepper's input; `resetQuantity()` drops it again.
                $this->quantities[$code] ??= $chosenQuantity;
            }

            $addons[] = [
                'code' => $code,
                'name' => $catalog->addonName($code) ?? $code,
                'quantifiable' => $quantifiable,
                'heldQuantity' => $heldQuantity,
                'chosenQuantity' => $chosenQuantity,
                'minQuantity' => \GraystackIT\MollieBilling\Support\AddonQuantities::min($catalog, $code),
                'maxQuantity' => $this->maxQuantity($billable, $code),
                'grants' => $grants,
                // What the chosen quantity moves now: charged up, credited down.
                'quantityDueNowGross' => $quantifiable && $isActive
                    ? $this->dueNowFor($billable, $code, true, $chosenQuantity)
                    : 0,
                'price' => $displayPrice,
                'netPrice' => $netPrice,
                'seatPriceNet' => $seatPriceNet,
                'seatPrice' => $seatPriceNet !== null && $seatPriceNet > 0 ? $displaySeatPrice : null,
                'includedSeats' => $catalog->addonIncludedSeats($code),
                // Base AND per-seat price — an addon with base 0 and a seat price is not free.
                'isFree' => $catalog->addonIsFree($code, $interval),
                // What switching this addon on (positive) or off (negative) moves NOW, gross
                // — the pro-rata charge or credit, as the change will book it. The card
                // shows the recurring price; the confirm dialog shows this.
                'dueNowGross' => $quantifiable && ! $isActive
                    ? $this->dueNowFor($billable, $code, false, $chosenQuantity)
                    : $this->dueNowFor($billable, $code, $isActive),
                // Only what a customer should read; a hidden feature code still unlocks.
                // One not unlocked in the customer's country is not promised.
                'features' => \GraystackIT\MollieBilling\Support\FeatureCountries::unlocked($catalog, $catalog->visibleAddonFeatures($code), $billable?->getBillingCountry()),
                'isActive' => in_array($code, $activeAddons, true),
                'isAllowed' => $allowed,
            ];
        }

        $capacities = [];
        if ($billable !== null && $planCode) {
            foreach (\GraystackIT\MollieBilling\Support\AddonQuantities::all($catalog, $billable, $planCode, $activeAddons) as $key => $row) {
                $capacities[] = [
                    'key' => $key,
                    'name' => \GraystackIT\MollieBilling\Support\AddonQuantities::capacityName($catalog, $key),
                    'included' => $row['included'],
                    'fromAddons' => array_sum($row['addons']),
                    'total' => $row['total'],
                ];
            }
        }

        return [
            'billable' => $billable,
            'addons' => $addons,
            'capacities' => $capacities,
            'interval' => $interval,
            'currencySymbol' => $currencySymbol,
            'catalog' => $catalog,
            'hasPendingPlanChange' => $billable?->hasPendingBillingPlanChange() ?? false,
            // Cancelled at the period end and still running: no paid addon is booked into
            // a period that ends anyway (decision 5) — the date the hint names, or null.
            // A free plan says its own sentence already.
            'graceEndsOn' => $billable !== null
                && ! $billable->isLocalBillingSubscription()
                && \GraystackIT\MollieBilling\Exceptions\SubscriptionEndingBookingNotAllowedException::appliesTo($billable)
                    ? \GraystackIT\MollieBilling\Exceptions\SubscriptionEndingBookingNotAllowedException::endDate($billable)
                    : null,
            'reverseCharge' => $reverseCharge,
            'showNetAndGross' => \GraystackIT\MollieBilling\Support\BillingPriceDisplay::forBillable($billable),
        ];
    }
};

?>

<div class="space-y-6" @if ($polling) wire:poll.3s="pollForChange" @endif>
    {{-- Page header --}}
    <div>
        <flux:heading size="xl">{{ __('billing::portal.addons') }}</flux:heading>
        <flux:subheading>
            {{ __('billing::portal.addons_subtitle') }}
        </flux:subheading>
    </div>

    @if ($polling)
        <flux:callout icon="arrow-path" color="blue" inline>{{ __('billing::portal.flash.plan_change_pending_payment') }}</flux:callout>
    @endif

    {{-- A changed order waits for an earlier payment Mollie would not withdraw --}}
    @if ($pendingOtherOrder)
        <x-mollie-billing::pending-other-order :until="$pendingOtherOrderUntil" :timezone="$pendingOtherOrderTimezone" :url="$pendingOtherOrderUrl" x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'center' })" />
    @endif

    @if ($hasPendingPlanChange)
        <flux:callout icon="arrow-path" color="blue" inline>
            {{ __('billing::portal.pending_change_blocks_modifications') }}
        </flux:callout>
    @endif

    {{-- A gifted tenant may never have been through a checkout and so may have no
         billing address. Extras cannot be priced without the billing country — say so
         here, with the way to fix it, rather than only when the purchase is refused. --}}
    @if ($billable
        && app(\GraystackIT\MollieBilling\Services\Billing\StartGrantExtrasPurchase::class)->eligible($billable)
        && trim((string) ($billable->getBillingCountry() ?? '')) === '')
        <flux:callout variant="warning" icon="exclamation-triangle" dusk="billing-details-required">
            <span>{{ __('billing::portal.flash.billing_details_required', ['page' => __('billing::portal.nav.billing_data')]) }}</span>
            <flux:button :href="route(\GraystackIT\MollieBilling\Support\BillingRoute::name('billing-data'), \GraystackIT\MollieBilling\MollieBilling::resolveUrlParameters($billable))" variant="primary" size="sm" class="mt-3">
                {{ __('billing::portal.nav.billing_data') }}
            </flux:button>
        </flux:callout>
    @endif

    @if ($billable && $billable->isLocalBillingSubscription())
        @php
            $isAccessGrant = ($billable->getBillingSubscriptionStatus()->value !== 'cancelled')
                && ($billable->getBillingSubscriptionEndsAt()?->isFuture() ?? false);
        @endphp
        @if ($isAccessGrant)
            {{-- A gift is not a dead end: paid addons can be bought on top of it. --}}
            <flux:callout icon="gift" color="teal">
                <span>{{ __('billing::portal.access_grant_extras_available', ['date' => \GraystackIT\MollieBilling\Support\BillingTime::billingDay($billable->getBillingSubscriptionEndsAt())?->translatedFormat('d. M Y')]) }}</span>
            </flux:callout>
        @else
            <flux:callout icon="information-circle" color="blue">
                <span>{{ __('billing::portal.free_plan_no_paid_extras') }}</span>
                <flux:button :href="route(\GraystackIT\MollieBilling\Support\BillingRoute::name('plan'), \GraystackIT\MollieBilling\MollieBilling::resolveUrlParameters($billable))" variant="primary" size="sm" class="mt-3">
                    {{ __('billing::portal.plan_change') }}
                </flux:button>
            </flux:callout>
        @endif
    @endif

    @if (! $billable)
        <flux:callout variant="warning" icon="exclamation-triangle">
            {{ __('billing::portal.no_billable') }}
        </flux:callout>
    @elseif (empty($addons))
        <flux:callout icon="information-circle" color="zinc" inline>
            {{ __('billing::portal.addons_none_available') }}
        </flux:callout>
    @else
        @if ($billable->isBillingPastDue())
            <flux:callout variant="warning" icon="exclamation-triangle" class="mb-4">
                {{ __('billing::portal.error_past_due_expansion') }}
            </flux:callout>
        @endif
        @if ($graceEndsOn)
            <flux:callout icon="information-circle" color="zinc" class="mb-4" dusk="addons-grace-blocked">
                <span>{{ __('billing::portal.error_subscription_ending_addons', ['date' => $graceEndsOn]) }}</span>
                <flux:button :href="route(\GraystackIT\MollieBilling\Support\BillingRoute::name('index'), \GraystackIT\MollieBilling\MollieBilling::resolveUrlParameters($billable))" variant="primary" size="sm" icon="arrow-path" class="mt-3">
                    {{ __('billing::portal.grace_withdraw_cancellation') }}
                </flux:button>
            </flux:callout>
        @endif
        @if ($capacities !== [])
            <flux:card class="space-y-4" dusk="capacities">
                <div>
                    <flux:heading size="lg">{{ __('billing::portal.capacities.title') }}</flux:heading>
                    <flux:text class="text-sm">{{ __('billing::portal.capacities.subtitle') }}</flux:text>
                </div>
                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($capacities as $capacity)
                        <div class="rounded-lg border border-zinc-200 px-4 py-3 dark:border-zinc-700" dusk="capacity-{{ $capacity['key'] }}">
                            <flux:text class="text-sm font-medium text-zinc-600 dark:text-zinc-300">{{ $capacity['name'] }}</flux:text>
                            <div class="text-3xl font-bold tabular-nums tracking-tight">{{ $capacity['total'] }}</div>
                            <flux:text class="text-xs tabular-nums text-zinc-500">
                                {{ __('billing::portal.capacities.included', ['count' => $capacity['included']]) }}@if ($capacity['fromAddons'] > 0) · {{ __('billing::portal.capacities.from_addons', ['count' => $capacity['fromAddons']]) }}@endif
                            </flux:text>
                        </div>
                    @endforeach
                </div>
            </flux:card>
        @endif

        <div class="space-y-4">
            @foreach ($addons as $addon)
                <flux:card class="relative p-0! hover:shadow-md transition">
                    <div class="flex flex-col gap-4 px-6 py-6 sm:flex-row sm:items-start sm:justify-between">
                        {{-- Left: info --}}
                        <div class="flex items-start gap-4">
                            <div class="flex size-10 shrink-0 items-center justify-center rounded-full bg-zinc-100 dark:bg-zinc-800">
                                <flux:icon.puzzle-piece class="size-5 text-zinc-400" />
                            </div>
                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <flux:heading size="lg">{{ $addon['name'] }}</flux:heading>
                                    @if ($addon['isActive'])
                                        <flux:badge size="sm" color="lime" dusk="addon-active-{{ $addon['code'] }}">{{ __('billing::portal.active') }}</flux:badge>
                                    @endif
                                    @if ($addon['quantifiable'] && $addon['isActive'])
                                        <flux:badge size="sm" color="sky" dusk="addon-quantity-{{ $addon['code'] }}">{{ trans_choice('billing::portal.addons_quantity.booked', $addon['heldQuantity'], ['count' => $addon['heldQuantity']]) }}</flux:badge>
                                    @endif
                                </div>
                                @if ($addon['grants'] !== [])
                                    <flux:text class="text-sm text-zinc-500">{{ implode(' · ', $addon['grants']) }}</flux:text>
                                @endif
                                @if (count($addon['features']) > 0)
                                    <div class="flex flex-wrap gap-1.5">
                                        @foreach ($addon['features'] as $feature)
                                            <span class="inline-flex items-center gap-1 text-sm text-zinc-500 dark:text-zinc-400">
                                                <flux:icon.check class="size-3.5 text-emerald-500" />
                                                {{ $catalog->featureName($feature) }}
                                            </span>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        </div>

                        {{-- Right: price + action --}}
                        {{-- Fixed widths: every card's price and action line up in one column. --}}
                        <div class="flex items-start gap-6 sm:shrink-0">
                            <div class="w-52 text-right">
                                <div class="flex items-baseline justify-end gap-1">
                                    <span class="text-2xl font-bold tabular-nums tracking-tight"><x-mollie-billing::price-details :net="$addon['netPrice']" :show-both="$showNetAndGross">{{ BillingMoney::format($addon['price']) }}</x-mollie-billing::price-details></span>
                                    <span class="text-sm text-zinc-400">@if ($addon['quantifiable']){{ __('billing::portal.addons_quantity.per_unit') }} @endif{{ $interval === 'monthly' ? __('billing::portal.per_month') : __('billing::portal.per_year') }}</span>
                                </div>
                                @if ($addon['quantifiable'] && $addon['isActive'] && $addon['heldQuantity'] > 1)
                                    <flux:text class="text-xs tabular-nums text-zinc-500">{{ $addon['heldQuantity'] }} × {{ BillingMoney::format($addon['price']) }} = {{ BillingMoney::format($addon['price'] * $addon['heldQuantity']) }}</flux:text>
                                @endif
                                @if ($addon['seatPrice'] !== null)
                                    <flux:text class="text-xs tabular-nums text-zinc-500"><x-mollie-billing::price-details :net="$addon['seatPriceNet']" :show-both="$showNetAndGross" :net-label="__('billing::portal.addon_price_per_seat', ['price' => BillingMoney::format($addon['seatPriceNet'])])">{{ __('billing::portal.addon_price_per_seat', ['price' => BillingMoney::format($addon['seatPrice'])]) }}</x-mollie-billing::price-details>@if ($addon['includedSeats'] > 0) · {{ trans_choice('billing::portal.addon_included_seats', $addon['includedSeats'], ['count' => $addon['includedSeats']]) }}@endif</flux:text>
                                @endif
                                @unless ($showNetAndGross)
                                    <flux:text class="text-xs text-zinc-400">{{ $reverseCharge ? __('billing::portal.prices_excl_vat') : __('billing::portal.prices_incl_vat') }}</flux:text>
                                @endunless
                            </div>

                            @php
                                // A free plan cannot be charged for an addon. A GIFTED plan can: the
                                // purchase collects a payment method and keeps the gift.
                                $localBlocksThisAddon = $billable
                                    && $billable->isLocalBillingSubscription()
                                    && ! $addon['isFree']
                                    && ! app(\GraystackIT\MollieBilling\Services\Billing\StartGrantExtrasPurchase::class)->eligible($billable);
                            @endphp
                            <div class="w-40 flex flex-col items-stretch gap-2">
                                @if (! $hasPendingPlanChange && $addon['isActive'] && $addon['quantifiable'] && (! $billable->isLocalBillingSubscription() || app(\GraystackIT\MollieBilling\Services\Billing\StartGrantExtrasPurchase::class)->eligible($billable)))
                                    <flux:modal.trigger name="quantity-addon-{{ $addon['code'] }}">
                                        <flux:button class="w-full" size="sm" variant="primary" icon="adjustments-horizontal" dusk="change-quantity-{{ $addon['code'] }}">
                                            {{ __('billing::portal.addons_quantity.change') }}
                                        </flux:button>
                                    </flux:modal.trigger>
                                @endif
                                @if ($hasPendingPlanChange)
                                    <flux:button class="w-full" size="sm" variant="ghost" disabled>
                                        {{ $addon['isActive'] ? __('billing::portal.addons_disable') : __('billing::portal.addons_enable') }}
                                    </flux:button>
                                @elseif ($addon['isActive'])
                                    <flux:modal.trigger name="disable-addon-{{ $addon['code'] }}">
                                        <flux:button class="w-full" size="sm" variant="ghost" icon="x-circle">
                                            {{ __('billing::portal.addons_disable') }}
                                        </flux:button>
                                    </flux:modal.trigger>
                                @elseif ($localBlocksThisAddon || ($graceEndsOn && ! $addon['isFree'] && $addon['isAllowed']))
                                    <flux:button class="w-full" size="sm" variant="ghost" disabled dusk="addon-enable-blocked-{{ $addon['code'] }}">
                                        {{ __('billing::portal.addons_enable') }}
                                    </flux:button>
                                @elseif ($addon['isAllowed'])
                                    <flux:modal.trigger name="enable-addon-{{ $addon['code'] }}">
                                        <flux:button class="w-full" size="sm" variant="primary">
                                            {{ __('billing::portal.addons_enable') }}
                                        </flux:button>
                                    </flux:modal.trigger>
                                @else
                                    <flux:tooltip :content="__('billing::portal.addons_not_available')">
                                        <flux:badge size="sm" color="zinc" icon="lock-closed">
                                            {{ __('billing::portal.addons_not_available_short') }}
                                        </flux:badge>
                                    </flux:tooltip>
                                @endif
                            </div>
                        </div>
                    </div>
                </flux:card>

                {{-- Enable confirm modal --}}
                @if (! $addon['isActive'] && $addon['isAllowed'] && ! ($graceEndsOn && ! $addon['isFree']))
                    <flux:modal name="enable-addon-{{ $addon['code'] }}" class="max-w-md">
                        <div class="space-y-6">
                            <div class="space-y-2">
                                <flux:heading size="lg">{{ __('billing::portal.addons_enable_confirm.title') }}</flux:heading>
                                <flux:text>{{ __('billing::portal.addons_enable_confirm.body', ['addon' => $addon['name'], 'price' => BillingMoney::format($addon['price'] * ($addon['quantifiable'] ? $addon['chosenQuantity'] : 1)), 'interval' => $interval === 'monthly' ? __('billing::portal.per_month') : __('billing::portal.per_year')]) }}</flux:text>
                                @if ($addon['quantifiable'])
                                    <div class="space-y-1">
                                    <flux:label>{{ __('billing::portal.addons_quantity.quantity') }}</flux:label>
                                    <div class="flex items-center gap-2" dusk="quantity-stepper-{{ $addon['code'] }}">
                                        <flux:button size="sm" icon="minus" wire:click="decrementQuantity({{ \Illuminate\Support\Js::from($addon['code']) }})" :disabled="$addon['chosenQuantity'] <= $addon['minQuantity']" :aria-label="__('billing::portal.addons_quantity.decrease')" dusk="quantity-decrease-{{ $addon['code'] }}" />
                                        <div class="w-20">
                                            <flux:input type="number" size="sm" class:input="text-center tabular-nums" wire:model.live.debounce.400ms="quantities.{{ $addon['code'] }}" :min="$addon['minQuantity']" :max="$addon['maxQuantity']" dusk="quantity-input-{{ $addon['code'] }}" />
                                        </div>
                                        <flux:button size="sm" icon="plus" wire:click="incrementQuantity({{ \Illuminate\Support\Js::from($addon['code']) }})" :disabled="$addon['maxQuantity'] !== null && $addon['chosenQuantity'] >= $addon['maxQuantity']" :aria-label="__('billing::portal.addons_quantity.increase')" dusk="quantity-increase-{{ $addon['code'] }}" />
                                    </div>
                                    <flux:text class="text-xs text-zinc-500">
                                        {{ $addon['maxQuantity'] === null
                                            ? __('billing::portal.addons_quantity.range', ['min' => $addon['minQuantity']])
                                            : __('billing::portal.addons_quantity.range_max', ['min' => $addon['minQuantity'], 'max' => $addon['maxQuantity']]) }}
                                    </flux:text>
                                    <div class="flex items-baseline justify-between pt-2 text-sm">
                                        <span class="text-zinc-600 dark:text-zinc-300">{{ __('billing::portal.addons_quantity.total') }}</span>
                                        <span class="tabular-nums font-medium text-zinc-800 dark:text-zinc-100" dusk="quantity-total-{{ $addon['code'] }}">{{ $addon['chosenQuantity'] }} × {{ BillingMoney::format($addon['price']) }} = {{ BillingMoney::format($addon['price'] * $addon['chosenQuantity']) }} {{ $interval === 'monthly' ? __('billing::portal.per_month') : __('billing::portal.per_year') }}</span>
                                    </div>
                                </div>
                                @endif
                                @if ($addon['dueNowGross'] > 0)
                                    <div class="flex items-baseline justify-between text-sm">
                                        <span class="text-zinc-600 dark:text-zinc-300">{{ __('billing::portal.preview_due_now') }}</span>
                                        <span dusk="addon-due-now-{{ $addon['code'] }}" class="tabular-nums font-medium text-zinc-800 dark:text-zinc-100">{{ BillingMoney::format($addon['dueNowGross']) }}</span>
                                    </div>
                                @endif
                            </div>

                            <div class="space-y-2">
                                @foreach (($appliedCouponInfo[$addon['code']] ?? []) as $info)
                                    <div class="flex items-center justify-between gap-2 rounded-md border border-emerald-300/60 bg-emerald-50/60 px-2.5 py-1.5 dark:border-emerald-800/50 dark:bg-emerald-900/20">
                                        <div class="flex items-center gap-2 text-sm">
                                            <flux:icon.ticket class="size-3.5 text-emerald-600 dark:text-emerald-400" />
                                            <span class="font-medium tabular-nums text-emerald-700 dark:text-emerald-300">{{ $info['code'] }}</span>
                                            @if (! ($info['stackable'] ?? true))
                                                <span class="text-xs text-zinc-400">{{ __('billing::portal.coupon_not_stackable') }}</span>
                                            @endif
                                        </div>
                                        <flux:button
                                            size="xs"
                                            variant="ghost"
                                            icon="x-mark"
                                            wire:click="removeCoupon({{ \Illuminate\Support\Js::from($addon['code']) }}, {{ \Illuminate\Support\Js::from($info['code']) }})"
                                            :aria-label="__('billing::checkout.remove_coupon')"
                                        />
                                    </div>
                                @endforeach

                                @if ($this->canAddMoreCouponsFor($addon['code']))
                                    <flux:input.group>
                                        <flux:input
                                            wire:model="couponInputs.{{ $addon['code'] }}"
                                            wire:keydown.enter.prevent="applyCoupon('{{ $addon['code'] }}')"
                                            :placeholder="__('billing::portal.coupon_code_placeholder')"
                                        />
                                        <flux:button type="button" wire:click="applyCoupon('{{ $addon['code'] }}')" icon="check">
                                            {{ __('billing::portal.coupon_redeem_button') }}
                                        </flux:button>
                                    </flux:input.group>
                                @endif

                                @if (($couponDiscounts[$addon['code']] ?? 0) > 0)
                                    <flux:text class="text-xs text-emerald-600 dark:text-emerald-400">
                                        −{{ BillingMoney::format($couponDiscounts[$addon['code']] ?? 0) }} {{ __('billing::portal.coupon_discount_applied') }}
                                    </flux:text>
                                @endif

                                @if (! empty($couponErrors[$addon['code']] ?? null))
                                    <flux:text class="text-xs text-rose-600 dark:text-rose-400">{{ $couponErrors[$addon['code']] }}</flux:text>
                                @endif
                            </div>

                            <div class="flex justify-end gap-2">
                                <flux:modal.close>
                                    <flux:button variant="ghost">{{ __('billing::portal.addons_enable_confirm.cancel') }}</flux:button>
                                </flux:modal.close>
                                <flux:button variant="primary" wire:click="enableAddon('{{ $addon['code'] }}')" x-on:click="$flux.modal('enable-addon-{{ $addon['code'] }}').close()">
                                    {{ __('billing::portal.addons_enable_confirm.confirm') }}
                                </flux:button>
                            </div>
                        </div>
                    </flux:modal>
                @endif

                {{-- Disable confirm modal --}}
                @if ($addon['isActive'])
                    <flux:modal name="disable-addon-{{ $addon['code'] }}" class="max-w-md">
                        <div class="space-y-6">
                            <div class="space-y-2">
                                <flux:heading size="lg">{{ __('billing::portal.addons_disable_confirm.title') }}</flux:heading>
                                <flux:text>{{ __('billing::portal.addons_disable_confirm.body', ['addon' => $addon['name']]) }}</flux:text>
                                @if ($addon['dueNowGross'] < 0)
                                    <div class="flex items-baseline justify-between text-sm">
                                        <span class="text-zinc-600 dark:text-zinc-300">{{ __('billing::portal.preview_credit_now') }}</span>
                                        <span dusk="addon-credit-{{ $addon['code'] }}" class="tabular-nums font-medium text-emerald-600 dark:text-emerald-400">{{ BillingMoney::format(abs($addon['dueNowGross'])) }}</span>
                                    </div>
                                @endif
                            </div>
                            <div class="flex justify-end gap-2">
                                <flux:modal.close>
                                    <flux:button variant="ghost">{{ __('billing::portal.addons_disable_confirm.keep') }}</flux:button>
                                </flux:modal.close>
                                <flux:button variant="danger" wire:click="disableAddon('{{ $addon['code'] }}')" x-on:click="$flux.modal('disable-addon-{{ $addon['code'] }}').close()">
                                    {{ __('billing::portal.addons_disable_confirm.confirm') }}
                                </flux:button>
                            </div>
                        </div>
                    </flux:modal>
                @endif

                {{-- Quantity modal: more is charged pro-rata now, fewer is credited --}}
                @if ($addon['isActive'] && $addon['quantifiable'])
                    <flux:modal name="quantity-addon-{{ $addon['code'] }}" class="max-w-md" wire:close="resetQuantity({{ \Illuminate\Support\Js::from($addon['code']) }})">
                        <div class="space-y-6">
                            <div class="space-y-2">
                                <flux:heading size="lg">{{ __('billing::portal.addons_quantity.confirm_title', ['addon' => $addon['name']]) }}</flux:heading>
                                <flux:text>{{ trans_choice('billing::portal.addons_quantity.confirm_body', $addon['heldQuantity'], ['current' => $addon['heldQuantity']]) }}</flux:text>
                            </div>

                                <div class="space-y-1">
                                    <flux:label>{{ __('billing::portal.addons_quantity.quantity') }}</flux:label>
                                    <div class="flex items-center gap-2" dusk="quantity-stepper-{{ $addon['code'] }}">
                                        <flux:button size="sm" icon="minus" wire:click="decrementQuantity({{ \Illuminate\Support\Js::from($addon['code']) }})" :disabled="$addon['chosenQuantity'] <= $addon['minQuantity']" :aria-label="__('billing::portal.addons_quantity.decrease')" dusk="quantity-decrease-{{ $addon['code'] }}" />
                                        <div class="w-20">
                                            <flux:input type="number" size="sm" class:input="text-center tabular-nums" wire:model.live.debounce.400ms="quantities.{{ $addon['code'] }}" :min="$addon['minQuantity']" :max="$addon['maxQuantity']" dusk="quantity-input-{{ $addon['code'] }}" />
                                        </div>
                                        <flux:button size="sm" icon="plus" wire:click="incrementQuantity({{ \Illuminate\Support\Js::from($addon['code']) }})" :disabled="$addon['maxQuantity'] !== null && $addon['chosenQuantity'] >= $addon['maxQuantity']" :aria-label="__('billing::portal.addons_quantity.increase')" dusk="quantity-increase-{{ $addon['code'] }}" />
                                    </div>
                                    <flux:text class="text-xs text-zinc-500">
                                        {{ $addon['maxQuantity'] === null
                                            ? __('billing::portal.addons_quantity.range', ['min' => $addon['minQuantity']])
                                            : __('billing::portal.addons_quantity.range_max', ['min' => $addon['minQuantity'], 'max' => $addon['maxQuantity']]) }}
                                    </flux:text>
                                    <div class="flex items-baseline justify-between pt-2 text-sm">
                                        <span class="text-zinc-600 dark:text-zinc-300">{{ __('billing::portal.addons_quantity.total') }}</span>
                                        <span class="tabular-nums font-medium text-zinc-800 dark:text-zinc-100" dusk="quantity-total-{{ $addon['code'] }}">{{ $addon['chosenQuantity'] }} × {{ BillingMoney::format($addon['price']) }} = {{ BillingMoney::format($addon['price'] * $addon['chosenQuantity']) }} {{ $interval === 'monthly' ? __('billing::portal.per_month') : __('billing::portal.per_year') }}</span>
                                    </div>
                                </div>

                            @if ($addon['quantityDueNowGross'] > 0)
                                <div class="flex items-baseline justify-between text-sm">
                                    <span class="text-zinc-600 dark:text-zinc-300">{{ __('billing::portal.preview_due_now') }}</span>
                                    <span dusk="quantity-due-now-{{ $addon['code'] }}" class="tabular-nums font-medium text-zinc-800 dark:text-zinc-100">{{ BillingMoney::format($addon['quantityDueNowGross']) }}</span>
                                </div>
                            @elseif ($addon['quantityDueNowGross'] < 0)
                                <div class="flex items-baseline justify-between text-sm">
                                    <span class="text-zinc-600 dark:text-zinc-300">{{ __('billing::portal.preview_credit_now') }}</span>
                                    <span dusk="quantity-credit-{{ $addon['code'] }}" class="tabular-nums font-medium text-emerald-600 dark:text-emerald-400">{{ BillingMoney::format(abs($addon['quantityDueNowGross'])) }}</span>
                                </div>
                            @endif

                            <div class="flex justify-end gap-2">
                                <flux:modal.close>
                                    <flux:button variant="ghost">{{ __('billing::portal.addons_enable_confirm.cancel') }}</flux:button>
                                </flux:modal.close>
                                <flux:button variant="primary" wire:click="applyQuantity({{ \Illuminate\Support\Js::from($addon['code']) }})" x-on:click="$flux.modal('quantity-addon-{{ $addon['code'] }}').close()" :disabled="$addon['chosenQuantity'] === $addon['heldQuantity']" dusk="apply-quantity-{{ $addon['code'] }}">
                                    {{ __('billing::portal.addons_quantity.apply') }}
                                </flux:button>
                            </div>
                        </div>
                    </flux:modal>
                @endif
            @endforeach
        </div>
    @endif
</div>
