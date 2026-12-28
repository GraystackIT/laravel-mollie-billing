<?php

declare(strict_types=1);

use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;
use GraystackIT\MollieBilling\Enums\SubscriptionSource;
use GraystackIT\MollieBilling\Enums\SubscriptionStatus;
use GraystackIT\MollieBilling\Exceptions\PlanNotSoldInCountryException;
use GraystackIT\MollieBilling\Facades\MollieBilling;
use GraystackIT\MollieBilling\Services\Billing\PreviewService;
use GraystackIT\MollieBilling\Services\Billing\ScheduleSubscriptionChange;
use GraystackIT\MollieBilling\Services\Billing\StartSubscriptionCheckout;
use GraystackIT\MollieBilling\Services\Billing\SubscriptionUpdateRequest;
use GraystackIT\MollieBilling\Services\Billing\UpdateSubscription;
use GraystackIT\MollieBilling\Services\Billing\UpgradeLocalToMollie;
use GraystackIT\MollieBilling\Support\ExceptionMessage;
use GraystackIT\MollieBilling\Support\PlanCountries;
use GraystackIT\MollieBilling\Testing\TestBillable;
use GraystackIT\MollieBilling\Tests\Support\BookingMatrix;
use GraystackIT\MollieBilling\Tests\Support\ChangeMatrixWorld as World;
use Livewire\Livewire;

/*
 * Plans sold in certain countries only (`countries` in the catalog): refused at every seam that
 * moves a customer onto one, not offered on any screen — and never taken from who is on it.
 */

function restrictPlan(string $plan, array $countries = ['AT']): void
{
    config()->set("mollie-billing-plans.plans.{$plan}.countries", $countries);
}

function planCountryCustomer(string $country, string $plan = 'pro'): TestBillable
{
    World::boot();
    World::$country = $country;

    return World::subscription('none', $plan, 2, []);
}

it('sells a plan everywhere unless it names countries', function (mixed $countries, ?string $country, bool $sold): void {
    config()->set('mollie-billing-plans.plans.x', ['name' => 'X', 'countries' => $countries]);

    expect(PlanCountries::sells(app(SubscriptionCatalogInterface::class), 'x', $country))->toBe($sold);
})->with([
    'null' => [null, 'DE', true],
    'empty list, no country known' => [[], null, true],
    'listed' => [['AT', 'DE'], 'DE', true],
    'not listed' => [['AT'], 'DE', false],
    'no country known' => [['AT'], null, false],
    'malformed entry' => [[null], 'DE', false],
]);

it('sells everywhere with a catalog that knows no countries', function (): void {
    expect(PlanCountries::of(Mockery::mock(SubscriptionCatalogInterface::class), 'pro'))->toBe([]);
});

it('refuses a change onto it, now, scheduled and in the preview', function (): void {
    $billable = planCountryCustomer('DE');
    restrictPlan('enterprise');
    $payload = ['plan_code' => 'enterprise'];

    expect(fn () => World::change($billable, $payload))->toThrow(PlanNotSoldInCountryException::class);
    expect(fn () => app(UpdateSubscription::class)->update($billable->fresh(), new SubscriptionUpdateRequest(planCode: 'enterprise', allowHiddenPlan: true)))
        ->toThrow(PlanNotSoldInCountryException::class);
    expect(fn () => app(ScheduleSubscriptionChange::class)->schedule($billable->fresh(), SubscriptionUpdateRequest::from($payload)))
        ->toThrow(PlanNotSoldInCountryException::class);

    $errors = app(PreviewService::class)->previewUpdate($billable->fresh(), $payload)['errors'];
    expect(collect($errors)->firstWhere('type', 'plan_not_sold_in_country')['message'] ?? null)
        ->toBe('The plan Enterprise is not available in Germany.')
        ->and($billable->fresh()->getBillingSubscriptionPlanCode())->toBe('pro');
});

it('changes onto it inside its countries', function (): void {
    $billable = planCountryCustomer('AT');
    restrictPlan('enterprise');
    World::change($billable, ['plan_code' => 'enterprise']);

    expect($billable->fresh()->getBillingSubscriptionPlanCode())->toBe('enterprise');
});

