<?php

declare(strict_types=1);

use GraystackIT\MollieBilling\Enums\SubscriptionStatus;
use GraystackIT\MollieBilling\Events\AddonQuantityChanged;
use GraystackIT\MollieBilling\Events\SubscriptionUpdated;
use GraystackIT\MollieBilling\Exceptions\AddonQuantityOutOfRangeException;
use GraystackIT\MollieBilling\Models\BillingInvoice;
use GraystackIT\MollieBilling\Services\Billing\CouponService;
use GraystackIT\MollieBilling\Services\Billing\EnableAddon;
use GraystackIT\MollieBilling\Services\Billing\PlanWaiver;
use GraystackIT\MollieBilling\Services\Billing\ScheduleSubscriptionChange;
use GraystackIT\MollieBilling\Support\AddonQuantities;
use GraystackIT\MollieBilling\Testing\TestBillable;
use GraystackIT\MollieBilling\Tests\Support\BookingMatrix;
use GraystackIT\MollieBilling\Tests\Support\ChangeMatrixWorld as World;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

/*
 * Quantities on the paths a review found reading "addon on or off": a plan change paid
 * through the webhook, a scheduled change, a waiver's ceiling, a checkout after an
 * expired subscription, a grant taken away, and an addon sold from two units up.
 */

afterEach(fn () => Carbon::setTestNow());

function reviewQuantityCatalog(int $min = 1): void
{
    foreach (array_keys((array) config('mollie-billing-plans.plans')) as $plan) {
        config()->set("mollie-billing-plans.plans.{$plan}.allowed_addons", array_values(array_unique([
            ...(array) config("mollie-billing-plans.plans.{$plan}.allowed_addons", []), 'register', 'storage',
        ])));
    }

    config()->set('mollie-billing-plans.addons.register', [
        'name' => 'Extra register',
        'feature_keys' => [],
        'quantity' => ['min' => $min, 'max' => 10],
        'grants_capacity' => ['registers' => 1],
        'intervals' => ['monthly' => ['price_net' => 1500], 'yearly' => ['price_net' => 15000]],
    ]);
}

it('a plan change paid through the webhook announces the quantity it moved', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);

    Event::fake([AddonQuantityChanged::class, SubscriptionUpdated::class]);
    $report = World::change($billable, ['plan_code' => 'enterprise', 'addons' => ['register' => 3]]);
    expect($report['settled'])->toBe('paid');

    $billable->refresh();
    expect($billable->getBillingSubscriptionPlanCode())->toBe('enterprise')
        ->and($billable->getBillingAddonQuantity('register'))->toBe(3);

    Event::assertDispatchedTimes(AddonQuantityChanged::class, 1);
    Event::assertDispatched(AddonQuantityChanged::class, fn (AddonQuantityChanged $e): bool => $e->addonCode === 'register'
        && $e->previousQuantity === 1 && $e->newQuantity === 3);
    Event::assertDispatched(SubscriptionUpdated::class, fn (SubscriptionUpdated $e): bool => ($e->diff['addonQuantitiesChanged'] ?? null) === ['register' => [1, 3]]);
});

it('a scheduled change that is withdrawn puts Mollie back at every register held', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'enterprise', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 3]]);
    $held = World::$heldValue;

    $schedule = app(ScheduleSubscriptionChange::class);
    $schedule->schedule($billable->refresh(), ['plan_code' => 'pro', 'addons' => ['register'], 'apply_at' => 'end_of_period']);
    expect($billable->refresh()->getBillingSubscriptionMeta()['scheduled_change']['mollie_prepatched'] ?? null)->toBeTrue()
        ->and(World::$heldValue)->not->toBe($held);

    $schedule->cancel($billable->refresh());

    expect(World::$heldValue)->toBe($held);
});

it('a scheduled change refuses a quantity the catalog does not sell, and stores nothing', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'enterprise', 2, ['register']);

    expect(fn () => app(ScheduleSubscriptionChange::class)->schedule($billable->refresh(), [
        'plan_code' => 'pro', 'addons' => ['register' => 11], 'apply_at' => 'end_of_period',
    ]))->toThrow(AddonQuantityOutOfRangeException::class);

    expect($billable->refresh()->getBillingSubscriptionMeta()['scheduled_change'] ?? null)->toBeNull();
});

