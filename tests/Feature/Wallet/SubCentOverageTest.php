<?php

declare(strict_types=1);

use GraystackIT\MollieBilling\Enums\RefundReasonCode;
use GraystackIT\MollieBilling\Enums\SubscriptionInterval;
use GraystackIT\MollieBilling\Enums\SubscriptionSource;
use GraystackIT\MollieBilling\Enums\SubscriptionStatus;
use GraystackIT\MollieBilling\Exceptions\UsageLimitExceededException;
use GraystackIT\MollieBilling\Facades\MollieBilling;
use GraystackIT\MollieBilling\Http\Controllers\MollieWebhookController;
use GraystackIT\MollieBilling\Models\BillingInvoice;
use GraystackIT\MollieBilling\Services\Billing\EInvoiceService;
use GraystackIT\MollieBilling\Services\Billing\InvoiceService;
use GraystackIT\MollieBilling\Services\Billing\PreviewService;
use GraystackIT\MollieBilling\Services\Billing\RefundInvoiceService;
use GraystackIT\MollieBilling\Services\Wallet\ChargeUsageOverageDirectly;
use GraystackIT\MollieBilling\Services\Wallet\UsageOverageChargeOutcome;
use GraystackIT\MollieBilling\Services\Wallet\WalletPlanChangeAdjuster;
use GraystackIT\MollieBilling\Services\Wallet\WalletUsageService;
use GraystackIT\MollieBilling\Services\Webhook\WebhookSupport;
use GraystackIT\MollieBilling\Support\UsagePrice;
use GraystackIT\MollieBilling\Testing\TestBillable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Laravel\Facades\Mollie;

/*
 * Overage priced below one cent per unit, and the amount from which overage is charged.
 *
 * 10 ct per 100,000 tokens = 0.0001 ct each. `(int) 0.0001` is 0, which used to make such a
 * price a hard cap. And with prices this small an overage is easily worth a cent, so a
 * minimum decides from which amount a payment and an invoice are worth making.
 */
beforeEach(function (): void {
    Notification::fake();
    Storage::fake('local');
    config()->set('mollie-billing.invoices.disk', 'local');
    config()->set('mollie-billing.billable_model', TestBillable::class);
    config()->set('mollie-billing-plans.usage_types', ['Tokens' => ['rollover' => false], 'SMS' => ['rollover' => false]]);

    $plan = fn (string $name, int $tier, int $price, int $tokens, mixed $tokenPrice): array => [
        'name' => $name, 'tier' => $tier, 'included_seats' => 1, 'feature_keys' => [], 'allowed_addons' => [],
        'intervals' => ['monthly' => [
            'base_price_net' => $price, 'seat_price_net' => null,
            'included_usages' => ['Tokens' => $tokens, 'SMS' => 50],
            'usage_overage_prices' => ['Tokens' => $tokenPrice, 'SMS' => 15],
        ]],
    ];

    config()->set('mollie-billing-plans.plans', [
        'big' => $plan('Big', 2, 2900, 1_000_000, ['price' => 10, 'per' => 100_000]),
        'small' => $plan('Small', 1, 990, 1_000, ['price' => 3, 'per' => 1_000]),
        'capped' => $plan('Capped', 1, 990, 1_000, false),
    ]);

    $this->payments = [];
    Mollie::shouldReceive('setIdempotencyKey')->withAnyArgs()->andReturnSelf();
    $this->mollieRefuses = false;
    $this->mollieIsDown = false;
    Mollie::shouldReceive('send')->andReturnUsing(function (object $request): object {
        if ($this->mollieIsDown) {
            throw new RuntimeException('Mollie is down');
        }

        if ($this->mollieRefuses) {
            throw GraystackIT\MollieBilling\Tests\Support\MollieApiExceptionFactory::withStatus(422, 'refused');
        }

        if ($request instanceof CreatePaymentRequest) {
            $this->payments[] = $request;
        }

        return (object) ['id' => 'tr_overage_'.count($this->payments), 'status' => 'open'];
    });
});

function subCentBillable(string $plan = 'big', int $tokens = 0, array $attributes = []): TestBillable
{
    /** @var TestBillable $billable */
    $billable = TestBillable::create(['name' => 'Token GmbH', 'email' => uniqid('tokens-').'@x.test']);
    $billable->forceFill([
        'billing_country' => 'DE',
        'mollie_customer_id' => 'cst_tokens',
        'mollie_mandate_id' => 'mdt_tokens',
        'allows_billing_overage' => true,
        'subscription_source' => SubscriptionSource::Mollie,
        'subscription_status' => SubscriptionStatus::Active,
        'subscription_plan_code' => $plan,
        'subscription_interval' => SubscriptionInterval::Monthly,
        'subscription_period_starts_at' => now()->subHour(),
        'subscription_meta' => ['seat_count' => 1, 'mollie_subscription_id' => 'sub_tokens'],
        ...$attributes,
    ])->save();

    $wallet = $billable->refresh()->createWallet(['name' => 'Tokens', 'slug' => 'Tokens']);

    if ($tokens < 0) {
        $wallet->forceWithdraw(abs($tokens), ['type' => 'Tokens', 'reason' => 'usage']);
    } elseif ($tokens > 0) {
        $wallet->deposit($tokens, ['type' => 'Tokens']);
    }

    return $billable->refresh();
}

function tokenBalance(TestBillable $billable): int
{
    return (int) $billable->refresh()->getWallet('Tokens')->refresh()->balanceInt;
}

/** Deliver the paid webhook of the overage payment that is in the slot. */
function settleSubCentOverage(TestBillable $billable, object $payment, string $id = 'tr_overage_1'): BillingInvoice
{
    app(MollieWebhookController::class)->replayDelivery((object) [
        'id' => $id,
        'status' => 'paid',
        'amount' => (object) ['value' => $payment->payload()->all()['amount']->value, 'currency' => 'EUR'],
        'paidAt' => now()->toIso8601String(),
        'countryCode' => 'DE',
        'metadata' => $payment->payload()->all()['metadata'],
    ], $billable->refresh());

    return BillingInvoice::query()->where('mollie_payment_id', $id)->firstOrFail();
}

it('rounds a price per quantity once, on the total', function (int $quantity, int $expected): void {
    expect((new UsagePrice(10, 100_000))->total($quantity))->toBe($expected);
})->with([
    'nothing' => [0, 0],
    'below half a cent' => [4_999, 0],
    'half a cent' => [5_000, 1],
    'one cent' => [10_000, 1],
    '1,234,567 tokens' => [1_234_567, 123],
    'ten billion' => [10_000_000_000, 1_000_000],
]);

it('lets usage run past the quota at a price below a cent, and still stops where overage is off', function (): void {
    $billable = subCentBillable('big', 10);
    app(WalletUsageService::class)->debit($billable, 'Tokens', 500);

    expect(tokenBalance($billable))->toBe(-490)
        ->and($billable->hasBillingQuotaLeft('Tokens'))->toBeTrue();

    $capped = subCentBillable('capped', 10);

    expect($capped->hasBillingQuotaLeft('Tokens'))->toBeTrue()
        ->and($capped->canChargeBillingOverage('Tokens'))->toBeFalse()
        ->and(fn () => app(WalletUsageService::class)->debit($capped, 'Tokens', 500))
        ->toThrow(UsageLimitExceededException::class);
});

it('charges it, invoices it with quantity and price, and clears the wallet', function (): void {
    app()->setLocale('de');
    $billable = subCentBillable('big', -1_234_567);

    app(ChargeUsageOverageDirectly::class)->handle($billable);

    // 123 net + 19 % = 146 gross.
    expect($this->payments)->toHaveCount(1)
        ->and($this->payments[0]->payload()->all()['amount']->value)->toBe('1.46');

    $invoice = settleSubCentOverage($billable, $this->payments[0]);
    $line = $invoice->line_items[0];

    expect($invoice->amount_net)->toBe(123)
        ->and($invoice->amount_gross)->toBe(146)
        ->and($line['quantity'])->toBe(1_234_567)
        ->and($line['unit_price_net'])->toBe(10)
        ->and($line['unit_price_per'])->toBe(100_000)
        ->and(tokenBalance($billable))->toBe(0);

    // The document: one unit at the total, the arithmetic in words.
    $pdf = (new ReflectionMethod(InvoiceService::class, 'buildPdfInvoice'))
        ->invoke(app(InvoiceService::class), $invoice, $billable);
    $item = $pdf->items[0];

    expect($item->quantity)->toBe(1)
        ->and($item->unit_price->getMinorAmount()->toInt())->toBe(123)
        ->and($item->description)->toContain('1.234.567× €0,10 / 100.000');

    $eLine = (new ReflectionMethod(EInvoiceService::class, 'lines'))
        ->invoke(app(EInvoiceService::class), $invoice, 1)[0];

    expect($eLine['quantity'] * $eLine['unit_price'])->toBe(123)
        ->and($eLine['description'])->toContain('1.234.567× €0,10 / 100.000');
});

it('states a single unit at its share, not at the price of the whole quantity', function (): void {
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.usage_overage_prices.Tokens', ['price' => 500, 'per' => 2]);
    $billable = subCentBillable('big', -1);

    app(ChargeUsageOverageDirectly::class)->handle($billable);
    $invoice = settleSubCentOverage($billable, $this->payments[0]);

    $pdf = (new ReflectionMethod(InvoiceService::class, 'buildPdfInvoice'))
        ->invoke(app(InvoiceService::class), $invoice, $billable);

    expect($invoice->amount_net)->toBe(250)
        ->and($pdf->items[0]->unit_price->getMinorAmount()->toInt())->toBe(250);
});

it('refunds units in parts that add up to exactly what was charged', function (): void {
    $this->app->bind(RefundInvoiceService::class, fn ($app): RefundInvoiceService => new class ($app->make(InvoiceService::class), $app->make(WalletUsageService::class)) extends RefundInvoiceService
    {
        protected function callMollieRefund(string $paymentId, int $grossCents, string $description, string $currency): ?string
        {
            return 'rf_'.uniqid();
        }
    });

    $billable = subCentBillable('big', -30_000);
    app(ChargeUsageOverageDirectly::class)->handle($billable);
    $invoice = settleSubCentOverage($billable, $this->payments[0]);

    expect($invoice->amount_net)->toBe(3);

    // 0.75 + 0.75 + 1.5 ct: rounded each on its own that is 1 + 1 + 2 = 4 of the 3 paid.
    $refunded = [];
    foreach ([7_500, 7_500, 15_000] as $units) {
        $refunded[] = abs((int) app(RefundInvoiceService::class)
            ->refundOverageUnits($invoice->refresh(), 'Tokens', $units, RefundReasonCode::Goodwill)->amount_net);
    }

    expect(array_sum($refunded))->toBe(3)
        ->and($invoice->refresh()->refunded_net)->toBe(3)
        ->and(tokenBalance($billable))->toBe(30_000);
});

