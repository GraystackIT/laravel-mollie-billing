<?php

use GraystackIT\MollieBilling\Contracts\Billable;
use GraystackIT\MollieBilling\Enums\SubscriptionStatus;
use GraystackIT\MollieBilling\Facades\MollieBilling;
use GraystackIT\MollieBilling\Services\Wallet\WalletUsageService;
use Livewire\Component;

new class extends Component {
    public string $type = '';

    public string $label = '';
    public ?int $propIncluded = null;
    public ?int $propBalance = null;
    public ?int $propPurchasedBalance = null;
    public ?bool $propTrial = null;
    public bool $propCredited = true;

    public function mount(
        string $type,
        ?string $label = null,
        ?int $included = null,
        ?int $balance = null,
        ?int $purchasedBalance = null,
        ?bool $trial = null,
        ?bool $credited = null,
    ): void {
        $this->type = $type;
        $this->label = $label ?? ucfirst($type);
        $this->propIncluded = $included;
        $this->propBalance = $balance;
        $this->propPurchasedBalance = $purchasedBalance;
        $this->propTrial = $trial;
        $this->propCredited = $credited ?? true;
    }

    public function data(): array
    {
        if ($this->propIncluded !== null) {
            $included = $this->propIncluded;
            $balance = $this->propBalance ?? 0;
            $purchasedBalance = $this->propPurchasedBalance ?? 0;
            $isTrial = (bool) $this->propTrial;
            $credited = $this->propCredited;
        } else {
            // Authorized: without props this renders real wallet balances, and
            // `resolveBillable()` will match a query parameter against any billable's
            // route key on a package route.
            $billable = MollieBilling::resolveBillable(request());
            if ($billable !== null && ! MollieBilling::authorizes(request(), $billable)) {
                $billable = null;
            }
            // The granted quota, never the plan's period quota: a trial is credited only
            // its prorated share (see `TrialQuota`), and the difference is not usage.
            $included = $billable ? $billable->grantedBillingQuota($this->type) : 0;
            $isTrial = $billable?->getBillingSubscriptionStatus() === SubscriptionStatus::Trial;
            $wallet = ($billable instanceof \Illuminate\Database\Eloquent\Model)
                ? $billable->getWallet($this->type)
                : null;
            $balance = (int) ($wallet?->balanceInt ?? 0);
            $purchasedBalance = $wallet !== null ? WalletUsageService::getPurchasedBalance($wallet) : 0;
            $credited = $wallet !== null;
        }

        // A quota of 0 is never credited — `credit()` books nothing and creates no wallet, and
        // a Local plan has no renewal that would — so its missing wallet is no pending credit:
        // "0 of 0 remaining" is the truth, "not credited yet" promised a credit that never comes.
        if ($included <= 0) {
            $credited = true;
        }

        // A type the plan lists but no wallet holds yet — it joined the plan after this period
        // was credited, and the next renewal (or the first debit) creates the wallet. Nothing is
        // used and nothing is credited. Measured as a balance of zero the whole quota read as
        // consumed, in red, for a customer who had not used a single unit.
        if (! $credited) {
            $balance = 0;
            $purchasedBalance = 0;
        }

        $threshold = (int) config('mollie-billing.usage_threshold_percent', 80);
        $overage = $balance < 0 ? abs($balance) : 0;

        // Separate purchased from plan balance.
        $purchasedRemaining = WalletUsageService::computePurchasedRemaining($purchasedBalance, $balance);
        $planOnlyBalance = $balance - $purchasedRemaining;

        $planUsed = $credited ? max(0, $included - $planOnlyBalance) : 0;
        $purchasedUsed = max(0, $purchasedBalance - $purchasedRemaining);

        $remainingIncluded = $credited ? max(0, $included - $planUsed) : 0;
        $remainingPurchased = $purchasedRemaining;

        // A rollover type keeps what was not used, so its plan balance can exceed one
        // period's quota. Those units are the customer's, and "50 of 50 remaining" hid
        // them: with 30 carried over the wallet holds 80 and the page said 50.
        $carriedOver = app(\GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface::class)->usageRollover($this->type)
            ? max(0, $planOnlyBalance - $included)
            : 0;

        // Total capacity = included + all purchased.
        $totalCapacity = $included + $purchasedBalance;

        // Four bar segments:
        // [plan consumed | remaining included (empty) | purchased consumed | remaining purchased]
        if ($totalCapacity > 0) {
            $planUsedWidth = min(100, round($planUsed / $totalCapacity * 100, 1));
            $remainingIncludedWidth = round($remainingIncluded / $totalCapacity * 100, 1);
            $purchasedUsedWidth = round($purchasedUsed / $totalCapacity * 100, 1);
            $remainingPurchasedWidth = round($remainingPurchased / $totalCapacity * 100, 1);
        } else {
            $planUsedWidth = 0;
            $remainingIncludedWidth = 0;
            $purchasedUsedWidth = 0;
            $remainingPurchasedWidth = 0;
        }

        // Warning/danger based on plan quota usage only.
        $usedPercent = $included > 0 ? (int) round($planUsed / $included * 100) : 0;
        $isWarning = $usedPercent >= $threshold && $usedPercent < 100;
        $isDanger = $usedPercent >= 100;
        $planUsedColor = $isDanger ? 'bg-red-500' : ($isWarning ? 'bg-amber-500' : 'bg-emerald-500');

        return compact(
            'credited', 'included', 'overage', 'purchasedBalance', 'isTrial',
            'planUsed', 'purchasedUsed', 'remainingIncluded', 'remainingPurchased', 'carriedOver',
            'planUsedWidth', 'remainingIncludedWidth', 'purchasedUsedWidth', 'remainingPurchasedWidth',
            'usedPercent', 'isWarning', 'isDanger', 'planUsedColor',
        );
    }
};

