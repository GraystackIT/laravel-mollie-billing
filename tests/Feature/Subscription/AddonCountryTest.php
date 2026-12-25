<?php

declare(strict_types=1);

use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;
use GraystackIT\MollieBilling\Enums\SubscriptionSource;
use GraystackIT\MollieBilling\Enums\SubscriptionStatus;
use GraystackIT\MollieBilling\Exceptions\AddonNotSoldInCountryException;
use GraystackIT\MollieBilling\Facades\MollieBilling;
use GraystackIT\MollieBilling\Services\Billing\PreviewService;
use GraystackIT\MollieBilling\Services\Billing\ScheduleSubscriptionChange;
use GraystackIT\MollieBilling\Services\Billing\SetAddonQuantity;
use GraystackIT\MollieBilling\Services\Billing\StartSubscriptionCheckout;
use GraystackIT\MollieBilling\Services\Billing\SubscriptionUpdateRequest;
use GraystackIT\MollieBilling\Services\Billing\UpgradeLocalToMollie;
use GraystackIT\MollieBilling\Support\AddonCountries;
use GraystackIT\MollieBilling\Support\ExceptionMessage;
use GraystackIT\MollieBilling\Testing\TestBillable;
use GraystackIT\MollieBilling\Tests\Support\BookingMatrix;
use GraystackIT\MollieBilling\Tests\Support\ChangeMatrixWorld as World;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Addons sold in certain countries only (`countries` in the catalog): refused at every seam that
 * books one, not offered on any screen — and never taken away from a customer who holds one.
 */

function countryScreen(string $screen, TestBillable $billable, array $params = []): Testable
{
    MollieBilling::resolveBillableUsing(fn () => TestBillable::query()->find($billable->getKey()) ?? $billable);
    MollieBilling::authUsing(fn (): bool => true);

    return Livewire::test('mollie-billing::'.$screen, $params);
}

/** The pro customer of the change world, established in $country. */
function countryCustomer(string $country, array $addons = []): TestBillable
{
    World::boot();
    World::$country = $country;
    $billable = World::subscription('none', 'pro', 2, $addons);
    config()->set('mollie-billing-plans.addons.sso.countries', ['AT']);

    return $billable;
}

it('sells an addon everywhere unless it names countries', function (mixed $countries, ?string $country, bool $sold): void {
    config()->set('mollie-billing-plans.addons.x', ['name' => 'X', ...($countries === 'missing' ? [] : ['countries' => $countries])]);

    expect(AddonCountries::sells(app(SubscriptionCatalogInterface::class), 'x', $country))->toBe($sold);
})->with([
    'no key' => ['missing', 'DE', true],
    'null' => [null, 'DE', true],
    'empty list' => [[], 'DE', true],
    'empty list, no country known' => [[], null, true],
    'listed' => [['AT', 'DE'], 'DE', true],
    'listed, lower case' => [['at'], 'AT', true],
    'Greece by either code' => [['GR'], 'EL', true],
    'not listed' => [['AT'], 'DE', false],
    'no country known' => [['AT'], null, false],
    'blank country' => [['AT'], '', false],
    // A list nobody can match must not turn into "everywhere".
    'malformed entry' => [[null], 'DE', false],
]);

it('sells everywhere with a catalog that knows no countries', function (): void {
    expect(AddonCountries::of(Mockery::mock(SubscriptionCatalogInterface::class), 'sso'))->toBe([]);
});

it('refuses an addon added outside its countries', function (): void {
    $german = countryCustomer('DE');

    expect(fn () => $german->enableBillingAddon('sso'))->toThrow(AddonNotSoldInCountryException::class)
        ->and($german->fresh()->getActiveBillingAddonCodes())->toBe([]);
});

it('books it inside its countries', function (): void {
    $austrian = countryCustomer('AT');
    World::change($austrian, ['addons' => ['sso']]);

    expect($austrian->fresh()->getActiveBillingAddonCodes())->toBe(['sso']);
});