it('charges nothing below the minimum and everything from it', function (int $tokens, bool $charged): void {
    config()->set('mollie-billing.minimum_overage_charge_net', '500');
    $billable = subCentBillable('big', $tokens);

    $result = app(ChargeUsageOverageDirectly::class)->handle($billable);

    expect($result->outcome)->toBe($charged ? UsageOverageChargeOutcome::Charged : UsageOverageChargeOutcome::BelowMinimum)
        ->and($this->payments)->toHaveCount($charged ? 1 : 0)
        ->and(tokenBalance($billable))->toBe($tokens)
        ->and(isset($billable->getBillingSubscriptionMeta()['usage_overage_status']))->toBe($charged)
        ->and($billable->getBillingSubscriptionStatus())->toBe(SubscriptionStatus::Active);
})->with([
    '4.99' => [-4_990_000, false],
    '5.00' => [-5_000_000, true],
]);

it('counts all usage types together towards the minimum', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', -4_000_000); // 4.00
    $billable->createWallet(['name' => 'SMS', 'slug' => 'SMS'])->forceWithdraw(10, ['type' => 'SMS']); // 1.50

    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());

    // 400 + 19 % and 150 + 19 %, per line: 476 + 179.
    expect($this->payments)->toHaveCount(1)
        ->and($this->payments[0]->payload()->all()['amount']->value)->toBe('6.55');
});

it('carries what stayed below the minimum into the next period instead of giving it away', function (int $quota, int $expected): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.included_usages.Tokens', $quota);
    $billable = subCentBillable('big', -3_000_000); // 3.00

    $support = app(WebhookSupport::class);
    $support->collectOutstandingOverage($billable);
    $support->creditPeriodQuota($billable, 'big', 'monthly', 'subscription_renewal');

    expect($this->payments)->toBe([])
        ->and(tokenBalance($billable))->toBe($expected);

    // Pay-per-use: the next period's 3.00 joins it, and 6.00 is charged.
    if ($quota === 0) {
        app(WalletUsageService::class)->debit($billable, 'Tokens', 3_000_000);
        $support->collectOutstandingOverage($billable);

        expect($this->payments)->toHaveCount(1)
            ->and($this->payments[0]->payload()->all()['amount']->value)->toBe('7.14');
    }
})->with([
    'paid out of the next quota' => [10_000_000, 7_000_000],
    'without a quota it adds up' => [0, -3_000_000],
]);

it('still collects a standing debt that is below the minimum', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', 0, ['subscription_meta' => [
        'seat_count' => 1,
        'mollie_subscription_id' => 'sub_tokens',
        'usage_overage_status' => ChargeUsageOverageDirectly::STATUS_FAILED,
        ChargeUsageOverageDirectly::META_KEY => [
            'payment_id' => 'tr_failed',
            'failed_at' => now()->subDays(30)->toIso8601String(),
            'created_at' => now()->subDays(31)->toIso8601String(),
            'amount_net' => 200, 'amount_gross' => 238,
            'line_items' => [[
                'kind' => 'overage', 'code' => 'Tokens', 'type' => 'Tokens', 'label' => 'Tokens',
                'quantity' => 2_000_000, 'unit_price_net' => 10, 'unit_price_per' => 100_000, 'total_net' => 200,
                'settles_wallet' => false,
            ]],
        ],
    ]]);

    app(ChargeUsageOverageDirectly::class)->handle($billable);

    expect($this->payments)->toHaveCount(1)
        ->and($this->payments[0]->payload()->all()['amount']->value)->toBe('2.38');
});

it('keeps the old plan\'s price per quantity on excess a plan change did not charge', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', -2_001_000); // 1h into the period: nearly all of it is excess

    app(WalletPlanChangeAdjuster::class)->adjust(
        $billable, 'big', 'monthly', 'small', 'monthly', now()->subHour(), now()->addMonth(),
    );

    $wallet = $billable->refresh()->getWallet('Tokens');
    $deferred = WalletUsageService::getDeferredOverage($wallet);

    expect($this->payments)->toBe([])
        ->and((int) $wallet->balanceInt)->toBeLessThan(-2_000_000)
        ->and($deferred)->toHaveCount(1)
        ->and($deferred[0]['unit_price_net'])->toBe(10)
        ->and($deferred[0]['unit_price_per'])->toBe(100_000);

    // Charged later at the price it was used at, not Small's thirty times higher one…
    config()->set('mollie-billing.minimum_overage_charge_net', 0);
    $billable->forceFill(['subscription_plan_code' => 'small'])->save();
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());

    $line = $billable->refresh()->getBillingSubscriptionMeta()[ChargeUsageOverageDirectly::META_KEY]['line_items'][0];
    expect($line['total_net'])->toBe((new UsagePrice(10, 100_000))->total($deferred[0]['quantity']));

    // …and settled, the record goes with the debt: what was used while the payment was on
    // its way is Small's and must not take over Big's price.
    $billable->refresh()->getWallet('Tokens')->forceWithdraw(500, ['type' => 'Tokens', 'reason' => 'usage']);
    settleSubCentOverage($billable, $this->payments[0]);
    expect(tokenBalance($billable))->toBe(-500)
        ->and(((array) $billable->refresh()->getWallet('Tokens')->refresh()->meta)[WalletUsageService::DEFERRED_OVERAGE_META_KEY] ?? [])->toBe([]);
});

it('quotes the price per quantity in the plan-change preview, and does not add what is below the minimum to the amount due', function (): void {
    app()->setLocale('de');
    $billable = subCentBillable('big', -2_001_000);
    MollieBilling::resolveBillableUsing(fn () => TestBillable::query()->find($billable->getKey()));
    MollieBilling::authUsing(fn (): bool => true);

    $preview = app(PreviewService::class)->previewPlanChange($billable, 'small', 'monthly');

    expect($preview['usageOverageBelowMinimum'])->toBeFalse()
        ->and($preview['usageChanges']['Tokens']['overage_unit_price_per'])->toBe(100_000)
        ->and($preview['usageChanges']['Tokens']['overage_total_net'])->toBeGreaterThan(200)->toBeLessThan(400)
        ->and($preview['usageOverageChargeNet'])->toBe($preview['usageChanges']['Tokens']['overage_total_net']);

    $note = 'Dieser Mehrverbrauch ist zu gering für eine eigene Abbuchung';
    Livewire::test('mollie-billing::plan-change')
        ->assertSee('100.000 Tokens')
        ->call('previewFor', 'small')
        ->assertDontSee($note);

    config()->set('mollie-billing.minimum_overage_charge_net', 500);

    expect(app(PreviewService::class)->previewPlanChange($billable, 'small', 'monthly')['usageOverageBelowMinimum'])->toBeTrue();

    Livewire::test('mollie-billing::plan-change')->call('previewFor', 'small')->assertSee($note);
});

it('shows the price with its quantity in the checkout', function (string $locale, string $expected): void {
    app()->setLocale($locale);
    $billable = subCentBillable('big', 0, [
        'subscription_status' => SubscriptionStatus::New, 'subscription_source' => SubscriptionSource::None,
        'subscription_plan_code' => null, 'subscription_interval' => null, 'mollie_mandate_id' => null,
    ]);
    MollieBilling::resolveBillableUsing(fn () => TestBillable::query()->find($billable->getKey()));
    MollieBilling::authUsing(fn (): bool => true);

    $usages = Livewire::test('mollie-billing::checkout')->instance()->planUsages('big', 'monthly');

    expect($usages['Tokens']['overage_price'])->toBe(10)
        ->and($usages['Tokens']['overage_unit'])->toBe($expected)
        ->and($usages['SMS'])->not->toHaveKey('overage_unit');
})->with([['de', '100.000 Tokens'], ['en', '100,000 Tokens']]);

it('answers a reader that only knows whole cents per unit with a price that is never too high', function (): void {
    $catalog = app(\GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface::class);

    expect($catalog->usageOveragePrice('big', 'monthly', 'tokens'))->toBe(0)
        ->and($catalog->usageOveragePrice('big', 'monthly', 'SMS'))->toBe(15)
        ->and($catalog->usageOveragePrice('capped', 'monthly', 'Tokens'))->toBeNull()
        ->and(UsagePrice::of($catalog, 'big', 'monthly', 'tokens'))->toEqual(new UsagePrice(10, 100_000))
        ->and(UsagePrice::of($catalog, 'capped', 'monthly', 'Tokens'))->toBeNull();
});

it('checks the configured prices and the minimum', function (mixed $price, mixed $minimum, ?string $error): void {
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.usage_overage_prices.Tokens', $price);
    config()->set('mollie-billing.minimum_overage_charge_net', $minimum);

    Artisan::call('billing:check-config');
    $output = preg_replace('/\s+/', ' ', Artisan::output());

    $error === null
        ? expect($output)->not->toContain('usage_overage_prices.Tokens')->not->toContain('minimum_overage_charge_net')
        : expect($output)->toContain($error);
})->with([
    'valid' => [['price' => 10, 'per' => 100_000], '500', null],
    'a float' => [0.0001, 0, 'stated for a quantity'],
    'per missing' => [['price' => 10], 0, 'must state `price`'],
    'per zero' => [['price' => 10, 'per' => 0], 0, 'must state `price`'],
    'minimum in euros' => [15, '5,00', 'minimum_overage_charge_net'],
]);

it('names one unit in the singular next to a price, and a quantity in the plural', function (string $locale): void {
    app()->setLocale($locale);
    config()->set('mollie-billing-plans.plans.small.intervals.monthly.usage_overage_prices.Tokens', 10);
    $billable = subCentBillable('big');
    MollieBilling::resolveBillableUsing(fn () => TestBillable::query()->find($billable->getKey()));
    MollieBilling::authUsing(fn (): bool => true);

    $html = Livewire::test('mollie-billing::plan-change')->html();

    expect($html)->toMatch('~/Token\s*<~')->toMatch('~/100[.,]000 Tokens\s*<~')->toMatch('~/SMS\s*<~')
        ->not->toMatch('~/Tokens\s*<~')
        ->and(UsagePrice::unitLabel('tokens', 'Tokens'))->toBe('Token');
})->with(['de', 'en']);