?>

@php $m = $this->data(); @endphp

<div
    class="rounded-lg border border-zinc-200/80 bg-white p-4 shadow-sm dark:border-white/10 dark:bg-white/2"
    dusk="usage-meter-{{ $type }}"
    data-used-percent="{{ $m['usedPercent'] }}"
    data-state="{{ ! $m['credited'] ? 'uncredited' : ($m['isDanger'] ? 'danger' : ($m['isWarning'] ? 'warning' : 'ok')) }}"
>
    {{-- Header --}}
    <div class="flex items-center justify-between mb-3">
        <span class="text-sm font-medium text-zinc-900 dark:text-zinc-100">{{ $label }}</span>
        @if ($m['overage'] > 0)
            <flux:badge size="sm" color="red">+{{ number_format($m['overage']) }} {{ __('billing::portal.overage') }}</flux:badge>
        @endif
    </div>

    {{-- Stacked bar: [plan consumed | remaining included | purchased consumed | remaining purchased] --}}
    <div class="h-2.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800 flex">
        {{-- Plan consumed --}}
        @if ($m['planUsedWidth'] > 0)
            <div dusk="usage-meter-{{ $type }}-used" class="h-full transition-all duration-500 {{ $m['planUsedColor'] }} rounded-l-full"
                 style="width: {{ $m['planUsedWidth'] }}%"></div>
        @endif
        {{-- Remaining included (background/empty) --}}
        @if ($m['remainingIncludedWidth'] > 0)
            <div class="h-full bg-zinc-100 dark:bg-zinc-800"
                 style="width: {{ $m['remainingIncludedWidth'] }}%"></div>
        @endif
        {{-- Purchased consumed --}}
        @if ($m['purchasedUsedWidth'] > 0)
            <div class="h-full transition-all duration-500 bg-sky-500 dark:bg-sky-600"
                 style="width: {{ $m['purchasedUsedWidth'] }}%"></div>
        @endif
        {{-- Remaining purchased --}}
        @if ($m['remainingPurchasedWidth'] > 0)
            <div class="h-full transition-all duration-500 bg-sky-200 dark:bg-sky-900/50 rounded-r-full"
                 style="width: {{ $m['remainingPurchasedWidth'] }}%"></div>
        @endif
    </div>

    {{-- Footer --}}
    <div class="mt-2 flex items-center justify-between text-xs tabular-nums">
        {{-- Labelled "Trial" while the quota shown is the prorated trial grant, so the
             number is not read as the plan's full monthly allowance gone missing. --}}
        @if (! $m['credited'])
            <span class="text-zinc-400" dusk="usage-meter-{{ $type }}-uncredited">{{-- No amount and no date: during a trial the granted share of a type the trial
                 began without is 0, and a cancelled subscription has no renewal to promise. --}}{{ __('billing::portal.usage_not_credited') }}</span>
        @else
        <span class="text-zinc-400" dusk="usage-meter-{{ $type }}-plan">{{ __($m['isTrial'] ? 'billing::portal.usage_trial_remaining' : 'billing::portal.usage_plan_remaining', ['remaining' => number_format($m['remainingIncluded']), 'total' => number_format($m['included'])]) }}@if ($m['carriedOver'] > 0) <span dusk="usage-meter-{{ $type }}-carried-over">{{ __('billing::portal.usage_carried_over', ['count' => number_format($m['carriedOver'])]) }}</span>@endif</span>
        @endif
        @if ($m['purchasedBalance'] > 0)
            <span class="text-sky-500" dusk="usage-meter-{{ $type }}-purchased">{{ __('billing::portal.usage_purchased_remaining', ['remaining' => number_format($m['remainingPurchased']), 'total' => number_format($m['purchasedBalance'])]) }}</span>
        @endif
    </div>
</div>