it('a waiver for three gifted registers covers one after the move down to one, not the storage bought with it', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 3]]);

    $code = 'GIFT'.strtoupper(bin2hex(random_bytes(3)));
    $coupon = app(CouponService::class)->accessGrantCoupon($code, 'pro', 'monthly', ['register'], 90);
    app(PlanWaiver::class)->grant($billable->refresh(), $coupon, 'pro', 'monthly', ['register' => 3],
        Carbon::parse(World::PERIOD_START, 'UTC')->addDays(75), null, PlanWaiver::ON_EXPIRY_END);
    expect(PlanWaiver::grantedAddons(app(PlanWaiver::class)->marker($billable->refresh())))->toBe(['register' => 3]);

    $report = World::change($billable, ['addons' => ['register' => 1, 'storage' => 1]]);

    // What the customer owes from now on is the storage alone; the room left by the two
    // registers given back must not swallow it — not in what Mollie holds, and not in
    // what the preview quoted and the prorata booked before the quantity was written.
    $owed = World::recurringNet($billable);
    expect($owed)->toBe(900)
        ->and($report['preview']['grossTotal'])->toBe(World::heldGross())
        ->and($report['booked'])->toBe($report['previewed'])
        ->and(World::sum($report['booked'], '+'))->toBeGreaterThan(0);

    $renewal = World::renew($billable);
    expect((int) $renewal->amount_gross)->toBe(World::heldGross())
        ->and((int) $renewal->amount_net)->toBe($owed);
});

it('a checkout after an expired subscription books the quantity ordered, not the one left in storage', function (): void {
    $m = BookingMatrix::boot();
    reviewQuantityCatalog();
    $billable = $m->billable('AT', [
        'subscription_status' => SubscriptionStatus::Expired,
        'active_addon_codes' => ['register'],
        'subscription_meta' => [AddonQuantities::META_KEY => ['register' => 5]],
    ]);

    $c = $m->checkout('pro', 'monthly', ['register']);
    $c->set('addon_quantities.register', 1);
    $c->call('submit');

    $invoice = $m->settle($m->lastPayment());
    $line = collect((array) $invoice->line_items)->firstWhere('code', 'register');
    expect((int) $line['quantity'])->toBe(1)
        ->and($billable->refresh()->getBillingAddonQuantity('register'))->toBe(1);
});

it('an addon taken away loses its quantity, so one given back later starts at one', function (): void {
    BookingMatrix::boot();
    $billable = TestBillable::create(['name' => 'Kassa', 'email' => uniqid('q-').'@x.test']);
    $billable->forceFill([
        'active_addon_codes' => ['register', 'storage'],
        'subscription_meta' => [AddonQuantities::META_KEY => ['register' => 5, 'storage' => 2], 'seat_count' => 2],
    ])->save();

    $billable->forceFill(['active_addon_codes' => ['storage']])->save();
    expect($billable->refresh()->getBillingSubscriptionMeta()[AddonQuantities::META_KEY])->toBe(['storage' => 2]);

    $billable->forceFill(['active_addon_codes' => []])->save();
    expect($billable->refresh()->getBillingSubscriptionMeta())->not->toHaveKey(AddonQuantities::META_KEY)
        ->and($billable->getBillingSubscriptionMeta()['seat_count'])->toBe(2);

    $billable->forceFill(['active_addon_codes' => ['register']])->save();
    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(1);
});

it('enabling an addon sold from two units up books two', function (): void {
    World::boot();
    reviewQuantityCatalog(min: 2);
    $billable = World::subscription('none', 'pro', 2);

    app(EnableAddon::class)->handle($billable->refresh(), 'register');
    World::settle($billable);

    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(2);
});

// ── Second review ────────────────────────────────────────────────────────────────

it('a past-due subscription cannot schedule more registers for the period end either', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 2]]);
    $billable->refresh()->forceFill(['subscription_status' => SubscriptionStatus::PastDue])->save();

    expect(fn () => app(ScheduleSubscriptionChange::class)->schedule($billable->refresh(), [
        'addons' => ['register' => 5], 'apply_at' => 'end_of_period',
    ]))->toThrow(\GraystackIT\MollieBilling\Exceptions\PastDueExpansionNotAllowedException::class);

    expect($billable->refresh()->getBillingSubscriptionMeta()['scheduled_change'] ?? null)->toBeNull();
});

