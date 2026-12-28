<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Concerns;

use Bavix\Wallet\Traits\HasWallets;
use Carbon\CarbonInterface;
use GraystackIT\MollieBilling\Casts\UtcDatetime;
use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;
use GraystackIT\MollieBilling\MollieBilling;
use GraystackIT\MollieBilling\Exceptions\InvalidSubscriptionStateException;
use GraystackIT\MollieBilling\Support\UsagePrice;
use GraystackIT\MollieBilling\Support\BillingAuditEntry;
use GraystackIT\MollieBilling\Support\BillingMoney;
use GraystackIT\MollieBilling\Support\BillingRoute;
use GraystackIT\MollieBilling\Support\BillingTime;
use GraystackIT\MollieBilling\Support\ContainsSearch;
use GraystackIT\MollieBilling\Support\SubscriptionMetaHygiene;
use GraystackIT\MollieBilling\Support\TrialQuota;
use GraystackIT\MollieBilling\Enums\SubscriptionInterval;
use GraystackIT\MollieBilling\Enums\SubscriptionSource;
use GraystackIT\MollieBilling\Enums\SubscriptionStatus;
use GraystackIT\MollieBilling\Events\TrialExtended;
use GraystackIT\MollieBilling\Features\FeatureAccess;
use GraystackIT\MollieBilling\Models\BillingInvoice;
use GraystackIT\MollieBilling\Models\BillingVatValidation;
use GraystackIT\MollieBilling\Models\CouponRedemption;
use GraystackIT\MollieBilling\Services\Billing\CancelSubscription;
use GraystackIT\MollieBilling\Services\Billing\ChangePlan;
use GraystackIT\MollieBilling\Services\Billing\DisableAddon;
use GraystackIT\MollieBilling\Services\Billing\EnableAddon;
use GraystackIT\MollieBilling\Services\Billing\MollieSubscriptionPatcher;
use GraystackIT\MollieBilling\Services\Billing\ResubscribeSubscription;
use GraystackIT\MollieBilling\Services\Billing\StartOneTimeOrderCheckout;
use GraystackIT\MollieBilling\Services\Billing\SyncSeats;
use GraystackIT\MollieBilling\Services\Vat\VatCalculationService;
use GraystackIT\MollieBilling\Services\Wallet\WalletUsageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Default implementations for the Billable contract. Applications add `use HasBilling`
 * to their billable model and only override individual methods when column names differ.
 */
trait HasBilling
{
    use HasWallets {
        getWallet as protected bavixGetWallet;
        hasWallet as protected bavixHasWallet;
        createWallet as protected bavixCreateWallet;
    }

    /**
     * Case-insensitive wallet lookup. Walks the loaded wallets and matches by
     * slug regardless of casing — so callers can use `tokens` and the DB row
     * with slug `Tokens` is still returned. Falls back to the bavix default for
     * exact-match lookups.
     */
    public function getWallet(string $slug): ?\Bavix\Wallet\Models\Wallet
    {
        $exact = $this->bavixGetWallet($slug);
        if ($exact !== null) {
            return $exact;
        }

        foreach ($this->wallets as $wallet) {
            if (strcasecmp((string) $wallet->slug, $slug) === 0) {
                return $wallet;
            }
        }

        return null;
    }

    /**
     * Case-insensitive existence check.
     */
    public function hasWallet(string $slug): bool
    {
        return $this->getWallet($slug) !== null;
    }

    /**
     * Reuse an existing case-insensitive wallet if one matches the requested slug,
     * otherwise create a fresh wallet via the bavix default. Prevents duplicate
     * wallets when the same usage type is referenced with different casings.
     *
     * @param  array<string, mixed>  $data
     */
    public function createWallet(array $data): \Bavix\Wallet\Models\Wallet
    {
        $slug = (string) ($data['slug'] ?? $data['name'] ?? '');
        if ($slug !== '') {
            $existing = $this->getWallet($slug);
            if ($existing !== null) {
                return $existing;
            }
        }

        return $this->bavixCreateWallet($data);
    }

    public function getBillingEmail(): string
    {
        return $this->email;
    }

    /**
     * The model attribute that holds the company/billing name surfaced in
     * checkout, invoices and Mollie. Override on the consuming model when the
     * billable model already uses `name` for something else (e.g. the personal
     * name of the owning user on a User-as-billable setup):
     *
     *     protected function billingNameAttribute(): string
     *     {
     *         return 'practice_name';
     *     }
     *
     * Apps that need a fully computed value should override `getBillingName()`
     * and `setBillingName()` directly instead.
     */
    protected function billingNameAttribute(): string
    {
        return 'name';
    }

    public function getBillingName(): string
    {
        return (string) ($this->{$this->billingNameAttribute()} ?? '');
    }

    public function setBillingName(string $name): void
    {
        $this->{$this->billingNameAttribute()} = $name;
    }

    /**
     * Filters the admin billable listing by a free-text search term. Default
     * matches the `name` and `email` columns (User-as-billable shape). Override
     * when the display name / contact email live elsewhere or behind a relation:
     *
     *     public function scopeBillableSearch(Builder $query, string $term): Builder
     *     {
     *         return $query->where(function ($q) use ($term) {
     *             $q->where('practice_name', 'like', '%'.$term.'%')
     *               ->orWhereHas('owner', fn ($o) => $o->where('email', 'like', '%'.$term.'%'));
     *         });
     *     }
     */
    public function scopeBillableSearch(Builder $query, string $term): Builder
    {
        // Case-insensitive on every driver (Postgres LIKE is not), and `%` / `_` in the term
        // are characters, not wildcards — a search for "%" matched every billable.
        $like = ContainsSearch::pattern($term);

        return $query->where(function (Builder $q) use ($like): void {
            $q->whereRaw('lower(name) '.ContainsSearch::SQL, [$like])
              ->orWhereRaw('lower(email) '.ContainsSearch::SQL, [$like]);
        });
    }