it('tells the customer from which amount overage is debited, and what is open towards it', function (string $screen): void {
    app()->setLocale('de');
    $billable = subCentBillable('big', -3_000_000); // 3.00
    MollieBilling::resolveBillableUsing(fn () => TestBillable::query()->find($billable->getKey()));
    MollieBilling::authUsing(fn (): bool => true);
    $rule = 'Mehrverbrauch buchen wir erst ab €5,00 netto ab.';
    $seen = fn () => Livewire::test('mollie-billing::'.$screen);

    // No minimum, nothing to say.
    $seen()->assertDontSee('Mehrverbrauch buchen wir erst ab');

    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $seen()->assertSee($rule)
        ->assertSee('mit deinem nächsten Kontingent verrechnet')
        ->assertSee('Derzeit offen: €3,00 netto.')
        ->assertDontSee('mit der nächsten Abrechnung abgebucht');

    // Reached: it will be debited.
    $billable->getWallet('Tokens')->forceWithdraw(3_000_000, ['type' => 'Tokens', 'reason' => 'usage']);
    $seen()->assertSee('Derzeit offen: €6,00 netto. Der Betrag wird mit der nächsten Abrechnung abgebucht.');

    // On its way: the units are still on the wallet, but they are no longer open.
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());
    $seen()->assertSee($rule)->assertDontSee('Derzeit offen');
})->with(['dashboard', 'usage-history']);

it('names the minimum without a next allowance once the subscription is ending, and not where overage is off', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $service = app(ChargeUsageOverageDirectly::class);

    config()->set('mollie-billing-plans.plans.capped.intervals.monthly.usage_overage_prices.SMS', false);

    expect($service->minimumForCustomer(subCentBillable('big', -3_000_000)))
        ->toBe(['minimum' => 500, 'open' => 300, 'ending' => false])
        ->and($service->minimumForCustomer(subCentBillable('capped')))->toBeNull()
        ->and($service->minimumForCustomer(subCentBillable('big', 0, ['subscription_status' => SubscriptionStatus::PastDue])))->toBeNull()
        ->and($service->minimumForCustomer(subCentBillable('big', 0, [
            'subscription_status' => SubscriptionStatus::Cancelled, 'subscription_ends_at' => now()->addDays(10),
        ])))->toBe(['minimum' => 500, 'open' => 0, 'ending' => true]);
});

/** The lines of the overage charge in the slot. */
function chargedOverageLines(TestBillable $billable): array
{
    return $billable->refresh()->getBillingSubscriptionMeta()[ChargeUsageOverageDirectly::META_KEY]['line_items'] ?? [];
}

it('keeps the hard cap of an app that switches overage off with a price of 0 on its model', function (): void {
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.usage_overage_prices.Tokens', 10);
    $billable = subCentBillable('big', 5);

    $exempt = new class extends TestBillable
    {
        protected $table = 'test_billables';

        public function billingOveragePrice(string $type): ?int
        {
            return 0;
        }
    };
    $exempt = $exempt->newQuery()->findOrFail($billable->getKey());

    expect(UsagePrice::forBillable($billable, 'Tokens')?->price)->toBe(10)
        ->and(UsagePrice::forBillable($exempt, 'Tokens'))->toBeNull();

    // A price per quantity answers 0 per unit as well, and is one.
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.usage_overage_prices.Tokens', ['price' => 10, 'per' => 100_000]);
    expect(UsagePrice::forBillable($billable, 'Tokens')?->per)->toBe(100_000);
});

it('charges what was held back at the price and for the period it was used in', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $january = now()->subDays(20)->startOfSecond();
    $billable = subCentBillable('big', -3_000_000, ['subscription_period_starts_at' => $january]); // 3.00
    $januaryEnd = $billable->nextBillingDate()->toIso8601String();

    app(ChargeUsageOverageDirectly::class)->handle($billable);
    // Asked again before the period ends, with a little more used: recorded once, not twice.
    $billable->refresh()->getWallet('Tokens')->forceWithdraw(1_000_000, ['type' => 'Tokens', 'reason' => 'usage']);
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());

    // The renewal brings another plan, thirty times as expensive.
    $february = $billable->refresh()->nextBillingDate();
    $billable->forceFill(['subscription_plan_code' => 'small', 'subscription_period_starts_at' => $february])->save();
    $billable->refresh()->getWallet('Tokens')->forceWithdraw(100_000, ['type' => 'Tokens', 'reason' => 'usage']); // 3.00 on Small
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());

    $lines = chargedOverageLines($billable);
    expect($lines)->toHaveCount(2)
        ->and([$lines[0]['quantity'], $lines[0]['total_net']])->toBe([4_000_000, 400])
        ->and($lines[0]['period_start'])->toBe($january->toIso8601String())
        ->and($lines[0]['period_end'])->toBe($januaryEnd)
        ->and([$lines[1]['quantity'], $lines[1]['total_net']])->toBe([100_000, 300])
        ->and($lines[1]['period_start'])->toBe($february->toIso8601String());

    settleSubCentOverage($billable, $this->payments[0]);
    expect(tokenBalance($billable))->toBe(0);
});

it('lets several periods held back at one price become one line over their span', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $first = now()->subDays(70)->startOfSecond();
    $billable = subCentBillable('big', 0, ['subscription_period_starts_at' => $first]);

    // 0.4 ct a period: alone it would round to nothing every time.
    foreach (range(1, 3) as $period) {
        $billable->refresh()->getWallet('Tokens')->forceWithdraw(4_000, ['type' => 'Tokens', 'reason' => 'usage']);
        app(WalletUsageService::class)->debit($billable, 'SMS', 5); // 0.75, so there is something to hold back
        app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());
        $billable->forceFill(['subscription_period_starts_at' => $billable->nextBillingDate()])->save();
    }

    $deferred = WalletUsageService::getDeferredOverage($billable->refresh()->getWallet('Tokens'));
    expect($deferred)->toHaveCount(1)
        ->and($deferred[0]['quantity'])->toBe(12_000)
        ->and($deferred[0]['period_start'])->toBe($first->toIso8601String())
        ->and($deferred[0]['period_end'])->toBe($billable->getBillingPeriodStartsAt()->toIso8601String());
});

it('keeps the record of what was held back through the renewal of a rollover type', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    config()->set('mollie-billing-plans.usage_types.Tokens.rollover', true);
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.included_usages.Tokens', 1_000);
    $billable = subCentBillable('big', -3_000_000);
    $billable->getWallet('Tokens'); // held by the billable from here on

    $support = app(WebhookSupport::class);
    $support->collectOutstandingOverage($billable);
    $support->creditPeriodQuota($billable, 'big', 'monthly', 'subscription_renewal');

    $deferred = WalletUsageService::getDeferredOverage(TestBillable::query()->findOrFail($billable->getKey())->getWallet('Tokens'));
    expect($deferred)->toHaveCount(1)->and($deferred[0]['quantity'])->toBe(2_999_000);
});

it('charges what is open with a change to a plan without overage, whatever the minimum', function (bool $heldBackBefore): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $start = now()->subHour()->startOfSecond();
    $billable = subCentBillable('big', -2_001_000, ['subscription_period_starts_at' => $start]);

    if ($heldBackBefore) {
        app(ChargeUsageOverageDirectly::class)->handle($billable);
        expect($this->payments)->toBe([]);
    }

    $quoted = app(PreviewService::class)->previewPlanChange($billable->refresh(), 'capped', 'monthly');
    app(WalletPlanChangeAdjuster::class)->adjust(
        $billable, 'big', 'monthly', 'capped', 'monthly', $start, $billable->nextBillingDate(),
    );
    $billable->forceFill(['subscription_plan_code' => 'capped'])->save();

    // Charged now, at Big's price, as the preview said; nothing is left that could refuse the
    // customer the new plan's allowance.
    $lines = chargedOverageLines($billable);
    expect($this->payments)->toHaveCount(1)
        ->and($quoted['usageOverageBelowMinimum'])->toBeFalse()
        ->and($quoted['usageOverageDueWithChange'])->toBeTrue()
        ->and(array_sum(array_column($lines, 'total_net')))->toBe($quoted['usageOverageChargeNet'])
        ->and($quoted['usageOverageChargeNet'])->toBeGreaterThanOrEqual(200)->toBeLessThan(500)
        ->and($lines[0]['unit_price_per'])->toBe(100_000)
        ->and($lines[0]['period_start'])->toBe($start->toIso8601String())
        ->and(tokenBalance($billable))->toBeGreaterThanOrEqual(0)
        ->and(json_encode($lines))->not->toContain('due_now')
        ->and(json_encode($this->payments[0]->payload()->all()['metadata']))->not->toContain('due_now');

    // Paid: the units are settled, not credited on top.
    $before = tokenBalance($billable);
    settleSubCentOverage($billable, $this->payments[0]);
    expect(tokenBalance($billable))->toBe($before);
})->with(['used on the old plan' => false, 'already held back before' => true]);

it('charges units held back in different periods and at different prices with such a change', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.included_usages', ['Tokens' => 0, 'SMS' => 0]);
    config()->set('mollie-billing-plans.plans.capped.intervals.monthly.included_usages', ['Tokens' => 0, 'SMS' => 0]);
    $billable = subCentBillable('big', -1_100_000);
    WalletUsageService::addDeferredOverage($billable->getWallet('Tokens'), 100_000, 3, 1_000, '2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00'); // 3.00
    // SMS stay chargeable on Capped. There is a payment now, so they come along.
    $billable->createWallet(['name' => 'SMS', 'slug' => 'SMS'])->forceWithdraw(4, ['type' => 'SMS', 'reason' => 'usage']); // 0.60

    $quoted = app(PreviewService::class)->previewPlanChange($billable->refresh(), 'capped', 'monthly');
    app(WalletPlanChangeAdjuster::class)->adjust(
        $billable, 'big', 'monthly', 'capped', 'monthly', $billable->getBillingPeriodStartsAt(), $billable->nextBillingDate(),
    );

    $lines = chargedOverageLines($billable);
    $byAmount = collect($lines)->keyBy('total_net');
    expect($byAmount->keys()->sort()->values()->all())->toBe([60, 100, 300])
        ->and($byAmount[300]['period_end'])->toBe('2026-02-01T00:00:00+00:00')
        ->and($quoted['usageOverageChargeNet'])->toBe(460)
        ->and($quoted['usageOverageChargeGross'])->toBe($billable->refresh()->getBillingSubscriptionMeta()[ChargeUsageOverageDirectly::META_KEY]['amount_gross'])
        ->and(tokenBalance($billable))->toBe(0);
});

