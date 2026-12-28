<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Services\Billing;

use GraystackIT\MollieBilling\Contracts\Billable;
use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;
use GraystackIT\MollieBilling\Enums\PendingChangeCancelOutcome;
use GraystackIT\MollieBilling\Enums\PlanChangeMode;
use GraystackIT\MollieBilling\Enums\SubscriptionSource;
use GraystackIT\MollieBilling\Enums\SubscriptionStatus;
use GraystackIT\MollieBilling\Events\AddonDisabled;
use GraystackIT\MollieBilling\Events\AddonEnabled;
use GraystackIT\MollieBilling\Events\AddonQuantityChanged;
use GraystackIT\MollieBilling\Events\PlanChanged;
use GraystackIT\MollieBilling\Events\SeatsChanged;
use GraystackIT\MollieBilling\Events\SubscriptionUpdated;
use GraystackIT\MollieBilling\Exceptions\InvalidSubscriptionStateException;
use GraystackIT\MollieBilling\Services\Wallet\WalletPlanChangeAdjuster;
use GraystackIT\MollieBilling\Support\AddonQuantities;
use GraystackIT\MollieBilling\Support\BillingPolicy;
use GraystackIT\MollieBilling\Support\BillingTime;
use GraystackIT\MollieBilling\Support\SubscriptionAmount;
use GraystackIT\MollieBilling\Support\SubscriptionMetaHygiene;
use GraystackIT\MollieBilling\Support\Concerns\MutatesBillingMeta;
use GraystackIT\MollieBilling\Scopes\BillingScope;
use Illuminate\Database\Eloquent\Model;
use GraystackIT\MollieBilling\Exceptions\SubscriptionChangeInProgressException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use GraystackIT\MollieBilling\Support\MollieCall;

class UpdateSubscription
{
    use MutatesBillingMeta;

    /**
     * The recurring-coupon marker of the change being run, for applyProrata()'s intent —
     * see runUpdate().
     *
     * @var ?array<string, mixed>
     */
    private ?array $prorataCouponMarker = null;

    public function __construct(
        private readonly CouponService $couponService,
        private readonly SubscriptionCatalogInterface $catalog,
        private readonly ValidateSubscriptionChange $validator,
        private readonly ScheduleSubscriptionChange $scheduleService,
        private readonly WalletPlanChangeAdjuster $walletAdjuster,
        private readonly ProrataExecutor $prorataExecutor,
        private readonly MollieSubscriptionPatcher $subscriptionPatcher,
    ) {
    }

    /**
     * Apply a subscription change.
     *
     * `$request` is normally an absolute description of the target state. Pass a
     * **closure** instead when the payload can only be computed from the current
     * state — enabling *one* addon, moving the seat count by a delta. The closure
     * receives the billable refreshed under the change lock and returns the payload,
     * so the read and the write share one critical section.
     *
     * That is the only correct way to express a relative mutation here. Computing the
     * absolute list before calling is a lost update (two concurrent enables both read
     * `[]`, the second overwrites the first, and an addon that was just paid for is
     * silently disabled). Wrapping the call in `DB::transaction` to serialise the read
     * — which is what the addon services used to do — is worse still: it puts every
     * Mollie call this method makes inside a transaction that a later throw rolls back.
     *
     * @param  array<string, mixed>|SubscriptionUpdateRequest|\Closure(Billable): (array<string, mixed>|SubscriptionUpdateRequest)  $request
     */
    public function update(Billable $billable, array|SubscriptionUpdateRequest|\Closure $request): array
    {
        if ($request instanceof \Closure) {
            /** @var Model&Billable $billable */
            return $this->withChangeLock($billable, function () use ($billable, $request): array {
                $billable->refresh();

                return $this->prepareAndRun($billable, SubscriptionUpdateRequest::from($request($billable)));
            });
        }

        $dto = SubscriptionUpdateRequest::from($request);

        $scheduled = $this->prepare($billable, $dto);

        if ($scheduled !== null) {
            return $scheduled;
        }

        /** @var Model&Billable $billable */
        return $this->withChangeLock($billable, fn (): array => $this->runUpdate($billable, $dto));
    }

    /**
     * Take the previous attempt's outcome markers off once a new change is accepted.
     *
     * The screens ask them "how did the change I am watching end?" and only look at their
     * age, so a declined charge outranked the paid change that followed it for a day (the
     * addon screen: half an hour), and a change the clean-up gave up for a week. See
     * SubscriptionMetaHygiene::withoutPlanChangeOutcome().
     */
    private function dropPreviousChangeOutcome(Billable $billable): void
    {
        if (! $billable instanceof Model) {
            return;
        }

        $meta = $billable->getBillingSubscriptionMeta();

        if (array_intersect(SubscriptionMetaHygiene::PLAN_CHANGE_OUTCOME_KEYS, array_keys($meta)) === []) {
            return;
        }

        $this->mutateBillingMeta($billable, static function (array $current): ?array {
            $next = SubscriptionMetaHygiene::withoutPlanChangeOutcome($current);

            return $next === $current ? null : $next;
        });
    }

    /**
     * Serialised per billable with a cache lock, not with one long transaction.
     *
     * `runUpdate()` reaches Mollie three times — applyProrata() creates payments and posts
     * refunds, and the patcher cancels or PATCHes the subscription — and all three used
     * to sit inside a single DB::transaction together with every local write. Anything
     * throwing after the money moved therefore rolled the local half back while Mollie
     * kept its half: a refund the customer had received with no credit note and
     * `refunded_net` at 0, so the retry refunded again; a cancelled subscription with the
     * local row still saying Mollie/Active. CLAUDE.md states the invariant for the
     * activation path — "must never sit inside a transaction" — and this path violated it
     * with the additional twist that its refund key was deliberately randomised.
     *
     * So the read-and-decide part and the Mollie part run with nothing held, and only the
     * local writes are transactional (phase 3 re-takes the row lock and re-reads, because a
     * job may have touched `subscription_meta` in between). The lock is what keeps two
     * concurrent changes to the same billable apart — the job that the row lock used to
     * serialise against still takes its own row lock inside phase 3.
     *
     * @param  \Closure(): array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function withChangeLock(Billable $billable, \Closure $body): array
    {
        /** @var Model&Billable $billable */
        $lock = Cache::lock('billing:subscription-change:'.$billable->getKey(), 180);

        if (! $lock->get()) {
            throw new SubscriptionChangeInProgressException($billable);
        }

