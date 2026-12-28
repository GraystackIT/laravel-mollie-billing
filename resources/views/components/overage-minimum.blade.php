{{--
    From which amount overage is debited, and how much is open towards it — said where the
    customer reads their usage, so a negative meter without a debit is not a riddle.

    Shared by the dashboard and the usage page. Renders nothing without a minimum, and
    nothing where overage cannot be charged at all.
--}}
@props(['billable' => null])

@php
    use GraystackIT\MollieBilling\Services\Wallet\ChargeUsageOverageDirectly;
    use GraystackIT\MollieBilling\Support\BillingMoney;

    $overageMinimum = $billable ? app(ChargeUsageOverageDirectly::class)->minimumForCustomer($billable) : null;
@endphp

@if ($overageMinimum)
    <div {{ $attributes->class('text-sm text-zinc-500 dark:text-zinc-400') }} dusk="overage-minimum">
        {{ __($overageMinimum['ending'] ? 'billing::portal.overage_minimum_notice_ending' : 'billing::portal.overage_minimum_notice', [
            'minimum' => BillingMoney::format($overageMinimum['minimum']),
        ]) }}
        @if ($overageMinimum['open'] > 0)
            <span class="font-medium text-zinc-700 dark:text-zinc-200" dusk="overage-minimum-open">{{ __($overageMinimum['open'] < $overageMinimum['minimum'] ? 'billing::portal.overage_minimum_open' : 'billing::portal.overage_minimum_reached', [
                'amount' => BillingMoney::format($overageMinimum['open']),
            ]) }}</span>
        @endif
    </div>
@endif