it('the preview refuses what update() refuses: more registers while past due, and a quantity out of range', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);
    $preview = app(\GraystackIT\MollieBilling\Services\Billing\PreviewService::class);

    expect(array_column($preview->previewUpdate($billable->refresh(), ['addons' => ['register' => 11]])['errors'], 'type'))
        ->toContain('addon_quantity_out_of_range');

    $billable->forceFill(['subscription_status' => SubscriptionStatus::PastDue])->save();
    expect(array_column($preview->previewUpdate($billable->refresh(), ['addons' => ['register' => 3]])['errors'], 'type'))
        ->toContain('past_due_expansion');
});

it('a gift coupon covers one unit of each addon it names: an order for five is refused, not shrunk to one', function (): void {
    $m = BookingMatrix::boot();
    reviewQuantityCatalog();
    $billable = $m->billable('AT');
    $code = 'GIFT'.strtoupper(bin2hex(random_bytes(3)));
    app(CouponService::class)->accessGrantCoupon($code, 'pro', 'monthly', ['register'], 90);

    // The checkout's coupon field.
    $c = $m->checkout('pro', 'monthly', ['register']);
    $c->set('addon_quantities.register', 5)->set('coupon_input', $code)->call('applyCoupon');
    expect($c->get('applied_coupon'))->toBeNull()
        ->and($c->get('couponError'))->not->toBeNull();

    // The service behind the order, whatever screen calls it.
    expect(fn () => app(\GraystackIT\MollieBilling\Services\Billing\StartSubscriptionCheckout::class)->handle($billable, [
        'plan_code' => 'pro', 'interval' => 'monthly', 'addon_codes' => ['register'],
        'addon_quantities' => ['register' => 5], 'coupon_code' => $code, 'amount_gross' => 0,
    ]))->toThrow(\GraystackIT\MollieBilling\Exceptions\InvalidCouponException::class);

    expect($billable->refresh()->getBillingSubscriptionPlanCode())->toBeNull();
});

it('an upgrade from a free plan refuses a quantity the catalog does not sell', function (): void {
    $m = BookingMatrix::boot();
    reviewQuantityCatalog();
    $billable = $m->billable('AT');
    $code = 'GIFT'.strtoupper(bin2hex(random_bytes(3)));
    $service = app(CouponService::class);
    $coupon = $service->accessGrantCoupon($code, 'pro', 'monthly', [], 400);
    $service->redeem($service->validate($code, $billable->fresh(), []), $billable->fresh(), []);
    expect($billable->refresh()->isLocalBillingSubscription())->toBeTrue();

    expect(fn () => app(\GraystackIT\MollieBilling\Services\Billing\UpgradeLocalToMollie::class)->handle($billable, [
        'plan_code' => 'pro', 'interval' => 'monthly', 'addon_codes' => ['register'],
        'addon_quantities' => ['register' => 50], 'amount_gross' => 80000,
    ]))->toThrow(AddonQuantityOutOfRangeException::class);

    expect($m->lastPayment())->toBeNull();
});

it('the facade reports no capacity without a plan, like the billable does', function (): void {
    BookingMatrix::boot();
    reviewQuantityCatalog();
    config()->set('mollie-billing-plans.capacities', ['registers' => ['name' => 'Registers']]);
    $billable = TestBillable::create(['name' => 'Kassa', 'email' => uniqid('c-').'@x.test']);
    $billable->forceFill([
        'subscription_plan_code' => null,
        'active_addon_codes' => ['register'],
        'subscription_meta' => [AddonQuantities::META_KEY => ['register' => 4]],
    ])->save();

    expect($billable->refresh()->getBillingCapacity('registers'))->toBe(0)
        ->and(\GraystackIT\MollieBilling\Facades\MollieBilling::capacity('registers', $billable))->toBe(0);
});