it('collects it at the renewal that brings the plan without overage, too', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', -3_000_000);
    app(ChargeUsageOverageDirectly::class)->handle($billable); // held back the night before

    $billable->refresh()->forceFill(['subscription_plan_code' => 'capped'])->save();
    app(WebhookSupport::class)->collectOutstandingOverage($billable->refresh());

    expect($this->payments)->toHaveCount(1)
        ->and(chargedOverageLines($billable)[0]['total_net'])->toBe(300);

    settleSubCentOverage($billable, $this->payments[0]);
    expect(tokenBalance($billable))->toBe(0);
});

it('puts it back with its own period when it cannot be charged with the change', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', -1_000_000, ['mollie_mandate_id' => null]);
    WalletUsageService::addDeferredOverage($billable->getWallet('Tokens'), 1_000_000, 10, 100_000, '2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00');

    app(WalletPlanChangeAdjuster::class)->adjust(
        $billable, 'big', 'monthly', 'capped', 'monthly', now(), now()->addMonth(),
    );

    $wallet = $billable->refresh()->getWallet('Tokens')->refresh();
    $debt = WalletUsageService::getDeferredOverage($wallet);
    expect($this->payments)->toBe([])
        ->and($debt[0]['period_start'])->toBe('2026-01-01T00:00:00+00:00')
        ->and(array_sum(array_column($debt, 'quantity')))->toBe(1_999_000); // less Capped's 1,000
});

it('says in the preview why so small an amount is charged with the change', function (): void {
    app()->setLocale('de');
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', -2_001_000);
    MollieBilling::resolveBillableUsing(fn () => TestBillable::query()->find($billable->getKey()));
    MollieBilling::authUsing(fn (): bool => true);
    $note = 'Der neue Plan erlaubt keinen Mehrverbrauch. Offener Mehrverbrauch wird deshalb mit dem Wechsel abgebucht';

    Livewire::test('mollie-billing::plan-change')->call('previewFor', 'capped')
        ->assertSee($note)->assertDontSee('zu gering für eine eigene Abbuchung');
    Livewire::test('mollie-billing::plan-change')->call('previewFor', 'small')->assertDontSee($note);

    // From the minimum on it is charged with any change: nothing to explain.
    config()->set('mollie-billing.minimum_overage_charge_net', 100);
    Livewire::test('mollie-billing::plan-change')->call('previewFor', 'capped')->assertDontSee($note);
});

it('tells a customer who has cancelled that what is open is debited at the end', function (): void {
    app()->setLocale('de');
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', -3_000_000, [
        'subscription_status' => SubscriptionStatus::Cancelled, 'subscription_ends_at' => now()->addDays(10),
    ]);

    expect(Illuminate\Support\Facades\Blade::render('<x-mollie-billing::overage-minimum :billable="$billable" />', ['billable' => $billable]))
        ->toContain('Was am Ende deines Abos noch offen ist, buchen wir auch darunter ab.')
        ->toContain('Derzeit offen: €3,00 netto.');
});

it('rounds recorded and new units at one price together', function (int $recorded, int $new, int $cents): void {
    $start = now()->startOfDay();
    $billable = subCentBillable('big', -$recorded - $new, ['subscription_period_starts_at' => $start]);
    WalletUsageService::addDeferredOverage($billable->getWallet('Tokens'), $recorded, 10, 100_000, '2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00');

    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());

    $lines = chargedOverageLines($billable);
    expect($lines)->toHaveCount(1)
        ->and($lines[0]['quantity'])->toBe($recorded + $new)
        ->and($lines[0]['total_net'])->toBe($cents)
        // The line covers both, so its period does.
        ->and($lines[0]['period_start'])->toBe('2026-01-01T00:00:00+00:00')
        ->and($lines[0]['period_end'])->toBe($billable->nextBillingDate()->toIso8601String());

    $invoice = settleSubCentOverage($billable, $this->payments[0]);
    expect((int) $invoice->amount_net)->toBe($cents)
        ->and(tokenBalance($billable))->toBe(0)
        ->and(WalletUsageService::getDeferredOverage($billable->getWallet('Tokens')->refresh()))->toBe([]);
})->with([
    'rounded up twice' => [6_000, 6_000, 1],
    'rounded away twice' => [4_000, 4_000, 1],
]);

it('takes only its own units from the record when such a line is settled', function (string $end): void {
    $billable = subCentBillable('big', -3_000_000);
    WalletUsageService::addDeferredOverage($billable->getWallet('Tokens'), 1_000_000, 10, 100_000);
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());

    // While the payment is on its way: 500,000 recorded by a plan change, 300,000 used since.
    $wallet = $billable->refresh()->getWallet('Tokens');
    $wallet->forceWithdraw(800_000, ['type' => 'Tokens', 'reason' => 'usage']);
    WalletUsageService::addDeferredOverage($wallet->refresh(), 500_000, 10, 100_000);

    $end === 'paid'
        ? settleSubCentOverage($billable, $this->payments[0])
        : app(ChargeUsageOverageDirectly::class)->deferFailedCycle($billable->refresh());

    expect(tokenBalance($billable))->toBe(-800_000)
        ->and(WalletUsageService::deferredOverageQuantity($billable->getWallet('Tokens')->refresh()))->toBe(500_000);
})->with(['paid', 'given up']);

it('does not price new units like recorded ones that a failed charge took with it', function (): void {
    $billable = subCentBillable('big', -100_000);
    WalletUsageService::addDeferredOverage($billable->getWallet('Tokens'), 100_000, 3, 1_000);
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());
    $billable->refresh()->getWallet('Tokens')->forceWithdraw(50_000, ['type' => 'Tokens', 'reason' => 'usage']);

    app(ChargeUsageOverageDirectly::class)->deferFailedCycle($billable->refresh());

    expect(tokenBalance($billable))->toBe(-50_000)
        ->and(WalletUsageService::getDeferredOverage($billable->getWallet('Tokens')->refresh()))->toBe([]);
});

it('rounds held-back units and the excess of a plan change together, as the preview says', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    foreach (['big', 'capped'] as $plan) {
        config()->set("mollie-billing-plans.plans.{$plan}.intervals.monthly.included_usages", ['Tokens' => 0]);
    }
    $billable = subCentBillable('big', -12_000);
    WalletUsageService::addDeferredOverage($billable->getWallet('Tokens'), 6_000, 10, 100_000, '2026-01-01T00:00:00+00:00', '2026-02-01T00:00:00+00:00');

    $preview = app(PreviewService::class)->previewPlanChange($billable->refresh(), 'capped', 'monthly');
    app(WalletPlanChangeAdjuster::class)->adjust(
        $billable, 'big', 'monthly', 'capped', 'monthly', $billable->getBillingPeriodStartsAt(), $billable->nextBillingDate(),
    );

    $lines = chargedOverageLines($billable);
    expect($lines)->toHaveCount(1)
        ->and($lines[0]['quantity'])->toBe(12_000)
        ->and($lines[0]['total_net'])->toBe(1)
        ->and($lines[0]['period_start'])->toBe('2026-01-01T00:00:00+00:00')
        ->and($preview['usageOverageChargeNet'])->toBe(1)
        ->and($preview['usageChanges']['Tokens']['overage_lines'])->toHaveCount(1);
});

it('reads the credit note history once for a refund of several usage types', function (): void {
    $this->app->bind(RefundInvoiceService::class, fn ($app): RefundInvoiceService => new class ($app->make(InvoiceService::class), $app->make(WalletUsageService::class)) extends RefundInvoiceService
    {
        protected function callMollieRefund(string $paymentId, int $grossCents, string $description, string $currency): ?string
        {
            return 'rf_'.uniqid();
        }
    });
    $types = ['Tokens', 'SMS', 'Mails'];
    config()->set('mollie-billing-plans.usage_types', array_fill_keys($types, ['rollover' => false]));
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.usage_overage_prices', array_fill_keys($types, 15));
    $billable = subCentBillable('big', -10);
    foreach (['SMS', 'Mails'] as $type) {
        $billable->createWallet(['name' => $type, 'slug' => $type])->forceWithdraw(10, ['type' => $type, 'reason' => 'usage']);
    }
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());
    $invoice = settleSubCentOverage($billable, $this->payments[0]);

    $historyReads = function (array $units) use ($invoice): int {
        $reads = 0;
        Illuminate\Support\Facades\DB::listen(function ($query) use (&$reads): void {
            $reads += (int) (str_starts_with($query->sql, 'select "line_items" from "billing_invoices"'));
        });
        $note = app(RefundInvoiceService::class)->refundOverageUnitsBulk($invoice->refresh(), $units, RefundReasonCode::Goodwill);
        expect((int) $note->amount_net)->toBe(-15 * array_sum($units));

        return $reads;
    };

    // What is read again under the locks of the refund itself is the same for one type.
    expect($historyReads(array_fill_keys($types, 2)))->toBe($historyReads(['Tokens' => 1]))
        ->and($historyReads(['Tokens' => 1, 'SMS' => 2, 'Mails' => 2]))->toBe($historyReads(['SMS' => 1]));
    // Units credited before still count: 6, 5 and 6 of 10 are left.
    expect(fn () => app(RefundInvoiceService::class)->refundOverageUnitsBulk($invoice->refresh(), ['Tokens' => 6, 'SMS' => 6], RefundReasonCode::Goodwill))
        ->toThrow(GraystackIT\MollieBilling\Exceptions\InvalidBillingInputException::class);
});

it('never prices units that came to nothing like the plan that follows', function (int $sms): void {
    $billable = subCentBillable('big', -4_999);
    if ($sms > 0) {
        $billable->createWallet(['name' => 'SMS', 'slug' => 'SMS'])->forceWithdraw($sms, ['type' => 'SMS', 'reason' => 'usage']);
    }

    // Alone, and beside a type that is charged.
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());
    if ($sms > 0) {
        settleSubCentOverage($billable, $this->payments[0]);
    }
    expect($this->payments)->toHaveCount($sms > 0 ? 1 : 0)
        ->and(WalletUsageService::getDeferredOverage($billable->refresh()->getWallet('Tokens')))->toHaveCount(1);

    // The renewal brings the scheduled plan: at its 3 ct per 1,000 they would be 15 ct.
    $billable->forceFill(['subscription_plan_code' => 'small'])->save();
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());

    expect($this->payments)->toHaveCount($sms > 0 ? 1 : 0)
        ->and(tokenBalance($billable))->toBe(-4_999);
})->with(['alone' => 0, 'beside a charged type' => 10]);

