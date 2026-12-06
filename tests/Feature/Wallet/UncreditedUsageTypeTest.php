<?php

declare(strict_types=1);

use GraystackIT\MollieBilling\Enums\SubscriptionInterval;
use GraystackIT\MollieBilling\Enums\SubscriptionSource;
use GraystackIT\MollieBilling\Enums\SubscriptionStatus;
use GraystackIT\MollieBilling\MollieBilling;
use GraystackIT\MollieBilling\Services\Wallet\WalletUsageService;
use GraystackIT\MollieBilling\Support\BillingTime;
use GraystackIT\MollieBilling\Testing\TestBillable;
use Livewire\Livewire;

/**
 * A usage type the plan lists but the billable holds no wallet for.
 *
 * That is the state of every running subscription the day a usage type is added to its plan:
 * the wallet is created by the first credit — the next renewal — or by the first debit. Until
 * then nothing has been used and nothing has been credited. The meters read the missing wallet
 * as a balance of zero and measured the whole quota as consumed: 5,000 e-mails "used", in red,
 * for a customer who had not sent one.
 */
beforeEach(function (): void {
    config()->set('mollie-billing-plans.plans.free.intervals.monthly.included_usages', ['Tokens' => 100, 'Emails' => 5000]);
});

function uncreditedUsageBillable(): TestBillable
{
    $billable = new TestBillable;
    $billable->forceFill([
        'name' => 'Uncredited Co',
        'email' => uniqid('uncredited-').'@x.test',
        'billing_country' => 'DE',
        'subscription_source' => SubscriptionSource::Local,
        'subscription_status' => SubscriptionStatus::Active,
        'subscription_plan_code' => 'free',
        'subscription_interval' => SubscriptionInterval::Monthly,
        'subscription_period_starts_at' => BillingTime::nowUtc()->subDays(5),
    ])->save();

    app(WalletUsageService::class)->credit($billable, 'Tokens', 100, 'subscription_activation');

    return $billable->refresh();
}

it('reports nothing used for a usage type that was never credited', function (): void {
    $billable = uncreditedUsageBillable();

    expect($billable->getWallet('Emails'))->toBeNull()
        ->and($billable->usedBillingQuota('Emails'))->toBe(0)
        // Nothing credited either: the gate keeps answering from the books.
        ->and($billable->remainingBillingQuota('Emails'))->toBe(0);
});

it('shows a never-credited usage type as awaiting its credit, not as used up', function (): void {
    $billable = uncreditedUsageBillable();
    MollieBilling::resolveBillableUsing(fn () => $billable);
    MollieBilling::authUsing(fn (): bool => true);

    $meter = fn (string $type): array => Livewire::test('mollie-billing::components.usage-meter', ['type' => $type])->instance()->data();

    $emails = $meter('Emails');

    expect($emails['credited'])->toBeFalse()
        ->and($emails['included'])->toBe(5000)
        ->and($emails['planUsed'])->toBe(0)
        ->and($emails['remainingIncluded'])->toBe(0)
        ->and($emails['overage'])->toBe(0)
        ->and($emails['usedPercent'])->toBe(0)
        ->and($emails['isWarning'])->toBeFalse()
        ->and($emails['isDanger'])->toBeFalse()
        ->and((float) $emails['planUsedWidth'])->toBe(0.0)
        ->and($meter('Tokens')['credited'])->toBeTrue();
});

it('hands the credited state to the meters of the dashboard and the usage page', function (): void {
    $billable = uncreditedUsageBillable();
    MollieBilling::resolveBillableUsing(fn () => $billable);
    MollieBilling::authUsing(fn (): bool => true);

    $dashboard = collect(Livewire::test('mollie-billing::dashboard')->instance()->dashboardData($billable)['usageTypes'])->keyBy('type');
    $usagePage = collect(Livewire::test('mollie-billing::usage-history')->instance()->with()['meters'])->keyBy('type');

    expect($dashboard['Emails']['credited'])->toBeFalse()
        ->and($dashboard['Tokens']['credited'])->toBeTrue()
        ->and($usagePage['Emails']['credited'])->toBeFalse()
        ->and($usagePage['Tokens']['credited'])->toBeTrue();
});