it('taking an addon away from a stale copy keeps what another process wrote to the meta meanwhile', function (): void {
    BookingMatrix::boot();
    $billable = TestBillable::create(['name' => 'Kassa', 'email' => uniqid('q-').'@x.test']);
    $billable->forceFill([
        'active_addon_codes' => ['register', 'storage'],
        'subscription_meta' => [AddonQuantities::META_KEY => ['register' => 5], 'seat_count' => 2],
    ])->save();

    // Loaded by a request before a webhook wrote its marker.
    $stale = TestBillable::query()->findOrFail($billable->getKey());

    $fresh = TestBillable::query()->findOrFail($billable->getKey());
    $meta = $fresh->getBillingSubscriptionMeta();
    $meta['pending_prorata_change'] = ['charge_payment_id' => 'tr_webhook'];
    $fresh->forceFill(['subscription_meta' => $meta])->save();

    // The stale copy revokes the register — and writes nothing but the addon list.
    $stale->forceFill(['active_addon_codes' => ['storage']])->save();

    $meta = $billable->refresh()->getBillingSubscriptionMeta();
    expect($meta['pending_prorata_change'] ?? null)->toBe(['charge_payment_id' => 'tr_webhook'])
        ->and($meta)->not->toHaveKey(AddonQuantities::META_KEY)
        ->and($stale->getBillingSubscriptionMeta()['pending_prorata_change'] ?? null)->toBe(['charge_payment_id' => 'tr_webhook']);
});

it('the admin list of scheduled changes names the addons with their quantity', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'enterprise', 2, ['register', 'storage']);
    World::change($billable, ['addons' => ['register' => 3, 'storage' => 1]]);
    app(ScheduleSubscriptionChange::class)->schedule($billable->refresh(), [
        'plan_code' => 'pro', 'addons' => ['register' => 5, 'storage' => 1], 'apply_at' => 'end_of_period',
    ]);

    \Livewire\Livewire::test('mollie-billing::admin.scheduled-changes.index')
        ->assertSee('Extra register × 5, Storage');
});

// ── Third review ─────────────────────────────────────────────────────────────────

it('a PATCH retry for five registers is stale once the customer has moved to three', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 2]]);

    // The PATCH to five failed and was queued; this is its payload.
    $billable->refresh();
    $intent = new \GraystackIT\MollieBilling\Services\Billing\PlanChangeIntent(
        billable: $billable,
        currentPlan: 'pro', newPlan: 'pro',
        currentInterval: 'monthly', newInterval: 'monthly',
        currentSeats: $billable->getBillingSeatCount(), newSeats: $billable->getBillingSeatCount(),
        currentAddons: ['register' => 2], newAddons: ['register' => 5],
    );
    $payload = [...$intent->toArray(), 'billable_type' => $billable::class, 'billable_id' => $billable->getKey()];

    // Since then: five, then three — both PATCHed.
    World::change($billable, ['addons' => ['register' => 5]]);
    World::change($billable, ['addons' => ['register' => 3]]);
    $held = World::$heldValue;

    (new \GraystackIT\MollieBilling\Jobs\RetrySubscriptionPatchJob($payload, now()->toIso8601String()))
        ->handle(app(\GraystackIT\MollieBilling\Services\Billing\MollieSubscriptionPatcher::class));

    expect(World::$heldValue)->toBe($held);
});

it('a past-due subscription cannot schedule a cheaper plan with so many more registers that it costs more', function (): void {
    World::boot();
    reviewQuantityCatalog();
    config()->set('mollie-billing-plans.addons.register.quantity.max', 20);
    $billable = World::subscription('none', 'enterprise', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 2]]);
    $billable->refresh()->forceFill(['subscription_status' => SubscriptionStatus::PastDue])->save();

    // Enterprise + 2 registers is 230.00; Pro + 15 registers is 275.00.
    expect(fn () => app(ScheduleSubscriptionChange::class)->schedule($billable->refresh(), [
        'plan_code' => 'pro', 'addons' => ['register' => 15], 'apply_at' => 'end_of_period',
    ]))->toThrow(\GraystackIT\MollieBilling\Exceptions\PastDueExpansionNotAllowedException::class);
});