it('lets go of units that come to nothing where no usage can join them', function (string $how, int $minimum): void {
    config()->set('mollie-billing.minimum_overage_charge_net', $minimum);
    $billable = subCentBillable('big', -4_000);
    WalletUsageService::addDeferredOverage($billable->getWallet('Tokens'), 4_000, 10, 100_000);

    if ($how === 'now') {
        config()->set('mollie-billing-plans.plans.big.intervals.monthly.included_usages.Tokens', 0);
        app(WalletPlanChangeAdjuster::class)->adjust(
            $billable->refresh(), 'big', 'monthly', 'capped', 'monthly', $billable->getBillingPeriodStartsAt(), $billable->nextBillingDate(),
        );
    } else {
        $billable->forceFill(['subscription_plan_code' => 'capped'])->save();
        $support = app(WebhookSupport::class);
        $support->collectOutstandingOverage($billable->refresh());
        $support->creditPeriodQuota($billable->refresh(), 'capped', 'monthly', 'subscription_renewal');
    }
    $billable->forceFill(['subscription_plan_code' => 'capped'])->save();

    // All of the 1,000 the plan includes, not a wallet at -3,000 that refuses every use.
    expect($this->payments)->toBe([])
        ->and(tokenBalance($billable))->toBe(1_000)
        ->and(WalletUsageService::getDeferredOverage($billable->refresh()->getWallet('Tokens')))->toBe([]);
    app(WalletUsageService::class)->debit($billable, 'Tokens', 1_000);
})->with(['now', 'at the renewal'])->with([0, 500]);

it('leaves a refused charge alone when the plan changes to one without overage', function (int $usedSince): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    foreach (['big', 'capped'] as $plan) {
        config()->set("mollie-billing-plans.plans.{$plan}.intervals.monthly.included_usages.Tokens", 0);
    }
    $billable = subCentBillable('big', -11_000_000);
    WalletUsageService::addDeferredOverage($billable->getWallet('Tokens'), 1_000_000, 10, 100_000);
    $this->mollieRefuses = true;
    try {
        app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());
    } catch (Throwable) {
    }
    $this->mollieRefuses = false;
    expect(array_sum(array_column(chargedOverageLines($billable), 'total_net')))->toBe(1_100);

    if ($usedSince > 0) {
        $billable->refresh()->getWallet('Tokens')->forceWithdraw($usedSince, ['type' => 'Tokens', 'reason' => 'usage']);
    }
    // The screen says the same: collected with the next debit, not with the change.
    expect(app(PreviewService::class)->previewPlanChange($billable->refresh(), 'capped', 'monthly')['usageOverageAwaitsChargeInFlight'])
        ->toBe($usedSince > 0);
    app(WalletPlanChangeAdjuster::class)->adjust(
        $billable->refresh(), 'big', 'monthly', 'capped', 'monthly', $billable->getBillingPeriodStartsAt(), $billable->nextBillingDate(),
    );
    $billable->refresh()->forceFill(['subscription_plan_code' => 'capped'])->save();

    // Still the whole amount in the slot, for the retry. What was used since is not lost either.
    expect(array_sum(array_column(chargedOverageLines($billable), 'total_net')))->toBe(1_100);
    app(ChargeUsageOverageDirectly::class)->retry($billable->refresh());
    $invoice = settleSubCentOverage($billable, $this->payments[0]);

    expect((int) $invoice->amount_net)->toBe(1_100)
        ->and(tokenBalance($billable))->toBe(-$usedSince)
        ->and(WalletUsageService::deferredOverageQuantity($billable->refresh()->getWallet('Tokens')))->toBe($usedSince);
})->with(['nothing used since' => 0, 'more used since' => 2_000_000]);

it('dates the excess of a plan change to the period it was used in', function (int $minimum): void {
    config()->set('mollie-billing.minimum_overage_charge_net', $minimum);
    $start = now()->subDays(20)->startOfDay();
    $end = $start->copy()->addMonth();
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.included_usages.Tokens', 0);
    config()->set('mollie-billing-plans.plans.big.intervals.yearly', ['included_usages' => ['Tokens' => 0]] + config('mollie-billing-plans.plans.big.intervals.monthly'));

    // As UpdateSubscription leaves it: the new period has begun when the wallets are settled.
    $billable = subCentBillable('big', -1_000_000, ['subscription_interval' => SubscriptionInterval::Yearly, 'subscription_period_starts_at' => now()]);
    app(WalletPlanChangeAdjuster::class)->adjust($billable, 'big', 'monthly', 'big', 'yearly', $start, $end);

    $entry = $minimum > 0
        ? WalletUsageService::getDeferredOverage($billable->refresh()->getWallet('Tokens'))[0]
        : chargedOverageLines($billable)[0];

    expect($entry['quantity'])->toBe(1_000_000)
        ->and($entry['period_start'])->toBe($start->toIso8601String())
        ->and($entry['period_end'])->toBe($end->toIso8601String());
})->with(['held back' => 500, 'charged' => 0]);

/** The nightly pass, which expires what has ended. */
function runOveragePass(): void
{
    app()->call([new GraystackIT\MollieBilling\Jobs\PrepareUsageOverageJob, 'handle']);
}

it('charges what is open with an immediate cancellation, whatever the minimum', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', -3_000_000);

    app(GraystackIT\MollieBilling\Services\Billing\CancelSubscription::class)->handle($billable, immediately: true);

    expect($this->payments)->toHaveCount(1)
        ->and(chargedOverageLines($billable)[0]['total_net'])->toBe(300);

    // On its way when the pass expires the subscription: not charged again.
    $this->travel(1)->days();
    runOveragePass();
    expect($this->payments)->toHaveCount(1)
        ->and($billable->refresh()->getBillingSubscriptionStatus())->toBe(SubscriptionStatus::Expired);
});

it('charges what is open once a cancelled subscription has run out, in one payment', function (int $minimum): void {
    // Inside the test's transaction a balance only lives in the wallet cache, for a day.
    config()->set('wallet.cache.ttl', null);
    $this->travelTo('2026-03-31 02:00:00');
    config()->set('mollie-billing.minimum_overage_charge_net', $minimum);
    $billable = subCentBillable('big', $minimum > 0 ? -3_000_000 : 0, [
        'subscription_period_starts_at' => '2026-03-01 10:00:00',
        'subscription_status' => SubscriptionStatus::Cancelled,
        'subscription_ends_at' => '2026-04-01 10:00:00',
    ]);

    // The night before the end: below the minimum, and more can still be used.
    runOveragePass();
    expect($this->payments)->toBe([]);
    $billable->refresh()->getWallet('Tokens')->forceWithdraw(100_000, ['type' => 'Tokens', 'reason' => 'usage']);

    $this->travelTo('2026-04-02 02:00:00');
    runOveragePass();

    $lines = chargedOverageLines($billable);
    expect($billable->refresh()->getBillingSubscriptionStatus())->toBe(SubscriptionStatus::Expired)
        ->and($billable->getBillingSubscriptionPlanCode())->toBeNull()
        ->and($this->payments)->toHaveCount(1)
        ->and(array_sum(array_column($lines, 'total_net')))->toBe($minimum > 0 ? 310 : 10)
        ->and($lines[0]['unit_price_per'])->toBe(100_000)
        ->and(array_unique(array_column($lines, 'period_end')))->toBe(['2026-04-01T10:00:00+00:00']);

    settleSubCentOverage($billable, $this->payments[0]);
    expect(tokenBalance($billable))->toBe(0);

    runOveragePass();
    expect($this->payments)->toHaveCount(1);
})->with(['with a minimum' => 500, 'without one' => 0]);

/**
 * Cancelled for 1 April with 6.00 on its way since the night before the end, and 2.00 used
 * on the last day: a direct debit takes days, so it is still open when the pass on 2 April
 * expires the subscription.
 */
function expiredWithDebitOnItsWay(int $tokens = -6_000_000, ?callable $before = null): TestBillable
{
    config()->set('wallet.cache.ttl', null); // see above
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    test()->travelTo('2026-03-31 02:00:00');
    $billable = subCentBillable('big', $tokens, [
        'subscription_period_starts_at' => '2026-03-01 10:00:00',
        'subscription_status' => SubscriptionStatus::Cancelled,
        'subscription_ends_at' => '2026-04-01 10:00:00',
    ]);
    $before === null ? runOveragePass() : $before($billable);
    $billable->refresh()->getWallet('Tokens')->forceWithdraw(2_000_000, ['type' => 'Tokens', 'reason' => 'usage']);

    test()->travelTo('2026-04-02 02:00:00');
    runOveragePass();
    expect($billable->refresh()->getBillingSubscriptionStatus())->toBe(SubscriptionStatus::Expired);

    return $billable;
}

it('charges the last day once the debit that was on its way has settled', function (): void {
    $billable = expiredWithDebitOnItsWay();

    // Off the wallet, which holds just what the debit is for.
    expect($this->payments)->toHaveCount(1)->and(tokenBalance($billable))->toBe(-6_000_000);

    $this->travelTo('2026-04-03 02:00:00');
    runOveragePass();
    expect($this->payments)->toHaveCount(1); // still on its way

    settleSubCentOverage($billable, $this->payments[0]);
    expect(tokenBalance($billable))->toBe(0);

    $this->travelTo('2026-04-04 02:00:00');
    runOveragePass();

    $lines = chargedOverageLines($billable);
    expect($this->payments)->toHaveCount(2)
        ->and($lines)->toHaveCount(1)
        ->and($lines[0]['quantity'])->toBe(2_000_000)
        ->and($lines[0]['total_net'])->toBe(200)
        ->and($lines[0]['period_start'])->toBe('2026-03-01T10:00:00+00:00')
        ->and($lines[0]['period_end'])->toBe('2026-04-01T10:00:00+00:00');

    $invoice = settleSubCentOverage($billable, $this->payments[1], 'tr_overage_2');
    expect((int) $invoice->amount_net)->toBe(200)
        ->and(tokenBalance($billable))->toBe(0); // nothing credited for units that had left

    $this->travelTo('2026-04-05 02:00:00');
    runOveragePass();
    expect($this->payments)->toHaveCount(2);
});

it('keeps the last day apart from recorded units the debit covers at the same price', function (): void {
    $billable = expiredWithDebitOnItsWay(before: function (TestBillable $billable): void {
        $wallet = $billable->getWallet('Tokens');
        WalletUsageService::addDeferredOverage($wallet, 1_000_000, 10, 100_000, '2026-02-01T10:00:00+00:00', '2026-03-01T10:00:00+00:00');
        WalletUsageService::addDeferredOverage($wallet, 100_000, 3, 1_000, '2026-02-01T10:00:00+00:00', '2026-03-01T10:00:00+00:00');
        runOveragePass();
    });
    expect(array_column(chargedOverageLines($billable), 'total_net'))->toBe([590, 300])
        ->and(tokenBalance($billable))->toBe(-6_000_000);

    settleSubCentOverage($billable, $this->payments[0]);
    expect(tokenBalance($billable))->toBe(0)
        ->and(WalletUsageService::getDeferredOverage($billable->getWallet('Tokens')->refresh()))->toBe([]);

    runOveragePass();
    expect(array_column(chargedOverageLines($billable), 'total_net'))->toBe([200]);
});

