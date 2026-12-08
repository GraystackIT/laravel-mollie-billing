@php($plan = $this->selectedPlan())
@php($allowedAddons = (array) ($plan['allowed_addons'] ?? []))
@php($seatPrice = $plan['intervals'][$interval]['seat_price_net'] ?? null)

<div class="flex flex-col gap-6 mt-4">
    @if (! empty($allowedAddons))
        <section class="flex flex-col gap-3 rounded-xl border border-zinc-200/80 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-white/2">
            <div>
                <flux:heading size="sm">{{ __('billing::checkout.addons_heading') }}</flux:heading>
                <flux:text class="text-sm">{{ __('billing::checkout.addons_description') }}</flux:text>
            </div>
            <div class="flex flex-col gap-3 pt-2">
                @foreach ($allowedAddons as $addonCode)
                    @php($addon = $this->addons()[$addonCode] ?? null)
                    @if ($addon)
                        @php($addonPrice = $money($priceFormatter((int) ($addon['intervals'][$interval]['price_net'] ?? 0))))
                        @php($addonSeatPrice = $addon['intervals'][$interval]['seat_price_net'] ?? null)
                        @php($quantifiable = \GraystackIT\MollieBilling\Support\AddonQuantities::isQuantifiable(app(\GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface::class), $addonCode))
                        <div class="rounded-lg border border-zinc-200/80 bg-zinc-50 transition hover:border-zinc-300 hover:bg-white dark:border-white/10 dark:bg-white/2 dark:hover:border-white/30 dark:hover:bg-white/5">
                        <label class="flex items-center justify-between gap-4 p-4">
                            <div class="flex items-center gap-3">
                                <flux:checkbox wire:model="addon_codes" value="{{ $addonCode }}" />
                                <div>
                                    <div class="text-sm font-medium">{{ $addon['name'] }}</div>
                                    @if (filled($addon['description'] ?? null))
                                        <div class="text-xs text-zinc-500 dark:text-zinc-400" dusk="addon-description-{{ $addonCode }}">{{ $addon['description'] }}</div>
                                    @endif
                                </div>
                            </div>
                            <div @class(['text-sm tabular-nums text-zinc-600 dark:text-zinc-400', 'flex flex-col items-end gap-1' => $showNetAndGross])>
                                <x-mollie-billing::price-details :net="(int) ($addon['intervals'][$interval]['price_net'] ?? 0)" :show-both="$showNetAndGross">{{ $addonPrice }}</x-mollie-billing::price-details>@if ($addonSeatPrice !== null && $addonSeatPrice > 0) <x-mollie-billing::price-details :net="(int) $addonSeatPrice" :show-both="$showNetAndGross" :net-label="__('billing::checkout.addon_seat_price', ['price' => $money((int) $addonSeatPrice)])">{{ __('billing::checkout.addon_seat_price', ['price' => $money($priceFormatter((int) $addonSeatPrice))]) }}</x-mollie-billing::price-details>@if ((int) ($addon['included_seats'] ?? 0) > 0) ({{ trans_choice('billing::checkout.addon_included_seats', (int) $addon['included_seats'], ['count' => (int) $addon['included_seats']]) }})@endif @endif
                                @if ($showNetAndGross)
                                    <span>{{ $interval === 'monthly' ? __('billing::portal.per_month_standalone') : __('billing::portal.per_year_standalone') }}</span>
                                @else
                                    / {{ $interval === 'monthly' ? __('billing::checkout.per_month') : __('billing::checkout.per_year') }}
                                @endif
                            </div>
                        </label>
                        @if ($quantifiable)
                            @php($catalogForQty = app(\GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface::class))
                            @php($qty = $this->addonQuantity($addonCode))
                            @php($qtyMin = \GraystackIT\MollieBilling\Support\AddonQuantities::min($catalogForQty, $addonCode))
                            @php($qtyMax = \GraystackIT\MollieBilling\Support\AddonQuantities::max($catalogForQty, $addonCode))
                            @php($grants = \GraystackIT\MollieBilling\Support\AddonQuantities::grantedCapacities($catalogForQty, $addonCode))
                            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200/80 px-4 py-3 dark:border-white/10" dusk="checkout-quantity-{{ $addonCode }}">
                                <div class="text-xs text-zinc-500 dark:text-zinc-400">
                                    @foreach ($grants as $capacityKey => $perUnit)
                                        <span>{{ __('billing::portal.addons_quantity.grants', ['amount' => $perUnit, 'capacity' => \GraystackIT\MollieBilling\Support\AddonQuantities::capacityName($catalogForQty, $capacityKey)]) }}</span>
                                    @endforeach
                                </div>
                                <div class="flex items-center gap-2">
                                    <flux:text class="text-xs text-zinc-500">{{ __('billing::checkout.addon_quantity') }}</flux:text>
                                    <flux:button size="xs" icon="minus" wire:click="decrementAddonQuantity({{ \Illuminate\Support\Js::from($addonCode) }})" :disabled="$qty <= $qtyMin" :aria-label="__('billing::portal.addons_quantity.decrease')" dusk="checkout-quantity-decrease-{{ $addonCode }}" />
                                    <span class="w-8 text-center text-sm font-semibold tabular-nums" dusk="checkout-quantity-value-{{ $addonCode }}">{{ $qty }}</span>
                                    <flux:button size="xs" icon="plus" wire:click="incrementAddonQuantity({{ \Illuminate\Support\Js::from($addonCode) }})" :disabled="$qtyMax !== null && $qty >= $qtyMax" :aria-label="__('billing::portal.addons_quantity.increase')" dusk="checkout-quantity-increase-{{ $addonCode }}" />
                                    <span class="text-sm tabular-nums text-zinc-600 dark:text-zinc-400">= {{ $money($priceFormatter((int) ($addon['intervals'][$interval]['price_net'] ?? 0) * $qty)) }}</span>
                                </div>
                            </div>
                        @endif
                        </div>
                    @endif
                @endforeach
            </div>
        </section>
    @endif

    @if ($seatPrice !== null)
        <section class="rounded-xl border border-zinc-200/80 bg-white p-6 shadow-sm dark:border-white/10 dark:bg-white/2">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0 flex-1">
                    <flux:heading size="sm">{{ __('billing::checkout.extra_seats') }}</flux:heading>
                    <flux:text class="text-sm">
                        {{ trans_choice('billing::checkout.seats_included', (int) ($plan['included_seats'] ?? 0), ['count' => $plan['included_seats'] ?? 0]) }}
                    </flux:text>
                    <flux:text class="text-sm">
                        {{ __('billing::checkout.extra_seat_price') }}
                        <strong class="font-semibold text-zinc-900 dark:text-white"><x-mollie-billing::price-details :net="(int) $seatPrice" :show-both="$showNetAndGross">{{ $money($priceFormatter((int) $seatPrice)) }}</x-mollie-billing::price-details></strong>
                    </flux:text>
                </div>
                <div class="flex shrink-0 items-center gap-2">
                    <flux:icon.loading wire:loading wire:target="extra_seats" variant="mini" class="size-4 text-zinc-400" />
                    <flux:input wire:model.live="extra_seats" :loading="false" type="number" min="0" max="100" class="w-28 text-right" />
                </div>
            </div>
        </section>
    @endif

    @unless ($showNetAndGross)
        <flux:text class="text-xs text-center">
            @if ($showsNet)
                {{ __('billing::checkout.prices_net') }}
            @else
                {{ __('billing::checkout.prices_incl_vat', ['rate' => rtrim(rtrim(number_format($vatRate, 1), '0'), '.'), 'country' => $this->countries()[$billing_country] ?? $billing_country]) }}
            @endif
        </flux:text>
    @endunless
</div>

<div class="flex items-center justify-between pt-2">
    <flux:button wire:click="back" variant="ghost" icon="arrow-left">{{ __('billing::checkout.back') }}</flux:button>
    <flux:button wire:click="next" variant="primary" icon:trailing="arrow-right">{{ __('billing::checkout.continue') }}</flux:button>
</div>