it('applies a paid change although the customer moved while the charge settled', function (Closure $settle): void {
    $billable = planCountryCustomer('AT');
    restrictPlan('enterprise');
    World::change($billable, ['plan_code' => 'enterprise'], null);
    expect($billable->fresh()->getBillingSubscriptionPlanCode())->toBe('pro');

    $billable->fresh()->forceFill(['billing_country' => 'DE'])->save();
    $settle($billable->fresh());

    expect($billable->fresh()->getBillingSubscriptionPlanCode())->toBe('enterprise');
})->with([
    'through the webhook' => [fn (TestBillable $billable) => World::settle($billable)],
    // The legacy path, and the one that validates the change a second time.
    'through the re-validation' => [fn (TestBillable $billable) => app(UpdateSubscription::class)->applyPendingPlanChange($billable)],
]);

it('leaves a customer on it alone, and lets them change seats, addons and interval', function (): void {
    $billable = planCountryCustomer('DE');
    restrictPlan('pro');

    World::change($billable, ['seats' => 4, 'addons' => ['storage']]);
    World::change($billable->fresh(), ['interval' => 'yearly']);
    expect($billable->fresh())->getBillingSubscriptionInterval()->toBe('yearly')
        ->getActiveBillingAddonCodes()->toBe(['storage']);

    // Left, it is not sold to them again.
    World::change($billable->fresh(), ['plan_code' => 'enterprise']);
    expect(fn () => World::change($billable->fresh(), ['plan_code' => 'pro']))->toThrow(PlanNotSoldInCountryException::class);
});

it('lists it on the plan-change page only where it is sold, or held', function (): void {
    $plans = function (TestBillable $billable): array {
        MollieBilling::resolveBillableUsing(fn () => TestBillable::query()->find($billable->getKey()));
        MollieBilling::authUsing(fn (): bool => true);

        return Livewire::test('mollie-billing::plan-change')->instance()->selectablePlans();
    };

    $german = planCountryCustomer('DE');
    restrictPlan('enterprise');
    expect($plans($german))->toContain('pro')->not->toContain('enterprise');

    restrictPlan('pro');
    expect($plans($german))->toContain('pro');

    $austrian = planCountryCustomer('AT');
    restrictPlan('enterprise');
    expect($plans($austrian))->toContain('enterprise');
});

it('follows the country chosen in the checkout', function (): void {
    BookingMatrix::boot();
    restrictPlan('pro');
    MollieBilling::resolveBillableUsing(fn () => null);

    $c = Livewire::test('mollie-billing::checkout')->set('billing_country', 'AT')->set('plan_code', 'pro');
    expect($c->get('plan_code'))->toBe('pro');

    $c->set('billing_country', 'DE');
    expect($c->instance()->plans())->not->toHaveKey('pro')->and($c->get('plan_code'))->not->toBe('pro');
});

it('selects the plan the link names once its country is chosen', function (): void {
    BookingMatrix::boot();
    restrictPlan('pro', ['FR']);
    MollieBilling::resolveBillableUsing(fn () => null);

    $c = Livewire::withQueryParams(['plan' => 'pro'])->test('mollie-billing::checkout')->set('billing_country', 'DE');
    expect($c->get('plan_code'))->not->toBe('pro');

    $c->set('billing_country', 'FR');
    expect($c->get('plan_code'))->toBe('pro');
});

it('takes the plan the link names over the one it had to select for the country guessed before', function (): void {
    BookingMatrix::boot();
    foreach (array_keys(config('mollie-billing-plans.plans')) as $code) {
        restrictPlan($code, match ($code) { 'pro' => ['FR'], 'team' => ['DE', 'FR'], default => ['AT'] });
    }
    MollieBilling::resolveBillableUsing(fn () => null);

    $open = fn () => Livewire::withQueryParams(['plan' => 'pro'])->test('mollie-billing::checkout')->set('billing_country', 'DE');

    $c = $open();
    expect($c->get('plan_code'))->toBe('team');
    expect($c->set('billing_country', 'FR')->get('plan_code'))->toBe('pro');

    // What the customer picked themselves stays, wherever the link's plan is sold.
    $c->set('plan_code', 'team')->set('billing_country', 'DE')->set('billing_country', 'FR');
    expect($c->get('plan_code'))->toBe('team');
});

