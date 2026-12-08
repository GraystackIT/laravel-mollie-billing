<?php

declare(strict_types=1);

use Carbon\Carbon;
use GraystackIT\MollieBilling\Enums\SubscriptionSource;
use GraystackIT\MollieBilling\Events\RenewalUndercollected;
use GraystackIT\MollieBilling\Exceptions\AddonQuantityOutOfRangeException;
use GraystackIT\MollieBilling\Services\Billing\CouponService;
use GraystackIT\MollieBilling\Services\Billing\PlanWaiver;
use GraystackIT\MollieBilling\Services\Billing\StartGrantExtrasPurchase;
use GraystackIT\MollieBilling\Services\Billing\UpgradeLocalToMollie;
use GraystackIT\MollieBilling\Support\AddonQuantities;
use GraystackIT\MollieBilling\Testing\TestBillable;
use GraystackIT\MollieBilling\Tests\Support\BookingMatrix;
use GraystackIT\MollieBilling\Tests\Support\ChangeMatrixWorld as World;
use Illuminate\Support\Facades\Event;

/*
 * Quantities where an addon used to be read as "on or off": the extras a gifted tenant
 * buys, what a plan waiver may take off, and a renewal Mollie created before the
 * quantity moved.
 */

afterEach(fn () => Carbon::setTestNow());

/** An addon sold by the unit, allowed on every plan of the world that is booted. */
function giftQuantityCatalog(): void
{
    foreach (array_keys((array) config('mollie-billing-plans.plans')) as $plan) {
        config()->set("mollie-billing-plans.plans.{$plan}.allowed_addons", array_values(array_unique([
            ...(array) config("mollie-billing-plans.plans.{$plan}.allowed_addons", []), 'register',
        ])));
    }

    config()->set('mollie-billing-plans.addons.register', [
        'name' => 'Extra register',
        'feature_keys' => [],
        'quantity' => ['min' => 1, 'max' => 10],
        'grants_capacity' => ['registers' => 1],
        'intervals' => ['monthly' => ['price_net' => 1500], 'yearly' => ['price_net' => 15000]],
    ]);
}

/** A tenant given Pro, optionally with addons included in the gift. */
function giftQuantityTenant(BookingMatrix $m, array $grantedAddons = []): TestBillable
{
    $billable = $m->billable('AT');
    $service = app(CouponService::class);
    $code = 'GIFT-'.strtoupper(bin2hex(random_bytes(3)));
    $coupon = $service->accessGrantCoupon($code, 'pro', 'monthly', $grantedAddons, 400);
    $service->validate($code, $billable->fresh(), []);
    $service->redeem($coupon, $billable->fresh(), []);

    return $billable->fresh();
}

// ── A gifted tenant buys units ───────────────────────────────────────────────────

it('a gifted tenant buys three registers: all three are charged, booked and renewed, the plan stays free', function (): void {
    $m = BookingMatrix::boot();
    giftQuantityCatalog();
    $billable = giftQuantityTenant($m);

    expect(app(StartGrantExtrasPurchase::class)->needsPayment($billable, ['register' => 3], 2))->toBeTrue();

    $result = app(UpgradeLocalToMollie::class)->handleKeepingGrant($billable, ['register' => 3], 2);
    expect($result['amount_net'])->toBe(4500);

    $payment = $m->lastPayment();
    expect(BookingMatrix::prop($payment, 'metadata')['addon_quantities'] ?? null)->toBe(['register' => 3]);

    $invoice = $m->settle($payment);
    $line = collect($invoice->line_items)->firstWhere('code', 'register');
    expect((int) $line['quantity'])->toBe(3)
        ->and((int) $invoice->amount_net)->toBe(4500);

    $billable->refresh();
    expect($billable->subscription_source)->toBe(SubscriptionSource::Mollie)
        ->and($billable->getBillingAddonQuantity('register'))->toBe(3)
        ->and($m->subscriptionMinor())->toBe($result['amount_gross']);

    $renewal = $m->renew($billable, 'monthly', 'AT');
    expect((int) $renewal->amount_net)->toBe(4500)
        ->and((int) collect($renewal->line_items)->where('kind', 'coupon')->sum('amount_net'))->toBe(-2950);

    $m->assertNoMismatch();
});

it('a gift that includes one register: the two bought on top are paid, the gifted one stays free', function (): void {
    $m = BookingMatrix::boot();
    giftQuantityCatalog();
    $billable = giftQuantityTenant($m, ['register']);
    expect($billable->getBillingAddonQuantity('register'))->toBe(1);

    // Raising the quantity of a gifted addon is a purchase; keeping it is not.
    $purchase = app(StartGrantExtrasPurchase::class);
    expect($purchase->needsPayment($billable, ['register' => 3], 2))->toBeTrue()
        ->and($purchase->needsPayment($billable, ['register'], 2))->toBeFalse();

    $result = app(UpgradeLocalToMollie::class)->handleKeepingGrant($billable, ['register' => 3], 2);
    expect($result['amount_net'])->toBe(3000);

    $invoice = $m->settle($m->lastPayment());
    expect((int) $invoice->amount_net)->toBe(3000)
        ->and((int) collect($invoice->line_items)->where('kind', 'coupon')->sum('amount_net'))->toBe(-(2950 + 1500));

    $billable->refresh();
    $marker = app(PlanWaiver::class)->marker($billable);
    expect($billable->getBillingAddonQuantity('register'))->toBe(3)
        ->and(PlanWaiver::grantedAddons($marker))->toBe(['register' => 1]);

    $renewal = $m->renew($billable, 'monthly', 'AT');
    expect((int) $renewal->amount_net)->toBe(3000);

    $m->assertNoMismatch();
});