        try {
            return $body();
        } finally {
            $lock->release();
        }
    }

    /**
     * Everything `update()` does before the change lock, for a payload that is already
     * known. Returns the scheduling result when the change is deferred to period end,
     * or null when the caller should proceed with the immediate path.
     *
     * @return array<string, mixed>|null
     */
    private function prepare(Billable $billable, SubscriptionUpdateRequest $dto): ?array
    {
        $applyAt = $this->resolveApplyAt($dto);
        $this->guardPeriodNotLapsed($billable, $dto);

        // Hidden-plan targets are rejected here, before the scheduling branch:
        // scheduled changes never reach ValidateSubscriptionChange in this call,
        // so without this a forged `apply_at=end_of_period` request would be
        // happily stored and only blow up when it is applied at period end.
        // This runs against the caller's model; ScheduleSubscriptionChange::schedule()
        // repeats it on the locked+refreshed row for the immediate-path equivalence.
        if (! $dto->allowHiddenPlan) {
            $this->validator->assertPlanSelectable($billable, $dto->planCode);
        }

        $this->validator->assertPlanSoldInCountry($billable, $dto->planCode);

        if ($applyAt === 'end_of_period') {
            // Safe to hand the caller's own dto over: `schedule()` stores its own array
            // shape, and `apply()` replays it with `apply_at=immediate` + `internal=true`,
            // so the resolved value never has to survive in the stored payload.
            $this->scheduleService->schedule($billable, $dto);

            // The scheduler's own answer, not `nextBillingDate()`. For a trial it anchors on
            // whichever of the two comes first — Mollie takes the first charge at the trial
            // end, not at `period_start + interval` — so reporting the latter told a
            // trialing customer their change lands on day 30 while it was written for day
            // 14, and the confirmation they read was not what happened.
            return [
                'scheduledFor' => $this->scheduleService->periodEndFor($billable)->toIso8601String(),
            ];
        }

        return null;
    }

    /**
     * The closure-payload equivalent of `update()`'s body, run with the change lock
     * already held.
     *
     * @return array<string, mixed>
     */
    private function prepareAndRun(Billable $billable, SubscriptionUpdateRequest $dto): array
    {
        return $this->prepare($billable, $dto) ?? $this->runUpdate($billable, $dto);
    }

    /**
     * The body of {@see update()}, once the change lock is held.
     *
     * Phase 1 (here) reads and decides, phase 2 talks to Mollie, phase 3 writes — see the
     * note in `update()` for why they are not one transaction.
     */
    private function runUpdate(Billable $billable, SubscriptionUpdateRequest $dto): array
    {
        /** @var Model&Billable $billable */
        $billable->refresh();

        $context = $this->buildContext($billable, $dto);

        // Centralized validation (seats, addons, wallets, Mollie readiness).
        $this->validator->validate($billable, $context);

        // Read back potentially mutated values from context.
        $newSeats = $context->newSeats;
        $newAddons = $context->newAddons;
        $newNet = $context->newNet;

        $seatsChanged = $newSeats !== $context->currentSeats;
        $addonsAdded = array_values(array_diff($newAddons, $context->currentAddons));
        $addonsRemoved = array_values(array_diff($context->currentAddons, $newAddons));
        // An addon that stays but at another quantity (2 → 5 registers) is a change of its
        // own: neither added nor removed, but priced and PATCHed like either.
        $quantitiesChanged = $context->changedQuantities() !== [];

        // Coupon — validate all applied codes (stackable). NO redeem here yet:
        // the actual redemption depends on which path the update takes (sidegrade,
        // deferred prorata charge, PATCH-only, free downgrade, …) — each path has
        // a different correct value for `discount_amount_net` and a different
        // `invoice_id` on the redemption record. We collect resolved coupons here,
        // then dispatch redemptions per path below.
        $couponApplied = null;
        $couponsApplied = [];
        /** @var array<int, \GraystackIT\MollieBilling\Models\Coupon> $resolvedCoupons */
        $resolvedCoupons = [];
        /** @var array<int, int> $perCouponRecurringDiscountNet */
        $perCouponRecurringDiscountNet = [];
        $existingCouponIds = [];
        $remainingNet = $newNet;

        foreach ($dto->couponCodes as $code) {
            $coupon = $this->couponService->validate(
                $code,
                $billable,
                [
                    'planCode' => $context->newPlan,
                    'interval' => $context->newInterval,
                    'addonCodes' => $newAddons,
                    'orderAmountNet' => $remainingNet,
                    'existingCouponIds' => $existingCouponIds,
                    // Only Recurring coupons are valid on plan-change / seat-sync /
                    // addon-enable. SinglePayment is intentionally excluded — a 100%
                    // single_payment would zero the prorata charge but leave the
                    // local plan switched while Mollie's subscription still runs at
                    // the old amount. Recurring covers every legitimate use case
                    // here. For 100% single_payment use the Subscription Checkout
                    // (Mandate-Only) or a One-Time-Order purchase.
                    'allowed_types' => [\GraystackIT\MollieBilling\Enums\CouponType::Recurring],
                ],
            );
            $thisDiscount = $this->couponService->computeRecurringDiscount($coupon, $remainingNet);
            $resolvedCoupons[] = $coupon;
            $perCouponRecurringDiscountNet[] = $thisDiscount;
            $existingCouponIds[] = $coupon->id;
            $remainingNet = max(0, $remainingNet - $thisDiscount);
        }

        // The change is accepted: whatever the previous attempt ended in is no longer the
        // outcome the screens should report. Before any Mollie call, so a new charge that
        // is declined at once writes its own stamp after this, never under it; in its own
        // short locked write, because the webhook and the clean-up write the same column.
        $this->dropPreviousChangeOutcome($billable);

        // The marker the redemption in phase 3 will write, built now. Mollie is PATCHed
        // before phase 3 (no Mollie call may sit inside the transaction that holds the
        // local writes), and the PATCH is priced from the marker — so it used to go out
        // at the undiscounted amount and needed a second PATCH after the commit. Priced
        // from this one, the first PATCH already carries the discount, and nothing is
        // written for the coupon until the change itself is written: a change that fails
        // leaves no redemption behind. Same arguments as the `redeem()` below.
        // Where the code's discounted periods start — decided once, for the marker the PATCH
        // is priced from and for the redemption that writes it, so the two cannot name
        // different dates. A change whose own charge for the running period the code
        // discounts makes that period the first of the N; a change without one starts
        // with the next charge. Counted from "now" instead, the window ended on a day off
        // the cycle, and a fully covering code sent Mollie there for good.
        $prorataCouponDiscounts = $this->computeProrataDiscountsPerCoupon($resolvedCoupons, $perCouponRecurringDiscountNet, $context);
        $couponLifetimeFrom = $this->couponService->recurringLifetimeFrom(
            $billable,
            array_sum($prorataCouponDiscounts) > 0,
            $context->newInterval,
        );
        $couponMarker = $this->upcomingRecurringMarker($billable, $resolvedCoupons, $newNet, $context->newInterval, $couponLifetimeFrom);

        // The same predicate the patcher cancels on: "the target configuration bills
        // nothing at all". Asking `planChanged && isFreePlan()` here while the patcher
        // asked `isFreePlan()` alone is how the two came apart — a free plan with a
        // paid addon had its Mollie subscription cancelled by the patcher while this
        // kept source Mollie, status Active and the subscription id, so the customer
        // kept the addon and was never billed again.
        $downgradeToLocal = $context->isMollie && $context->newNet <= 0;

        // Past due although the running period is paid — a balance was declined, not the
        // renewal. A plan or interval change from there is an ordinary change, not the
        // reset (`BillingPolicy::isPastDueReset()`), and it is what ends the dunning: the
        // declined balance was for the configuration being left and is closed with it.
        // Decided here, before anything is credited out of the renewal that proves it.
        $endsDunningOfPaidPeriod = $billable->isBillingPastDue()
            && ($context->planChanged || $context->intervalChanged)
            && BillingPolicy::runningPeriodIsPaid($billable);

        // Pro-rata: ProrataExecutor handles charge/refund/sidegrade + Mollie-Subscription-PATCH.
        // For Mollie → Free, the patcher cancels the subscription.
        //
        // The composer's own verdict, not just the aggregate. `BillingPolicy::computeProrata()`
        // nets the two sides against each other, so an equal-price plan switch — a documented,
        // supported flavour ("same price, different plan → immediate") — reported 0 charge and
        // 0 credit and the executor never ran. The composer meanwhile produced a full charge
        // line for the new plan and a matching credit for the old one, and both were thrown
        // away: no invoice, no `refunded_net`, no quantity consumed. Nothing recorded that the
        // old plan line's remaining value now belongs to the new plan code — so it read as
        // fully refundable for the rest of the period, and a later refund would pay out value
        // already spent, while the next change in that period found no line for the plan it is
        // now on and credited nothing.
        $hasProrata = $context->isMollie
            // A change applied at the period roll-over has no remainder to prorate — the
            // renewal being booked pays for the whole new period. See
            // SubscriptionUpdateRequest::asPeriodBoundary().
            && ! $dto->atPeriodBoundary
            && ($context->prorataChargeNet > 0
                || $context->prorataCreditNet > 0
                || $this->composerWouldBook($billable, $context));

        $prorataResult = null;
        // Whether Mollie has been dealt with by the pro-rata pipeline. `$hasProrata`
        // only says the *context* computed a pro-rata amount; the composer can still
        // produce no effective line (everything rounds to 0, refund candidates missing
        // or exhausted) and the executor then returns 'noop' without touching Mollie
        // at all. Reading the branch off `$hasProrata` reported a PATCH that never ran
        // — a monthly→yearly switch on the renewal day flipped the local interval
        // while Mollie kept billing monthly — and on a free downgrade it dropped
        // `mollie_subscription_id` for a subscription still live at Mollie, which then
        // could never be cancelled again.
        $prorataHandledByExecutor = false;
        if ($hasProrata) {
            // Handed to applyProrata() through a property: it is protected and overridden
            // (test doubles, apps) with its existing signature.
            $previousMarker = $this->prorataCouponMarker;
            $this->prorataCouponMarker = $couponMarker;

            try {
                $prorataResult = $this->applyProrata($billable, $context, $resolvedCoupons);
            } finally {
                $this->prorataCouponMarker = $previousMarker;
            }

            $billable->refresh();

            // Charge in flight (Mollie has been asked to charge — Phase 2 webhook will finalize).
            //
            // Scoped to `deferred_charge`, because the marker is read off the meta and
            // an `in_flight` result means the id sitting there belongs to a DIFFERENT
            // change. Keying this call's `pending_plan_change` to that id made Phase 2
            // apply the other change's intent, clear the marker and drop this one
            // without a trace — no plan switch, no refund, no failure event. The
            // validator now refuses that combination up front; this keeps the write
            // honest if the two ever interleave anyway.
            $hasPendingCharge = $prorataResult['path'] === 'deferred_charge'
                && ! empty($billable->getBillingSubscriptionMeta()['pending_prorata_change']['charge_payment_id'] ?? null);

            $prorataHandledByExecutor = match ($prorataResult['path']) {
                // The executor PATCHed Mollie itself.
                'sidegrade', 'refund' => true,
                // Phase 2 PATCHes once the charge clears — but only if a charge was
                // really created; a fully coupon-covered line set creates none.
                'deferred_charge' => $hasPendingCharge,
                // 'in_flight': another change is already waiting on a Mollie charge and
                // must not be patched over. 'noop': Mollie was not touched.
                'in_flight' => true,
                default => false,
            };

            // Only real plan switches (plan or interval) defer the local switch and surface
            // the legacy `pending_plan_change` marker that the plan-change-modal cancel-button
            // operates on. Seat/addon changes continue synchronously: the local state flips
            // now, and so does Mollie's recurring amount — phase 2c below PATCHes it in this
            // same call rather than waiting for the prorata charge to clear. If that charge
            // is declined, ProrataChargeHandler::failed() puts both back.
            if ($hasPendingCharge && ($context->planChanged || $context->intervalChanged)) {
                $meta = $billable->getBillingSubscriptionMeta();
                // Serialized via the context so every field Phase 2 reconstructs
                // (incl. allow_hidden_plan) is carried — only the locals read back
                // after validation and the stacked coupon codes are layered on top.
                $meta['pending_plan_change'] = array_merge($context->toPendingArray(), [
                    'seats' => $newSeats,
                    'addons' => array_values($newAddons),
                    'addon_quantities' => $context->newQuantities(),
                    'new_net' => $newNet,
                    'coupon_codes' => $dto->couponCodes,
                ]);
                $meta['prorata_pending_payment_id'] = $billable->getBillingSubscriptionMeta()['pending_prorata_change']['charge_payment_id'];
                $billable->forceFill(['subscription_meta' => $meta])->save();

                event(new \GraystackIT\MollieBilling\Events\PlanChangePending($billable, $meta['pending_plan_change'], (string) $meta['prorata_pending_payment_id']));

                // Redemption for deferred charges happens in Phase-2 (applyPendingPlanChange)
                // so the redemption record carries the actual prorata discount + invoice id.
                return [
                    'planChanged' => false,
                    'intervalChanged' => false,
                    'seatsChanged' => false,
                    'addonsAdded' => [],
                    'addonsRemoved' => [],
                    'addonQuantitiesChanged' => [],
                    'couponApplied' => null,
                    'prorataChargeNet' => $context->prorataChargeNet,
                    'prorataCreditNet' => 0,
                    'mollieSubscriptionPatched' => false,
                    'appliedAt' => null,
                    'pendingPaymentConfirmation' => true,
                    'scheduledFor' => null,
                    'events' => [\GraystackIT\MollieBilling\Events\PlanChangePending::class],
                ];
            }
        }

        // ── Phase 2c: the remaining Mollie calls, still with nothing held ────────
        // The cancel and the PATCH used to sit inside the phase-3 transaction. Both are
        // HTTP calls that cannot be rolled back: a throw further down (a coupon whose
        // redemption limit was exhausted in the meantime, a lock-wait timeout, an app
        // listener) undid `mollie_subscription_id`, the addon list and the seat count
        // while Mollie was already cancelled or already billing the new amount. The
        // dispatch inside `queuePatchRetry()` had the mirror problem: the job could start
        // against state the transaction then rolled back.
        $cancelledAtMollie = true;
        $mollieSubscriptionPatched = false;
        $patchRetry = null;
        $patchedAmountNet = null;
        // Whether a PATCH priced with `$couponMarker` actually reached Mollie in this call.
        $discountReachedMollie = false;

        if ($billable instanceof Model) {
            if ($downgradeToLocal) {
                if ($prorataHandledByExecutor) {
                    // The executor patched Mollie itself, and on a free target that PATCH is
                    // a cancel. Its outcome has to be read here: assuming success dropped
                    // `mollie_subscription_id` for a subscription that is still live, after
                    // which nothing could target it again and Mollie kept charging the old
                    // price every period. The patcher leaves a `pending_subscription_cancel`
                    // marker for the retry job either way.
                    $cancelledAtMollie = ($prorataResult['cancelled_at_mollie'] ?? true) === true;
                } else {
                    $cancelledAtMollie = $this->subscriptionPatcher->cancelForFreeDowngrade($billable);
                }
            } elseif ($context->isMollie && ! $prorataHandledByExecutor && ($context->planChanged || $context->intervalChanged || $seatsChanged || $addonsAdded || $addonsRemoved || $quantitiesChanged)) {
                // No money flow: PATCH directly via the patcher (sidegrade-style without Saldo-0 charge).
                // Failures are queued for the RetrySubscriptionPatchJob — the local state still flips.
                $intent = $this->buildIntent($billable, $context, $newSeats, $newAddons, $couponMarker);
                try {
                    $discountReachedMollie = $this->subscriptionPatcher->updateForIntent($billable, $intent) && $couponMarker !== null;
                    $mollieSubscriptionPatched = true;
                } catch (\Throwable $e) {
                    Log::warning('Mollie-Subscription PATCH failed — queued for retry', [
                        'billable' => $billable->getKey(),
                        'error' => $e->getMessage(),
                    ]);
                    $patchRetry = $this->queuePatchRetry($billable, $intent, $e);
                }

                $patchedAmountNet = $newNet;
            } elseif ($context->isMollie && $prorataHandledByExecutor) {
                $mollieSubscriptionPatched = $prorataResult['path'] === 'sidegrade'
                    || $prorataResult['path'] === 'refund';
                $patchedAmountNet = $newNet;
                // The executor's own PATCH was priced with the same marker; its outcome is
                // reported under `cancelled_at_mollie` (true: Mollie took it).
                $discountReachedMollie = $mollieSubscriptionPatched
                    && $couponMarker !== null
                    && ($prorataResult['cancelled_at_mollie'] ?? false) === true;

                // A seat or addon change whose prorata charge is still in flight. The local
                // state is written in phase 3 below, so Mollie's recurring amount has to
                // move now as well — the two must change at the same moment. Leaving the
                // PATCH to Phase 2 meant that with a slow payment method (SEPA Direct
                // Debit stays `pending` for days) a renewal in between was collected at the
                // OLD amount while the new seat was active for the whole new period: the
                // invoice was reconciled down with an `adjustment` and the seat was never
                // paid for. Plan and interval changes do not get here — they returned above
                // and switch locally only once the charge clears, so their PATCH stays in
                // Phase 2 with the switch.
                if ($prorataResult['path'] === 'deferred_charge') {
                    $intent = $this->buildIntent($billable, $context, $newSeats, $newAddons, $couponMarker);
                    try {
                        $discountReachedMollie = $this->subscriptionPatcher->updateForIntent($billable, $intent) && $couponMarker !== null;
                        $mollieSubscriptionPatched = true;
                    } catch (\Throwable $e) {
                        Log::warning('Mollie-Subscription PATCH failed for a seat/addon change — queued for retry', [
                            'billable' => $billable->getKey(),
                            'error' => $e->getMessage(),
                        ]);
                        $patchRetry = $this->queuePatchRetry($billable, $intent, $e);
                    }
                }
            }
        }

        // ── Phase 3: every local write, in one transaction ───────────────────────
        // The row lock is taken here rather than at the top: held from the top it would
        // have spanned the Mollie calls above. Re-reading matters — MutatesBillingMeta
        // writers (retry jobs, the overage sweep) and the patcher's own
        // `pending_subscription_cancel` write may have committed a key in between, and
        // the `subscription_meta` write below replaces the whole column.
        /** @var array<int, array<string, mixed>> $deferredOverage */
        $deferredOverage = [];

        $phase3 = function () use (
            $billable, $dto, $context, $resolvedCoupons, $perCouponRecurringDiscountNet,
            $prorataResult, $downgradeToLocal,
            $newSeats, $newAddons, $newNet, $addonsAdded, $addonsRemoved, $seatsChanged,
            $couponsApplied, $cancelledAtMollie, $mollieSubscriptionPatched, $patchRetry,
            $patchedAmountNet, &$deferredOverage, $endsDunningOfPaidPeriod, $couponLifetimeFrom,
        ): array {
            if ($billable instanceof Model) {
                // Scope-free: with an app-defined applyBillingScope() the scoped query
                // can match nothing, and then this looks like it worked — first()
                // quietly returns null, no row is locked, refresh() still loads fresh
                // data (it uses newQueryWithoutScopes()) and the read-modify-write below
                // runs unserialised.
                $billable->newQuery()
                    ->withoutGlobalScope(BillingScope::class)
                    ->whereKey($billable->getKey())
                    ->lockForUpdate()
                    ->first();
                $billable->refresh();
            }

            // Redeem all validated coupons now — paths that did NOT defer a charge.
            // The discount amount written to each redemption is what was *actually
            // billed now*, which depends on the path:
            //   - sidegrade  : the prorata discount applied on the plan-switch invoice
            //   - refund-only: the prorata discount applied on the refund (rare)
            //   - other      : 0 (recurring coupons take effect on the next renewal
            //                   via the active_recurring_coupon marker; first-payment
            //                   coupons have no charge to attach to)
            $prorataDiscounts = $this->computeProrataDiscountsPerCoupon(
                $resolvedCoupons,
                $perCouponRecurringDiscountNet,
                $context,
            );
            $invoiceIdForRedemption = $prorataResult !== null
                ? ($prorataResult['invoice']?->id)
                : null;

            foreach ($resolvedCoupons as $i => $coupon) {
                $discount = ($invoiceIdForRedemption !== null)
                    ? ($prorataDiscounts[$i] ?? 0)
                    : 0;

                $context_redeem = [
                    'planCode' => $context->newPlan,
                    'interval' => $context->newInterval,
                    'orderAmountNet' => $newNet,
                    'discount_amount_net' => $discount,
                ];
                // The start the PATCH was priced with (see where $couponMarker is built).
                if ($couponLifetimeFrom !== null) {
                    $context_redeem['lifetime_from'] = $couponLifetimeFrom;
                }
                if ($invoiceIdForRedemption !== null) {
                    $context_redeem['invoice_id'] = (int) $invoiceIdForRedemption;
                }

                $this->couponService->redeem($coupon, $billable, $context_redeem);
                $couponsApplied[] = (string) $coupon->code;
            }
            $couponApplied = $couponsApplied !== [] ? $couponsApplied[0] : null;

            // Declared out here because the wallet adjuster below reads them outside the
            // `instanceof Model` block that assigns them. Left unset they arrived as
            // null, which silently turned off usage proration via
            // WalletPlanChangeAdjuster's boundaries-explicit check.
            $oldPeriodStart = null;
            $oldPeriodEnd = null;

            if ($billable instanceof Model) {
                // Read after the lock+refresh above, so the patcher's own
                // `pending_subscription_cancel` / phase-2c writes are included rather than
                // overwritten by the whole-column write below.
                $meta = $billable->getBillingSubscriptionMeta();

                if ($patchRetry !== null) {
                    $meta['pending_subscription_patch'] = $patchRetry;
                }

                if ($patchedAmountNet !== null) {
                    $meta['pending_amount_net'] = $patchedAmountNet;
                    $meta['pending_amount_recorded_at'] = BillingTime::nowUtc()->toIso8601String();
                }

                if ($downgradeToLocal) {
                    // `$cancelledAtMollie` says whether the subscription is definitively gone
                    // at Mollie (phase 2c). Dropping the id on a failed cancel orphaned a live
                    // subscription that kept charging the old price with nothing able to
                    // target it any more.

                    // The same hygiene ActivateLocalSubscription performs — this is the
                    // other way onto a Local subscription, and it used to clear three
                    // keys where its sibling cleared ten. What survived was not inert:
                    //
                    // - `past_due_since` + a PastDue status that the write below never
                    //   normalised. `guardPeriodNotLapsed` exempts PastDue and a free
                    //   target prices at 0, so the downgrade went through, the source
                    //   flipped to Local and the status stayed PastDue — which
                    //   `hasAccessibleBillingSubscription()` refuses, and no renewal will
                    //   ever come to recover a Local subscription. The stale dunning clock
                    //   then auto-cancelled and expired the row.
                    // - `scheduled_change` / `scheduled_change_at`: the daily dispatcher
                    //   kept applying an upgrade the validator refuses for a Local plan,
                    //   and `apply()` re-threw without clearing the column, so it failed
                    //   every night forever.
                    // - `next_charge_date_override`: outranks the period anchor in
                    //   `nextBillingDate()`, deferring the free plan's quota recharge.
                    $meta = SubscriptionMetaHygiene::forFreshSubscription($meta);

                    if ($cancelledAtMollie) {
                        // A replacement waiting between its cancel and its create
                        // (`MollieSubscriptionReplacer`) was moving the subscription this
                        // downgrade just ended. Left behind, its retry created the paid
                        // subscription again for a Local billable — charged and refunded
                        // every period — and the checkout gate counted it as live.
                        unset($meta['mollie_subscription_id'], $meta[MollieSubscriptionReplacer::META_KEY]);
                    }
                }

                $meta['seat_count'] = $newSeats;
                $meta = AddonQuantities::writeToMeta($meta, $this->addonQuantities($billable, array_values($newAddons), $context->newAddonQuantities));

                // A change that is in force with this write (nothing to wait for) ends the
                // dunning of a paid period here; one that waits for its charge ends it in
                // `ProrataChargeHandler`, like the reset does.
                $endsDunning = $endsDunningOfPaidPeriod && ! $downgradeToLocal && $billable->isBillingPastDue();

                if ($endsDunning) {
                    unset($meta['payment_failure'], $meta['past_due_since']);
                }

                // The wallet adjuster prorates the old plan's entitlement over the
                // OLD period, so capture it before the write below moves the interval
                // (and, on a downgrade to free, the period start itself).
                $oldPeriodStart = $billable->getBillingPeriodStartsAt();
                $oldPeriodEnd = $billable->nextBillingDate();

                // An interval change in force now starts the new cycle now — Mollie's start
                // date was reset to one new interval from today (or, under a fully covering
                // code, to the end of its periods counted from today). It is in force here only
                // when it charged nothing: a code covering the whole charge. Left on the old
                // anchor, the period ran on the old day while Mollie charged on the new one.
                $startsNewCycle = $context->intervalChanged
                    && ! $downgradeToLocal
                    && ! $dto->atPeriodBoundary
                    && $billable->getBillingSubscriptionStatus() !== SubscriptionStatus::Trial;

                $billable->forceFill([
                    'subscription_plan_code' => $context->newPlan,
                    'subscription_interval' => $context->newInterval,
                    'active_addon_codes' => array_values($newAddons),
                    'subscription_meta' => $meta,
                    ...($startsNewCycle ? ['subscription_period_starts_at' => BillingTime::nowUtc()] : []),
                    ...($endsDunning ? [
                        // Not `Active` outright: an overage debt that stands keeps its lock.
                        'subscription_status' => \GraystackIT\MollieBilling\Services\Wallet\ChargeUsageOverageDirectly::statusAfterRecovery($meta, SubscriptionStatus::Active),
                        'subscription_ends_at' => null,
                    ] : []),
                    ...($downgradeToLocal ? [
                        'subscription_source' => SubscriptionSource::Local,
                        'subscription_period_starts_at' => BillingTime::nowUtc(),
                        'subscription_ends_at' => null,
                        // Normalised, like ActivateLocalSubscription does. A PastDue or
                        // Trial status carried into a Local free plan is unrecoverable:
                        // access is refused and no renewal will ever arrive to clear it.
                        'subscription_status' => SubscriptionStatus::Active,
                        'trial_ends_at' => null,
                        // Cleared with the meta entry above — the period-end dispatcher
                        // keys off this column alone.
                        'scheduled_change_at' => null,
                    ] : []),
                ])->save();
            }

            // Not at a period roll-over onto a paying configuration: the renewal that is
            // being booked refills the wallets for the new plan itself, and rebalancing
            // first would settle a period that has simply ended and then grant the new
            // quota twice for a rollover type. A downgrade to Local has no renewal coming,
            // so it is still rebalanced here.
            $rebalanceWallets = ! $dto->atPeriodBoundary || $downgradeToLocal;

            if ($rebalanceWallets && ($context->planChanged || $context->intervalChanged)) {
                // The rebalance itself is local and belongs in this transaction; the charge
                // for whatever it could not resolve is a Mollie call and is handed back out.
                $deferredOverage = $this->walletAdjuster->adjust(
                    $billable,
                    $context->currentPlan,
                    $context->currentInterval,
                    $context->newPlan,
                    $context->newInterval,
                    $oldPeriodStart,
                    $oldPeriodEnd,
                    deferOverageCharge: true,
                );
            }

            return $this->dispatchEventsAndBuildResult(
                $billable, $dto, $context, $newSeats, $newAddons, $addonsAdded, $addonsRemoved,
                $seatsChanged, $couponApplied, $mollieSubscriptionPatched,
            );
        };

        $result = $this->undoingUnbackedDiscount($billable, $discountReachedMollie, fn (): array => DB::transaction($phase3));

        $this->walletAdjuster->chargeDeferredOverage($billable, $deferredOverage);

        // A recurring coupon that came with this change wrote its marker in phase 3 —
        // after Mollie was PATCHed. That PATCH is priced from `$couponMarker`, the marker
        // phase 3 was about to write, so normally it already carried the discount. This
        // is the safety net for when it did not reach Mollie (it failed and was queued,
        // or nothing PATCHed in this call): re-priced from the marker as written, with
        // everything committed and nothing held. Without either, Mollie held the full
        // price until the pro-rata charge settled — and for good where the change costs
        // nothing (a seat added during a trial), every renewal booked with an
        // `adjustment` against the discount the customer was shown. Only when the
        // billable is on the configuration the code was applied to — a plan or interval
        // change that waits for its charge has not switched yet, and its own PATCH comes
        // with the switch.
        if ($billable instanceof Model && $context->isMollie && ! $downgradeToLocal && ! $discountReachedMollie) {
            $withRecurringCoupon = false;

            foreach ($resolvedCoupons as $coupon) {
                $withRecurringCoupon = $withRecurringCoupon || $coupon->type === \GraystackIT\MollieBilling\Enums\CouponType::Recurring;
            }

            $billable->refresh();

            if (
                $withRecurringCoupon
                && $this->couponService->getActiveRecurringCouponMarker($billable) !== null
                && (string) $billable->getBillingSubscriptionPlanCode() === (string) $context->newPlan
                && (string) $billable->getBillingSubscriptionInterval() === (string) $context->newInterval
            ) {
                app(PlanWaiver::class)->syncMollieOrQueue($billable);
            }
        }

        // This call may just have PATCHed Mollie to the amount of the configuration the
        // billable is on now. If a change is scheduled for the period end, Mollie was
        // already told its amount — put that back, or the renewal at the boundary is
        // created for the wrong plan. Not on the re-entries that apply the stored change
        // itself: they clear it right after.
        if (! $dto->internal && $context->isMollie) {
            $this->scheduleService->realignScheduled($billable);
        }

        return $result;
    }

    /**
     * Trampoline: build PlanChangeIntent + invoke the new ProrataExecutor pipeline.
     *
     * @param  list<\GraystackIT\MollieBilling\Models\Coupon>  $resolvedCoupons
     *         Coupons already validated in update(); we apply their discount to the
     *         prorata charge as additional negative lines (kind=coupon).
     * @return array{path: string, invoice: ?\GraystackIT\MollieBilling\Models\BillingInvoice}
     */
    /**
     * Whether the composer has anything to book even though the aggregate nets to zero.
     *
     * Only asked when the aggregate says "nothing to do", so the extra compose() is paid for
     * exactly on the change that would otherwise be dropped. `applyProrata()` composes again
     * from its own intent — the lines are not threaded through, because that intent carries
     * the resolved coupons and this one deliberately does not.
     */
    protected function composerWouldBook(Billable $billable, SubscriptionChangeContext $context): bool
    {
        $intent = $this->buildIntent($billable, $context, $context->newSeats, $context->newAddons);

        foreach (app(ProrataComposer::class)->compose($intent) as $line) {
            if ($line->amountNet !== 0) {
                return true;
            }
        }

        return false;
    }

    protected function applyProrata(Billable $billable, SubscriptionChangeContext $context, array $resolvedCoupons = []): array
    {
        $intent = $this->buildIntent(
            $billable,
            $context,
            $context->newSeats,
            $context->newAddons,
            $this->prorataCouponMarker,
        );

        $composer = app(ProrataComposer::class);
        $lines = $composer->compose($intent);

        if ($resolvedCoupons !== []) {
            $lines = $this->applyCouponDiscountsToProrataLines($lines, $resolvedCoupons, $context);
        }

        return $this->prorataExecutor->execute($billable, $intent, $lines);
    }

    /**
     * Compute the per-coupon discount net that was actually billed on the prorata
     * charge.
     *
     * Both Recurring and SinglePayment coupons apply their discount rate directly
     * against the prorata charge net (the actual money flowing "now"). The
     * recurring coupon's ongoing effect on future renewals lives in the
     * `active_recurring_coupon` marker and is independent of this calculation.
     * Mirrors `applyCouponDiscountsToProrataLines()` and the equivalent loop in
     * `PreviewService::previewUpdate()` so redemption records line up with what
     * was billed via Mollie.
     *
     * @param  list<\GraystackIT\MollieBilling\Models\Coupon>  $resolvedCoupons
     * @param  list<int>  $perCouponRecurringDiscountNet  recurring discount per coupon (unused — kept for signature stability)
     * @return array<int, int>  per-coupon prorata discount net, indexed identically to $resolvedCoupons
     */
    private function computeProrataDiscountsPerCoupon(
        array $resolvedCoupons,
        array $perCouponRecurringDiscountNet,
        SubscriptionChangeContext $context,
    ): array {
        $out = array_fill(0, count($resolvedCoupons), 0);

        if ($context->prorataChargeNet <= 0) {
            return $out;
        }

        $remaining = $context->prorataChargeNet;

        foreach ($resolvedCoupons as $i => $coupon) {
            if ($remaining <= 0) {
                break;
            }
            if (
                $coupon->type !== \GraystackIT\MollieBilling\Enums\CouponType::Recurring
                && $coupon->type !== \GraystackIT\MollieBilling\Enums\CouponType::SinglePayment
            ) {
                continue;
            }

            $thisDiscount = $this->couponService->computeRecurringDiscount($coupon, $remaining);
            $thisDiscount = min($thisDiscount, $remaining);

            if ($thisDiscount > 0) {
                $out[$i] = $thisDiscount;
                $remaining -= $thisDiscount;
            }
        }

        return $out;
    }

    /**
     * Append coupon discount lines (negative amounts) to the prorata line set.
     *
     * Both Recurring and SinglePayment coupons apply their discount rate directly
     * against the remaining prorata charge net. The recurring coupon's ongoing
     * effect on future renewals is independent and lives in the
     * `active_recurring_coupon` marker.
     *
     * @param  list<\GraystackIT\MollieBilling\Support\ProrataLine>  $lines
     * @param  list<\GraystackIT\MollieBilling\Models\Coupon>  $resolvedCoupons
     * @return list<\GraystackIT\MollieBilling\Support\ProrataLine>
     */
    private function applyCouponDiscountsToProrataLines(array $lines, array $resolvedCoupons, SubscriptionChangeContext $context): array
    {
        // Net prorata charge: charge-direction lines minus refund-direction lines.
        // The Mollie charge that fires collects the charge-direction lines *only* —
        // ProrataExecutor::partition() routes the refund-direction lines to separate
        // Mollie refunds (InvoiceService::createCharge() vs createRefund()), they are
        // not netted into the payment. Netting them here is nevertheless the right
        // bound for a coupon: what the change costs the customer is charge minus
        // refunds, and a discount larger than that would hand out money.
        $chargeNet = 0;
        $vatRate = 0.0;
        $periodStart = null;
        $periodEnd = null;
        $daysActive = 0;
        $daysRemaining = 0;

        // The rate the discount has to carry is the rate of what it discounts, so it is
        // taken from a charge-direction line — any of them, not just a `plan` one. Keyed on
        // `kind === 'plan'`, a seat-only or addon-only change (which emits no plan line at
        // all) left the rate at 0.0: the coupon line was booked with no VAT while the lines
        // it offsets carried 20 %, so the customer was charged VAT on the undiscounted
        // amount and the invoice's totals no longer added up. A refund-direction line is the
        // fallback only — its rate is the *original* invoice's, which a country correction
        // can have moved away from the one being charged now.
        $fallbackVatRate = 0.0;

        foreach ($lines as $line) {
            // Direction-agnostic: refund lines already carry a negative amountNet, so
            // adding every line is the netting described above.
            $chargeNet += $line->amountNet;

            if ($line->vatRate > 0) {
                if ($line->direction === 'charge' && $vatRate === 0.0) {
                    $vatRate = (float) $line->vatRate;
                } elseif ($fallbackVatRate === 0.0) {
                    $fallbackVatRate = (float) $line->vatRate;
                }
            }
            if ($periodStart === null) {
                $periodStart = $line->periodStart;
                $periodEnd = $line->periodEnd;
                $daysActive = $line->daysActive;
                $daysRemaining = $line->daysRemaining;
            }
        }

        if ($vatRate === 0.0) {
            $vatRate = $fallbackVatRate;
        }

        if ($chargeNet <= 0 || $periodStart === null || $periodEnd === null) {
            return $lines;
        }

        $remaining = $chargeNet;
        $additions = [];

        foreach ($resolvedCoupons as $coupon) {
            if ($remaining <= 0) {
                break;
            }
            if (
                $coupon->type !== \GraystackIT\MollieBilling\Enums\CouponType::Recurring
                && $coupon->type !== \GraystackIT\MollieBilling\Enums\CouponType::SinglePayment
            ) {
                continue;
            }

            $thisDiscount = $this->couponService->computeRecurringDiscount($coupon, $remaining);
            $thisDiscount = min($thisDiscount, $remaining);

            if ($thisDiscount <= 0) {
                continue;
            }

            $vatAmount = (int) round($thisDiscount * $vatRate / 100);
            // direction='charge' with a negative amount: the line is netted into the
            // Mollie charge total (a refund-direction would route it to createRefund,
            // which talks to the *original* invoice — wrong for a discount on the
            // *new* charge).
            $additions[] = new \GraystackIT\MollieBilling\Support\ProrataLine(
                originalInvoice: null,
                originalLineItemIndex: null,
                kind: 'coupon',
                code: (string) $coupon->code,
                label: __('billing::portal.coupon_label', ['code' => (string) $coupon->code]),
                quantity: 1,
                amountNet: -$thisDiscount,
                vatRate: $vatRate,
                amountVat: -$vatAmount,
                amountGross: -($thisDiscount + $vatAmount),
                periodStart: $periodStart,
                periodEnd: $periodEnd,
                daysActive: $daysActive,
                daysRemaining: $daysRemaining,
                isCouponCovered: false,
                direction: 'charge',
            );
            $remaining -= $thisDiscount;
        }

        return [...$lines, ...$additions];
    }

    /**
     * @param  array<int, string>  $newAddons
     */
    /**
     * @param  ?array<string, mixed>  $couponMarker  the marker a recurring code entered with
     *                                              this change is about to write
     */
    private function buildIntent(Billable $billable, SubscriptionChangeContext $context, int $newSeats, array $newAddons, ?array $couponMarker = null): PlanChangeIntent
    {
        return new PlanChangeIntent(
            billable: $billable,
            currentPlan: $context->currentPlan,
            newPlan: $context->newPlan,
            currentInterval: $context->currentInterval,
            newInterval: $context->newInterval,
            currentSeats: $context->currentSeats,
            newSeats: $newSeats,
            // Real quantities, not 1. `SubscriptionAmount::net()`/`lineItems()` read
            // `getBillingAddonQuantity()` — their docblock promises apps overriding it are
            // honoured "consistently in every place where pricing is calculated" — and the
            // composer multiplies by the intent's quantity. Hardcoding 1 here priced the
            // prorata window for one unit while the recurring window billed three: the
            // preview quoted 27,00 for the addon, Mollie was asked for 9,00, and two thirds
            // of the old addon were never credited.
            currentAddons: $this->addonQuantities($billable, $context->currentAddons, $context->currentAddonQuantities),
            newAddons: $this->addonQuantities($billable, array_values($newAddons), $context->newAddonQuantities),
            forceResetStartDate: BillingPolicy::isPastDueReset($billable, $context->planChanged, $context->intervalChanged),
            couponMarker: $couponMarker,
        );
    }

    /**
     * Run phase 3; if it throws after Mollie was sent a discount, put Mollie back.
     *
     * Phase 3 rolls back — the redemption with it — when the campaign filled up in the
     * meantime, a lock wait times out or a listener throws. Mollie was already PATCHed
     * with the discounted amount, which no redemption and no marker then backs: it would
     * collect a discount the books do not know, for as long as the code promised. Mollie
     * is re-priced from what the committed state says (queued if that fails), and the
     * failure goes on to the caller unchanged.
     *
     * @template T
     *
     * @param  \Closure(): T  $phase3
     * @return T
     */
    private function undoingUnbackedDiscount(Billable $billable, bool $discountReachedMollie, \Closure $phase3): mixed
    {
        try {
            return $phase3();
        } catch (\Throwable $e) {
            if ($discountReachedMollie && $billable instanceof Model) {
                $billable->refresh();
                app(PlanWaiver::class)->syncMollieOrQueue($billable);
            }

            throw $e;
        }
    }

    /**
     * The `active_recurring_coupon` marker the redemptions of these coupons will write —
     * the last recurring one's, as `redeem()` overwrites the marker per coupon. Null when
     * none of them is recurring.
     *
     * @param  iterable<\GraystackIT\MollieBilling\Models\Coupon>  $coupons
     * @return ?array<string, mixed>
     */
    private function upcomingRecurringMarker(Billable $billable, iterable $coupons, int $newNet, string $newInterval, ?\Carbon\CarbonInterface $lifetimeFrom = null): ?array
    {
        $marker = null;

        foreach ($coupons as $coupon) {
            if ($coupon->type === \GraystackIT\MollieBilling\Enums\CouponType::Recurring) {
                $marker = $this->couponService->recurringMarkerFor($coupon, $billable, $newNet, $newInterval, $lifetimeFrom);
            }
        }

        return $marker;
    }

    /**
     * Map addon codes to the quantity the app actually bills them at.
     *
     * Mirrors `PreviewService::currentAddonQuantities()`, which has read the real value all
     * along — the divergence between the two is what made preview and charge disagree.
     *
     * The context's quantities win: they are the ones the change asked for (a quantity
     * change names its new quantity there). A code the context has none for — a pending
     * change stored before quantities were carried — falls back to the billable's.
     *
     * @param  array<int, string>  $codes
     * @param  array<string, int>  $requested
     * @return array<string, int>
     */
    private function addonQuantities(Billable $billable, array $codes, array $requested = []): array
    {
        $out = [];

        foreach ($codes as $code) {
            $out[(string) $code] = isset($requested[(string) $code]) && (int) $requested[(string) $code] > 0
                ? (int) $requested[(string) $code]
                : ($billable->getBillingAddonQuantity((string) $code) ?: 1);
        }

        return $out;
    }

    public function cancelScheduledChange(Billable $billable): void
    {
        $this->scheduleService->cancel($billable);
    }

    /**
     * Apply a pending plan change after the prorata payment has been confirmed.
     *
     * Called by MollieWebhookController::handleSingleChargePaid() when the
     * prorata payment succeeds. Re-validates the change (state may have changed
     * since Phase 1) and then applies it: cancel+recreate Mollie subscription,
     * update the billable, adjust wallets, redeem coupon, dispatch events.
     *
     * @param  ?\GraystackIT\MollieBilling\Models\BillingInvoice  $chargeInvoice
     *         The invoice the prorata charge was persisted to. When supplied, the
     *         coupon redemptions are linked to it (`invoice_id`) and the per-coupon
     *         `discount_amount_net` is read from the persisted prorata charge_lines
     *         so the audit record matches what was actually billed.
     *
     * @throws \Throwable If validation fails (pending stays in meta for admin review)
     */
    public function applyPendingPlanChange(Billable $billable, ?\GraystackIT\MollieBilling\Models\BillingInvoice $chargeInvoice = null): array
    {
        /** @var Model&Billable $billable */
        $meta = $billable->getBillingSubscriptionMeta();
        $pendingData = $meta['pending_plan_change'] ?? null;
        $pendingProrataChargeLines = (array) ($meta['pending_prorata_change']['charge_lines'] ?? []);

        if ($pendingData === null) {
            return [];
        }

        // The same state rule ProrataChargeHandler::APPLICABLE_STATES enforces, and for the
        // reason its comment gives: force-filling plan/interval/addon fields onto a Cancelled
        // or Expired row resurrects the plan-scoped fields the expiry pass wipes, which hands
        // `@planFeature` and the `billing.feature` middleware back to a subscription that has
        // ended. This path is the legacy twin of that handler — reached from
        // SingleChargeHandler for `type` metadata the package no longer emits — and it never
        // had the guard.
        // Phrased as the states that are *out* rather than the ones that are in: this path
        // is also reached for a billable whose status has not been written yet, which is not
        // an ended subscription and must keep working.
        if (in_array($billable->getBillingSubscriptionStatus(), [
            SubscriptionStatus::Cancelled,
            SubscriptionStatus::Expired,
        ], true)) {
            Log::warning('Pending plan change not applied — the subscription no longer runs', [
                'billable' => $billable instanceof Model ? $billable->getKey() : null,
                'status' => $billable->getBillingSubscriptionStatus()?->value,
            ]);

            return [];
        }

        // Phase 1: read and decide under a short lock. Same three-phase shape as
        // `update()` — see `withChangeLock()` for why the Mollie call in phase 2 must not
        // be inside a transaction that a later throw rolls back.
        /** @var array{context: SubscriptionChangeContext, isMollie: bool, oldPeriodStart: ?\Carbon\CarbonInterface, oldPeriodEnd: ?\Carbon\CarbonInterface, newSeats: int, newAddons: array<int, string>, newNet: int, seatsChanged: bool, addonsAdded: array<int, string>, addonsRemoved: array<int, string>} $decision */
        $decision = DB::transaction(function () use ($billable, $pendingData): array {
            if ($billable instanceof Model) {
                // Scope-free: with an app-defined applyBillingScope() the scoped query can
                // match nothing, and then this looks like it worked — first() quietly
                // returns null, no row is locked, refresh() still loads fresh data (it uses
                // newQueryWithoutScopes()) and the read-modify-write below runs
                // unserialised. Every other lock read in the package bypasses the scope for
                // this reason.
                $billable->newQuery()
                    ->withoutGlobalScope(BillingScope::class)
                    ->whereKey($billable->getKey())
                    ->lockForUpdate()
                    ->first();
                $billable->refresh();
            }

            $isMollie = $billable->getBillingSubscriptionSource() === SubscriptionSource::Mollie->value;
            $context = SubscriptionChangeContext::fromPendingArray($pendingData, $isMollie);

            // Re-validate: state may have changed between Phase 1 and webhook.
            $this->validator->validate($billable, $context);

            $newAddons = $context->newAddons;
            $currentAddons = $billable->getActiveBillingAddonCodes();

            return [
                'context' => $context,
                'isMollie' => $isMollie,
                // Captured before any write below moves the interval — the wallet
                // adjuster prorates the old entitlement over the OLD period.
                'oldPeriodStart' => $billable->getBillingPeriodStartsAt(),
                'oldPeriodEnd' => $billable->nextBillingDate(),
                'newSeats' => $context->newSeats,
                'newAddons' => $newAddons,
                'newNet' => $context->newNet,
                'seatsChanged' => $context->newSeats !== $billable->getBillingSeatCount(),
                'addonsAdded' => array_values(array_diff($newAddons, $currentAddons)),
                'addonsRemoved' => array_values(array_diff($currentAddons, $newAddons)),
            ];
        });

        $context = $decision['context'];
        $newSeats = $decision['newSeats'];
        $newAddons = $decision['newAddons'];
        $newNet = $decision['newNet'];
        $seatsChanged = $decision['seatsChanged'];
        $addonsAdded = $decision['addonsAdded'];
        $addonsRemoved = $decision['addonsRemoved'];
        $oldPeriodStart = $decision['oldPeriodStart'];
        $oldPeriodEnd = $decision['oldPeriodEnd'];

        // Phase 2: the Mollie PATCH, with nothing held. Priced with the marker the codes
        // redeemed in phase 3 will write — see update().
        $mollieSubscriptionPatched = false;
        $patchRetry = null;
        // Only codes phase 3 can still redeem price the PATCH. This path does not re-validate
        // (the charge has settled), so a code whose campaign filled up meanwhile, or that
        // this customer has used up, would otherwise reach Mollie as a discount first and
        // be taken back after the failed redemption. An expired or switched-off code needs
        // no check here: its marker discounts nothing. A race with another redemption of
        // the last slot is left to the re-price after phase 3.
        // Where the code's periods start — the running period when the charge that just
        // settled carried its discount (see update()). Decided before anything moves the
        // interval, and handed to the redemption below so marker and PATCH agree.
        $billedCouponDiscount = 0;
        foreach ($pendingProrataChargeLines as $line) {
            if (($line['kind'] ?? null) === 'coupon') {
                $billedCouponDiscount += abs((int) ($line['amount_net'] ?? 0));
            }
        }
        $couponLifetimeFrom = $this->couponService->recurringLifetimeFrom(
            $billable,
            ($context->planChanged || $context->intervalChanged) && $billedCouponDiscount > 0,
            $context->newInterval,
        );
        $couponMarker = $this->upcomingRecurringMarker(
            $billable,
            array_values(array_filter(
                $this->pendingCoupons($pendingData),
                fn (\GraystackIT\MollieBilling\Models\Coupon $coupon): bool => $this->couponService->hasRedemptionLeft($coupon, $billable),
            )),
            $newNet,
            $context->newInterval,
            $couponLifetimeFrom,
        );
        $discountReachedMollie = false;

        if ($decision['isMollie'] && ($context->planChanged || $context->intervalChanged || $seatsChanged || $addonsAdded || $addonsRemoved || $context->changedQuantities() !== [])) {
            $intent = $this->buildIntent($billable, $context, $newSeats, $newAddons, $couponMarker);
            try {
                $discountReachedMollie = $this->subscriptionPatcher->updateForIntent($billable, $intent) && $couponMarker !== null;
                $mollieSubscriptionPatched = true;
            } catch (\Throwable $e) {
                Log::warning('Mollie-Subscription PATCH failed in applyPendingPlanChange — queued for retry', [
                    'billable' => $billable->getKey(),
                    'error' => $e->getMessage(),
                ]);
                $patchRetry = $this->queuePatchRetry($billable, $intent, $e);
            }
        }

        // Phase 3: every local write.
        /** @var array<int, array<string, mixed>> $deferredOverage */
        $deferredOverage = [];

        // `$pendingData` belongs in this list: without it the codes below were read from an
        // undefined variable, so this path redeemed nothing — no row, no marker — for a
        // charge Mollie had already collected with the discount.
        $phase3 = function () use (
            $billable, $pendingData, $pendingProrataChargeLines, $chargeInvoice, $context, $newSeats,
            $newAddons, $newNet, $seatsChanged, $addonsAdded, $addonsRemoved,
            $oldPeriodStart, $oldPeriodEnd, $mollieSubscriptionPatched, $patchRetry,
            &$deferredOverage, $couponLifetimeFrom,
        ): array {
            if ($billable instanceof Model) {
                $billable->newQuery()
                    ->withoutGlobalScope(BillingScope::class)
                    ->whereKey($billable->getKey())
                    ->lockForUpdate()
                    ->first();
                $billable->refresh();
            }

            if ($patchRetry !== null) {
                $meta = $billable->getBillingSubscriptionMeta();
                $meta['pending_subscription_patch'] = $patchRetry;
                $billable->forceFill(['subscription_meta' => $meta])->save();
            }

            // Clear pending state.
            $this->clearPendingPlanChange($billable);
            $billable->refresh();

            $meta = $billable->getBillingSubscriptionMeta();
            $meta['seat_count'] = $newSeats;
            $meta = AddonQuantities::writeToMeta($meta, $this->addonQuantities($billable, array_values($newAddons), $context->newAddonQuantities));
            $meta['pending_amount_net'] = $newNet;
            $meta['pending_amount_recorded_at'] = BillingTime::nowUtc()->toIso8601String();

            $billable->forceFill([
                'subscription_plan_code' => $context->newPlan,
                'subscription_interval' => $context->newInterval,
                'active_addon_codes' => array_values($newAddons),
                'subscription_meta' => $meta,
            ])->save();

            // See update() — addons don't carry included usages. The rebalance is local
            // and belongs here; the charge for what it cannot resolve is a Mollie call and
            // is handed back out to run after the commit.
            if ($context->planChanged || $context->intervalChanged) {
                $deferredOverage = $this->walletAdjuster->adjust(
                    $billable,
                    $context->currentPlan,
                    $context->currentInterval,
                    $context->newPlan,
                    $context->newInterval,
                    $oldPeriodStart,
                    $oldPeriodEnd,
                    deferOverageCharge: true,
                );
            }

            // Redeem coupons that were already billed in Phase-1.
            //
            // The Phase-1 prorata charge has already been persisted into
            // `pending_prorata_change.charge_lines` (kind='coupon' lines) and Mollie
            // has charged the customer the discounted amount. The redemption record
            // and (for Recurring) the `active_recurring_coupon` marker MUST be created
            // here, otherwise the customer is billed with the discount but without the
            // matching audit row / recurring marker.
            //
            // We therefore drive redemption from the Phase-1 snapshot and resolve the
            // coupon by code only — re-running `validate()` would re-check mutable
            // rules (expired, globally_exhausted, recurring_already_active, …) against
            // the *current* state, which can flip between Phase-1 and the webhook
            // arriving and would skip an already-fixed charge.
            $couponApplied = null;

            // Map: coupon code (uppercased) → discount net (positive cents) actually
            // billed via Mollie. This is the source of truth for the audit record.
            $billedDiscountByCode = [];
            foreach ($pendingProrataChargeLines as $line) {
                if (($line['kind'] ?? null) !== 'coupon') {
                    continue;
                }
                $code = strtoupper((string) ($line['code'] ?? ''));
                if ($code === '') {
                    continue;
                }
                $billedDiscountByCode[$code] = abs((int) ($line['amount_net'] ?? 0));
            }

            // Drive iteration from `coupon_codes` (preserves order for stacking) and
            // fall back to legacy single `coupon_code`. If neither is present but the
            // snapshot still contains coupon lines (defensive — shouldn't happen),
            // use the snapshot codes as last resort so the audit record isn't lost.
            $pendingCodes = (array) ($pendingData['coupon_codes'] ?? []);
            if ($pendingCodes === [] && ! empty($pendingData['coupon_code'])) {
                $pendingCodes = [(string) $pendingData['coupon_code']];
            }
            if ($pendingCodes === [] && $billedDiscountByCode !== []) {
                $pendingCodes = array_keys($billedDiscountByCode);
            }

            foreach ($pendingCodes as $code) {
                $codeUpper = strtoupper((string) $code);
                $coupon = \GraystackIT\MollieBilling\Models\Coupon::query()
                    ->whereRaw('UPPER(code) = ?', [$codeUpper])
                    ->first();

                if ($coupon === null) {
                    Log::warning('Coupon redemption skipped during applyPendingPlanChange — coupon no longer exists', [
                        'billable' => $billable instanceof Model ? $billable->getKey() : null,
                        'coupon' => $code,
                    ]);

                    continue;
                }

                $discount = $billedDiscountByCode[$codeUpper] ?? 0;

                $redeemContext = [
                    'planCode' => $context->newPlan,
                    'interval' => $context->newInterval,
                    'orderAmountNet' => $newNet,
                    'discount_amount_net' => $discount,
                ];
                if ($couponLifetimeFrom !== null) {
                    $redeemContext['lifetime_from'] = $couponLifetimeFrom;
                }
                if ($chargeInvoice !== null) {
                    $redeemContext['invoice_id'] = (int) $chargeInvoice->id;
                }

                try {
                    $this->couponService->redeem($coupon, $billable, $redeemContext);
                    $couponApplied = (string) $coupon->code;
                } catch (\Throwable $e) {
                    // redeem() can still fail on hard limits (max_redemptions
                    // globally exhausted by another billable between Phase-1 and
                    // here). Log loudly — the customer was charged but the audit
                    // row is missing; admin intervention required.
                    Log::error('Coupon redemption failed during applyPendingPlanChange after Phase-1 charge', [
                        'billable' => $billable instanceof Model ? $billable->getKey() : null,
                        'coupon' => $code,
                        'discount_billed_net' => $discount,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $dto = SubscriptionUpdateRequest::from([
                'plan_code' => $context->newPlan,
                'interval' => $context->newInterval,
                'seats' => $newSeats,
                'addons' => $newAddons,
            ]);

            return $this->dispatchEventsAndBuildResult(
                $billable, $dto, $context, $newSeats, $newAddons, $addonsAdded, $addonsRemoved,
                $seatsChanged, $couponApplied, $mollieSubscriptionPatched,
            );
        };

        $result = $this->undoingUnbackedDiscount($billable, $discountReachedMollie, fn (): array => DB::transaction($phase3));

        $this->walletAdjuster->chargeDeferredOverage($billable, $deferredOverage);

        // Phase 3 logs a redemption it cannot write instead of throwing (the charge has
        // settled), so the marker the PATCH was priced with may not exist. Mollie then
        // follows the marker that does — as it does when the PATCH itself was queued.
        if ($couponMarker !== null && $billable instanceof Model) {
            $billable->refresh();
            $written = $this->couponService->getActiveRecurringCouponMarker($billable);

            if (! $discountReachedMollie || (int) ($written['coupon_id'] ?? 0) !== (int) $couponMarker['coupon_id']) {
                app(PlanWaiver::class)->syncMollieOrQueue($billable);
            }
        }

        return $result;
    }

    /**
     * The coupons a stored change names, as phase 3 of applyPendingPlanChange() resolves
     * them: by code, not re-validated.
     *
     * @param  array<string, mixed>  $pendingData
     * @return list<\GraystackIT\MollieBilling\Models\Coupon>
     */
    private function pendingCoupons(array $pendingData): array
    {
        $codes = (array) ($pendingData['coupon_codes'] ?? []);

        if ($codes === [] && ! empty($pendingData['coupon_code'])) {
            $codes = [(string) $pendingData['coupon_code']];
        }

        $coupons = [];

        foreach ($codes as $code) {
            $coupon = \GraystackIT\MollieBilling\Models\Coupon::query()
                ->whereRaw('UPPER(code) = ?', [strtoupper((string) $code)])
                ->first();

            if ($coupon !== null) {
                $coupons[] = $coupon;
            }
        }

        return $coupons;
    }

    /**
     * Remove pending plan change state from subscription_meta.
     *
     * Pure cleanup — does not dispatch events or send notifications.
     * The caller is responsible for side effects (events, notifications, failed-meta).
     */
    public function clearPendingPlanChange(Billable $billable): void
    {
        if (! ($billable instanceof Model)) {
            return;
        }

        $meta = $billable->getBillingSubscriptionMeta();
        unset($meta['pending_plan_change'], $meta['pending_prorata_change'], $meta['prorata_pending_payment_id']);
        $billable->forceFill(['subscription_meta' => $meta])->save();
    }

    /**
     * User-initiated cancel of a pending plan change. Cancels the open Mollie payment if
     * Mollie still allows it (some methods like PayPal report isCancelable=false — those
     * expire on their own), then clears the local pending state.
     *
     * Returns true if the Mollie payment was cancelled via API, false otherwise. A caller
     * that has to tell the customer what happened needs {@see tryCancelPendingPlanChange()}:
     * false covers both "cleared" and "refused, the change stays".
     *
     * Three outcomes, because "we cleared the local state" is only safe for one of them:
     *
     *  - Cancelled, or already dead at Mollie (canceled/expired/failed): clear, done.
     *  - Already **paid or authorized**: the local state is left untouched and false is
     *    returned. The money is in; the webhook still has to apply the change, and
     *    clearing `pending_plan_change` here would make ProrataChargeHandler::paid()
     *    return early — the customer charged for a plan change that never happens, with
     *    no invoice, no refund and no alert.
     *  - Still open but not cancelable, or the lookup/cancel threw: the local state is
     *    cleared (the customer asked for that) but the payment is recorded under
     *    `subscription_meta['orphaned_prorata_payment']` together with the plan-change
     *    payload, and the admins are notified. The paid path reconciles from that marker.
     */
    public function cancelPendingPlanChange(Billable $billable): bool
    {
        return $this->tryCancelPendingPlanChange($billable) === PendingChangeCancelOutcome::Cancelled;
    }

    /**
     * {@see cancelPendingPlanChange()}, reporting which of its outcomes it reached — the
     * portal must not confirm a cancel that was refused because the payment had settled.
     */
    public function tryCancelPendingPlanChange(Billable $billable): PendingChangeCancelOutcome
    {
        if (! ($billable instanceof Model)) {
            return PendingChangeCancelOutcome::Cleared;
        }

        $billable->refresh();
        $meta = $billable->getBillingSubscriptionMeta();

        // Nothing waits any more: the webhook carried the change out (or it failed) while
        // the page was open. Clearing "it" here and saying "cancelled" told the customer a
        // change was called off that is in force.
        if (empty($meta['pending_plan_change']) && empty($meta['pending_prorata_change'])) {
            return PendingChangeCancelOutcome::NothingPending;
        }

        // The switch removes `prorata_pending_payment_id` in the same save as it writes the
        // new plan; the run then still has steps to go (coupons, the Mollie PATCH) and its
        // waiting change names the payment.
        $paymentId = (string) ($meta['prorata_pending_payment_id'] ?? '')
            ?: (string) ($meta['pending_prorata_change']['charge_payment_id'] ?? '');

        // A run that has booked the payment is under way, or was interrupted and is the
        // operators' — either way the money is in. Clearing its waiting change stopped it
        // part-way (no PATCH: Mollie went on charging the old amount for the new plan).
        if ($paymentId !== '' && \GraystackIT\MollieBilling\Models\BillingInvoice::query()->where('mollie_payment_id', $paymentId)->exists()) {
            return PendingChangeCancelOutcome::AlreadyPaid;
        }

        $cancelled = false;
        $orphanReason = null;

        if ($paymentId !== '') {
            try {
                $payment = MollieCall::send(
                    new \Mollie\Api\Http\Requests\GetPaymentRequest($paymentId),
                );

                $status = (string) ($payment->status ?? '');

                if (in_array($status, ['paid', 'authorized'], true)) {
                    Log::warning('Pending plan change cancel refused — the prorata payment has already settled', [
                        'billable' => $billable->getKey(),
                        'payment_id' => $paymentId,
                        'status' => $status,
                    ]);

                    return PendingChangeCancelOutcome::AlreadyPaid;
                }

                if (($payment->isCancelable ?? false) === true) {
                    MollieCall::send(
                        new \Mollie\Api\Http\Requests\CancelPaymentRequest($paymentId),
                    );
                    $cancelled = true;
                } elseif (! in_array($status, ['canceled', 'expired', 'failed'], true)) {
                    $orphanReason = 'not_cancelable';
                }
            } catch (\Throwable $e) {
                Log::warning('Pending plan change cancel: Mollie payment lookup/cancel failed — clearing local state anyway', [
                    'billable' => $billable->getKey(),
                    'payment_id' => $paymentId,
                    'error' => $e->getMessage(),
                ]);

                $orphanReason = 'lookup_failed';
            }
        }

        if ($orphanReason !== null) {
            $this->recordOrphanedProrataPayment($billable, $paymentId, $orphanReason);
        }

        $this->clearPendingPlanChange($billable);

        // The change is off: its payment is cancelled, or refunded in full should it settle
        // anyway (reportOrphanedCharge()). What a seat or addon change already wrote goes
        // with it — locally and at Mollie — exactly as for a declined charge and for
        // withdrawPendingChangeForPayment(). This is the path CancelSubscription takes for a
        // seat or addon change in flight; without it the customer kept the seats and the
        // addon's features through the grace period, and over a resubscribe, unpaid. A
        // plan or interval change wrote nothing before its charge, so for it this is a no-op.
        if (is_array($meta['pending_prorata_change'] ?? null)) {
            app(\GraystackIT\MollieBilling\Services\Webhook\ProrataChargeHandler::class)
                ->restoreUnpaidChange($billable, (array) ($meta['pending_prorata_change']['intent'] ?? []));
        }

        return $cancelled ? PendingChangeCancelOutcome::Cancelled : PendingChangeCancelOutcome::Cleared;
    }

    /**
     * Withdraw the change that is waiting for `$paymentId` — the unattended counterpart of
     * {@see cancelPendingPlanChange()}.
     *
     * For a scheduled change that is given up (attempts used up, refused by the rules,
     * cancelled by the customer) after one of its attempts had already created the prorata
     * payment. `ScheduleSubscriptionChange::cancel()` used to remove `scheduled_change`
     * only: `pending_prorata_change` stayed, the payment settled days later and Phase 2
     * carried the change out — after the customer had been mailed that it was not.
     *
     * Differences from the button, each on purpose:
     *
     *  - Keyed on the payment id, not on `prorata_pending_payment_id`: that marker is
     *    written for plan and interval changes only, and after the very failure this is
     *    for it may not have been written at all. A waiting change that names another
     *    payment is left alone — it belongs to a different change.
     *  - A payment that has **already settled** is withdrawn as well. The button leaves it
     *    to the webhook because the customer is looking at a change they still expect;
     *    here they have been told it is off, so the webhook has to return the money, not
     *    apply it. The marker makes it do that ({@see ProrataChargeHandler::paid()} →
     *    `UnwantedPaymentRefund`).
     *  - What a seat or addon change had already written — locally and at Mollie — is put
     *    back, exactly as for a declined payment.
     *
     * Reaches Mollie, so never call it inside a transaction.
     *
     * @return bool whether a waiting change was withdrawn
     */
    public function withdrawPendingChangeForPayment(Billable $billable, string $paymentId): bool
    {
        if (! ($billable instanceof Model) || $paymentId === '') {
            return false;
        }

        $billable->refresh();
        $pending = $billable->getBillingSubscriptionMeta()['pending_prorata_change'] ?? null;

        if (! is_array($pending) || (string) ($pending['charge_payment_id'] ?? '') !== $paymentId) {
            return false;
        }

        // The payment's run has booked it: it is under way, or was interrupted and reported.
        // Withdrawn now, its re-delivery found the invoice and nothing waiting and kept the
        // money in silence — the customer charged for a change they were told is off, with
        // whatever the run had already done left standing. Not withdrawn; the operators are
        // told the customer gave the change up.
        if (\GraystackIT\MollieBilling\Models\BillingInvoice::query()->where('mollie_payment_id', $paymentId)->exists()) {
            Log::warning('Waiting change not withdrawn — its payment is already booked and its run under way', [
                'billable' => $billable->getKey(),
                'payment_id' => $paymentId,
            ]);

            $admins = \GraystackIT\MollieBilling\Facades\MollieBilling::notifyAdmin();
            $admins = is_array($admins) ? $admins : iterator_to_array($admins);

            if ($admins !== []) {
                \Illuminate\Support\Facades\Notification::send($admins, \GraystackIT\MollieBilling\Facades\MollieBilling::resolveNotification(
                    \GraystackIT\MollieBilling\Notifications\AdminPlanChangeFailedNotification::class,
                    'A scheduled change was given up while its payment was already booked and being carried out — it was not withdrawn; check whether the change went through and refund or reverse it by hand',
                    [
                        'payment_id' => $paymentId,
                        'billable_id' => $billable->getKey(),
                        'progress' => $pending['progress'] ?? null,
                    ],
                ));
            }

            return false;
        }

        $orphanReason = null;

        try {
            $payment = MollieCall::send(
                new \Mollie\Api\Http\Requests\GetPaymentRequest($paymentId),
            );

            $status = (string) ($payment->status ?? '');

            if (in_array($status, ['paid', 'authorized'], true)) {
                $orphanReason = 'already_settled';
            } elseif (($payment->isCancelable ?? false) === true) {
                MollieCall::send(
                    new \Mollie\Api\Http\Requests\CancelPaymentRequest($paymentId),
                );
            } elseif (! in_array($status, ['canceled', 'expired', 'failed'], true)) {
                $orphanReason = 'not_cancelable';
            }
        } catch (\Throwable $e) {
            Log::warning('Withdrawing a waiting change: Mollie payment lookup/cancel failed — clearing local state anyway', [
                'billable' => $billable->getKey(),
                'payment_id' => $paymentId,
                'error' => $e->getMessage(),
            ]);

            $orphanReason = 'lookup_failed';
        }

        if ($orphanReason !== null) {
            $this->recordOrphanedProrataPayment($billable, $paymentId, $orphanReason);
        }

        $this->clearPendingPlanChange($billable);

        app(\GraystackIT\MollieBilling\Services\Webhook\ProrataChargeHandler::class)
            ->restoreUnpaidChange($billable, (array) ($pending['intent'] ?? []));

        return true;
    }

    /**
     * Remember a prorata payment that may still settle after the local pending state was
     * cleared, so the paid path has something to reconcile against instead of returning
     * early on an empty pending state.
     *
     * Read by ProrataChargeHandler::reportOrphanedCharge(): when the payment settles
     * anyway, `pending_prorata_change` is empty, so the handler matches this marker on
     * the payment id, folds the reason and the intended change into the admin alert and
     * clears it. The refund itself stays manual — reversing a plan change the customer
     * cancelled is a product decision, not something to automate behind their back.
     */
    private function recordOrphanedProrataPayment(Billable $billable, string $paymentId, string $reason): void
    {
        if (! ($billable instanceof Model)) {
            return;
        }

        $meta = $billable->getBillingSubscriptionMeta();

        // At most one prorata payment can be pending at a time (there is a single
        // `prorata_pending_payment_id`), so this replaces rather than accumulates.
        $meta['orphaned_prorata_payment'] = [
            'payment_id' => $paymentId,
            'reason' => $reason,
            'cancelled_at' => BillingTime::nowUtc()->toIso8601String(),
            // The intent names the target as well: `pending_plan_change` is not written
            // for a change whose `update()` threw right after the payment was created.
            'pending_plan_change' => $meta['pending_plan_change']
                ?? (isset($meta['pending_prorata_change']['intent']['new_plan'])
                    ? ['plan_code' => (string) $meta['pending_prorata_change']['intent']['new_plan']]
                    : null),
            'prorata_charge_lines' => $meta['pending_prorata_change']['charge_lines'] ?? null,
        ];
        $billable->forceFill(['subscription_meta' => $meta])->save();

        // Recorded, not reported. If the payment settles after all, the paid path returns
        // it automatically (ProrataChargeHandler → UnwantedPaymentRefund) and reads this
        // marker for what the payment was for; if it does not, nothing needs doing. There
        // is no step here an operator could take.
        Log::info('Prorata payment could not be cancelled with its plan change — it is refunded if it settles', [
            'billable' => $billable->getKey(),
            'payment_id' => $paymentId,
            'reason' => $reason,
        ]);
    }

    /**
     * Persist the retry marker for a failed Mollie PATCH *and* queue the retry.
     *
     * The marker alone is only read by the hourly SweepPendingRetriesJob; dispatching here
     * drains it promptly instead. The job is ShouldBeUnique per (billable, patch), so the
     * sweep finding the same marker later is a no-op while this chain is in flight.
     *
     * `billable_type` is normalised to the configured billable FQCN: both
     * PlanChangeIntent::fromArray() and RetrySubscriptionPatchJob resolve the row by class
     * name, which a morph-map alias from getMorphClass() would not satisfy.
     *
     * @return array<string, mixed>  the marker to store under `pending_subscription_patch`
     */
    private function queuePatchRetry(Billable $billable, PlanChangeIntent $intent, \Throwable $e): array
    {
        $intentData = [
            ...$intent->toArray(),
            'billable_type' => (string) config('mollie-billing.billable_model'),
            'billable_id' => $billable instanceof Model ? $billable->getKey() : null,
        ];
        $firstAttemptAt = BillingTime::nowUtc()->toIso8601String();

        \GraystackIT\MollieBilling\Jobs\RetrySubscriptionPatchJob::dispatch($intentData, $firstAttemptAt);

        return [
            'intent' => $intentData,
            'first_attempt_at' => $firstAttemptAt,
            'last_error' => $e->getMessage(),
        ];
    }

    /**
     * Build a SubscriptionChangeContext from the current billable state and the DTO.
     */
    private function buildContext(Billable $billable, SubscriptionUpdateRequest $dto): SubscriptionChangeContext
    {
        $currentPlan = $billable->getBillingSubscriptionPlanCode() ?? '';
        $currentInterval = $billable->getBillingSubscriptionInterval() ?? 'monthly';
        $currentSeats = $billable->getBillingSeatCount();
        $currentAddons = $billable->getActiveBillingAddonCodes();
        $currentAddonQuantities = AddonQuantities::resolve($billable, $currentAddons);

        $newPlan = $dto->planCode ?? $currentPlan;
        $newInterval = $dto->interval ?? $currentInterval;
        $planChanged = $newPlan !== $currentPlan;
        $intervalChanged = $newInterval !== $currentInterval;

        // See BillingPolicy::derivedSeats(): a plan change lands on the seats in use or
        // included; anything else keeps the count.
        $newSeats = $dto->seats ?? BillingPolicy::derivedSeats(
            $billable->getBillingSeatCount(),
            $billable->getUsedBillingSeats(),
            $this->catalog->includedSeats($newPlan),
            $planChanged,
        );

        // A list keeps the quantity each addon holds now (1 for one that is new); a
        // `code => quantity` map names the quantity — which is how a quantity change is
        // asked for. The quantities used to be thrown away here, so 3 → 5 registers read
        // as "no change" and was never billed.
        $newAddonQuantities = $dto->addons !== null
            ? AddonQuantities::resolve($billable, $dto->addons)
            : $currentAddonQuantities;
        $newAddons = array_values(array_map('strval', array_keys($newAddonQuantities)));

        // A plan change that says nothing about addons keeps the ones the new plan allows
        // and drops the rest — which is what the preview has always shown the customer
        // ("these add-ons will be removed"). Carried over unfiltered, an addon the target
        // does not allow stayed active and stayed billed: a downgrade to the free plan
        // with one addon kept source Mollie and a subscription for the addon alone, on a
        // plan that does not offer it. An addon the caller names explicitly is not
        // touched here; `validateAddons()` refuses it.
        if ($planChanged && $dto->addons === null) {
            $newAddons = array_values(array_filter(
                $newAddons,
                fn (string $code): bool => $this->catalog->planAllowsAddon($newPlan, $code),
            ));
        }

        $newAddonQuantities = array_intersect_key($newAddonQuantities, array_flip($newAddons));

        $newNet = SubscriptionAmount::net($this->catalog, $billable, $newPlan, $newInterval, $newSeats, $newAddonQuantities);
        $currentNet = SubscriptionAmount::net($this->catalog, $billable, $currentPlan, $currentInterval, $currentSeats, $currentAddonQuantities);

        $isMollie = $billable->getBillingSubscriptionSource() === SubscriptionSource::Mollie->value;

        // Prorata calculation.
        $prorataChargeNet = 0;
        $prorataCreditNet = 0;
        $periodStart = $billable->getBillingPeriodStartsAt();
        $periodEnd = $billable->nextBillingDate();

        $hasChanges = $planChanged || $intervalChanged || $newSeats !== $currentSeats
            || array_diff($newAddons, $currentAddons) || array_diff($currentAddons, $newAddons)
            || $newAddonQuantities != $currentAddonQuantities;

        $isPastDueReset = BillingPolicy::isPastDueReset($billable, $planChanged, $intervalChanged);

        if ($dto->atPeriodBoundary) {
            // Applied at the roll-over: nothing of the old period is left and the renewal
            // pays for the new one in full. Both amounts stay at 0.
            $prorataChargeNet = 0;
            $prorataCreditNet = 0;
        } elseif (BillingPolicy::isFreeTrialAdjustment($billable, $planChanged, $intervalChanged)) {
            // Free while the trial runs — see BillingPolicy::isFreeTrialAdjustment().
            // Both amounts stay at 0, which is what keeps `$hasProrata` false and lets
            // the change apply straight through with only the Mollie PATCH.
            $prorataChargeNet = 0;
            $prorataCreditNet = 0;
        } elseif ($isPastDueReset) {
            // Past-Due: the current period was never paid (last charge failed).
            // Charge the full first period of the new plan and start fresh.
            // Mirrors PreviewService and ProrataComposer::composePastDueReset().
            $prorataChargeNet = $newNet;
            $prorataCreditNet = 0;
        } elseif ($hasChanges && $periodStart !== null && $periodEnd !== null) {
            $prorata = BillingPolicy::computeProrata($currentNet, $newNet, $intervalChanged, $periodStart, $periodEnd);
            $prorataChargeNet = $prorata['charge_net'];
            $prorataCreditNet = $prorata['credit_net'];
        } elseif ($hasChanges) {
            Log::warning('Prorata calculation skipped — missing period dates', [
                'billable' => $billable instanceof Model ? $billable->getKey() : null,
                'period_start' => $periodStart?->toIso8601String(),
                'period_end' => $periodEnd?->toIso8601String(),
            ]);
        }

        return new SubscriptionChangeContext(
            currentPlan: $currentPlan,
            currentInterval: $currentInterval,
            currentSeats: $currentSeats,
            currentAddons: $currentAddons,
            currentNet: $currentNet,
            newPlan: $newPlan,
            newInterval: $newInterval,
            newSeats: $newSeats,
            newAddons: $newAddons,
            newNet: $newNet,
            planChanged: $planChanged,
            intervalChanged: $intervalChanged,
            prorataChargeNet: $prorataChargeNet,
            prorataCreditNet: $prorataCreditNet,
            isMollie: $isMollie,
            couponCode: $dto->couponCode,
            seatsExplicit: $dto->seats !== null,
            allowHiddenPlan: $dto->allowHiddenPlan,
            currentAddonQuantities: $currentAddonQuantities,
            newAddonQuantities: $newAddonQuantities,
        );
    }

    /**
     * What a seat or addon change gives back, per invoice line key, as the fraction of the
     * units the line stood for before the change.
     *
     * @param  list<string>  $addonsRemoved
     * @return array<string, float>
     */
    private function fractionsGivenBack(SubscriptionChangeContext $context, int $newSeats, array $addonsRemoved): array
    {
        $fractions = [];
        $included = $this->catalog->includedSeats($context->currentPlan);
        $extraBefore = max(0, $context->currentSeats - $included);
        $extraAfter = max(0, $newSeats - $included);

        if ($extraBefore > $extraAfter) {
            $fractions['seats'] = ($extraBefore - $extraAfter) / $extraBefore;
        }

        foreach ($context->currentAddons as $code) {
            $code = (string) $code;
            $seatsBefore = SubscriptionAmount::addonChargedSeats($this->catalog, $code, $context->currentPlan, $context->currentInterval, $context->currentSeats);

            [$fromQuantity, $toQuantity] = $context->changedQuantities()[$code] ?? [0, 0];
            if ($toQuantity > 0 && $toQuantity < $fromQuantity) {
                $fractions['addon:'.$code] = ($fromQuantity - $toQuantity) / $fromQuantity;
            }

            if (in_array($code, $addonsRemoved, true)) {
                $fractions['addon:'.$code] = 1.0;

                if ($seatsBefore > 0) {
                    $fractions['addon_seats:'.$code] = 1.0;
                }

                continue;
            }

            $seatsAfter = SubscriptionAmount::addonChargedSeats($this->catalog, $code, $context->currentPlan, $context->currentInterval, $newSeats);

            if ($seatsBefore > $seatsAfter) {
                $fractions['addon_seats:'.$code] = ($seatsBefore - $seatsAfter) / $seatsBefore;
            }
        }

        return $fractions;
    }

    /**
     * Dispatch change events and build the standard result array.
     */
    private function dispatchEventsAndBuildResult(
        Billable $billable,
        SubscriptionUpdateRequest $dto,
        SubscriptionChangeContext $context,
        int $newSeats,
        array $newAddons,
        array $addonsAdded,
        array $addonsRemoved,
        bool $seatsChanged,
        ?string $couponApplied,
        bool $mollieSubscriptionPatched,
    ): array {
        $events = [];

        // Dispatched after the commit, never inside it. `update()` wraps the whole change —
        // including applyProrata(), which creates real Mollie payments and posts real
        // refunds — in one transaction, and events are the documented extension seam. A
        // synchronous app listener that threw therefore rolled back the credit note, the
        // `refunded_net` increment and the seat count while Mollie had already paid the
        // customer; the user retried, the composer saw `refunded_net = 0` and the refund
        // went out a second time. `DB::afterCommit()` runs immediately when no transaction
        // is open, so the direct callers are unaffected.
        $announce = function (object $event) use (&$events): void {
            $events[] = $event::class;

            DB::afterCommit(fn () => event($event));
        };

        if ($context->planChanged || $context->intervalChanged) {
            $announce(new PlanChanged($billable, $context->currentPlan ?: null, $context->newPlan, $context->newInterval));

            // A balance still open for the configuration that has just been left is, from
            // now on, owed only for the days it ran — and a declined one is closed
            // (`UndercollectionCharge::configurationLeft()`).
            app(UndercollectionCharge::class)->configurationLeft($billable, (string) $context->currentPlan);
        }

        if (! $context->planChanged && ! $context->intervalChanged) {
            // Seats or addons given back while a balance that pays for them is still out:
            // its share is owed only up to now (`UndercollectionCharge::componentsGivenBack()`).
            app(UndercollectionCharge::class)->componentsGivenBack(
                $billable,
                $this->fractionsGivenBack($context, $newSeats, array_values(array_map('strval', $addonsRemoved))),
            );
        }

        if ($seatsChanged) {
            $announce(new SeatsChanged($billable, $context->currentSeats, $newSeats));
        }

        foreach ($addonsAdded as $code) {
            $announce(new AddonEnabled($billable, (string) $code));
        }

        foreach ($addonsRemoved as $code) {
            $announce(new AddonDisabled($billable, (string) $code));
        }

        $quantitiesChanged = $context->changedQuantities();

        foreach ($quantitiesChanged as $code => [$from, $to]) {
            $announce(new AddonQuantityChanged($billable, (string) $code, $from, $to));
        }

        $diff = [
            'planChanged' => $context->planChanged,
            'intervalChanged' => $context->intervalChanged,
            'seatsChanged' => $seatsChanged,
            'addonsAdded' => $addonsAdded,
            'addonsRemoved' => $addonsRemoved,
            'addonQuantitiesChanged' => $quantitiesChanged,
        ];

        $announce(new SubscriptionUpdated($billable, $dto->toArray(), $diff));

        return [
            'planChanged' => $context->planChanged,
            'intervalChanged' => $context->intervalChanged,
            'seatsChanged' => $seatsChanged,
            'addonsAdded' => $addonsAdded,
            'addonsRemoved' => $addonsRemoved,
            'addonQuantitiesChanged' => $quantitiesChanged,
            'couponApplied' => $couponApplied,
            'prorataChargeNet' => $context->prorataChargeNet,
            'prorataCreditNet' => $context->prorataCreditNet,
            'mollieSubscriptionPatched' => $mollieSubscriptionPatched,
            'appliedAt' => BillingTime::nowUtc()->toIso8601String(),
            'pendingPaymentConfirmation' => false,
            'scheduledFor' => null,
            'events' => $events,
        ];
    }

    /**
     * The `apply_at` this change actually runs with, after `plan_change_mode`.
     *
     * Two things the flat check got wrong:
     *
     * - It governed **every** change. A seat adjustment and an addon toggle are not plan
     *   changes, and `SyncSeats`/`EnableAddon`/`DisableAddon` send no `apply_at` at all —
     *   so on an install with `plan_change_mode = end_of_period` every click on "Update
     *   seats", "Add add-on" and "Remove add-on" threw `Immediate plan changes are not
     *   allowed.` The mode is named, documented and configured for plan changes.
     * - It could not tell "the caller asked for immediate" from "the caller said
     *   nothing". `changeBillingPlan()` — the documented API — says nothing, and was
     *   refused rather than scheduled, which is what the mode means.
     */
    private function resolveApplyAt(SubscriptionUpdateRequest $dto): string
    {
        // Internal re-entries (e.g. ScheduleSubscriptionChange::apply() at period
        // end) bypass the user-input mode check — they need to call update()
        // with apply_at=immediate even when the configured mode is EndOfPeriod.
        if ($dto->internal) {
            return $dto->applyAt;
        }

        $movesPlan = $dto->planCode !== null || $dto->interval !== null;

        if (! $movesPlan) {
            return $dto->applyAt;
        }

        $mode = config('mollie-billing.plan_change_mode', PlanChangeMode::UserChoice);

        if ($dto->applyAt === 'end_of_period' && $mode === PlanChangeMode::Immediate) {
            throw new \RuntimeException('Scheduled plan changes are not allowed.');
        }

        if ($dto->applyAt !== 'end_of_period' && $mode === PlanChangeMode::EndOfPeriod) {
            if ($dto->applyAtExplicit) {
                throw new \RuntimeException('Immediate plan changes are not allowed.');
            }

            return 'end_of_period';
        }

        return $dto->applyAt;
    }

    /**
     * Reject user-initiated changes when the current billing period has already
     * lapsed without renewing.
     *
     * For a healthy subscription Mollie charges at period end and a webhook
     * advances `subscription_period_starts_at`, so `nextBillingDate()` always
     * stays in the future. When it lies in the past the subscription is stuck
     * between periods: the prorata factor collapses to 0
     * (`BillingPolicy::prorataFactor()` clamps negative remaining days), so a
     * seat/addon upgrade would prorate to a 0 charge and be applied for free.
     * We block the change until the renewal (or the past-due flow) catches up.
     *
     * Internal re-entries (scheduled apply at period end) carry `internal=true`
     * and are exempt — they intentionally run exactly when the period rolls over.
     * Past-due subscriptions are also exempt: plan/interval changes there are
     * handled by the dedicated past-due reset path (full first-period charge).
     *
     * @throws InvalidSubscriptionStateException When the period has lapsed and no renewal has occurred
     */
    private function guardPeriodNotLapsed(Billable $billable, SubscriptionUpdateRequest $dto): void
    {
        if ($dto->internal || $billable->isBillingPastDue()) {
            return;
        }

        // A trial has no billing period to lapse. The guard's premise is that a renewal
        // webhook advances `subscription_period_starts_at`, so `nextBillingDate()` stays in
        // the future — during a trial that anchor is the mandate-capture time and Mollie
        // charges at the trial end instead, so a trial configured longer than one interval
        // walks past it with nothing wrong. The customer was then told to "wait for the
        // renewal to complete" for a renewal that is neither due nor late, and could not
        // change their plan for the rest of the trial. Nothing is given away by allowing
        // it: nothing has been paid for the period, so a prorata of 0 is the right answer.
        if ($billable->getBillingSubscriptionStatus() === SubscriptionStatus::Trial) {
            return;
        }

        $periodEnd = $billable->nextBillingDate();
        if ($periodEnd === null) {
            return;
        }

        // Day-granular UTC comparison mirrors BillingPolicy::prorataPeriodDays():
        // a change on the period-end day itself still has 0 remaining days and
        // prorates to ~0 legitimately — only a strictly past end date is stuck.
        if (BillingTime::nowUtc()->startOfDay()->greaterThan($periodEnd->copy()->utc()->startOfDay())) {
            throw (new InvalidSubscriptionStateException(
                'Cannot modify the subscription — the current billing period ended on '
                .$periodEnd->copy()->utc()->toDateString()
                .' and has not renewed yet. Wait for the renewal to complete before changing the subscription.'
            ))->withTranslation('billing::exceptions.state.period_not_renewed', ['date' => $periodEnd->copy()->utc()->toDateString()]);
        }
    }


    // ── REMOVED: cancelAndRecreateMollieSubscription, mollieCancelSubscription,
    //    cancelMollieSubscriptionForFreeDowngrade, mollieCreateSubscription,
    //    updateMollieSubscription, mollieUpdateSubscription —
    //    Logic lives in MollieSubscriptionPatcher.
    //
    // ── REMOVED: chargeProrataImmediate, refundProrataCredit, resolveChargeInfo,
    //    findSubscriptionPaymentId, prorataVat —
    //    Logic lives in ProrataComposer + ProrataExecutor + InvoiceService.


}