    /**
     * Orders the admin billable listing by display name. Override to point at a
     * different column or a joined relation — see scopeBillableSearch().
     */
    public function scopeBillableOrderByName(Builder $query, string $direction): Builder
    {
        return $query->orderBy('name', $direction);
    }

    /**
     * Orders the admin billable listing by contact email. Override to point at a
     * different column or a joined relation — see scopeBillableSearch().
     */
    public function scopeBillableOrderByEmail(Builder $query, string $direction): Builder
    {
        return $query->orderBy('email', $direction);
    }

    public function getBillingStreet(): ?string
    {
        return $this->billing_street;
    }

    public function getBillingCity(): ?string
    {
        return $this->billing_city;
    }

    public function getBillingPostalCode(): ?string
    {
        return $this->billing_postal_code;
    }

    public function getBillingCountry(): ?string
    {
        return $this->billing_country;
    }

    /**
     * IANA timezone used to render billing dates in the customer portal.
     * Defaults to the package-wide `mollie-billing.billing_timezone` config.
     * Override on the consuming model (e.g. read a `preferred_timezone`
     * column) to honor a per-user/per-tenant choice. Persistence and
     * computation always remain UTC regardless of this value.
     */
    public function getBillingTimezone(): string
    {
        $tz = config('mollie-billing.billing_timezone');

        return is_string($tz) && $tz !== '' ? $tz : 'UTC';
    }

    public function getBillingSubscriptionPlanCode(): ?string
    {
        return $this->subscription_plan_code;
    }

    public function getBillingSubscriptionInterval(): ?string
    {
        return $this->subscription_interval?->value;
    }

    public function getBillingSubscriptionSource(): ?string
    {
        return $this->subscription_source?->value;
    }

    public function getMollieMandateId(): ?string
    {
        return $this->mollie_mandate_id;
    }

    public function getMollieCustomerId(): ?string
    {
        return $this->mollie_customer_id;
    }

    public function getActiveBillingAddonCodes(): array
    {
        return $this->active_addon_codes ?? [];
    }

    public function getBillingSubscriptionMeta(): array
    {
        return $this->subscription_meta ?? [];
    }

    public function hasPendingBillingPlanChange(): bool
    {
        $meta = $this->getBillingSubscriptionMeta();

        return ! empty($meta['scheduled_change']);
    }

    /**
     * Track the Mollie payment ID of a freshly created first-checkout / mandate /
     * upgrade payment so the post-redirect "waiting for payment" page can poll
     * the payment's status directly (and surface failures fast) instead of
     * waiting for the subscription to flip via webhook.
     */
    public function recordPendingFirstPayment(string $paymentId): void
    {
        if ($paymentId === '') {
            return;
        }

        $meta = $this->getBillingSubscriptionMeta();
        $meta['pending_first_payment_id'] = $paymentId;

        $this->forceFill(['subscription_meta' => $meta])->save();
    }