it('a free-plan customer holding more registers than the catalog now sells can still upgrade with them', function (): void {
    $m = BookingMatrix::boot();
    reviewQuantityCatalog();
    $billable = $m->billable('AT');
    $code = 'GIFT'.strtoupper(bin2hex(random_bytes(3)));
    $service = app(CouponService::class);
    $service->accessGrantCoupon($code, 'pro', 'monthly', ['register'], 400);
    $service->redeem($service->validate($code, $billable->fresh(), []), $billable->fresh(), []);
    $billable->refresh();
    $billable->forceFill(['subscription_meta' => [AddonQuantities::META_KEY => ['register' => 8]] + $billable->getBillingSubscriptionMeta()])->save();
    config()->set('mollie-billing-plans.addons.register.quantity.max', 5);

    app(\GraystackIT\MollieBilling\Services\Billing\UpgradeLocalToMollie::class)->handle($billable->refresh(), [
        'plan_code' => 'pro', 'interval' => 'monthly', 'addon_codes' => ['register'],
        'addon_quantities' => ['register' => 8], 'amount_gross' => 20000,
    ]);

    expect(BookingMatrix::prop($m->lastPayment(), 'metadata')['addon_quantities'] ?? null)->toBe(['register' => 8]);
});

it('a scheduled change that names its addons as a list keeps the registers bought after it was scheduled', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'enterprise', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 2]]);

    app(ScheduleSubscriptionChange::class)->schedule($billable->refresh(), [
        'plan_code' => 'pro', 'addons' => ['register'], 'apply_at' => 'end_of_period',
    ]);

    // The next day the customer buys three more, and pays for them.
    World::change($billable, ['addons' => ['register' => 5]]);

    World::renew($billable);
    app(ScheduleSubscriptionChange::class)->apply($billable->refresh());

    $billable->refresh();
    expect($billable->getBillingSubscriptionPlanCode())->toBe('pro')
        ->and($billable->getBillingAddonQuantity('register'))->toBe(5);
});

function reviewAddonsScreen(TestBillable $billable): \Livewire\Features\SupportTesting\Testable
{
    \GraystackIT\MollieBilling\Facades\MollieBilling::resolveBillableUsing(fn () => TestBillable::query()->find($billable->getKey()));
    \GraystackIT\MollieBilling\Facades\MollieBilling::authUsing(fn (): bool => true);

    return \Livewire\Livewire::test('mollie-billing::addons');
}

it('the quantity dialog opens on the quantity held, also one outside a range narrowed since, and follows it when it moves', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 8]]);
    config()->set('mollie-billing-plans.addons.register.quantity.max', 5);
    $row = fn ($screen): array => collect($screen->viewData('addons'))->firstWhere('code', 'register');

    $screen = reviewAddonsScreen($billable);
    expect($row($screen))->toMatchArray(['heldQuantity' => 8, 'chosenQuantity' => 8, 'quantityDueNowGross' => 0]);

    // Another tab, or a declined charge, moves the held quantity under the open page.
    config()->set('mollie-billing-plans.addons.register.quantity.max', 10);
    World::change($billable, ['addons' => ['register' => 2]]);
    $screen->call('$refresh');

    expect($row($screen))->toMatchArray(['heldQuantity' => 2, 'chosenQuantity' => 2, 'quantityDueNowGross' => 0]);
});

// ── Fourth review ────────────────────────────────────────────────────────────────

it('two registers bought on top of a gifted one are credited in full when given back', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 3]]);

    $code = 'GIFT'.strtoupper(bin2hex(random_bytes(3)));
    $coupon = app(CouponService::class)->accessGrantCoupon($code, 'pro', 'monthly', ['register'], 90);
    app(PlanWaiver::class)->grant($billable->refresh(), $coupon, 'pro', 'monthly', ['register' => 1],
        Carbon::parse(World::PERIOD_START, 'UTC')->addDays(75), null, PlanWaiver::ON_EXPIRY_END);

    // The renewal: Pro and one register free, two registers paid (30.00).
    $renewal = World::renew($billable);
    expect((int) collect($renewal->line_items)->where('kind', 'coupon')->sum('amount_net'))->toBe(-(5000 + 1500));

    // Ten days in, the two bought registers go back: both were paid, so both are
    // credited for the days left — 30.00 × 20/31, not a share of a line the waiver
    // was spread over (6.09).
    test()->travelTo(Carbon::parse((string) $renewal->paid_at ?? now())->addDays(10));
    $report = World::change($billable, ['addons' => ['register' => 1]]);

    expect($report['booked'])->toBe($report['previewed'])
        ->and(World::sum($report['booked']))->toBe(-1929);
});