it('charges the last day beside a subscription bought in the meantime, not out of its quota', function (): void {
    $billable = expiredWithDebitOnItsWay();
    $billable->forceFill([
        'subscription_status' => SubscriptionStatus::Active, 'subscription_source' => SubscriptionSource::Mollie,
        'subscription_plan_code' => 'small', 'subscription_interval' => SubscriptionInterval::Monthly,
        'subscription_period_starts_at' => now(), 'subscription_ends_at' => null,
        'subscription_meta' => GraystackIT\MollieBilling\Support\SubscriptionMetaHygiene::forFreshSubscription($billable->getBillingSubscriptionMeta()),
    ])->save();
    app(WebhookSupport::class)->completeActivation($billable, null, ['Tokens' => 1_000]);
    settleSubCentOverage($billable, $this->payments[0]);

    runOveragePass();
    expect(tokenBalance($billable))->toBe(1_000)
        ->and($this->payments)->toHaveCount(2)
        ->and(chargedOverageLines($billable)[0]['unit_price_per'])->toBe(100_000) // Big's price, not Small's
        ->and(chargedOverageLines($billable)[0]['total_net'])->toBe(200);
});

it('collects the last day together with the debit that failed for good', function (): void {
    $billable = expiredWithDebitOnItsWay();
    app(ChargeUsageOverageDirectly::class)->deferFailedCycle($billable);

    runOveragePass();
    expect($this->payments)->toHaveCount(1); // the debt rests first

    $this->travelTo('2026-04-06 02:00:00');
    runOveragePass();
    expect($this->payments)->toHaveCount(2)
        ->and(array_column(chargedOverageLines($billable), 'total_net'))->toBe([600, 200]);

    // That was the attempt. Failed again, it stands as one debt and is not asked for every night.
    app(ChargeUsageOverageDirectly::class)->deferFailedCycle($billable->refresh());
    $this->travelTo('2026-04-20 02:00:00');
    runOveragePass();
    expect($this->payments)->toHaveCount(2);
});

it('does not charge the last day twice when Mollie does not answer', function (): void {
    Illuminate\Support\Facades\Queue::fake();
    $billable = expiredWithDebitOnItsWay();
    settleSubCentOverage($billable, $this->payments[0]);

    $this->mollieIsDown = true;
    runOveragePass();
    $this->mollieIsDown = false;

    // In the slot now, where the stale sweep asks Mollie what became of it.
    expect(chargedOverageLines($billable)[0]['total_net'])->toBe(200)
        ->and(app(ChargeUsageOverageDirectly::class)->paymentMayExist($billable))->toBeTrue();

    $this->travel(1)->days();
    runOveragePass();
    expect($this->payments)->toHaveCount(1);
});

it('expires a subscription whose last overage cannot be charged', function (string $why): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', -3_000_000, [
        'mollie_mandate_id' => $why === 'no mandate' ? null : 'mdt_tokens',
        'subscription_status' => SubscriptionStatus::Cancelled,
        'subscription_ends_at' => now()->subMinute(),
    ]);

    if ($why === 'Mollie fails') {
        Illuminate\Support\Facades\Queue::fake();
        $this->mollieIsDown = true;
    }

    runOveragePass();

    $meta = $billable->refresh()->getBillingSubscriptionMeta();
    expect($billable->getBillingSubscriptionStatus())->toBe(SubscriptionStatus::Expired)
        ->and(tokenBalance($billable))->toBe(-3_000_000) // still owed
        ->and($meta['usage_overage_status'] ?? null)->toBe($why === 'no mandate' ? null : ChargeUsageOverageDirectly::STATUS_PENDING);
})->with(['no mandate', 'Mollie fails']);

it('keeps a subscription that was resumed while the pass was running', function (): void {
    $billable = subCentBillable('big', -3_000_000, [
        'subscription_status' => SubscriptionStatus::Cancelled, 'subscription_ends_at' => now()->subMinute(),
    ]);

    // Between the pass reading its page of rows and reaching this one.
    $this->app->bind(ChargeUsageOverageDirectly::class, fn ($app): ChargeUsageOverageDirectly => new class (
        $app->make(GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface::class),
        $app->make(GraystackIT\MollieBilling\Services\Vat\VatCalculationService::class),
        $app->make(InvoiceService::class),
    ) extends ChargeUsageOverageDirectly {
        public function handle(GraystackIT\MollieBilling\Contracts\Billable $billable): GraystackIT\MollieBilling\Services\Wallet\UsageOverageChargeResult
        {
            TestBillable::query()->whereKey($billable->getKey())->update([
                'subscription_status' => SubscriptionStatus::Active->value, 'subscription_ends_at' => null,
            ]);

            return GraystackIT\MollieBilling\Services\Wallet\UsageOverageChargeResult::nothingToCharge();
        }
    });

    runOveragePass();

    expect($billable->refresh()->getBillingSubscriptionStatus())->toBe(SubscriptionStatus::Active)
        ->and($billable->getBillingSubscriptionPlanCode())->toBe('big');
});

it('sets what is open against the quota of a subscription bought before the pass ran', function (string $new): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', -200_000);
    app(ChargeUsageOverageDirectly::class)->handle($billable);
    $billable->forceFill(['subscription_status' => SubscriptionStatus::Cancelled, 'subscription_ends_at' => now()->subMinute()])->save();

    if ($new === 'paid plan') {
        app(WebhookSupport::class)->completeActivation($billable->refresh(), null, ['Tokens' => 1_000_000]);
        expect(tokenBalance($billable))->toBe(800_000);
    } else {
        app(GraystackIT\MollieBilling\Services\Billing\ActivateLocalSubscription::class)->handle($billable->refresh(), 'small', 'monthly');
        expect(tokenBalance($billable))->toBe(-199_000);
    }
})->with(['paid plan', 'local plan']);

it('refunds units of one type at the price of the line they were billed on', function (): void {
    $this->app->bind(RefundInvoiceService::class, fn ($app): RefundInvoiceService => new class ($app->make(InvoiceService::class), $app->make(WalletUsageService::class)) extends RefundInvoiceService
    {
        protected function callMollieRefund(string $paymentId, int $grossCents, string $description, string $currency): ?string
        {
            return 'rf_'.uniqid();
        }
    });

    $billable = subCentBillable('small');
    $wallet = $billable->createWallet(['name' => 'SMS', 'slug' => 'SMS']);
    $wallet->forceWithdraw(110, ['type' => 'SMS']);
    WalletUsageService::addDeferredOverage($wallet, 10, 40);
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());
    $invoice = settleSubCentOverage($billable, $this->payments[0]);
    expect($invoice->amount_net)->toBe(10 * 40 + 100 * 15);

    $refund = fn (int $units): int => abs((int) app(RefundInvoiceService::class)
        ->refundOverageUnits($invoice->refresh(), 'SMS', $units, RefundReasonCode::Goodwill)->amount_net);

    expect($refund(4))->toBe(160)
        ->and($refund(26))->toBe(6 * 40 + 20 * 15)
        ->and($refund(80))->toBe(80 * 15)
        ->and($invoice->refresh()->refunded_net)->toBe(1900);
});

it('counts pay-per-use debt in the plan-change preview, as the change charges it', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);

    foreach (['big', 'small'] as $plan) {
        config()->set("mollie-billing-plans.plans.{$plan}.intervals.monthly.included_usages.SMS", 0);
    }

    $billable = subCentBillable('big', -1_001_000);
    $billable->createWallet(['name' => 'SMS', 'slug' => 'SMS'])->forceWithdraw(67, ['type' => 'SMS', 'reason' => 'usage']); // 10.05

    $preview = app(PreviewService::class)->previewPlanChange($billable->refresh(), 'small', 'monthly');

    app(WalletPlanChangeAdjuster::class)->adjust(
        $billable, 'big', 'monthly', 'small', 'monthly', $billable->getBillingPeriodStartsAt(), $billable->nextBillingDate(),
    );
    $charged = (int) $billable->refresh()->getBillingSubscriptionMeta()[ChargeUsageOverageDirectly::META_KEY]['amount_net'];

    expect($preview['usageChanges']['SMS']['overage_total_net'])->toBe(1005)
        ->and($preview['usageOverageChargeNet'])->toBe($charged)
        ->and($preview['usageOverageBelowMinimum'])->toBeFalse();
});

it('does not put the package\'s singular beside a name the app gave the type', function (): void {
    trans('billing::usages', [], 'en'); // loaded, so the app's lines merge into the shipped ones
    app('translator')->addLines(['usages.Tokens' => 'Credits'], 'en', 'billing');
    app()->setLocale('en');
    $name = app(GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface::class)->usageTypeName('Tokens');

    expect($name)->toBe('Credits')
        ->and(UsagePrice::unitLabel('Tokens', $name))->toBe('Credits');

    app('translator')->addLines(['usages.Tokens_unit' => 'Credit'], 'en', 'billing');
    expect(UsagePrice::unitLabel('Tokens', $name))->toBe('Credit');
});

it('does not invoice an excess that comes to nothing, and keeps its units', function (): void {
    config()->set('mollie-billing-plans.plans.small.intervals.monthly.included_usages', ['Tokens' => 0, 'SMS' => 0]);
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.included_usages', ['Tokens' => 0, 'SMS' => 0]);
    $billable = subCentBillable('big', -4_000); // 0.4 ct
    $billable->createWallet(['name' => 'SMS', 'slug' => 'SMS'])->forceWithdraw(20, ['type' => 'SMS', 'reason' => 'usage']); // 3.00

    app(WalletPlanChangeAdjuster::class)->adjust(
        $billable->refresh(), 'big', 'monthly', 'small', 'monthly', now()->subHour(), now()->addMonth(),
    );

    expect(array_column(chargedOverageLines($billable), 'type'))->toBe(['SMS'])
        ->and(tokenBalance($billable))->toBe(-4_000)
        ->and(WalletUsageService::getDeferredOverage($billable->getWallet('Tokens'))[0]['unit_price_per'])->toBe(100_000);
});