it('selects the only plan sold in the country', function (): void {
    BookingMatrix::boot();
    foreach (array_keys(config('mollie-billing-plans.plans')) as $code) {
        restrictPlan($code, $code === 'pro' ? ['AT', 'DE'] : ['AT']);
    }
    MollieBilling::resolveBillableUsing(fn () => null);

    $c = Livewire::test('mollie-billing::checkout')->set('billing_country', 'DE');
    expect($c->get('plan_code'))->toBe('pro');

    $c->set('billing_country', 'FR');
    expect($c->instance()->plans())->toBe([])->and($c->get('plan_code'))->toBe('');
});

it('refuses a checkout for it, from the screen and from the service, before any payment exists', function (): void {
    $m = BookingMatrix::boot();
    restrictPlan('pro');
    $billable = $m->billable('DE');

    $m->checkout('pro')->call('submit')->assertHasErrors('plan_code');

    $order = ['plan_code' => 'pro', 'interval' => 'monthly', 'addon_codes' => [], 'extra_seats' => 0, 'coupon_code' => null, 'amount_gross' => 5000];
    expect(fn () => app(StartSubscriptionCheckout::class)->handle($billable->fresh(), $order))->toThrow(PlanNotSoldInCountryException::class)
        ->and($m->lastPayment())->toBeNull();

    $m->billable('AT');
    $m->checkout('pro')->call('submit')->assertHasNoErrors();
    expect($m->lastPayment())->not->toBeNull();
});

it('refuses the upgrade from a free plan onto it, but not on the plan already held', function (): void {
    $m = BookingMatrix::boot();
    restrictPlan('pro');
    $local = fn (string $plan): TestBillable => $m->billable('DE', [
        'subscription_source' => SubscriptionSource::Local,
        'subscription_status' => SubscriptionStatus::Active,
        'subscription_plan_code' => $plan,
        'subscription_interval' => 'monthly',
        'subscription_period_starts_at' => now()->subDay(),
    ]);
    $order = ['plan_code' => 'pro', 'interval' => 'monthly', 'amount_gross' => 5000];

    expect(fn () => app(UpgradeLocalToMollie::class)->handle($local('free'), $order))->toThrow(PlanNotSoldInCountryException::class)
        ->and($m->lastPayment())->toBeNull();

    app(UpgradeLocalToMollie::class)->handle($local('pro'), $order);
    expect($m->lastPayment())->not->toBeNull();
});

it('names the plan and the country, or asks for the address', function (): void {
    app()->setLocale('de');

    expect(ExceptionMessage::for(new PlanNotSoldInCountryException('pro', 'DE', 'Pro')))->toBe('Der Tarif Pro ist in Deutschland nicht verfügbar.')
        ->and(ExceptionMessage::for(new PlanNotSoldInCountryException('pro', null)))->toContain('Rechnungsadresse');
});

it('checks the countries in billing:check-config', function (array $config, ?string $needle, int $exit): void {
    config()->set('mollie-billing.billable_model', TestBillable::class);
    config()->set('mollie-billing.billable_key_type', 'int');
    World::boot();
    config()->set('mollie-billing-plans.features', ['f' => ['name' => 'F']]);
    config()->set('mollie-billing-plans.products', []);
    foreach ($config as $key => $value) {
        config()->set('mollie-billing-plans.'.$key, $value);
    }

    $run = $this->artisan('billing:check-config');
    $needle === null ? $run->doesntExpectOutputToContain('countries') : $run->expectsOutputToContain($needle);
    $run->assertExitCode($exit);
})->with([
    'valid' => [['plans.pro.countries' => ['AT'], 'features.f.countries' => ['AT']], null, 0],
    'plan, a string' => [['plans.pro.countries' => 'AT'], 'plans.pro.countries must be a list', 1],
    'plan, a country nobody can choose' => [['plans.pro.countries' => ['US']], 'plans.pro.countries lists [US]', 0],
    'feature, lower case' => [['features.f.countries' => ['at']], 'features.f.countries entries must be uppercase', 1],
    'a country without any plan' => [[
        'plans.free.countries' => ['AT'], 'plans.starter.countries' => ['AT'], 'plans.pro.countries' => ['AT'], 'plans.enterprise.countries' => ['AT'],
    ], 'no visible plan is sold in [', 0],
]);