it('a renewal Mollie prepared for five registers is refunded down after the move to two, also on a new subscription', function (): void {
    $m = BookingMatrix::boot();
    reviewQuantityCatalog();
    $billable = $m->billable('AT');

    $c = $m->checkout('pro', 'monthly', ['register']);
    $c->set('addon_quantities.register', 5)->call('submit');
    $m->settle($m->lastPayment());

    // What Mollie's subscription was created with is what it compares against later.
    expect(BookingMatrix::prop($m->lastSubscription(), 'metadata'))->toMatchArray([
        'addon_codes' => ['register'], 'extra_seats' => 0, 'addon_quantities' => ['register' => 5],
    ]);

    // Moved to two after Mollie prepared the next debit at five.
    $billable->refresh();
    $billable->forceFill(['subscription_meta' => [AddonQuantities::META_KEY => ['register' => 2]] + $billable->getBillingSubscriptionMeta()])->save();

    $renewal = $m->renew($billable);

    expect((int) $renewal->refunded_net)->toBe(3 * 1500);
});

function fourthReviewScreen(TestBillable $billable): \Livewire\Features\SupportTesting\Testable
{
    \GraystackIT\MollieBilling\Facades\MollieBilling::resolveBillableUsing(fn () => $billable::query()->find($billable->getKey()));
    \GraystackIT\MollieBilling\Facades\MollieBilling::authUsing(fn (): bool => true);

    return \Livewire\Livewire::test('mollie-billing::addons');
}

it('another action on the addons page does not turn a held quantity above a narrowed range into a reduction', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 8]]);
    config()->set('mollie-billing-plans.addons.register.quantity.max', 5);
    $row = fn ($screen): array => collect($screen->viewData('addons'))->firstWhere('code', 'register');
    $sent = count(World::$sent);

    $screen = fourthReviewScreen($billable);
    $screen->call('resetQuantity', 'storage');
    expect($row($screen))->toMatchArray(['chosenQuantity' => 8, 'quantityDueNowGross' => 0]);

    $screen->call('applyQuantity', 'register');
    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(8)
        ->and(World::$sent)->toHaveCount($sent);
});

/** A billable whose `enableBillingAddon()` follows the contract: it knows no quantity. */
class ContractOnlyBillable extends TestBillable
{
    protected $table = 'test_billables';

    public function enableBillingAddon(string $addonCode, ?string $couponCode = null, ?array $couponCodes = null, ?int $quantity = null): void
    {
        app(EnableAddon::class)->handle($this, $addonCode, $couponCode, $couponCodes);
    }
}

it('the addons page books the quantity chosen also for a billable that knows only the contract', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2);
    config()->set('mollie-billing.billable_model', ContractOnlyBillable::class);
    $custom = ContractOnlyBillable::query()->findOrFail($billable->getKey());

    $screen = fourthReviewScreen($custom);
    $screen->call('incrementQuantity', 'register')->call('incrementQuantity', 'register');
    $screen->call('enableAddon', 'register');
    World::settle($billable);

    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(3);
});

it('a coupon with a minimum order counts every register chosen in the dialog', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2);
    app(CouponService::class)->create([
        'code' => 'MIN80', 'name' => 'Min 80', 'type' => \GraystackIT\MollieBilling\Enums\CouponType::Recurring,
        'discount_type' => \GraystackIT\MollieBilling\Enums\DiscountType::Percentage, 'discount_value' => 10,
        'discount_periods' => 3, 'minimum_order_amount_net' => 8000,
    ]);

    // Pro 50.00 + three registers 45.00 = 95.00; one register would be 65.00.
    $screen = fourthReviewScreen($billable);
    $screen->call('incrementQuantity', 'register')->call('incrementQuantity', 'register');
    $screen->set('couponInputs.register', 'MIN80')->call('applyCoupon', 'register');

    expect($screen->get('couponErrors')['register'] ?? null)->toBeNull()
        ->and($screen->get('appliedCouponCodes')['register'] ?? [])->toBe(['MIN80']);
});

// ── Fifth review ─────────────────────────────────────────────────────────────────