it('keeps the metadata of an overage payment inside Mollie\'s limit and still invoices every line', function (int $types): void {
    $billable = subCentBillable('big');

    foreach (range(1, $types) as $n) {
        $type = 'Metered Usage '.$n;
        config()->set("mollie-billing-plans.plans.big.intervals.monthly.usage_overage_prices.{$type}", ['price' => 10, 'per' => 1_000]);
        $wallet = $billable->createWallet(['name' => $type, 'slug' => $type]);
        $wallet->forceWithdraw(3_000_000, ['type' => $type, 'reason' => 'usage']);
        WalletUsageService::addDeferredOverage($wallet, 1_000_000, 20, 1_000);
    }

    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());
    $metadata = $this->payments[0]->payload()->all()['metadata'];
    $expected = chargedOverageLines($billable);

    expect(strlen((string) json_encode($metadata)))->toBeLessThanOrEqual(1024)
        ->and($expected)->toHaveCount($types * 2);

    $invoice = settleSubCentOverage($billable, $this->payments[0]);
    $lines = (array) $invoice->line_items;

    expect(array_column($lines, 'label'))->toBe(array_column($expected, 'label'))
        ->and(array_column($lines, 'code'))->toBe(array_column($expected, 'code'))
        ->and($invoice->amount_net)->toBe($types * (20_000 + 20_000))
        ->and((int) $billable->refresh()->getWallet('Metered Usage 1')->balanceInt)->toBe(0);
})->with(['three types' => 3, 'ten types' => 10]);

it('invoices the lines from the snapshot when the payment is paid before its id was learned', function (): void {
    $billable = subCentBillable('big');

    foreach (range(1, 12) as $n) {
        $type = 'Metered Usage '.$n;
        config()->set("mollie-billing-plans.plans.big.intervals.monthly.usage_overage_prices.{$type}", ['price' => 10, 'per' => 1_000]);
        $billable->createWallet(['name' => $type, 'slug' => $type])->forceWithdraw(3_000_000, ['type' => $type, 'reason' => 'usage']);
    }

    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());
    $meta = $billable->refresh()->getBillingSubscriptionMeta();
    $meta[ChargeUsageOverageDirectly::META_KEY]['payment_id'] = null;
    $meta[ChargeUsageOverageDirectly::META_KEY][ChargeUsageOverageDirectly::PAYMENT_UNKNOWN_KEY] = now()->toIso8601String();
    $billable->forceFill(['subscription_meta' => $meta])->save();

    settleSubCentOverage($billable, $this->payments[0]);

    expect((int) $billable->refresh()->getWallet('Metered Usage 12')->balanceInt)->toBe(0);
});

it('does not count units a plan change puts back on the wallet as usage again', function (): void {
    config()->set('mollie-billing.minimum_overage_charge_net', 500);
    $billable = subCentBillable('big', -2_001_000);

    app(WalletPlanChangeAdjuster::class)->adjust(
        $billable, 'big', 'monthly', 'small', 'monthly', now()->subHour(), now()->addMonth(),
    );

    $reasons = $billable->refresh()->getWallet('Tokens')->transactions()->get()
        ->map(fn ($t): ?string => $t->meta['reason'] ?? null)->all();
    $used = WalletUsageService::scopeRealUsage($billable->getWallet('Tokens')->transactions()->getQuery())->sum('amount');

    expect($reasons)->toContain('plan_change_excess_uncharged')
        ->and(abs((int) $used))->toBe(2_001_000);

    foreach (['de', 'en'] as $locale) {
        foreach (WalletUsageService::NON_USAGE_REASONS as $reason) {
            expect(trans()->hasForLocale('billing::portal.usage_reasons.'.$reason, $locale))->toBeTrue("{$locale}: {$reason}");
        }
    }
});

it('labels the invoice line in the language the overage was charged in', function (): void {
    app()->setLocale('de');
    $billable = subCentBillable('big', -3_000_000);
    app(ChargeUsageOverageDirectly::class)->handle($billable);
    $label = chargedOverageLines($billable)[0]['label'];

    app()->setLocale('en');
    $invoice = settleSubCentOverage($billable, $this->payments[0]);

    expect($label)->toContain('Mehrverbrauch')
        ->and($invoice->line_items[0]['label'])->toBe($label);
});

it('quotes no overage for a change that leaves plan and interval alone, as it charges none', function (string $what, int $quota): void {
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.seat_price_net', 0);
    config()->set('mollie-billing-plans.plans.big.intervals.monthly.included_usages.Tokens', $quota);
    $billable = subCentBillable('big', -3_000_000);

    $change = $what === 'seats'
        ? ['seats' => 3]
        : ['planCode' => 'big', 'interval' => 'monthly', 'seats' => 3]; // what the plan page sends
    $request = new GraystackIT\MollieBilling\Services\Billing\SubscriptionUpdateRequest(...$change);
    $preview = app(PreviewService::class)->previewUpdate($billable, $request);

    app(GraystackIT\MollieBilling\Services\Billing\UpdateSubscription::class)->update($billable, $request);

    expect($this->payments)->toBe([])
        ->and(tokenBalance($billable))->toBe(-3_000_000)
        ->and($billable->getBillingSeatCount())->toBe(3)
        ->and($preview['usageOverageChargeNet'])->toBe(0)
        ->and($preview['usageOverageChargeGross'])->toBe(0)
        ->and($preview['usageOverageDueWithChange'])->toBeFalse()
        ->and($preview['usageChanges']['Tokens']['unresolved_overage'] ?? 0)->toBe(0);
})->with(['seats', 'the plan page, plan unchanged'])->with(['pay per use' => 0, 'with a quota' => 1_000]);

/** Run `$meanwhile` once while a charge works out its VAT: after it read what is owed, before it writes. */
function whileChargeIsPriced(Closure $meanwhile): void
{
    $once = function () use (&$meanwhile): void {
        $run = $meanwhile;
        $meanwhile = null;
        $run === null ?: $run();
    };

    app()->bind(GraystackIT\MollieBilling\Services\Vat\VatCalculationService::class, fn ($app) => new class ($app->make(Mpociot\VatCalculator\VatCalculator::class), $once) extends GraystackIT\MollieBilling\Services\Vat\VatCalculationService
    {
        public function __construct(Mpociot\VatCalculator\VatCalculator $calculator, private readonly Closure $once)
        {
            parent::__construct($calculator);
        }

        public function calculate(string $country, int $netAmount, ?GraystackIT\MollieBilling\Contracts\Billable $billable = null): array
        {
            ($this->once)();

            return parent::calculate($country, $netAmount, $billable);
        }
    });
}

it('charges units once that the expiry sets aside while another charge is being made', function (int $usedMeanwhile): void {
    config()->set('wallet.cache.ttl', null); // see above
    $this->travelTo('2026-04-02 02:00:00');
    $billable = subCentBillable('big', -3_000_000, [
        'subscription_period_starts_at' => '2026-03-01 10:00:00',
        'subscription_status' => SubscriptionStatus::Cancelled,
        'subscription_ends_at' => '2026-04-01 10:00:00',
    ]);

    $meanwhile = 0;
    whileChargeIsPriced(function () use ($billable, $usedMeanwhile, &$meanwhile): void {
        $meanwhile++;
        $other = TestBillable::query()->findOrFail($billable->getKey());

        if ($usedMeanwhile > 0) {
            $other->getWallet('Tokens')->forceWithdraw($usedMeanwhile, ['type' => 'Tokens', 'reason' => 'usage']);
        }

        app(ChargeUsageOverageDirectly::class)->setAsideAfterEnd($other);
    });

    app(ChargeUsageOverageDirectly::class)->handle($billable);
    expect($meanwhile)->toBe(1);

    // Whatever the first one did, the nightly passes bring in what is left.
    $settled = 0;
    foreach (range(1, 3) as $night) {
        $this->travel(1)->days();
        runOveragePass();

        for (; $settled < count($this->payments); $settled++) {
            settleSubCentOverage($billable, $this->payments[$settled], 'tr_overage_'.($settled + 1));
        }
    }

    $net = (int) BillingInvoice::query()->where('billable_id', $billable->getKey())->sum('amount_net');
    expect($net)->toBe(300 + intdiv($usedMeanwhile, 10_000))
        ->and(tokenBalance($billable))->toBe(0)
        ->and(app(ChargeUsageOverageDirectly::class)->linesAfterEnd($billable->refresh()))->toBe([]);
})->with(['nothing used in between' => 0, 'units used in between' => 2_000_000]);

function fakeRefundsAtMollie(): object
{
    $calls = (object) ['gross' => []];
    app()->bind(RefundInvoiceService::class, fn ($app): RefundInvoiceService => new class ($app->make(InvoiceService::class), $app->make(WalletUsageService::class), $calls) extends RefundInvoiceService
    {
        public function __construct(InvoiceService $invoices, WalletUsageService $wallet, private readonly object $calls)
        {
            parent::__construct($invoices, $wallet);
        }

        protected function callMollieRefund(string $paymentId, int $grossCents, string $description, string $currency): ?string
        {
            $this->calls->gross[] = $grossCents;

            return 'rf_'.uniqid();
        }
    });

    return $calls;
}

it('gives units back that are worth nothing by themselves, without a refund of 0.00', function (string $how): void {
    $calls = fakeRefundsAtMollie();
    $billable = subCentBillable('big', -12_000); // 1.2 ct, charged as 1
    app(ChargeUsageOverageDirectly::class)->handle($billable);
    $invoice = settleSubCentOverage($billable, $this->payments[0]);
    expect($invoice->amount_net)->toBe(1)->and(tokenBalance($billable))->toBe(0);

    $refunds = app(RefundInvoiceService::class);
    $refund = fn (int $units): BillingInvoice => $refunds->refundOverageUnits($invoice->refresh(), 'Tokens', $units, RefundReasonCode::Goodwill);
    $creditNotes = fn (): int => BillingInvoice::query()->where('invoice_kind', 'refund')->count();

    // 0.4 ct: no money, no document, but the units.
    expect($refund(4_000)->is($invoice))->toBeTrue()
        ->and($creditNotes())->toBe(0)
        ->and(tokenBalance($billable))->toBe(4_000);

    // The running total reaches the cent with the next ones: nothing is lost by the parts.
    expect((int) $refund(4_000)->amount_net)->toBe(-1)
        ->and($creditNotes())->toBe(1)
        ->and(tokenBalance($billable))->toBe(8_000);

    // The money is all back, 4,000 units are not.
    match ($how) {
        'units' => $refund(4_000),
        'bulk' => $refunds->refundOverageUnitsBulk($invoice->refresh(), ['Tokens' => 4_000], RefundReasonCode::Goodwill),
        'fully' => $refunds->refundFully($invoice->refresh(), RefundReasonCode::Goodwill),
    };

    expect($creditNotes())->toBe(1)
        ->and($calls->gross)->toBe([1])
        ->and((int) $invoice->refresh()->refunded_net)->toBe(1)
        ->and(tokenBalance($billable))->toBe(12_000)
        ->and(fn () => $refund(1))->toThrow(GraystackIT\MollieBilling\Exceptions\InvalidBillingInputException::class)
        ->and(fn () => $refunds->refundFully($invoice->refresh(), RefundReasonCode::Goodwill))
        ->toThrow(GraystackIT\MollieBilling\Exceptions\InvalidBillingInputException::class)
        ->and(tokenBalance($billable))->toBe(12_000);
})->with(['units', 'bulk', 'fully']);

