<?php

declare(strict_types=1);

use GraystackIT\MollieBilling\Events\AddonQuantityChanged;
use GraystackIT\MollieBilling\Facades\MollieBilling;
use GraystackIT\MollieBilling\Models\BillingInvoice;
use GraystackIT\MollieBilling\Support\BillingMoney;
use GraystackIT\MollieBilling\Testing\TestBillable;
use GraystackIT\MollieBilling\Tests\Support\BookingMatrix;
use GraystackIT\MollieBilling\Tests\Support\ChangeMatrixWorld as World;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Quantifiable addons on the three screens that book them — the portal's addons page, the
 * checkout and the admin's subscription tab — each driven through its Livewire component
 * and asserted by what was quoted, collected and stored.
 */

function quantityCatalog(array $planCodes): void
{
    foreach ($planCodes as $plan) {
        config()->set("mollie-billing-plans.plans.{$plan}.allowed_addons", array_values(array_unique([
            ...(array) config("mollie-billing-plans.plans.{$plan}.allowed_addons", []), 'register',
        ])));
        config()->set("mollie-billing-plans.plans.{$plan}.included_capacities", ['registers' => 3]);
    }

    config()->set('mollie-billing-plans.capacities', ['registers' => ['name' => 'Registers']]);
    config()->set('mollie-billing-plans.addons.register', [
        'name' => 'Extra register',
        'feature_keys' => [],
        'quantity' => ['min' => 1, 'max' => 10],
        'grants_capacity' => ['registers' => 1],
        'intervals' => ['monthly' => ['price_net' => 1500], 'yearly' => ['price_net' => 15000]],
    ]);
}

function quantityScreen(string $screen, TestBillable $billable, array $params = []): Testable
{
    MollieBilling::resolveBillableUsing(fn () => TestBillable::query()->find($billable->getKey()) ?? $billable);
    MollieBilling::authUsing(fn (): bool => true);

    return Livewire::test('mollie-billing::'.$screen, $params);
}

it('actions addons@incrementQuantity, @decrementQuantity, @resetQuantity, @applyQuantity: quoted, collected and booked per unit', function (): void {
    World::boot();
    quantityCatalog(['pro']);
    $billable = World::subscription('none', 'pro', 2, ['register']);
    $row = fn (Testable $screen): array => collect($screen->viewData('addons'))->firstWhere('code', 'register');

    $addons = quantityScreen('addons', $billable);
    expect($row($addons))->toMatchArray(['quantifiable' => true, 'heldQuantity' => 1, 'chosenQuantity' => 1, 'quantityDueNowGross' => 0])
        ->and($addons->viewData('capacities'))->toBe([['key' => 'registers', 'name' => 'Registers', 'included' => 3, 'fromAddons' => 1, 'total' => 4]]);

    // The stepper stays within min..max.
    $addons->call('decrementQuantity', 'register');
    expect($row($addons)['chosenQuantity'])->toBe(1);
    foreach (range(1, 12) as $_) {
        $addons->call('incrementQuantity', 'register');
    }
    expect($row($addons)['chosenQuantity'])->toBe(10);

    // Closing the dialog forgets the choice.
    $addons->call('resetQuantity', 'register');
    expect($row($addons)['chosenQuantity'])->toBe(1);

    $addons->call('incrementQuantity', 'register')->call('incrementQuantity', 'register');
    $quoted = $row($addons)['quantityDueNowGross'];
    expect($row($addons)['chosenQuantity'])->toBe(3)->and($quoted)->toBeGreaterThan(0);

    Event::fake([AddonQuantityChanged::class]);
    $addons->call('applyQuantity', 'register');

    $charge = $billable->refresh()->getBillingSubscriptionMeta()['pending_prorata_change']['charge_payment_id'];
    expect(BillingMoney::minorFromMollieAmount(World::$payments[(string) $charge]['value'], 'EUR'))->toBe($quoted)
        ->and($billable->getBillingAddonQuantity('register'))->toBe(3)
        ->and($billable->getBillingCapacity('registers'))->toBe(6)
        ->and($addons->get('pendingAction'))->toBe('quantity');
    Event::assertDispatched(AddonQuantityChanged::class, fn (AddonQuantityChanged $e): bool => $e->previousQuantity === 1 && $e->newQuantity === 3);

    World::settle($billable);
    $addons->call('pollForChange');
    expect($addons->get('polling'))->toBeFalse();

    // Fewer again: credited, no charge.
    $addons = quantityScreen('addons', $billable->refresh());
    $addons->call('decrementQuantity', 'register');
    expect($row($addons)['quantityDueNowGross'])->toBeLessThan(0);
    $addons->call('applyQuantity', 'register');
    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(2);
});