it('a change scheduled before quantities existed does not cut the registers bought since back to one', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'enterprise', 2, ['register']);

    // Stored the way every release before this one stored it: code => 1, no marker.
    app(ScheduleSubscriptionChange::class)->schedule($billable->refresh(), [
        'plan_code' => 'pro', 'addons' => ['register' => 1], 'apply_at' => 'end_of_period',
    ]);
    $billable->refresh();
    $meta = $billable->getBillingSubscriptionMeta();
    unset($meta['scheduled_change']['addon_quantities_named']);
    $billable->forceFill(['subscription_meta' => $meta])->save();

    World::change($billable, ['addons' => ['register' => 5]]);
    World::renew($billable);
    app(ScheduleSubscriptionChange::class)->apply($billable->refresh());

    $billable->refresh();
    expect($billable->getBillingSubscriptionPlanCode())->toBe('pro')
        ->and($billable->getBillingAddonQuantity('register'))->toBe(5);
});

it('a change scheduled with a quantity named keeps that quantity', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'enterprise', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 5]]);

    app(ScheduleSubscriptionChange::class)->schedule($billable->refresh(), [
        'plan_code' => 'pro', 'addons' => ['register' => 2], 'apply_at' => 'end_of_period',
    ]);
    World::renew($billable);
    app(ScheduleSubscriptionChange::class)->apply($billable->refresh());

    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(2);
});

it('the re-check of a paid plan change (applyPendingPlanChange) does not refuse a range narrowed in between', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);

    $report = World::change($billable, ['plan_code' => 'enterprise', 'addons' => ['register' => 8]], settle: null);
    expect($report['result'])->toHaveKey('addonQuantitiesChanged')
        ->and($report['result']['pendingPaymentConfirmation'])->toBeTrue();

    config()->set('mollie-billing-plans.addons.register.quantity.max', 5);

    // The re-check of the paid change (SingleChargeHandler's path).
    app(\GraystackIT\MollieBilling\Services\Billing\UpdateSubscription::class)->applyPendingPlanChange($billable->refresh());

    $billable->refresh();
    expect($billable->getBillingSubscriptionPlanCode())->toBe('enterprise')
        ->and($billable->getBillingAddonQuantity('register'))->toBe(8);
});

it('the checkout keeps a quantity chosen with the stepper across a reload', function (): void {
    $m = BookingMatrix::boot();
    reviewQuantityCatalog();
    $m->billable('AT');

    $m->checkout('pro')
        ->call('incrementAddonQuantity', 'register')
        ->call('incrementAddonQuantity', 'register');

    $reloaded = \Livewire\Livewire::test('mollie-billing::checkout');
    expect($reloaded->get('addon_codes'))->toBe(['register'])
        ->and($reloaded->instance()->addonQuantity('register'))->toBe(3);
});

// ── CodeRabbit ───────────────────────────────────────────────────────────────────

/** Pro with register × 3 and storage, given with Pro, one register and the storage. */
function twoAddonGift(): \GraystackIT\MollieBilling\Testing\TestBillable
{
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register', 'storage']);
    World::change($billable, ['addons' => ['register' => 3, 'storage' => 1]]);

    $code = 'GIFT'.strtoupper(bin2hex(random_bytes(3)));
    $coupon = app(CouponService::class)->accessGrantCoupon($code, 'pro', 'monthly', ['register', 'storage'], 90);
    app(PlanWaiver::class)->grant($billable->refresh(), $coupon, 'pro', 'monthly', ['register' => 1, 'storage' => 1],
        Carbon::parse(World::PERIOD_START, 'UTC')->addDays(75), null, PlanWaiver::ON_EXPIRY_END);

    return $billable->refresh();
}

it('a waiver over two gifted addons takes no more off the first than its gifted unit', function (): void {
    $billable = twoAddonGift();

    $renewal = World::renew($billable);
    expect((int) collect($renewal->line_items)->where('kind', 'coupon')->sum('amount_net'))->toBe(-(5000 + 1500 + 900));

    // The storage was given: giving it back credits nothing. Placed in order without a
    // limit, the waiver ran out on the bought registers and called the storage paid.
    test()->travelTo(Carbon::parse((string) $renewal->paid_at)->addDays(10));
    $report = World::change($billable, ['addons' => ['register' => 3]]);

    expect($report['booked'])->toBe($report['previewed'])
        ->and(World::sum($report['booked']))->toBe(0);
});

