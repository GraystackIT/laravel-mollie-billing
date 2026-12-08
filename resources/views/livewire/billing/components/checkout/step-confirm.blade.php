@php($plan = $this->selectedPlan())
{{-- What submitting actually does — the branch StartSubscriptionCheckout will take, not
     the trial days the catalog offers in principle. Labels and the notice follow it. --}}
@php($bookingPath = $this->bookingPath())
@php($confirmLabel = match ($bookingPath) {
    'trial' => __('billing::checkout.confirm_start_trial'),
    'mandate' => __('billing::checkout.confirm_add_payment_method'),
    'free' => __('billing::checkout.confirm_activate_free'),
    'access_grant' => __('billing::checkout.confirm_activate_access'),
    default => __('billing::checkout.confirm_and_pay'),
})
{{-- Plan days plus whatever an applied TrialExtension coupon adds: the activation
     redeems that coupon against the trial it just started, so the customer really
     does get the sum. Advertising the plan's own length here promised less than
     they get and, worse, named the wrong first-charge date. --}}
@php($trialDays = $this->announcedTrialDays())
{{-- The date money is first collected, from the component: under a fully covering
     recurring coupon that is later than the trial's end. --}}
@php($firstCharge = $this->firstChargeDate())
@php($trialFirstChargeDate = $trialDays > 0 && $firstCharge !== null ? $firstCharge->translatedFormat('d. M Y') : null)
{{-- A first-payment coupon that covers the whole charge at the trial's end: that charge
     is still the first one, on the trial's last day — it just costs nothing. Said in so
     many words, because "the first payment is taken on …" over a total of 0.00 reads as
     a contradiction. --}}
@php($trialFirstChargeCovered = $trialFirstChargeDate !== null
    && $applied_coupon !== null
    && (int) ($applied_coupon['discount_net'] ?? 0) > 0
    && (int) $totals['gross'] === 0
    && $firstCharge->isSameDay(\GraystackIT\MollieBilling\Support\BillingTime::nowUtc()->addDays($trialDays)))

@if ($trialDays > 0)
    <flux:callout icon="sparkles" color="lime" inline class="mt-4">
        <flux:callout.heading>
            {{ __('billing::checkout.trial_summary_heading', ['days' => $trialDays]) }}
        </flux:callout.heading>
        <flux:callout.text>
            {{ __('billing::checkout.trial_summary_body', ['days' => $trialDays]) }}
        </flux:callout.text>
    </flux:callout>
@endif

<div class="grid gap-6 sm:grid-cols-2 mt-4">
    <section class="rounded-xl border border-zinc-200/80 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-white/2">
        <div class="flex items-center gap-2">
            <flux:icon.building-office class="size-4 text-zinc-500" />
            <flux:heading size="sm">{{ __('billing::checkout.billing_details') }}</flux:heading>
            @if ($billing_locked)
                <flux:icon.lock-closed class="size-3.5 text-zinc-400 ml-auto" />
            @endif
        </div>
        @if ($billing_locked)
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.billing_locked_hint') }}</p>
        @endif
        <dl class="mt-4 space-y-3 text-sm">
            <div class="flex justify-between gap-6">
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.company_name') }}</dt>
                <dd class="text-right font-medium">{{ $company_name }}</dd>
            </div>
            <div class="flex justify-between gap-6">
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.address') }}</dt>
                <dd class="text-right font-medium">
                    {{ $billing_street }}<br>
                    {{ $billing_postal_code }} {{ $billing_city }}<br>
                    {{ $this->countries()[$billing_country] ?? $billing_country }}
                </dd>
            </div>
            @if (filled($vat_number))
                <div class="flex justify-between gap-6">
                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.vat_number') }}</dt>
                    <dd class="text-right font-medium tabular-nums">{{ $vat_number }}</dd>
                </div>
            @endif
        </dl>
    </section>

    <section class="rounded-xl border border-zinc-200/80 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-white/2">
        <div class="flex items-center gap-2">
            <flux:icon.credit-card class="size-4 text-zinc-500" />
            <flux:heading size="sm">{{ __('billing::checkout.order') }}</flux:heading>
        </div>
        <dl class="mt-4 space-y-3 text-sm">
            <div class="flex justify-between gap-6">
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.plan') }}</dt>
                <dd class="text-right font-medium">{{ $plan['name'] ?? '—' }}</dd>
            </div>
            <div class="flex justify-between gap-6">
                <dt class="text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.billing_interval') }}</dt>
                <dd class="text-right font-medium">{{ $interval === 'monthly' ? __('billing::checkout.monthly') : __('billing::checkout.yearly') }}</dd>
            </div>
            @if (! empty($addon_codes))
                <div class="flex justify-between gap-6">
                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.addons_heading') }}</dt>
                    <dd class="text-right font-medium">
                        @foreach ($addon_codes as $addonCode)
                            @php($addon = $this->addons()[$addonCode] ?? null)
                            @if ($addon)
                                <div>@if ($this->addonQuantity($addonCode) > 1)<span class="tabular-nums">{{ $this->addonQuantity($addonCode) }} × </span>@endif{{ $addon['name'] }}</div>
                            @endif
                        @endforeach
                    </dd>
                </div>
            @endif
            @if ($extra_seats > 0)
                <div class="flex justify-between gap-6">
                    <dt class="text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.extra_seats') }}</dt>
                    <dd class="text-right font-medium tabular-nums">+{{ $extra_seats }}</dd>
                </div>
            @endif
        </dl>

        <div class="mt-6 space-y-3 border-t border-zinc-200 pt-4 dark:border-white/10">
            <div class="text-xs font-medium uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
                {{ __('billing::checkout.coupon_code') }}
            </div>

            @if ($applied_coupon !== null)
                <div class="flex items-center justify-between gap-3 rounded-lg border border-emerald-300 bg-emerald-50/70 px-3 py-2 dark:border-emerald-400/30 dark:bg-emerald-500/10">
                    <div class="flex min-w-0 items-center gap-2">
                        <flux:icon.ticket class="size-4 shrink-0 text-emerald-700 dark:text-emerald-300" />
                        <div class="min-w-0">
                            <div class="truncate text-sm font-medium text-emerald-900 dark:text-emerald-100">{{ $applied_coupon['code'] }}</div>
                            @if (($applied_coupon['name'] ?? '') !== '' && $applied_coupon['name'] !== $applied_coupon['code'])
                                <div class="truncate text-xs text-emerald-800/80 dark:text-emerald-200/80">{{ $applied_coupon['name'] }}</div>
                            @endif
                        </div>
                    </div>
                    <flux:button
                        type="button"
                        wire:click="removeCoupon"
                        variant="ghost"
                        size="xs"
                        icon="x-mark"
                        :aria-label="__('billing::checkout.remove_coupon')"
                    />
                </div>
            @else
                <div class="flex flex-col gap-2">
                    <flux:input.group>
                        <flux:input
                            wire:model="coupon_input"
                            wire:keydown.enter.prevent="applyCoupon"
                            type="text"
                            :placeholder="__('billing::checkout.coupon_placeholder')"
                        />
                        <flux:button type="button" wire:click="applyCoupon" icon="check">
                            {{ __('billing::checkout.apply_coupon') }}
                        </flux:button>
                    </flux:input.group>
                    @if ($couponError)
                        <div class="text-xs text-red-600 dark:text-red-400">{{ $couponError }}</div>
                    @endif
                </div>
            @endif
        </div>

        <div class="mt-4 space-y-2 border-t border-zinc-200 pt-4 dark:border-white/10">
            @if ($applied_coupon !== null)
                <div class="flex items-baseline justify-between text-sm">
                    <span class="text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.subtotal') }}</span>
                    <span dusk="confirm-subtotal" class="tabular-nums">{{ $money($this->subtotalNet()) }}</span>
                </div>
                {{-- A trial-extension coupon buys days, not money. Showing it as
                     "−0.00" made a valid coupon look like it had done nothing. --}}
                @if ((int) ($applied_coupon['trial_days'] ?? 0) > 0)
                    <div class="flex items-baseline justify-between text-sm">
                        <span class="text-emerald-700 dark:text-emerald-400">
                            {{ __('billing::checkout.coupon_trial_days_added', ['days' => $applied_coupon['trial_days'], 'code' => $applied_coupon['code']]) }}
                        </span>
                    </div>
                @else
                    <div class="flex items-baseline justify-between text-sm">
                        <span class="text-emerald-700 dark:text-emerald-400">
                            {{ __('billing::checkout.discount', ['code' => $applied_coupon['code']]) }}
                        </span>
                        <span dusk="confirm-discount" class="tabular-nums text-emerald-700 dark:text-emerald-400">
                            −{{ $money($applied_coupon['discount_net'] ?? 0) }}
                        </span>
                    </div>
                @endif
            @endif
            <div class="flex items-baseline justify-between text-sm">
                <span class="text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.net') }}</span>
                <span dusk="confirm-net" class="tabular-nums">{{ $money($totals['net']) }}</span>
            </div>
            @if ($totals['reverseCharge'])
                <div class="flex items-baseline justify-between text-sm">
                    <span class="text-zinc-500 dark:text-zinc-400">{{ __('billing::checkout.vat_label') }}</span>
                    <span class="tabular-nums text-emerald-700 dark:text-emerald-400">{{ __('billing::checkout.reverse_charge') }}</span>
                </div>
            @else
                <div class="flex items-baseline justify-between text-sm">
                    <span class="text-zinc-500 dark:text-zinc-400">
                        {{ __('billing::checkout.vat_with_rate', ['rate' => rtrim(rtrim(number_format($totals['rate'], 1), '0'), '.')]) }}
                    </span>
                    <span dusk="confirm-vat" class="tabular-nums">{{ $money($totals['vat']) }}</span>
                </div>
            @endif
            <div class="flex items-baseline justify-between border-t border-zinc-200 pt-3 dark:border-white/10">
                <span class="text-xs font-medium uppercase tracking-wider text-zinc-500 dark:text-zinc-400">
                    {{ __('billing::checkout.total') }}
                </span>
                <span dusk="confirm-total" class="text-2xl font-semibold tracking-tight tabular-nums">
                    {{ $money($totals['gross']) }}
                </span>
            </div>
        </div>
    </section>
</div>

<flux:callout icon="shield-check" color="zinc" inline class="mt-4 mb-6">
    @if ($bookingPath === 'access_grant')
        <span dusk="confirm-booking-notice">{{ __('billing::checkout.access_grant_notice') }}</span>
    @elseif ($bookingPath === 'free')
        <span dusk="confirm-booking-notice">{{ __('billing::checkout.free_activation_notice') }}</span>
    @elseif ($trialFirstChargeCovered)
        <span dusk="confirm-first-charge">{{ __('billing::checkout.trial_covered_redirect_notice', ['date' => $trialFirstChargeDate, 'amount' => $money(0)]) }}</span>
    @elseif ($trialDays > 0 && $trialFirstChargeDate !== null)
        <span dusk="confirm-first-charge">{{ __('billing::checkout.trial_redirect_notice', ['date' => $trialFirstChargeDate]) }}</span>
    @elseif ($firstCharge !== null)
        {{-- A recurring code that covers the whole order: nothing is due today, and the
             customer is told the day the first payment is taken — N billing periods on. --}}
        <span dusk="confirm-first-charge">{{ __('billing::checkout.full_coverage_redirect_notice', ['date' => $firstCharge->translatedFormat('d. M Y')]) }}</span>
    @else
        {{ __('billing::checkout.redirect_notice') }}
    @endif
</flux:callout>

<div class="flex items-center justify-between pt-2">
    <flux:button wire:click="back" variant="ghost" icon="arrow-left">{{ __('billing::checkout.back') }}</flux:button>
    <flux:button wire:click="submit" variant="primary" icon:trailing="arrow-right" :disabled="$processing" wire:loading.attr="disabled" wire:loading.class="opacity-50 cursor-not-allowed">
        <span wire:loading.remove wire:target="submit" dusk="confirm-submit-label" data-booking-path="{{ $bookingPath }}">{{ $confirmLabel }}</span>
        <span wire:loading wire:target="submit">{{ __('billing::checkout.processing') }}</span>
    </flux:button>
</div>