    public function getPendingFirstPaymentId(): ?string
    {
        $id = $this->getBillingSubscriptionMeta()['pending_first_payment_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function clearPendingFirstPayment(): void
    {
        $meta = $this->getBillingSubscriptionMeta();
        if (! array_key_exists('pending_first_payment_id', $meta)) {
            return;
        }

        unset($meta['pending_first_payment_id']);
        $this->forceFill(['subscription_meta' => $meta])->save();
    }

    public function getBillingPeriodStartsAt(): ?CarbonInterface
    {
        return $this->subscription_period_starts_at;
    }

    public function getBillingTrialEndsAt(): ?CarbonInterface
    {
        return $this->trial_ends_at;
    }

    public function getBillingSubscriptionEndsAt(): ?CarbonInterface
    {
        return $this->subscription_ends_at;
    }

    public function getBillingSubscriptionStatus(): SubscriptionStatus
    {
        return $this->subscription_status;
    }

    /**
     * Registers a global scope that delegates to applyBillingScope() on the model.
     * Apps override applyBillingScope() to filter out rows that share the table
     * with billables but are not themselves billable (e.g. staff under a tenant).
     * The scope is bypassable per-query via
     * ->withoutGlobalScope(\GraystackIT\MollieBilling\Scopes\BillingScope::class).
     */
    protected static function bootHasBilling(): void
    {
        static::addGlobalScope(new \GraystackIT\MollieBilling\Scopes\BillingScope);

        // A quantity only means something while its addon is active. Every write of the
        // active set — a change, a grant revoked or ended, the overage job, an app's own
        // forceFill — drops the quantities of the addons it removed, so an addon given
        // back later starts again at one unit instead of at the five it once had.
        //
        // After the save, on the row re-read under a lock — not by rewriting the in-memory
        // `subscription_meta` in `saving`: that wrote the caller's snapshot of every other
        // key back as well, and a save that never touched the meta (a grant revoked from a
        // stale instance) erased what a webhook had written in the meantime.
        static::saved(static function (\Illuminate\Database\Eloquent\Model $model): void {
            if (! $model->wasChanged('active_addon_codes')) {
                return;
            }

            \Illuminate\Support\Facades\DB::transaction(static function () use ($model): void {
                $locked = $model->newQuery()
                    ->withoutGlobalScope(\GraystackIT\MollieBilling\Scopes\BillingScope::class)
                    ->whereKey($model->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof \Illuminate\Database\Eloquent\Model) {
                    return;
                }

                $meta = (array) ($locked->getAttribute('subscription_meta') ?? []);
                $quantities = $meta[\GraystackIT\MollieBilling\Support\AddonQuantities::META_KEY] ?? null;

                if (! is_array($quantities) || $quantities === []) {
                    return;
                }

                $active = array_map('strval', (array) ($locked->getAttribute('active_addon_codes') ?? []));
                $kept = array_intersect_key($quantities, array_flip($active));

                if ($kept === $quantities) {
                    return;
                }

                if ($kept === []) {
                    unset($meta[\GraystackIT\MollieBilling\Support\AddonQuantities::META_KEY]);
                } else {
                    $meta[\GraystackIT\MollieBilling\Support\AddonQuantities::META_KEY] = $kept;
                }

                // Quietly: this write must not run the hook again.
                $locked->forceFill(['subscription_meta' => $meta])->saveQuietly();

                // The caller's instance carries the committed meta, clean — a later save
                // on it must not write its older copy back.
                $model->setAttribute('subscription_meta', $meta);
                $model->syncOriginalAttribute('subscription_meta');
            });
        });
    }

    /**
     * Default: no-op. Override on the billable model to restrict the set of
     * rows the billing package operates on.
     */
    public function applyBillingScope(Builder $query): void
    {
        // No-op by default.
    }

    public function initializeHasBilling(): void
    {
        $this->mergeCasts([
            'subscription_source' => SubscriptionSource::class,
            'subscription_interval' => SubscriptionInterval::class,
            'subscription_period_starts_at' => UtcDatetime::class,
            'trial_ends_at' => UtcDatetime::class,
            'subscription_ends_at' => UtcDatetime::class,
            'subscription_status' => SubscriptionStatus::class,
            'active_addon_codes' => 'array',
            'subscription_meta' => 'array',
            'scheduled_change_at' => UtcDatetime::class,
            'allows_billing_overage' => 'bool',
            'vat_exempt' => 'bool',
            'country_mismatch_flagged_at' => UtcDatetime::class,
        ]);
    }

    // ── Subscription predicates ──

    public function hasOpenCountryMismatch(): bool
    {
        return \GraystackIT\MollieBilling\Models\BillingCountryMismatch::query()
            ->where('billable_type', $this->getMorphClass())
            ->where('billable_id', $this->getKey())
            ->where('status', \GraystackIT\MollieBilling\Enums\CountryMismatchStatus::Pending)
            ->exists();
    }

    public function latestOpenCountryMismatch(): ?\GraystackIT\MollieBilling\Models\BillingCountryMismatch
    {
        return \GraystackIT\MollieBilling\Models\BillingCountryMismatch::query()
            ->where('billable_type', $this->getMorphClass())
            ->where('billable_id', $this->getKey())
            ->where('status', \GraystackIT\MollieBilling\Enums\CountryMismatchStatus::Pending)
            ->latest('id')
            ->first();
    }

    public function latestResolvedCountryMismatch(): ?\GraystackIT\MollieBilling\Models\BillingCountryMismatch
    {
        return \GraystackIT\MollieBilling\Models\BillingCountryMismatch::query()
            ->where('billable_type', $this->getMorphClass())
            ->where('billable_id', $this->getKey())
            ->where('status', \GraystackIT\MollieBilling\Enums\CountryMismatchStatus::Resolved)
            ->latest('resolved_at')
            ->first();
    }

    public function hasPendingCountryCorrections(): bool
    {
        $meta = $this->getBillingSubscriptionMeta();
        return ! empty($meta['country_corrections'] ?? []);
    }

    public function isLocalBillingSubscription(): bool
    {
        return $this->subscription_source === SubscriptionSource::Local;
    }

    public function hasMollieMandate(): bool
    {
        return $this->mollie_mandate_id !== null;
    }

    public function isOnBillingTrial(): bool
    {
        return $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
    }

    public function hasExpiredBillingSubscription(): bool
    {
        return $this->subscription_ends_at !== null && $this->subscription_ends_at->isPast();
    }

    public function isBillingPastDue(): bool
    {
        return $this->subscription_status === SubscriptionStatus::PastDue;
    }

    public function isOnBillingPlan(string $planCode): bool
    {
        return $this->subscription_plan_code === $planCode;
    }

    public function isOnAnyBillingPlan(array $planCodes): bool
    {
        return in_array($this->subscription_plan_code, $planCodes, true);
    }

    /**
     * The single gate `RequireActiveSubscription`, `FeatureAccess` and the checkout
     * guard all read.
     *
     * `Active` consults `subscription_ends_at` because an Active subscription can carry
     * a hard expiry: an AccessGrant coupon and `ActivateLocalSubscription($durationDays)`
     * both write `status = Active` with `subscription_ends_at = now + duration`. Without
     * this a 30-day grant granted access forever, kept recharging wallet quotas, and
     * blocked the customer from re-checking-out because they still "have an active
     * subscription". Mollie-source subscriptions always keep `ends_at = null`, so they
     * are unaffected.
     *
     * `Trial` is deliberately unconditional — a trial's boundary is `trial_ends_at`,
     * which ProcessTrialLifecycleJob owns.
     */
    public function hasAccessibleBillingSubscription(): bool
    {
        return match ($this->subscription_status) {
            SubscriptionStatus::Active => ! $this->hasExpiredBillingSubscription(),
            SubscriptionStatus::Trial => true,
            SubscriptionStatus::Cancelled => $this->subscription_ends_at?->isFuture() ?? false,
            // Past due is no access — except for the customer who has paid the plan and
            // owes only overage: they keep what they paid for. What is locked for them
            // is booking and further overage, not the application.
            SubscriptionStatus::PastDue => \GraystackIT\MollieBilling\Services\Wallet\ChargeUsageOverageDirectly::isPastDueForOverageDebtOnly($this)
                && ! $this->hasExpiredBillingSubscription(),
            SubscriptionStatus::Expired => false,
            default => false,
        };
    }

    // ── Feature gating ──

    public function hasPlanFeature(string $feature): bool
    {
        return app(FeatureAccess::class)->has($this, $feature);
    }

    public function hasAllPlanFeatures(array $features): bool
    {
        return app(FeatureAccess::class)->hasAll($this, $features);
    }

    public function hasAnyPlanFeature(array $features): bool
    {
        return app(FeatureAccess::class)->hasAny($this, $features);
    }

    // ── Usage / metered billing ──

    public function recordBillingUsage(string $type, int $quantity = 1, ?string $reason = null): void
    {
        app(WalletUsageService::class)->debit($this, $type, $quantity, $reason);
    }

    public function creditBillingUsage(string $type, int $quantity = 1, ?string $reason = null): void
    {
        app(WalletUsageService::class)->credit($this, $type, $quantity, $reason);
    }

    public function includedBillingQuota(string $type): int
    {
        return app(SubscriptionCatalogInterface::class)->includedUsage(
            $this->getBillingSubscriptionPlanCode() ?? '',
            $this->getBillingSubscriptionInterval(),
            $type,
        );
    }

    /**
     * The quota this billable was actually credited for the current period.
     *
     * Identical to `includedBillingQuota()` on a paying subscription. On a trial it is
     * the prorated share the trial was granted (see `TrialQuota`), read from the
     * `trial_quota` marker `MandateOnlyPaymentHandler` writes at grant time. This is the
     * number every meter, percentage and threshold has to measure against: measuring a
     * trial wallet against the full period quota reports the part that was never
     * credited as consumption, so a brand-new 14-day trial showed half its quota used.
     */
    public function grantedBillingQuota(string $type): int
    {
        $included = $this->includedBillingQuota($type);

        if ($this->getBillingSubscriptionStatus() !== SubscriptionStatus::Trial || $included <= 0) {
            return $included;
        }

        $planCode = $this->getBillingSubscriptionPlanCode();
        $interval = $this->getBillingSubscriptionInterval();

        // Only while it still describes the plan the billable is on — a mid-trial plan
        // change re-grants against the new plan and rewrites the marker with it.
        $granted = TrialQuota::grantedFromMeta($this->getBillingSubscriptionMeta(), $planCode, $interval);

        if ($granted !== null) {
            return (int) ($granted[$type] ?? 0);
        }

        // Trials granted before the marker existed, and any billable whose marker was
        // lost: re-derive from the catalog's configured trial length.
        return TrialQuota::prorate(
            $included,
            app(SubscriptionCatalogInterface::class)->trialDays($planCode ?? '', $interval ?? ''),
            $interval,
        );
    }

    public function usedBillingQuota(string $type): int
    {
        $wallet = $this->getWallet($type);

        // No wallet, no usage: the first debit creates it, so where there is none nothing was
        // ever booked. Read as a balance of zero it measured the whole quota as consumed — the
        // state of every running subscription the day a usage type joins its plan, until the
        // next renewal credits it.
        if ($wallet === null) {
            return 0;
        }

        $balance = (int) $wallet->balanceInt;
        $included = $this->grantedBillingQuota($type);
        $purchased = WalletUsageService::getPurchasedBalance($wallet);

        // Plan credits are consumed first. The plan-only balance is the wallet
        // balance minus any surviving purchased credits. Used = how much of the
        // plan quota has been consumed.
        $purchasedRemaining = WalletUsageService::computePurchasedRemaining($purchased, $balance);
        $planOnlyBalance = $balance - $purchasedRemaining;

        return max(0, $included - $planOnlyBalance);
    }

    public function remainingBillingQuota(string $type): int
    {
        // The full positive balance is available — this includes both the plan's
        // included quota and any extra credits from one-time product purchases.
        return max(0, $this->getWallet($type)?->balanceInt ?? 0);
    }

    public function purchasedBillingCredits(string $type): int
    {
        $wallet = $this->getWallet($type);
        if ($wallet === null) {
            return 0;
        }

        return WalletUsageService::computePurchasedRemaining(
            WalletUsageService::getPurchasedBalance($wallet),
            (int) $wallet->balanceInt,
        );
    }

    public function billingOverageCount(string $type): int
    {
        $balance = $this->getWallet($type)?->balanceInt ?? 0;

        return $balance < 0 ? abs($balance) : 0;
    }

    /**
     * Whether an overage on this usage type could actually be billed.
     *
     * Single source of truth for "may this billable go past its quota": read by
     * `hasBillingQuotaLeft()` (the gate apps ask before doing work) and by
     * `WalletUsageService::debit()` (the hard cap that enforces it). Keeping both
     * on one rule is the point — a gate that says yes where the debit throws is
     * worse than either answer on its own.
     *
     * All four conditions have to hold:
     *
     * - Not a Local subscription — no Mollie subscription to attach a charge to.
     * - A Mollie mandate exists — without it no recurring payment can be created.
     * - `allowsBillingOverage()` — the per-billable (or config default) opt-out.
     * - A configured overage price > 0 for this (plan, interval, type). Without
     *   one `ChargeUsageOverageDirectly` skips the wallet entirely, so the
     *   negative balance would never be collectable.
     */
    public function canChargeBillingOverage(string $type): bool
    {
        // Past due — for an overage debt or for an unpaid renewal — is the fifth
        // condition: a customer who owes runs up nothing further. The included quota
        // stays usable; beyond it the answer is the one a billable that does not allow
        // overage gets (same exception, same `UsageLimitReached`), so an app handles one
        // case. Back on Active, the ordinary setting applies again.
        return ! $this->isBillingPastDue()
            && ! $this->isLocalBillingSubscription()
            && $this->hasMollieMandate()
            && $this->allowsBillingOverage()
            && UsagePrice::forBillable($this, $type) !== null;
    }

    public function hasBillingQuotaLeft(string $type): bool
    {
        // Positive balance covers plan quota *and* purchased credits, so a
        // billable with credits passes regardless of its overage situation.
        return $this->remainingBillingQuota($type) > 0
            || $this->canChargeBillingOverage($type);
    }

    public function billingOveragePrice(string $type): ?int
    {
        return app(SubscriptionCatalogInterface::class)->usageOveragePrice(
            $this->getBillingSubscriptionPlanCode() ?? '',
            $this->getBillingSubscriptionInterval(),
            $type,
        );
    }

    // ── Seats ──

    public function getBillingSeatCount(): int
    {
        return (int) ($this->getBillingSubscriptionMeta()['seat_count'] ?? $this->getIncludedBillingSeats());
    }

    public function getIncludedBillingSeats(): int
    {
        $planCode = $this->getBillingSubscriptionPlanCode();

        return $planCode ? app(SubscriptionCatalogInterface::class)->includedSeats($planCode) : 0;
    }

    public function getExtraBillingSeats(): int
    {
        return max(0, $this->getBillingSeatCount() - $this->getIncludedBillingSeats());
    }

    // getUsedBillingSeats() is intentionally NOT provided by this trait.
    // Each app MUST implement it on the billable model (e.g. return $this->users()->count()).

    /**
     * Seats still free to assign: the configured seat count minus the seats already in use.
     * Never negative.
     */
    public function getAvailableBillingSeats(): int
    {
        return max(0, $this->getBillingSeatCount() - $this->getUsedBillingSeats());
    }

    /**
     * Whether at least $count more seats can be assigned without exceeding the seat count.
     */
    public function isBillingSeatAvailable(int $count = 1): bool
    {
        return $this->getAvailableBillingSeats() >= max(1, $count);
    }

    // ── Addons ──

    /**
     * Quantity per addon. Default: 1 if active, 0 otherwise.
     * Apps with quantitative addons (e.g. "Storage × N GB") override this.
     */
    public function getBillingAddonQuantity(string $addonCode): int
    {
        if (! in_array($addonCode, $this->getActiveBillingAddonCodes(), true)) {
            return 0;
        }

        return max(1, (int) (\GraystackIT\MollieBilling\Support\AddonQuantities::stored($this)[$addonCode] ?? 1));
    }

    /**
     * Book an addon at a quantity (0 disables it). Prorated and PATCHed like any addon change.
     *
     * @param  array<int, string>|null  $couponCodes
     * @return array<string, mixed>
     */
    public function setBillingAddonQuantity(string $addonCode, int $quantity, ?string $couponCode = null, ?array $couponCodes = null): array
    {
        return app(\GraystackIT\MollieBilling\Services\Billing\SetAddonQuantity::class)
            ->handle($this, $addonCode, $quantity, $couponCode, $couponCodes);
    }

    // ── Capacities ──

    /**
     * How much of a capacity the subscription holds: what the plan includes plus what the
     * active addons grant per unit times their quantity — e.g. 3 registers in the plan +
     * 2 × "extra register" = 5.
     */
    public function getBillingCapacity(string $capacityKey): int
    {
        // Without a plan there is no subscription: what addons once granted is gone too.
        if ((string) ($this->getBillingSubscriptionPlanCode() ?? '') === '') {
            return 0;
        }

        return \GraystackIT\MollieBilling\Support\AddonQuantities::capacity(
            app(\GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface::class),
            $this,
            (string) ($this->getBillingSubscriptionPlanCode() ?? ''),
            $this->getActiveBillingAddonCodes(),
            $capacityKey,
        );
    }

    /**
     * Every capacity the subscription holds anything of, with where it comes from.
     *
     * @return array<string, array{included: int, addons: array<string, int>, total: int}>
     */
    public function getBillingCapacities(): array
    {
        return \GraystackIT\MollieBilling\Support\AddonQuantities::capacitiesOf(
            app(\GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface::class),
            $this,
        );
    }

    /**
     * Whether `$add` more units fit next to the `$inUse` the app counts — the app knows how
     * many registers exist, the package knows how many are paid for.
     */
    public function hasBillingCapacityFor(string $capacityKey, int $inUse, int $add = 1): bool
    {
        return $inUse + max(0, $add) <= $this->getBillingCapacity($capacityKey);
    }

    // ── Overage policy ──

    public function allowsBillingOverage(): bool
    {
        if ($this->allows_billing_overage !== null) {
            return (bool) $this->allows_billing_overage;
        }

        return (bool) config('mollie-billing.allow_overage_default', true);
    }

    // ── Trial management (admin actions) ──

    /**
     * Extend the trial to the given target (or further into the future if the
     * current `trial_ends_at` already exceeds it). For Mollie-source subscriptions
     * the Mollie `startDate` is patched to the new trial end as well — Mollie has
     * no concept of a trial, our trial is just a Mollie subscription with a
     * deferred startDate, so the schedule has to follow the trial end or Mollie
     * would charge at the originally scheduled date.
     */
    public function extendBillingTrialUntil(CarbonInterface $until): void
    {
        // A trial can only be extended where one can legitimately run. The status flip
        // below is unconditional on `Trial`, and `hasAccessibleBillingSubscription()`
        // grants Trial full access without looking at anything else — so an extension on
        // a Cancelled or Expired row resurrected a subscription that had ended, with no
        // Mollie subscription behind it (Expired even has its plan code wiped, so the
        // customer landed in a portal gated open on a plan that no longer exists). The
        // coupon path guards this; the direct and admin paths did not.
        //
        // PastDue stays allowed: it is a dunning state, not an ending, and "give them
        // another week to add a card" is the whole point of the admin action.
        if (! in_array($this->subscription_status, [
            SubscriptionStatus::New,
            SubscriptionStatus::Trial,
            SubscriptionStatus::Active,
            SubscriptionStatus::PastDue,
        ], true)) {
            throw (new InvalidSubscriptionStateException(
                'Cannot extend a trial while the subscription is '
                .($this->subscription_status?->value ?? 'in no billable state')
                .'. Resubscribe instead of extending.'
            ))->withTranslation('billing::exceptions.state.trial_not_while_status', ['status' => $this->subscription_status?->label() ?? '—']);
        }

        // A running Local subscription has no trial to extend: there is no charge to
        // defer, so the flip to `Trial` below bought nothing and scheduled a lapse.
        // ProcessTrialLifecycleJob expires a trial without a mandate into PastDue — which
        // locked a free-plan customer, or the holder of an access grant, out of a plan
        // they were not paying for, and auto-cancelled them a month later. The admin panel
        // offers this action on whatever billable is open, and catches this exception.
        if ($this->isLocalBillingSubscription() && $this->subscription_status === SubscriptionStatus::Active) {
            throw (new InvalidSubscriptionStateException(
                'Cannot extend a trial on a local subscription that is not on one. '
                .'Extend the grant or the period instead.'
            ))->withTranslation('billing::exceptions.state.trial_local_not_on_trial');
        }

        // A subscription that is already paying has a charge date of its own, and the
        // PATCH below sets Mollie's start date to the new trial end. A "trial" ending
        // before that date therefore moved the next charge EARLIER: paid until day 20,
        // trial until day 5, charged on day 5. The same holds for a charge deferred past
        // a fully covering coupon or waiver. An extension only ever moves a charge later.
        if (
            $this->subscription_status === SubscriptionStatus::Active
            && $this->getBillingSubscriptionSource() === SubscriptionSource::Mollie->value
        ) {
            $nextCharge = \GraystackIT\MollieBilling\Support\ChargeDeferral::nextChargeDate($this);

            if ($nextCharge !== null && $nextCharge->isFuture() && ! $until->greaterThan($nextCharge)) {
                throw (new InvalidSubscriptionStateException(
                    'This subscription is not charged before '.$nextCharge->copy()->utc()->toDateString()
                    .'. A trial ending on or before that date would not give the customer anything — pick a later date.'
                ))->withTranslation('billing::exceptions.state.trial_before_next_charge', ['date' => $nextCharge->copy()->utc()->toDateString()]);
            }
        }

        $previous = $this->trial_ends_at;
        $newEnd = $previous && $previous->isAfter($until) ? $previous : $until;
        // Read before the flip below: whether the charges a coupon carried over the trial is
        // for may still be ahead. A running trial, or one whose first charge failed (past
        // due) — CouponService::moveTrialCouponMarkerTo() itself refuses a coupon that has
        // already discounted a charge, or whose window did not start at this trial's end.
        $couponChargesMayBeAhead = $previous !== null && (
            ($this->subscription_status === SubscriptionStatus::Trial && $previous->isFuture())
            || $this->subscription_status === SubscriptionStatus::PastDue
        );

        $this->forceFill(['trial_ends_at' => $newEnd])->save();

        if ($this->subscription_status !== SubscriptionStatus::Trial && $newEnd->isFuture()) {
            // Promoting out of PastDue ends that dunning episode. Keeping `past_due_since`
            // would have the auto-cancel clock still running against the *old* failure:
            // ProcessTrialLifecycleJob re-stamps it with `??`, so the moment this new
            // trial lapsed the row would be auto-cancelled on the next sweep — the
            // extension the operator granted, silently undone.
            $meta = $this->subscription_status === SubscriptionStatus::PastDue
                ? SubscriptionMetaHygiene::withoutDunningEpisode($this->getBillingSubscriptionMeta())
                : null;

            $this->forceFill(array_merge(
                // Not `Trial` outright: an overage debt that stands keeps its lock.
                ['subscription_status' => \GraystackIT\MollieBilling\Services\Wallet\ChargeUsageOverageDirectly::statusAfterRecovery(
                    $meta ?? $this->getBillingSubscriptionMeta(),
                    SubscriptionStatus::Trial,
                )],
                $meta !== null ? ['subscription_meta' => $meta] : [],
            ))->save();
        }

        $changed = $previous === null || ! $previous->equalTo($newEnd);

        // A coupon carried over the trial discounts the charges from its end on, and those
        // have just moved: so does the coupon's window — and, at 100 %, the deferral that
        // skips the covered charges, before the PATCH below reads it.
        if ($changed && $couponChargesMayBeAhead) {
            app(\GraystackIT\MollieBilling\Services\Billing\CouponService::class)
                ->moveTrialCouponMarkerTo($this, $previous, $newEnd);
        }

        if ($changed && $this->getBillingSubscriptionSource() === SubscriptionSource::Mollie->value) {
            // After the caller's transaction, not inside it: a TrialExtension coupon calls
            // this from `CouponService::redeem()`, and a throw after the PATCH rolled back
            // the redemption and `trial_ends_at` while Mollie held the later charge date.
            app(MollieSubscriptionPatcher::class)->deferNextChargeDate($this, $newEnd);

            // A partial coupon whose own end the charge has now moved past discounts nothing
            // any more, while Mollie still holds the discounted amount. Also after commit:
            // it is a Mollie call.
            $chargeAt = \GraystackIT\MollieBilling\Support\BillingTime::latest(
                $newEnd,
                \GraystackIT\MollieBilling\Support\ChargeDeferral::until($this) ?? $newEnd,
            );
            \Illuminate\Support\Facades\DB::afterCommit(
                fn () => app(MollieSubscriptionPatcher::class)->resetCouponMissingCharge($this, $chargeAt),
            );
        }

        event(new TrialExtended($this, $previous, $newEnd));
    }

    // ── Invoices / history ──

    public function billingInvoices(): MorphMany
    {
        return $this->morphMany(BillingInvoice::class, 'billable')->orderByDesc('created_at');
    }

    public function latestBillingInvoice(): ?BillingInvoice
    {
        return $this->billingInvoices()->first();
    }

    /**
     * The audit trail for this billable, newest first.
     *
     * Scoped to our own `log_name` so an app that uses spatie/laravel-activitylog
     * for its own purposes does not bleed into the billing timeline. Rows carry a
     * translation key, not a sentence — wrap them in BillingAuditEntry to render.
     */
    public function billingAuditTrail(): MorphMany
    {
        return $this->morphMany(BillingAuditEntry::model(), 'subject')
            ->where('log_name', config('mollie-billing.audit.log_name', 'billing'))
            ->orderByDesc('created_at')
            // Several events can land in the same second; the auto-increment id
            // keeps "newest first" deterministic in that case.
            ->orderByDesc('id');
    }

    public function nextBillingDate(): ?CarbonInterface
    {
        $override = $this->subscription_meta['next_charge_date_override'] ?? null;
        if ($override !== null && $override !== '') {
            try {
                $parsed = \Carbon\Carbon::parse((string) $override);
                if ($parsed->isFuture()) {
                    return $parsed;
                }
            } catch (\Throwable) {
                // fall through to the regular computation below
            }
        }

        if ($this->subscription_period_starts_at === null || $this->subscription_interval === null) {
            return null;
        }

        // Clamped, not overflowing — see BillingTime::addInterval(). This value drives the
        // dashboard's "next billing", the overage pass's trigger day and every prorata
        // window, and for a period starting on the 31st it used to land three days after
        // Mollie's actual charge. On the subscription's anchor day where one is recorded:
        // a period that began on 28 February because the cycle is the 31st ends on
        // 31 March, the day Mollie charges (BillingAnchor).
        return \GraystackIT\MollieBilling\Support\BillingAnchor::next(
            $this->subscription_period_starts_at,
            $this->subscription_interval === SubscriptionInterval::Yearly ? 'yearly' : 'monthly',
            \GraystackIT\MollieBilling\Support\BillingAnchor::day($this),
        );
    }

    /**
     * Total gross this billable has paid, in one currency.
     *
     * Scoped to `$currency` (default: the configured one) because the name promises a
     * single figure a consumer will render as money. Unscoped it added `amount_gross`
     * across currencies, so a billable whose `BILLING_CURRENCY` changed mid-life reported
     * 20.00 GBP + 10.00 EUR as "€30.00" — an amount nobody ever paid. The portal's own
     * invoice card has scoped this all along; the public accessor apps use had not.
     */
    public function totalBillingSpentGross(?string $currency = null): int
    {
        return (int) $this->billingInvoices()
            ->whereIn('status', ['paid', 'refunded'])
            ->where('currency', BillingMoney::normalizeCurrency($currency))
            ->sum('amount_gross');
    }

    public function redeemedBillingCoupons(): MorphMany
    {
        return $this->morphMany(CouponRedemption::class, 'billable');
    }

    // ── VAT validations (audit trail) ──

    public function vatValidations(): MorphMany
    {
        return $this->morphMany(BillingVatValidation::class, 'billable');
    }

    /**
     * The most recent VIES validation for the billable's *current* VAT number.
     *
     * Filters on `vat_number` so that swapping the VAT number to a new value
     * automatically invalidates the previous validation — `currentVatValidation()`
     * then returns null until the new number has been validated.
     *
     * Implemented as a method (not a relation) because the per-row filter on
     * `vat_number` cannot be expressed safely in an Eloquent eager-loadable
     * relation when batching multiple billables with different VAT numbers.
     */
    public function currentVatValidation(): ?BillingVatValidation
    {
        $vatNumber = $this->vat_number ?? null;
        if ($vatNumber === null || $vatNumber === '') {
            return null;
        }

        return $this->vatValidations()
            ->where('vat_number', $vatNumber)
            ->orderByDesc('checked_at')
            ->first();
    }

    /**
     * Whether reverse-charge applies for this billable.
     *
     * Drives UI price display (B2B sees net, B2C sees gross) and therefore
     * delegates to the same decision the charge uses — a valid VIES row alone is
     * not enough, since a domestic B2B supply carries domestic VAT. Deciding it
     * here independently is how the label came to disagree with the amount.
     */
    public function usesReverseCharge(): bool
    {
        return app(VatCalculationService::class)->reverseChargeApplies($this);
    }

    // ── Plan metadata ──

    public function getCurrentBillingPlanName(): ?string
    {
        $code = $this->getBillingSubscriptionPlanCode();

        return $code ? app(SubscriptionCatalogInterface::class)->planName($code) : null;
    }

    // ── URLs ──

    public function billingPortalUrl(): string
    {
        return route(BillingRoute::name('index'), $this->urlRouteParameters());
    }

    public function billingPlanChangeUrl(): string
    {
        return route(BillingRoute::name('plan'), $this->urlRouteParameters());
    }

    /**
     * Override in multi-tenant apps to inject tenant parameters, or register
     * a global resolver via MollieBilling::urlParametersUsing().
     *
     * @return array<string, mixed>
     */
    protected function urlRouteParameters(): array
    {
        /** @var \GraystackIT\MollieBilling\Contracts\Billable $this */
        return MollieBilling::resolveUrlParameters($this);
    }

    // ── One-time orders ──

    /**
     * @param  array<int, string>|null  $couponCodes  Multiple stackable coupon codes; takes precedence over $couponCode.
     * @return array{checkout_url:?string, payment_id:string, completed?:bool, order_token?:string}
     */
    public function purchaseOneTimeOrder(string $productCode, array $metadata = [], ?string $couponCode = null, ?array $couponCodes = null): array
    {
        $payload = [
            'product_code' => $productCode,
            'metadata' => $metadata,
        ];

        if ($couponCodes !== null && $couponCodes !== []) {
            $payload['coupon_codes'] = $couponCodes;
        } elseif ($couponCode !== null && $couponCode !== '') {
            $payload['coupon_code'] = $couponCode;
        }

        return app(StartOneTimeOrderCheckout::class)->handle($this, $payload);
    }

    /** @return array<int, string> All configured product codes. */
    public function allBillingProducts(): array
    {
        return app(SubscriptionCatalogInterface::class)->allProducts();
    }

    /** @return array<int, string> Product codes this billable has purchased (paid invoices). */
    public function boughtBillingProducts(): array
    {
        $invoices = $this->billingInvoices()
            ->where('invoice_kind', 'one_time_order')
            ->where('status', 'paid')
            ->pluck('line_items');

        $codes = [];
        foreach ($invoices as $lineItems) {
            foreach ((array) $lineItems as $item) {
                // Product lines only. A coupon line carries a `code` too — the coupon's —
                // and an order paid with one reported that code as a bought product.
                // Lines written before `kind` existed have none and still count.
                if (! in_array($item['kind'] ?? 'one_time_order', ['one_time_order', 'product'], true)) {
                    continue;
                }

                if (! empty($item['code'])) {
                    $codes[] = (string) $item['code'];
                }
            }
        }

        return array_values(array_unique($codes));
    }

    /** @return array<int, string> Product codes available for purchase (excludes onetimeonly already bought). */
    public function availableBillingProducts(): array
    {
        $catalog = app(SubscriptionCatalogInterface::class);
        $bought = $this->boughtBillingProducts();

        $available = [];
        foreach ($catalog->allProducts() as $code) {
            if ($catalog->productOneTimeOnly($code) && in_array($code, $bought, true)) {
                continue;
            }
            $available[] = $code;
        }

        return $available;
    }

    // ── Subscription management ──

    public function cancelBillingSubscription(bool $immediately = false, ?string $reason = null): void
    {
        app(CancelSubscription::class)->handle($this, $immediately, $reason);
    }

    public function changeBillingPlan(string $planCode, string $interval): void
    {
        app(ChangePlan::class)->handle($this, $planCode, $interval);
    }

    public function resubscribeBillingPlan(): void
    {
        app(ResubscribeSubscription::class)->handle($this);
    }

    /**
     * @param  array<int, string>|null  $couponCodes  Multiple stackable coupon codes; takes precedence over $couponCode.
     */
    public function enableBillingAddon(string $addonCode, ?string $couponCode = null, ?array $couponCodes = null, ?int $quantity = null): void
    {
        app(EnableAddon::class)->handle($this, $addonCode, $couponCode, $couponCodes, $quantity);
    }

    public function disableBillingAddon(string $addonCode): void
    {
        app(DisableAddon::class)->handle($this, $addonCode);
    }

    /**
     * @param  array<int, string>|null  $couponCodes  Multiple stackable coupon codes; takes precedence over $couponCode.
     */
    public function syncBillingSeats(int $seats, ?string $couponCode = null, ?array $couponCodes = null): void
    {
        app(SyncSeats::class)->handle($this, $seats, $couponCode, $couponCodes);
    }
}