it('action addons@applyQuantity: an unchanged quantity or an addon that is not booked changes nothing', function (): void {
    World::boot();
    quantityCatalog(['pro']);
    $billable = World::subscription('none', 'pro', 2);
    $sent = count(World::$sent);

    quantityScreen('addons', $billable)->call('applyQuantity', 'register');
    quantityScreen('addons', $billable)->call('applyQuantity', 'storage');

    expect(World::$sent)->toHaveCount($sent)
        ->and($billable->refresh()->getActiveBillingAddonCodes())->not->toContain('register');
});

it('actions checkout@addonQuantity, @incrementAddonQuantity, @decrementAddonQuantity, @selectedAddonQuantities: the order carries the quantity and activation books it', function (): void {
    $m = BookingMatrix::boot();
    quantityCatalog(['pro']);
    $billable = $m->billable('AT');

    $c = $m->checkout('pro');
    expect($c->instance()->addonQuantity('register'))->toBe(1)
        ->and($c->instance()->addonQuantity('sso'))->toBe(1);

    // Choosing a quantity ticks the addon.
    $c->call('incrementAddonQuantity', 'register')->call('incrementAddonQuantity', 'register')->call('incrementAddonQuantity', 'register');
    $c->call('decrementAddonQuantity', 'register');
    expect($c->get('addon_codes'))->toBe(['register'])
        ->and($c->instance()->addonQuantity('register'))->toBe(3)
        ->and($c->instance()->selectedAddonQuantities())->toBe(['register' => 3])
        ->and($c->instance()->lineNets())->toBe([2950, 3 * 1500]);

    // Never beyond the range.
    $c->set('addon_quantities.register', 50);
    expect($c->instance()->addonQuantity('register'))->toBe(10);
    $c->set('addon_quantities.register', 3);

    $c->call('submit');
    $payment = $m->lastPayment();
    expect(BookingMatrix::prop($payment, 'metadata')['addon_quantities'] ?? null)->toBe(['register' => 3]);

    $m->settle($payment);
    $billable->refresh();
    expect($billable->getActiveBillingAddonCodes())->toBe(['register'])
        ->and($billable->getBillingAddonQuantity('register'))->toBe(3)
        ->and($billable->getBillingCapacity('registers'))->toBe(6);

    $line = collect((array) BillingInvoice::query()->where('billable_id', $billable->getKey())->latest('id')->first()->line_items)->firstWhere('code', 'register');
    expect((int) $line['quantity'])->toBe(3);
});

it('actions admin.billables.subscription-tab@quantifiableAddons, @setAddonQuantity: the operator books a quantity through the same change', function (): void {
    World::boot();
    quantityCatalog(['pro']);
    $billable = World::subscription('none', 'pro', 2, ['register']);

    $tab = quantityScreen('admin.billables.subscription-tab', $billable, ['billableId' => $billable->getKey()]);
    expect($tab->instance()->quantifiableAddons())->toBe([
        ['code' => 'register', 'name' => 'Extra register', 'held' => 1, 'min' => 1, 'max' => 10],
    ]);

    // Not a number, or out of range: refused, nothing sent.
    $sent = count(World::$sent);
    $tab->set('addonQuantities.register', 'drei')->call('setAddonQuantity', 'register');
    expect($tab->get('error'))->not->toBeNull();
    $tab->set('addonQuantities.register', '11')->call('setAddonQuantity', 'register');
    expect($tab->get('error'))->not->toBeNull()->and(World::$sent)->toHaveCount($sent);

    $tab->set('addonQuantities.register', '4')->call('setAddonQuantity', 'register');
    expect($tab->get('error'))->toBeNull()
        ->and($tab->get('flash'))->not->toBeNull()
        ->and($billable->refresh()->getBillingAddonQuantity('register'))->toBe(4)
        ->and($tab->instance()->quantifiableAddons()[0]['held'])->toBe(4);
});