it('does not hand out units for a refund of nothing that they are worth more than', function (): void {
    $calls = fakeRefundsAtMollie();
    $billable = subCentBillable('big', -3_000_000);
    app(ChargeUsageOverageDirectly::class)->handle($billable);
    $invoice = settleSubCentOverage($billable, $this->payments[0]);
    $refunds = app(RefundInvoiceService::class);

    expect(fn () => $refunds->refund($invoice, ['amount_net' => 0, 'wallet_credits' => ['Tokens' => 3_000_000], 'reason_code' => RefundReasonCode::Goodwill]))
        ->toThrow(GraystackIT\MollieBilling\Exceptions\InvalidBillingInputException::class);

    // The money went back as goodwill, without units: "the rest" is not all of them for free.
    $refunds->refundPartially($invoice->refresh(), 300, RefundReasonCode::Goodwill);
    expect(fn () => $refunds->refundFully($invoice->refresh(), RefundReasonCode::Goodwill))
        ->toThrow(GraystackIT\MollieBilling\Exceptions\InvalidBillingInputException::class)
        ->and(tokenBalance($billable))->toBe(0)
        ->and($calls->gross)->toHaveCount(1);
});

it('takes the lines of a refused charge along that are on no wallet', function (string $origin): void {
    if ($origin === 'set aside at the expiry') {
        $billable = expiredWithDebitOnItsWay();
        settleSubCentOverage($billable, $this->payments[0]);
    } else {
        $billable = subCentBillable('big', -2_000_000);
        app(ChargeUsageOverageDirectly::class)->handle($billable);
        app(ChargeUsageOverageDirectly::class)->deferFailedCycle($billable->refresh());
        $this->travel(ChargeUsageOverageDirectly::RECOLLECT_AFTER_DAYS + 1)->days();
    }

    config()->set('mollie-billing.minimum_overage_charge_net', 0);
    expect(tokenBalance($billable))->toBe(0);
    $made = count($this->payments);
    $this->mollieRefuses = true;
    expect(fn () => app(ChargeUsageOverageDirectly::class)->handle($billable->refresh()))->toThrow('refused')
        ->and(array_column(chargedOverageLines($billable), 'total_net'))->toBe([200]);
    $this->mollieRefuses = false;

    // Bought again, or simply gone on: the renewal charges before the retry does.
    $billable->refresh()->forceFill([
        'subscription_status' => SubscriptionStatus::Active, 'subscription_source' => SubscriptionSource::Mollie,
        'subscription_plan_code' => 'big', 'subscription_interval' => SubscriptionInterval::Monthly,
        'subscription_ends_at' => null,
    ])->save();
    app(ChargeUsageOverageDirectly::class)->handle($billable);
    expect($this->payments)->toHaveCount($made); // nothing new: left to the retry

    $billable->refresh()->getWallet('Tokens')->forceWithdraw(1_000_000, ['type' => 'Tokens', 'reason' => 'usage']);
    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());

    expect($this->payments)->toHaveCount($made + 1)
        ->and(array_column(chargedOverageLines($billable), 'total_net'))->toBe([200, 100]);

    settleSubCentOverage($billable, $this->payments[$made], 'tr_overage_'.($made + 1));
    expect(tokenBalance($billable))->toBe(0);
})->with(['set aside at the expiry', 'standing from a failed cycle']);

it('keeps the period of a refused debt recorded before lines carried one', function (): void {
    $this->travelTo('2026-03-10 02:00:00');
    $billable = subCentBillable('big', -1_000_000, ['subscription_period_starts_at' => '2026-03-01 10:00:00']);
    $billable->forceFill(['subscription_meta' => [
        ...$billable->getBillingSubscriptionMeta(),
        'usage_overage_status' => ChargeUsageOverageDirectly::STATUS_PENDING,
        ChargeUsageOverageDirectly::META_KEY => [
            'payment_id' => null, 'created_at' => '2026-02-20T02:00:00+00:00',
            'period_start' => '2026-02-01T10:00:00+00:00', 'period_end' => '2026-03-01T10:00:00+00:00',
            'line_items' => [['kind' => 'overage', 'type' => 'Tokens', 'code' => 'Tokens', 'quantity' => 20, 'unit_price_net' => 10, 'total_net' => 200, 'settles_wallet' => false]],
        ],
    ]])->save();

    app(ChargeUsageOverageDirectly::class)->handle($billable->refresh());

    expect(array_column(chargedOverageLines($billable), 'total_net'))->toBe([200, 100])
        ->and(array_column(chargedOverageLines($billable), 'period_start'))->toBe(['2026-02-01T10:00:00+00:00', '2026-03-01T10:00:00+00:00']);
});

/** 2.00 standing on no wallet, refused by Mollie, and 1.00 used since. */
function refusedDebtAndNewUsage(): TestBillable
{
    $billable = subCentBillable('big', -2_000_000);
    app(ChargeUsageOverageDirectly::class)->handle($billable);
    app(ChargeUsageOverageDirectly::class)->deferFailedCycle($billable->refresh());
    test()->travel(ChargeUsageOverageDirectly::RECOLLECT_AFTER_DAYS + 1)->days();
    test()->mollieRefuses = true;
    expect(fn () => app(ChargeUsageOverageDirectly::class)->handle($billable->refresh()))->toThrow('refused');
    test()->mollieRefuses = false;
    test()->payments = [];
    $billable->refresh()->getWallet('Tokens')->forceWithdraw(1_000_000, ['type' => 'Tokens', 'reason' => 'usage']);

    return $billable->refresh();
}

it('makes one payment when two charges for a customer overlap', function (string $second): void {
    $billable = refusedDebtAndNewUsage();
    $outcome = null;

    whileChargeIsPriced(function () use ($billable, $second, &$outcome): void {
        $other = TestBillable::query()->findOrFail($billable->getKey());
        $other->getWallet('Tokens')->forceWithdraw(500_000, ['type' => 'Tokens', 'reason' => 'usage']);

        if ($second === 'the retry job') {
            (new GraystackIT\MollieBilling\Jobs\RetryUsageOverageChargeJob(TestBillable::class, $other->getKey()))
                ->handle(app(ChargeUsageOverageDirectly::class));
        } else {
            $outcome = app(ChargeUsageOverageDirectly::class)->handle($other)->outcome;
        }
    });

    app(ChargeUsageOverageDirectly::class)->handle($billable);

    // The debt is asked for once and still on record; the second one's units wait on the wallet.
    expect($this->payments)->toHaveCount(1)
        ->and(array_column(chargedOverageLines($billable), 'total_net'))->toBe([200, 100])
        ->and($billable->getBillingSubscriptionMeta()['usage_overage_status'])->toBe(ChargeUsageOverageDirectly::STATUS_PENDING);

    if ($second === 'another charge') {
        expect($outcome)->toBe(UsageOverageChargeOutcome::InProgress);
    }
})->with(['another charge', 'the retry job']);

it('stands down when what it read has been charged by another process since', function (string $how): void {
    $billable = refusedDebtAndNewUsage();
    $stale = TestBillable::query()->findOrFail($billable->getKey());

    app(ChargeUsageOverageDirectly::class)->handle($billable);
    expect($this->payments)->toHaveCount(1);

    if ($how === 'the retry') {
        $result = app(ChargeUsageOverageDirectly::class)->retry($stale);
    } else {
        $result = app(ChargeUsageOverageDirectly::class)->handle($stale);
    }

    expect($result->outcome)->toBe(UsageOverageChargeOutcome::InProgress)
        ->and($this->payments)->toHaveCount(1)
        ->and(array_column(chargedOverageLines($billable), 'total_net'))->toBe([200, 100])
        ->and($billable->getBillingSubscriptionMeta()[ChargeUsageOverageDirectly::META_KEY]['payment_id'])->not->toBeNull();
})->with(['a charge', 'the retry']);

it('puts the excess of a plan change back on the wallet while another charge is being made', function (): void {
    $billable = subCentBillable('big', -3_000_000);
    $lock = Illuminate\Support\Facades\Cache::lock('billing:overage-charge:'.$billable->getKey(), 60);
    expect($lock->get())->toBeTrue();

    app(WalletPlanChangeAdjuster::class)->adjust(
        $billable, 'big', 'monthly', 'capped', 'monthly', $billable->getBillingPeriodStartsAt(), $billable->nextBillingDate(),
    );

    expect($this->payments)->toBe([])
        ->and(tokenBalance($billable))->toBeLessThan(0)
        ->and(WalletUsageService::getDeferredOverage($billable->getWallet('Tokens'))[0]['unit_price_per'] ?? null)->toBe(100_000);
    $lock->release();
});

it('prices a refund of units from what is on record, not from the instance it was handed', function (): void {
    $calls = fakeRefundsAtMollie();
    $billable = subCentBillable('big', -30_000);
    app(ChargeUsageOverageDirectly::class)->handle($billable);
    $invoice = settleSubCentOverage($billable, $this->payments[0]);
    $retained = BillingInvoice::query()->findOrFail($invoice->getKey());
    $refunds = app(RefundInvoiceService::class);

    // 0.4 ct of 3, without a credit note. The next 14,000 reach 1.8 ct.
    $refunds->refundOverageUnits($invoice, 'Tokens', 4_000, RefundReasonCode::Goodwill);
    expect((int) $refunds->refundOverageUnits($retained, 'Tokens', 14_000, RefundReasonCode::Goodwill)->amount_net)->toBe(-2);

    $retained = BillingInvoice::query()->findOrFail($invoice->getKey());
    $refunds->refundOverageUnits($invoice->refresh(), 'Tokens', 4_000, RefundReasonCode::Goodwill); // 2.2 ct: nothing
    $refunds->refundFully($retained, RefundReasonCode::Goodwill);

    expect(tokenBalance($billable))->toBe(30_000)
        ->and((int) $invoice->refresh()->refunded_net)->toBe(3)
        ->and($calls->gross)->toHaveCount(2);
});