it('refuses it as part of a plan change, scheduled or now, and in the preview', function (): void {
    $billable = countryCustomer('DE');
    $payload = ['plan_code' => 'enterprise', 'addons' => ['sso']];

    expect(fn () => World::change($billable, $payload))->toThrow(AddonNotSoldInCountryException::class);
    expect(fn () => app(ScheduleSubscriptionChange::class)->schedule($billable->fresh(), SubscriptionUpdateRequest::from($payload)))
        ->toThrow(AddonNotSoldInCountryException::class);

    $errors = app(PreviewService::class)->previewUpdate($billable->fresh(), SubscriptionUpdateRequest::from($payload))['errors'];
    expect(collect($errors)->firstWhere('type', 'addon_not_sold_in_country')['message'] ?? null)
        ->toBe('The add-on SSO is not available in Germany.');
});

it('leaves a held addon alone when the customer is no longer in its countries', function (): void {
    $billable = countryCustomer('DE', ['sso']);

    // Through a plan change, another addon, and switched off — but not back on.
    World::change($billable, ['plan_code' => 'enterprise']);
    expect($billable->fresh()->getActiveBillingAddonCodes())->toBe(['sso']);

    World::change($billable->fresh(), ['addons' => ['sso', 'storage']]);
    expect($billable->fresh()->getActiveBillingAddonCodes())->toEqualCanonicalizing(['sso', 'storage']);

    World::change($billable->fresh(), ['addons' => ['storage']]);
    expect($billable->fresh()->getActiveBillingAddonCodes())->toBe(['storage'])
        ->and(fn () => $billable->fresh()->enableBillingAddon('sso'))->toThrow(AddonNotSoldInCountryException::class);
});

it('sells no further units of a held addon outside its countries, but takes units back', function (): void {
    World::boot();
    config()->set('mollie-billing-plans.addons.sso.quantity', ['min' => 1, 'max' => 10]);
    World::$country = 'DE';
    $billable = World::subscription('none', 'pro', 2, ['sso']);
    World::change($billable, ['addons' => ['sso' => 3]]);
    config()->set('mollie-billing-plans.addons.sso.countries', ['AT']);

    expect(fn () => app(SetAddonQuantity::class)->handle($billable->fresh(), 'sso', 4))->toThrow(AddonNotSoldInCountryException::class);

    // The stepper and the admin's form end at what is held.
    $row = collect(countryScreen('addons', $billable)->call('incrementQuantity', 'sso')->viewData('addons'))->firstWhere('code', 'sso');
    expect($row)->toMatchArray(['maxQuantity' => 3, 'chosenQuantity' => 3]);
    expect(countryScreen('admin.billables.subscription-tab', $billable, ['billableId' => $billable->getKey()])->instance()->quantifiableAddons())
        ->toBe([['code' => 'sso', 'name' => 'SSO', 'held' => 3, 'min' => 1, 'max' => 3]]);

    app(SetAddonQuantity::class)->handle($billable->fresh(), 'sso', 2);
    expect($billable->fresh()->getBillingAddonQuantity('sso'))->toBe(2);
});

it('does not list it on the addons page, and says why when it is asked for anyway', function (): void {
    $billable = countryCustomer('DE');
    $page = countryScreen('addons', $billable);

    expect(collect($page->viewData('addons'))->pluck('code')->all())->not->toContain('sso')->toContain('storage');

    $page->call('enableAddon', 'sso');
    expect($billable->fresh()->getActiveBillingAddonCodes())->toBe([]);

    $held = countryCustomer('DE', ['sso']);
    expect(collect(countryScreen('addons', $held)->viewData('addons'))->pluck('code')->all())->toContain('sso');

    $austrian = countryCustomer('AT');
    expect(collect(countryScreen('addons', $austrian)->viewData('addons'))->pluck('code')->all())->toContain('sso');
});

