<?php

declare(strict_types=1);

use GraystackIT\MollieBilling\Events\AddonEnabled;
use GraystackIT\MollieBilling\Events\AddonQuantityChanged;
use GraystackIT\MollieBilling\Exceptions\AddonQuantityOutOfRangeException;
use GraystackIT\MollieBilling\Exceptions\PastDueExpansionNotAllowedException;
use GraystackIT\MollieBilling\Models\BillingInvoice;
use GraystackIT\MollieBilling\Services\Billing\ScheduleSubscriptionChange;
use GraystackIT\MollieBilling\Services\Billing\SetAddonQuantity;
use GraystackIT\MollieBilling\Services\Billing\UpdateSubscription;
use GraystackIT\MollieBilling\Support\AddonQuantities;
use GraystackIT\MollieBilling\Tests\Support\ChangeMatrixWorld as World;
use Illuminate\Support\Facades\Event;

/**
 * Quantifiable addons: a point-of-sale plan includes 3 registers, and "extra register" can
 * be booked any number of times on top — and moved later, up or down.
 *
 * Every cell runs through the real change pipeline (ChangeMatrixWorld's Mollie stand-in): the
 * prorata the preview quotes is what is booked, Mollie holds the new recurring amount, and
 * the next renewal is invoiced at it.
 */
beforeEach(function (): void {
    World::boot();

    config()->set('mollie-billing-plans.plans.pro.allowed_addons', ['storage', 'sso', 'crm', 'badge', 'register', 'lines']);
    config()->set('mollie-billing-plans.plans.enterprise.allowed_addons', ['storage', 'sso', 'crm', 'badge', 'register', 'lines']);
    config()->set('mollie-billing-plans.plans.pro.included_capacities', ['registers' => 3, 'booking_lines' => 100]);
    config()->set('mollie-billing-plans.capacities', ['registers' => ['name' => 'Registers']]);
    config()->set('mollie-billing-plans.addons.register', [
        'name' => 'Extra register',
        'feature_keys' => [],
        'quantity' => ['min' => 1, 'max' => 10],
        'grants_capacity' => ['registers' => 1],
        'intervals' => ['monthly' => ['price_net' => 1500], 'yearly' => ['price_net' => 15000]],
    ]);
    config()->set('mollie-billing-plans.addons.lines', [
        'name' => 'Booking lines',
        'feature_keys' => [],
        'quantity' => ['min' => 1, 'max' => null],
        'grants_capacity' => ['booking_lines' => 50],
        'intervals' => ['monthly' => ['price_net' => 900], 'yearly' => ['price_net' => 9000]],
    ]);
});

it('charges the added registers pro rata, PATCHes Mollie to the new quantity and renews at it', function (): void {
    $billable = World::subscription('none', 'pro', 2, ['register']);
    expect($billable->getBillingAddonQuantity('register'))->toBe(1);

    $before = World::recurringNet($billable);
    $report = World::change($billable, ['addons' => ['register' => 3]]);
    $after = World::recurringNet($billable);

    // 2 more registers at 15.00 each.
    expect($after - $before)->toBe(3000);

    // The preview is what was booked, and it is the recurring difference for the 21 of 31
    // days that are left.
    expect($report['booked'])->toBe($report['previewed'])
        ->and(abs(World::sum($report['booked']) - (int) round(3000 * 21 / 31)))->toBeLessThanOrEqual(3);

    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(3)
        ->and($billable->getBillingSubscriptionMeta()[AddonQuantities::META_KEY])->toBe(['register' => 3]);

    // Mollie holds the recurring gross the preview quoted, and the renewal bills 3 units.
    expect(World::heldGross())->toBe($report['preview']['grossTotal']);

    $held = World::heldGross();
    $renewal = World::renew($billable);
    $addonLine = collect((array) $renewal->line_items)->firstWhere('code', 'register');

    expect((int) $renewal->amount_gross)->toBe($held)
        ->and((int) $addonLine['quantity'])->toBe(3)
        ->and(array_column((array) $renewal->line_items, 'kind'))->not->toContain('adjustment');
});

it('credits the registers given back and never more than was collected', function (): void {
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 4]]);

    $before = World::recurringNet($billable);
    $report = World::change($billable, ['addons' => ['register' => 2]]);
    $after = World::recurringNet($billable);

    expect($before - $after)->toBe(3000)
        ->and($report['booked'])->toBe($report['previewed'])
        ->and(World::sum($report['booked']))->toBeLessThan(0);

    World::assertNothingOverRefunded($billable);

    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(2)
        ->and(World::heldGross())->toBe($report['preview']['grossTotal']);
});