it('a unit the waiver covers only in part keeps its paid part creditable', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);

    $code = 'GIFT'.strtoupper(bin2hex(random_bytes(3)));
    $coupon = app(CouponService::class)->accessGrantCoupon($code, 'pro', 'monthly', ['register'], 90);
    app(PlanWaiver::class)->grant($billable->refresh(), $coupon, 'pro', 'monthly', ['register' => 1],
        Carbon::parse(World::PERIOD_START, 'UTC')->addDays(75), null, PlanWaiver::ON_EXPIRY_END);

    // A waiver worth the plan and two thirds of the register: 5.00 of it is paid.
    $billable->refresh();
    $meta = $billable->getBillingSubscriptionMeta();
    $meta['active_recurring_coupon']['base_amount_net'] = 6000;
    $billable->forceFill(['subscription_meta' => $meta])->save();

    $renewal = World::renew($billable);
    expect((int) collect($renewal->line_items)->where('kind', 'coupon')->sum('amount_net'))->toBe(-6000);

    test()->travelTo(Carbon::parse((string) $renewal->paid_at)->addDays(10));
    $report = World::change($billable->refresh(), ['addons' => []]);

    expect($report['booked'])->toBe($report['previewed'])
        ->and(World::sum($report['booked']))->toBeLessThan(0);
});

it('more units of a gifted addon need an interval that sells it', function (): void {
    $m = BookingMatrix::boot();
    reviewQuantityCatalog();
    $billable = $m->billable('AT');
    $service = app(CouponService::class);
    $code = 'GIFT-'.strtoupper(bin2hex(random_bytes(3)));
    $coupon = $service->accessGrantCoupon($code, 'pro', 'monthly', ['register'], 400);
    $service->validate($code, $billable->fresh(), []);
    $service->redeem($coupon, $billable->fresh(), []);

    config()->set('mollie-billing-plans.addons.register.intervals', ['yearly' => ['price_net' => 15000]]);

    expect(fn () => app(\GraystackIT\MollieBilling\Services\Billing\UpgradeLocalToMollie::class)
        ->handleKeepingGrant($billable->fresh(), ['register' => 3], 2))
        ->toThrow(\GraystackIT\MollieBilling\Exceptions\IntervalNotOfferedException::class);
    expect($m->lastPayment())->toBeNull();
});

it('the addons page does not book a choice made against a quantity that has moved since', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 2]]);

    $screen = fourthReviewScreen($billable)->call('incrementQuantity', 'register');
    expect($screen->get('quantities')['register'] ?? null)->toBe(3);

    // Another tab books five.
    World::change($billable->refresh(), ['addons' => ['register' => 5]]);

    $screen->call('applyQuantity', 'register');
    expect($billable->refresh()->getBillingAddonQuantity('register'))->toBe(5)
        // The stepper starts again from what is booked now.
        ->and($screen->get('quantities'))->toBe(['register' => 5]);
});

it('billing:check-config refuses an addon code that is a number', function (): void {
    BookingMatrix::boot();
    config()->set('mollie-billing-plans.addons.0', config('mollie-billing-plans.addons.storage'));

    $this->artisan('billing:check-config')
        ->expectsOutputToContain('an addon code must not be a number')
        ->assertFailed();
});

it('a checkout draft keeps a quantity above ten thousand', function (): void {
    BookingMatrix::boot();
    $draft = \GraystackIT\MollieBilling\Support\CheckoutDraft::class;
    expect($draft::enabled())->toBeTrue();
    $draft::write('k', ['addon_quantities' => ['register' => 25000]], 's', 'v');
    expect($draft::read('k')['addon_quantities'] ?? null)->toBe(['register' => 25000]);
});

it('a paid plan change is carried out through the webhook although the range was narrowed while its charge settled', function (): void {
    World::boot();
    reviewQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);

    World::change($billable, ['plan_code' => 'enterprise', 'addons' => ['register' => 8]], settle: null);
    config()->set('mollie-billing-plans.addons.register.quantity.max', 5);
    World::settle($billable);

    $billable->refresh();
    expect($billable->getBillingSubscriptionPlanCode())->toBe('enterprise')
        ->and($billable->getBillingAddonQuantity('register'))->toBe(8);
});