it('offers it in the checkout by the billing country chosen there, and drops it when that changes', function (): void {
    BookingMatrix::boot();
    config()->set('mollie-billing-plans.addons.sso.countries', ['AT']);
    MollieBilling::resolveBillableUsing(fn () => null);

    $c = Livewire::test('mollie-billing::checkout')->set('billing_country', 'AT')->set('plan_code', 'pro')->set('addon_codes', ['sso']);
    expect($c->instance()->plans()['pro']['allowed_addons'])->toContain('sso')
        ->and($c->get('addon_codes'))->toBe(['sso']);

    $c->set('billing_country', 'DE');
    expect($c->instance()->plans()['pro']['allowed_addons'])->not->toContain('sso')
        ->and($c->get('addon_codes'))->toBe([]);
});

it('refuses a checkout for it, from the screen and from the service, before any payment exists', function (): void {
    $m = BookingMatrix::boot();
    config()->set('mollie-billing-plans.addons.sso.countries', ['AT']);
    $billable = $m->billable('DE');

    $m->checkout('pro')->set('addon_codes', ['sso'])->call('submit')->assertHasErrors('addon_codes.0');

    $order = ['plan_code' => 'pro', 'interval' => 'monthly', 'addon_codes' => ['sso'], 'extra_seats' => 0, 'coupon_code' => null, 'amount_gross' => 5000];
    expect(fn () => app(StartSubscriptionCheckout::class)->handle($billable->fresh(), $order))->toThrow(AddonNotSoldInCountryException::class)
        ->and($m->lastPayment())->toBeNull();

    $m->billable('AT');
    $m->checkout('pro')->set('addon_codes', ['sso'])->call('submit')->assertHasNoErrors();
    expect($m->lastPayment())->not->toBeNull();
});

it('refuses it on the way from a free or a gifted plan', function (): void {
    $m = BookingMatrix::boot();
    config()->set('mollie-billing-plans.addons.sso.countries', ['AT']);
    $billable = $m->billable('DE', [
        'subscription_source' => SubscriptionSource::Local,
        'subscription_status' => SubscriptionStatus::Active,
        'subscription_plan_code' => 'pro',
        'subscription_interval' => 'monthly',
        'subscription_period_starts_at' => now()->subDay(),
        'subscription_ends_at' => now()->addMonths(3),
    ]);

    expect(fn () => app(UpgradeLocalToMollie::class)->handleKeepingGrant($billable, ['sso'], 2))->toThrow(AddonNotSoldInCountryException::class);
    expect(fn () => app(UpgradeLocalToMollie::class)->handle($billable, ['plan_code' => 'pro', 'interval' => 'monthly', 'addon_codes' => ['sso'], 'amount_gross' => 5000]))
        ->toThrow(AddonNotSoldInCountryException::class);
    expect($m->lastPayment())->toBeNull();
});

it('names the addon and the country, or asks for the address', function (): void {
    app()->setLocale('de');

    expect(ExceptionMessage::for(new AddonNotSoldInCountryException('sso', 'DE', 'SSO')))->toBe('Das Add-on SSO ist in Deutschland nicht verfügbar.')
        ->and(ExceptionMessage::for(new AddonNotSoldInCountryException('sso', null)))->toContain('Rechnungsadresse');
});

it('checks the countries in billing:check-config', function (mixed $countries, ?string $needle, int $exit): void {
    config()->set('mollie-billing.billable_model', TestBillable::class);
    config()->set('mollie-billing.billable_key_type', 'int');
    World::boot();
    config()->set('mollie-billing-plans.features', []);
    config()->set('mollie-billing-plans.products', []);
    config()->set('mollie-billing-plans.addons.sso.countries', $countries);

    $run = $this->artisan('billing:check-config');
    $needle === null ? $run->doesntExpectOutputToContain('addons.sso.countries') : $run->expectsOutputToContain($needle);
    $run->assertExitCode($exit);
})->with([
    'valid' => [['AT', 'DE'], null, 0],
    'everywhere' => [[], null, 0],
    'a string' => ['AT', 'addons.sso.countries must be a list', 1],
    'lower case' => [['at'], 'addons.sso.countries entries must be uppercase', 1],
    'a country nobody can choose' => [['US'], 'addons.sso.countries lists [US]', 0],
]);
