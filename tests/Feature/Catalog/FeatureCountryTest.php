<?php

declare(strict_types=1);

use GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface;
use GraystackIT\MollieBilling\Facades\MollieBilling;
use GraystackIT\MollieBilling\Http\Middleware\RequirePlanFeature;
use GraystackIT\MollieBilling\Support\FeatureCountries;
use GraystackIT\MollieBilling\Testing\TestBillable;
use GraystackIT\MollieBilling\Tests\Support\BookingMatrix;
use GraystackIT\MollieBilling\Tests\Support\ChangeMatrixWorld as World;
use Illuminate\Http\Request;
use Livewire\Livewire;

/*
 * Features unlocked in certain countries only (`countries` on the feature): the billing country of
 * the moment decides at the gate, and no card promises a feature that would stay locked.
 */

function featureCountryCustomer(?string $country): TestBillable
{
    World::boot();
    config()->set('mollie-billing-plans.features', [
        'api' => ['name' => 'API'],
        'fiscal' => ['name' => 'Fiscal export', 'countries' => ['AT']],
        'register' => ['name' => 'Register', 'countries' => ['AT']],
    ]);
    config()->set('mollie-billing-plans.plans.pro.feature_keys', ['api', 'fiscal']);
    config()->set('mollie-billing-plans.addons.sso.feature_keys', ['register']);
    $billable = World::subscription('none', 'pro', 2, ['sso']);
    $billable->forceFill(['billing_country' => $country])->save();
    MollieBilling::resolveBillableUsing(fn () => TestBillable::query()->find($billable->getKey()));
    MollieBilling::authUsing(fn (): bool => true);

    return $billable->fresh();
}

it('unlocks a restricted feature of the plan or an addon only in its countries', function (?string $country, array $features): void {
    expect(MollieBilling::features()->resolveFeatures(featureCountryCustomer($country)))->toBe($features);
})->with([
    'listed' => ['AT', ['api', 'fiscal', 'register']],
    'not listed' => ['DE', ['api']],
    'no country known' => [null, ['api']],
]);

it('follows the customer to another country', function (): void {
    $billable = featureCountryCustomer('AT');
    expect($billable->hasPlanFeature('fiscal'))->toBeTrue();

    $billable->forceFill(['billing_country' => 'DE'])->save();
    expect($billable->hasPlanFeature('fiscal'))->toBeFalse()
        ->and($billable->hasPlanFeature('api'))->toBeTrue();
});

it('unlocks everything with a catalog that knows no countries', function (): void {
    expect(FeatureCountries::unlocked(Mockery::mock(SubscriptionCatalogInterface::class), ['a', 'b'], null))->toBe(['a', 'b']);
});

it('blames the country, not the plan, when the plan includes the feature', function (): void {
    featureCountryCustomer('DE');
    $answer = function (string ...$features): array {
        $request = Request::create('/x', server: ['HTTP_ACCEPT' => 'application/json']);
        $response = app(RequirePlanFeature::class)->handle($request, fn () => response()->json(['message' => 'in']), ...$features);

        return [$response->getStatusCode(), $response->getData(true)['message']];
    };

    expect($answer('fiscal'))->toBe([403, __('billing::portal.feature_not_in_country')])
        ->and($answer('unknown'))->toBe([403, __('billing::portal.upgrade_required')])
        ->and($answer('fiscal', 'api'))->toBe([200, 'in']);
});

it('leaves it off the addon card and the checkout plan card elsewhere', function (): void {
    $features = fn (): array => collect(Livewire::test('mollie-billing::addons')->viewData('addons'))->firstWhere('code', 'sso')['features'];

    featureCountryCustomer('DE');
    expect($features())->toBe([]);
    featureCountryCustomer('AT');
    expect($features())->toBe(['register']);

    BookingMatrix::boot();
    config()->set('mollie-billing-plans.features.fiscal', ['name' => 'Fiscal export', 'countries' => ['AT']]);
    config()->set('mollie-billing-plans.plans.pro.feature_keys', ['fiscal']);
    MollieBilling::resolveBillableUsing(fn () => null);

    $c = Livewire::test('mollie-billing::checkout')->set('billing_country', 'AT');
    expect(array_column($c->instance()->planFeatures('pro'), 'key'))->toBe(['fiscal']);
    $c->set('billing_country', 'DE');
    expect($c->instance()->planFeatures('pro'))->toBe([]);
});