it('keeps every other addon at its own quantity', function (): void {
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 3]]);

    // Booking lines are added through the service, which reads the active set under the
    // change lock: the registers must stay at 3.
    app(SetAddonQuantity::class)->handle($billable->refresh(), 'lines', 2);
    World::settle($billable);

    $billable->refresh();
    expect($billable->getBillingAddonQuantity('register'))->toBe(3)
        ->and($billable->getBillingAddonQuantity('lines'))->toBe(2);

    // A list of codes, as every caller from before quantities sends it, keeps them as well.
    World::change($billable, ['addons' => ['register', 'lines', 'storage']]);

    $billable->refresh();
    expect($billable->getBillingAddonQuantity('register'))->toBe(3)
        ->and($billable->getBillingAddonQuantity('lines'))->toBe(2)
        ->and($billable->getBillingAddonQuantity('storage'))->toBe(1);
});

it('adds up the capacities of the plan and of every addon', function (): void {
    $billable = World::subscription('none', 'pro', 2, ['register', 'lines']);
    World::change($billable, ['addons' => ['register' => 2, 'lines' => 3]]);
    $billable->refresh();

    expect($billable->getBillingCapacity('registers'))->toBe(5)
        ->and($billable->getBillingCapacity('booking_lines'))->toBe(250)
        ->and($billable->getBillingCapacity('unknown'))->toBe(0)
        ->and($billable->hasBillingCapacityFor('registers', 4))->toBeTrue()
        ->and($billable->hasBillingCapacityFor('registers', 5))->toBeFalse()
        ->and($billable->getBillingCapacities()['registers'])->toBe(['included' => 3, 'addons' => ['register' => 2], 'total' => 5]);
});

it('announces a quantity change, and enabling or disabling as before', function (): void {
    $billable = World::subscription('none', 'pro', 2, ['register']);
    Event::fake([AddonQuantityChanged::class, AddonEnabled::class]);

    World::change($billable, ['addons' => ['register' => 3]]);

    Event::assertDispatched(AddonQuantityChanged::class, fn (AddonQuantityChanged $e): bool => $e->addonCode === 'register' && $e->previousQuantity === 1 && $e->newQuantity === 3);
    Event::assertNotDispatched(AddonEnabled::class);
});

it('refuses a quantity outside the range the catalog sells, and changes nothing', function (array $payload): void {
    $billable = World::subscription('none', 'pro', 2, ['register']);
    $sent = count(World::$sent);

    expect(fn () => app(UpdateSubscription::class)->update($billable, $payload))
        ->toThrow(AddonQuantityOutOfRangeException::class);

    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(1)
        ->and(World::$sent)->toHaveCount($sent);
})->with([
    'above max' => [['addons' => ['register' => 11]]],
    'more than one of an addon that is not quantifiable' => [['addons' => ['register' => 1, 'storage' => 2]]],
]);

it('refuses more registers while the subscription is past due', function (): void {
    $billable = World::subscription('none', 'pro', 2, ['register']);
    $billable->forceFill(['subscription_status' => \GraystackIT\MollieBilling\Enums\SubscriptionStatus::PastDue])->save();

    expect(fn () => app(UpdateSubscription::class)->update($billable->refresh(), ['addons' => ['register' => 3]]))
        ->toThrow(PastDueExpansionNotAllowedException::class);
});

it('puts the old quantity back when the charge for more is declined', function (): void {
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 2]]);

    World::change($billable, ['addons' => ['register' => 5]], 'failed');

    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(2);
});

it('keeps the quantity of an addon a scheduled change names as a list', function (): void {
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 3]]);

    app(ScheduleSubscriptionChange::class)->schedule($billable->refresh(), [
        'plan_code' => 'enterprise',
        'addons' => ['register'],
        'apply_at' => 'end_of_period',
    ]);

    // Stored as a map at the quantity held: filled with 1 it would have scheduled 3 → 1.
    expect($billable->refresh()->getBillingSubscriptionMeta()['scheduled_change']['addons'])->toBe(['register' => 3]);
});

it('books every unit of a quantified addon into the invoice of the change', function (): void {
    $billable = World::subscription('none', 'pro', 2, ['register']);
    $last = (int) BillingInvoice::query()->max('id');

    World::change($billable, ['addons' => ['register' => 4]]);

    $line = collect((array) BillingInvoice::query()->where('id', '>', $last)->latest('id')->first()->line_items)->firstWhere('code', 'register');

    expect((int) $line['quantity'])->toBe(3);
});