it('a gifted tenant cannot buy more units than the catalog sells', function (): void {
    $m = BookingMatrix::boot();
    giftQuantityCatalog();
    $billable = giftQuantityTenant($m);

    expect(fn () => app(UpgradeLocalToMollie::class)->handleKeepingGrant($billable, ['register' => 11], 2))
        ->toThrow(AddonQuantityOutOfRangeException::class);
    expect($m->lastPayment())->toBeNull();
});

// ── The waiver's ceiling ─────────────────────────────────────────────────────────

it('a waiver covers a granted addon at the granted quantity, not at every unit bought since', function (): void {
    BookingMatrix::boot();
    giftQuantityCatalog();

    $billable = TestBillable::create(['name' => 'Kassa', 'email' => uniqid('w-').'@x.test', 'billing_country' => 'AT']);
    $billable->forceFill([
        'subscription_source' => SubscriptionSource::Mollie,
        'subscription_status' => \GraystackIT\MollieBilling\Enums\SubscriptionStatus::Active,
        'subscription_plan_code' => 'pro',
        'subscription_interval' => 'monthly',
        'active_addon_codes' => ['register'],
        'subscription_meta' => [AddonQuantities::META_KEY => ['register' => 3], 'seat_count' => 2],
    ])->save();
    $billable->refresh();

    // Given with Pro and one register: 29.50 + 15.00.
    $marker = ['kind' => PlanWaiver::KIND, 'base_amount_net' => 4450, 'addon_codes' => ['register']];
    $waiver = app(PlanWaiver::class);

    expect($waiver->ceiling($billable, $marker))->toBe(4450)
        // On the cheaper Team plan the waiver shrinks with the plan line; the two
        // registers bought on top must not fill the room that leaves.
        ->and($waiver->ceiling($billable, $marker, 'team', 'monthly'))->toBe(1950 + 1500)
        // A gift of two registers (given at 29.50 + 30.00) covers two.
        ->and($waiver->ceiling($billable, ['base_amount_net' => 5950, 'addon_quantities' => ['register' => 2]] + $marker, 'team', 'monthly'))->toBe(1950 + 3000);
});

// ── A renewal Mollie prepared before the quantity moved ──────────────────────────

it('a renewal created for one register and collected after the move to three: the two missing are charged', function (): void {
    World::boot();
    giftQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);

    // Mollie prepared the renewal now, at one register.
    [$value, $metadata] = [World::$heldValue, World::$heldMetadata];

    World::change($billable, ['addons' => ['register' => 3]]);
    [World::$heldValue, World::$heldMetadata] = [$value, $metadata];

    Event::fake([RenewalUndercollected::class]);
    World::renew($billable);

    Event::assertDispatched(RenewalUndercollected::class, fn (RenewalUndercollected $e): bool => $e->reason === RenewalUndercollected::REASON_RENEWAL_CREATED_BEFORE_CHANGE
        && $e->shortfallNet === 3000);
});

it('a renewal created for three registers and collected after the move to one: the two given back are refunded', function (): void {
    World::boot();
    giftQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 3]]);

    [$value, $metadata] = [World::$heldValue, World::$heldMetadata];
    expect($metadata['addon_quantities'] ?? null)->toBe(['register' => 3]);

    World::change($billable, ['addons' => ['register' => 1]]);
    [World::$heldValue, World::$heldMetadata] = [$value, $metadata];

    $refundsBefore = collect(World::$refunds)->flatten(1)->count();
    $renewal = World::renew($billable);

    expect(collect(World::$refunds)->flatten(1)->count())->toBeGreaterThan($refundsBefore)
        ->and($renewal->refresh()->remainingRefundableNet())->toBeLessThan((int) $renewal->amount_net);
});

// ── Resubscribe ──────────────────────────────────────────────────────────────────

it('withdrawing a cancellation keeps every register: the new Mollie subscription bills all three', function (): void {
    World::boot();
    giftQuantityCatalog();
    $billable = World::subscription('none', 'pro', 2, ['register']);
    World::change($billable, ['addons' => ['register' => 3]]);
    $held = World::$heldValue;

    app(\GraystackIT\MollieBilling\Services\Billing\CancelSubscription::class)->handle($billable->refresh());
    app(\GraystackIT\MollieBilling\Services\Billing\ResubscribeSubscription::class)->handle($billable->refresh());

    $billable->refresh();
    expect($billable->getBillingAddonQuantity('register'))->toBe(3)
        ->and(World::$heldValue)->toBe($held)
        ->and(World::$heldMetadata['addon_quantities'] ?? null)->toBe(['register' => 3]);
});
